#!/usr/bin/env bash
#
# Set up a Raspberry Pi (Raspberry Pi OS Lite 64-bit or Ubuntu Server) that keeps copies of SIAKAD's backups.
# SIAKAD itself is not installed here; see docs/req/afterdeploy-review-v2-plan.md D72-D75.
#
# Usage on the Pi, with the deploy/pi folder copied to it:
#
#   sudo VPS=siakad.mahadaly.ac.id bash pi/setup.sh
#
# It ends with one command to run on the VPS (allow-pi.sh). After that:
#
#   sudo systemctl start siakad-pull-backup && journalctl -u siakad-pull-backup -n 20
#
# Options (environment variables):
#   VPS=...          the VPS's domain or IP (required)
#   VPS_PORT=22      its SSH port
#   STORE=...        where the backups go (default /srv/siakad-backup; e.g. a folder on a USB SSD)
#   TIMEZONE=...     default Asia/Jakarta
#
# Safe to run again: keys, the config and the backups are kept.

set -euo pipefail

VPS=${VPS:-}
VPS_PORT=${VPS_PORT:-22}
STORE=${STORE:-/srv/siakad-backup}
TIMEZONE=${TIMEZONE:-Asia/Jakarta}
RUN_AS=siakad-backup
ETC=/etc/siakad-backup
HERE=$(cd "$(dirname "$0")" && pwd)

step() { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }

[[ $EUID -eq 0 ]] || { echo "Run as root: sudo VPS=... bash $0" >&2; exit 1; }
[[ $VPS =~ ^[A-Za-z0-9.-]+$ ]] || { echo "Give the VPS's domain or IP: sudo VPS=siakad.example.ac.id bash $0" >&2; exit 1; }
[[ $VPS_PORT =~ ^[0-9]+$ ]] || { echo "VPS_PORT must be a number." >&2; exit 1; }
[[ $STORE == /* && $STORE != *[[:space:]]* ]] || { echo "STORE must be a full path without spaces." >&2; exit 1; }
[[ -f $HERE/pull_backup.py ]] || { echo "pull_backup.py must be next to this script." >&2; exit 1; }

step "Packages, timezone ($TIMEZONE), clock sync"
export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get install -yq rsync openssh-client python3
timedatectl set-timezone "$TIMEZONE"
timedatectl set-ntp true

step "User $RUN_AS and the backup folder $STORE"
id "$RUN_AS" >/dev/null 2>&1 || useradd --system --user-group --home-dir "$ETC" --no-create-home --shell /usr/sbin/nologin "$RUN_AS"
install -d -m 0700 -o "$RUN_AS" -g "$RUN_AS" "$STORE"
install -d -m 0750 -o root -g "$RUN_AS" "$ETC"

step "Two SSH keys: one that only reads backups, one that only writes the report"
for key in read report; do
    if [[ ! -f $ETC/$key ]]; then
        ssh-keygen -q -t ed25519 -N '' -C "siakad-pi-$key" -f "$ETC/$key"
    fi
    chown "$RUN_AS:$RUN_AS" "$ETC/$key"
    chmod 0400 "$ETC/$key"
done

if [[ ! -s $ETC/known_hosts ]]; then
    ssh-keyscan -T 15 -p "$VPS_PORT" -t ed25519 "$VPS" > "$ETC/known_hosts.new" 2>/dev/null || true
    [[ -s $ETC/known_hosts.new ]] || { rm -f "$ETC/known_hosts.new"; echo "No SSH answer from $VPS port $VPS_PORT." >&2; exit 1; }
    mv "$ETC/known_hosts.new" "$ETC/known_hosts"
fi
chmod 0644 "$ETC/known_hosts"

step "The config ($ETC/config)"
if [[ -f $ETC/config ]]; then
    echo "Kept the existing config."
else
    ssh_with() {
        echo "ssh -p $VPS_PORT -i $ETC/$1 -o IdentitiesOnly=yes -o BatchMode=yes -o ConnectTimeout=20 -o ServerAliveInterval=30 -o StrictHostKeyChecking=yes -o UserKnownHostsFile=$ETC/known_hosts"
    }
    cat > "$ETC/config" <<CONFIG
# Copies of SIAKAD's backups (deploy/pi/pull_backup.py)
SOURCE=siakad-pi@$VPS:
SSH=$(ssh_with read)
REPORT_TARGET=siakad-pi@$VPS:
REPORT_SSH=$(ssh_with report)
STORE=$STORE

# Kept: the newest DAILY backups, and one per week for WEEKLY weeks before those.
DAILY=7
WEEKLY=4
CONFIG
    chmod 0644 "$ETC/config"
fi
# Another STORE than the first time would be ignored by the kept config.
grep -qx "STORE=$STORE" "$ETC/config" || { echo "STORE in $ETC/config differs from $STORE: change it there, and run this again." >&2; exit 1; }

step "The nightly run (03:30, or when the Pi is switched on after that)"
install -m 0755 "$HERE/pull_backup.py" /usr/local/bin/siakad-pull-backup
cat > /etc/systemd/system/siakad-pull-backup.service <<UNIT
[Unit]
Description=Copy the newest SIAKAD backup from the VPS
Wants=network-online.target
After=network-online.target
# A failed run is tried again every 15 minutes, at most 8 times.
StartLimitIntervalSec=6h
StartLimitBurst=9

[Service]
Type=oneshot
User=$RUN_AS
ExecStart=/usr/local/bin/siakad-pull-backup
Restart=on-failure
RestartSec=15min
UMask=0077
Nice=10
NoNewPrivileges=yes
PrivateTmp=yes
ProtectHome=yes
ProtectSystem=strict
ReadWritePaths=-$STORE
UNIT
cat > /etc/systemd/system/siakad-pull-backup.timer <<'UNIT'
[Unit]
Description=Copy the newest SIAKAD backup every night

[Timer]
OnCalendar=*-*-* 03:30
Persistent=true
RandomizedDelaySec=5min

[Install]
WantedBy=timers.target
UNIT
systemctl daemon-reload
systemctl enable --now siakad-pull-backup.timer

cat <<DONE

$(printf '\033[1;32m')The Pi is ready.$(printf '\033[0m') One step left, on the VPS:

  sudo bash /var/www/siakad/current/deploy/pi/allow-pi.sh \\
    "$(cat "$ETC/read.pub")" \\
    "$(cat "$ETC/report.pub")"

It prints the VPS's SSH fingerprint. It must be the same as this one:
  $(ssh-keygen -lf "$ETC/known_hosts" | awk '{print $2}')

Then make the first copy, here on the Pi:

  sudo systemctl start siakad-pull-backup && journalctl -u siakad-pull-backup -n 20
DONE
