# SIAKAD Mahad Aly — UAT checklist

User acceptance testing with the institution's real staff and a copy of real data. Each person works
through their role's list with the matching guide in [`panduan/`](panduan/README.md) and notes anything
that is wrong, unclear or missing. Run it on a staging copy, not the live server.

**Before starting:** `php artisan migrate:fresh --force` on staging (no demo seed), create the first
Superadmin with `php artisan siakad:superadmin`, then let the testers build everything below through
the app, using a real class and real fee amounts. Take a `php artisan siakad:backup` before and after.

Mark each line ✅ / ❌ and write the problem next to ❌.

## Every role (v7 appearance)
- [ ] On a computer with a short window, the menu scrolls while the theme switch and your name stay at the bottom of the sidebar
- [ ] A button that asks first (e.g. Hapus draf, Hapus pertemuan) opens a dialog instead of the browser's box: red for removing, Batal / Escape / clicking outside cancels, Ya, lanjutkan goes ahead; also in dark mode and on a phone

## Superadmin
- [ ] Data & cadangan → Hapus data (on a test server): tick Data orang; Akademik, Keuangan, Surat and Artikel are ticked as needed; the summary lists the counts; a wrong password or phrase is refused; with HAPUS DATA a backup appears, then the mahasantri, muhadhir and wali are gone while study programs, subjects and settings stay; restoring that backup brings everything back
- [ ] Data & cadangan → Pulihkan on a recent backup (on a test server): the check says it is complete; a wrong password or phrase is refused; with PULIHKAN the page shows the steps, SIAKAD is offline meanwhile, then asks everyone to sign in again; the data is as in the backup; a backup of the state before appears in the list. Upload a downloaded backup .zip under Pulihkan dari berkas: it joins the list; any other zip is refused
- [ ] Data & cadangan: Buat cadangan sekarang; the page shows it running, then the new backup (Manual, your name, records, size); download it (one .zip with database.dump, files.zip, manifest.json); delete it; a daily backup has no delete button; an Admin cannot open the page
- [ ] Data & cadangan with a Raspberry Pi: the box shows the newest copy as *Terbaru*; unplug the Pi for 2 days: the box says since when nothing was heard, and the Superadmin gets a notification
- [ ] Raspberry Pi (deploy/pi/README.md): set it up, let it run two nights, then do the test restore from one of its copies; the row counts are those in manifest.json
- [ ] Create accounts for Admin, Admin Keuangan and Pemantau Akademik; each logs in and must change the temporary password
- [ ] Give one muhadhir the Pemantau Akademik role; they get the role picker and can switch roles
- [ ] Confirm an Admin cannot reset that muhadhir's password
- [ ] The dashboard shows no "Unggah berkas tidak berfungsi" warning; on Templates, Unggah pengganti with a wrong file shows the reason under the field
- [ ] In Identitas, fill in the institution details and upload the institution logo and the name in Arabic calligraphy; Pratinjau kop surat shows the letterhead
- [ ] In Tampilan aplikasi, set the app name and short name, a welcome title and text, upload the app logo, a separate app icon and a login background; check the browser tab, the sidebar, the login page (log out) and, on a phone, the installed app's name and icon; a KHS PDF still shows the institution
- [ ] In Tanda tangan & stempel, add the Mudir and the Bendahara with their signature images and two stamps; set the transcript to the Mudir + institution stamp and the receipt to the Bendahara + finance stamp
- [ ] As Admin, print a transcript with images, then without (blank space for a wet signature), then signed by someone else; as a mahasantri, print it and get the default
- [ ] Set the payment rules; switch light / dark / system and check the pages you use in dark mode
- [ ] Find a change in the Audit log (who, old → new)
- [ ] Turn maintenance mode on with a reason: the English banner shows on staff pages (not for muhadhir/mahasantri); as Admin, add a previous academic year (both semesters closed) and place mahasantri in a class there; turn it off: the semester is read-only again; the session lists the changes

## Admin
- [ ] Previous-year data → Nilai akhir with the grade scale emptied: every row is refused (set the scale first). After changing the grade scale, the page shows how many imported grades differ (e.g. E → B+: 480); Terapkan skala nilai (maintenance mode on) changes them; KHS and IPS follow; grades with a letter from the archive and grades entered in class stay
- [ ] Templates → Cetakan: download the KHS starting file, change it in Word (keep the placeholders), upload it; a KHS now prints from it (PDF with LibreOffice, else Word); Gunakan bawaan returns to the built-in PDF. The same for transcript, exam card, receipt (only verified ones), cash report and dispensation request
- [ ] Ujian → a period → Peserta: a mahasantri's dispensation request shows as "Diminta" (opens the letter); Dispensasi fills the note with the reason; after saving, the mahasantri sees "Disetujui"
- [ ] Student pickers (bimbingan group, semester placement, wali, scholarship, activity, LPPPK moderation) list every active mahasantri before anything is typed; class, "Belum punya kelas", Putra/Putri and search narrow the list; "Muat lagi" shows the next 50
- [ ] Study program, classes, subjects, grade scale, academic year
- [ ] Import the real mahasantri list from Excel (check the error rows, then import); hand out the credentials sheet
- [ ] Mahasantri → Login belum dipakai (n): with a study program chosen, the count follows; Atur ulang dan unduh downloads a sheet for those only; a new password logs in (and must be changed); a mahasantri who already set their own password is not in the sheet and still logs in
- [ ] Import the subject list from Excel (no credentials sheet); an existing code is refused
- [ ] Letters: enter the institution's numbering format and the starting number of this year (Jenis surat), check the example; adjust the templates; write a Surat Tugas and an undangan, print one with and one without signature images; cancel one with a reason (the next letter does not reuse its number)
- [ ] Record an incoming letter with a scan and a disposition; mark it done; export the agenda to Excel
- [ ] With maintenance mode on, add the previous academic year; in Data tahun sebelumnya import its class placements, then its final grades; open a mahasantri's KHS and transcript (IPK includes them); correct one grade with a reason; turn maintenance off: the pencil buttons disappear
- [ ] Add muhadhir and wali santri; link a wali to two siblings
- [ ] Classes per semester level, Putra and Putri; placing a mahasantri in a class of the other gender is refused
- [ ] Place mahasantri in classes; add course offerings with muhadhir and schedules; activate the semester
- [ ] Try to book a muhadhir, a class and a room twice at the same time (refused); print the timetable of a class
- [ ] Add putra and putri exam rooms and a UTS period; schedule the exams (a clashing class or invigilator is refused; two classes may share a room); choose the period's rooms and shuffle the seats once: each mahasantri has the same room and seat on every exam; publish
- [ ] As a mahasantri with an unpaid bill, open Kartu ujian (not printable; the bill is named); grant a dispensation as Admin and print the card (the letter is on it)
- [ ] Open the next semester: copying rosters moves everyone up one semester into the same-gender class
- [ ] Verify and reject an uploaded document (the owner sees the note)
- [ ] Verify a cash handover (reject one payment in it) and a transfer
- [ ] Assign a pembimbing akademik to a class of mahasantri; change one mahasantri's supervisor (the old one stays in the history)
- [ ] Close the semester; check that it is read-only
- [ ] A mahasantri who retook a subject: the transcript lists it once with the best grade and the IPK counts only that; the old semester's KHS is unchanged

## Admin Keuangan
- [ ] Biaya: set a monthly fee to 5 months per semester and Pendaftaran to maks. 3 angsuran; Buat tagihan shows "(5 bulan)" at rate × 5; bills already made keep their months and limits
- [ ] Previous-year data → Tagihan & pembayaran for a semester whose bills were made with Buat tagihan: rows for bills without payments replace them (the old bill shows Batal, "Diganti data arsip"); a row for a bill with payments is refused with that bill's number
- [ ] Fee types and rates (one class-specific); copy rates to next year
- [ ] Award a scholarship; generate bills; check amounts against the manual calculation
- [ ] Beasiswa → Berlaku untuk: Biaya tertentu, tick SPP, 50%: the bill shows "Beasiswa: … (SPP)" for half of SPP only; per fee, SPP has half left and the other fees are whole. A fixed amount on two fees is shared over them; a mahasantri without the covered fee gets no discount; a fee added later is discounted only if covered; changing the scholarship's fees later leaves bills as they are
- [ ] Beasiswa → a recipient → Batalkan: a reason is required; the award stays listed as Dibatalkan with the reason, who and when; the bill grows by the discount (a paid bill becomes Dibayar sebagian, its payments stay); the mahasantri and wali get a notification; the quota place is free again and the same scholarship can be awarded again; not possible in a closed semester
- [ ] After billing, add a new fee with a class-specific rate and use "Add to existing bills": amounts follow the class rate, the 50% scholarship grows, a paid bill becomes partly paid, and running it again adds nothing
- [ ] Record cash and transfer payments; try breaking the rules (4th instalment, below Rp 200.000, overpaying)
- [ ] Payments per fee: on a bill with SPP (1 angsuran) and a monthly fee (3 angsuran), a payment of less than the SPP is refused (the last allowed payment must settle it); an amount covering SPP and part of the monthly fee pays SPP first; the receipt lists Rincian per fee; a rejected transfer frees its fees again; existing payments after the update still add up to the same paid and left per bill. A monthly fee below the minimum a month (e.g. Rp 100.000) can be paid one month at a time; half a month is refused
- [ ] Bill page → Catat pembayaran: tick two fees (each fills with what is left), set a monthly fee to 2 months (its amount follows), lower another fee's amount; Jumlah is the sum; a wrong amount shows its error under that fee; the payment list shows the fees of each payment. As Superadmin, ubah next to one fee changes only that fee's limit
- [ ] Hand over cash; print the provisional slip and, after verification, the official receipt
- [ ] Verify one transfer confirmation from a mahasantri and reject another with a reason
- [ ] Receive a cash handover from the putri payment collector and verify one of her transfers
- [ ] Unverified payments: cash not handed over, a handover and a transfer each show where they wait, with whom and for how many days; Remind notifies the holder once a day
- [ ] Cash book: add Kas and the bank account with their opening balance and set the defaults; record a cash payment into Kas, verify it, and see it in the Kas ledger; record an expense with a receipt photo, an infaq, and a deposit from Kas to the bank; void one entry with a reason; check the balances against the real ones
- [ ] Close the books through last month; an entry dated in it is refused (allowed only in maintenance mode); print the cash report for the semester with the Bendahara signature
- [ ] Rekap angsuran: pick a semester; Semua biaya shows each fee as paid / left and the total left (a waiting payment shows a clock); Jenis tagihan → a monthly fee shows one column per month (a bill made for fewer months shows grey cells), verified months ticked, waiting ones with a clock, an empty cell opens the bill; another fee shows paid, left and instalments used / allowed; the arrears from last semester match; filter a class and Putri; export to Excel and print (both follow the fee chosen)
- [ ] In maintenance mode, import last year's bills & payments and income & expenses (Data tahun sebelumnya); the semester's bills show lunas/sisa and the cash report includes them

## Muhadhir
- [ ] Write an article with a picture and caption; it shows above the text; publish it; on the website (CMS) the article shows the picture; change the picture: the website keeps the old one until the new version is published
- [ ] Dokumen mengajar: choose an RPS file, the Unggah button becomes active, the upload goes to the reviewer (v7: the button used to do nothing)
- [ ] Add meetings (one online) and take attendance
- [ ] Materials, an assignment with grading, a quiz with an essay question
- [ ] Grade components, enter scores by hand and by Excel import, copy assignment/quiz scores, finalise
- [ ] As pembimbing akademik: the supervisee list matches; open one supervisee's record; post in the group forum
- [ ] My documents: upload the S1 ijazah with its gelar, add another ijazah for S2; the same level twice is refused; the Admin sees "Ijazah S2 · institution · year · gelar"
- [ ] Classes: create "Putra A" starting in the next semester at Semester II; carry the class placements forward (each class keeps its mahasantri); activate the next semester and see "Semester II" become "Semester III" while last semester's KHS keeps the old class name
- [ ] Download the RPS and journal templates on the Dokumen tab: they open in Word with the letterhead, the class details and (journal) the meetings filled in
- [ ] As Admin, on Templates: download the mahasantri import template (green header, example row, Petunjuk sheet), upload a changed copy and see the import page download it; a copy without the nim column is refused; Use built-in restores it
- [ ] Bimbingan: in your writing group send a message with a file, reply to one, add a note, mute a mahasantri until tomorrow and lock the discussion; the mahasantri sees why they cannot post
- [ ] LPPPK: post in Penelitian, reply to a mahasantri's question (only they are notified), see unread counts on channels you never opened
- [ ] Articles: approve one mahasantri article and ask for changes on another (with a note); publish your own article directly, edit it and publish again
- [ ] Article categories: a draft saves without a category, but Kirim untuk ditinjau / Terbitkan asks for one (Kajian Hadits, Kajian Umum, Mozaik); approving, move a mahasantri article to another category: the author is told and the review shows "Dipindah ke …"; an article published before categories shows the reminder and cannot be sent again until it has one
- [ ] Superadmin → Integrasi CMS: "Jenis artikel yang dikirim" explains the setting (research: no category used; article: needs the CMS Artikel section). With a CMS on contract 1.3 and CMS_ARTICLE_TYPE=article, a published article arrives in its category
- [ ] With the CMS staging values in .env: publish an article, see "Diterima editor website" within a minute or two; after the CMS editor approves it, "Periksa status" shows the website link; withdraw it and it leaves the website
- [ ] Tanya Hukum (with the CMS staging values): forward a question from the CMS; it appears in LPPPK → Tanya Hukum with its discussion. Write the answer, ask for approval; two other muhadhir approve; the CMS shows it answered. Correct it after publication: the CMS holds the correction for its moderator
- [ ] Tanya Hukum room: as mahasantri see the question and its stage, without a button; as Admin press *Tulis jawaban akhir* and ask for approval (Admin cannot approve); as two muhadhir *Baca dan setujui*; the stage becomes *Terkirim ke website* and those who discussed are notified
- [ ] Fill the journal fields of a few meetings, print the journal, upload the RPS and the signed journal recap (Dokumen tab); after the Admin returns the RPS with a note, upload a new version
- [ ] Add the putri class of a subject at the same time, muhadhir and room as the putra class: SIAKAD asks "joint class or mistake"; choose joint class and see the badge, one timetable block, and one RPS for both. Another subject at that time is still refused
- [ ] Letters: download the Word starting point for Surat Keterangan Aktif on Templates, adjust the layout, upload it; issue a letter and open it (PDF with LibreOffice, else Word) with number, name and signature in place; replace the template and see the earlier letter unchanged
- [ ] As Admin: add an LPPPK channel, lock another; on Moderasi mute a mahasantri for a day with a reason (they can read, not post, and are told), close access for another (LPPPK disappears for them), then lift both
- [ ] As Admin: join the putra and putri classes of a subject taught together, accept one document and return another (Dokumen mengajar); the monitor sees the same list without the review buttons

## Petugas Pembayaran (a putri mahasantri)
- [ ] Switch to the role; only putri bills are listed; a putra bill cannot be opened
- [ ] Record a cash and a transfer payment; hand the cash over; nothing can be verified from this role
- [ ] Rekap angsuran lists only putri mahasantri, with no Putra/Putri filter

## Pemantau Akademik
- [ ] Dashboard shows the right attendance percentages and the below-minimum list
- [ ] Record pesantren activities; the wali sees them, the KHS does not
- [ ] Evaluasi muhadhir: see the results and comments of a class with 3+ answers, and nothing for a class with fewer; export to Excel; no setup tab

## Mahasantri (on a phone)
- [ ] With the semester bill not paid off: Tagihan → Tulis permohonan dispensasi, write the reason, Cetak surat shows the kop, your data, your bills, the reason and an empty place for the Mudir; the wali sees it on their Tagihan
- [ ] First login, password change, document upload (also a 3–9 MB scan; a file over 10 MB is refused with a clear message); the ijazah asks for level, school and graduation year
- [ ] Join an online meeting, submit an assignment, take the quiz until the time runs out
- [ ] KHS and transcript (and PDFs) after grades are final; bills with pending and verified payments
- [ ] Pay a bill by transfer and send the confirmation with a photo of the receipt
- [ ] Request a Surat Keterangan Aktif Kuliah; after the Admin issues it, download it from Surat saya
- [ ] Request a letter choosing the first letter type in the list (it must not say no letter was chosen)
- [ ] Artikel: write an article with a list and a quote, check the preview, send it for review; after a muhadhir asks for changes, revise and send again; after two approvals it shows Published
- [ ] Evaluasi muhadhir (period open): the dashboard reminds you; evaluate one class (every statement needs a score); it shows Done and cannot be answered again. With "Wajib sebelum KHS", the KHS waits until all classes are evaluated
- [ ] Bimbingan: open your group from the menu (unread count shown), read the muhadhir's message, answer with a file; a message from someone else appears within seconds

## Wali santri (on a phone)
- [ ] Sees only their own children; switches child and semester
- [ ] Grades, attendance, activities, bills and receipts are correct and read-only

## Evaluasi muhadhir
- [ ] As Admin, copy the statements from the previous semester (or get the defaults), add one, turn one off, reorder; set the period from today for a week
- [ ] After three mahasantri answer a class, the results show averages, the 1–5 spread and comments; with two answers nothing shows
- [ ] Try to reword a statement that has answers: refused; turn it off instead
- [ ] After the period closes, the muhadhir sees their own classes only under Evaluasi saya

## Kritik & saran
- [ ] As a mahasantri, a wali and a muhadhir, each send a message (one anonymous); each sees it under "Pesan saya" as Baru
- [ ] As Admin: the menu count shows the new messages; filter by sender role and category; the anonymous one shows "Anonim", and searching the sender's name does not find it
- [ ] Set one to Diproses, reply to another; the senders are notified and see the status and reply; export to Excel
- [ ] As Superadmin, open the anonymous message and see the sender's name

## Notifications (any role)
- [ ] A new forum message, a new assignment and a confirmed transfer each show on the bell of the right people
- [ ] Clicking a notification opens the right page; "Tandai semua dibaca" clears the bell
- [ ] On the HTTPS server: turn on "Aktifkan notifikasi di perangkat ini" in Chrome and on an Android phone; a new forum message pops up with SIAKAD closed, and clicking it opens the notification
- [ ] On an iPhone (iOS 16.4+): add SIAKAD to the Home Screen, turn pop-ups on there, receive one
- [ ] Log out on a shared computer: the next notification for that person no longer pops up there
- [ ] With the scheduler running, an assignment due tomorrow and a bill due in 7 days send one reminder each

## Mobile app API (with a REST client or the app)
- [ ] `GET /api/v1/app` shows the app name and institution without logging in
- [ ] Log in as a mahasantri with a device name; `GET /me` with the token; log in again on a second "device"; both show under Pengaturan → Perangkat aplikasi; sign one out there and its token stops working
- [ ] An account with 2FA gets `two_factor_required`, then logs in with the code
- [ ] A new account with a temporary password can only change the password first; after the change other devices are signed out
- [ ] A muhadhir who is also pemantau switches with `X-Role`; a role they do not hold gets 403
- [ ] Profile: change the phone number and photo; the photo link opens without the token and stops working after 10 minutes
- [ ] Notifications list, mark one read, mark all read
- [ ] `/docs/api` opens for Superadmin and is refused for others (unless `API_DOCS_PUBLIC=true`)
- [ ] Mahasantri: dashboard, classes, one class with materials (open a file link), submit an assignment with a file, take a quiz (answers save one by one; it submits at the deadline), KHS and transcript with their PDFs, bills with a transfer confirmation and a receipt PDF, exam card, letter request, document upload, evaluation
- [ ] Wali: children list, each child's KHS, transcript, activities and bills; another student's id is refused
- [ ] Discussions: in a bimbingan group send a message with a file and a reply; the other side sees it by polling `after_id`; the lead hides a message, mutes and unmutes, locks; notes; an LPPPK channel shows unread counts
- [ ] Articles: a mahasantri writes and submits; two muhadhir approve and it is published (`can` follows each step); a muhadhir publishes directly; withdraw
- [ ] Tanya Hukum: draft, ask for approval, two other muhadhir approve (the drafter cannot); the answer is sent to the CMS
- [ ] Admin: add an academic year; add a class kuliah that clashes with another class of the same muhadhir and answer it as a joint class; place a mahasantri; schedule an exam, set rooms, seat and publish; add a mahasantri (temporary password shown once); return a document with a note; assign a supervisor; answer a letter request with a letter and open its PDF; record an incoming letter with a scan
- [ ] Pemantau: monitoring dashboard and teaching documents read; unlocking grades refused; record an activity; manage a bimbingan group
- [ ] Payments per fee (API): `GET /finance/bills/{id}` lists `fees`; record a payment with `allocations` (an error comes under that fee); `PUT /installments` with `fee_id` raises one fee; the grid with `fee` of a monthly fee shows months; a mahasantri's bill shows `fees` and `transfer.fees`
- [ ] Keuangan: add a fee rate (a duplicate is refused), preview and generate bills, award a scholarship; record cash and hand it over (the Admin counts it, not Keuangan); verify one transfer and reject another with a reason; record an expense with a receipt and a deposit to the bank; the ledger and the cash report PDF; Rekap angsuran
- [ ] Petugas Pembayaran: only putri bills; record cash and hand it over
- [ ] Superadmin: add a staff account (password once) and give it a second role; make a putri mahasantri Petugas Pembayaran; change a setting (a wrong value is refused), the identity and the app name; upload and remove the app logo; add a signatory and a stamp and set the transcript defaults; add a letter type; download a template; find the changes in the audit log
- [ ] Push (with FIREBASE_CREDENTIALS set and the app built for that project): sign in on a phone, allow notifications; a new assignment arrives as a push with SIAKAD closed and opens the right screen; sign the phone out under Perangkat aplikasi and the next notification no longer arrives there
- [ ] Muhadhir: classes; add a meeting with the journal and take attendance; share a material with a file; create an assignment, grade a submission and copy it to the grades; build a quiz with an essay, publish it and grade the essay; set components, enter scores, finalise; upload the RPS and open the templates and journal PDF; answer in the class forum and pin the thread; supervisees and their KHS (not bills)

## Sign-off
| Role | Tester | Date | Result |
| --- | --- | --- | --- |
| | | | |
