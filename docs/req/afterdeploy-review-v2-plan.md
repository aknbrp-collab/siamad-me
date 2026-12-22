# After-deploy review v2 plan

Source: `docs/req/afterdeploy-review-v2.md`. Answers given on 2026-12-22 are recorded as decisions D68–D75.
Changed the same day: the Raspberry Pi **only stores backups**; it does not run SIAKAD (D72).

## What I found

**LPPPK: final answer to the CMS**
- **The step exists, but it is easy to miss.** Write the answer → *Ajukan persetujuan* → two other muhadhir
  approve → SIAKAD sends it to the CMS (v5 D30). It is on the question page (**LPPPK → Tanya Hukum → a
  question**). The discussion room only has a small button, *Question and answer*, and says nothing about the
  answer or its state.
- **Admin, Superadmin and the academic monitor see no form at all.** Only an active muhadhir can write. The page
  does not say so, so for everyone else the step looks missing.
- **An approved answer can get stuck.** If the CMS settings are empty when the second approval is given,
  `SendLegalAnswer` stops without an error. The answer stays *Disetujui, sedang dikirim* for ever, and *Kirim
  lagi* only appears when there is an error. A restore has the same effect, because it empties the queue.

**Raspberry Pi**
- The VPS already makes a full backup every night at 02:00 (`siakad:backup`: database, files, checksums), and
  `siakad:restore` can put one back, also into a new server. What is missing is a copy away from the VPS, and
  knowing when that copying stops working.
- **The backup does not hold `.env`.** Two-factor login needs the same `APP_KEY`; a new VPS also needs the CMS
  secrets and the Web Push keys. If the VPS is lost, these are lost with it.
- `manifest.json` is written last, so a backup folder that has one is complete. Its checksums let the Pi check a
  copy without PHP or PostgreSQL.

## Decisions

### LPPPK

- **D68 Who writes the final answer (answer: also Admin and the monitor).** Every active muhadhir, Admin,
  Superadmin and the academic monitor may write the final answer, ask for approval, send it back to draft, start a
  correction and send again. Mahasantri discuss and can read the answer and its state.
- **D69 Approvals (answer: two, as now).** Two **muhadhir** other than the writer. Admin and the monitor cannot
  approve, unless they are also an active muhadhir. As today, the last person to save the draft is the writer.
- **D70 The final answer is part of the discussion room.**
  - A Tanya Hukum room shows the question on top and four stages: **Diskusi → Jawaban akhir → Persetujuan →
    Terkirim ke website**, with the current one marked and what it waits for ("1 dari 2 persetujuan").
  - One main button for the next thing this person can do: *Tulis jawaban akhir*, *Lanjutkan draf*,
    *Setujui*, or *Kirim lagi*. Someone who can do nothing now sees who can.
  - The writing form stays on the question page, which gets the same stages and a link back to the room.
  - When the answer is sent, the people who wrote in the discussion are notified. The room stays open.
- **D71 No answer gets stuck.** When the CMS is not set up or did not take the answer, the page says so in words,
  and *Kirim lagi* appears for every approved answer that has not been sent. The daily CMS check also queues
  approved answers that were never sent.

### Raspberry Pi

- **D72 Store only (answer).** Every night the Pi copies the newest VPS backup and checks it. SIAKAD, PHP and
  PostgreSQL are not installed on it. While the VPS is down nobody can use SIAKAD; the Pi is what you restore from.
  - The most you can lose is the time since the last backup (up to a day).
- **D73 The Pi fetches; the VPS never connects to the Pi.**
  - Over SSH with its own key, which may only read the backups folder (`rrsync -ro`), so no port has to be opened at
    your place, and a stolen Pi key cannot change or delete anything on the VPS.
  - At 03:30, and again when it is switched on if it was off at that time. Failed attempts are retried.
- **D74 What the Pi keeps.**
  - The **7 newest** good backups, and one per week for the **4 weeks** before that, for damage noticed late. Both
    numbers can be changed.
  - Backups deleted on the VPS are **not** deleted on the Pi, and the Pi removes an old one only after a new one has
    been copied and checked. If the VPS stops making backups, the Pi keeps what it has.
  - A copy that is incomplete or fails its checksum is not counted as good, and is fetched again.
  - A copy of the VPS `.env`, encrypted with a passphrase you choose. You make it once by hand, and again whenever
    `.env` changes. Keep the passphrase somewhere other than the Pi and the VPS.
- **D75 Knowing that it works.** After each run the Pi leaves a small report on the VPS, with a second key that can
  only write there. **Data & cadangan** shows *Salinan Raspberry Pi: terakhir berhasil …*, and Superadmins are
  notified when there has been no good copy for 2 days.

**SD card.** One download a night is light work for a card. Use a *High Endurance* one, large enough for about 12
times one backup (11 kept, and room for the next). The script stops with a clear message before the card is full. A
USB SSD is still safer and can replace it later. The backups hold everyone's personal data and are not encrypted on
the Pi: keep it in a locked place.

## Steps

### Step 1 — Final answer in LPPPK (medium) — done 2026-12-22
- `ManageLegalQuestions`: one rule for who may write (D68) and one for who may approve (D69), used by the pages
  and the API; the stages of a question in one place; new questions also notify Admin and the monitor.
- The room and the question page: stages, main button, who can act (D70); *Kirim lagi*, clear CMS messages and the
  daily check (D71); notification when sent.
- API: the `can` flags follow the new rule, plus `can.resend` and `stage`; docs/API.md and the OpenAPI export.
- Tests: Admin and monitor write but cannot approve; mahasantri cannot write; CMS not set up; stuck answers; the
  room for each role. Guides (muhadhir, mahasantri, admin), DESIGN, UAT.

### Step 2 — The Pi's copy script and access (medium) — done 2026-12-22
- `deploy/pi/pull_backup.py` (Python, which is on every Raspberry Pi OS, instead of a shell script): find the newest
  complete backup, check free space, copy it, check the checksums, keep 7 daily and 4 weekly, write the report;
  nothing to do when it already has that backup.
- `deploy/pi/setup.sh` for Raspberry Pi OS Lite or Ubuntu Server: rsync, the two keys, the nightly timer (again every 15
  minutes when it fails, at most 8 times).
- `deploy/pi/allow-pi.sh` for the VPS: a user for the Pi that can read the backups and write its report, nothing else;
  `--remove` shuts the Pi out.
- `deploy/pi/save-env.sh` for the VPS: puts the encrypted `.env` next to the backups, so the Pi takes it along by itself.
  The Pi keeps every version.
- Tested between two folders: a new backup, a broken-off copy, a damaged file, a full card, old ones removed, backups
  missing on the VPS. On this computer with a stand-in for rsync; GitHub Actions (job `pi`) uses the real rsync and
  rrsync. The three shell scripts have not run on a real Pi or VPS yet (Step 5).

### Step 3 — The VPS shows the Pi's copy (small) — done 2026-12-22
- *Data & cadangan*: last good copy, last error, free space; the notification after 2 days. Shown only when a Pi
  is set up. It also says when the `.env` copy is missing or old. Not in the API, where backups are left out (D41).
  Tests.

### Step 4 — Guide (small) — done 2026-12-22
- `deploy/pi/README.md`, step by step from an empty SD card, with three runbooks:
  - **The VPS is down for a short time:** wait; nothing to restore.
  - **The VPS data is damaged:** choose a day, copy that backup from the Pi to the VPS, restore.
  - **The VPS is gone:** a new VPS with the deploy kit, `.env` and the backup from the Pi, DNS.
- A test restore each semester on another computer; OPERATIONS.md, DESIGN, UAT.

### Step 5 — Try it for real (you, with my help)
- Set up the Pi with the guide, let it run for two nights, then restore one of its backups into a test database. I
  cannot test on a Raspberry Pi from here, so this step is what proves the kit works.

**Order.** Step 1 stands alone. Steps 2 → 3 → 4 → 5 build on each other. Deploy the VPS after Step 1, and again after
Step 4.

## What you need
- The Pi, a High Endurance card (tell me the size of one VPS backup, shown on *Data & cadangan*, so we can choose the
  size), network by cable if possible, and a place where it stays on.
- For Tanya Hukum: at least two active muhadhir besides the writer who use SIAKAD, and the CMS settings filled in on
  the VPS (`CMS_WEBHOOK_URL`, `CMS_WEBHOOK_SECRET`, `SIAKAD_API_KEY`).
