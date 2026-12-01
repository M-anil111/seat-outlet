# Integrations and background jobs

Audit date: 2026-12-01 · Repository: M-anil111/seat-outlet · Commit: 64861df29d29b4d0e1871011794c129ea629614e (branch claude/eager-einstein-yf244y, same as main at audit)

Legend: **Verified** = read in code or config at this commit. **Inferred** = follows from the code but not stated or tested directly. **Unverified** = taken from existing docs or about production, not confirmed during this audit.

The server crontab, the provider dashboards (TicketNetwork, Brevo, Sentry, Google, Cloudflare) and production logs were not available. Schedules marked "documented" come from `CONTRIBUTING.md`, `docs/pull-deploy.md`, `docs/resource-use.md` or the scripts' own headers. Whether the server actually runs them is **Unverified**.

Related: [architecture.md](architecture.md) · [api-reference.md](api-reference.md) · [database-and-data-flows.md](database-and-data-flows.md) · [setup-deployment-and-operations.md](setup-deployment-and-operations.md) · [security-and-access.md](security-and-access.md) · [open-questions.md](open-questions.md)

---

## 1. Integration inventory

| # | Provider | Used for | Direction | Config names | Code |
|---|---|---|---|---|---|
| 1 | TicketNetwork catalog API | Events, performers, venues, categories, search, suggest | Server → TN | `BASE_URL`, `CONSUMER_KEY`, `CONSUMER_SECRET`, `TN_TOKEN_DIR`, `TN_BUDGET_DIR`, `TN_CALLS_PER_SECOND`, `TN_BOT_SHARE`, `TN_TOOL_SHARE`, `TN_PROFILE` | `functions.php:186-760`, `inc/tn-budget.php` |
| 2 | TicketNetwork bulk events | Local catalog copy `tn_bulk_events` | Cron → TN | `TN_BULK_ENABLED`, `TN_BULK_PER_PAGE`, `TN_BULK_READ` | `cron/tn-bulk-import.php`, `inc/tn-bulk.php`, `inc/tn-bulk-read.php` |
| 3 | Seatics MapWidget3 (TicketNetwork) | Seat map and ticket listings on event pages | Browser → Seatics | `WEBSITE_CONFIG_ID`, `WEBSITE_CONFIG_ID_LIVE` | `event.php:35`, `js/event-widget.js` |
| 4 | TicketNetwork hosted checkout | Ticket hold, payment, order | Browser → checkout host | `TN_CHECKOUT_URL` | `checkout.php:41`, `event.php:184-189` |
| 5 | TN order webhook (inbound) | Verified order records for analytics | Sender → `/ajax/tn-order-webhook.php` | `TN_WEBHOOK_SECRET` | `ajax/tn-order-webhook.php`, `inc/order-verify.php` |
| 6 | Brevo SMTP (via PHPMailer) | Lead welcome mail, alerts, contact form, admin password reset | Server → Brevo | `SMTP_USER`, `SMTP_PASS`, `SMTP_HOST`, `SMTP_PORT`, `SO_MAIL_FROM`, `SO_MAIL_ADDRESS`, `SO_LEAD_NOTIFY_TO` | `inc/lead-mail.php:33-47`, `inc/contact.php:94-113`, `admin/includes/mailer.php:23`, `inc/so-mailer.php` |
| 7 | Brevo Contacts API | Copy of each sign-up | Server → Brevo | `BREVO_API_KEY`, `BREVO_LIST_ID` | `inc/leads-core.php:286-309` |
| 8 | Sentry | PHP errors, cron failures, health alerts | Server → Sentry | `SENTRY_DSN`, `SENTRY_ENVIRONMENT` | `functions.php:44-50`, `inc/cron-report.php` |
| 9 | Google Tag Manager / GA4 | Page and ecommerce analytics | Browser → Google | `GTM_ID` | `inc/consent.php:14-32`, `inc/constants.php:70-74` |
| 10 | Google AdSense / Funding Choices | Ads and consent messaging | Browser → Google | `ADSENSE_CLIENT`, `ADSENSE_SLOT_<PLACEMENT>`, `ADSENSE_PLACEHOLDER` | `inc/adsense.php:27-82`, `inc/csp.php:20-50` |
| 11 | Google Maps JavaScript API (Places) | Location autocomplete in the browser | Browser → Google | `GAPI_KEY` (required) | `footer.php:270` |
| 12 | Google reCAPTCHA v3 | Bot check on sign-up and contact forms | Browser + server → Google | `RECAPTCHA_SITE_KEY`, `RECAPTCHA_SECRET_KEY` (required) | `inc/leads-core.php:66`, `inc/contact.php:81` |
| 13 | Cloudflare R2 (S3 API) | Entity image storage | Server → R2; browser reads `AWS_CDN_URL` | `AWS_ACCESS_KEY`, `AWS_SECRET_KEY` (required), `AWS_ACCOUNT_ID`, `AWS_BUCKET_NAME`, `AWS_CDN_URL` | `functions.php:52-77`, `inc/constants.php:28-30` |
| 14 | Image sources: Wikidata, Wikimedia Commons, TheSportsDB, Openverse, Pexels, Pixabay, Unsplash | Performer, team, venue, festival, city images | Server → providers | `THESPORTSDB_KEY`, `PEXELS_API_KEY`, `PIXABAY_API_KEY`, `UNSPLASH_ACCESS_KEY`, `IMAGE_WEB_WORKER` | `inc/images.php:47-69` |
| 15 | Wikipedia API | Performer biographies | Server → Wikipedia | none | `functions.php:1519-1539` |
| 16 | MaxMind GeoLite2 | Visitor city lookup (local file) | Cron downloads; lookups are local | `MAXMIND_ACCOUNT_ID`, `MAXMIND_LICENSE_KEY`, `GEOIP_DB_PATH`, `GEOIP_FALLBACK_IPAPI` | `inc/geoip.php`, `cron/geoip-update.php` |
| 17 | ip-api.com (optional fallback) | Geo lookup when the file has no answer | Server → ip-api (plain HTTP) | `GEOIP_FALLBACK_IPAPI=1` | `inc/geoip.php:97-105` |
| 18 | US Census geocoder | City → county mapping | Cron → Census | none | `inc/counties.php:28`, `cron/resolve-counties.php` |
| 19 | IndexNow | New event URL notification (Bing and others) | Cron → `api.indexnow.org` | `SO_INDEXNOW_KEY` | `cron/indexnow.php:20-52` |
| 20 | GitHub | Code source for the pull deploy; CI, watchdog, Lighthouse, promote, TN check | Server pulls; Actions read the site | Deploy key on server; repo secrets `CONSUMER_KEY`, `CONSUMER_SECRET`; variable `LIGHTHOUSE_SITE_URL` | `deploy/pull-deploy.sh`, `.github/workflows/` |
| 21 | Cloudflare (DNS / proxy) | DNS, and possibly proxy plus bot challenge | Visitors → Cloudflare | none in code; `CF-Connecting-IP`/`CF-IPCity` read only when present | `inc/request-guard.php`, `docs/cloudflare-proxy.md` |

Declared but unused: `GKGSAPI_KEY` is defined (`inc/constants.php:52`) but nothing reads it (Verified: grep). `predis/predis` is installed, but no application code uses it (Verified: grep). Browser-side assets also load from `d1s8091zjpj5vh.cloudfront.net` and `tickettransaction.com` (Seatics/TicketNetwork assets, allowed in `inc/csp.php:20-25`) ; the CSP also allows `static.cloudflareinsights.com` (Cloudflare Web Analytics beacon, injected by Cloudflare when enabled, not by the app).

---

## 2. Integration details

### 2.1 TicketNetwork catalog API

- **Owns:** the whole event catalog (events, performers, venues, cities, categories), prices on listings, ticket counts, sales rank.
- **Auth:** OAuth client credentials. `getTnAccessToken()` (`functions.php:186`) posts to `https://key-manager.tn-apis.com/oauth2/token` (`functions.php:229`). The token is cached in a file (`tnTokenCacheFile()`, `functions.php:154`) under `TN_TOKEN_DIR` or the system temp dir. A refresh happens under a lock. A 401 triggers one refresh and retry (Verified comment, `CONTRIBUTING.md` "Token rotation"). TN invalidates the previous token seconds after issuing a new one, so every process (web and cron, beta and live) must share one token directory (Unverified about server config).
- **Base URL:** `BASE_URL`, defaulting to `https://sandbox.tn-apis.com` (`inc/constants.php:15`). Live is `https://www.tn-apis.com`. Official docs: TicketNetwork developer portal (link not in repo). Internal notes: [`../ticketnetwork-api.md`](../ticketnetwork-api.md).
- **Data in:** JSON lists and details. Names are cleaned (`soCleanTnNames()`, `functions.php:620`).
- **Caching TTLs** (`tnDefaultTtl()`, `functions.php:297-304`, Verified): geo queries and `events/search` 300 s; `catalog/v2/events` 600 s; `catalog/v2/suggest` 3,600 s; all else 6 h. Grace window: answered stale while refreshed after the response.
- **Limits:** shared token bucket, default 0.75 calls per second (`inc/tn-budget.php:180`). Crawlers get their own small shares (`TN_BOT_SHARE` 0.35, `TN_TOOL_SHARE` 0.10 per `docs/reliability.md`). Crons may use only the upper half of the bucket. TN's stated limit is about 50 calls a minute (Unverified: `docs/reliability.md`, TN support 14 Oct 2026).
- **Timeouts and retries:** curl connect 5 s and total 15–20 s (`functions.php:115-116`, `:481-482`). One retry only for a fast dropped connection, never for timeouts or throttles (`functions.php:737-739`).
- **On failure:** the circuit breaker opens per family (`events`/`reference`) for 20 s, 60 s after a 429 or the server's `Retry-After` (5–300 s) (`functions.php:378-400`, `:745`). Stale answers are used within 2 h (lists and details), 24 h (stored event copies) or 14 days (reference) (`inc/tn-listing-copy.php:8-23`). Then the bulk copy, then the page snapshot, then 503 with `Retry-After`. Failures go to Sentry (`TicketNetwork API unavailable, circuit opened…`) and to `/ajax/health.php` counters.

### 2.2 TicketNetwork bulk events

- `GET /catalog/v2/events/bulk` (`cron/tn-bulk-import.php:23`) fills `tn_bulk_events` (migration 0050).
- Off unless `TN_BULK_ENABLED=1` (`inc/tn-bulk.php:40`), which needs a bulk role on the TN key. Page size is `TN_BULK_PER_PAGE` (default 5,000).
- Listing reads use the copy first when `TN_BULK_READ` is not `0` (`inc/tn-bulk-read.php:21`, `functions.php:667-670`). Also used as a fallback when the breaker is open.
- **Owner rule:** do not start a full import or change this cron without the owner's approval (`CLAUDE.md`).
- Whether the bulk role is granted and `TN_BULK_ENABLED=1` is set in production: Unverified.

### 2.3 Seatics MapWidget3

- Loaded on event pages from `https://mapwidget3.seatics.com/js?eventId=…&websiteConfigId=…` (`event.php:35`; widget glue `js/event-widget.js:19`).
- Owns the seat map, listing display, quantity selection and the deep link to checkout (`?tgid=&qty=&prc=`).
- SeatOutlet passes the checkout URL and domain to the widget (`event.php:184-189`) and hooks GA4 events and the "no tickets / event passed" handlers (`CONTRIBUTING.md` "Purchase flow").
- **Failure:** the event ID and website config must come from the same TN environment. Mixing sandbox and live makes the widget report every event as expired (Unverified: `CONTRIBUTING.md`). If the widget script fails to load, the page still renders its server-side content (Inferred).

### 2.4 TicketNetwork hosted checkout

- `TN_CHECKOUT_URL` (default `https://checkout.seatoutlet.com`, a DNS CNAME to TicketNetwork's white-label checkout per `CONTRIBUTING.md`; `inc/constants.php:65`).
- `checkout.php` (`/checkout?eid=&tgid=&qty=&prc=`) is SeatOutlet's review step that builds the hand-off URL (`checkout.php:41`).
- TN owns ticket locking, payment, order creation, emails to the buyer and refunds. SeatOutlet never sees card data.
- Post-purchase TN redirects to `/order-confirmation?oid=&total=…`. This is configured per website config at TN (Unverified: `order-confirmation.php:8`). An unsigned return never fires a GA4 `purchase` (`order-confirmation.php:14-18`).
- A self-hosted checkout would need TN's Mercury API, which returns 403 on the current subscription (Unverified: `CONTRIBUTING.md`).

### 2.5 TN order webhook (inbound)

- `POST /ajax/tn-order-webhook.php`, JSON `{"order_id","event_id","total","currency"}`, header `X-Signature` = hex HMAC-SHA256 of the raw body with `TN_WEBHOOK_SECRET` (`ajax/tn-order-webhook.php:1-5`).
- Responses: 405 for a non-POST, 401 for a bad or missing signature (also when no secret is set), 422 without an order id, 503 when the database write fails, 200 `ok` otherwise. A repeated delivery is stored once and still answers 200 (`:8-24`).
- **The payload format is SeatOutlet's own.** Whether TicketNetwork can send it, and whether it is configured: Unverified (`docs/launch-checklist.md`). Details: [api-reference.md](api-reference.md).

### 2.6 Brevo (SMTP and Contacts)

- SMTP relay `smtp-relay.brevo.com:587` through PHPMailer (vendored `phpmailer/`, wrapper `inc/so-mailer.php`). Host and port are overridable for lead mail (`inc/lead-mail.php:42-47`). The contact form and admin mailer use the fixed host (`inc/contact.php:108`, `admin/includes/mailer.php:23`).
- **Data sent:** recipient email, name, message bodies. Alert mails include event links and unsubscribe links.
- **On failure:** without `SMTP_USER`/`SMTP_PASS`, lead mail is skipped with an error-log line (`inc/lead-mail.php:36`). The contact form mailer throws (`inc/contact.php:104`), but the message is stored in `contact_messages` before any mail is attempted and the visitor still gets success (Verified: `inc/contact.php:263-287`). Alert crons mark an interest as notified only after the server accepted the mail (`cron/send-alerts.php` header).
- **Contacts API:** `POST https://api.brevo.com/v3/contacts` with header `api-key`. This silently does nothing when `BREVO_API_KEY` is unset (`inc/leads-core.php:286-309`). Docs: https://developers.brevo.com/reference/create-contact.

### 2.7 Sentry

- PHP SDK initialised in the bootstrap when `SENTRY_DSN` is set, with `traces_sample_rate` 0.2 (`functions.php:44-50`). Environment `production` when `BASE_URL` is live, else `sandbox` (`inc/constants.php:78`).
- Receives uncaught errors, TN breaker messages, cron failures (`inc/cron-report.php`), `check-tn-health` warnings (fingerprint `tn-health-check`), and `check-php-version` errors (fingerprint `php-security-update`).
- Test delivery: `php tools/sentry-test.php`. Alert routing and recipients are in the Sentry project: Unverified.

### 2.8 Google Tag Manager / GA4, consent, AdSense

- GTM is injected by the consent script in the head (`inc/consent.php:14-32`). Google Consent Mode defaults to denied when the visitor declines or sends Global Privacy Control. The choice is stored in the `so_consent` cookie. `GTM_ID` defaults to the production container only on the live site (`inc/constants.php:70-74`).
- The dataLayer receives ecommerce events (`view_item`, `select_item`, `begin_checkout`, `purchase` only for verified orders) and `web_vitals`. Details: [seo-content-and-analytics.md](seo-content-and-analytics.md).
- AdSense loads `pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=…` only when `ADSENSE_CLIENT` is set (`inc/adsense.php:27,82`). Slot ids come from `ADSENSE_SLOT_*`. Whether AdSense is live: Unverified (`docs/adsense-readiness.md`).

### 2.9 Google Maps Places and reCAPTCHA

- `GAPI_KEY` is printed into the page to load the Maps JS Places library (`footer.php:270`). It is therefore public by design and must be restricted by HTTP referrer in Google Cloud (restriction status: Unverified).
- reCAPTCHA v3 tokens are verified server-side at `https://www.google.com/recaptcha/api/siteverify` (`inc/leads-core.php:66`, `inc/contact.php:81`). A failed check answers `recaptcha` (HTTP 403) for sign-ups (`inc/leads-core.php:164-165,265`).

### 2.10 Cloudflare R2 image storage

- S3 client with endpoint `https://<AWS_ACCOUNT_ID>.r2.cloudflarestorage.com`, region `auto` (`functions.php:52-77`). Bucket `AWS_BUCKET_NAME`. Public URL `AWS_CDN_URL` (default `https://cdn-beta.seatoutlet.com/`).
- Object existence checks are cached (`s3ObjectExists()`, `functions.php:1445`).
- **On failure:** pages fall back to category images (`inc/images.php:100-102`). Storage errors are retried after 90 minutes (`CONTRIBUTING.md`).

### 2.11 Image sources

| Entity type | Source chain (code) | Notes |
|---|---|---|
| artist | wikidata | Includes Commons files; only CC0/CC BY/CC BY-SA/PD accepted, credit stored |
| team | thesportsdb → wikidata | `THESPORTSDB_KEY`, public key `3` by default (`inc/constants.php:49`) |
| venue | wikidata → thesportsdb_venue | |
| festival | wikidata → openverse | `api.openverse.org`, licences `cc0,by,by-sa` |
| city | pixabay → unsplash → wikidata → pexels | Pixabay/Unsplash only with their keys; Unsplash must be hotlinked with credit |

Source: `inc/images.php:63-69` (Verified). `CONTRIBUTING.md` lists cities as "Wikidata → Pexels" only, which is out of date. HTTP timeout 6 s, max download 15 MB (`inc/images.php:60-61`). Lookups never run inside a card or AJAX request. They run in `cron/resolve-images.php` or the web worker. User-Agent `SeatOutletBot/1.0 (+HOME_URL/contact)` (Unverified: `CONTRIBUTING.md`).

### 2.12 Wikipedia biographies

`soBioQueueFetch()` (`functions.php:1519`) calls the Wikipedia extracts API (`functions.php:1539`) after the response is sent. It runs at most once per performer per 6 h, with a 4 s limit (Unverified: `docs/resource-use.md`). Results are stored as bios (see [database-and-data-flows.md](database-and-data-flows.md)).

### 2.13 MaxMind GeoLite2, ip-api, US Census

- `cron/geoip-update.php` downloads GeoLite2-City from `download.maxmind.com` with `MAXMIND_ACCOUNT_ID`/`MAXMIND_LICENSE_KEY`. The file sits outside the web root (`GEOIP_DB_PATH`, `inc/constants.php:58`). Lookups are local via `maxmind-db/reader`. With no file, lookups return null and no location is pre-selected. The EULA requires the attribution in `footer.php`.
- `GEOIP_FALLBACK_IPAPI=1` enables `http://ip-api.com/json/<ip>` over plain HTTP (`inc/geoip.php:105`). This sends visitor IP addresses to a third party unencrypted. It is off by default.
- `inc/counties.php:28` calls `geocoding.geo.census.gov` (no key), one lookup per second. Results go into `city_counties` (migration 0044).

### 2.14 IndexNow

`cron/indexnow.php` sends up to 500 new event URLs per run to `https://api.indexnow.org/IndexNow` (`:52`). It needs `SO_INDEXNOW_KEY`, writes `<docroot>/<key>.txt` on the first run, and runs only on the indexable host. State is kept in `cache/indexnow-seen.json` (`:27`). Google does not use IndexNow; it relies on sitemaps.

---

## 3. Scheduled jobs (server cron)

All `cron/*.php` and `db/migrate.php` include `inc/cli-guard.php` (command line only; web requests answer 403 unless `CRON_TOKEN` is set, per `docs/pull-deploy.md`). `soCronWatch()` (`inc/cron-report.php`) logs `cron <name> FAILED: …` to the PHP error log and stderr, sends it to Sentry, and exits 1 on an uncaught exception or fatal error.

| Script | Documented schedule | What it does | Retry / limits | Failure visibility | `soCronWatch` |
|---|---|---|---|---|---|
| `deploy/pull-deploy.sh` | every 2 min | fetch `main` (or `DEPLOY_BRANCH`), copy to web root, dump DB if a migration is pending, migrate, write `.deployed-commit` | `git fetch` retried 3 times; lock file; `DEPLOY_REF` rollback | `~/deploy/deploy.log`, `.deploy-error`, `/ajax/health.php` `commit`/`deployError` | n/a (shell) |
| `cron/warm-listings.php` | every 5 min | keeps hub, category and city feeds warm (cache TTL 10 min) | yields when server busy | error log, Sentry | yes |
| `cron/warm-event-details.php` | every 15 min | refreshes up to 40 event details (docs say 15) | skipped while breaker open; cursor advances | error log, Sentry | yes |
| `cron/warm-snapshots.php` | every 30 min | visits sitemap URLs over HTTP (400/run, 1/s) to store page snapshots | stops when API fails or server busy; `--status` | error log, Sentry | yes |
| `cron/check-tn-health.php` | every 15 min | no-data rate and 3 listing pages | exits 1 on failure | Sentry warning `tn-health-check`, stdout | no (own Sentry call) |
| `cron/home-events.php`, `home-top-performers.php`, `home-venues.php`, `home-categories.php` | hourly | homepage feeds; never overwrite a good cache with empty | next run | error log, Sentry | yes |
| `cron/tn-bulk-import.php` | hourly (`auto`) | full refresh daily 07:00–10:59 UTC, otherwise incremental | resumes after throttle; deletes only after a complete run with over half the previous count | stderr/exit 1 only | **no** |
| `cron/resolve-images.php` | every 10–15 min | pre-warms and works the image queue (batch 60) | misses retried after 7 days, errors after 90 min | error log, Sentry | yes |
| `cron/build-sitemaps.php` | every 6 h (optional; web hook also builds) | sitemap crawl and files | resumes from `cache/sitemap_state.json` | error log, Sentry | yes |
| `cron/resolve-counties.php` | every 30 min | 150 cities/run via Census | next run | error log, Sentry | yes |
| `cron/indexnow.php` | every 30 min | new event URLs to IndexNow | next run | error log, Sentry | yes |
| `cron/send-price-alerts.php` | every 2–4 h | price-drop mails (≥10% drop, 60/run) | marked only after SMTP accepts | error log, Sentry | yes |
| `cron/send-alerts.php` | daily (e.g. 14:00) | performer alert mails (40/run, 1 per performer per 7 days) | as above | error log, Sentry | yes |
| `cron/build-search-vocab.php` | daily | `cache/search_vocab.json` for typo tolerance | file valid 14 days | error log, Sentry | yes |
| `cron/backup-db.php` | nightly, and before migrations | gzip `mysqldump`, verify, keep `SO_BACKUP_KEEP_DAYS` (14), optional S3 copy | exits 1 on failure | stderr only; `deploy/.backup-last.log` when run by deploy | **no** |
| `cron/check-php-version.php` | daily | PHP security floor (`inc/php-security.php`) | exits 1 | Sentry error `php-security-update` | no (own Sentry call) |
| `cron/geoip-update.php` | weekly | GeoLite2 download | next run | error log, Sentry | yes |
| `cron/prune-vitals.php` | weekly | delete `web_vitals` older than 90 days | – | error log, Sentry | yes |

Gaps (Verified by grep): `cron/tn-bulk-import.php` and `cron/backup-db.php` do not call `soCronWatch()`. Their failures reach only stderr, the exit code and, for the backup run by deploy, `deploy/.backup-last.log`. A failed nightly backup is invisible unless the cron mailer is configured.

**Do not run alert crons on both installs.** Beta and live share one database, so scheduling `send-alerts`/`send-price-alerts` on both sends every alert twice (Unverified: `docs/production-safeguards.md` checklist item 4).

## 4. GitHub Actions

| Workflow | Trigger | What it does | Permissions |
|---|---|---|---|
| `ci.yml` | PRs to `main`; pushes to non-main branches | lint, static checks, composer audit, migrations twice plus seed on MySQL, tests, asset and critical-CSS checks | `contents: read` |
| `watchdog.yml` | cron `7,22,37,52 * * * *` (every 15 min) + manual | `tools/live-watchdog.mjs` GETs the live site: noindex, beta URLs, no events, "Invalid event.", robots, health, deploy marker | `contents: read` |
| `lighthouse.yml` | cron `0 6 * * 1` (Mondays 06:00 UTC) + manual | Lighthouse on every sitemap URL except events; commits `data/lighthouse-scores.json` | `contents: write` |
| `promote.yml` | manual | moves a `production` branch to a green commit (promotion or rollback) | `contents: write`, `checks: read` |
| `tn-check.yml` | manual; pushes to non-main branches | OAuth plus read-only sandbox catalog calls with repo secrets `CONSUMER_KEY`/`CONSUMER_SECRET` | `contents: read` |

Live-site check: because the live site now answers automated clients with a Cloudflare challenge (observed 2026-12-01), the watchdog and Lighthouse runs from GitHub runners are likely to fail or measure the challenge page (Inferred; run history not checked).

`promote.yml` assumes live deploys a `production` branch, but `docs/production-safeguards.md` (24 Nov 2026) says live deploys `main` directly. See [open-questions.md](open-questions.md).

## 5. Web-triggered background work

These run as PHP shutdown functions after the response has been sent (`fastcgi_finish_request`). With the PHP built-in server they do nothing. They are registered in `functions.php:6982-6985` after the crawl guard (`:6981`), so a refused crawler never triggers them.

| Function | Trigger and cadence | Work | Off switch | Coordination with cron |
|---|---|---|---|---|
| `tnScheduleRefresh()` (`functions.php:549`) | a cache entry is stale but inside grace | one live TN call per stale key | none; token from the upper half of the budget, skipped when none | per-key lock |
| `soTopPerformersMaybeRun()` (`inc/top-performers.php:53`) | any public request, at most every 6 h (`:59`) | refresh home Top performers | yields when busy | same data as `cron/home-top-performers.php` |
| `soAutoMigrateMaybeRun()` (`inc/auto-migrate.php:36`) | public request on a non-indexable host, or `SO_AUTO_MIGRATE=1` | apply pending migrations | `SO_AUTO_MIGRATE=0`; on an indexable host refuses without a dump under 36 h old (`:25`) | – |
| `soSitemapMaybeRun()` (`inc/sitemap-build.php:413`) | public request, at most once a minute while a rebuild is due (6 h live, 24 h beta) | a time-boxed sitemap crawl step | `SITEMAP_WEB_WORKER=0` | stands down after the cron ran (heartbeat) |
| `imageWorkerMaybeRun()` (`inc/images.php:1046`) | public GET request, at most every 60 s, only with queued work | batch of 15, up to 40 s | `IMAGE_WEB_WORKER=0` | stands down 30 min after the cron ran (`:1053`) |
| `soBioQueueFetch()` (`functions.php:1519`) | performer page without a stored bio | one Wikipedia call | – | – |
| entity facts (`inc/entity-facts.php:68`) | entity pages | facts lookup, cached 30 days | – | – |
| lead side effects (`inc/leads-core.php:273`) | a sign-up | Brevo copy and mails after the JSON answer | – | – |

All page warmers and workers skip their turn when `soServerBusy()` reports a load above `SO_BG_MAX_LOAD` (`inc/server-load.php`; Unverified detail from `docs/resource-use.md`).

## 6. Where to check job and integration health

| Check | How | Access needed |
|---|---|---|
| Deployed commit, deploy errors | `GET /ajax/health.php` (public: `ok`, `time`, `commit`) | none (but see Cloudflare challenge) |
| Migrations, TN budget, breaker, no-data rates, bulk import, image queue | `/ajax/health.php` with header `X-Health-Token` | `HEALTH_TOKEN` |
| Cron failures | `grep 'cron .* FAILED' <php error log>`; Sentry | server shell, Sentry |
| Deploy log | `~/deploy/deploy.log`, `.deploy-error`, `deploy/.backup-last.log` | server shell |
| Snapshot coverage | `php cron/warm-snapshots.php --status` | server shell |
| Sitemap progress | `php cron/build-sitemaps.php --status` | server shell |
| Alert dry run | `php cron/send-alerts.php --dry-run`, `php cron/send-price-alerts.php --dry-run` | server shell |
| Backup file | `php cron/backup-db.php --verify=<file>` | server shell |
| Environment | `php tools/check-env.php --production` | server shell |
| Live site as a visitor | GitHub Actions "Production watchdog" run history | GitHub |
| Actual schedules | `crontab -l` for each site user | server shell (not available in this audit) |
| Mail delivery, bounces | Brevo dashboard | Brevo account |
| Checkout, orders, webhook config | TicketNetwork broker portal / support | TN account |

Operational runbooks: [setup-deployment-and-operations.md](setup-deployment-and-operations.md), [`../reliability.md`](../reliability.md), [`../resource-use.md`](../resource-use.md).
