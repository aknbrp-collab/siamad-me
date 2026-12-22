#!/usr/bin/env bash
#
# On the VPS: put an encrypted copy of SIAKAD's .env next to the backups; the Pi takes it along the next night
# (after-deploy v2 D74). .env holds the app key, the CMS secrets and the Web Push keys, which are not in a backup but
# are needed on a new server. Run it once, and again whenever .env changes:
#
#   sudo bash /var/www/siakad/current/deploy/pi/save-env.sh
#
# It asks for a passphrase. Keep that somewhere other than the VPS and the Pi: without it the copy is useless.
# To read a copy again:  gpg --decrypt env-….gpg > .env

set -euo pipefail

APP_DIR=/var/www/siakad
ENV_FILE=$APP_DIR/shared/.env

[[ $EUID -eq 0 ]] || { echo "Run as root: sudo bash $0" >&2; exit 1; }
command -v gpg >/dev/null || apt-get install -yq gnupg

BACKUPS=$(grep -E '^BACKUP_PATH=' "$ENV_FILE" | tail -1 | cut -d= -f2- | tr -d '"' || true)
BACKUPS=${BACKUPS:-$APP_DIR/shared/storage/app/backups}
[[ -d $BACKUPS ]] || { echo "The backups folder $BACKUPS does not exist." >&2; exit 1; }

read -r -s -p "Passphrase (at least 12 characters): " passphrase; echo
read -r -s -p "Once more: " again; echo
[[ $passphrase == "$again" ]] || { echo "They differ; nothing was saved." >&2; exit 1; }
(( ${#passphrase} >= 12 )) || { echo "Too short; nothing was saved." >&2; exit 1; }

# Written next to it and then renamed, so the Pi never takes half a file.
new=$BACKUPS/.env.gpg.new
trap 'rm -f "$new"' EXIT
gpg --batch --yes --quiet --pinentry-mode loopback --passphrase-fd 3 --symmetric --cipher-algo AES256 \
    --output "$new" "$ENV_FILE" 3<<< "$passphrase"
gpg --batch --quiet --pinentry-mode loopback --passphrase-fd 3 --decrypt "$new" 3<<< "$passphrase" 2>/dev/null | cmp -s - "$ENV_FILE" \
    || { echo "The copy could not be read back; nothing was saved." >&2; exit 1; }

chown www-data:www-data "$new"
chmod 0640 "$new"
# The Pi's user, when it exists already (allow-pi.sh gives it the files that are there later).
if id siakad-pi >/dev/null 2>&1; then
    setfacl -m u:siakad-pi:r "$new"
fi
mv -f "$new" "$BACKUPS/env.gpg"
trap - EXIT
echo "Saved $BACKUPS/env.gpg. The Pi copies it with the next backup."
