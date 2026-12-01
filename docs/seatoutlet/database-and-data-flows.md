# Database and data flows

Audit date: 2026-12-01 · Repository: M-anil111/seat-outlet · Commit: 64861df29d29b4d0e1871011794c129ea629614e

Legend: **Verified** = read in code or config at this commit · **Inferred** = concluded from code, not observed running · **Unverified** = stated in docs or comments only, or needs production access.

Related: [README](README.md) · [Architecture](architecture.md) · [API reference](api-reference.md) · [Integrations and jobs](integrations-and-jobs.md) · [Setup, deployment and operations](setup-deployment-and-operations.md) · [Security and access](security-and-access.md) · [Open questions](open-questions.md) · existing runbooks [../reliability.md](../reliability.md) and [../../db/migrations/README.md](../../db/migrations/README.md)

---

## 1. Summary

- SeatOutlet runs **one MariaDB/MySQL database per install**, accessed through PHP's `mysqli` extension with hand-written prepared statements. There is no ORM. **Verified**: `db/config.php:65-84`.
- SeatOutlet does **not** own the ticket catalog, inventory, prices, orders, payments or buyer accounts. TicketNetwork (TN) owns all of them. The database holds content (blog, page rules, FAQ), marketing and support data (leads, alerts, contact messages), and **copies** of TN data kept for resilience and clean URLs. **Verified**: section 4.
- The live and beta installs share **one database**. Beta's deploy applies the migrations; live runs with `DEPLOY_MIGRATE=0`. **Unverified**: `docs/production-safeguards.md:50` (server config is not in the repository).
- 23 tables survive at this commit: 22 from `db/migrations/` plus `schema_migrations`. Four account tables were created by migration 0047 and dropped by migration 0049.

## 2. Engines and access layer

### 2.1 Relational database (MariaDB/MySQL)

| Aspect | Behaviour | Evidence |
|---|---|---|
| Driver | `new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT)` creates one connection per request. The handle is exposed as the constant `MYSQLI`. | **Verified** `db/config.php:69`, `db/config.php:84` |
| Settings | `DB_HOST` (default `127.0.0.1`), `DB_PORT` (default `3306`), `DB_NAME` and `DB_USER` (both default to beta names), `DB_PASS` (required). All come from `inc/env.local.php`. | **Verified** `db/config.php:53-61` |
| Error mode | `mysqli_report(MYSQLI_REPORT_ERROR \| MYSQLI_REPORT_STRICT)`: every failed query throws `mysqli_sql_exception`. | **Verified** `db/config.php:65` |
| Charset | `utf8mb4`. Tables use `utf8mb4_general_ci`, except `verified_orders`, which uses `utf8mb4_unicode_ci`. | **Verified** `db/config.php:81`, `db/migrations/0051_verified_orders.sql:14` |
| Connection failure | `soDbUnavailable()` answers **503** with `Retry-After: 30` and a generic page. The reason goes to the error log, never to the visitor. A missing `DB_PASS` takes the same path. | **Verified** `db/config.php:31-48`, `db/config.php:59`, `db/config.php:69-78` |
| Dropped connection | `soDbRetry()` reconnects once and repeats an idempotent read after "MySQL server has gone away". It is used by the public-page readers that can run after a slow TN call (`get_bio`, `getFaqs`, `get_keyword`, `getPageRuleByPath`, `getContentBlock`, `get_image`, `tnSnapshotGet`). | **Verified** `functions.php:1642`; usage at `functions.php:1250` and others. Background in [../reliability.md](../reliability.md) |
| Query style | Prepared statements. A few statements interpolate integers that are cast first (for example `inc/counties.php:88`, `inc/counties.php:99`, `cron/send-alerts.php:96-97`, `inc/request-guard.php:91`). | **Verified** |
| Timing | Connection time is recorded as the `dbconn` entry in `Server-Timing`. | **Verified** `db/config.php:71-74` |

### 2.2 Non-relational stores

| Store | Location | Contents | Writers / readers | Evidence |
|---|---|---|---|---|
| TN response cache | `cache/tn_*.json` (`cache_dir()` is `<webroot>/cache/`) | Cached GET responses from the TN API. Each endpoint has a time to live (TTL). Stale copies serve as a fallback for 2 h (lists and details) or 14 days (reference data). Files are swept after 15 days. | `tnRequest()`, `tnFetchStore()`; generic helpers `cache_get()` and `cache_set()` | **Verified** `functions.php:604`, `functions.php:725`, `functions.php:2014-2044`, `functions.php:295`, `inc/tn-listing-copy.php:8-23` |
| Event copies | `cache/tn_event_copy_<id>.json` | The last complete event row from a listing, used for 24 h as an event-page fallback | `tnForgetEventCopies()` deletes the copy when TN confirms the event is not found | **Verified** `functions.php:1233-1243` |
| Page snapshots | `cache/pages/<2 chars>/<hash>.html.gz` | The last good HTML of each page. It is served for up to 14 days when the page cannot be rebuilt. | `soSnapshotStore()`, `renderUnavailablePage()` | **Verified** `functions.php:3413`, `functions.php:3427-3450`, `functions.php:2907` |
| Crawl-guard counters | `cache/ratelimit/` | Per-address, per-minute page counts | `inc/crawl-guard.php` | **Verified** `inc/crawl-guard.php:13`, `inc/crawl-guard.php:62` |
| Dead performers | `cache/dead_performers.json` | Performer IDs whose page returned not-found in the last 3 days | `inc/dead-performers.php` | **Verified** `inc/dead-performers.php:8`, `inc/dead-performers.php:56` |
| Search vocabulary | `cache/search_vocab.json` | Top performer, venue and city names, used for "did you mean" | `cron/build-search-vocab.php`, `inc/smart.php` | **Verified** `inc/smart.php:16` |
| Sitemaps | `<webroot>/sitemaps/*.xml`, with the index at `/sitemaps/sitemap.xml` | Generated XML files | `inc/sitemap-build.php`, `cron/build-sitemaps.php` | **Verified** `inc/sitemap-build.php:18-19`, `inc/sitemap-build.php:84-89` |
| TN OAuth token and call budget | System temp folder, or `TN_TOKEN_DIR` / `TN_BUDGET_DIR`, which should be one shared folder for beta and live | The cached token and the shared call-budget bucket | `functions.php:148-264`, `inc/tn-budget.php` | **Verified** (code); the shared folder on the server is **Unverified** |
| Images | Cloudflare R2, which is S3-compatible (`https://<account>.r2.cloudflarestorage.com`), bucket `AWS_BUCKET_NAME`, public URL `AWS_CDN_URL` (default `https://cdn-beta.seatoutlet.com/`) | Resized WebP entity images, recorded in `images.store_key` | `getS3Client()`, `inc/images.php` | **Verified** `functions.php:52-69`, `inc/constants.php:29-30`, `db/migrations/0030_images_store_key.sql:8-11` |
| GeoIP database | `GEOIP_DB_PATH`, by default a `geoip/` folder beside the web root | MaxMind GeoLite2-City `.mmdb` | `cron/geoip-update.php`, `inc/geoip.php` | **Verified** `inc/geoip.php:12` |
| Database backups | `SO_BACKUP_DIR`, by default `../seatoutlet-backups` outside the web root; optional copy to `SO_BACKUP_S3` | gzipped `mysqldump` files | `cron/backup-db.php` | **Verified**, see section 7.4 |

The `cache/` folder is runtime state. CLAUDE.md forbids deleting or resetting it on a live server.

## 3. Schema dictionary (effective schema at commit 64861df)

The runner applies migrations in filename order and skips statements whose change already exists (MySQL errors 1050, 1060, 1061 and 1091), so a partly applied file can be re-run. **Verified** `db/migrate-lib.php:32-51`. The engine is InnoDB throughout.

Numbering has gaps (0016–0029 and 0031–0034 do not exist). **Verified**: directory listing. Migrations 0010, 0012, 0036, 0037, 0040, 0041, 0043 and 0046 change only blog post data, 0045 changes only slug data, and 0053 changes only one `page_rules` row.

### 3.1 Content and SEO

#### `page_rules`: per-URL SEO overrides and redirects
Created `0002_page_rules.sql:6`; altered by `0007_seo_focus_keyword.sql:7` (adds `focus_keyword`); data changed by `0053_home_title_length.sql:3`.

| Column | Type | Null / default | Notes |
|---|---|---|---|
| ID | int AUTO_INCREMENT | PK | |
| url_path | varchar(500) | NOT NULL | Path only, for example `/concerts-city/austin-tx-123` |
| focus_keyword | varchar(255) | NULL | Added by 0007 |
| meta_title | varchar(255) | NULL | |
| meta_description | varchar(500) | NULL | |
| canonical_url | varchar(500) | NULL | |
| robots | varchar(50) | NULL | Overrides the page default, for example `noindex,nofollow` |
| schema_json | text | NULL | Raw JSON-LD |
| redirect_to | varchar(500) | NULL | |
| redirect_code | smallint | NULL | 301 or 302 |
| is_active | tinyint(1) | NOT NULL, default 1 | |
| created_at, updated_at | datetime | NOT NULL | |

Keys: `UNIQUE page_rules_url_path_unique (url_path)`.
Readers and writers: `getPageRuleByPath()` (`functions.php:3963`), admin CRUD (`functions.php:4041` INSERT, `functions.php:4070` DELETE, through `admin/page-rule-*.php`), `admin/seo-scores.php`. The optional seeds `db/seeds/page_rules_sample.sql` and `db/seeds/seo_focus_keywords.sql` also write it.

#### `page_content_blocks`: editable HTML blocks on static pages
Created `0006_page_content_blocks.sql:10`. Columns: `ID` int PK; `page_path` varchar(255) NOT NULL; `block_key` varchar(100) NOT NULL; `label` varchar(255) NOT NULL; `content` mediumtext NULL (NULL means "use the page default"); `created_at` and `updated_at` datetime, defaulting to CURRENT_TIMESTAMP, with `updated_at` ON UPDATE.
Keys: `UNIQUE (page_path, block_key)`.
Readers and writers: `getContentBlock()` (`functions.php:4116`), admin CRUD (`functions.php:4283` INSERT, `functions.php:4307` DELETE).

#### `blog_posts`: blog CMS
Created `0004_blog_posts.sql:6`. Altered by 0007 (`focus_keyword`), `0013_blog_category_author.sql:3-4` (`category`, `live_search`) and `0036_blog_featured_image_alt.sql:3` (`featured_image_alt`). Data seeded or changed by 0010, 0012, 0013, 0037, 0040, 0041, 0043 and 0046.

| Column | Type | Null / default |
|---|---|---|
| ID | int AUTO_INCREMENT | PK |
| title | varchar(255) | NOT NULL |
| focus_keyword | varchar(255) | NULL |
| slug | varchar(255) | NOT NULL, unique |
| excerpt | varchar(500) | NULL |
| content | longtext | NOT NULL. Admin-written raw HTML; may contain `[events ...]` shortcodes (0037) |
| featured_image | varchar(500) | NULL |
| featured_image_alt | varchar(255) | NULL |
| category | varchar(60) | NULL |
| live_search | varchar(120) | NULL. Performer name used for the post's live event block |
| author_name | varchar(255) | NULL |
| meta_title / meta_description | varchar(255) / varchar(500) | NULL |
| status | enum('draft','published') | NOT NULL, default 'draft' |
| published_at | datetime | NULL |
| created_at, updated_at | datetime | NOT NULL |

Keys: `UNIQUE blog_posts_slug_unique (slug)`, `KEY (status, published_at)`.
Readers and writers: `functions.php` (INSERT `functions.php:4508`, DELETE `functions.php:4542`), `admin/blog-post-*.php`, `blog.php` and `blog-post.php` through `inc/blog-render.php` and `inc/blog-post-view.php`.

#### `faq`: FAQ rows shown on listing pages
Created `0003_faq.sql:6`. Columns: `ID` int PK; `type` varchar(100) NOT NULL (matched with `LIKE %type%`); `question` varchar(500) NOT NULL; `answer` text NOT NULL (both may contain `[artist_name]`, `[category]` and `[location]` tokens); `sort_order` int, default 0; `created_at` and `updated_at`.
Keys: `UNIQUE (type, question(191))`.
Reader: `getFaqs()` (`functions.php:1656`). Writers: the seed `db/seeds/faq_location_pages.sql` only. No admin screen writes this table (**Verified**: no INSERT in PHP).

#### `bios`: performer biographies
Created `0005_bios_images_keywords_newsletter.sql:12`. Columns: `ID` int PK; `performerId` bigint NOT NULL, unique (a TN performer ID); `bio` mediumtext; `created_at`.
Readers and writers: `get_bio()` (`functions.php:1580`), `set_bio()` (`functions.php:1560`), and `soBioQueueFetch()` (`functions.php:1519`), which fetches from Wikipedia.

#### `keywords`: legacy search-result cache
Created `0005_bios_images_keywords_newsletter.sql:36`. Columns: `ID` PK; `keyword` varchar(255), unique; `results` mediumtext; `created_at`, `updated_at`.
`get_keyword()` and `set_keyword()` exist (`functions.php:3725`, `functions.php:3700`), but no code calls either one. **Inferred**: the table is unused at this commit.

#### `newsletter_leads`: legacy sign-ups (superseded)
Created `0005_bios_images_keywords_newsletter.sql:49`. Columns: `ID`, `first_name`, `last_name`, `email` (unique), `created_at`, `page_url`, `ip_address` varchar(45), `country`, `browser`.
Migration 0014 copied its rows into `leads` (`0014_leads.sql:46-48`) and left the table in place. No PHP code reads it any more (**Verified**: no matches outside migrations). It still holds **raw IP addresses** (see [security-and-access.md](security-and-access.md)).

#### `url_slugs`: clean-URL registry
Created `0042_url_slugs.sql:6`; data changed by `0045_category_slug_children_family.sql:4-6`.

| Column | Type | Notes |
|---|---|---|
| type | varchar(12) NOT NULL | performer, venue, city, state, country, category or event |
| ext_id | varchar(16) NOT NULL | The TN ID |
| slug | varchar(190) NOT NULL | Chosen once and never changed |
| name | varchar(255) NOT NULL default '' | |
| created_at | datetime NOT NULL | |

Keys: `PRIMARY (type, ext_id)`, `UNIQUE url_slugs_type_slug (type, slug)`.
Readers and writers: `inc/slugs.php` (`soSlug()` INSERT IGNORE at `inc/slugs.php:207`, `soSlugResolve()` at `inc/slugs.php:319`). `soSlugRegistryMissing()` (`inc/slugs.php:65`) answers **503** instead of 404 when the table holds fewer than `SO_SLUG_MIN_ROWS` rows of a type.

#### `images`: entity image registry and resolve queue
Created `0005_bios_images_keywords_newsletter.sql:23`. Altered by `0008_images_provenance.sql:23`, `0030_images_store_key.sql:8`, `0038_images_updated_at.sql:4` and `0054_images_created_at.sql:5`. Migrations 0038 and 0054 re-add `updated_at` and `created_at` for databases whose `images` table existed before 0005 (`0038:1-3`, `0054:1-4`).

| Column | Type | Null / default |
|---|---|---|
| ID | int AUTO_INCREMENT | PK |
| imgkey | varchar(255) | NOT NULL, unique (`imageEntityKey()`, `inc/images.php:73`) |
| entity_type | varchar(20) | NULL (artist, team, venue, festival, city) |
| entity_name | varchar(255) | NULL |
| url | varchar(1000) | NOT NULL |
| status | enum('ok','manual','fallback','pending') | NOT NULL, default 'ok' |
| source, source_url, license, attribution | varchar(40/1000/100/500) | NULL. Provenance |
| store_key | varchar(255) | NULL. R2 object key |
| attempts | int | NOT NULL, default 0 |
| miss_hits | int unsigned | NOT NULL, default 0 |
| resolved_at, expires_at | datetime | NULL |
| created_at, updated_at | datetime | default CURRENT_TIMESTAMP (`updated_at` ON UPDATE) |

Keys: `UNIQUE images_imgkey_unique`, `KEY images_status_expires (status, expires_at)`, `KEY images_entity (entity_type, entity_name(100))`, `KEY images_miss_hits (status, miss_hits)`.
Readers and writers: `inc/images.php` (upsert `inc/images.php:197`, queue `inc/images.php:226`), `functions.php:3666`, `functions.php:3684`, `admin/images*.php`, `image-credits.php`, `ajax/health.php:106`.

### 3.2 Leads, alerts and support

#### `leads`: email sign-ups
Created `0014_leads.sql:6`.

| Column | Type | Null / default |
|---|---|---|
| id | bigint unsigned AUTO_INCREMENT | PK |
| email | varchar(254) | NOT NULL, unique |
| fname, lname | varchar(70) | NOT NULL, default '' |
| source | varchar(40) | default 'site' |
| interest_type | varchar(12) | default '' |
| interest_id | int unsigned | default 0 |
| interest_name | varchar(120) | default '' |
| page | varchar(255) | default '' |
| ip_hash | char(64) | Salted SHA-256 of the IP (`inc/request-guard.php:59-65`) |
| created_at | datetime | default CURRENT_TIMESTAMP |
| confirmed_at, unsubscribed_at, welcome_sent_at, notified_at, brevo_synced_at | datetime | NULL |
| unsubscribe_token | char(40) | NULL, unique |

Keys: `UNIQUE (email)`, `UNIQUE (unsubscribe_token)`, `KEY (created_at)`.
Writers: `soLeadSubmit()` (`inc/leads-core.php:152`, INSERT at `inc/leads-core.php:184`), `soLeadAfterSignup()` (`inc/leads-core.php:225`), `soLeadUnsubscribe()` and `soLeadResubscribe()` (`inc/leads-core.php:340-362`), and the alert crons.

#### `lead_interests`: what a lead asked to be alerted about
Created `0014_leads.sql:30`; altered by `0039_price_alerts.sql:5-6`.
Columns: `id` PK; `lead_id` bigint unsigned NOT NULL; `interest_type` varchar(12); `interest_id` int unsigned; `interest_name` varchar(120); `source` varchar(40); `page` varchar(255); `created_at`; `notified_at` NULL; `alert_kind` varchar(8), default 'dates' ('dates' or 'price'); `baseline_price` decimal(10,2) NULL.
Keys: `UNIQUE (lead_id, interest_type, interest_id)`, `KEY (interest_type, interest_id)`, **FK `lead_interests_lead_fk` → `leads.id` ON DELETE CASCADE**.
Writers: `soLeadAddInterest()` (`inc/leads-core.php:124`), `cron/send-alerts.php:96`, `cron/send-price-alerts.php:96`.

#### `contact_messages`: contact form submissions
Created `0035_contact_messages.sql:3`. Columns: `id` bigint unsigned PK; `created_at`; `name` varchar(140); `email` varchar(190); `phone` varchar(40) NULL; `order_ref` varchar(60) NULL; `subject` varchar(30); `message` text; `page` varchar(190); `ip_hash` char(64); `user_agent` varchar(255); `recaptcha_score` decimal(3,2); `email_status` varchar(190); `status` enum('new','read','closed'), default 'new'.
Keys: `KEY (created_at)`, `KEY (ip_hash, created_at)`, `KEY (email, created_at)`, `KEY (status, created_at)`.
Writers: `inc/contact.php:264`, `inc/contact.php:279`, which also uses the table for per-IP rate counting (`inc/contact.php:246-248`). Reader: `admin/contact-messages.php`.

#### `rate_limits`: fixed-window counters for form endpoints
Created `0015_rate_limits.sql:3`. Columns: `k` char(40) PK; `hits` int unsigned; `expires_at` int unsigned (a Unix time). Key: `KEY (expires_at)`.
Writer: `inc/request-guard.php:79`. The guard **fails open** when the table or database is unavailable, and sweeps expired rows on about 1 call in 50 (`inc/request-guard.php:67-91`).

### 3.3 Ticket-data copies (TicketNetwork is the source)

#### `tn_event_snapshot`: last good copy of each event
Created `0048_tn_event_snapshot.sql:5`. Columns: `event_id` int unsigned PK; `payload` mediumtext (the TN event JSON); `seen_at` datetime. Key: `KEY (seen_at)`.
Writer: `tnSnapshotSave()` (`functions.php:1213`), at most one write per event per hour. Reader: `tnSnapshotGet()` (`functions.php:1246`), used only for rows seen within 24 h. `tnForgetEventCopies()` deletes a row when TN confirms the event is gone (`functions.php:1233`). `cron/warm-event-details.php:57` prunes rows unseen for 180 days.

#### `tn_bulk_events`: local copy of the TN catalog
Created `0050_tn_bulk_events.sql:4`. Columns: `event_id` PK; `name`; `starts_local`, `starts_offset`; `takedown_at`; `is_test`; `schedule_status`; `venue_id`, `venue_name`; `city_id`, `city_name`; `state_id`, `state_abbr`; `country_code`; `category_path`; `latitude` and `longitude` decimal(9,6); `ticket_count`; `has_tickets`; `low_price`, `avg_price` and `high_price` decimal(10,2); `currency`; `uri_component`; `performers` mediumtext (JSON); `tn_created_at`, `tn_updated_at`, `tn_meta_updated_at`; `tn_version` bigint; `seen_at`.
Keys: `KEY` on `starts_local`, `venue_id`, `city_id`, `category_path(100)`, `seen_at` and `tn_meta_updated_at`.
Writer: `cron/tn-bulk-import.php` (insert SQL built in `inc/tn-bulk.php:152`; delete at `cron/tn-bulk-import.php:220`). Readers: `inc/tn-bulk-read.php` (listing and event fallback, `tnBulkFallback()` at `inc/tn-bulk-read.php:314`), `inc/event-redirects.php`.

#### `tn_bulk_state`: bulk import progress
Created `0050_tn_bulk_events.sql:46`. Columns: `name` varchar(40) PK; `value` varchar(255); `updated_at`.
Keys used include `last_full_count`, `last_full_ok`, `last_full_start` and `last_error` (`cron/tn-bulk-import.php:205-230`). Readers: `inc/tn-bulk-read.php:32`, `ajax/health.php:86`.

#### `event_redirects`: where a removed event URL should go
Created `0011_event_redirects.sql:3`; altered by `0052_event_redirects_metadata.sql:4-8`.
Columns: `event_id` bigint PK; `performer_id` bigint NULL; `performer_name`; `category_path` varchar(80); `created_at`; `event_slug`; `event_name`; `event_date` datetime; `source` varchar(10), default 'visit' ('visit', 'catalog' or 'bulk'); `updated_at`.
Writer: `soEventRememberMany()` (`inc/event-redirects.php:34`, INSERT at `inc/event-redirects.php:55`). Readers: `soEventRedirectLookup()` (`inc/event-redirects.php:70`), `soEventRedirectTarget()` (`functions.php:1116`, `functions.php:1137`), `inc/tn-bulk-read.php:292`.

#### `city_counties`: US city to county mapping
Created `0044_city_counties.sql:6`. Columns: `city_id` int PK (a TN city ID); `city_name`; `state_abbr` char(2); `county_fips` int NULL; `county_name`; `events_n` int; `status` varchar(8), default 'pending'; `checked_at`.
Keys: `KEY (county_fips)`, `KEY (status, checked_at)`.
Writers and readers: `inc/counties.php:48-105`, `cron/resolve-counties.php`, `inc/sitemap-build.php`. The code also writes status `'na'` for Canadian cities (`inc/counties.php:51`), which the migration comment does not list.

### 3.4 Orders, measurement, admin and operations

#### `verified_orders`: purchases confirmed outside the browser
Created `0051_verified_orders.sql:4`.

| Column | Type | Notes |
|---|---|---|
| order_id | varchar(40) PK | The TN order number, sanitised by `soOrderNumber()` (`inc/order-verify.php:17`) |
| event_id | int unsigned, default 0 | |
| total | decimal(10,2) NULL | The verified amount, never taken from the URL. NULL when above $25,000 (`inc/order-verify.php:14`, `inc/order-verify.php:24-30`) |
| currency | varchar(8), default 'USD' | |
| source | varchar(20) | 'webhook' or the signed return link |
| verified_at | datetime | UTC |
| ga4_fired_at | datetime NULL | Claimed atomically so the GA4 `purchase` event fires once (`inc/order-verify.php:92-93`) |

Key: `KEY idx_verified_at (verified_at)`. Readers and writers: `inc/order-verify.php` only. The table holds **no customer name, email, address or payment data**.

#### `web_vitals`: anonymous real-user speed samples
Created `0009_web_vitals.sql:7`. Columns: `id` bigint unsigned PK; `created_at` timestamp; `page_type` varchar(24); `metric` varchar(8); `metric_value` double; `rating` varchar(20); `device` varchar(8); `connection_type` varchar(8). There is no IP, cookie or URL column.
Keys: `KEY (metric, page_type, created_at)`, `KEY (created_at)`.
Writer: `ajax/vitals.php:69`. Readers: `tools/vitals-report.php`, `cron/prune-vitals.php:9` (deletes rows older than 90 days).

#### `admin_users` and `admin_password_resets`: CMS sign-in
Created `0001_admin_auth.sql:5` and `0001_admin_auth.sql:16`.
- `admin_users`: `ID` PK, `name` varchar(150), `email` varchar(255) unique, `password` varchar(255) (a hash; see [security-and-access.md](security-and-access.md)), `created_at`, `updated_at`.
- `admin_password_resets`: `ID` PK, `admin_id` int, `token_hash` varchar(255), `expires_at`, `used_at` NULL, `created_at`. **FK `fk_admin_password_resets_admin` → `admin_users.ID` ON DELETE CASCADE**.

Writers: `admin/register.php:38` (allowed only while no admin exists), `admin/forgot-password.php:36`, `admin/reset-password.php:30`, `admin/includes/auth.php`.

#### `schema_migrations`: migration ledger
Created at runtime, not by a migration file: `db/migrate.php:34-40` and the same DDL in `inc/auto-migrate.php:51`. Columns: `migration` varchar(255) PK (the file name); `applied_at` datetime. Reader: `ajax/health.php:29`.

### 3.5 Dropped tables

`users`, `login_links`, `user_sessions` and `user_saved_events` were created by `0047_accounts.sql:5-57` and dropped by `0049_drop_account_tables.sql:5-8`. The comment in 0049 says customer accounts were removed from the site and that the nightly backup is the only remaining copy of that data (`0049:1-4`). **Verified**.

### 3.6 Tables created at runtime

A search for `CREATE TABLE` in PHP outside `vendor/` finds only `schema_migrations` (`db/migrate.php:35`, `inc/auto-migrate.php:51`). The match at `cron/backup-db.php:32` is a regex that parses dumps, not DDL. **Verified**.

## 4. Entity relationship diagram

Only two foreign keys exist in the database: `lead_interests → leads` and `admin_password_resets → admin_users`. Every other link is **logical**: joined in PHP on a TicketNetwork ID, with no database constraint. Entities shown in quotes in the diagram live at TicketNetwork, not in this database.

```mermaid
erDiagram
    leads ||--o{ lead_interests : "FK lead_id (cascade)"
    admin_users ||--o{ admin_password_resets : "FK admin_id (cascade)"

    TN_EVENT ||--o| tn_event_snapshot : "logical: event_id"
    TN_EVENT ||--o| tn_bulk_events : "logical: event_id"
    TN_EVENT ||--o| event_redirects : "logical: event_id"
    TN_EVENT ||--o{ verified_orders : "logical: event_id"
    TN_EVENT ||--o| url_slugs : "logical: type=event, ext_id"
    TN_PERFORMER ||--o| url_slugs : "logical: type=performer"
    TN_PERFORMER ||--o| bios : "logical: performerId"
    TN_PERFORMER ||--o{ event_redirects : "logical: performer_id"
    TN_PERFORMER ||--o{ lead_interests : "logical: interest_type/interest_id"
    TN_VENUE ||--o| url_slugs : "logical: type=venue"
    TN_VENUE ||--o{ tn_bulk_events : "logical: venue_id"
    TN_CITY ||--o| city_counties : "logical: city_id"
    TN_CITY ||--o{ tn_bulk_events : "logical: city_id"
    images }o--|| TN_PERFORMER : "logical: imgkey from type+name"
    page_rules }o..o| blog_posts : "logical: url_path"
    page_content_blocks }o..o| page_rules : "logical: same page path"

    TN_EVENT { int id "owned by TicketNetwork" }
    TN_PERFORMER { int id "owned by TicketNetwork" }
    TN_VENUE { int id "owned by TicketNetwork" }
    TN_CITY { int id "owned by TicketNetwork" }
    leads { bigint id PK
            varchar email UK
            char unsubscribe_token UK }
    lead_interests { bigint id PK
                     bigint lead_id FK
                     varchar alert_kind
                     decimal baseline_price }
    verified_orders { varchar order_id PK
                      int event_id
                      decimal total
                      datetime ga4_fired_at }
    url_slugs { varchar type PK
                varchar ext_id PK
                varchar slug UK }
    tn_event_snapshot { int event_id PK
                        mediumtext payload
                        datetime seen_at }
    tn_bulk_events { int event_id PK
                     decimal low_price
                     datetime seen_at }
```

## 5. Data lineage by entity

| Entity | Origin (owner) | How it is updated | Where SeatOutlet stores it | TTL / retention |
|---|---|---|---|---|
| **Performer / artist** | TN catalog `/catalog/v2/performers` (TN) | Live on page request through `tnRequest()`; warmed by `cron/home-top-performers.php` and `cron/warm-listings.php` | `cache/tn_*.json`; slug in `url_slugs`; bio in `bios` (from Wikipedia); image in `images` + R2 | Reference cache 6 h, stale fallback 14 days (`inc/tn-listing-copy.php:8`); slug permanent; dead-performer memo 3 days |
| **Venue** | TN (`/catalog/v2/venues`) | Same as performers; `cron/home-venues.php` | file cache, `url_slugs`, `images`, `tn_bulk_events.venue_*` | As above |
| **City / state / county** | City and state from TN; county from the U.S. Census geocoder (`0044_city_counties.sql:1-4`) | `cron/resolve-counties.php` (pending, then ok or miss; misses retried after 30 days) | `city_counties`, `url_slugs` | Permanent rows |
| **Category** | TN | Live and cached | file cache, `url_slugs` | Reference TTL |
| **Event** | TN (`/catalog/v2/events`, `/catalog/v2/events/bulk`) | Live requests; `cron/warm-event-details.php`; hourly `cron/tn-bulk-import.php` (when `TN_BULK_ENABLED=1`) | file cache; `tn_event_snapshot`; `tn_bulk_events`; `event_redirects`; `url_slugs` | Lists and details: stale 2 h; copies 24 h; snapshot pruned after 180 days unseen; bulk rows deleted after a good full run; confirmed "not found" deletes copies immediately |
| **Ticket inventory (listings, seats)** | **TN only** | Never stored. The Seatics MapWidget loads listings in the browser from TN. | Only summary fields: `tn_bulk_events.ticket_count` and `has_tickets`, plus the event JSON in snapshots | Snapshot and bulk rules above |
| **Pricing** | **TN only** | Low, average and high summary prices arrive with event rows | `tn_bulk_events.low_price/avg_price/high_price`, snapshot payload, `lead_interests.baseline_price` (the price the visitor saw) | As above; `baseline_price` moves to the last mailed price (`0039_price_alerts.sql:1-4`) |
| **Orders and payments** | **TN hosted checkout**; SeatOutlet never sees card data | Signed return link on `/order-confirmation` or `POST /ajax/tn-order-webhook.php` | `verified_orders` (order_id, event_id, total, currency, source, verified_at, ga4_fired_at) | No retention code found |
| **Customers (buyers)** | **TN** holds buyer identity for purchases. SeatOutlet has no customer accounts since 0049. | — | Nothing, except lead and contact data below | — |
| **Leads / subscribers** | Site forms (`ajax/subscribe.php` → `inc/leads-core.php`) | Insert, add an interest, unsubscribe or resubscribe; copied to Brevo when `BREVO_API_KEY` is set | `leads`, `lead_interests`; legacy `newsletter_leads` | No retention or deletion code found. Unsubscribe only sets `unsubscribed_at` (`inc/leads-core.php:350`) |
| **Price and date alerts** | `lead_interests` rows | `cron/send-alerts.php` (performer dates), `cron/send-price-alerts.php` (a drop of 10% or more) | `lead_interests.notified_at`, `baseline_price`; `leads.notified_at` | No retention code found |
| **Contact messages** | `contact.php` form | Insert; admin sets the status | `contact_messages` | No retention code found |
| **Blog and content** | Admins (CMS), plus data migrations | `admin/blog-post-form.php`, `admin/page-*.php`, migrations 0010–0046 | `blog_posts`, `page_rules`, `page_content_blocks`, `faq` | Permanent |
| **Images** | Wikidata, Wikimedia Commons, TheSportsDB, Openverse, Pexels, or a manual upload | `cron/resolve-images.php`, web worker, admin | `images` + R2 objects | Misses retried after 7 days, errors after 90 min (CONTRIBUTING.md); `manual` rows are never replaced |
| **URL slugs** | Generated by SeatOutlet from TN names | Created the first time the site links to an entity (`inc/slugs.php:207`); never changed | `url_slugs` | Permanent |
| **Event redirects** | SeatOutlet, from event visits ('visit'), performer pages ('catalog') and the bulk import ('bulk') | `soEventRememberMany()` | `event_redirects` | No pruning code found |
| **Web vitals** | Visitors' browsers (25% sample) | `POST /ajax/vitals.php` | `web_vitals` | 90 days (`cron/prune-vitals.php:9`) |
| **Page HTML** | SeatOutlet rendering | Each complete 200 render, at most once per 10 minutes per page; `cron/warm-snapshots.php` | `cache/pages/` | 14 days (`functions.php:3413`) |

```mermaid
flowchart LR
    TN[(TicketNetwork Catalog API)] -->|tnRequest| FC[cache/tn_*.json]
    TN -->|bulk import hourly| BULK[(tn_bulk_events)]
    FC --> PAGE[Page render]
    PAGE -->|complete event| SNAP[(tn_event_snapshot)]
    PAGE -->|first link| SLUG[(url_slugs)]
    PAGE -->|event visit| RED[(event_redirects)]
    PAGE -->|200 with data| PS[cache/pages/*.html.gz]
    SNAP -. fallback 24h .-> PAGE
    BULK -. fallback .-> PAGE
    PS -. fallback 14d .-> PAGE
    WIDGET[Seatics MapWidget in browser] -->|listings and prices| TNCHK[TN hosted checkout]
    TNCHK -->|webhook or signed link| VO[(verified_orders)]
```

The diagram reflects the code paths cited in this section (**Verified**). Whether the live checkout sends the webhook or a signed link is **Unverified**; see section 6.

## 6. Order lifecycle

**SeatOutlet does not own the order lifecycle.** Holds, payment, fulfilment, cancellations and refunds happen in TicketNetwork's hosted white-label checkout at `TN_CHECKOUT_URL` (CONTRIBUTING.md, "Purchase flow"). The hosted checkout is **Verified** in code; refunds and cancellations at TN are **Unverified** because there is no TN dashboard access.

SeatOutlet records only what it can **observe**. `/order-confirmation` and `POST /ajax/tn-order-webhook.php` together drive the following states (`inc/order-verify.php:112-135`, `ajax/tn-order-webhook.php:8-23`):

```mermaid
stateDiagram-v2
    [*] --> BuyClick: Visitor clicks Buy (so_checkout cookie set)
    BuyClick --> HandedOff: Redirect to TN hosted checkout
    HandedOff --> TNOrder: Order placed at TicketNetwork (outside SeatOutlet)
    TNOrder --> Verified: Webhook POST, valid X-Signature (INSERT IGNORE, source=webhook)
    TNOrder --> ReturnLink: Visitor lands on /order-confirmation
    ReturnLink --> Verified: Valid sig (HMAC, under 48 h) records the order
    ReturnLink --> Unverified: No sig and no row; reason unverified or no_order
    ReturnLink --> Rejected: Bad or expired sig, event mismatch, no Buy click
    Verified --> PurchaseCounted: Confirmation page claims ga4_fired_at (once)
    Unverified --> [*]: GA4 order_return only, no revenue
    Rejected --> [*]
    PurchaseCounted --> [*]
```

- A duplicate webhook is a no-op: `INSERT IGNORE` on the `order_id` primary key still answers 200 (`ajax/tn-order-webhook.php:4-5`). A missing `TN_WEBHOOK_SECRET` returns 401 for every request (`ajax/tn-order-webhook.php:11-14`). **Verified**.
- Both the signed-link and the webhook formats are **SeatOutlet's own design**. They work only if TicketNetwork sends them (`inc/order-verify.php:1-10`). Whether TN is configured to send either in production is **Unverified**.
- Cancellations and refunds have no state in SeatOutlet: no code updates or deletes `verified_orders`.

## 7. Migrations, seeds, sync, backups and restore

### 7.1 Migrations

| Command | Effect | Evidence |
|---|---|---|
| `php db/migrate.php` | Applies pending `db/migrations/*.sql` in filename order and records each in `schema_migrations`. Stops at the first failure. | `db/migrate.php:62-88` |
| `php db/migrate.php --status` | Lists `[applied]` and `[pending]` | `db/migrate.php:66-69` |
| `php db/migrate.php --seed=NAME` | After the migrations, runs `db/seeds/NAME.sql`, which is not tracked | `db/migrate.php:90-104` |

- CLI only: `inc/cli-guard.php` is required at `db/migrate.php:2`.
- Rules: never edit a merged migration; write re-runnable SQL; use the next free number (CONTRIBUTING.md, "Database migrations").
- CI applies every migration twice, then applies `--seed=page_rules_sample` twice, against a fresh MySQL container (`.github/workflows/ci.yml:254-257`, `.github/workflows/ci.yml:339-342`). **Verified**.
- **Deploy**: `deploy/pull-deploy.sh` runs `cron/backup-db.php` first whenever `--status` shows a pending migration (`deploy/pull-deploy.sh:175-182`), then runs `db/migrate.php` (`deploy/pull-deploy.sh:192`). A failed migration writes `.deploy-error` and leaves the deploy marker unchanged so the next run retries. `DEPLOY_MIGRATE` (default 1, `deploy/pull-deploy.sh:50`), `DEPLOY_BACKUP` and `DEPLOY_REQUIRE_BACKUP` control this. Live is documented as `DEPLOY_MIGRATE=0` (**Unverified**).
- **Request-time auto-migrate**: `inc/auto-migrate.php`. It is on by default only on non-indexable hosts and on the live host only with `SO_AUTO_MIGRATE=1` (`inc/auto-migrate.php:9-18`). It checks at most every 2 minutes under a lock. On an indexable host it refuses to migrate unless a dump from the last 36 hours exists (`inc/auto-migrate.php:25`, `inc/auto-migrate.php:60-63`). CLAUDE.md forbids turning it on in production.

### 7.2 Seeds

`db/seeds/` holds `faq_location_pages.sql`, `page_rules_sample.sql` and `seo_focus_keywords.sql`. None is applied automatically. They are intended to be safe to re-run. Whether any of them has been applied to the shared beta/live database is **Unverified**.

### 7.3 Data synchronisation from TicketNetwork

- **On demand:** every page calls TN through `tnRequest()`, which uses the cache, single-flight, stale-while-revalidate, a circuit breaker and the shared call budget (details in [../reliability.md](../reliability.md) and [integrations-and-jobs.md](integrations-and-jobs.md)).
- **Bulk catalog:** `cron/tn-bulk-import.php [auto|full|incremental]` runs hourly. It does a full refresh when the last full run is over a day old and the time is 07:00–10:59 UTC; otherwise it pulls changes since the last good run with 10 minutes of overlap (`cron/tn-bulk-import.php:3-18`). It deletes rows only after a full run that reached the end and saw more than half of the previous count (`cron/tn-bulk-import.php:211-230`, `tnBulkMayDelete()`). Readers treat the copy as usable only when the last full refresh is at most 36 hours old (`inc/tn-bulk-read.php:17`). It is off unless `TN_BULK_ENABLED=1`. CLAUDE.md: do not start a full import or change this cron without the owner's approval. The script header says "nothing on the site reads the table yet" (`cron/tn-bulk-import.php:18`), which is stale: `inc/tn-bulk-read.php` reads it.
- **Snapshots:** `tnSnapshotSave()` on every complete event; `cron/warm-snapshots.php` refreshes `cache/pages/`.
- **Slugs:** `url_slugs` rows are created lazily the first time a link is built (`inc/slugs.php:166-230`). No batch backfill job was found.

### 7.4 Backups

`cron/backup-db.php` (**Verified**):
- Runs `mysqldump --single-transaction --quick --routines --default-character-set=utf8mb4` and gzips the output to `seatoutlet-<DB_NAME>-<YYYYmmdd-HHMMSS>.sql.gz` (`cron/backup-db.php:57`, `cron/backup-db.php:67-72`).
- Writes to `SO_BACKUP_DIR`, by default `../seatoutlet-backups`. It refuses any path inside the web root (`cron/backup-db.php:49-56`). The folder is set to mode 0700 and each file to 0600.
- Passes the password through the `MYSQL_PWD` environment variable, never on the command line (`cron/backup-db.php:68`).
- Verifies every new dump: the gzip must be intact and the tables `leads`, `lead_interests`, `images`, `blog_posts` and `schema_migrations` must be present (`cron/backup-db.php:23-41`, `cron/backup-db.php:78`). `php cron/backup-db.php --verify=FILE` runs the same check.
- Optionally copies each dump to `SO_BACKUP_S3` with `aws s3 cp --sse AES256` (`cron/backup-db.php:81-87`). A failed copy keeps the local dump.
- Keeps dumps for `SO_BACKUP_KEEP_DAYS`, 14 days by default (`cron/backup-db.php:50`, `cron/backup-db.php:89-91`).
- Is documented as a nightly job and is also run by the deploy before migrations. The server crontab is **Unverified**.
- Does **not** call `soCronWatch()`, so a failed nightly run does not report to Sentry through that hook. Failures go to stderr and the exit code only. The same applies to `check-php-version.php`, `check-tn-health.php` and `tn-bulk-import.php`, though those report through their own means (see [integrations-and-jobs.md](integrations-and-jobs.md)).

Not backed up: the `cache/` tree, the sitemaps, the R2 image bucket and `inc/env.local.php`. **Inferred**: the backup script dumps only the database.

### 7.5 Restore procedure

This procedure comes from `docs/pull-deploy.md` ("Backups and rollback") and the backup script. It has **not been tested** in this audit.

1. Choose the dump: the newest file in `SO_BACKUP_DIR`, or the dump taken before a bad migration.
2. Check it: `php cron/backup-db.php --verify=/path/to/seatoutlet-<db>-<stamp>.sql.gz`.
3. Get the owner's approval. The beta and live installs share the database, so a restore affects both.
4. Restore into the database named by `DB_NAME`: `gunzip -c <dump> | mysql --host=<DB_HOST> --user=<DB_USER> -p <DB_NAME>`.
5. Roll the code back to the matching commit if a migration is being undone (`DEPLOY_REF=<sha>`, see [setup-deployment-and-operations.md](setup-deployment-and-operations.md)).
6. Check the result: `php db/migrate.php --status`, `SELECT COUNT(*) FROM tn_event_snapshot`, `SELECT COUNT(*) FROM url_slugs` (the slug registry guard needs at least 200 rows per type), and `/ajax/health.php`.

Rows written since the dump, such as new leads, verified orders and contact messages, are lost unless they are exported before the restore.

### 7.6 Retention rules found in code

| Data | Rule | Evidence |
|---|---|---|
| `web_vitals` | Deleted after 90 days (weekly cron) | `cron/prune-vitals.php:9` |
| `tn_event_snapshot` | Deleted after 180 days unseen; deleted at once when TN says the event is not found | `cron/warm-event-details.php:54-57`, `functions.php:1233-1243` |
| `tn_bulk_events` | Rows not seen in a good full run are deleted | `cron/tn-bulk-import.php:220` |
| `rate_limits` | Expired rows swept (500 per sweep) | `inc/request-guard.php:91` |
| DB dumps | 14 days (`SO_BACKUP_KEEP_DAYS`) | `cron/backup-db.php:89-91` |
| Page snapshots | 14 days | `functions.php:3413`, `functions.php:3450` |
| TN file cache | Swept after 15 days | `functions.php:295` |
| `leads`, `lead_interests`, `newsletter_leads` | **No retention code found.** Unsubscribe is a flag, not a deletion. | `inc/leads-core.php:340-362` |
| `contact_messages` | **No retention code found** | — |
| `verified_orders` | **No retention code found** | — |
| `admin_password_resets` | **No retention code found.** Rows are marked `used_at`. | `admin/reset-password.php:30` |
| `event_redirects`, `url_slugs`, `city_counties`, `images` | Kept permanently by design (stable URLs) | `0042_url_slugs.sql:1-4` |

There is no documented procedure for deleting one person's data, for example a lead or contact-message erasure request. Deletion today means manual SQL. Deleting a `leads` row cascades to `lead_interests`; Brevo contacts must be removed separately (`soLeadBrevoBlock()`, `inc/leads-core.php:330`). See [security-and-access.md](security-and-access.md) and [open-questions.md](open-questions.md).
