#!/usr/bin/env python3
"""Copy the newest SIAKAD backup from the VPS to this Raspberry Pi (after-deploy v2 D72-D75).

Run every night by siakad-pull-backup.timer (deploy/pi/setup.sh installs it). By hand:

    sudo systemctl start siakad-pull-backup        run it now
    journalctl -u siakad-pull-backup -n 30         what the last runs said
    sudo ls /srv/siakad-backup                     the backups kept here

It fetches the newest complete backup (one with a manifest.json), checks sizes and SHA-256 checksums, and only then
puts it in place; an incomplete or damaged copy never counts as a backup. Old copies are removed only after a new one
is in place: the newest DAILY are kept, and one per week for WEEKLY weeks before those. Backups deleted on the VPS stay
here. Afterwards a small report goes to the VPS, for the "Data & cadangan" page.

Only Python's standard library, rsync and ssh are needed.
"""

import datetime
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

try:
    import fcntl
except ImportError:  # Windows, where only the tests run
    fcntl = None

CONFIG = '/etc/siakad-backup/config'
RSYNC = ['rsync']
NAME = re.compile(r'^\d{4}-\d{2}-\d{2}_\d{6}$')
PARTS = ('database.dump', 'files.zip')
MANIFEST = 'manifest.json'
ENV_COPY = 'env.gpg'
INCOMING = '.incoming-'
# Left free on the card, so the system keeps working.
RESERVE = 500 * 1024 * 1024
# The VPS backs up every night; an older newest backup means that it stopped.
STALE_HOURS = 36


class Failure(Exception):
    """A problem to report in words, with a code that SIAKAD translates (App\\Support\\BackupCopy)."""

    def __init__(self, code, message):
        super().__init__(message)
        self.code = code


def read_config(path):
    """KEY=VALUE lines; # starts a comment line."""
    values = {
        'SSH': '',
        'REPORT_SSH': '',
        'REPORT_TARGET': '',
        'DAILY': '7',
        'WEEKLY': '4',
    }
    for line in Path(path).read_text(encoding='utf-8').splitlines():
        line = line.strip()
        if line and not line.startswith('#') and '=' in line:
            key, value = line.split('=', 1)
            values[key.strip()] = value.strip()
    for key in ('SOURCE', 'STORE'):
        if not values.get(key):
            raise Failure('config', f'{key} is missing in {path}.')
    values['DAILY'] = max(int(values['DAILY']), 1)
    values['WEEKLY'] = max(int(values['WEEKLY']), 0)
    return values


def rsync(arguments, ssh=''):
    command = [*RSYNC, '--timeout=300', *(['-e', ssh] if ssh else []), *arguments]
    result = subprocess.run(command, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, text=True, errors='replace')
    if result.returncode != 0:
        lines = [line for line in result.stderr.splitlines() if line.strip()]
        reason = ' '.join(lines[:2]) or f'exit code {result.returncode}'
        raise Failure('connection', f'Copying from or to the VPS failed: {reason}')


def read_manifest(folder):
    """The backup's description, or None when it is missing, half-written or not a SIAKAD backup."""
    try:
        data = json.loads((folder / MANIFEST).read_text(encoding='utf-8'))
        if data['format'] != 'siakad-backup':
            return None
        for part in PARTS:
            int(data['files'][part]['size'])
            str(data['files'][part]['sha256'])
        datetime.datetime.fromisoformat(data['created_at'])
        return data
    except (OSError, ValueError, KeyError, TypeError):
        return None


def kept(store):
    """The good backups on this Pi, newest first."""
    return sorted((p for p in store.iterdir() if NAME.match(p.name) and p.is_dir()), key=lambda p: p.name, reverse=True)


def sha256(path):
    digest = hashlib.sha256()
    with path.open('rb') as file:
        while block := file.read(1024 * 1024):
            digest.update(block)
    return digest.hexdigest()


def megabytes(size):
    return f'{size / 1024 / 1024:,.0f} MB'


def fetch(config, store, name, manifest):
    """Copy one backup into place. A copy that broke off is continued; a damaged one is thrown away."""
    incoming = store / f'{INCOMING}{name}'
    # What is left of another backup's broken copy is of no use any more.
    for old in store.glob(f'{INCOMING}*'):
        if old != incoming:
            shutil.rmtree(old)

    needed = sum(int(manifest['files'][part]['size']) for part in PARTS)
    here = sum(p.stat().st_size for p in incoming.rglob('*') if p.is_file()) if incoming.exists() else 0
    free = shutil.disk_usage(store).free
    if needed - here + RESERVE > free:
        raise Failure('no_space', f'Not enough space on the card: backup {name} needs {megabytes(needed)}, {megabytes(free)} is free. '
                      'Lower DAILY or WEEKLY in the config, or use a larger card.')

    incoming.mkdir(exist_ok=True)
    # Parts that did not change since the previous backup are taken from it instead of downloaded.
    previous = kept(store)[:1]
    basis = [f'--copy-dest={previous[0].resolve()}'] if previous else []
    for part in PARTS:
        rsync(['-t', '--partial-dir=.partial', *basis, f"{config['SOURCE']}{name}/{part}", f'{incoming}/'], config['SSH'])

    for part in PARTS:
        expected = manifest['files'][part]
        file = incoming / part
        if not file.is_file() or file.stat().st_size != int(expected['size']) or sha256(file) != expected['sha256']:
            shutil.rmtree(incoming)
            raise Failure('checksum', f'{part} of backup {name} does not match its checksum. The copy was thrown away and is fetched '
                          'again; if this repeats, the backup on the VPS itself is damaged.')

    shutil.rmtree(incoming / '.partial', ignore_errors=True)
    (incoming / MANIFEST).write_text(json.dumps(manifest, indent=4, ensure_ascii=False), encoding='utf-8')
    if hasattr(os, 'sync'):
        os.sync()  # on the card before it counts as a backup, in case the power goes
    incoming.rename(store / name)


def to_remove(names, daily, weekly):
    """Names (newest first) beyond the newest `daily` and the last one of each of `weekly` weeks before them."""
    weeks, remove = [], []
    for name in names[daily:]:
        week = datetime.datetime.strptime(name, '%Y-%m-%d_%H%M%S').isocalendar()[:2]
        if week not in weeks and len(weeks) < weekly:
            weeks.append(week)
        else:
            remove.append(name)
    return remove


def keep_env(found, store):
    """Keep each version of the encrypted .env copy (deploy/pi/save-env.sh), named by its date."""
    folder = store / 'env'
    folder.mkdir(exist_ok=True)
    versions = sorted(folder.glob('env-*.gpg'))
    if found.is_file() and found.stat().st_size > 0 and (not versions or sha256(versions[-1]) != sha256(found)):
        stamp = datetime.datetime.fromtimestamp(found.stat().st_mtime).strftime('%Y-%m-%d_%H%M%S')
        shutil.copy2(found, folder / f'env-{stamp}.gpg')
        versions = sorted(folder.glob('env-*.gpg'))
    return versions[-1].stem[4:] if versions else None


def pull(config):
    """Returns (what happened, a warning or None, the date of the .env copy)."""
    store = Path(config['STORE'])
    if not store.is_dir():
        raise Failure('no_disk', f'{store} does not exist (is the disk connected?).')

    with tempfile.TemporaryDirectory() as folder:
        found = Path(folder)
        # Every manifest at once; a backup without one is still being written.
        rsync(['-rt', '--include=/????-??-??_??????/', f'--include=/*/{MANIFEST}', f'--include=/{ENV_COPY}', '--exclude=*',
               f"{config['SOURCE']}./", f'{found}/'], config['SSH'])
        env = keep_env(found / ENV_COPY, store)
        complete = {p.name: m for p in found.iterdir() if NAME.match(p.name) and p.is_dir() and (m := read_manifest(p))}

    if not complete:
        raise Failure('no_backup', 'There is no complete backup on the VPS. The backups kept here are untouched.')

    name = max(complete)
    made = datetime.datetime.fromisoformat(complete[name]['created_at'])
    age = datetime.datetime.now(datetime.timezone.utc) - made.astimezone(datetime.timezone.utc)
    warning = f'The VPS made no backup since {name}.' if age > datetime.timedelta(hours=STALE_HOURS) else None

    if (store / name).is_dir():
        return f'Nothing new: {name} is already here.', warning, env

    fetch(config, store, name, complete[name])
    removed = to_remove([p.name for p in kept(store)], config['DAILY'], config['WEEKLY'])
    for old in removed:
        # Never the one just copied, even when the VPS holds an older newest backup than this Pi.
        if old != name:
            shutil.rmtree(store / old)

    return f'Copied {name}' + (f', removed {len(removed)} old.' if removed else '.'), warning, env


def send_report(config, ok, code, message, env):
    """For "Data & cadangan" on the VPS: what is really on this Pi, also after a failed run."""
    store = Path(config['STORE'])
    backups = kept(store) if store.is_dir() else []
    newest = read_manifest(backups[0]) if backups else None
    disk = shutil.disk_usage(store) if store.is_dir() else None
    report = {
        'format': 'siakad-backup-copy',
        'format_version': 1,
        'ok': ok,
        'code': code,
        'message': message,
        'checked_at': datetime.datetime.now().astimezone().isoformat(timespec='seconds'),
        'backup': backups[0].name if backups else None,
        'backup_created_at': newest['created_at'] if newest else None,
        'count': len(backups),
        'oldest': backups[-1].name if backups else None,
        'free_bytes': disk.free if disk else None,
        'total_bytes': disk.total if disk else None,
        'env_saved': env,
    }
    with tempfile.TemporaryDirectory() as folder:
        file = Path(folder) / 'report.json'
        file.write_text(json.dumps(report, indent=4), encoding='utf-8')
        file.chmod(0o644)  # SIAKAD on the VPS reads it as another user
        rsync([str(file), f"{config['REPORT_TARGET']}report.json"], config['REPORT_SSH'])


def main(path=CONFIG):
    try:
        config = read_config(path)
    except (OSError, ValueError, Failure) as error:
        print(f'FAILED: {error}', file=sys.stderr)
        return 1

    lock = None
    if fcntl and Path(config['STORE']).is_dir():
        lock = open(Path(config['STORE']) / '.lock', 'w')
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except OSError:
            print('Another run is still busy.', file=sys.stderr)
            return 1

    env = None
    try:
        message, warning, env = pull(config)
        ok, code = True, 'vps_stale' if warning else 'ok'
        print(message + (f' WARNING: {warning}' if warning else ''))
        message = warning or message
    except (Failure, OSError) as error:
        ok, code, message = False, getattr(error, 'code', 'error'), str(error)
        print(f'FAILED: {message}', file=sys.stderr)

    if config['REPORT_TARGET']:
        try:
            send_report(config, ok, code, message, env)
        except (Failure, OSError) as error:
            print(f'The report did not reach the VPS: {error}', file=sys.stderr)
            ok = False

    # Not 0: systemd tries again after a while.
    return 0 if ok else 1


if __name__ == '__main__':
    sys.exit(main(*sys.argv[1:2]))
