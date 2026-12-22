# Backup copies on a Raspberry Pi

A Raspberry Pi at your place copies the VPS's nightly backup, so the data survives when the VPS is lost. SIAKAD does
not run on it: while the VPS is down nobody can use SIAKAD, and the Pi is what you restore from.

**Something is wrong with the VPS now?** Go to [If something goes wrong](#if-something-goes-wrong).

| File | Runs on | What it does |
| --- | --- | --- |
| `setup.sh` | the Pi, once | installs everything and starts the nightly run |
| `pull_backup.py` | the Pi, every night at 03:30 | copies the newest backup, checks it, removes old ones, reports to the VPS |
| `allow-pi.sh` | the VPS, once | lets the Pi read the backups and write its report, nothing else |
| `save-env.sh` | the VPS, once and after each change of `.env` | saves an encrypted copy of `.env` for the Pi |

The Pi keeps the 7 newest backups and one per week for the 4 weeks before those. It never deletes a backup because it
is gone on the VPS.

In the commands below, replace `siakad.mahadaly.ac.id` with your domain, `203.0.113.10` with the VPS's IP and
`2026-12-22_020000` with the backup you mean. If you log in to the VPS as another user than `root`, use that name.

# Setting it up

## 1. What you need

- A Raspberry Pi 4 or 5 with its power supply, preferably with a network cable. It must stay on at night; if it was
  off, it catches up when it starts.
- A **High Endurance** SD card. Size: at least **12 times one backup** (*Data & cadangan* → *Ukuran*), and at least
  32 GB. With 3 GB per backup: 64 GB.
- The VPS running a SIAKAD version that has the folder `deploy/pi` (run `deploy.sh` first).
- A locked place: the backups hold everyone's personal data and are **not encrypted** on the Pi.

## 2. Put the system on the SD card

On your Windows computer, with [Raspberry Pi Imager](https://www.raspberrypi.com/software/):

1. Choose your Pi, then **Raspberry Pi OS (other) → Raspberry Pi OS Lite (64-bit)**, then the SD card. Everything on
   the card is erased.
2. In the settings it offers: hostname `siakad-pi`, a user (this guide uses `pi`) with a strong password, your Wi-Fi if
   you do not use a cable, time zone `Asia/Jakarta`, and turn **SSH on**.
3. Write the card, put it in the Pi, and switch it on. The first start takes a few minutes.

## 3. Set up the Pi

From PowerShell on your computer, in the project folder:

```powershell
scp -r deploy/pi pi@siakad-pi.local:
```

```powershell
ssh pi@siakad-pi.local
```

If `siakad-pi.local` is not found, use the Pi's IP address from your router's list of devices. Then, on the Pi:

```bash
sudo apt-get update && sudo apt-get full-upgrade -y
sudo apt-get install -y unattended-upgrades
sudo VPS=siakad.mahadaly.ac.id bash pi/setup.sh
```

Use the domain, not the IP: then it still works when the VPS moves to another address. If SSH on the VPS is not on port
22, add `VPS_PORT=…` before `bash`.

It ends with **one long command for the VPS** and a fingerprint. Leave this window open.

## 4. Let the Pi in, on the VPS

Open a second PowerShell window, log in to the VPS (`ssh root@203.0.113.10`) and paste the command from the Pi:

```bash
sudo bash /var/www/siakad/current/deploy/pi/allow-pi.sh "ssh-ed25519 AAAA… siakad-pi-read" "ssh-ed25519 AAAA… siakad-pi-report"
```

**Compare the two fingerprints** (`SHA256:…`). If they differ, stop: the Pi is talking to another server.

Then save the server settings for the Pi:

```bash
sudo bash /var/www/siakad/current/deploy/pi/save-env.sh
```

It asks for a passphrase. **Write it down and keep it away from the VPS and the Pi**, e.g. in a password manager or on
paper in a safe. Without it the copy cannot be opened. `.env` holds the app key (without it two-factor logins stop
working), the CMS secrets and the Web Push keys; none of these are in a backup.

## 5. The first copy

On the Pi:

```bash
sudo systemctl start siakad-pull-backup
journalctl -u siakad-pull-backup -n 20
```

The first one can take long: it downloads a whole backup. The log then says `Copied 2026-12-22_020000.`

## 6. Check it

- On the Pi: `sudo ls /srv/siakad-backup /srv/siakad-backup/env` shows the backup and an `env-….gpg`.
- On the Pi: `systemctl list-timers siakad-pull-backup` shows the next run, about 03:30.
- In SIAKAD as Superadmin: **Data & cadangan** shows **Salinan di Raspberry Pi** as *Terbaru*.
- The next morning, look once more. After that SIAKAD warns you by itself when there is no new copy for 2 days.
- Do the [test restore](#test-restore-every-semester) once now. A backup is only proven when it has been restored.

# If something goes wrong

| What happened | What to do |
| --- | --- |
| The VPS does not answer | [A. Wait first](#a-the-vps-is-down-for-a-while); nothing is lost yet |
| SIAKAD works, but data is wrong or deleted | [B. Restore a backup](#b-the-data-is-damaged) |
| The VPS or its disk is gone, or you were hacked | [C. A new VPS](#c-the-vps-is-gone) |

In B and C, everything entered **after the chosen backup is lost** and must be entered again (payments too: compare with
the receipts and the bank statement).

## A. The VPS is down for a while

1. Check whether only your own connection is down: open the site on a phone with mobile data.
2. Look at the provider's status page and control panel; restart the VPS there if it hangs.
3. When it is back, open SIAKAD. **Do not restore**: the data on the VPS is newer than on the Pi.

Go to C only when the provider says that the server or its disk is lost, or when it takes longer than you can wait. Once
people work on a new server, do not use the old one again.

## B. The data is damaged

1. **Choose the backup**: the newest one from *before* the damage. The VPS keeps 30 days itself: if it is listed in
   *Data & cadangan*, press **Pulihkan** there, and you are done. The steps below are for a backup that is only on the
   Pi.
2. On the Pi, see what there is and send it to the VPS:

   ```bash
   sudo ls /srv/siakad-backup
   sudo tar -C /srv/siakad-backup -cf - 2026-12-22_020000 | ssh root@203.0.113.10 "tar -xf -"
   ```

3. On the VPS, put it with the other backups. If you set `BACKUP_PATH` in `.env`, use that folder.

   ```bash
   sudo mv ~/2026-12-22_020000 /var/www/siakad/shared/storage/app/backups/
   sudo chown -R www-data:www-data /var/www/siakad/shared/storage/app/backups/2026-12-22_020000
   sudo chmod -R u=rwX,go=rX /var/www/siakad/shared/storage/app/backups/2026-12-22_020000
   ```

4. In SIAKAD: **Data & cadangan → Pulihkan** next to it. If you cannot log in, on the VPS:

   ```bash
   cd /var/www/siakad/current
   sudo -u www-data php artisan siakad:restore 2026-12-22_020000
   ```

SIAKAD checks the backup, saves the current state first (so this can be undone), and is offline for some minutes.
Afterwards everyone logs in again.

## C. The VPS is gone

Take your time with each step. You need the Pi, the passphrase of the `.env` copy, and access to the domain's DNS.

1. **A new VPS** with Ubuntu 24.04. Follow [deploy/README.md](../README.md) steps 1 to 3: point the domain at the new
   IP, run `server-setup.sh`, add the new deploy key on GitHub.
2. **Send the backup and `.env` from the Pi** to the new VPS (choose the newest of each; after a hack, one from before
   it):

   ```bash
   sudo ls /srv/siakad-backup /srv/siakad-backup/env
   ssh-keygen -R siakad.mahadaly.ac.id
   sudo tar -C /srv/siakad-backup -cf - 2026-12-22_020000 | ssh root@203.0.113.10 "tar -xf -"
   sudo cat /srv/siakad-backup/env/env-2026-12-01_090000.gpg | ssh root@203.0.113.10 "cat > env.gpg"
   ```

3. **On the new VPS, put the old settings back.** Only the database password stays that of the new server:

   ```bash
   gpg --decrypt ~/env.gpg > ~/env-old
   new=$(sudo grep '^DB_PASSWORD=' /var/www/siakad/shared/.env)
   sed -i "s|^DB_PASSWORD=.*|$new|" ~/env-old
   sudo install -m 0640 -o www-data -g www-data ~/env-old /var/www/siakad/shared/.env
   rm ~/env-old ~/env.gpg
   sudo grep -E '^(APP_URL|BACKUP_PATH)=' /var/www/siakad/shared/.env
   ```

   If `BACKUP_PATH` names a disk that the new server does not have, empty it with
   `sudo nano /var/www/siakad/shared/.env`. After a hack, ask the CMS team for new secrets as well.
4. **Install SIAKAD**: [deploy/README.md](../README.md) step 5, only the first block (`git clone`, `deploy.sh`). Do
   **not** create a Superadmin and do not load demo data: the accounts are in the backup.
5. **Put the backup in place and restore it:**

   ```bash
   sudo mv ~/2026-12-22_020000 /var/www/siakad/shared/storage/app/backups/
   sudo chown -R www-data:www-data /var/www/siakad/shared/storage/app/backups/2026-12-22_020000
   sudo chmod -R u=rwX,go=rX /var/www/siakad/shared/storage/app/backups/2026-12-22_020000
   cd /var/www/siakad/current
   sudo -u www-data php artisan siakad:restore 2026-12-22_020000
   ```

6. **nginx, HTTPS and the queue worker**: [deploy/README.md](../README.md) steps 6 and 7. Skip step 8: the Web Push keys
   came with `.env`.
7. **Check**: log in as Superadmin, open some mahasantri, a bill with payments, and an uploaded file.
8. **Let the Pi use the new server.** On the Pi:

   ```bash
   sudo rm /etc/siakad-backup/known_hosts
   sudo VPS=siakad.mahadaly.ac.id bash pi/setup.sh
   ```

   Then steps 4 and 5 of the setup above. The Pi keeps the old backups.

# Test restore, every semester

On a computer with PostgreSQL 17, such as the Windows computer SIAKAD is developed on. It uses a separate database, so
nothing in use is touched.

```powershell
ssh pi@siakad-pi.local "sudo tar -C /srv/siakad-backup -cf uji.tar 2026-12-22_020000 && sudo chown pi uji.tar"
```

```powershell
scp pi@siakad-pi.local:uji.tar .
```

```powershell
tar -xf uji.tar
```

```powershell
createdb -h 127.0.0.1 -U postgres siakad_uji
```

```powershell
pg_restore -h 127.0.0.1 -U postgres --no-owner --exit-on-error -d siakad_uji 2026-12-22_020000/database.dump
```

```powershell
psql -h 127.0.0.1 -U postgres -d siakad_uji -c "select (select count(*) from students) students, (select count(*) from bills) bills, (select count(*) from payments) payments"
```

It passes when `pg_restore` prints no error, the three numbers are the same as under `tables` in
`2026-12-22_020000/manifest.json`, and `files.zip` opens and shows the uploaded files. Then clean up; these are
everyone's personal data:

```powershell
dropdb -h 127.0.0.1 -U postgres siakad_uji
```

```powershell
Remove-Item -Recurse uji.tar, 2026-12-22_020000
```

```powershell
ssh pi@siakad-pi.local "rm uji.tar"
```

# Looking after it

| | On the Pi, unless it says otherwise |
| --- | --- |
| What the last runs said | `journalctl -u siakad-pull-backup -n 50` |
| Copy now | `sudo systemctl start siakad-pull-backup` |
| "Start request repeated too quickly" | it failed 9 times: fix the cause, then `sudo systemctl reset-failed siakad-pull-backup` and start it again |
| Keep more or fewer backups | `DAILY` and `WEEKLY` in `/etc/siakad-backup/config` |
| Free space | `df -h /srv/siakad-backup` |
| A new version of these scripts | copy the folder again (step 3) and run `setup.sh` again |
| `.env` changed on the VPS | on the VPS: `save-env.sh` again (*Data & cadangan* reminds you) |
| The Pi is lost or stolen | on the VPS: `sudo bash /var/www/siakad/current/deploy/pi/allow-pi.sh --remove` |

**What the messages mean**

| Message | Meaning |
| --- | --- |
| `Permission denied (publickey)` | `allow-pi.sh` was not run on this VPS, or with other keys |
| `Host key verification failed` | the VPS was reinstalled (then: C, step 8), or it is another server |
| `Connection timed out` | the VPS or the internet connection is down, or the wrong port |
| `Not enough space on the card` | lower `DAILY` or `WEEKLY`, or use a larger card |
| `does not match its checksum` | fetched again by itself; if it repeats, make a new backup on the VPS |
| `The VPS made no backup since …` | the daily backup on the VPS stopped: deploy/README.md, *Troubleshooting* |

**The SD card broke.** Put in a new card and do the setup again from step 2; `allow-pi.sh` replaces the old keys. Only
the older backups are lost.

**Moving to a USB SSD later.** Mount the disk (say at `/mnt/ssd`, in `/etc/fstab` with `nofail`), then:

```bash
sudo systemctl stop siakad-pull-backup.timer
sudo rsync -a /srv/siakad-backup/ /mnt/ssd/siakad-backup/
sudo sed -i 's|^STORE=.*|STORE=/mnt/ssd/siakad-backup|' /etc/siakad-backup/config
sudo VPS=siakad.mahadaly.ac.id STORE=/mnt/ssd/siakad-backup bash pi/setup.sh
```

Use a folder on the disk, as here, not the disk itself: when it is not connected, the run then says so instead of
filling the SD card.
