# After-deploy review plan

Source: `docs/req/afterdeploy-review.md`. Answers given on 2026-12-01 are recorded as decisions D61–D67.

## What I found

- **Articles have no category.** SIAKAD sends `type` from the setting `CMS_ARTICLE_TYPE` (`article`, or
  `research` while the CMS refuses `article`). On the demo, every send of ART-2026-0001 got `422` because the CMS
  accepts only `research`, `journal_article`, `bahtsul_masail`, `thesis` and `book`.
- **In the CMS**, a SIAKAD article waits in an approval inbox (`SiakadArticle`) and becomes an academic
  **Publication** when approved. Publications have a type but no category. The CMS's categories
  (`Category`) belong to website **posts** only. So nothing in the CMS can hold "an article in Kajian Hadits" yet.
- **Scholarships** can already be full, a percentage or a fixed rupiah amount (`ScholarshipType`), but always on
  the **whole bill**: `discountFor()` takes the bill's gross. The discount is shared over the fees in proportion
  (`BillFees::shares`, after-review D55).
- **Withdrawing an award exists** (the × next to an award, `ManageScholarshipAwards::revoke`, API
  `DELETE …/awards/{id}`), but it deletes the award without a reason and leaves no trace on the page. It is
  refused once the semester is closed.

## Decisions

- **D61 Article categories (answers: author chooses, a reviewer may change; a fixed list).**
  - Three categories, built in: **Kajian Hadits** (`kajian-hadits`), **Kajian Umum** (`kajian-umum`),
    **Mozaik** (`mozaik`). Adding one later is a small code change.
  - Every article, by mahasantri and muhadhir, has one. The author chooses it while writing; a draft may be saved
    without it, but submitting for review or publishing needs it.
  - A muhadhir reviewing a mahasantri article may change the category when approving (the change is in the
    review history and the audit log, and the author sees it).
- **D62 Existing articles (answer: none until edited).** Articles written before keep no category. They stay on
  the website as they are; the next time one is published or sent again, the author must choose a category
  first. The article page shows "Pilih kategori sebelum mengirim ulang".
- **D63 SIAKAD sends `type: "article"` and `category` to the CMS (contract 1.3).**
  - `POST /articles` gets a new field `category` (`kajian-hadits`, `kajian-umum` or `mozaik`; required when
    `type` is `article`), and `type` gets the value `article`.
  - `CMS_ARTICLE_TYPE` stays as a switch for the time until the CMS is updated (`research` meanwhile; the
    CMS ignores the unknown `category` until then). After the CMS is updated, set it back to `article`.
  - `docs/req/cms/siakad-api-spec.md` and `siakad-openapi.yaml` move to 1.3 with a change note.
- **D64 The CMS follows SIAKAD (answer: an own "Artikel" section).** `docs/req/cms/restructure-writing.md` is the
  guide for the CMS team: SIAKAD articles become type `article`, shown in their own **Artikel** section apart
  from academic publications, with the three categories as its sections (e.g. `/artikel/kajian-hadits`), still
  through the CMS approval inbox. It covers the contract change, the data model, the public pages, menus,
  existing SIAKAD articles stored as `research`, and how to test with `siakad:simulate`. SIAKAD only writes the
  guide; the CMS team builds it.
- **D65 Scholarships for chosen fees (answer: one rule for the chosen fees).**
  - A scholarship applies to **all fees** (as today) or to **chosen fee types** (e.g. SPP and Syahriah).
  - One rule for what it covers: **full**, **a percentage**, or **a fixed rupiah amount** spread over the
    chosen fees in proportion.
  - On the bill the discount line names what it covers ("Beasiswa Tahfidz (50% SPP, Syahriah)"), and in the
    per-fee view (D55) the discount is shared **only over the fees it covers**. A fee the mahasantri does not
    have is simply not discounted.
  - Existing scholarships cover all fees, so nothing on existing bills changes. Changing a scholarship's
    fees later, like changing its value, does not change discounts already on bills.
  - *Tambah biaya ke tagihan* adds discount only when the new fee is covered by the scholarship.
- **D66 Cancelling an award (answer: one award, with a reason).**
  - **Batalkan** replaces today's ×: it asks for a **reason**. The award stays in the list as **Dibatalkan**
    (who, when, why), and its discount line is removed from the bill. It is in the audit log.
  - A cancelled award frees its place in the quota, and the same scholarship can be awarded again later.
  - Only in an open semester (as today).
- **D67 Cancelling after payments (answer: allow; the bill owes again).** Removing the discount raises the
  bill; a paid bill becomes *Dibayar sebagian*. Payments and their fees stay as they are; each covered fee now
  has more left. The mahasantri (and wali) get a notification with the new amount owed.

## Steps

### Step 1 — Article categories in SIAKAD (medium) — done 2026-12-01
- `ArticleCategory` enum; `articles.category` (nullable, no backfill: D62); the writing form (required to
  submit or publish), the review form (the reviewer may change it), the lists show the category (no filter:
  the lists are short), the article page (and its reminder for articles without one); category in
  `article_versions` and in `article_reviews` (the reviewer's move); the app API takes and shows it; tests.

### Step 2 — Send the category to the CMS (small) — done 2026-12-01
- `PushArticle` sends `category`; spec and OpenAPI yaml 1.3 with the change note; the CMS integration page
  shows the article type in use; tests against `Http::fake()`.

### Step 3 — Guide for the CMS team (small) — done 2026-12-01
- `docs/req/cms/restructure-writing.md` (D64): what changes in the contract, how the CMS should store and show
  articles, the categories, existing data, the checklist, how to test.

### Step 4 — Scholarships for chosen fees (medium) — done 2026-12-01
- `fee_type_scholarship` (empty = all fees); `Scholarship::discountFor()` on the covered fees;
  `GenerateBills`, awarding onto an existing bill and *Tambah biaya ke tagihan* use it; `BillFees` shares each
  discount only over the fees it covers; the scholarship form ("Berlaku untuk: semua biaya / biaya tertentu")
  and labels; tests (generate, award later, add a fee, per-fee left, grid).

### Step 5 — Cancelling an award (small–medium) — done 2026-12-01
- `scholarship_awards.cancelled_at`, `cancelled_by`, `cancel_reason`; `ManageScholarshipAwards::cancel()`
  (reason required, open semester, removes the discount line, recalculates, notifies); awards list shows
  cancelled ones; quota and "already awarded" ignore cancelled awards; tests.

### Step 6 — API and docs (small) — done 2026-12-01
- Mobile API: article `category` (write, review, lists); scholarship fee scope; cancel with `reason` (the
  `DELETE` becomes a cancel). OpenAPI export; DESIGN, UAT, guides (keuangan, mahasantri, muhadhir).

## Size and order

Steps 1 → 2 → 3 belong together (the guide describes what Steps 1–2 send). Steps 4 and 5 are independent of them
and of each other's code except the scholarship page. Step 6 last.

The CMS change (D64) is the CMS team's work. Until it is live, keep `CMS_ARTICLE_TYPE=research` on the server:
articles still reach the CMS, as publications, without their category.
