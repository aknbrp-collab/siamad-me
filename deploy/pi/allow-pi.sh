#!/usr/bin/env bash
#
# On the VPS: let the Raspberry Pi copy the backups (after-deploy v2 D73). deploy/pi/setup.sh on the Pi prints the
# command to run, with the Pi's two public keys:
#
#   sudo bash /var/www/siakad/current/deploy/pi/allow-pi.sh "ssh-ed25519 AAAA… read" "ssh-ed25519 AAAA… report"
#
# The user siakad-pi gets no shell and no forwarding. The first key can only read the backups folder, the second can
# only write into the report folder. Running it again replaces the keys (a new Pi). To stop it, e.g. when the Pi is
# lost:
#
#   sudo bash /var/www/siakad/current/deploy/pi/allow-pi.sh --remove

set -euo pipefail

APP_DIR=/var/www/siakad
PI_USER=siakad-pi
PI_HOME=/var/lib/siakad-pi
REPORT_DIR=$APP_DIR/shared/storage/app/backup-copy

[[ $EUID -eq 0 ]] || { echo "Run as root: sudo bash $0 ..." >&2; exit 1; }

if [[ ${1:-} == --remove ]]; then
    rm -f "$PI_HOME/.ssh/authorized_keys"
    # "Data & cadangan" shows a Pi, and warns about it, as long as this folder exists. It holds only the report.
    rm -rf "$REPORT_DIR"
    echo "The Pi can no longer reach this server."
    exit 0
fi

[[ $# -eq 2 ]] || { echo "Give the Pi's two public keys, each in quotes (setup.sh on the Pi prints the command)." >&2; exit 1; }
for key in "$1" "$2"; do
    [[ $key =~ ^ssh-ed25519\ [A-Za-z0-9+/=]+(\ [A-Za-z0-9@._-]+)?$ ]] && ssh-keygen -lf - <<< "$key" >/dev/null \
        || { echo "Not an ssh-ed25519 public key: $key" >&2; exit 1; }
done
[[ $1 != "$2" ]] || { echo "The two keys must differ: the first reads backups, the second writes the report." >&2; exit 1; }

apt-get install -yq rsync acl >/dev/null
RRSYNC=$(command -v rrsync || true)
[[ -n $RRSYNC ]] || { echo "rrsync is missing; it comes with the rsync package of Ubuntu 24.04." >&2; exit 1; }

BACKUPS=$(grep -E '^BACKUP_PATH=' "$APP_DIR/shared/.env" | tail -1 | cut -d= -f2- | tr -d '"' || true)
BACKUPS=$(realpath -m "${BACKUPS:-$APP_DIR/shared/storage/app/backups}")
[[ -d $BACKUPS ]] || { echo "The backups folder $BACKUPS does not exist." >&2; exit 1; }
[[ $BACKUPS != *[[:space:]\"\\]* ]] || { echo "The backups folder has a space or quote in its name: $BACKUPS" >&2; exit 1; }

id "$PI_USER" >/dev/null 2>&1 || useradd --system --user-group --home-dir "$PI_HOME" --no-create-home --shell /bin/sh "$PI_USER"
# Root owns the keys, so the Pi's user cannot change what they allow.
install -d -m 0755 -o root -g root "$PI_HOME" "$PI_HOME/.ssh"

# Read the backups made so far and later, and pass through the folders above them; nothing else.
setfacl -R -m "u:$PI_USER:rX" "$BACKUPS"
setfacl -d -m "u:$PI_USER:rX" "$BACKUPS"
folder=$BACKUPS
while folder=$(dirname "$folder"); [[ $folder != / ]]; do
    sudo -u "$PI_USER" test -x "$folder" || setfacl -m "u:$PI_USER:x" "$folder"
done

install -d -m 0755 -o "$PI_USER" -g "$PI_USER" "$REPORT_DIR"
folder=$REPORT_DIR
while folder=$(dirname "$folder"); [[ $folder != / ]]; do
    sudo -u "$PI_USER" test -x "$folder" || setfacl -m "u:$PI_USER:x" "$folder"
done

cat > "$PI_HOME/.ssh/authorized_keys" <<KEYS
command="$RRSYNC -ro $BACKUPS",restrict $1
command="$RRSYNC -munge -wo $REPORT_DIR",restrict $2
KEYS
chmod 0644 "$PI_HOME/.ssh/authorized_keys"

if ! sudo -u "$PI_USER" test -r "$BACKUPS"; then
    echo "!! $PI_USER cannot read $BACKUPS." >&2
    exit 1
fi
if sudo -u "$PI_USER" test -r "$APP_DIR/shared/.env"; then
    echo "!! $PI_USER can read $APP_DIR/shared/.env: run  chmod 640 $APP_DIR/shared/.env" >&2
fi

echo "The Pi can now read $BACKUPS and write its report to $REPORT_DIR."
echo "This server's SSH fingerprint (setup.sh on the Pi shows the same one):"
echo "  $(ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub | awk '{print $2}')"
[[ -f $BACKUPS/env.gpg ]] || echo "Next: save an encrypted copy of .env for the Pi:  sudo bash $APP_DIR/current/deploy/pi/save-env.sh"
