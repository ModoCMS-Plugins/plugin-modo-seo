# Modo SEO

[Wersja polska](README.md)

A **SEO plugin for Modo CMS 3.x**: meta robots, focus keywords, Twitter Cards,
schema.org JSON-LD and an audit of content stored in the database. Everything
runs locally — no CDN, no external API and no HTTP fetching.

Repository: [ModoCMS-Plugins/plugin-modo-seo](https://github.com/ModoCMS-Plugins/plugin-modo-seo)

☕ Support: [ko-fi.com/multicolorplugins](https://ko-fi.com/multicolorplugins)

---

## 1. Installation

1. Download the repository (**Code → Download ZIP**) or clone it.
2. Copy the **contents** into `plugins/modo-seo/` inside your Modo CMS install:

   ```text
   plugins/
   └── modo-seo/
       ├── modo-seo.php
       ├── plugin.json
       ├── assets/
       │   ├── admin.css
       │   └── lang/
       │       ├── pl.php
       │       └── en.php
       ├── tests/
       │   └── analyzer-test.php
       ├── README.md
       ├── README.en.md
       ├── CHANGELOG.md
       └── LICENSE
   ```

3. Open **Plugins → Plugins** and enable **Modo SEO**.
4. Open **Plugins → Modo SEO** (or the *Extensions* sidebar item) to configure
   the plugin and run an audit.
5. Purge the page cache (Dashboard → Cache) if caching is enabled.

Requirements: PHP 8.0+, Modo CMS 3.0+, SQLite 3.

---

## 2. Features

### Page/post editor

A **Modo SEO** panel is added to the editor sidebar (`admin-edit-form`):

- **focus keyword**,
- **robots**: `index`/`noindex` + `follow`/`nofollow`,
- **schema type** (`auto`, Article, BlogPosting, WebPage, NewsArticle),
- **social title, description and image** (used by Twitter Cards and JSON-LD).

Values are stored in the plugin's own `modo_seo_meta` table — the core
`page_meta` table (custom fields) is **not polluted**. Saving happens on the
`admin-save-page` hook with capability and CSRF checks. The full-page cache is
purged afterwards (`Core\PageCache::purge()`).

### Frontend (`theme_head`)

- `<meta name="robots">` — only when the value differs from `index,follow`,
- **Twitter Card** tags (`twitter:card`, `title`, `description`, `image`, `site`),
- **JSON-LD**: `BlogPosting`/`Article` for posts, `WebPage` for pages,
- Google (`google-site-verification`) and Bing (`msvalidate.01`) verification
  meta tags.

JSON-LD is encoded with `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES` and
every `</` sequence is replaced with `<\/` so it cannot terminate the
`<script>` element.

### SEO audit

The **Audit** tab scores pages and posts from **0 to 100** using the content
already stored in the database:

- title and meta description length,
- focus keyword in title, description, slug and first paragraph,
- word count,
- H1/H2/H3 structure,
- internal and external links,
- images without alt text,
- slug length.

Each document shows **passed / warnings / issues** lists, its score, analysis
date, the overall average, filters and pagination. **Scan all** recalculates and
stores scores together with `analyzed_at`. The audit performs no HTTP requests.

### Dashboard widget

Users with `manage_pages` get a dashboard card with the average score and the
three weakest pages.

### Settings

- default `robots`,
- Twitter/X profile,
- default schema type,
- Google and Bing verification codes,
- content types included in the audit,
- score thresholds (good / warning).

Settings live in the `settings` table under the `mseo_` prefix and are read with
a single query (`SELECT key, value FROM settings WHERE key GLOB 'mseo_*'`),
cached in memory for the request.

---

## 3. Permissions and security

| Area | Required capability |
| --- | --- |
| Plugin settings | `manage_settings` |
| Editor SEO panel | `manage_pages` |
| Audit and scanning | `manage_pages` |
| Dashboard widget | `manage_pages` |

Every POST (settings, scan, SEO field save) verifies the CSRF token through
`Core\Security::verifyCsrfToken()`. All output is escaped (`htmlspecialchars`,
`ENT_QUOTES`, `UTF-8`). Admin operations are written to `Core\Audit`.

Settings saves and scans use **redirect-after-post** with an `mseo_notice` flag
(e.g. `&mseo_notice=saved`).

---

## 4. Hooks and integration

The plugin uses native `Core\Hooks`:

| Hook | Purpose |
| --- | --- |
| `plugins_loaded` | create/upgrade the `modo_seo_meta` table |
| `admin_head` | load `assets/admin.css` |
| `admin-edit-form` | SEO panel in the editor |
| `admin-save-page` | persist SEO fields |
| `admin_dashboard_widgets` | dashboard card |
| `theme_head` | robots, Twitter Card, JSON-LD, verification |

Asset URLs are built from `Core\Router::getBaseSubdirectory()`, so the plugin
also works in a subfolder installation.

Modo 3.2 checks for a global `Hooks` class in `admin/page-edit.php` before firing
`admin-edit-form`. The plugin aliases `\Core\Hooks` to `Hooks`, so the editor
panel works without patching the core.

---

## 5. Data and uninstall

The plugin creates one table:

```sql
CREATE TABLE modo_seo_meta (
    page_id INTEGER PRIMARY KEY REFERENCES pages(id) ON DELETE CASCADE,
    focus_keyword TEXT,
    robots TEXT DEFAULT 'index,follow',
    og_title TEXT,
    og_description TEXT,
    og_image TEXT,
    schema_type TEXT,
    score INTEGER,
    analyzed_at DATETIME
);
```

The schema version is stored in `settings` as `mseo_schema_version`. Deleting a
page cascades to its SEO row (`ON DELETE CASCADE`).

Deactivating the plugin removes nothing. Full uninstall: delete
`plugins/modo-seo/`, the `modo_seo_meta` table and the `mseo_*` keys from
`settings`.

---

## 6. Known limitations

- **Canonical and Open Graph** tags are emitted by Modo core
  (`Core\frontend.php` → `theme_head()`). The plugin deliberately **does not
  duplicate** them. The stored *social title/description/image* fields (legacy
  `og_*` columns) are used by Twitter Cards and JSON-LD but **do not replace**
  the core `og:*` tags. This is caused by the absence of a SEO-payload filter in
  the core and by the rule not to modify core.
- The audit is a **heuristic** based on stored content, not a Lighthouse audit.
  It does not check Core Web Vitals, HTTP headers or actual indexing.
- Scores are not recalculated on every save; run **Scan all** to refresh them.
- The widget and audit require a prior scan — the average and scores stay empty
  until then.
- The core `plugins.php` page requires `manage_settings`, so the audit tab is
  effectively available to administrators; the hook and dashboard widget still
  respect `manage_pages`.

---

## 7. Test

The analyzer test is plain PHP (no PHPUnit, no Composer):

```bash
php plugin-modo-seo/tests/analyzer-test.php
```

---

## Credits

- **MetaRobots** — **Mike Henken**, [repo](https://github.com/GetSimpleCMS-CE-plugins/plugin-MetaRobots). Functional inspiration only; the Modo CMS implementation was written independently and does not copy the original code.
- **BetterSEO** — **CE Team**, [repo](https://github.com/GetSimpleCMS-CE-plugins/plugin-BetterSEO). Functional inspiration only; the Modo CMS implementation was written independently and does not copy the original code.

## 8. License

MIT — see [LICENSE](LICENSE).
