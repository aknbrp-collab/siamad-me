# Restructuring "writing" in the CMS to follow SIAKAD

For the CMS team. SIAKAD (the academic system, SIAMAD) is where mahasantri and muhadhir write articles: they are
reviewed there (two muhadhir approvals for a mahasantri article) and then sent to the CMS. From contract **1.3**
(`siakad-api-spec.md`, 2026-12-01) these articles have their own type and a category, and the website should show
them in their **own Artikel section**, apart from academic publications. SIAKAD is the source of truth for an
article's text and category; the CMS keeps its editor approval before anything goes online.

## 1. What changes in the contract (1.3)

`POST /api/webhooks/siakad/articles` (§3.1):

| Field | Before | From 1.3 |
| --- | --- | --- |
| `type` | `research` (default), `journal_article`, `bahtsul_masail`, `thesis`, `book` | adds **`article`**: an article written in SIAKAD |
| `category` | (not sent) | **`kajian-hadits`**, **`kajian-umum`** or **`mozaik`**; required when `type` is `article`, ignored otherwise |

The three categories, with the names to show:

| Slug (sent) | Name on the website |
| --- | --- |
| `kajian-hadits` | Kajian Hadits |
| `kajian-umum` | Kajian Umum |
| `mozaik` | Mozaik |

The list is fixed for now. If one is added later, SIAKAD announces it with a new contract version first.

Example body:

```json
{
  "id": "ART-2026-0007",
  "type": "article",
  "category": "kajian-hadits",
  "title": "Sanad dan Matan: Dua Sisi Kritik Hadits",
  "authors": ["Ahmad Fauzi"],
  "year": 2026,
  "abstract": "Mengapa kritik hadits menimbang sanad dan matan bersama-sama.",
  "body_html": "<figure>…</figure><h2>Pendahuluan</h2><p>…</p>",
  "keywords": ["hadits", "sanad"],
  "image_url": "https://siakad…/articles/7/picture/….jpg",
  "image_caption": "…"
}
```

Everything else stays as in 1.2: signing, idempotency on `id`, the inbox states, `GET /articles/{id}`,
`DELETE /articles/{id}`, `image_url` (1.2).

Today the CMS answers `422 {"type": ["Jenis yang dipilih tidak valid."]}` to `type: article`. That is why SIAKAD
keeps sending `type: research` (its setting `CMS_ARTICLE_TYPE`) until the CMS supports 1.3.

## 2. What the website should show

A new **Artikel** section on the Ma'had Aly site (the site in `SIAKAD_SITE`), apart from **Publikasi & Riset**:

| Address | Shows |
| --- | --- |
| `/artikel` | all approved SIAKAD articles, newest first, with tabs or links for the three categories |
| `/artikel/kajian-hadits`, `/artikel/kajian-umum`, `/artikel/mozaik` | one category |
| `/artikel/{category}/{slug}` | one article: title, author, date, picture with caption, body, keywords, category link |

- Articles of type `article` do **not** appear under `/publikasi` (and publications do not appear under `/artikel`).
- Add the section to the menu (*Website → Menu*), to the sitemap, and to search if the theme has one.
- Register the routes **before** the catch-all page route (`{slug}` in `routes/web.php`), as the existing
  sections are.
- An unknown category in the address is a `404`.

## 3. Suggested changes in the CMS code

These follow how the CMS already works (SIAKAD inbox → approval → published content). The CMS team decides the
details.

**Data**
- `PublicationType`: add `case Article = 'article'` (label *Artikel*).
- A new enum for the three categories (slug and label), e.g. `ArticleCategory`.
- `siakad_articles.category` and `publications.category` (nullable string, 32): the category as received and as
  published.

  Alternatively, approved SIAKAD articles can become a separate model and table (e.g. `articles`) instead of
  publications with type `article`. That keeps `/publikasi` free of them by construction, but duplicates the
  workflow, SEO, picture and audit code that `Publication` already has. Reusing `Publication` is less work.

**Receiving** (`SiakadWebhookController` validation, `ArticleInbox::receive`)
- `type`: allow `article`. `category`: `required_if:type,article`, one of the three slugs; store it on the
  `SiakadArticle`.
- A re-sent article may change its category (an author or SIAKAD reviewer moved it). Treat it like any other
  content change: it goes back to review, and after approval the publication moves to the new category, so its
  address changes. Redirect the old address to the new one.

**Approving** (`ArticleInbox::approve`)
- Copy `category` to the publication with the other fields.
- The editor approves or rejects; the CMS should **not** change the category or text of a SIAKAD article
  (the next send from SIAKAD would overwrite it). If the category is wrong, reject with a note: the author fixes it
  in SIAKAD and sends it again.

**Status for SIAKAD** (`GET /articles/{id}`, §3.2)
- `public_url` for type `article` is the new address, `…/artikel/{category}/{slug}`, not `…/publikasi/{slug}`.
  SIAKAD shows this link to the author.

**Admin pages**
- The SIAKAD inbox list and detail show the category; the list can filter by it.
- *Publikasi* in the admin either hides type `article` or shows its category.

**Public pages and theme**
- The views for `/artikel`, the category page and the article page. They can start from the publication views:
  same picture, body and keyword handling.
- Seeds or a migration for the menu item, if menus are seeded.

**Testing tool**
- `php artisan siakad:simulate article`: add `--type=article --category=kajian-hadits` (or make `article` the
  default), so the new path can be tried without SIAKAD.

## 4. Articles already in the CMS

Articles SIAKAD sent before 1.3 came as `research` and, once approved, are publications under `/publikasi`
(`external_source = siakad`). Leave them as they are. When their author in SIAKAD chooses a category and
publishes again, SIAKAD sends them again with `type: article` and the category. The CMS then moves them to
`/artikel/…` on approval, and should redirect the old `/publikasi/{slug}` address to the new one.

On the demo servers (2026-12-01) no SIAKAD article had been accepted yet (ART-2026-0001 was refused with the
`422` above), so there is nothing to move there.

## 5. Order of release

1. The CMS team releases 1.3 support (the steps above) to the CMS server.
2. On the SIAKAD server: `CMS_ARTICLE_TYPE=article` in `/var/www/siakad/shared/.env`, then
   `sudo -u www-data php artisan optimize` in `/var/www/siakad/current`.
   *Superadmin → Integrasi CMS* then says the type is `article`.
3. In SIAKAD, *Kirim ulang* on a published article (or publish a new one). It should appear in the CMS SIAKAD
   inbox with its category. After approval it appears under `/artikel/{category}/…`, and SIAKAD shows the link.

Until step 1 is live, SIAKAD keeps sending `research`, and the CMS ignores `category`. Nothing breaks in
between.

## 6. Checklist for the CMS team

- [ ] `type: article` with each of the three categories is accepted (`201`, then `200` when sent again).
- [ ] `type: article` without `category`, or with another value, is refused with `422` and an error on
      `category`.
- [ ] `type: research` still works as before and ignores `category`.
- [ ] Approving an article publishes it under `/artikel/{category}/{slug}`, not under `/publikasi`.
- [ ] `/artikel` and each category page list only approved articles of that category; an unknown category is
      `404`.
- [ ] Sending an approved article again with another category moves it after re-approval; the old address
      redirects.
- [ ] `GET /articles/{id}` returns the `/artikel/…` link as `public_url`.
- [ ] Menu, sitemap and search include the section.
- [ ] The integration log shows the calls; SIAKAD's *Integrasi CMS* page shows them as `201` / `200`.
