"""Tests for pull_backup.py, between two folders:  python -m unittest discover -s deploy/pi

With rsync installed (GitHub Actions) they use the real one, and also go through rrsync as on the VPS. Without it
(Windows) a small stand-in copies the files, so everything but the transfer itself is still tested.
"""

import collections
import datetime
import hashlib
import io
import json
import os
import shutil
import sys
import tempfile
import unittest
from contextlib import redirect_stderr, redirect_stdout
from pathlib import Path
from unittest import mock

import pull_backup

REAL = shutil.which('rsync') is not None
RRSYNC = shutil.which('rrsync')

STAND_IN = r'''
import shutil, sys
from pathlib import Path
source, target = sys.argv[-2:]
if not Path(source).exists():
    sys.exit('rsync: link_stat failed: No such file or directory')
if '--exclude=*' in sys.argv:
    for file in [*Path(source).glob('????-??-??_??????/manifest.json'), *Path(source).glob('env.gpg')]:
        to = Path(target) / file.relative_to(source)
        to.parent.mkdir(exist_ok=True)
        shutil.copy2(file, to)
else:
    shutil.copy2(source, target)
'''


class PullBackupTest(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.root = Path(folder.name).resolve()
        self.vps, self.store, self.reports = (self.root / name for name in ('vps', 'pi', 'reports'))
        for path in (self.vps, self.store, self.reports):
            path.mkdir()
        self.settings = {
            'SOURCE': f'{self.vps.as_posix()}/',
            'STORE': str(self.store),
            'REPORT_TARGET': f'{self.reports.as_posix()}/',
        }
        if not REAL:
            stand_in = self.root / 'rsync.py'
            stand_in.write_text(STAND_IN, encoding='utf-8')
            patch = mock.patch.object(pull_backup, 'RSYNC', [sys.executable, str(stand_in)])
            patch.start()
            self.addCleanup(patch.stop)

    def backup(self, name, dump=b'dump', files=b'files', created=None):
        folder = self.vps / name
        folder.mkdir()
        parts = {'database.dump': dump, 'files.zip': files}
        for part, content in parts.items():
            (folder / part).write_bytes(content)
        created = created or datetime.datetime.now(datetime.timezone.utc)
        (folder / 'manifest.json').write_text(json.dumps({
            'format': 'siakad-backup',
            'created_at': created.isoformat(timespec='seconds'),
            'files': {part: {'size': len(content), 'sha256': hashlib.sha256(content).hexdigest()} for part, content in parts.items()},
        }), encoding='utf-8')
        return folder

    def run_it(self, **settings):
        config = self.root / 'config'
        config.write_text('\n'.join(f'{key}={value}' for key, value in {**self.settings, **settings}.items()), encoding='utf-8')
        self.output = io.StringIO()
        with redirect_stdout(self.output), redirect_stderr(self.output):
            return pull_backup.main(str(config))

    def report(self):
        return json.loads((self.reports / 'report.json').read_text(encoding='utf-8'))

    def names(self):
        return [path.name for path in pull_backup.kept(self.store)]

    def leftovers(self):
        return list(self.store.glob('.incoming-*'))

    def test_copies_the_newest_complete_backup_and_reports_it(self):
        self.backup('2026-12-21_020000')
        self.backup('2026-12-22_020000', dump=os.urandom(200_000))
        (self.vps / '2026-12-23_020000').mkdir()  # still being written: no manifest
        (self.vps / '2026-12-23_020000' / 'database.dump').write_bytes(b'half')
        (self.vps / 'secrets').mkdir()

        self.assertEqual(self.run_it(), 0, self.output.getvalue())
        self.assertEqual(self.names(), ['2026-12-22_020000'])
        for part in ('database.dump', 'files.zip', 'manifest.json'):
            self.assertTrue((self.store / '2026-12-22_020000' / part).is_file())
        self.assertEqual((self.store / '2026-12-22_020000/database.dump').read_bytes(), (self.vps / '2026-12-22_020000/database.dump').read_bytes())
        self.assertEqual(self.leftovers(), [])

        report = self.report()
        self.assertTrue(report['ok'])
        self.assertEqual((report['backup'], report['count'], report['oldest']), ('2026-12-22_020000', 1, '2026-12-22_020000'))
        self.assertGreater(report['free_bytes'], 0)

        # Again: nothing to do.
        self.assertEqual(self.run_it(), 0)
        self.assertIn('Nothing new', self.output.getvalue())

    def test_an_unchanged_part_and_a_changed_part_both_arrive(self):
        files = os.urandom(300_000)
        self.backup('2026-12-21_020000', files=files)
        self.run_it()
        self.backup('2026-12-22_020000', dump=b'changed', files=files + b'one more photo')
        self.assertEqual(self.run_it(), 0, self.output.getvalue())
        self.backup('2026-12-23_020000', dump=b'changed', files=files + b'one more photo')
        self.assertEqual(self.run_it(), 0, self.output.getvalue())
        self.assertEqual(len(self.names()), 3)
        self.assertEqual((self.store / '2026-12-23_020000/files.zip').read_bytes(), files + b'one more photo')

    def test_a_broken_off_copy_is_continued(self):
        files = os.urandom(300_000)
        self.backup('2026-12-22_020000', files=files)
        partial = self.store / '.incoming-2026-12-22_020000/.partial'
        partial.mkdir(parents=True)
        (partial / 'files.zip').write_bytes(files[:100_000])
        (self.store / '.incoming-2026-12-21_020000').mkdir()  # of a backup nobody asks for any more

        self.assertEqual(self.run_it(), 0, self.output.getvalue())
        self.assertEqual(self.leftovers(), [])
        self.assertEqual(sorted(p.name for p in (self.store / '2026-12-22_020000').iterdir()), ['database.dump', 'files.zip', 'manifest.json'])

    def test_a_damaged_file_never_counts_as_a_backup(self):
        self.backup('2026-12-21_020000')
        self.run_it()
        folder = self.backup('2026-12-22_020000', dump=b'good content')
        (folder / 'database.dump').write_bytes(b'evil content')

        self.assertEqual(self.run_it(), 1)
        self.assertEqual(self.names(), ['2026-12-21_020000'])
        self.assertEqual(self.leftovers(), [])
        report = self.report()
        self.assertFalse(report['ok'])
        self.assertIn('checksum', report['message'])
        self.assertEqual(report['code'], 'checksum')
        self.assertEqual(report['backup'], '2026-12-21_020000')

        # Repaired: the next try succeeds.
        (folder / 'database.dump').write_bytes(b'good content')
        self.assertEqual(self.run_it(), 0)
        self.assertEqual(self.names()[0], '2026-12-22_020000')

    def test_a_full_card_stops_before_copying_and_removes_nothing(self):
        self.backup('2026-12-21_020000')
        self.run_it(DAILY=1, WEEKLY=0)
        self.backup('2026-12-22_020000')
        usage = collections.namedtuple('usage', 'total used free')(1000, 900, 100)
        with mock.patch.object(pull_backup.shutil, 'disk_usage', return_value=usage):
            self.assertEqual(self.run_it(DAILY=1, WEEKLY=0), 1)
        self.assertIn('Not enough space', self.report()['message'])
        self.assertEqual(self.report()['code'], 'no_space')
        self.assertEqual(self.names(), ['2026-12-21_020000'])

    def test_backups_gone_from_the_vps_stay_here(self):
        self.backup('2026-12-21_020000')
        self.run_it()
        shutil.rmtree(self.vps / '2026-12-21_020000')
        self.assertEqual(self.run_it(), 1)
        self.assertEqual(self.names(), ['2026-12-21_020000'])
        self.assertIn('no complete backup', self.report()['message'])

        self.assertEqual(self.run_it(SOURCE=f'{self.root.as_posix()}/nowhere/'), 1)
        self.assertEqual(self.names(), ['2026-12-21_020000'])

    def test_says_when_the_vps_stopped_making_backups(self):
        self.backup('2026-12-01_020000', created=datetime.datetime.now(datetime.timezone.utc) - datetime.timedelta(days=3))
        self.assertEqual(self.run_it(), 0)
        self.assertIn('made no backup since', self.report()['message'])
        self.assertEqual(self.report()['code'], 'vps_stale')

    def test_keeps_the_newest_and_one_per_week(self):
        day = datetime.date(2026, 11, 10)
        for number in range(40):
            self.backup(f'{day + datetime.timedelta(days=number)}_020000')
            self.assertEqual(self.run_it(DAILY=7, WEEKLY=4), 0)
        kept = [name[:10] for name in self.names()]
        self.assertEqual(kept[:7], [str(datetime.date(2026, 12, 19) - datetime.timedelta(days=n)) for n in range(7)])
        # 12 December, then the Sundays before it.
        self.assertEqual(kept[7:], ['2026-12-12', '2026-12-06', '2026-11-29', '2026-11-22'])

    def test_keeps_each_version_of_the_env_copy(self):
        self.backup('2026-12-21_020000')
        (self.vps / 'env.gpg').write_bytes(b'first')
        os.utime(self.vps / 'env.gpg', (1_800_000_000, 1_800_000_000))
        self.run_it()
        self.run_it()
        self.assertEqual(len(list((self.store / 'env').iterdir())), 1)
        (self.vps / 'env.gpg').write_bytes(b'second')
        os.utime(self.vps / 'env.gpg', (1_800_100_000, 1_800_100_000))
        self.run_it()
        self.assertEqual([p.read_bytes() for p in sorted((self.store / 'env').iterdir())], [b'first', b'second'])
        (self.vps / 'env.gpg').unlink()
        self.run_it()
        self.assertEqual(len(list((self.store / 'env').iterdir())), 2)
        self.assertIsNotNone(self.report()['env_saved'])

    def test_a_missing_disk_or_config_is_said_in_words(self):
        self.assertEqual(self.run_it(STORE=str(self.root / 'usb')), 1)
        self.assertIn('is the disk connected', self.report()['message'])
        self.assertEqual(self.run_it(STORE=''), 1)
        self.assertIn('STORE is missing', self.output.getvalue())

    @unittest.skipUnless(RRSYNC, 'needs rrsync')
    def test_through_rrsync_as_on_the_vps(self):
        """The two keys: one that only reads the backups, one that only writes the report."""
        def ssh(name, options):
            script = self.root / name
            # Called like ssh: HOST COMMAND…; sshd would start the forced command like this.
            script.write_text(f'#!/bin/sh\nshift\nSSH_ORIGINAL_COMMAND="$*" exec {RRSYNC} {options}\n', encoding='utf-8')
            script.chmod(0o755)
            return str(script)

        remote = {
            'SOURCE': 'vps:', 'SSH': ssh('read', f'-ro {self.vps}'),
            'REPORT_TARGET': 'vps:', 'REPORT_SSH': ssh('report', f'-munge -wo {self.reports}'),
        }
        files = os.urandom(300_000)
        self.backup('2026-12-21_020000', files=files)
        (self.vps / 'env.gpg').write_bytes(b'encrypted')
        self.assertEqual(self.run_it(**remote), 0, self.output.getvalue())
        self.backup('2026-12-22_020000', files=files + b'more')
        self.assertEqual(self.run_it(**remote), 0, self.output.getvalue())
        self.assertEqual(self.names(), ['2026-12-22_020000', '2026-12-21_020000'])
        self.assertEqual(self.report()['backup'], '2026-12-22_020000')
        self.assertEqual((self.reports / 'report.json').stat().st_mode & 0o777, 0o644)

        # The reading key cannot write, and the writing key cannot read.
        self.assertEqual(self.run_it(**{**remote, 'REPORT_SSH': remote['SSH']}), 1)
        self.assertEqual(self.run_it(**{**remote, 'SSH': remote['REPORT_SSH']}), 1)
        self.assertFalse((self.vps / 'report.json').exists())


if __name__ == '__main__':
    unittest.main()
