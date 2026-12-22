# SIAKAD Mahad Aly — System Design

Source requirements: [`project.md`](../project.md). This document analyses those requirements against the
current codebase and turns them into a buildable design: architecture, data model, auth, module
behaviour, and a delivery plan.

---

## 1. Analysis

### 1.1 Starting point (what the repo already is)

| Area | Current state | Gap vs. spec |
| --- | --- | --- |
| Framework | Laravel 13, PHP 8.3 | ✅ |
| UI | Livewire 4 (single-file `⚡` components), Flux 2, Tailwind 4, Blaze | ✅ Alpine ships with Livewire |
| Auth | Fortify, login by **email**, passkeys, 2FA, email verification | ❌ must log in by **NIM / NIDM / username / guardian code** |
| Registration | Public self-registration enabled | ❌ accounts must be created by admins only |
| Roles | None | ❌ 7 roles needed |
| Database | SQLite | ❌ PostgreSQL required |
| Domain | Only `User` | ❌ everything else |
| Tests | Pest 5, Larastan, Pint | ✅ |

### 1.2 Key findings & decisions

1. **Login identifier.** All roles authenticate with one identifier and a password. Store it in a single
   unique `users.username` column (NIM for students, NIDM for teachers, generated code for guardians,
   free-form for staff). Fortify's `username` config switches to `username`; email becomes **nullable**.
2. **Email-dependent features must go or change.** Self-registration, email verification and the
   `verified` middleware are removed. Students/guardians may have no email, so **password reset is
   admin-driven** (admin sets a temporary password, `must_change_password` flag forces a change at next
   login). Email reset stays available only for users who have an email.
3. **Users can hold several roles** (an ustadz may also be the academic monitor). Use a `user_roles`
   table with a PHP `Role` enum rather than a single column; the user picks an active role when they have
   more than one.
4. **"Zero Overwriting" is the core architectural rule.** It is met by:
   - every academic and financial fact being keyed to a **semester** (and through it, the academic year);
   - **closing** a semester makes all its records read-only (enforced in policies, not just UI);
   - **snapshotting** values that can change later (subject name, SKS, fee amounts, class name) onto the
     historical row;
   - no hard deletes on master data (soft deletes) and **no deletes at all** on grades/payments
     (void/correct with reason + audit log).
5. **Payment roadmap needs separation of duties.** Spec: *pay → Admin Payment records (unverified) →
   money handed to Admin → Admin verifies.* The recorder and verifier must be different roles, and only
   **verified** payments count toward a bill being paid. Cash handover is modelled as a batch
   (`payment_handovers`) so the Admin verifies one deposit, not 200 rows one by one.
6. **"Course offering" is the hub.** A subject taught by a teacher to a class in a semester
   (`course_offerings`) is what attendance, grades, assignments, quizzes, meeting links and forums all
   hang off. This keeps LMS data automatically historical.

### 1.3 Open questions

| # | Question | Status | Answer / assumption |
| --- | --- | --- | --- |
| Q1 | Is there more than one programme of study (prodi)? | Assumed | One programme; `study_programs` table exists so a second can be added. |
| Q2 | Credit system (SKS) and IP/IPK on KHS/transcript? | Assumed | Yes — SKS per subject, 4.00 scale, configurable grade scale. |
| Q3 | Who verifies payments — Admin or Superadmin? | Assumed | Role **Admin** (Superadmin can too). |
| Q4 | Can a student pay partially / in instalments? | **Decided** | Yes — a bill is `unpaid` / `partial` / `paid`, with a **maximum number of instalments** per bill and a **minimum instalment of Rp 200.000** (see §5C). |
| Q5 | Does a guardian log in with code **and** password? | Assumed | Yes — generated code + generated initial password, printed on a credential slip. |
| Q6 | What are "daily activities" for the Academic Monitor? | **Decided** | Pesantren activity log (e.g. halaqah, tahfidz setoran) for monitoring only. The **academic record contains class attendance only** — activity logs never feed KHS/transcript. Generic `activity_logs` module, phase 4. |
| Q7 | Do online payment gateways matter now? | Assumed | No — cash/transfer recorded manually. Gateway is a later extension. |
| Q8 | Is a class (kelas) the same as a dormitory? | **Decided** | Dormitories are **not recorded**. `class_groups` are academic classes only; a student is in exactly one class per semester. |
| Q9 | What is the maximum number of instalments per bill? | **Decided** | **3**, stored as a setting (`payment.max_installments`) so it can be changed later. |
| Q10 | Does a missing required document block anything for students? | **Decided** | No blocking — persistent reminder + admin completeness report (see §5B). |

---

## 2. Architecture

```
Browser ── Livewire 4 / Flux / Alpine
   │
Laravel 13
   ├── Fortify (identifier login, 2FA, passkeys optional)
   ├── Role middleware + Policies (authorization, semester lock)
   ├── Livewire page components   resources/views/pages/{area}/⚡*.blade.php
   ├── Actions (business logic)   app/Actions/{Domain}/*.php
   ├── Models + Enums             app/Models, app/Enums
   ├── Queued jobs                imports, exports, bulk billing, PDFs
   └── Storage (private disk)     submissions, materials, receipts
   │
PostgreSQL ─ Redis (optional: cache/queue/session in production)
```

**Conventions**

- Livewire components stay thin: validate, authorize, call an **Action** class
  (`App\Actions\Finance\RecordPayment`), show the result. Actions are unit-testable and reused by
  imports/console commands.
- One **policy per model**; a shared `EnsureSemesterIsOpen` check is used by every policy guarding
  semester-scoped writes.
- Enums for all statuses (`app/Enums`), stored as strings.
- Money stored as **integer rupiah** (`bigInteger`), never float.
- All tables that hold history get `created_by` / `updated_by` and are covered by an `audit_logs` table
  (who, what, old → new, when).

**Packages to add** (verify Laravel 13 support before installing)

| Need | Package |
| --- | --- |
| Excel/CSV import & export — master data **and** teacher score entry | `spatie/simple-excel` (streaming, light) |
| PDF receipts, KHS, transcript | `spatie/laravel-pdf` or `barryvdh/laravel-dompdf` |
| Audit log | own `audit_logs` table + model observer (small, no dependency) |

---

## 3. Authentication & Authorization

### 3.1 Roles

```php
enum Role: string
{
    case Superadmin      = 'superadmin';
    case Admin           = 'admin';
    case AdminPayment    = 'admin_payment';
    case AcademicMonitor = 'academic_monitor';
    case Teacher         = 'teacher';    // Ustadz / Dosen — login NIDM
    case Student         = 'student';    // Mahasantri    — login NIM
    case Guardian        = 'guardian';   // Wali Santri   — login generated code
}
```

### 3.2 Login flow

1. Login form asks for **ID Number** + password (no email).
2. `Fortify::authenticateUsing()` finds the user by `username`, checks `is_active`, checks the password.
3. If `must_change_password` → redirect to a change-password page before anything else.
4. If the user has several roles → role picker, stored in session (`active_role`); one role → set
   automatically.
5. `/dashboard` redirects to the active role's home.

Login is rate-limited (Fortify default throttle). 2FA stays optional and is **recommended to be forced**
for Superadmin, Admin and Admin Payment.

### 3.3 Route areas

| Prefix | Role(s) | Home |
| --- | --- | --- |
| `/superadmin` | Superadmin | system settings, users & roles, audit log |
| `/admin` | Admin, Superadmin | master data, users, classes, enrolment, payment verification |
| `/finance` | Admin Payment | bills, payments, scholarships, receipts |
| `/monitor` | Academic Monitor | attendance & progress dashboards, activity log |
| `/ustadz` | Teacher | my course offerings → LMS, attendance, grading |
| `/mahasantri` | Student | schedule, LMS, KHS/transcript, bills |
| `/wali` | Guardian | children's progress, attendance, payment history (read-only) |

Each group uses `->middleware(['auth', 'role:admin,superadmin'])`; record-level access (e.g. a teacher
only sees their own offerings, a guardian only their own children) is enforced in **policies**.

### 3.4 Permission matrix (summary)

| Capability | SA | Adm | Pay | Mon | Ust | Mhs | Wali |
| --- | :-: | :-: | :-: | :-: | :-: | :-: | :-: |
| System config, roles | ✅ | | | | | | |
| Master data, users, enrolment | ✅ | ✅ | | | | | |
| Open / close semester | ✅ | ✅ | | | | | |
| Fee structure, bills, scholarships | ✅ | | ✅ | | | | |
| Record payment | ✅ | | ✅ | | | | |
| Verify / reject payment | ✅ | ✅ | | | | | |
| View attendance & grades (all) | ✅ | ✅ | | ✅ | | | |
| Manage own offerings (LMS, grades, attendance) | | | | | ✅ | | |
| Submit assignments, take quizzes, forum | | | | | ✅ | ✅ | |
| Own KHS / transcript / bills | | | | | | ✅ | |
| Children's data (read-only) | | | | | | | ✅ |

---

## 4. Data Model

### 4.1 ER overview

```mermaid
erDiagram
    users ||--o{ user_roles : has
    users ||--o| students : "profile"
    users ||--o| teachers : "profile"
    users ||--o| guardians : "profile"
    guardians }o--o{ students : "guardian_student"
    students ||--o{ student_documents : uploads
    teachers ||--o{ teacher_documents : uploads

    academic_years ||--|{ semesters : has
    semesters ||--o{ class_enrollments : ""
    class_groups ||--o{ class_enrollments : ""
    students ||--o{ class_enrollments : ""

    subjects ||--o{ course_offerings : ""
    semesters ||--o{ course_offerings : ""
    class_groups ||--o{ course_offerings : ""
    teachers ||--o{ course_offerings : teaches

    course_offerings ||--o{ course_enrollments : ""
    students ||--o{ course_enrollments : ""
    course_offerings ||--o{ class_sessions : meetings
    class_sessions ||--o{ attendances : ""
    course_enrollments ||--o{ attendances : ""
    course_enrollments ||--o{ grade_scores : ""
    course_offerings ||--o{ grade_components : ""

    course_offerings ||--o{ assignments : ""
    assignments ||--o{ submissions : ""
    course_offerings ||--o{ quizzes : ""
    quizzes ||--o{ quiz_attempts : ""
    course_offerings ||--o{ forum_threads : ""
    forum_threads ||--o{ forum_posts : ""

    fee_types ||--o{ fee_rates : ""
    semesters ||--o{ bills : ""
    students ||--o{ bills : ""
    bills ||--o{ bill_lines : ""
    bills ||--o{ payments : ""
    payment_handovers ||--o{ payments : batches
    scholarships ||--o{ scholarship_awards : ""
    students ||--o{ scholarship_awards : ""
```

### 4.2 Tables

**Identity**

| Table | Key columns |
| --- | --- |
| `users` | `username` (unique: NIM/NIDM/code), `name`, `email` (nullable, unique), `password`, `is_active`, `must_change_password`, `last_login_at`, 2FA columns |
| `user_roles` | `user_id`, `role` (enum string), unique(user_id, role) |
| `students` | `user_id`, `nim` (unique), `photo_path`, `entry_year`, `study_program_id`, `gender`, `birth_place`, `birth_date`, `address`, `phone`, `father_name`, `father_is_alive`, `mother_name`, `mother_is_alive`, `guardian_name` (nullable — wali when not the parents), `status` (`active`, `leave`, `graduated`, `dropped_out`), `graduated_at` |
| `teachers` | `user_id`, `nidm` (unique), `nik` (unique, nullable), `photo_path`, `title` (gelar), `gender`, `birth_place`, `birth_date`, `address`, `phone`, `expertise` (keahlian), `scopus_id` (nullable), `google_scholar_url` (nullable), `status` |
| `guardians` | `user_id`, `code` (unique, generated), `relationship`, `phone` — the name lives on `users.name` |
| `guardian_student` | `guardian_id`, `student_id` |
| `student_documents` | `student_id`, `type` (`ktp`, `kk`, `ijazah`), `file_path` (nullable), `status` (`missing`, `uploaded`, `verified`, `rejected`), `uploaded_at`, `verified_by`, `verified_at`, `rejection_note` — unique(student_id, type) |
| `teacher_documents` | `teacher_id`, `type` (`ktp`, `kk`, `ijazah`), `file_path` (nullable), `status` (`missing`, `uploaded`, `verified`, `rejected`), `uploaded_at`, `verified_by`, `verified_at`, `rejection_note` — unique(teacher_id, type) |

Notes on identity data:
- A teacher's email is the existing `users.email` (not duplicated on `teachers`).
- `guardian_name` is the informational wali name from the student's biodata; the guardian **login
  account** is the separate `guardians` record linked via `guardian_student`.
- `father_is_alive` / `mother_is_alive` are booleans (useful for yatim/piatu scholarship eligibility).
- Document types are a PHP enum, so new types (akta kelahiran, pas foto…) are a one-line addition.
- Photos and documents are personal data: stored on the **private** disk and served only through an
  authorised route (owner, Admin, Superadmin).

**Academic structure** (master data — soft deletes)

| Table | Key columns |
| --- | --- |
| `study_programs` | `name`, `code` |
| `academic_years` | `name` ("2026/2027"), `starts_on`, `ends_on` |
| `semesters` | `academic_year_id`, `term` (`odd`/`even`), `status` (`planned`, `active`, `closed`), `starts_on`, `ends_on`. **Exactly one `active`** (partial unique index in Postgres). |
| `class_groups` | `name`, `level` (marhalah/tingkat), `study_program_id` — academic classes only (no dormitories, Q8) |
| `subjects` | `code`, `name`, `kitab` (reference text), `credits` (SKS), `study_program_id`, `is_active` |
| `grade_scales` | `letter`, `min_score`, `point` (4.00) — one current scale, editable by Admin. No versioning needed: finalised grades keep the letter and point they got. |

**Semester-scoped history** (never hard-deleted, locked when semester closes)

| Table | Key columns | Snapshot columns |
| --- | --- | --- |
| `class_enrollments` | `student_id`, `class_group_id`, `semester_id` — unique(student, semester) | `class_name` |
| `course_offerings` | `subject_id`, `semester_id`, `class_group_id`, `teacher_id`, `schedule` (day, time, room) | `subject_code`, `subject_name`, `credits` |
| `course_enrollments` | `course_offering_id`, `student_id`, `final_score`, `final_letter`, `final_point`, `finalized_at` | — |
| `grade_components` | `course_offering_id`, `name` (Tugas, UTS, UAS, Hafalan…), `weight` (sum = 100) | — |
| `grade_scores` | `course_enrollment_id`, `grade_component_id`, `score` | — |
| `class_sessions` | `course_offering_id`, `meeting_no`, `held_on`, `topic`, `mode` (`offline`/`online`), `meeting_url`, `meeting_provider` | — |
| `attendances` | `class_session_id`, `course_enrollment_id`, `status` (`hadir`, `izin`, `sakit`, `alpa`), `note` | — |

`semester_id` is derived through `course_offering_id` for LMS/grade tables, so one foreign key carries
the history; `course_offerings.semester_id` is indexed for semester-wide reports.

**LMS**

| Table | Key columns |
| --- | --- |
| `materials` | `course_offering_id`, `title`, `body`, `file_path`, `url` |
| `assignments` | `course_offering_id`, `title`, `instructions`, `due_at`, `allow_late`, `max_score`, `grade_component_id` (nullable — feeds grades) |
| `submissions` | `assignment_id`, `student_id`, `file_path`, `text`, `submitted_at`, `is_late`, `score`, `feedback`, `graded_at` — unique(assignment, student), resubmission overwrites until graded |
| `quizzes` | `course_offering_id`, `title`, `opens_at`, `closes_at`, `duration_minutes`, `max_attempts`, `shuffle`, `grade_component_id` |
| `quiz_questions` | `quiz_id`, `type` (`single_choice`, `multiple_choice`, `true_false`, `essay`), `body`, `points`, `order` |
| `quiz_options` | `quiz_question_id`, `body`, `is_correct` |
| `quiz_attempts` | `quiz_id`, `student_id`, `started_at`, `submitted_at`, `score`, `needs_manual_grading` |
| `quiz_answers` | `quiz_attempt_id`, `quiz_question_id`, `selected_option_ids` (json), `text`, `points_awarded` |
| `forum_threads` | `course_offering_id`, `user_id`, `title`, `body`, `is_pinned`, `is_locked` |
| `forum_posts` | `forum_thread_id`, `user_id`, `body` (soft delete for moderation) |

**Finance**

| Table | Key columns |
| --- | --- |
| `fee_types` | `name` (SPP, Daftar Ulang, Asrama, Wisuda…), `frequency` (`per_semester`, `once`, `monthly`) |
| `fee_rates` | `fee_type_id`, `academic_year_id`, `class_group_id` (nullable), `entry_year` (nullable), `amount` — most specific match wins (class + entry year > class > entry year > all). Per academic year, not per semester. |
| `bills` | `student_id`, `semester_id`, `number` (unique), `due_on`, `gross_amount`, `discount_amount`, `net_amount`, `max_installments` (snapshot of the setting at generation), `status` (`unpaid`, `partial`, `paid`, `void`) |
| `bill_lines` | `bill_id`, `fee_type_id`, `description`, `amount` (snapshot), `scholarship_award_id` (nullable, negative line) |
| `scholarships` | `name`, `funding_source` (yayasan, pemerintah, donatur…), `type` (`percent`, `fixed`, `full`), `value`, `quota`, `academic_year_id` |
| `scholarship_awards` | `scholarship_id`, `student_id`, `semester_id`, `approved_by`, `note` — the applied amount lives on its `bill_lines` row |
| `payments` | `bill_id`, `amount`, `method` (`cash`, `transfer`), `paid_on`, `reference`, `proof_path`, `status` (`unverified`, `verified`, `rejected`, `void`), `recorded_by`, `verified_by`, `verified_at`, `status_note` (rejection / void reason), `payment_handover_id`, `receipt_number` (unique, `KW/2026/000001`, issued on verification) |
| `payment_handovers` | `number`, `handed_over_by` (Admin Payment), `received_by` (Admin), `total_amount`, `status` (`submitted`, `verified`, `partially_rejected`), `submitted_at`, `verified_at` |
| ~~`receipts`~~ | Not built (Phase 2 decision): the receipt number is on `payments`; the PDF is rendered on demand from the payment, never stored. |

**Platform**

| Table | Purpose |
| --- | --- |
| `audit_logs` | `user_id`, `auditable_type/id`, `event`, `old_values`, `new_values`, `ip`, `created_at` |
| ~~`imports`~~ | Not built (Phase 1 decision): imports run inside the page — check, then import — with row errors shown on screen; created accounts are covered by the audit log. Add a table if imports move to a queue. |
| `settings` | key/value: institution name, logo, receipt footer, grade rules, `payment.max_installments` (default 3), `payment.min_installment_amount` (default 200000) |

### 4.3 How "Zero Overwriting" is enforced

| Threat | Protection |
| --- | --- |
| New semester changes a student's class | New `class_enrollments` row per semester; old row untouched |
| Subject renamed / SKS changed | Name, code and credits snapshotted on `course_offerings` |
| Fee amount changes next year | Rates are per academic year; bills snapshot amounts in `bill_lines` |
| Someone edits last year's grades | `semesters.status = closed` → policies deny writes; only Superadmin can **reopen** (logged) |
| Master record deleted | Soft deletes on master data; FKs `restrictOnDelete` for history tables |
| Payment mistake | No delete — `void` with reason; correction is a new payment |
| Silent changes | `audit_logs` on grades, payments, enrolments, semester status |

---

## 5. Module Design

### A. Master data & semester lifecycle

```
planned ──open──▶ active ──close──▶ closed
                    ▲                  │
                    └──reopen (SA)─────┘
```

**Open next semester wizard** (Admin):
1. Create/choose academic year and semester.
2. Copy class enrolments from the previous semester (with promotions: level +1 on odd semester),
   excluding graduated/dropped-out students — review screen before committing.
3. Copy course offerings template (subject × class × teacher) — editable.
4. Generate bills for the semester (queued job, see C).
5. Activate (previous semester must be closed or is closed in the same step after grades are finalised).

Closing checks: all `course_enrollments` finalised, warns about unverified payments.

### B. User management

- CRUD per type; creating a student/teacher creates `users` + profile + role in one Action.
- **Bulk import** (CSV/XLSX, queued): template download → upload → validate every row → preview with
  errors → commit valid rows; error report downloadable. Initial passwords generated and exported once as
  a credential sheet (PDF/XLSX) — never stored in plain text.
- Guardian codes: `WS-` + 8 random uppercase chars (no ambiguous characters), unique.
- Export of students/teachers with filters (class, semester, status).
- Admin password reset → temporary password + `must_change_password`.
- Deactivate instead of delete (`is_active = false`).

**Personal documents (KTP, KK, Ijazah)**

```
missing ──upload──▶ uploaded ──verify──▶ verified
                       │  ▲
                 reject│  │re-upload
                       ▼  │
                     rejected
```

- When a student or teacher is created (manually or by import), one `missing` row per required document
  type is created. Admins may upload on their behalf; otherwise the owner uploads later.
- **Students must upload**: a persistent reminder on the student dashboard lists missing/rejected
  documents until all are `verified` (no feature blocking — Q10).
- **Teachers are requested to upload**: the same reminder on the ustadz dashboard, softer wording.
- Admin has a **document completeness** page: filter by owner (mahasantri/ustadz), status, type and
  ID/name search; view, verify or reject with a note (the owner sees the note and can re-upload).
  Re-uploading points the record at the new file and resets the status to `uploaded`; previous files
  stay on disk for audit.
- Allowed files: PDF/JPG/PNG, max 2 MB each.

### C. Finance & scholarships

**Billing**
1. Admin Payment defines `fee_rates` for an academic year.
2. "Generate bills" for a semester: for each active student, resolve applicable rates → `bill_lines`,
   apply active `scholarship_awards` as negative lines → `bills.net_amount`. Idempotent (skips students
   who already have a bill for that semester).
3. Bill status is recalculated from **verified** payments only.

**Instalment rules** (Q4) — enforced in the `RecordPayment` action, not only the form:
- A bill accepts at most `bills.max_installments` payments (default 3; counts every payment that is not
  `rejected` or `void`).
- Each payment must be **≥ Rp 200.000** (`payment.min_installment_amount`), **except** a payment that
  settles the whole remaining balance, which may be smaller.
- A payment may not exceed the remaining balance (net amount − verified − unverified payments), so
  pending payments cannot cause an overpayment.
- The last allowed instalment must settle the remaining balance in full.
- Superadmin can override the instalment limit for a single bill (reason required, audited).

**Payment roadmap**

```mermaid
stateDiagram-v2
    [*] --> unverified: Admin Payment records payment<br/>(cash/transfer, proof upload)
    unverified --> unverified: added to handover batch
    unverified --> verified: Admin confirms money received
    unverified --> rejected: Admin rejects (reason)
    rejected --> [*]
    verified --> void: Superadmin voids (reason, audited)
    verified --> [*]: receipt issued, bill status updated
```

- Admin Payment cannot verify their own entries; Admin cannot record payments (separation of duties).
- **Handover (setoran)**: Admin Payment selects unverified cash payments → creates a handover batch with
  total → Admin counts the money, verifies the batch (or rejects individual payments).
- Transfers can be verified individually against the bank statement.
- **Receipts**: an *official* receipt PDF is generated only after verification; a provisional
  "payment recorded" slip may be printed at the counter, clearly marked *Belum Terverifikasi*.
- Dashboard: billed vs. collected vs. pending verification per semester / class; arrears list.
- Guardians/students see bills, verified payments and receipts; unverified payments shown as "pending".

**Scholarships**: define scholarship with funding source and quota → award to students per semester
(quota enforced) → applied at bill generation; awarding after a bill exists adds a discount line to that
bill (audited). Report per funding source.

### D. LMS (per course offering)

The teacher's workspace is one page per offering with tabs: **Overview · Meetings · Materials ·
Assignments · Quizzes · Forum · Attendance · Grades**. Students see the same tabs minus management.

- **Meetings**: each `class_session` can be online with a Zoom / Google Meet / Jitsi URL; "Join" button
  shown 15 min before start. Attendance is taken per meeting (teacher marks; bulk "all present" default).
- **Assignments**: deadline with countdown, file upload to private disk (type/size limits),
  late flag, grading with feedback, optional link to a grade component.
- **Quizzes**: question bank per quiz, timed attempts (server-side `started_at` + duration — the
  client timer is only cosmetic), auto-grading for choice questions, manual for essays.
- **Forum**: threads + replies per offering; teacher can pin/lock/delete; refresh via
  `wire:poll.visible` (Laravel Reverb is a later upgrade for live chat).
- **Grades**: teacher sets components and weights → scores entered in a spreadsheet-like grid →
  computed final score → letter/point from `grade_scales` → **Finalise** locks the column.
- **Score import from Excel**: the teacher downloads a template pre-filled with the offering's enrolled
  students (NIM, name) and one column per grade component → fills scores offline → uploads → preview
  shows each row as *new / changed / unchanged / error* → apply. Rows are rejected when the NIM is not
  enrolled in that offering, a score is outside 0–100, or a column does not match a component. Import
  is refused once grades are finalised or the semester is closed. Every applied change is audited.

### E. Reports & history

- **KHS** (per semester): course list with SKS, letter, point, semester IP.
- **Transcript**: all finalised course enrolments across semesters, cumulative IPK, total SKS.
- Both available to student and guardian with a **semester selector** listing every past semester;
  PDF export.
- Academic Monitor dashboards: attendance % per student/class/offering with thresholds
  (e.g. < 75 % flagged), students with missing submissions, grade distributions.
- **Academic record = class attendance + grades only.** Pesantren activity logs (Q6) appear on the
  monitor and guardian dashboards but never on KHS/transcript.

---

## 6. UI / Navigation

- Keep the starter kit's Flux **sidebar layout**; the sidebar menu is built from the active role.
  Role switcher in the user menu when a user has several roles.
- A **semester switcher** in the header for staff (defaults to the active semester, can browse closed
  ones read-only, with a visible "Arsip — read only" badge).
- Mobile: sidebar collapses to a drawer; data tables render as stacked cards below `md`, with search,
  filters and pagination (`WithPagination`, 25 per page).
- Page components follow the kit's convention, e.g.:

```
resources/views/pages/
  admin/students/⚡index.blade.php       admin/students/⚡form.blade.php
  admin/semesters/⚡index.blade.php      admin/semesters/⚡open-wizard.blade.php
  admin/documents/⚡index.blade.php      profile/⚡documents.blade.php   (student & teacher uploads)
  finance/bills/⚡index.blade.php        finance/payments/⚡record.blade.php
  admin/payments/⚡verify.blade.php      finance/handovers/⚡index.blade.php
  ustadz/offerings/⚡show.blade.php      (tabbed LMS workspace)
  mahasantri/⚡dashboard.blade.php       mahasantri/⚡khs.blade.php
  wali/⚡dashboard.blade.php
```

- Language: Indonesian UI labels (`lang/id`), domain terms kept as used at the institution
  (Mahasantri, Ustadz, Wali Santri, Kitab, SPP, KHS).

---

## 7. Non-functional

| Concern | Approach |
| --- | --- |
| Security | Role middleware + policies on every component action (not only `mount`); CSRF via Livewire; `password` hashed cast; login throttling; 2FA for staff; uploads on a private disk served through signed/authorised routes; never trust client-sent IDs without policy check |
| Performance | Postgres indexes on all FKs + `(semester_id, …)` composites; eager loading; `Model::preventLazyLoading()` outside production; pagination everywhere; heavy jobs (imports, bill generation, PDFs) queued |
| Data integrity | DB transactions in Actions; FK constraints; partial unique index for single active semester; check constraints on amounts ≥ 0 and weights |
| Backups | Daily `pg_dump` + storage backup, retained ≥ 30 days |
| Testing | Pest feature tests per module, especially: identifier login, role access, semester lock, payment separation of duties, bill calculation, IP/IPK calculation |

---

## 8. Delivery Plan

| Phase | Scope | Exit criteria |
| --- | --- | --- |
| **0. Foundation** ✅ | Postgres, identifier login, disable registration/email verification, roles + middleware, role-based dashboards & sidebar, audit log, settings | Each role logs in with its ID and lands on its own empty dashboard |
| **1. Academic core** ✅ | Academic years, semesters (lifecycle + lock), study programs, classes, subjects, students/teachers/guardians CRUD (full biodata), personal documents upload & verification, bulk import/export, enrolments, course offerings | Admin can set up a full semester from scratch and from the previous one |
| **2. Finance** ✅ | Fee types/rates, bill generation, scholarships, instalment rules, payment recording → handover → verification, receipts PDF, finance dashboard, student/guardian bill view | Full payment roadmap works end-to-end with separation of duties |
| **3. Teaching & grades** ✅ | Meetings + attendance, grade components, grade entry (grid + Excel import), finalisation, KHS, transcript, monitor dashboards | Closed semester shows correct historical KHS for student and guardian |
| **4. LMS** ✅ | Materials, assignments & submissions, quizzes, forum, activity log (Q6) | Teacher runs a complete online class |
| **5. Hardening** 🟡 | Performance pass, mobile polish, backups, user guide, UAT with real data | Sign-off (UAT pending) |

Phase 0 changes to the existing kit (done 2026-10-25):
- `config/fortify.php`: `'username' => 'username'`, remove `registration()` and `emailVerification()`.
- `users` migration: add `username`, make `email` nullable, add `is_active`, `must_change_password`.
- `User`: drop `MustVerifyEmail`; routes: drop `verified` middleware.
- `.env`: `DB_CONNECTION=pgsql`.
- Login page: "Nomor Induk / ID" field instead of email.

Phase 1 notes (done 2026-10-26):
- The "open next semester wizard" (§5A) is the semester page: **Copy from another semester** for class
  rosters (with a class mapping that defaults to promotion one level up when opening an odd semester)
  and for course offerings, then **Activate** on the academic years page. Bill generation joins this
  flow in Phase 2.
- Course enrolments are kept in sync automatically: placing, moving or removing a mahasantri in a class
  updates every offering of that class; rows that already have grades are never removed.
- Closing a semester with unfinalised grades asks for confirmation instead of refusing (grades arrive
  in Phase 3).
- Temporary passwords are shown once (modal) or delivered in a downloaded credentials sheet; they are
  never stored in plain text.
- Photos and documents are on the private disk, served by `files/{kind}/{id}` to the owner, Admin and
  Superadmin only.
- Demo data (`php artisan migrate:fresh --seed`): study program MA, academic year 2026/2027 (odd
  active), Marhalah 1 A / 2 A, three subjects, two ustadz, three mahasantri, one wali santri.

Phase 2 notes (done 2026-10-27):
- Running numbers come from a `number_sequences` table (row-locked, gap-free): bills `INV/2026/000001`,
  handovers `STR/2026/000001`, receipts `KW/2026/000001`.
- Fee frequencies: per semester, monthly (billed ×6 on the semester bill), once (billed only if the
  mahasantri was never billed that fee before).
- Bills: `paid_amount` and `status` are always recomputed from verified payments; a partial unique
  index allows only one non-void bill per mahasantri per semester. A bill without pending or verified
  payments can be voided (with reason) and generated again; closed semesters cannot be billed or voided.
- Payments for bills of closed semesters (arrears) are allowed: a payment is a new record, not an
  overwrite.
- Separation of duties is enforced in the actions, not only the UI: the recorder can never verify; the
  person who handed cash over can never receive it. Cash is verified only through a handover; transfers
  individually. Superadmin can void a verified payment and change one bill's instalment limit (both with
  a reason, audited).
- Scholarships awarded after billing add a discount line immediately; a discount may not push the bill
  below what is already paid or pending.
- Receipts: PDF via `barryvdh/laravel-dompdf` (A5 landscape, with *terbilang*). Unverified payments get a
  provisional slip watermarked *BELUM TERVERIFIKASI*; void payments are marked *BATAL*. Font subsetting
  keeps a receipt ~30 KB.

Phase 3 notes (done 2026-10-28):
- Ustadz work per offering on two pages: **Meetings & attendance** (meetings in class or online with a
  Zoom/Meet/Jitsi link; attendance grid defaulting to hadir) and **Grades** (components whose weights add
  up to 100, a score grid with a live final-score preview, Excel template + import with a
  new/changed/unchanged/error preview, then Finalise). An ustadz can only open their own offerings.
- Finalising needs every component score for every mahasantri; it stores `final_score`, `final_letter`,
  `final_point` and locks the sheet. Admin / Superadmin can unlock from the academic monitor with a
  reason (kept in `course_offerings.grades_note`), only while the semester is open.
- A meeting can be deleted only before attendance is taken. Mahasantri with scores or attendance can no
  longer be moved or removed from their class, and such offerings cannot be deleted or change class, so
  teaching records are never cascade-deleted.
- Attendance % = hadir ÷ meetings with attendance taken; the minimum (default 75%) is a setting
  (`attendance.min_percent`). Izin and sakit are shown separately but do not count as hadir.
- KHS / transcript count finalised grades only (IPS, IPK); both are available to the mahasantri, their
  wali santri (with attendance) and Admin, plus PDF versions. Retaken subjects are not yet merged on
  the transcript (each attempt is listed in its semester).
- The academic monitor dashboard (also open to Admin and Superadmin) shows per offering: meetings,
  average attendance, mahasantri below the minimum, grade status; plus the list below the minimum and the
  grade distribution of the semester.

Phase 4 notes (done 2026-10-29):
- Ustadz classroom per offering (tabs next to Meetings and Grades): **Materials** (text, link and/or
  file), **Assignments** (deadline, optional late submissions, max score; a submissions page to grade
  with feedback), **Quizzes** (single/multiple choice, true/false, essay; publish; results with essay
  grading), **Forum**.
- Mahasantri: **My classes** (timetable, open work) and a class page with meetings (join links),
  materials, assignments (submit / replace until graded), quizzes and the forum.
- Quizzes: questions lock once anyone has attempted; the attempt deadline is fixed on the server
  (`min(start + time limit, quiz close)`), answers save as they are given and are refused after the
  deadline; an expired attempt is handed in automatically. Multiple-choice scoring is all-or-nothing.
- Assignment and quiz scores reach the grade sheet only when the ustadz clicks **Copy to grade sheet**
  (as a percentage; quizzes use the best graded attempt), so finalised grades stay locked as before.
- Forum: participants post; the ustadz pins, locks and removes; refreshes every 15 s while visible
  (Laravel Reverb remains a later upgrade for real-time).
- Activity log (Q6): Academic Monitor (and Admin) record halaqah / tahfidz / kajian / ibadah /
  discipline entries; shown to wali santri; never on KHS or transcript. The monitor dashboard also counts
  missing submissions for past-due assignments.
- Classroom files (materials, submissions) are on the private disk: materials for the class and Admin,
  submissions for their author, the ustadz and Admin. Mahasantri with submissions or quiz attempts can no
  longer be moved out of their class (same rule as scores and attendance).

User & role management (done 2026-10-26, before Phase 5):
- Superadmin → **Users & roles** (`/superadmin/users`): every login account with search and role / status
  filters; **Add staff account** creates a login (ID, name, optional email) with one or more staff roles
  and a temporary password shown once, like the other person forms.
- Staff roles (`Role::staff()`: Superadmin, Admin, Admin Payment, Academic Monitor) are granted or removed
  here for any ustadz or staff account. Ustadz / Mahasantri / Wali Santri roles come with their profile
  and are never changed here; such people are edited on their profile page (linked from the screen).
- Rules (in `ManageUserAccounts`): mahasantri and wali santri accounts cannot hold staff roles; every
  account keeps at least one role; a Superadmin cannot remove their own Superadmin role or disable their
  own login (so at least one active Superadmin always remains). A removed role stops working on the
  user's next request (the role picker / middleware re-check it). Role changes are audited (`UserRole`).
- Accounts holding a staff role are managed by a Superadmin only (`User::accountManageableBy()`): on the
  ustadz form an Admin can't reset the password, disable the login or change the email (which allows a
  password reset) of an ustadz who is also e.g. Superadmin or Admin Payment — otherwise an Admin could
  take over that login and break the separation of duties.

Phase 5 notes (2026-10-26; UAT with the institution still to do):
- **Indonesian UI.** `APP_LOCALE=id` (also the config default); every `__()` string and page title is in
  `lang/id.json`, Laravel's messages in `lang/id/*.php` with Indonesian field names. Institution terms
  stay as used there (Mahasantri, Ustadz, Wali Santri, SKS, KHS, IPS/IPK, SPP). Bill-line descriptions are
  snapshotted in the locale of the day they are generated. Tests run with `APP_LOCALE=en`;
  `TranslationTest` fails when a string has no Indonesian translation or loses a `:placeholder`.
- **Phones.** List tables carry `class="table-stack"`: below `md` each row becomes a card, every cell
  labelled with its column header (`resources/js/table-stack.js` copies the headers; CSS in `app.css`).
  Columns hidden in the narrow table are shown in the card. The ustadz class tabs become a 3×2 button grid
  and the mahasantri class tabs a dropdown. Every page of every role was checked at 375 px for sideways
  scrolling. Score/attendance grids stay real tables.
- **Performance.** PostgreSQL does not index foreign keys: 45 were unindexed and are now indexed
  (migration `2026_10_30_000001`); a PostgreSQL-only test keeps it that way. `PerformanceTest` loads 23
  pages before and after adding 20 mahasantri and fails if any page's query count grows (none did).
  Bulk work stays synchronous: 300 mahasantri are placed in 0.9 s and billed in 1.7 s.
- **Backups.** `php artisan siakad:backup` (scheduled daily 02:00): `pg_dump --format=custom` + a zip of
  `storage/app/private`, one folder per run in `storage/app/backups` (`BACKUP_PATH`), 30-day retention,
  half-written runs removed. A restore into a scratch database matched the source row counts. Download
  spreadsheets are now built in the system temp folder, so they can never end up in a backup.
  Operations guide: `docs/OPERATIONS.md`.
- **Dashboards** of Superadmin, Admin, mahasantri and wali showed Phase 0 "Coming soon" placeholders;
  they now show shortcuts built from the role's own menu.
- **User guides** per role in Indonesian (`docs/panduan/`) and a UAT checklist (`docs/UAT.md`).

Retaken subjects (2026-10-26, decided with the client):
- The **transcript** shows a retaken subject **once, with its best grade**; other attempts are hidden.
  Best = highest grade point, then highest score, then the latest semester. Attempts are matched on
  `subject_id`, so a subject renamed between attempts is still one subject.
- Only that attempt counts toward the transcript's total SKS and **IPK**. A semester whose subjects were
  all bettered later no longer appears on the transcript; the SKS/IP shown per semester on the transcript
  cover the listed rows only.
- The **KHS is unchanged**: each semester keeps its own attempt and its IPS, as the historical record.
- Logic: `AcademicRecord::transcript()` (web pages and PDF share it).

v1 Step 1 (2026-10-26, see `docs/req/v1-plan.md`):
- Amount inputs use `step="1"`: with `min="1" step="1000"` browsers refused every round amount
  (2,000,000 → "nearest valid values 1,999,001 and 2,000,001").
- Tagihan: semester filter **Semua semester** and status **Belum lunas** (unpaid + partly paid) show
  arrears across closed years. Paying a closed semester's bill was already allowed; now tested end to end.
- **Ustadz → Muhadhir** in every Indonesian string, guide and the URL (`/muhadhir`, `/ustadz/*` redirects
  with 301). Internal names (`Teacher`, `teachers`, route names `ustadz.*`, English source strings) are
  unchanged; `TranslationTest` fails if an Indonesian string says "ustadz" again.

v1 Step 2 (2026-10-26) — self-service profiles:
- **Profil saya** (`/my-profile`, `pages::profile.biodata`) for mahasantri, muhadhir and wali santri,
  chosen by the active role. Read-only facts on top (NIM/NIDM/code, academic data, linked children).
- `UpdateOwnProfile` holds an allow-list per person type; anything else in the input is dropped before
  validation (tested with a crafted request): mahasantri — Pribadi + Keluarga; muhadhir — everything
  except NIDM and status; wali — name, email, relationship, phone.
- A mahasantri's **name** is on official documents, so it is now read-only for them under
  Pengaturan → Profil too (previously every user could rename themselves); enforced in
  `UpdateUserProfile`, not only in the form.

v1 Step 3 (2026-10-26) — classes by semester level, Putra / Putri:
- `class_groups.level` now means the **semester of study** (Semester I, II, III … up to XIV), shown in
  roman numerals; no data conversion. `class_groups.gender` (new, `Gender` enum) makes a class Putra or
  Putri; it is nullable only for classes created before v1.
- `ManageClassEnrollments::enroll()` refuses a class without a gender and any mahasantri of the other
  gender (names in the message). `copy()` refuses targets without a gender and skips (and counts)
  students whose gender does not match; it now returns `['placed', 'skipped']`.
- Roster copy defaults to **one level up every semester** into the same-gender class of the same study
  program (previously only on odd semesters); copying from a later semester keeps the level.
  `Semester::chronology()` orders semesters (moved from `AcademicRecord`).
- The class search on the semester page lists only the class's gender and flags mahasantri whose
  expected level (`expectedLevels()`: one above their latest earlier class, else Semester I) differs —
  a hint, not a block, so repeating a level stays possible.
- A class's gender cannot be changed while it holds the other gender in the active semester.
- Factories default to putra (class and student) with `putri()` / `female()` states, so tests are
  deterministic. Demo data: Semester I/II Putra/Putri; a fourth mahasantri (Umar) keeps the Fiqh demo
  at three putra.
- Dev databases seeded before v1 keep their old mixed class ("Marhalah 1 A") with no gender; re-seed
  (`migrate:fresh --seed`) for the new demo. Real installations have no data yet.

v1 Step 4 (2026-10-26) — transfer confirmations from mahasantri and wali santri:
- `payments.source` (`PaymentSource`: staff | payer). On *Tagihan saya* / wali *Tagihan*, **Konfirmasi
  transfer** (`ConfirmTransfer`) checks the payer may pay the bill (their own, or a linked child's),
  requires the reference and the bank receipt (PDF/JPG/PNG, 2 MB), then records an unverified transfer
  through `RecordPayment` — the same instalment rules as the finance counter.
- Verification (decision D3): `ReviewPayments::mayReviewTransfer()` — payer-sent transfers may be
  verified by Admin Keuangan, Admin or Superadmin; transfers recorded by staff still need Admin or
  Superadmin. The recorder ≠ verifier rule is unchanged. Finance queue: **Konfirmasi transfer**
  (`/finance/transfers`); Admin's *Verifikasi pembayaran* shows the same items with a badge.
- Rejected payer confirmations stay visible on the bill card with the reason; the payer can send again.
  The payer can open their own uploaded receipt (`PrivateFileController`).
- Superadmin sets the institution's bank account(s) in Pengaturan (`payment.bank_accounts`).
- `App\Livewire\BillsPage` + `Concerns\ConfirmsTransfers` hold the shared page logic (a PHP base class
  so Larastan analyses it, as with `PersonForm`).

v1 Step 5 (2026-10-27) — pembimbing akademik:
- `supervisions` (student, teacher, started_on, ended_on, assigned_by); a partial unique index allows one
  open supervision per mahasantri. `ManageSupervision::assign()` closes a different open supervision
  (ended today) before opening the new one — history is never overwritten; only active muhadhir and
  active mahasantri. Admin page: **Pembimbing akademik** (`/admin/supervision`).
- Muhadhir: **Mahasantri bimbingan** (`/muhadhir/supervision`) with class, attendance this semester, IPK
  and SKS per supervisee; a read-only record page (KHS, transcript, activities) open only to the current
  supervisor. The list computes each supervisee's transcript separately, so its queries grow with the
  group size — fine for groups of tens; batch it if groups get much larger.
- Forum generalised behind `App\Support\Forum\ForumContext`: `OfferingForum` (class: muhadhir +
  enrolled mahasantri, read-only after the semester closes) and `SupervisionForum` (supervisor +
  current supervisees, never read-only). `forum_threads.course_offering_id` is now nullable and
  `supervisor_id` was added; `ForumThread::context()` picks the right one. A mahasantri moved to another
  supervisor loses access to the old group forum.
- Translation fix found on the way: `trans_choice()` strings (28 plural messages such as
  ":count bills created.") were never extracted, so they showed in English. The extractor and
  `TranslationTest` now include them; Indonesian uses one form for both counts.

v1 Step 6 (2026-10-27) — in-app notifications:
- Laravel database notifications with one class, `SiakadNotice` (kind, title, body, link, icon), sent
  through `App\Support\Notify`: never to the actor or to deactivated accounts. Text is stored translated
  at send time.
- Events: new forum topic and replies (class and supervision forums: the other participants, each with
  the right link for their role); new assignment (on creation) and quiz (on first publish) to the class;
  a transfer confirmation to Admin Keuangan; its verification / rejection (with the reason) to the payer.
- Grouping: replies in one thread share one unread notification per person (":count pesan baru …"); so do
  waiting transfer confirmations for the finance office.
- Reminders: `siakad:send-reminders` (hourly) — assignments due within 24 h to those who have not handed
  in, quizzes closing within 24 h to those who have not started, unpaid bills 7 days before and on the
  due date to the mahasantri and their wali. `sent_reminders` makes each one go out once per person.
- Links are stored as **paths**, not full URLs: reminders are created on the command line, where
  `route()` uses `APP_URL` (found in the browser check: the dev `.env` has `http://ready.test:8000`).
  Opening a notification marks it read and redirects only to a local path.
- UI: "Notifikasi" with the unread count at the top of every sidebar, a bell in the phone header, and a
  list page with "Tandai semua dibaca". Email can be added later as a second channel of `SiakadNotice`.

v2 Step 1 (2026-10-27) — Petugas Pembayaran (see `docs/req/v2-plan.md`):
- `Role::PaymentCollector` with a scope (`user_roles.scope`, `Gender`): Superadmin sets it on the user
  page (`ManageUserAccounts::setCollector`). The one staff-like role a mahasantri may hold; never a wali.
  Home `/petugas`; menu: Tagihan, Setoran tunai.
- `App\Support\BillAccess` decides which bills the acting user may see and record on: Admin Keuangan
  and Superadmin all; a collector only bills of mahasantri of their scope's gender, and nothing if no
  scope is set. Enforced in the bill pages' Livewire actions (list query, open, record) — not only the
  menus. Generating, voiding and changing instalment limits stay with the finance office.
- Her payments are `PaymentSource::Collector`. Verification (v2 D1): transfers and cash handovers from
  collectors (like payer confirmations) may be verified by Admin Keuangan, Admin or Superadmin; cash and
  transfers recorded by Admin Keuangan still need an Admin — `ReviewPayments::mayReviewTransfer()` /
  `mayReceive()` (receiving a handover had no role check before; it was only protected by the Admin
  route). Finance queue *Konfirmasi transfer* now also lists collector transfers and handovers; Admin
  Keuangan is notified of a collector's handover.

v2 Step 2 (2026-10-27) — schedule clash check and timetable:
- `App\Support\ScheduleClashes`: course offerings in the same semester and day whose times overlap
  (`start < other.end && other.start < end`; back-to-back is fine) and that share the **muhadhir**, the
  **class** or the **room** (case-insensitive). Only slots with day, start and end are compared.
  `ManageCourseOfferings::save()` refuses a clash (message names each clashing offering, shown on the
  time field); `copy()` skips clashing offerings and returns `clashes` alongside `copied`/`skipped`.
- Weekly timetable component (`x-timetable`, a column per day, stacked on phones, printable): Admin
  **Jadwal** (`/admin/timetable`, by class / muhadhir / room, any semester) and muhadhir **Jadwal
  mengajar** (`/muhadhir/timetable`). Print CSS hides the sidebar and header.

v2 Step 3 (2026-10-27) — exams:
- Tables: `rooms` (capacity, gender Putra/Putri: **D3** separate rooms), `exam_periods` (one UTS and
  one UAS per semester, `published_at`), `exam_sessions` (one per course offering per period: date,
  time, optional invigilator, rooms via `exam_session_room`, `seats_assigned_at`), `exam_seats` (unique
  per session × enrolment and per session × room × seat number), `exam_dispensations` (one per period ×
  mahasantri: rector's letter number, date, note, granted_by; audited).
- `App\Actions\Exams\ManageExams`: periods, sessions (date within the period; refuses a clash on the
  same date at overlapping times that shares the class, a room or the invigilator: the same rule as
  `ScheduleClashes`, written separately because it compares exam sessions and room sets), seat
  shuffling (per gender, only rooms of that gender, by room name, up to capacity, numbered from 1 per
  room; too few seats is refused), publish (needs every session seated; notifies the enrolled
  mahasantri) and dispensations. Schedule and seats are editable only while unpublished and the
  semester is open; changing rooms or the subject clears that session's seats.
- `App\Actions\Exams\ExamEligibility` (**D2**): payment ok when the semester has no non-void bill or
  it is Paid; a subject is on the card when attendance ≥ `attendance.min_percent` or no meeting is
  recorded yet. A dispensation lifts both. Eligible = (paid or dispensation) and at least one subject.
- Exam card PDF (`ExamCardController`, A5, `records.exam-card`): the mahasantri's own card once the
  period is published; Admin/Superadmin any card; always only when eligible and seated.
- Pages: Admin **Ujian** (`/admin/exams`, `/admin/exams/{period}`: schedule tab, participants tab with
  dispensations and card links), **Ruang ujian** (`/admin/rooms`), mahasantri **Kartu ujian**
  (`/mahasantri/exams`).

v2 Step 4 (2026-10-27) — Web Push (D4):
- Library `minishlink/web-push` (v11, PSR-18 via Guzzle). VAPID keys in `.env`
  (`config('siakad.push.*')`, `php artisan siakad:vapid`); without keys push is off and the switch is
  hidden.
- `push_subscriptions`: one row per browser (unique endpoint) with its p256dh/auth keys. A browser
  belongs to whoever turned it on last; `POST/DELETE /push-subscriptions` (JSON, CSRF header). The
  endpoint is kept in the session and the `ForgetPushDevice` listener deletes it on **logout**, so a
  shared computer stops showing the previous person's messages.
- `Notify::send()` and `remindOnce()` also push every notification they store (including a grouped
  "3 new messages" update). The pop-up links to `/notifications/{id}` (opens and marks read) and uses
  the group key, or the notification id, as its `tag`, so one forum thread shows one pop-up.
  `SendWebPush` is dispatched **after the response** (no queue worker) and swallows failures
  (`report()`); the bell is the record. Devices the push service reports as gone (404/410) are
  deleted. TTL 1 day.
- `public/sw.js` (shows pop-ups, focuses/opens SIAKAD on click; caches nothing), `public/manifest.webmanifest`
  + `public/icons/` (installable PWA; required for iOS push), `resources/js/push.js` (Alpine `pushDevice`
  switch on the Notifications page: on/off, blocked, unsupported, "add to Home Screen first" on iOS).
- Windows: PHP's OpenSSL needs `OPENSSL_CONF` to create EC keys (key generation and payload
  encryption); the two tests that encrypt for real skip without it.

v3 Step 1 (2026-10-28) — identity, signatures and stamps, green theme, dark mode:
- Identity text in settings (`institution.*`: name, short_name, foundation, address, city, phone, email,
  website, licence, head), edited on Superadmin **Identitas** (moved from Pengaturan). Images
  (`branding.app_logo|institution_logo|arabic_name`) are stored by `App\Support\Branding::storeImage()`
  on the private disk as PNG (GD, transparency kept, scaled to 1000 px; signatures/stamps 600 px). A
  removed image only clears the setting; the file stays.
- `BrandController` (public, no login): `/brand/app-logo`, `/brand/icon-192|icon-512|apple-touch-icon`
  (made once per logo on a white square, cached under `branding/icons/`, built-in files as fallback) and
  `/manifest.webmanifest` (replaces the static file). Signatures and stamps are never served; Superadmin
  previews use data URIs.
- `signatories` (name, position, office, signature image, active) and `stamps` (name, image, active);
  deactivated, not deleted. `App\Enums\PrintDocument` (KHS, transcript, exam card, receipt) with a
  default per document in settings `print.{document}.signatory|stamp|images`.
- `App\Support\PrintMarks::for($document, $request)`: the default, or for staff roles the choice from the
  print dialog (`?marks=0|1&signatory=ID&stamp=ID`, 0 = none; inactive ids are ignored). Mahasantri and
  wali always get the default. Unverified/void receipts never print the images.
- PDFs share `records.letterhead` (logo, Arabic name, foundation, name, licence, address, contact, green
  double rule) and `records.signature` (city + date, position, stamp over the signature image, name; or the
  old blank line titled "Bagian Akademik/Keuangan"). Preview: `superadmin/identity/preview?document=`.
- `<x-print-button>`: staff get the dialog (`<x-print-options>`, one per page in the app layout, defaults
  preselected); others a plain link. Used on the student record, exam participants and bill pages.
- Theme: `--color-brand` #66BB6A, `--color-brand-tint` #A5D6A7, `--color-brand-strong` #2E7D32 (text on
  white), `--color-brand-soft`. Flux accent = brand with near-black text on it (white on #66BB6A is about
  2.3:1); links and the current item use the strong shade; the current menu item gets the soft tint and a
  green bar; a green line runs along the top of every page. Dark mode (Flux appearance) switch
  `<x-theme-switch>` in the sidebar, the phone header and the login page.

v3 Step 2 (2026-10-28) — maintenance mode and subject import:
- `maintenance_sessions` (started_by, reason, started_at, ended_by, ended_at): one row each time
  Superadmin turns maintenance mode on; the open one (ended_at null) is the current session, cached
  (`App\Support\MaintenanceMode`, cache key `maintenance.session`, cleared on turn on/off).
  `audit_logs.maintenance_session_id` tags every audited change made while it is on.
- `Semester::isReadOnly()` = closed and not `MaintenanceMode::allowsEditing()` (mode on and the active
  role is Superadmin, Admin or Admin Keuangan). `assertOpen()` and the staff pages (semester, exams,
  bills, scholarships, monitor) use it; muhadhir/mahasantri pages keep `isLocked()`, so they never edit
  a closed semester. `isLocked()` still means "closed".
- `SaveAcademicYear` takes `past`: both semesters created **closed**, only in maintenance mode.
- Banner `<x-maintenance-banner>` inside `flux:main` for staff roles, deliberately in English (D6),
  with who, when and why; Superadmin gets a link to **Mode pemeliharaan** (`/superadmin/maintenance`):
  switch, session history with change counts, and the changes of a session.
- Subject import: `SubjectImporter` (code, name, study_program_code, credits, kitab) with
  `Subject::rules()`, now shared with the subjects page. `Importer::createsAccounts()` (subjects: false)
  decides whether the import page hands back a credentials sheet; `create()` returns `?CreatedAccount`.

v3 Step 3 (2026-10-28) — previous-year classes and grades:
- Admin **Data tahun sebelumnya** (`/admin/history`): closed semesters only, maintenance mode only (403
  otherwise). `App\Imports\History\HistoryImporter` per type; every row is checked against the
  semester and, on import, checked again just before it is imported, so a later row sees what an
  earlier one created. Nothing existing is overwritten.
- `PlacementHistory` (nim, class): any student status; class gender must match; a student already placed
  that semester is reported. No roster sync, so only imported grades become course enrolments.
- `GradeHistory` (nim, subject_code, score, letter, teacher_nidm): the student must be placed that
  semester; the offering subject × class is created with the subject snapshot and the muhadhir when
  missing (later rows of the same file reuse it without a NIDM); grades are stored final, letter from the
  archive (point from the scale) or resolved from the score; the offering is marked finalised.
  `course_enrollments.grade_note` records "Imported from the archive of …" or a correction reason.
- `App\Actions\Teaching\CorrectGrade`: one grade of a closed semester, maintenance mode only, reason
  required; pencil buttons on the admin student record KHS (`x-khs-table :correctable`). A given letter
  wins over the score, so the dialog prefills the letter only for letter-only grades.

v3 Step 4 (2026-10-28) — one exam seat per mahasantri per period (D7, replaces the per-exam seating of
v2 Step 3):
- `exam_period_room` (the period's rooms) and `exam_seats` re-keyed to period × student (room, seat
  number; unique per period × student and per period × room × seat). `exam_periods.seats_assigned_at`;
  exam sessions no longer have rooms or seats. Migration `2026_11_10_000001`: each period keeps the union
  of its exams' rooms, old per-exam seats are dropped, and a period that had seats goes back to draft
  (shuffle once more).
- `ManageExams`: `setRooms()` (clears seats when changed), `assignSeats(ExamPeriod)` shuffles every
  participant once per gender into the period's rooms of that gender (by room name, seat numbers from 1
  per room, capacity checked), `participants()`. Adding, deleting or changing the subject of an exam
  clears the seats. Publishing needs `seats_assigned_at`. The clash check keeps class and invigilator;
  rooms may be shared at the same time by design.
- `ExamEligibility::check()` returns the period `seat` once (subjects no longer carry a seat). The card
  prints room and seat in a box above the subject schedule; the admin participants tab shows each seat;
  each exam's rooms are derived from where its mahasantri sit.
- `phpunit.xml` sets `memory_limit` 512M: the whole suite in one process outgrew the 128M CLI default.

v3 Step 5 (2026-10-28) — cash book (D8, D9):
- `cash_accounts` (Kas / bank, opening balance at the start of `opening_date`), `cash_categories`
  (income / expense, seeded with starter categories), `cash_entries` (other income, expense, transfer
  halves sharing `transfer_id` and one MUT number; BKM/BKK/MUT numbers per year via NumberSequence;
  voided with reason, never deleted), `payments.cash_account_id`.
- Tuition is **not copied** into cash entries: a verified payment is income of `payments.cash_account_id`,
  dated `paid_on`. A void payment drops out by itself. The account is chosen when staff record the
  payment (Petugas Pembayaran: no choice), or when a transfer / handover is verified
  (`ReviewPayments::verifyTransfer|completeHandover(..., $cashAccountId)`), falling back to the default
  account per method (settings `cashbook.default_cash_account|default_bank_account`). Payments verified
  before the cash book are booked once per method (`ManageCashBook::assignUnbooked`).
- `App\Support\CashBook`: `balance()` (opening + payments + entries from `opening_date`), `ledger()` with
  running balance, `summary()` by category (transfers excluded), `balances()`, `accountsFor()`.
  `App\Actions\Finance\ManageCashBook`: accounts, defaults, categories, `record()`, `transfer()`,
  `void()`, `closeThrough()` (setting `cashbook.closed_through`, only forward, only ended months;
  entries on or before it need maintenance mode), `assignUnbooked()`.
- Pages (Admin Keuangan, Superadmin): **Buku kas** (`/finance/cashbook`: ledger, entry/transfer/void
  dialogs, Excel export, close books; report tab) and **Rekening & kategori** (`/finance/cash-accounts`).
  Cash report PDF `/finance/cash-report?from=Y-m&to=Y-m` (`PrintDocument::CashReport`, letterhead,
  signature dialog). Finance dashboard shows account balances. Expense proofs: private file kind
  `cash-proof`, finance staff only.
- Previous-year finance on the shared **Data tahun sebelumnya** page (`finance.history`, same component as
  `admin.history`; types filtered by role; `HistoryImporter::needsSemester()`): `BillHistory` (one row per
  mahasantri: bill with one line + one verified payment, `PaymentSource::Import`) and `CashHistory`
  (income/expense rows via `ManageCashBook::record`).

v3 Step 6 (2026-10-28) — letters (D10, D12):
- `letter_types` (code, subject none|student|teacher, requestable, template, default signatory/stamp,
  print_marks; five seeded), `letters` (number, year + sequence unique, type, student/teacher, request,
  recipient, subject line, final body, issued_on/by, signatory/stamp, cancelled_* — never edited or
  deleted), `letter_requests` (pending|approved|rejected), `incoming_letters` (agenda number AGD/year/…,
  scan, disposition, done).
- `App\Support\LetterNumbering`: format in settings `letters.number_format` (default
  `{nomor}/MA/{kode}/{bulan-romawi}/{tahun}`, only those tokens, `{nomor}` required), `letters.padding`,
  `letters.start.{year}`; one counter per Gregorian year for all types in `number_sequences`
  (`SURAT/{year}`), taken under `lockForUpdate` inside the issue transaction:
  `max(last + 1, start)`. A start at or below a used number is refused.
- `App\Support\LetterTemplate::fill()`: placeholders from SIAKAD (mahasantri, muhadhir, active semester,
  date, purpose, institution, Mudir); unknown placeholders stay visible.
- `App\Actions\Letters\ManageLetters`: types, numbering, `issue()` (optionally from a request: approves it and
  notifies the mahasantri), `cancel()`, `request()` (notifies Admins, grouped), `reject()`,
  `recordIncoming()`, `updateIncoming()`.
- PDF `letters/{letter}/pdf` (`records.letter`: letterhead, Nomor/Lampiran/Perihal, Kepada, body
  paragraphs, signature dated `issued_on`; cancelled → "DIBATALKAN" watermark, staff only). The letter's
  own signatory/stamp are the default; `PrintMarks::chosen()` applies the staff print dialog, preset by
  `<x-print-button :preset>`. `PrintDocument::Letter` is left out of the per-document defaults
  (`withDefaults()`). Incoming scans: private file kind `incoming-letter` (Admin, Superadmin).
- Pages: Superadmin **Jenis surat** (numbering form with token buttons and live example, types);
  Admin **Surat keluar** (register, compose dialog, requests) and **Surat masuk**; mahasantri **Surat
  saya**. Admin only (no Petugas Surat role: the plan default).

v3 Step 7 (2026-10-28) — muhadhir teaching documents (D13–D16):
- `course_offerings.joined_to_id`: offerings taught together point to a lead (the lowest id); a class or
  joint group is the lead plus its members (`CourseOffering::teachingLeadId()`). Joining requires the same
  semester, subject and muhadhir and no uploads yet; merging groups is allowed; splitting only before
  any upload. Done by Admin on **Dokumen mengajar** (not on the semester page, to keep all of it in one
  place).
- `teaching_documents` (lead offering, kind rps|journal, version, file, status waiting|accepted|returned,
  reviewer, note): every upload is a new version; only the latest waiting version can be reviewed;
  returning needs a note. Uploads by the offering's muhadhir only; the version is taken after locking the
  lead offering row (PostgreSQL refuses `FOR UPDATE` with `MAX()`). Notifications: upload → Admins;
  review → the muhadhir. Files: private kind `teaching-document` (muhadhir, Admin, Superadmin, monitor).
- Journal fields on meetings (`class_sessions.material|method|journal_note`). `App\Support\TeachingJournal::rows()`
  merges the group's meetings by date, taking each journal field from whichever class has it, so the
  muhadhir fills it once. PDF `teaching/{offering}/journal` (landscape, letterhead, hand-signed block).
- Pages: muhadhir **Dokumen** tab (`ustadz.offerings.documents`), overview **Dokumen mengajar**
  (`/teaching-documents`, Admin/Superadmin review and join, academic monitor read-only), Excel export.
  No deadlines or reminders (D16).

v4 Step 1 (2026-10-28) — dropdown and upload fixes (D17, D18):
- Flux select override (`resources/views/flux/select/`): placeholder not disabled; a hidden empty option
  for selects without one, so an empty value never shows a real option as chosen. The select index is
  not Blaze-folded, because folding renders the variant with a placeholder slot. Pages whose filter
  falls back to a default now bind that default (`AcademicRecordPage::rendering()`, wali child).
- One upload limit (`siakad.uploads.max_kb`, 10 MB) for every file rule and the Livewire temporary
  upload; the limit is in a `<meta name="upload-max-kb">` and `upload-limit.js` stops larger files in
  the browser with a toast. The PHP "failed to upload" message no longer shows the raw field key.
- "Letter" (grade letter, "Huruf") is no longer used for correspondence: the request form says
  "Letter type" and the print preset "Official letter".

v4 Step 9 (2026-10-28) — where unverified payments are stuck:
- `App\Support\PendingPayments` derives a stage for every unverified payment (nothing is stored):
  cash not handed over (held by its recorder), handover not verified (waiting with the receivers), or
  transfer not checked (waiting with the reviewers). Receivers and reviewers follow `ReviewPayments`:
  finance-office payments need an Admin; payer and collector payments also Admin Keuangan.
- Page **Pembayaran belum diverifikasi** (`/finance/pending`, Admin Keuangan, Admin, Superadmin): totals
  per stage, a summary per holder with the oldest wait, filters, and **Ingatkan**, which notifies the
  holder (or everyone with a receiving role) through `Notify::remindOnce`, keyed per holder and day.
  The finance overview links to it from "Menunggu verifikasi".

v4 Step 6 (2026-10-28) — adding a fee to existing bills (D23):
- `App\Actions\Finance\AddFeeToBills` (preview, handle) on the Fees page ("Tambahkan ke tagihan yang ada").
  It uses `GenerateBills::bestRate()` and `describe()`, so the line matches what generation would have
  billed. Each scholarship on the bill is recomputed on the larger gross; only the increase is added as
  an extra negative line ("Beasiswa: X (fee)"), capped at what is left of the bill.
- Skipped: void bills, bills that already have the fee (checked again under a row lock, so repeating
  is safe), one-time fees already billed in any semester, and students without a matching rate.
  `Bill::recalculate()` sets the status, so a paid bill becomes partly paid. Mahasantri and wali are
  notified; the change is audited through the bill lines.

v4 Step 3 (2026-10-28) — ijazah details (D22):
- Instead of a separate education table (as first planned), `student_documents` / `teacher_documents`
  gained `education_level` (`EducationLevel`), `institution`, `graduation_year` and `degree_title`
  (gelar, muhadhir only). Review, file access, reminders and counts stay as they were.
- "One document per type" is now a partial unique index for KTP/KK; ijazah are unique per owner and
  level. A muhadhir adds an empty ijazah row ("Tambah ijazah lain") and may remove one that has no file;
  a mahasantri has exactly one (levels MA/SMA, pesantren, other).
- `UploadDocument::handle()` requires the details for an ijazah and saves them with the file, so changed
  details are verified again with the re-upload. The gelar stays separate from the printed title.
- My documents keys uploads by document id (several ijazah).

v4 Step 4 (2026-10-28) — schedule clashes as a question (D21):
- `ScheduleClashes::joinable()`: a clash with an offering of the same subject and muhadhir in another
  class may be a joint class. `ManageCourseOfferings::save(..., bool $joint)` still refuses other clashes
  (key `starts_at`); for joinable ones it throws key `joint_class` until the caller confirms, then saves
  and calls `ManageTeachingDocuments::join()`. Members of the same group never clash with each other.
- `join()` now also accepts a class without documents into a group whose lead already has them (a putri
  class added after the putra RPS); it still refuses when documents would end up off the lead.
- The semester page asks "Kelas gabungan atau salah input?" in the offering form and marks joint classes
  ("Gabungan dengan …"); the timetable draws a joint group in one slot as one block ("Putra + Putri").
  Copying offerings re-joins classes that were joint in the source semester.

v4 Step 5 (2026-10-28) — classes move up (D20), with the answers of 2026-10-28:
- **Start fresh:** classes that existed got `last_semester_id` = the semester active at migration; they
  keep their fixed name and level and can be used up to that semester. New classes are cohorts:
  `label` ("Putra A"), `entry_semester_id`, `start_level`. `ClassGroup::levelIn()` adds the number of
  semesters since entry (`Semester::ordinal()`: two per academic year, from `starts_on`); `nameIn()` is
  "Semester {roman} {label}"; `usableIn()` from entry until past `MAX_LEVEL`.
- `class_groups.name/level` hold the values of the current semester; `ManageClassGroups::moveUp()` refreshes
  them when a semester is activated (`SemesterLifecycle::activate`). Pages about another semester use
  `presentIn($semester)` (a display copy, never saved).
- Snapshots: `class_enrollments.level` (with `class_name`) and `course_offerings.class_name`, filled by
  model `saving` hooks whenever the class is set, so history never changes; offering displays use
  `class_name`. Editing a class refreshes the snapshots of open semesters only.
- Placements and offerings require a class in use that semester. "Carry forward" maps a cohort to itself;
  older classes to the class one level up. Copying offerings skips classes whose level differs (subjects
  are assigned by hand, per the client). Fee rates copy by level (`CopyFeeRates`), skipping classes with
  no counterpart. The placement history import matches class names as they were in that semester.

v4 Step 7 (2026-10-31) — managed templates with a designed look (D24):
- Every .xlsx SIAKAD hands out goes through `SpreadsheetDownload`: green bold header, bordered cells,
  column widths from the content, header row frozen. `templatePath()` adds a grey example row and an
  "Instructions" (Petunjuk) sheet with each column's description.
- `App\Support\Templates`: slots `import.*`, `history.*`, `teaching.rps|journal`. `document_templates`
  keeps every upload as a version (no file = back to built-in). Excel replacements must still have the
  required columns; Word replacements may only use known placeholders. The import pages download the
  slot in use.
- `TeachingTemplates` (PhpWord): designed RPS (identity table, 16-meeting plan, references) and journal
  (landscape, one `${no}` row cloned per meeting from `TeachingJournal::rows`), both with letterhead and
  signature block; `fill()` works on the default or a replacement. Muhadhir Dokumen tab: "Unduh templat
  RPS/jurnal" (`teaching/{offering}/template/{kind}`, same access as the journal PDF). Page **Templat**
  for Admin, Superadmin, academic monitor. Letter templates follow in Step 8.

v4 Step 8 (2026-10-31) — letters from Word templates (D19):
- Letter types are template slots `letter.{id}` on the Templates page (starter .docx from
  `LetterDocuments::defaultFile()`: letterhead, number, subject, recipient, `${isi}`, signature block with
  `${ttd}` and `${stempel}` images). Allowed placeholders: `LetterDocuments::placeholders()` (letter fields
  plus every body placeholder without braces).
- `letters.document_template_id` pins the version in use when the letter is issued (null = built-in PDF
  layout), so a later template never changes a sent letter. Files are filled on demand
  (`LetterDocuments::render`: multi-line text kept, signature/stamp from `PrintMarks`).
- `DocxToPdf` runs LibreOffice headless with its own profile per run (90 s timeout); found via
  `siakad.libreoffice` or usual paths. Without it, or on failure (reported), the letter downloads as .docx;
  staff can always get the .docx (`?format=docx`). Cancelled letters keep the built-in layout (DIBATALKAN).
  The plan's queued conversion was not needed: letters are rendered on demand like the PDFs.

v5 Step 1 (2026-11-04) — discussion rooms (D26, D27):
- Tables `discussions`, `discussion_members`, `discussion_messages`, `discussion_files`,
  `discussion_notes` (not `rooms`: that is the exam room table). `DiscussionKind`: bimbingan | lpppk.
- `DiscussionAccess`: bimbingan rooms for their lead and members, LPPPK for every active mahasantri and
  muhadhir (member row made on the first visit); Admin, Superadmin and the academic monitor see and
  moderate everything, the lead muhadhir moderates their group. `whyNotPost()` gives the reason
  (closed, locked, muted).
- `ManageDiscussions`: post (text and/or up to 5 files, reply), hide (author or moderator; text kept),
  mute until a time or until lifted, lock, close, notes (author or moderator edits; removing hides),
  read markers and unread counts. Notifications: bimbingan members get one grouped notification per
  room while unread; LPPPK only tells the author of the message replied to.
- Page `discussions/{discussion}`: chat refreshed every 5 s while visible (`wire:poll.5s.visible`),
  "show earlier" in steps of 50, Files, Notes and Members tabs. The post check is computed once per
  render (a computed `null` is not cached by Livewire). Files are served as `discussion-file` to whoever
  may view the room, and not once the message is removed.

v5 Step 2 (2026-11-04) — bimbingan penelitian dan penulisan (D25):
- Bimbingan groups are `discussions` of kind bimbingan. Admin, Superadmin and the academic monitor manage
  them on **Kelompok bimbingan** (`bimbingan/groups`): name, description, lead muhadhir, mahasantri
  (search and add, remove), close / reopen. A new lead takes over; the previous lead's member row is
  removed (their messages stay). New members are told.
- Muhadhir and mahasantri: **Bimbingan** (`bimbingan`) lists their groups with the last message and the
  unread count; the sidebar item shows the total unread (navigation items may name a `badge`).
- The demo data seeds a writing group led by Ahmad with two mahasantri, a message and a note.

v5 Step 3 (2026-11-04) — LPPPK channels and moderation (D28):
- LPPPK channels are `discussions` of kind lpppk, created, renamed and closed by Admin, Superadmin and the
  academic monitor on **LPPPK** (`lpppk`); every active mahasantri and muhadhir sees them, with unread
  counts that also cover channels never opened (`ManageDiscussions::unreadLpppk`).
- `lpppk_sanctions` (one row per person): mute in every channel until a time or until lifted, or restrict
  (no access to LPPPK). `ModerateLpppk` (staff only, never on staff) tells the person, with the reason.
  `DiscussionAccess` applies them to LPPPK only; bimbingan groups are not affected. Page **Moderasi LPPPK**
  (`lpppk/moderation`). Per-channel locking and message removal stay in the room itself (Step 1).
- Sidebar badges are worked out only for items that name one (bimbingan, lpppk).
- The demo data seeds the channels Penelitian, Pengembangan, Pengabdian and Umum.

v5 Step 4 (2026-11-04) — articles (D29):
- `articles` (working copy: title, summary, Markdown body, keywords, status draft | in_review |
  changes_requested | published | withdrawn, review_round, code `ART-{year}-{id}` given on the first
  publication), `article_reviews` (one decision per muhadhir per round) and `article_versions` (a snapshot on
  every publication).
- `ManageArticles`: mahasantri send for review; any other active muhadhir approves or asks for changes (note
  required); `APPROVALS_NEEDED` = 2 approvals in the current round publish (under a row lock, so two
  approvals at once publish once). Muhadhir publish directly. Editing a published or withdrawn article
  makes the working copy a draft; the published version is unchanged until the next publication. Drafts
  never sent can be deleted; published articles are withdrawn by their author or staff.
- Events `ArticlePublished` (with the version) and `ArticleWithdrawn` are where the CMS integration
  (Step 5) hooks in.
- Markdown is rendered with `Str::markdown` (`html_input: strip`, no unsafe links); styles in `.article-body`
  (app.css) instead of a typography plugin.
- Visibility: author, every muhadhir and the staff who oversee; published articles to every active user.

v5 Step 5 (2026-11-04) — CMS integration for articles (D31, D32; spec v1.1):
- Settings `services.cms.*` (`CMS_WEBHOOK_URL`, `CMS_WEBHOOK_SECRET`, `SIAKAD_API_KEY`, `CMS_ARTICLE_TYPE`,
  `CMS_ANSWERED_BY`); the integration is off while the URL or secret is empty.
- `CmsClient`: HMAC-SHA256 of "{timestamp}.{raw body}" in `X-Siakad-Timestamp` / `X-Siakad-Signature`, the
  exact JSON bytes sent (empty for GET/DELETE), 15 s timeout; every call logged in `cms_requests`
  (direction, endpoint, subject, status, duration, request id, short response or error).
- Jobs `PushArticle` (§3.1, latest version; `id` = article code), `WithdrawArticle` (§3.3; 404 = nothing to
  take down) and `CheckArticle` (§3.2) share `CmsArticleJob`: 5 tries, backoff 1/5/15/60 min on 5xx and
  connection errors, `429` released after `Retry-After`, other 4xx recorded in `articles.cms_error` and not
  retried. Listeners on `ArticlePublished` / `ArticleWithdrawn` dispatch them after commit.
- Articles keep `cms_id`, `cms_status`, `cms_review_note`, `cms_public_url`, `cms_changes_pending`,
  `cms_sent_version`, `cms_sent_at`, `cms_checked_at`. The article page shows them ("Di website") with
  "Kirim ulang" and "Periksa status". `siakad:cms-check` reads every sent article daily.
- The scheduler runs `queue:work --stop-when-empty --max-time=55` every minute (D32).
- Superadmin **Integrasi CMS**: configuration check (secret length, API key, queue backlog, failed jobs),
  "Uji koneksi" (GET of a non-existent article: 404 proves the signature, 401 does not) and the call log.

v5 Step 6 (2026-11-04) — Tanya Hukum (D30; spec §4.1, §3.4):
- `routes/api.php` (new): `POST /api/cms/legal-questions`, throttled 60/min. `VerifyCmsRequest` checks the
  Bearer key (`SIAKAD_API_KEY`), the timestamp (±300 s) and the HMAC signature of the raw body, all in
  constant time; 403 while the integration is not set up, 401 otherwise; every inbound call is logged.
- `ManageLegalQuestions::receive()`: idempotent on `cms_question_id` (the Idempotency-Key; a concurrent
  duplicate is caught by the unique index) → 201 `{"id": "SIAKAD-Q-000123"}` or 200 for a repeat; 422 JSON
  errors; `callback_url` must be on the CMS host (no SSRF). The asker's name is dropped when anonymous.
  Each question gets a `discussions` row of kind `tanya_hukum` (access as LPPPK, `created_by` null).
- Answers are versions (`legal_answers`: draft → awaiting → approved → sent; superseded when a correction
  is sent). Any muhadhir edits the draft; the last to save is the drafter and cannot approve. Two other
  muhadhir approve (`legal_answer_approvals`, under a row lock), then `SendLegalAnswer` posts §3.4 to the
  callback with the article job's retry rules; the CMS's `question_status` and `correction_pending` are
  kept. "Kembali ke draf" drops approvals; "Koreksi jawaban" starts a new version from the sent one.
- Pages **Tanya Hukum** (`tanya-hukum`, linked from LPPPK with the count not answered) and the question page
  (answer form, approvals, versions, link to its discussion).


v6 Step 1 (2026-11-07) — Bills grid "Rekap angsuran" (D33):
- `App\Support\InstallmentGrid::build(semester, user, role, class, search, gender)`: the semester's bills
  (not void) within `BillAccess::scope`, with their verified and unverified payments in one eager load, the
  class from `class_enrollments`, and arrears in one grouped query (net − paid of Unpaid/Partial bills in
  semesters with a lower `Semester::ordinal()`). Columns = the highest `max_installments` of the semester.
  Cells, by payment order: `paid` (verified), `pending` (unverified), `none` (beyond this bill's limit),
  `done` (bill paid in fewer instalments), `open`.
- Tagihan page: `view=grid` switches to the grid (per semester only, so "Semua semester" is hidden and
  switching picks the active one), filters class and Putra/Putri (finance office; a collector already sees
  one gender) and the search. Open and pending cells link to the bill; arrears link to the list filtered on
  the NIM, all semesters, Belum lunas. Excel (`rekap-angsuran-{semester}.xlsx`: V / ? / -) and print
  (`print:` classes hide the controls). Covered by the N+1 check.

v6 Step 2 (2026-11-07) — Kritik & saran (D34, with the note "record sender name"):
- `feedback`: sender (`user_id`, always kept), the role they acted in, category (`FeedbackCategory`), subject,
  message, `anonymous`, status (`FeedbackStatus`: new → in_progress → done), reply, `replied_by`, `replied_at`.
- `ManageFeedback`: `send` (10 per person per 24 h; notifies Admin and Superadmin, grouped
  `feedback:new`), `reply` (sets the status, default done; replacing a reply is kept in the audit log) and
  `setStatus`, both notifying the sender; only Admin and Superadmin handle messages.
- `Feedback::senderLabel()`: "Anonim" for anonymous messages unless the reader holds Superadmin. The inbox
  search covers subject and message only, so it cannot reveal anonymous senders; the export uses the
  same label.
- Pages **Kritik & saran** (`feedback`, every role but Admin/Superadmin: form and own messages with replies)
  and the inbox (`feedback.inbox`, Admin/Superadmin: status tabs with counts, filters, detail with reply and
  status, Excel). The sidebar badge counts new messages.

v6 Step 3 (2026-11-07) — Muhadhir evaluation (D35):
- `evaluation_periods` (one per semester: dates, closing question, `required_for_khs`) and
  `evaluation_questions` (group, statement, position, active) are audited. `prepareQuestions` copies the
  active statements of the latest earlier semester, or the defaults.
- Anonymity by storage: `evaluation_scores` keeps only a count per (class, statement, score),
  `evaluation_comments` has no author or time and is read in random order, and `evaluation_submissions`
  (student × class) has no id or time; none of them is audited. A statement with answers cannot be
  reworded (deactivate it and add another).
- `ManageEvaluations::submit` checks the period is open, the student follows the class, and every active
  statement has 1–5; the primary key stops a second answer. `results()` uses five queries per semester
  and hides averages, spread and comments below `MIN_RESPONSES` (3).
- Pages: **Evaluasi muhadhir** (`evaluations`; Admin/Superadmin setup and results, the academic monitor
  results only; Excel), the mahasantri form (`mahasantri.evaluations`, menu badge with the classes left,
  dashboard reminder) and **Evaluasi saya** (`ustadz.evaluations`, own classes once the period closed).
- `required_for_khs`: while open, the mahasantri's own KHS page and PDF for that semester wait until every
  class is evaluated; staff and wali are not affected.

v6 Step 4 (2026-11-07) — App appearance (D36):
- Settings `app.name`, `app.short_name`, `app.login_title`, `app.login_text` (empty = default) and the
  images `app_logo` (moved from Identity, same key), `app_icon` and `login_background` in
  `Branding::IMAGES`. `Branding::appName()` falls back to `config('siakad.app_name')` (APP_NAME),
  `appShortName()` to the institution's short name, then "SIAKAD".
- `Branding::applyToConfig()` runs after boot (quietly skipped without a database) and sets `app.name`
  and `mail.from.name`, so the browser tab and Laravel's emails follow the setting.
- Icons (tab, apple-touch, manifest) come from `iconPath()`: the app icon, else the app logo, else the
  built-in ones; the manifest uses the app name and short name. `brand/login-background` is public.
- Sidebar brand: short name. Login layout: app name under the logo, the welcome title and text, and the
  background photo with the form on a card. Documents keep `institution.*` and the institution logo.
- Identity and Tampilan aplikasi share `BrandImagesPage` and `<x-brand-images>`; each page only
  accepts its own images. Push pop-ups keep the event title and use the app icon.

v6 Step 5 (2026-11-07) — API foundation (D37–D41):
- Packages: `laravel/sanctum` ^4.3 (token guard only: `sanctum.guard = []`, expiry `SANCTUM_TOKEN_DAYS`,
  pruned daily) and `dedoc/scramble` ^0.13 (docs of `api/v1` at `/docs/api`, gate `viewApiDocs`:
  Superadmin or `API_DOCS_PUBLIC`; export to `docs/api/openapi.json`). `personal_access_tokens` adds
  `platform` and `fcm_token` (one row per device).
- Middleware on `/api/v1`: `auth:sanctum`, `api.account` (inactive → token deleted, 401
  `account_inactive`; temporary password → 403 `password_change_required` except me/password/logout/app),
  `api.role` (`X-Role` header checked against the user's roles, or the only role; stored as a request
  attribute that `ActiveRole::get()` reads before the session, so `role:` middleware and Actions work
  unchanged), `throttle:api` (60/min per token) and `throttle:api-login` (5/min per ID and IP).
- `IssueApiToken` (password, then 2FA code or recovery code via Fortify's provider; `two_factor_required`
  as a 422), `ChangeOwnPassword` (also clears the temporary password and deletes the other tokens).
  `ResetUserPassword` deletes the user's tokens.
- Signed downloads: `ApiFiles::url()` signs `api/v1/files/{kind}/{id}` for 10 minutes with the user and
  role; `FileController` sets them on the request and runs `PrivateFileController`, so the access rules
  are the web ones.
- Endpoints: app info, login/logout, devices, push token, me, profile (per role: `UpdateOwnProfile` or
  `UpdateUserProfile`), password, notifications. Form requests (`LoginRequest`, `PasswordRequest`,
  `ProfileRequest`) document the bodies; the Actions still validate in full.
- `ApiDocs::configure()` adds the bearer scheme and the `X-Role` header to the spec. Web: Pengaturan →
  Perangkat aplikasi lists and signs out devices. Guide for app developers: `docs/API.md`.

v6 Step 6 (2026-11-07) — API for mahasantri and wali (D37, D41):
- `/student/*` (role student): dashboard, classes (timetable), class detail (meetings with own attendance,
  materials, assignments with own submission, quizzes with own attempts), assignment submission
  (`ManageAssignments::submit`), quizzes (start / show / answer one question / submit via
  `ManageQuizzes`, expiry checked on every call, correct answers never sent), exams
  (`ExamEligibility`), letters (`ManageLetters::request`), supervision, evaluation (`ManageEvaluations`).
- `/students/{student}/khs|transcript|bills|activities` serve the mahasantri, their wali and academic
  staff (`StudentAccess::canView`); the KHS keeps the evaluation rule for the mahasantri. Transfers:
  `POST /bills/{bill}/transfers` through `ConfirmTransfer` (canPay). `/guardian/children` lists the wali's
  children. `/documents` (student, teacher) uses `UploadDocument`. `/feedback` for every role.
- PDFs (D41): `ApiFiles::pdf()` signs `api/v1/pdf/{document}` (khs, transcript, exam-card, letter,
  receipt); `PdfController` acts as the signed user and role (`ActsForSignedUser`, shared with
  `FileController`) and calls the web PDF controller, so access rules and the PDFs are the web ones.
- Docs grouped with Scramble `#[Group]` (App, Auth, Account, Notifications, Feedback, Files, Documents,
  Records, Mahasantri, Wali santri). The class forum comes with the discussions in Step 8.

v6 Step 7 (2026-11-07) — API for muhadhir (D37, D41):
- `/teacher/classes` (with semesters, counts, finalised, joint) and `/teacher/supervisees` (class,
  attendance, IPK). Per class, `/teacher/classes/{offering}/…` checks `OfferingAccess::teaches`: meetings
  (`ManageMeetings`, journal fields, attendance sheet and summary), materials (`ManageMaterials`, multipart
  POST to change), assignments (`ManageAssignments`: CRUD, submissions, grade, copy to grades), quizzes
  (`ManageQuizzes`: settings, questions with correct options, publish, attempts and essay points, copy to
  grades), grades (`ManageGrades`, `ImportScores` preview/apply, finalise) and teaching documents
  (`ManageTeachingDocuments`).
- Forums (`/forums/{class|supervision}/{id}/threads…`) wrap `ManageForum` with the `OfferingForum` /
  `SupervisionForum` contexts for mahasantri and muhadhir; moderation stays with the action.
- `StudentAccess` lets a pembimbing akademik read their supervisees' KHS, transcript and activities;
  `canViewBills` keeps bills from them.
- Signed downloads renamed from `api/v1/pdf` to `api/v1/downloads/{document}` (`ApiFiles::download`), now
  also `score-template`, `teaching-template` (kind rps/journal) and `teaching-journal`; parameters can be
  models or a fixed list of values.

v6 Step 8 (2026-11-07) — API for discussions, articles and Tanya Hukum (D37):
- `/discussions` (bimbingan: own groups, or all for overseers; lpppk: channels) with `unread` from
  `ManageDiscussions::unread` / `unreadLpppk` and the latest message; per room (`DiscussionAccess`):
  details with members, `moderator`, `cannot_post`; messages oldest first with `after_id` (polling, D27) or
  `before_id`, read marker moved to the newest returned; send (`post`, multipart files), hide, files
  (signed `discussion-file` links), notes (errors mapped from `noteTitle`/`noteBody` to `title`/`body`),
  mute/unmute, lock.
- `/articles` wraps `ManageArticles` (mine, review queue, show with `body_html`, reviews, CMS status for the
  author and overseers, and a `can` block mirroring the page's buttons; save, submit, publish, review,
  withdraw, discard, CMS resend/check jobs).
- `/tanya-hukum` (`TanyaHukumController`, named apart from the CMS webhook's `Api\LegalQuestionController`)
  wraps `ManageLegalQuestions`: list by state, detail with the open version, approvals and sent versions,
  draft, submit, approve, reopen, correction, resend.
- Room, channel and sanction management stays for Step 9 (staff).

v6 Step 9 (2026-11-08) — API for academic staff (D37):
- `/admin/*` (role admin, superadmin; the monitor on activities, monitoring, teaching documents, bimbingan
  groups, LPPPK and evaluation results, with Admin-only writes checked in the controller as on the web):
  academic years and the semester lifecycle (`SaveAcademicYear`, `SemesterLifecycle`), study programs,
  subjects, rooms, classes, grade scale (read), placements (`ManageClassEnrollments`), classes kuliah
  (`ManageCourseOfferings`, `joint_class` answered with `joint: true`), exams (`ManageExams`,
  `ExamEligibility`), people (`CreateStudent`/`UpdateStudent`, `CreateTeacher`/`UpdateTeacher`,
  `SaveGuardian`; temporary passwords returned once; `ResetUserPassword` and login on/off guarded by
  `accountManageableBy`), documents (`ReviewDocument`), supervision, activities (`RecordActivity`), letters
  and incoming letters (`ManageLetters`, `LetterTemplate::fill` for drafts), teaching documents
  (`ManageTeachingDocuments`), grade unlock (`ManageGrades`), bimbingan groups and LPPPK
  (`ManageDiscussions`, `ModerateLpppk`), feedback (`ManageFeedback`) and evaluation (`ManageEvaluations`).
- Moved out of pages so web and API share them: `ManageReferenceData` (study programs, subjects, rooms,
  removing a class) and `MonitorReport` (the monitor dashboard's figures).
- Web only: imports, previous-year data, grade scale editing; finance comes with Step 10.

v6 Step 10 (2026-11-08) — API for finance (D37):
- `/finance/*`: bills (list within `BillAccess::scope`, the `InstallmentGrid`, one bill with the
  `RecordPayment::allowance` and a `can` block), recording payments (source from the role), generating
  (`GenerateBills` preview/handle), voiding (`AdjustBill`, finance office), instalment limits and voiding
  payments (Superadmin); my cash and handovers (`ReviewPayments::handOver`); a verification queue filtered
  by the active role (the finance office: payer and collector sources; Admin: staff source; Superadmin:
  all) with `completeHandover`, `verifyTransfer`, `rejectTransfer` still checking `mayReceive` /
  `mayReviewTransfer`; the unverified tracker and reminders (`PendingPayments`); fees, rates, adding a
  fee to bills (`AddFeeToBills`), copying rates, scholarships and awards; the cash book (`ManageCashBook`,
  `CashBook` ledger, summary, balances) and the finance overview.
- `ManageFees` now holds the fee type, rate and scholarship saves the pages did inline.
- Downloads add `cash-report` (`from`/`to` months; a new `month` parameter type in `DownloadController`).

v6 Step 11 (2026-11-08) — API for Superadmin (D37, D41):
- `/superadmin/*` (role superadmin): users (`ManageUserAccounts` create, update, staff roles, collector
  scope), settings, identity and appearance with image previews and uploads, signatories, stamps and print
  defaults, letter types and numbering (`ManageLetters`), managed templates (`Templates` upload/revert, a
  `template` download in `DownloadController`), and the audit log.
- `ManageSystem` now holds what the Pengaturan, Identitas, Tampilan aplikasi and Tanda tangan pages saved
  inline: field maps with the setting key and rules per field (`SETTINGS`, `IDENTITY`, `APPEARANCE`), brand
  image upload/removal (also behind `BrandImagesPage`), signatories, stamps and print defaults. The pages
  keep their own form validation and save through it.
- Maintenance mode, backups and the CMS page stay on the web. With this step the API covers every role
  (Steps 5–11); Step 12 (Firebase push) waits for the keys.

v6 Step 12 (2026-11-08) — Push to the mobile app (D39):
- `FirebasePush` (FCM HTTP v1, no extra package): the service-account key from `FIREBASE_CREDENTIALS`
  signs an RS256 JWT exchanged for an access token (cached 50 minutes); one `messages:send` per device
  token (`personal_access_tokens.fcm_token`) with the title, body and `data` {link, notification_id, tag},
  Android `tag` / APNs collapse id so grouped notifications replace each other. A 404 or `UNREGISTERED` /
  `INVALID_ARGUMENT` clears that device's token.
- `Notify::push` dispatches `SendFirebasePush` after the response next to Web Push, only when the key is set
  and the user has a device with a push token; failures are reported, never thrown. `GET /api/v1/app`
  reports `push_enabled`.
- Tests use a throwaway key in `tests/Fixtures/firebase-service-account.json` and fake Google's endpoints.

v7 Step 1 (2026-11-08) — uploads that never reached SIAKAD (D42):
- Two causes. (1) `wire:click="upload(…)"` ran Livewire 4's own `$wire.upload(name, file)` (Livewire resolves
  its built-ins also without `$`: upload, set, get, call, dispatch, watch, commit…), which threw in the browser,
  so the button did nothing on Templates, Dokumen mengajar and My documents. The page methods are now
  `uploadFile()`; `UploadFixTest` fails if a page method takes a built-in's name. (2) `artisan serve` gives PHP
  only `ServeCommand::$passthroughVariables`; without `TEMP`/`TMP` PHP on Windows falls back to `C:\Windows` and
  every temporary upload fails (422, PHP error 6). `AppServiceProvider` adds `Upload::TEMP_VARIABLES`.
- A failed temporary upload shows a toast (`livewire-upload-error` in `upload-limit.js`) besides the field error;
  the cashbook proof and discussion files now show their own field errors (`entryProof`, `uploads.*`).
- `Upload::problems()` (file_uploads off, temporary folder not writable — tried for real, as `is_writable()` on
  Windows only reads the read-only flag — or PHP limits below the upload limit) shows on the Superadmin dashboard.
- Checked: the `mimes:` rules accept Word and Excel files saved by Word, LibreOffice and PhpWord, whatever the
  order of their zip entries, so they stay; the v4 select override still covers every select.

v7 Step 2 (2026-11-08) — student pickers list everyone (D43):
- `App\Support\StudentPicker::filter()` narrows a mahasantri query by search (NIM or name), class in a
  semester (`none` = no class there), gender and active status; `classes()` names the classes as in that
  semester. `rules()` / `fromRequest()` give the API the same parameters (`search`, `class_id`, `gender`).
- `App\Livewire\Concerns\PicksStudents` holds the filter properties (`studentSearch`, `pickerClass`,
  `pickerGender`, `pickerLimit`, `pickerTotal`) and `pickStudents(scope)`; a page may fix the semester or the
  gender (a Putra class lists putra only). Pages extend `App\Livewire\PageWithStudentPicker` (so Larastan
  analyses the trait); the wali form, built on `PersonForm`, uses the trait itself. `<x-student-picker.filters>` and `<x-student-picker.more>`
  ("Menampilkan 50 dari 312", "Muat lagi") are the shared markup; read the total as `$this->pickerTotal`, as it
  is set while the list is read.
- Bimbingan groups, semester placements, scholarships and activities list active mahasantri; the wali form
  every status; LPPPK moderation users (mahasantri and active muhadhir, a "who" filter; a class filter leaves
  the muhadhir out). Rows show the class this semester.
- API: placement and scholarship candidates no longer need `search`, are paginated by 50 with `meta`, and take
  `class_id` / `gender`; `GET /admin/students` takes them too and returns `class`.

v7 Step 3 (2026-11-08) — surat permohonan dispensasi (D47):
- `dispensation_requests` (student, semester, reason, `outstanding` at the time; unique per student and
  semester). `ManageDispensationRequests`: `openSemester()` (the active semester while its bill is unpaid or
  partial), `bills()` (bills still to pay plus the semester's own, with verified payment counts), `submit()`
  (validates, saves, tells Admin on a new request, grouped), `granted()` (an exam dispensation of a period of
  that semester).
- `DispensationLetterController` streams `records/dispensation` (A4): kop, data, bills, reason, the
  mahasantri's and the Mudir's signature places. The Mudir's name is the default signatory of
  `PrintDocument::Dispensation` or `institution.head`; no images are printed (signed by hand). Access: the
  mahasantri, their wali, academic staff (`StudentAccess::canViewBills`) and Admin Keuangan.
- Pages: a card (`partials/dispensation-card`) on the mahasantri's Tagihan with the form, read-only per child on
  the wali's Tagihan, a link from Ujian when the card is blocked for payment; on the Admin exam period,
  "Diminta" next to the participant and the reason in the dispensation note.
- API: `DispensationController` (show per student, store for the mahasantri), `dispensation-letter` in the
  signed downloads, `dispensation_request` in the participants list.

v7 Step 4 (2026-11-08) — printouts from Word templates (D44):
- `App\Support\PrintTemplates`: slots `print.{document}` for KHS, transcript, exam card, receipt, cash report and
  dispensation request (group "Cetakan"). `common()` / `placeholders()` / `rows()` name what a template may use
  (an upload with any other placeholder is refused); a row is marked by its first placeholder and repeated with
  `cloneRow`, or removed with `deleteRow` when there are no items. `ttd`, `stempel` and `foto` are images;
  `alasan`, `ips_semester` and `catatan` keep their lines.
- One builder per printout (`khs()`, `transcript()`, `examCard()`, `receipt()`, `cashReport()`,
  `dispensation()`) returns values, rows and images from the same data as the Blade view.
  `respond()` returns null without an uploaded template, so each controller falls back to its dompdf view.
- `DocxToPdf::respond()` hands out a filled .docx as PDF (LibreOffice) or as Word (none installed, a failed
  conversion, or `?format=docx`); letters use it too.
- Only a verified receipt is printed from the template; the dispensation request is filled with
  `PrintMarks(images: false)` and the Mudir's name in `${penandatangan}`.
- Word cells now always get a width (TeachingTemplates letterhead and identity, letter signature, printouts):
  LibreOffice collapses a cell without one.

v7 Step 5 (2026-11-08) — article picture (D48):
- `articles.image_path` / `image_caption` (working copy) and the same on `article_versions` (copied when
  published). `ArticleImages::store()` makes a JPEG at most 1600 px wide (on white) under a random name, so a
  version keeps its file; `forget()` deletes a file once neither a working copy nor a version uses it (on
  replace, remove and discard).
- A changed picture makes a published article a draft, like a text change; the website keeps the published
  picture until the next publication.
- `ArticleImageController`: `articles.image` (whoever may read the article, the working copy) and the public
  `articles.public-image` (`/artikel/{code}/gambar/{hash}`, HMAC of the path with the app key; only the latest
  published version, not when withdrawn; cached for a year since the link changes with the picture).
- `PushArticle::payload()` sends `image_url`, `image_caption` and a `<figure>` before the text (spec 1.2).
- API: `image_url` (signed, kind `article-image`) and `image_caption`; `POST`/`DELETE /articles/{id}/image`
  (PUT cannot carry a file); `PUT` keeps the caption unless sent.

v7 Step 6 (2026-11-08) — appearance (D45, D46):
- Sidebar (`layouts/app/sidebar`): the nav sits in `[data-test=sidebar-menu]` (`min-h-0 flex-1 overflow-y-auto`,
  `.sidebar-scroll` thin scrollbar), so Flux's sticky `max-h-dvh` sidebar no longer scrolls as a whole and the
  theme switch and desktop user menu stay at the bottom.
- `wire:confirm`: Livewire's directive sets `el.__livewire_confirm` and cannot be registered twice, but the
  `directive.init` hook runs after it; `resources/js/confirm-dialog.js` replaces the hook there for every
  `wire:confirm`. The answer comes after the click, so it calls `instead()` (stop the click's other handlers)
  at once and runs the action on "yes". `<x-confirm-dialog>` (both app layouts) is a native `<dialog>`
  (focus, Escape, backdrop click cancel): the first sentence as title, the rest as explanation; the danger
  tone (red, warning icon, focus on Batal) when the message starts with remove/delete/withdraw/sign out/end or
  hapus/keluarkan/tarik/akhiri/batalkan, or when the button says `data-confirm-tone="danger"`; `.prompt`
  shows a field and enables the button only for the expected word. Without the dialog on the page, the
  browser's confirm() / prompt() are used.

Data management Step 1 (2026-11-08) — backups on the web (D50):
- `siakad:backup --by=ID` marks a backup made by hand; every backup gets `manifest.json` (`Backups::writeManifest`:
  format, time, kind, who, last migration, rows per table, size and sha256 of `database.dump` and `files.zip`).
  The run fails if pg_dump wrote no file. The clean-up skips backups made by hand.
- `App\Support\Backups`: list (folders named `Y-m-d_His`, newest first; old ones without manifest count as
  daily), find (404 for other names), `archive()` (one .zip, parts stored uncompressed), `delete()` (made by
  hand only), `audit()` (type "Backup" in the audit log), and the state of a run started from the page
  (`.running.json`, treated as stopped after 3 hours; `.last.json`).
- `/superadmin/data` (*Data & cadangan*, Superadmin only): list, "Buat cadangan sekarang", download
  (`BackupDownloadController`), delete. The backup runs as `siakad:backup --by=ID` in its own process
  (`App\Support\BackgroundCommand`: `start /B` on Windows, `nohup … &` elsewhere, the CLI php found by
  Symfony's PhpExecutableFinder), because "after the response" still holds the browser under php-cgi and
  `artisan serve`; the command writes `.last.json` when it ends and the page polls every 5 s meanwhile.
  In tests `BackgroundCommand::start()` throws unless faked: a real process would inherit the test database
  settings and write into the real backups folder (it happened once while the code changed mid-run).

Data management Step 2 (2026-11-08) — restore (D51):
- `App\Support\Restores::problems()` refuses a backup without a SIAKAD manifest, with a missing or damaged part
  (sha256 against the manifest), or whose last migration is not among this SIAKAD's migration files (made by a
  newer version). `import()` takes an uploaded .zip holding exactly `database.dump`, `files.zip`,
  `manifest.json` (nothing else, so no paths), unpacks it as a new backup made by hand (`imported` noted in the
  manifest) and deletes it again when the checks fail.
- `siakad:restore {backup} {--by=}`: state in `.restore.json` (status, step, message, safety backup, token);
  steps safety backup → `down` → `DatabaseRestore` → files (unpacked to `<private>-restoring-*`, swapped with
  `<private>-before-restore-*`, the old one deleted on success, kept and named on failure) → `migrate --force`
  → sessions and jobs emptied, cache cleared → audit entry in the restored database → `up`. Any failure brings
  SIAKAD up again and records the message and the safety backup. A missing `users` table (an empty database)
  is fine.
- `DatabaseRestore` (swappable in tests): `pg_restore --list` gives the dump's tables; current tables not in
  it are dropped (newer migrations), then `pg_restore --clean --if-exists --no-owner --single-transaction
  --exit-on-error`.
- The Data page starts it with `BackgroundCommand` after the password and `PULIHKAN`; since SIAKAD is down
  meanwhile (and its sessions are being replaced), the page follows `/restore-status/{token}` with plain fetch:
  that route is registered in `bootstrap/app.php` `then:` (no web middleware: no session, cookies or database
  cache) and listed in `preventRequestsDuringMaintenance(except:)`.
- Uploads: Livewire's temporary upload limit is the larger of the usual limit and `SIAKAD_RESTORE_MAX_MB`;
  `upload-limit.js` honours `data-max-kb` on an input; every field still validates its own size.

Data management Step 3 (2026-11-08) — deleting data by groups (D52):
- `App\Support\DataGroups::TABLES` puts every table in one of 8 groups or in `KEPT` (users, roles, settings, number
  sequences, framework tables); `NEEDS` follows the foreign keys (Data orang needs Akademik, Keuangan, Surat,
  Artikel; Data dasar needs those and Data orang). `WipeTest` fails when a new table is in no group, or when a
  restricting foreign key between groups is not covered by `NEEDS`.
- Accounts: *Data orang* deletes users with a mahasantri, muhadhir or wali profile; *Akun staf* users with staff
  roles and no profile; Superadmin accounts never. Their references in kept rows (restrict / no action) are set
  to the deleting Superadmin, except `discussion_members.user_id` and `lpppk_sanctions.user_id`, which are
  deleted with the account; cascading and nulling keys need nothing.
- `App\Actions\Superadmin\WipeData`: one transaction; tables in an order where a table goes before those it points at
  (from `Schema::getForeignKeys`), self-references (joined classes, replies) nulled first; then tokens, sessions
  and users. Files of every `*_path` column of deleted tables are removed after the commit. The audit entry
  `data.deleted` (groups, rows, files) is written last.
- `siakad:wipe {groups*} --by=`: Superadmin only, backup first (a failed backup deletes nothing), state in
  `.wipe.json` next to the backups; the Data page starts it with `BackgroundCommand` and polls every 3 s.

After review Step 1 (2026-11-17) — imported grades follow the grade scale (D54):
- Cause found in the dev data: grades imported while the grade scale table was empty all got E (the fallback of
  `GradeScale::resolve()`), and final grades never change with the scale.
- `course_enrollments.from_archive` and `archive_letter` (migration backfills them from the import note: a
  letter counts as given by the archive when there was no score, or when it is a letter of the scale other than
  the score's). `GradeHistory` refuses every row while the scale is empty and sets both flags.
- `ApplyGradeScale`: `changes()` lists imported grades with a score and no archive letter whose letter or point
  differs from the current scale; `handle()` (maintenance mode only, like the import) updates them one by one,
  so each change is in the audit log. The previous-year data page shows the changes ("E → B+: 480") with
  *Terapkan skala nilai* when the grades type is chosen.

After review Step 2 (2026-11-17) — archive bills replace unpaid bills (D59):
- "Sudah punya tagihan untuk semester ini" came from the bills archive import (not placements): the semester's
  bills had been made with *Buat tagihan*, and one live bill per mahasantri and semester is allowed.
- `BillHistory::check()` refuses only a live bill with counting payments, naming its number; `import()` voids a
  live bill without payments through `AdjustBill::void()` ("Diganti data arsip", audited) and then creates the
  archive bill, in one transaction.

After review Step 3 (2026-11-17) — instalments and months per fee (D55, D56):
- `fee_types.max_installments` (1–12) and `months_per_semester` (1–6, monthly fees); `bill_lines.max_installments`
  and `months` keep them as they were when the bill was made (null on discount and archive lines). The migration
  gives existing fees the current `payment.max_installments` and 6 months, and existing lines their bill's
  limit and 6 months for monthly fees, so nothing changes until edited.
- `FeeType::monthsBilled()` replaces `FeeFrequency::MONTHS_PER_SEMESTER`; `GenerateBills::feeLine()` builds a fee
  line (rate × months, description "(5 bulan)", limit, months) for *Buat tagihan* and *Tambah biaya ke tagihan*.
- Fees page and `POST /finance/fee-types` take both; the API leaves an omitted value as it is. Payments still
  follow the bill's limit until Step 4 counts them per fee.

After review Step 4 (2026-11-17) — payments per fee (D55):
- `payment_allocations` (payment, bill line, amount; unique per payment and line). A fee is a bill line with a
  positive amount; a scholarship discount is shared by the fees in proportion to their amounts (largest
  remainder, so the shares add up exactly). `BillFees::of()` gives each fee its due, paid (verified), pending
  (waiting), left, payments used and limit (`bill_lines.max_installments`, else the bill's).
- `RecordPayment` takes `allocations` (line id => amount; `amount` then optional and must equal the sum) or only
  an amount, which `BillFees::spread()` pays into the fees in the bill's order (transfer confirmation, the app,
  the API). Rules per fee (`BillFees::check()`): at most its limit of payments, never more than is left, at
  least the minimum instalment unless it settles the fee, and the last allowed payment settles it. Errors go
  under `allocations.{line id}` (or `amount` for a spread payment).
- Rejected and voided payments stop counting because only verified and waiting payments are read, so their
  allocations release the fees without being deleted. Archive bills get one allocation per payment.
- The migration spreads existing verified and waiting payments over their bill's fees, oldest first, each fee
  up to its due after its discount share; an old overpayment stays with the last fee. Paid amounts do not change.
- `AdjustBill::setMaxInstallments()` can raise one fee's limit (audited "Batas cicilan :fee ..."). Receipts have
  a *Rincian* row (placeholder `${rincian}`, one fee per line).

After review Step 5 (2026-11-17) — paying chosen fees on the bill page (D57):
- *Catat pembayaran* lists the bill's fees with what is left and instalments used / allowed (a fee that cannot
  take a payment is shown disabled). Ticking a fee fills its amount with what is left; a monthly fee also has
  *Bulan*: months x (due / months), and the months left give exactly what is left. *Jumlah* is the read-only
  sum; the page sends `allocations`, and `RecordPayment`'s per-fee errors show under each fee.
- `updatedPay()` handles one fee or the whole list (Livewire sends the list when ticks go together).
- Bill lines show each fee's left and instalments; the Superadmin's *ubah* changes one fee's limit, and
  *Ubah batas cicilan semua biaya* every fee. Each payment in the list shows its fees.

After review Step 6 (2026-11-17) — the grid by fee (D58):
- `InstallmentGrid::build(..., ?FeeType $fee)` reads each bill's fees with `BillFees::forBills()` (one query for
  the payments of every bill). "Left" in the grid is what is not verified yet; waiting money shows a clock.
- No fee (*Semua biaya*, default): a column per fee type billed in the semester (paid / left), then the total
  left. A monthly fee: one cell per month of the bill line (month m is paid when verified money on that fee
  reaches m x (due / months), the last month the whole fee; pending when waiting money does; "none" beyond a
  bill's own months), then paid and left. Another fee: paid, left and instalments used / allowed. A fee view
  lists only bills with that fee. The old "a cell per instalment of the bill" view is gone.
- *Jenis tagihan* (`?fee=`) lists the fee types billed in the semester. The Excel export follows the view
  (`rekap-angsuran-{semester}-{fee}.xlsx`), and the print heading names the fee.
- `GET /api/v1/finance/bills/grid` takes `fee` and returns `mode`, `fee`, `fee_types`, `columns` and per row
  `fees`, `cells`, `due`, `paid`, `pending`, `left`, `used` / `max`.

After review Step 7 (2026-11-17) — API and docs (D60):
- `BillResource` (mahasantri, wali and the finance office) adds `fees` (line id, fee type, due, paid,
  pending, left, instalments used / max, months, payable), `lines[].id`, and each payment's `fees`. Its
  `transfer` block counts per fee (`open_amount`, `min_amount`, `fees` in the order a transfer pays them) and
  drops the whole-bill `instalments_used` / `instalments_max`; docs/API.md lists these changes for the app.
- `PUT /finance/bills/{id}/installments` takes `fee_id` for one fee. OpenAPI exported again.
- Guides: keuangan (fees with instalments and months, the payment form, the grid, archive bills replacing
  unpaid ones), petugas, mahasantri, superadmin (per-fee limit) and admin (grade scale before importing).

After review follow-up (2026-11-17) — monthly fees paid by whole months:
- The minimum instalment does not apply to a payment on a monthly fee that leaves it paid for a whole number
  of months (paid + waiting + this payment is a multiple of due / months), so a fee of less than the minimum a
  month can be paid month by month. Other fees, the per-fee limit and "the last allowed payment settles it"
  are unchanged. `BillFees::monthly()` gives the monthly amount; the error names it.

After-deploy review Step 1 (2026-12-01) — article categories (D61, D62):
- `ArticleCategory` (`kajian-hadits`, `kajian-umum`, `mozaik`; the value is the slug for the CMS) on `articles`,
  `article_versions` (as published) and `article_reviews` (only when an approving reviewer moved the article).
- `ManageArticles::save()` takes `category` (a draft may have none); `submit()` and `publish()` refuse an article
  without one. `review(..., ?ArticleCategory)` moves the article when approving (not when asking for changes)
  and tells the author. Articles from before categories keep none (no backfill); their page asks the author to
  choose one, and *Kirim ulang* refuses until they do.
- The writing and review forms use a segmented choice; lists show the category. The app API takes `category`
  on write and review and returns `category`, `category_label` and the review's `category`.

After-deploy review Step 2 (2026-12-01) — the category to the CMS (D63):
- `PushArticle::payload()` sends `category` (the slug) from the published version (falling back to the article),
  so moving an article in a new working copy changes the website only when that version is published.
- Contract 1.3 (`docs/req/cms/siakad-api-spec.md`, `siakad-openapi.yaml`): type `article` and `category`, required with
  it. `CMS_ARTICLE_TYPE` stays the switch: `research` while the CMS is before 1.3 (it ignores `category`), then
  `article`. The Integrasi CMS page explains which is in use.

After-deploy review Step 3 (2026-12-01) — the guide for the CMS team (D64):
- `docs/req/cms/restructure-writing.md`: contract 1.3 for the CMS (type `article`, `category`), the Artikel section
  (`/artikel`, `/artikel/{category}`, `/artikel/{category}/{slug}`, apart from `/publikasi`), suggested changes
  in the CMS code (reuse `Publication` with type `article` and a category, or a separate model), that the CMS
  does not change a SIAKAD article's category, `public_url` for the new address, existing `research` articles,
  the release order (CMS first, then `CMS_ARTICLE_TYPE=article` in SIAKAD) and a checklist.

After-deploy review Step 4 (2026-12-01) — scholarships for chosen fees (D65):
- `fee_type_scholarship` (no rows: every fee). The rule (full, %, fixed) applies to the gross of the covered fees
  (`BillFees::coveredGross`), and never more than is left of them after earlier discounts (`BillFees::room`);
  `BillFees::scholarshipDiscount()` combines both for generating bills and awarding onto an existing bill.
- A discount line keeps the fee types it covered (`bill_lines.covers`, null: every fee), so changing a scholarship
  later never moves discounts on bills. `BillFees::spreadDiscounts()` shares each discount line only over its
  fees, in proportion to what is left of them, in line order; that is what the per-fee view (D55), the grid and
  receipts show. Existing lines have no `covers` and spread as before.
- *Tambah biaya ke tagihan* grows a scholarship only when its line covers the new fee. The line text names the
  covered fees ("Beasiswa: Tahfidz (SPP)"). The form has *Berlaku untuk: Semua biaya / Biaya tertentu*; the
  list and detail show "Menanggung …".

After-deploy review Step 5 (2026-12-01) — cancelling an award (D66, D67):
- `scholarship_awards.cancelled_at`, `cancelled_by`, `cancel_reason`; the unique key became a partial unique index
  (`scholarship_awards_one_live`, only where not cancelled), so the same scholarship can be given again.
- `ManageScholarshipAwards::cancel()` replaces `revoke()` (which deleted the award): reason required, open semester
  only, removes all the award's discount lines on its live bill (a fee added later can add a second one),
  recalculates the bill (a paid bill becomes partly paid; payments stay), and notifies the mahasantri and wali
  with the new total and what is left. Audited through the award's update.
- Cancelled awards do not count for the quota or "already awarded", and are not billed (`ScholarshipAward::live`).
  `billLine` became `billLines` with `discount()` (the sum on bills that are not void).
- The scholarship page has *Batalkan* with a reason and lists cancelled awards; `DELETE
  /finance/scholarship-awards/{id}` takes a required `reason`, and the award list returns the cancellation.

After-deploy review Step 6 (2026-12-01) — API and docs:
- The article API (category) and award cancel came with Steps 1 and 5. `POST /finance/scholarships` takes
  `fee_type_ids` through `ManageFees::saveScholarship()` (absent: kept; empty: every fee); the list returns
  `fee_type_ids`, `covers_label` and counts live awards. API.md lists the changes (the cancel needs a `reason`);
  OpenAPI exported. Guides: keuangan (fees a scholarship covers, cancelling), mahasantri and muhadhir (categories).

Unused student logins (2026-12-02):
- The import's credentials sheet is not stored and passwords are hashed, so a lost sheet cannot be shown again.
  `ResetUnusedStudentLogins` gives a new temporary password (through `ResetUserPassword`: audited, app devices
  signed out) to mahasantri whose login is active and still waits for the first password change
  (`must_change_password`), and the Mahasantri page downloads one credentials sheet. It follows the list's
  filters; logins already used are never touched.

After-deploy review v2 Step 1 (2026-12-22) — final answer in LPPPK (D68–D71):
- `App\Support\TanyaHukumProgress::of(question, user)` is the one place for a question's stage (discussion, answer,
  approval, sending, sent), what it waits for, and what a person `can` do; the room, the question page and the API
  read it. `mayWrite()`: active muhadhir and those who oversee LPPPK (Admin, Superadmin, academic monitor);
  `mayApprove()`: active muhadhir only. `ManageLegalQuestions` enforces the same two rules.
- The Tanya Hukum room shows the question, `x-legal-progress` and one button for the person's next step, which opens
  the question page (approving happens there, next to the text). New questions also notify those who oversee.
- An approved answer always has *Kirim ulang* while the CMS is set up (`ManageLegalQuestions::resend`); when it is not,
  the page says so. `siakad:cms-check` (daily) queues approved answers untouched for 2 hours, which is longer than
  the job's own retries. This also covers a restore, which empties the queue. A late failure of an older attempt
  no longer marks a sent answer as failed.
- When the CMS accepts an answer, the writer, the approvers and everyone who posted in the room are notified.

After-deploy review v2 Step 2 (2026-12-22) — backup copies on a Raspberry Pi (D72–D75), `deploy/pi/`:
- The Pi pulls over SSH as `siakad-pi` with two keys, each tied to `rrsync` in `authorized_keys`: one reads the backups
  folder (`-ro`), one writes the report folder (`-wo`, `storage/app/backup-copy`). ACLs give the user the backups and
  nothing else of the app. The VPS never connects to the Pi.
- `pull_backup.py` reads every `manifest.json` first (written last, so its presence means complete), copies into
  `.incoming-<name>` with the previous copy as rsync's basis (only changed parts travel), checks sizes and SHA-256, then
  renames. Whatever has a backup's name on the Pi is therefore good. It removes old copies only after that.
- `report.json` (`format: siakad-backup-copy`): `ok`, `code`, `message`, `checked_at`, `backup`, `backup_created_at`, `count`,
  `oldest`, `free_bytes`, `total_bytes`, `env_saved`. Also written after a failed run, with what is still on the Pi.
- `env.gpg` in the backups folder is the encrypted `.env` (`save-env.sh`); `Backups` ignores it (it lists folders only).

After-deploy review v2 Step 3 (2026-12-22) — the VPS shows the Pi's copies (D75):
- `App\Support\BackupCopy` reads `storage/app/backup-copy/report.json`; no folder means no Pi (`allow-pi.sh` makes it,
  `--remove` deletes it). The report comes from another machine: links, large files and odd values are ignored.
- *Late* = the newest backup on the Pi is older than 48 hours, whatever the cause: the Pi is off, cannot copy, or this
  server made no backup. `explanation()` turns the Pi's `code` into words. A single failed night is only shown.
- `siakad:check-backup-copy` (daily 08:00) tells the Superadmins, once per newest copy and week.
- The `.env` copy counts as old when `.env` was changed after `env.gpg` was made. Not in the API (D41: backups are web
  only).
