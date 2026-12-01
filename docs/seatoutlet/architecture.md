# System architecture

Audit date: 2026-12-01 · Repository: M-anil111/seat-outlet · Commit: 64861df29d29b4d0e1871011794c129ea629614e (branch claude/eager-einstein-yf244y, same as main at audit)

Legend: **Verified** = read in code or config at this commit. **Inferred** = follows from the code but not stated or tested directly. **Unverified** = taken from existing docs or about production, not confirmed during this audit.

> Production access during this audit: `https://seatoutlet.com/` answered every automated request (curl and headless Chromium) with a Cloudflare managed challenge (`HTTP 403`, `server: cloudflare`, `cf-mitigated: challenge`). `beta.seatoutlet.com` could not be reached from the audit environment. Every statement about production below therefore comes from the repository or existing docs and is marked Unverified unless the repository itself proves it. See [open-questions.md](open-questions.md).

Related: [README.md](README.md) · [website-and-user-flows.md](website-and-user-flows.md) · [api-reference.md](api-reference.md) · [database-and-data-flows.md](database-and-data-flows.md) · [integrations-and-jobs.md](integrations-and-jobs.md) · [setup-deployment-and-operations.md](setup-deployment-and-operations.md) · [security-and-access.md](security-and-access.md)

---

## 1. Summary

SeatOutlet is a ticket resale storefront. It does not own ticket inventory, prices, orders or payments. It renders discovery pages (performers, venues, cities, categories, events, blog) from the TicketNetwork (TN) catalog API, shows TicketNetwork's Seatics seat map on event pages, and hands the buyer to TicketNetwork's hosted white-label checkout. SeatOutlet owns its content (blog, page rules, SEO copy, images), its sign-ups (leads, price alerts), contact messages, and caches/copies of catalog data.

| Item | Value | Evidence |
|---|---|---|
| Language/runtime | PHP 8.1+ (Composer platform pinned to 8.1.0), no framework | Verified: `composer.json` (`"php": ">=8.1"`, platform `8.1.0`) |
| Web server | nginx + PHP-FPM, managed by CloudPanel | Verified (config): `deploy/nginx/seatoutlet.com.vhost:151` (`location ~ \.php$`). CloudPanel: Unverified (`docs/production-safeguards.md`) |
| Database | MariaDB/MySQL via `mysqli`, exceptions on every error | Verified: `db/config.php:65` (`mysqli_report(MYSQLI_REPORT_ERROR \| MYSQLI_REPORT_STRICT)`) |
| Dependencies | Committed `vendor/`: `aws/aws-sdk-php`, `guzzlehttp/guzzle`, `maxmind-db/reader`, `predis/predis`, `sentry/sentry` | Verified: `composer.json` `require` |
| Other vendored code | `phpmailer/` (PHPMailer source, loaded directly), `lib/` (Bootstrap 5.3.8, jQuery, flatpickr, slick-carousel served locally) | Verified: `inc/so-mailer.php:4-6`, `ls lib` |
| Deployment | Server-side pull from GitHub every 2 minutes (`deploy/pull-deploy.sh`) | Verified (script); schedule Unverified (server crontab not in repo) |

`predis/predis` is a declared dependency, but no application code outside `vendor/` references `Predis` or `REDIS` (Inferred: grep at this commit). Redis is not part of the running architecture.

## 2. Repositories and code layout

Only one repository exists for this system: `M-anil111/seat-outlet`. No other repository is referenced by the code, CI or deploy scripts (Verified: `.github/workflows/*.yml`, `deploy/pull-deploy.sh`).

| Path | Role |
|---|---|
| `*.php` (root, 154 files) | Public pages. Most are thin wrappers that include a renderer (for example `nfl-tickets.php:5` requires `category.php`). Real renderers: `event.php`, `performer.php`, `venue.php`, `city.php`, `category.php`, `checkout.php`, `blog.php`, `index.php`. |
| `functions.php` | Bootstrap plus a shared library of about 7,000 lines: TN client, caching, layout, markup, SEO helpers. Directly requesting it answers 404 (`functions.php:3`). |
| `inc/` | Newer modules: call budget (`tn-budget.php`), bulk catalog (`tn-bulk*.php`), slugs, SEO, leads, images, CSP, crawl guard, auto-migrate, cron reporting. |
| `ajax/` | JSON/data endpoints and the order webhook. See [api-reference.md](api-reference.md). |
| `admin/` | Custom CMS. See [security-and-access.md](security-and-access.md). |
| `cron/` | CLI-only scheduled scripts. See [integrations-and-jobs.md](integrations-and-jobs.md). |
| `db/` | Connection (`config.php`), migration runner, `migrations/*.sql`, `seeds/`. See [database-and-data-flows.md](database-and-data-flows.md). |
| `deploy/` | Pull deploy script, nginx vhost, env examples, verification scripts. |
| `tools/` | Tests, static checks, asset builders. |
| `cache/` | Runtime file cache, page snapshots, rate-limit counters, worker stamps (written by PHP, git-ignored). |

## 3. Runtime and request lifecycle

```mermaid
sequenceDiagram
    autonumber
    participant B as Browser
    participant N as nginx (vhost)
    participant P as PHP page (e.g. performer.php)
    participant F as functions.php bootstrap
    participant C as File cache (cache/)
    participant T as TicketNetwork API
    participant D as MariaDB
    B->>N: GET /artist/some-artist
    N->>N: fastcgi_cache lookup (HIT -> answer)
    N->>P: rewrite to /performer.php?slug=some-artist
    P->>F: require functions.php
    F->>D: connect (db/config.php), load constants, Sentry init
    F->>F: crawl guard (may answer 429/403 and exit)
    P->>D: slug -> TN id (url_slugs)
    P->>C: tnRequest(): fresh cache entry?
    alt cache miss or expired beyond grace
        P->>T: live call (budget token, breaker closed)
        T-->>P: JSON
        P->>C: store answer
    end
    P-->>B: HTML (header.php + body + footer.php), cache headers
    Note over P: after the response (fastcgi_finish_request): stale refresh, image worker, sitemap step, top performers, auto-migrate (beta)
```

Step by step:

1. **nginx rewrites clean URLs** to PHP scripts (Verified: `deploy/nginx/seatoutlet.com.vhost:122-129`). Examples: `/artist/<slug>` → `performer.php?slug=`, `/(event|venue|city|category|county)/<slug>` → `<type>.php?slug=`, location combinations such as `/artist-city/<a>/<b>`, holiday pages `/<holiday>-in-<city>` → `holiday-city.php`, `/blog/<slug>` → `blog.php?slug=`. Any other extensionless path falls through to `/<path>.php` (`:187-191`). Repository folders (`docs`, `deploy`, `tools`, `db`, `cron`, `cache`, `vendor`, `inc`, …), dotfiles and source extensions return 404 (`:132-136`). Unknown paths render `404.php` (`:113`).
2. **nginx page cache.** `fastcgi_cache_path … keys_zone=seatoutlet_pages` (`:10`), applied to PHP at `:159-167` with cache lock, stale-on-error and background update. It respects `X-Accel-Expires` set by the app (Verified: `functions.php:3006-3028`, `sendPageCacheHeaders()`): 120 s for a good page, `X-Accel-Expires: 0` plus `Cache-Control: no-store` for a page built without API data (`functions.php:3022-3023`). Admin, checkout and order pages are `private, no-store` (`functions.php:3014`).
3. **Page wrapper** includes `functions.php` (directly or through `header.php`).
4. **Bootstrap** (`functions.php`): loads TN listing-copy, dead-performer, budget, CSP, bulk and redirect modules (`:4-10`); registers a slow-request logger (`:33`); opens the database and reads `inc/env.local.php` (`db/config.php:15`); loads constants (`inc/constants.php`, which answers 503 when a required secret is missing, `inc/constants.php:83-127`); loads Composer autoload (`:36`); initialises Sentry when `SENTRY_DSN` is set (`:44-50`); runs the crawl guard **before** any shutdown hook is registered (`:6981`); then registers four background shutdown hooks (`:6982-6985`).
5. **Renderer** resolves the slug to a TN id, then calls `tnRequest()` (`functions.php:604`).
6. **TN client** (`tnRequestRaw()`, `functions.php:640-718`), in this order:
   - fresh file-cache entry → answer;
   - stale but inside the grace window → answer, then refresh after the response (`tnScheduleRefresh()`, `:549`);
   - local bulk catalog copy when enabled (`tnBulkFallback()`, `inc/tn-bulk-read.php`);
   - remembered "not found" (negative cache);
   - circuit breaker open for this endpoint family (`events` or `reference`, `inc/tn-budget.php:19`) → stale copy within its limit, else bulk copy, else empty and the page is marked degraded;
   - single-flight: one live call per cold key, others wait;
   - live call via `tnFetchStore()` (`:725`) after a token from the shared budget (`tnBucketAllow()`, `:719`; default 0.75 calls per second, `inc/tn-budget.php:180`).
   Stale limits: event lists/details 2 h (`TN_STALE_LISTING`, `inc/tn-listing-copy.php:11`), stored event copies 24 h (`TN_LISTING_COPY_TTL`, `:23`), reference data 14 days (`TN_STALE_ON_ERROR`, `:8`). Breaker base period 20 s (`TN_BREAKER_SECONDS`, `functions.php:378`).
7. **Fallbacks when data cannot be fetched.** A page that rendered fully is stored gzipped under `cache/pages/` (`soSnapshotStore()`, `functions.php:3431`). `renderUnavailablePage()` (`functions.php:2907`) serves that snapshot; without one the page answers 503 with `Retry-After`. Event pages also fall back to `tn_event_snapshot` and `tn_bulk_events` rows (Unverified detail from `docs/reliability.md`; tables Verified in `db/migrations/0048_tn_event_snapshot.sql`, `0050_tn_bulk_events.sql`).
8. **Layout.** `header.php` (meta, CSP nonce, GTM, consent default) and `footer.php` (scripts chosen by URL path, Google Places loader) wrap the body.
9. **After the response** (PHP-FPM `fastcgi_finish_request`): stale refreshes, `soTopPerformersMaybeRun`, `soAutoMigrateMaybeRun`, `soSitemapMaybeRun`, `imageWorkerMaybeRun` (`functions.php:6982-6985`), Wikipedia bio fetch (`functions.php:1519-1529`). Details: [integrations-and-jobs.md](integrations-and-jobs.md#5-web-triggered-background-work).

## 4. Environments

| Environment | Address | TN API | Indexable | Database | Evidence |
|---|---|---|---|---|---|
| Local | `HOME_URL` you set, e.g. `http://127.0.0.1:8000` (`php -S`) | Sandbox by default (`BASE_URL` default `https://sandbox.tn-apis.com`) | No (`localhost` forces noindex) | Your own | Verified: `inc/constants.php:15`, `README.md` |
| Beta | `https://beta.seatoutlet.com` | Live catalog (per docs) | No (`SITE_INDEXABLE` unset; `SO_REFUSE_CRAWLERS=1` recommended) | Shared with live (per docs) | Unverified: `docs/production-safeguards.md` |
| Live | `https://seatoutlet.com` | Live, `https://www.tn-apis.com` | Yes (`SITE_INDEXABLE=1`) | Shared with beta; live deploy runs with `DEPLOY_MIGRATE=0` | Unverified: `docs/production-safeguards.md` |
| Staging | none found | – | – | – | Verified absent: only beta/live/local appear in deploy docs. `beta.`/`staging.`/`dev.` hosts are handled as non-indexable by code (`inc/constants.php:129`). |

Key switches (all in `inc/constants.php`, Verified):

| Constant | Default | Meaning |
|---|---|---|
| `BASE_URL` (`:15`) | `https://sandbox.tn-apis.com` | TN API host. `SO_TN_LIVE_API` is true for `tn-apis.com` (`:19`). |
| `WEBSITE_CONFIG_ID` (`:20`) | sandbox config 12498, or `WEBSITE_CONFIG_ID_LIVE` (27773) when the API is live | Seatics widget/checkout configuration; must match the API environment. |
| `BROKER_ID`, `SITE_ID` (`:21-22`) | 9250, 30 | TN broker and site identifiers. |
| `HOME_URL` (`:23`) | `https://beta.seatoutlet.com` | Address used in links, canonicals and sitemaps. |
| `SO_PUBLIC_ORIGIN` (`:26`) | `https://seatoutlet.com` | The public production origin. |
| `SITE_INDEXABLE` (`:35-36`) | false unless set | Controls robots/noindex, crawl refusal, auto-migrate default. |
| `TN_CHECKOUT_URL` (`:65`) | `https://checkout.seatoutlet.com` | Hosted checkout host (CNAME to TicketNetwork, per `CONTRIBUTING.md`). |
| `AWS_CDN_URL` (`:30`) | `https://cdn-beta.seatoutlet.com/` | Public base for stored images (R2). |
| `GTM_ID` (`:70-74`) | the production container on the live site, empty elsewhere | Google Tag Manager. |

Safety interlock: the site refuses to run (503) when the TN API is live but `HOME_URL` is a beta/staging/local address, unless `SO_ALLOW_MIXED_ENV=1` (Verified: `inc/constants.php:129-131`). This conflicts with the documented beta setup, which uses the live catalog with a beta address. Beta must therefore set `SO_ALLOW_MIXED_ENV=1` or use the sandbox (Inferred). See [open-questions.md](open-questions.md).

Settings are read only from `inc/env.local.php` (`putenv()` lines, git-ignored, loaded by `db/config.php:15`). `.env.example` lists names only. Full list: [setup-deployment-and-operations.md](setup-deployment-and-operations.md).

## 5. Hosting, CDN and storage

| Layer | What | Status |
|---|---|---|
| DNS/edge | Docs (24 Nov 2026) say the apex is DNS-only, with no Cloudflare proxy or Worker. On 2026-12-01 the apex answered from Cloudflare (`server: cloudflare`, managed challenge). | **Conflict**: Unverified which is current. Cloudflare proxy appears active with a bot challenge. `docs/cloudflare-proxy.md` describes re-enabling the proxy. |
| Origin | nginx + PHP-FPM on one CloudPanel server hosting both beta and live as separate sites | Unverified (`docs/production-safeguards.md`) |
| Page cache | nginx `fastcgi_cache`, 120 s per good page, governed by the app's `X-Accel-Expires` | Verified config: `deploy/nginx/seatoutlet.com.vhost:10,159-167`. Whether the server runs this exact file: Unverified. |
| App file cache | `cache/tn_*.json` (API answers), `cache/pages/` (page snapshots), `cache/ratelimit/`, worker stamps, `search_vocab.json`, `dead_performers.json` | Verified: `functions.php:3427`, `inc/crawl-guard.php` |
| Shared token and budget dir | `TN_TOKEN_DIR`, `TN_BUDGET_DIR` point beta and live at one folder so they share one OAuth token and one call budget | Verified code: `functions.php:149-161`. Server setting: Unverified. |
| Object storage | Cloudflare R2 (S3 API) bucket for entity images, endpoint `https://<account>.r2.cloudflarestorage.com`, public URL `AWS_CDN_URL` (`cdn-beta.seatoutlet.com`) | Verified: `functions.php:52-77`, `inc/constants.php:28-30` |
| Database backups | `cron/backup-db.php`: gzip dumps outside the web root, kept 14 days, optional copy to S3 (`SO_BACKUP_S3`) | Verified script. Schedule and S3 copy: Unverified. |
| GeoIP DB | MaxMind GeoLite2-City file outside the web root (`GEOIP_DB_PATH`) | Verified: `inc/constants.php:58` |

## 6. System diagram

```mermaid
flowchart LR
    subgraph Client
      BR[Visitor browser]
      BOT[Search and SEO crawlers]
    end
    subgraph Edge["Edge (state unclear, see open questions)"]
      CF[Cloudflare proxy / challenge]
    end
    subgraph Server["SeatOutlet server (CloudPanel)"]
      NG[nginx vhost<br/>rewrites + fastcgi_cache]
      PHP[PHP-FPM app<br/>pages, ajax, admin]
      FC[(cache/ files<br/>API cache, snapshots)]
      CRON[cron/*.php<br/>+ pull-deploy.sh]
      GEO[(GeoLite2 file)]
    end
    DB[(MariaDB<br/>shared beta+live)]
    subgraph TN["TicketNetwork (external)"]
      TNKEY[key-manager OAuth]
      TNAPI[Catalog API<br/>tn-apis.com]
      SEAT[Seatics MapWidget3]
      CHK[Hosted checkout<br/>checkout.seatoutlet.com]
    end
    R2[(Cloudflare R2<br/>cdn-beta.seatoutlet.com)]
    BREVO[Brevo SMTP + Contacts API]
    SENTRY[Sentry]
    GTM[GTM / GA4]
    ADS[Google AdSense / Funding Choices]
    GOOG[Google Maps Places + reCAPTCHA]
    IMG[Wikidata / Commons / Wikipedia /<br/>TheSportsDB / Openverse / Pexels /<br/>Pixabay / Unsplash]
    CENSUS[US Census geocoder]
    MM[MaxMind download]
    IDX[IndexNow]
    GH[GitHub repo + Actions]

    BR --> CF --> NG
    BOT --> CF
    NG --> PHP
    PHP <--> FC
    PHP <--> DB
    PHP --> TNKEY
    PHP --> TNAPI
    CRON --> TNAPI
    CRON --> DB
    BR -- seat map JS --> SEAT
    BR -- buy --> CHK
    CHK -. signed order webhook .-> PHP
    CHK -. redirect to /order-confirmation .-> BR
    PHP --> R2
    BR -- images --> R2
    PHP --> BREVO
    CRON --> BREVO
    PHP --> SENTRY
    CRON --> SENTRY
    BR --> GTM
    BR --> ADS
    BR --> GOOG
    PHP --> GOOG
    PHP --> IMG
    CRON --> IMG
    CRON --> CENSUS
    CRON --> MM --> GEO
    PHP --> GEO
    CRON --> IDX
    CRON -- git fetch main --> GH
    GH -- watchdog / lighthouse GETs --> CF
```

## 7. Data ownership

| Data | System of record | SeatOutlet's copy | Evidence |
|---|---|---|---|
| Events, dates, venues, performers, categories | TicketNetwork catalog | File cache (minutes to 14 days), `tn_event_snapshot`, `tn_bulk_events`, `url_slugs`, `event_redirects`, sitemaps | Verified: `functions.php:604-760`, migrations 0042/0048/0050/0011 |
| Ticket inventory and listings (ticket groups) | TicketNetwork, shown through the Seatics widget | Counts and lowest prices from catalog responses only. The widget loads listings directly in the browser. | Verified: `event.php:35`, `js/event-widget.js:19` |
| Prices | TicketNetwork | Cached in list answers; price-alert baselines in `lead_interests` | Verified: `cron/send-price-alerts.php` header |
| Ticket hold, payment, order creation, fulfilment, refunds | TicketNetwork hosted checkout | None. SeatOutlet stores only verified order ids/totals for analytics (`verified_orders`). | Verified: `checkout.php:9-10`, `ajax/tn-order-webhook.php:1-5`, migration 0051 |
| Buyer identity and payment details | TicketNetwork checkout | Not collected by SeatOutlet. `order-confirmation` receives order id/total from the redirect query. | Verified: `order-confirmation.php:8-18` |
| Newsletter/alert sign-ups (leads) | SeatOutlet `leads`, `lead_interests` (MariaDB) | Optional copy to Brevo contacts | Verified: `inc/leads-core.php:286-309` |
| Contact messages | SeatOutlet `contact_messages`, also emailed via Brevo SMTP | – | Verified: `inc/contact.php:264` |
| Blog, page rules, content blocks, FAQ, bios, keywords | SeatOutlet MariaDB, edited in `/admin` | – | Verified: migrations 0002-0006, `admin/` |
| Static SEO copy and keyword plan | Repository (`inc/seo-copy/`, `inc/seo-keywords.php`) | – | Verified |
| Entity images | Third-party sources (licences recorded), stored in R2 | `images` table holds provenance | Verified: `inc/images.php:63-69` |
| Real-user speed metrics | SeatOutlet `web_vitals` (90-day retention) | – | Verified: `cron/prune-vitals.php` |
| Admin accounts and sessions | SeatOutlet `admin_users` (migration 0001), PHP sessions in a private folder | – | Verified: migration 0001. Session details: [security-and-access.md](security-and-access.md) |
| Analytics events | Google (GA4 via GTM) | dataLayer pushes only | Verified: `checkout.php:163`, `CONTRIBUTING.md` |
| Errors | Sentry | PHP error log on the server | Verified: `functions.php:44-50` |

## 8. What SeatOutlet controls and what external providers operate

| SeatOutlet controls (in this repository or on its server) | Operated by external providers |
|---|---|
| All PHP pages, admin CMS, ajax endpoints, cron scripts | TicketNetwork catalog API, OAuth key manager, rate limits and subscription tier |
| nginx vhost rules, page cache, robots.txt, sitemaps | Seatics MapWidget3 (seat map and listings UI) |
| MariaDB schema and data (content, leads, snapshots, slugs) | TicketNetwork hosted checkout, payment and order fulfilment, the post-purchase redirect, the webhook sender |
| File cache and page snapshots | Cloudflare DNS/proxy and R2 storage (account owned by the site owner) |
| Deploy script and server crontab | GitHub hosting and Actions runners |
| `inc/env.local.php` (secrets) | Brevo (SMTP relay, contacts), Sentry, Google (GTM/GA4, AdSense, Maps, reCAPTCHA) |
| CSP policy (`inc/csp.php`) | Image sources (Wikimedia, TheSportsDB, Openverse, Pexels, Pixabay, Unsplash), MaxMind, US Census geocoder, IndexNow |
| | CloudPanel host (server OS, PHP-FPM, MariaDB service) |

## 9. Architectural risks noted during the audit

| Risk | Evidence | Status |
|---|---|---|
| Beta and live share one database, so a beta migration changes live data and schema | `docs/production-safeguards.md` (live `DEPLOY_MIGRATE=0`) | Unverified |
| Both installs share one TN key (about 50 calls a minute), so beta traffic consumes live's budget | `docs/production-safeguards.md`, `inc/tn-budget.php` | Unverified (setting); code Verified |
| Live deploys `main` directly, with no CI gate in front of the pull | `deploy/pull-deploy.sh:47` default `main`. `promote.yml` says live deploys a `production` branch, which conflicts with `docs/production-safeguards.md`. | Conflict, see [open-questions.md](open-questions.md) |
| Committed defaults for some identifiers (R2 account id, reCAPTCHA site key, GTM container) in `inc/constants.php:28,40,74` | Not secrets, but environment-specific | Verified |
| Images served from `cdn-beta` hostname on production | `inc/constants.php:30` | Verified default. Live override: Unverified. |
