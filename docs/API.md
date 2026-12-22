# SIAKAD API (for the mobile app)

The API lets a mobile app do what each role does on the web. It is generated from the code: the full list
of endpoints, fields and errors is at **`/docs/api`** on the server (Superadmin, or anyone when
`API_DOCS_PUBLIC=true`) and in [`docs/api/openapi.json`](api/openapi.json) (OpenAPI 3.1, exported with
`php -d memory_limit=1G artisan scramble:export` after every API change). This file explains how the pieces fit together and
which screens of the app use which endpoints.

Decisions: v6 D37–D41 in [req/v6-plan.md](req/v6-plan.md).

## Basics

| | |
| --- | --- |
| Base URL | `{APP_URL}/api/v1` |
| Format | JSON (`Accept: application/json`); uploads as `multipart/form-data` |
| Login | `POST /auth/login` → `token`; then `Authorization: Bearer {token}` on every call |
| Role | `X-Role: student` (or `teacher`, `guardian`, `admin`, …) on every call by users with several roles; users with one role may leave it out |
| Language | Messages are in the server language (Indonesian) |
| Versions | Breaking changes go to `/api/v2`; `/api/v1` keeps working for one academic year after that (D40) |

**Same rules as the web.** The API calls the same Action classes as the pages, so validation, who may do
what, "zero overwriting", the audit log and notifications are identical. A role the user does not hold is
refused; a page a role cannot open on the web is refused in the API too.

**Tokens.** One token per device, named after the device (`device_name`, e.g. "Samsung A54"). A token
expires when the device has not been used for `SANCTUM_TOKEN_DAYS` (365). It ends when the user logs out on
that device, signs it out (app: `DELETE /auth/devices/{id}`; web: Pengaturan → Perangkat aplikasi), changes
the password (other devices), when the Admin resets the password, or when the account is deactivated.

## Errors

| HTTP | Body | When |
| --- | --- | --- |
| 401 | `{"message"}` | No or expired token. With `"code": "account_inactive"`: the account was deactivated (the token is deleted) |
| 403 | `{"message", "code"?}` | Not allowed. `code`: `role_not_held` (X-Role), `password_change_required` (temporary password: only `GET /me`, `PUT /password`, `POST /auth/logout` and `GET /app` work) |
| 404 | `{"message"}` | Not found, or not visible to this user |
| 422 | `{"message", "errors": {field: [messages]}}` | Validation. Login with 2FA: `"code": "two_factor_required"` |
| 429 | `{"message"}` | Too many requests: login 5 a minute per ID number and address, 60 a minute per token |

## Login flow

1. `GET /app` (no login): app name, logo, login texts and background, the institution.
2. `POST /auth/login` with `username` (NIM, NIDM, kode wali or staff ID), `password`, `device_name`,
   `platform` (`android`/`ios`/`web`/`other`).
3. If the answer is `422` with `code: "two_factor_required"`, ask for the 6-digit code and send the same
   login again with `code` (or `recovery_code`).
4. Keep `token` in the phone's secure storage. `user.must_change_password: true` → show "Ganti kata sandi"
   and call `PUT /password` before anything else.
5. `user.roles` has more than one role → let the user pick one (like "Pilih peran" on the web) and send it as
   `X-Role` from then on. `GET /me` with that header confirms `active_role`.
6. `PUT /auth/push-token` with the Firebase token of the device. `GET /app` says whether the server sends
   push messages (`push_enabled`). When it does, every notification also arrives as a Firebase message with
   `notification.title` / `body` and `data.link` (the page it is about), `data.notification_id` (mark it read
   with `POST /notifications/{id}/read`) and `data.tag` (grouped notifications replace each other). When it
   does not, poll `GET /notifications` when the app opens and every few minutes.

## Files

Photos and documents never come as paths. A response carries a **signed link** (`…_url`) that works
without the token and expires after 10 minutes; open it in the app or the phone's browser. Access is
checked again when it is opened, with the web rules. Ask for the item again for a fresh link. PDFs (KHS,
transcript, receipts, exam card, letters, cash report, dispensation request, teaching journal) and templates
(score import, RPS / jurnal) are downloaded the same way (D41). When the institution uploaded a Word template
for a printout (v7 D44) the link gives the PDF made from it, or a `.docx` when the server has no LibreOffice:
look at the `Content-Type`.

## Endpoints by screen

### All roles (Step 5)

| Screen | Endpoints |
| --- | --- |
| Splash / login | `GET /app`, `POST /auth/login` |
| Start, role picker | `GET /me` |
| Ganti kata sandi | `PUT /password` |
| Profil saya | `GET /profile` (fields and which are `editable` for the role), `PATCH /profile` (multipart for `photo`) |
| Notifikasi | `GET /notifications` (`?unread=1`, `meta.unread` for the badge), `POST /notifications/{id}/read`, `POST /notifications/read-all` |
| Perangkat | `GET /auth/devices`, `DELETE /auth/devices/{id}`, `POST /auth/logout` |
| Push | `PUT /auth/push-token` |

Notifications carry `link`, the SIAKAD page they are about (e.g. `/mahasantri/khs`); the app maps known
paths to its own screens and opens others on the web.

| Screen | Endpoints |
| --- | --- |
| Kritik & saran | `GET /feedback` (my messages, replies, categories), `POST /feedback` |

### Mahasantri (Step 6)

The mahasantri's own student id is in `GET /me` (`student.id`); records use it.

| Screen | Endpoints |
| --- | --- |
| Beranda | `GET /student/dashboard`: today's classes, assignments due in 7 days, open quizzes, amount owed, classes to evaluate, documents to upload, unread notifications |
| Jadwal, Kelas saya | `GET /student/classes` (timetable order; `day_of_week` 1 = Monday) |
| Kelas | `GET /student/classes/{id}`: meetings with my attendance and the link of online meetings, materials (`file_url`), assignments with my submission, quizzes with my attempts |
| Tugas | `POST /student/assignments/{id}/submission` (multipart `text`, `file`; replaceable until graded) |
| Kuis | `POST /student/quizzes/{id}/attempts` (start or continue), `GET /student/quiz-attempts/{id}`, `PUT /student/quiz-attempts/{id}/answers/{question}` (`answer`: option id, list of ids, or text) for each answer, `POST /student/quiz-attempts/{id}/submit`. Answers save at once; at `deadline_at` the attempt is submitted automatically. Correct answers are never sent; after submitting only the score |
| KHS | `GET /students/{id}/khs?semester=` (grades, attendance per subject, IPS, `pdf_url`; `waits_for_evaluation` when the evaluation must come first) |
| Transkrip | `GET /students/{id}/transcript` (`pdf_url`) |
| Tagihan | `GET /students/{id}/bills` (lines, `fees` with what is left and instalments of each, payments with the `fees` they paid, `receipt_url`, `transfer` with `open_amount`, `min_amount` and the `fees` a transfer pays in order, `bank_accounts`), `POST /bills/{id}/transfers` (multipart `amount`, `paid_on`, `reference`, `proof`; spread over the fees) |
| Kartu ujian | `GET /student/exams` (schedule, seat, eligibility per subject, `card_url` when eligible) |
| Surat saya | `GET /student/letters`, `POST /student/letter-requests` (`letter_type_id`, `purpose`) |
| Dispensasi | `GET /students/{id}/dispensation` (the mahasantri, their wali, staff: `can_request`, the request with `granted` and a signed `letter_url`), `POST /student/dispensation` (`reason`, 10 to 1000 characters; writing again replaces it) |
| Dokumen saya | `GET /documents`, `POST /documents/{id}` (multipart `file`; ijazah also `education_level`, `institution`, `graduation_year`) |
| Pembimbing akademik | `GET /student/supervision` |
| Evaluasi muhadhir | `GET /student/evaluations` (classes, statements, closing question), `POST /student/evaluations/{class}` (`scores`: {statement id: 1–5}, `comment`) |

| Forum kelas | `GET/POST /forums/class/{class}/threads`, `GET /forums/class/{class}/threads/{id}`, `POST …/{id}/posts` |

Bimbingan, LPPPK, articles and Tanya Hukum: see "Discussions, articles, Tanya Hukum" below.

### Wali santri (Step 6)

| Screen | Endpoints |
| --- | --- |
| Anak saya | `GET /guardian/children` (class, amount owed, photo) |
| Perkembangan akademik | `GET /students/{id}/khs`, `GET /students/{id}/transcript`, `GET /students/{id}/activities` |
| Tagihan | `GET /students/{id}/bills`, `POST /bills/{id}/transfers` |

A wali reaches only their own children; another student id gives 403.

### Muhadhir (Step 7)

Every class route starts with `/teacher/classes/{class}` and checks that the muhadhir teaches the class.

| Screen | Endpoints |
| --- | --- |
| Kelas saya, jadwal | `GET /teacher/classes?semester=` (timetable order, counts, grades final, joint classes) |
| Pertemuan dan presensi | `GET …/meetings` (meetings and the attendance summary per mahasantri), `POST …/meetings`, `PUT …/meetings/{id}` (with the journal: `material`, `method`, `journal_note`), `DELETE …/meetings/{id}` (only without attendance), `GET` / `PUT …/meetings/{id}/attendance` (`statuses`: {enrollment id: hadir/izin/sakit/alpa}, `notes`) |
| Materi | `GET …/materials`, `POST …/materials` (multipart `title`, `body`, `url`, `file`), `POST …/materials/{id}` (change), `DELETE …/materials/{id}` |
| Tugas | `GET …/assignments`, `POST`, `PUT …/assignments/{id}`, `DELETE`, `GET …/assignments/{id}/submissions`, `PUT …/assignments/{id}/submissions/{submission}/grade` (`score`, `feedback`), `POST …/assignments/{id}/copy-to-grades` |
| Kuis | `GET …/quizzes`, `POST`, `GET …/quizzes/{id}` (questions with correct options, attempts with answers), `PUT`, `DELETE`, `POST …/quizzes/{id}/questions`, `PUT`/`DELETE …/questions/{q}`, `PUT …/quizzes/{id}/publish` (`published`), `PUT …/quizzes/{id}/answers/{answer}/points` (essays), `POST …/quizzes/{id}/copy-to-grades` |
| Nilai | `GET …/grades` (components, scores, live final score and letter, `import_template_url`), `PUT …/grades/components` (weights add up to 100), `PUT …/grades/scores` ({enrollment id: {component id: score}}), `POST …/grades/import` (multipart `file`; `apply=1` to save), `POST …/grades/finalize` |
| Dokumen mengajar | `GET …/teaching-documents` (versions and reviews per RPS / jurnal, `template_url`, `journal_pdf_url`), `POST …/teaching-documents` (multipart `kind`, `file`) |
| Forum | `/forums/class/{class}/threads…` as above, plus `POST …/{id}/pin`, `POST …/{id}/lock`, `DELETE …/{id}`, `DELETE …/threads/posts/{post}` |
| Mahasantri bimbingan | `GET /teacher/supervisees` (class, attendance, IPK); their `GET /students/{id}/khs`, `/transcript`, `/activities` (not bills); the group forum `/forums/supervision/{teacher id}/threads…` |
| Dokumen saya | `GET /documents`, `POST /documents/{id}` (ijazah with `degree_title`) |

### Discussions, articles, Tanya Hukum (Step 8)

For mahasantri and muhadhir (and the staff who oversee). Access is checked per room and per article, as on
the web.

| Screen | Endpoints |
| --- | --- |
| Bimbingan, LPPPK | `GET /discussions?kind=bimbingan` or `lpppk` (rooms with `unread` and the latest message) |
| Ruang diskusi | `GET /discussions/{id}` (members, `moderator`, `cannot_post` with the reason), `GET /discussions/{id}/messages` (`after_id` to poll every few seconds while open, `before_id` to scroll back; reading marks the room read), `POST /discussions/{id}/messages` (multipart `body`, up to five `files[]`, `reply_to_id`), `DELETE …/messages/{m}`, `GET …/files`, `GET`/`POST …/notes`, `PUT`/`DELETE …/notes/{n}` |
| Moderasi ruang | `POST`/`DELETE …/members/{member}/mute` (`until` or null), `PUT …/lock` (`locked`) |
| Artikel saya | `GET /articles/mine`, `POST /articles` (`title`, `category`: `kajian-hadits`, `kajian-umum` or `mozaik`, needed to submit or publish; `summary`, `body` in Markdown, `keywords` comma separated), `GET /articles/{id}` (`body_html`, reviews, `website` status, `can` = the actions allowed now), `PUT`, `DELETE` (a never-sent draft), `POST …/image` (multipart `image`, `image_caption`) / `DELETE …/image` (the picture, v7; `GET` gives a signed `image_url`), `POST …/submit` (mahasantri), `POST …/publish` (muhadhir), `POST …/withdraw`, `POST …/website/resend`, `POST …/website/check` |
| Tinjau artikel | `GET /articles/review` (muhadhir), `POST /articles/{id}/review` (`approve`, `note`, and when approving an optional `category` to move the article) |
| Tanya Hukum | `GET /tanya-hukum?show=open|approval|answered|all`, `GET /tanya-hukum/{id}` (`stage`, `waits_for`, `problem`, open answer with approvals, sent versions, `can`), `PUT …/draft` (`answer`, `references`), `POST …/submit`, `POST …/approve`, `POST …/reopen`, `POST …/correction`, `POST …/resend`; the question's room is `discussion_id` |

### Admin akademik and pemantau (Step 9)

Under `/admin`, for Admin and Superadmin; the academic monitor reaches the monitoring, activity, teaching
document, bimbingan and LPPPK endpoints and the evaluation results (writes there that the web keeps for
Admin answer 403). Staff also read any mahasantri's records under `/students/{id}/…`.

| Screen | Endpoints |
| --- | --- |
| Tahun akademik | `GET /admin/academic-years` (with semesters), `POST`, `PUT /admin/academic-years/{id}`, `POST /admin/semesters/{id}/activate`, `POST …/close` (`confirmed: true` to close; without it the number of classes with grades not final), `POST …/reopen` (Superadmin, `reason`) |
| Program studi, mata kuliah, ruang, kelas | `GET`/`POST /admin/study-programs`, `DELETE /admin/study-programs/{id}`; `GET`/`POST /admin/subjects`; `GET`/`POST /admin/rooms`; `GET`/`POST /admin/classes`, `DELETE /admin/classes/{id}`; `GET /admin/grade-scale` (a `POST` without `id` adds, with `id` changes) |
| Penempatan kelas | `GET /admin/semesters/{id}/placements?class=` (classes, roster), `GET …/placements/candidates?class=&search=&class_id=&gender=&page=` (all active mahasantri, 50 a page; `class_id=none` for those without a class), `POST …/placements` (`class_id`, `student_ids`), `DELETE …/placements/{id}`, `POST …/placements/copy` (`from_semester_id`, `class_map`) |
| Kelas kuliah, jadwal | `GET /admin/semesters/{id}/classes`, `POST …/classes` (with `id` to change; `joint: true` after a `joint_class` 422), `DELETE …/classes/{id}`, `POST …/classes/copy` |
| Ujian | `GET`/`POST /admin/semesters/{id}/exam-periods`, `GET /admin/exam-periods/{id}` (schedule, rooms, capacity), `POST …/sessions`, `DELETE …/sessions/{id}`, `PUT …/rooms`, `POST …/seats`, `PUT …/publish`, `GET …/participants` (with the mahasantri's own `dispensation_request`), `POST`/`DELETE …/dispensations/{student}` |
| Mahasantri, muhadhir, wali | `GET /admin/students` (`search`, `status`, `program`, `class_id` or `none`, `gender`; also the list to choose mahasantri from for bimbingan, wali, activities and LPPPK), `GET /admin/students/{id}`, `POST /admin/students` (returns the temporary `password` once), `POST /admin/students/{id}` (change, multipart for `photo`); the same for `/admin/teachers`; `GET`/`POST /admin/guardians` (`student_ids`); `POST /admin/users/{id}/reset-password`, `PUT /admin/users/{id}/active` |
| Dokumen | `GET /admin/documents?owner=students|teachers&status=`, `POST /admin/documents/{id}/review` (`owner`, `verify`, `note`) |
| Pembimbing akademik | `GET /admin/supervision?teacher=`, `POST /admin/supervision` (`teacher_id`, `student_ids`), `DELETE /admin/supervision/{id}` |
| Catatan kegiatan | `GET`/`POST /admin/activities`, `DELETE /admin/activities/{id}` |
| Persuratan | `GET /admin/letters/overview` (types, waiting requests), `GET /admin/letters`, `POST /admin/letters/draft` (filled template), `POST /admin/letters` (issue; `letter_request_id` answers a request), `POST /admin/letters/{id}/cancel`, `POST /admin/letter-requests/{id}/reject`, `GET`/`POST /admin/incoming-letters` |
| Pemantauan | `GET /admin/monitor?semester=`, `POST /admin/classes/{id}/unlock-grades` (Admin) |
| Dokumen mengajar | `GET /admin/teaching-documents?filter=`, `POST /admin/teaching-documents/{id}/review`, `POST /admin/teaching-documents/join` (`class_ids`, lead first), `DELETE /admin/teaching-documents/join/{lead id}` |
| Kelompok bimbingan, LPPPK | `GET`/`POST /admin/bimbingan-groups`, `POST /admin/bimbingan-groups/{id}/members`, `DELETE …/members/{member}`, `PUT /admin/discussions/{id}/closed`, `POST /admin/lpppk-channels`, `GET /admin/lpppk-sanctions`, `POST`/`DELETE /admin/lpppk-sanctions/{user}` |
| Kritik & saran | `GET /admin/feedback`, `PUT /admin/feedback/{id}` (`reply`, `status`) |
| Evaluasi muhadhir | `GET /admin/evaluations?semester=` (results), `GET`/`PUT /admin/semesters/{id}/evaluation`, `POST …/evaluation/prepare`, `POST …/evaluation/statements` |

Web only: Excel imports, previous-year data (maintenance mode) and changing the grade scale.

### Keuangan and Petugas Pembayaran (Step 10)

Under `/finance`. The finance office (Admin Keuangan) and Superadmin reach everything; the Petugas
Pembayaran the bills of their gender and their own cash; Admin the verification queue (for what the finance
office recorded) and the unverified-payments tracker.

| Screen | Endpoints |
| --- | --- |
| Ringkasan | `GET /finance/overview?semester=` (billed, collected, pending, owed, per class, largest arrears, waiting) |
| Tagihan | `GET /finance/bills` (`semester`, 0 = all; `status`, `outstanding`; `search`), `GET /finance/bills/grid` (Rekap angsuran: `fee` (a fee type of `fee_types`; `mode` all, monthly or fee), `class`, `gender`, `search`), `GET /finance/bills/{id}` (lines, `fees`, payments with their `fees`, `allowance`, `can`), `POST /finance/bills/{id}/payments` (multipart `allocations` {fee id: amount} or just `amount` (spread over the fees), `method`, `paid_on`, `reference`, `proof`, `cash_account_id`; a fee's error comes under `allocations.{fee id}`) |
| Buat tagihan, koreksi | `POST /finance/semesters/{id}/bills` (preview; `apply: true` makes them), `POST /finance/bills/{id}/void`, `PUT /finance/bills/{id}/installments` (Superadmin; `fee_id` for one fee), `POST /finance/payments/{id}/void` (Superadmin) |
| Setoran | `GET /finance/my-cash` (my cash not handed over, my handovers), `POST /finance/handovers` (`payment_ids`, `note`) |
| Verifikasi | `GET /finance/to-verify` (handovers and transfers this role checks), `POST /finance/handovers/{id}/complete` (`rejections` {payment id: reason}, `cash_account_id`), `POST /finance/payments/{id}/review` (`verify`, `reason`, `cash_account_id`) |
| Belum diverifikasi | `GET /finance/unverified?stage=`, `POST /finance/unverified/remind` (`holder_key`) |
| Biaya | `GET /finance/fees?year=`, `POST /finance/fee-types` (`max_installments`, `months_per_semester`), `POST /finance/fee-rates`, `DELETE /finance/fee-rates/{id}`, `POST /finance/fee-rates/copy`, `POST /finance/fees/add-to-bills` (preview; `apply: true`) |
| Beasiswa | `GET /finance/scholarships?year=&scholarship=` (each scholarship's `fee_type_ids` and `covers_label`; awards with their cancellation), `POST /finance/scholarships` (`fee_type_ids`: the fees it covers, empty for every fee), `GET /finance/scholarships/candidates?search=&class_id=&gender=&page=` (all active mahasantri, 50 a page), `POST /finance/scholarships/{id}/awards`, `DELETE /finance/scholarship-awards/{id}` (cancel, with a required `reason`) |
| Buku kas | `GET`/`POST /finance/cash/accounts`, `PUT /finance/cash/defaults`, `POST /finance/cash/categories`, `POST /finance/cash/assign-unbooked`, `GET /finance/cash/accounts/{id}/ledger?month=`, `GET /finance/cash/summary?from=&to=` (with `report_url`, the cash report PDF), `POST /finance/cash/entries` (multipart, receipt `proof`), `POST /finance/cash/transfers`, `POST /finance/cash/entries/{id}/void`, `POST /finance/cash/close` (`month`) |

Web only: importing previous-year finance data (maintenance mode) and printing slips from the page.

### Superadmin (Step 11)

Under `/superadmin`, for Superadmin only.

| Screen | Endpoints |
| --- | --- |
| Pengguna & peran | `GET /superadmin/users` (`search`, `role`, `status`), `GET /superadmin/users/{id}` (roles, collector scope, profile), `POST /superadmin/users` (staff account; temporary `password` once), `PUT /superadmin/users/{id}`, `PUT …/roles` (staff roles), `PUT …/collector` (`scope` male/female/null); password reset and login on/off: `/admin/users/{id}/…` |
| Pengaturan | `GET`/`PUT /superadmin/settings` (max instalments, minimum instalment, bank accounts, receipt footer, attendance minimum) |
| Identitas lembaga, tampilan aplikasi | `GET`/`PUT /superadmin/identity`, `GET`/`PUT /superadmin/appearance` (with image previews), `POST /superadmin/images` (multipart `image`, `file`), `DELETE /superadmin/images/{image}` |
| Tanda tangan & stempel | `GET /superadmin/signatures` (with previews and print defaults), `POST /superadmin/signatories`, `POST /superadmin/stamps` (multipart), `PUT /superadmin/print-defaults` |
| Jenis surat | `GET`/`POST /superadmin/letter-types`, `PUT /superadmin/letter-numbering` |
| Templat | `GET /superadmin/templates` (with `download_url`), `POST /superadmin/templates/{key}` (multipart `file`), `DELETE /superadmin/templates/{key}` (back to built-in) |
| Log audit | `GET /superadmin/audit-log` (`event`, `search`) |

Web only (D41): maintenance mode, backups and the CMS integration page; also restoring backups and deleting data (data-manage D53).

### Per role

Added step by step (v6 plan):

| Role | Step | Screens |
| --- | --- | --- |
| Mahasantri, wali santri | 6 | Done: see above |
| Muhadhir | 7 | Done: see above |
| Discussions | 8 | Done: see above |
| Admin, pemantau | 9 | Done: see above |
| Keuangan, petugas | 10 | Done: see above |
| Superadmin | 11 | Done: see above |

Not in the API (D41): maintenance mode, backups and the CMS page (web only).

## Changes

**2026-12-22: final answers of Tanya Hukum** (after-deploy v2 D68–D71). Nothing breaks:
- Admin, Superadmin and the academic monitor may now draft, submit, reopen, correct and resend; approving stays
  with muhadhir other than the writer. Keep using `can` to decide which buttons to show.
- `GET /tanya-hukum/{id}` and the actions that return it have `stage` (`discussion`, `answer`, `approval`,
  `sending`, `sent`), `waits_for` (a sentence to show), `problem` (true when an approved answer could not be sent)
  and `can.resend`.

**2026-12-01: article categories, scholarships for chosen fees, cancelling awards** (after-deploy D61–D67):
- Articles have a `category` (`kajian-hadits`, `kajian-umum`, `mozaik`, or null for articles from before), with
  `category_label`; submitting or publishing without one answers `422`. A review may carry `category`.
- `DELETE /finance/scholarship-awards/{id}` now needs a `reason` and cancels the award instead of deleting it
  (breaks an app that sent no reason). Cancelled awards stay in the list with `cancelled_at`, `cancel_reason`,
  `cancelled_by`; `discount` is null for them.
- Scholarships have `fee_type_ids` (empty: every fee) and `covers_label`; `awards_count` counts awards that are
  not cancelled.

**2026-11-17: payments per fee** (after-review D55–D58). These break older app builds:
- A bill's `transfer` no longer has `instalments_used` / `instalments_max`. Instalments are counted per fee:
  read `fees[].instalments_used` / `instalments_max`, and `transfer.fees` for what a transfer pays, in order.
- `GET /finance/bills/grid`: `columns` is now a list of `{key, label}` (fee types, or months for a monthly
  `fee`), and each row has `fees`, `due`, `paid`, `pending`, `left` (and `used` / `max` for one fee) in
  place of the per-instalment `cells` of the whole bill. `cells` are months, only for a monthly fee.

Added: bill `fees`, `lines[].id`, payments' `fees`, `allocations` when recording a payment, `fee_id` on
`PUT /finance/bills/{id}/installments`, `fee` on the grid, and `max_installments` / `months_per_semester`
on fee types.
