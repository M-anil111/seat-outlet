# Setup, deployment and operations

Audit date: 2026-12-01 · Repository: M-anil111/seat-outlet · Commit: 64861df29d29b4d0e1871011794c129ea629614e

Legend: **Verified** means read in code or config at this commit. **Inferred** means concluded from code or docs but not observed running. **Unverified** means stated in existing docs or expected, with no evidence available to this audit.

> **Production access during this audit.** On 2026-12-01, `https://seatoutlet.com/`, `/robots.txt`, `/sitemaps/sitemap.xml` and `/ajax/health.php` answered with a Cloudflare managed challenge (`HTTP 403`, `cf-mitigated: challenge`, `server: cloudflare`). A headless Chromium also got "Just a moment...". `beta.seatoutlet.com` could not be reached from the audit environment. Statements in this file about what the servers do are therefore **Unverified** unless marked otherwise. The challenge also conflicts with `docs/production-safeguards.md:11`, which says the apex record is "DNS only" (see [open-questions.md](open-questions.md)).

Related: [architecture.md](architecture.md) · [integrations-and-jobs.md](integrations-and-jobs.md) · [security-and-access.md](security-and-access.md) · existing runbooks [../pull-deploy.md](../pull-deploy.md), [../production-safeguards.md](../production-safeguards.md), [../reliability.md](../reliability.md), [../beta-runbook.md](../beta-runbook.md), [../server-rewrites.md](../server-rewrites.md).

---

## 1. Prerequisites

| Need | Version / detail | Source | Status |
|---|---|---|---|
| PHP | `>=8.1` (Composer platform pinned to 8.1.0). CI runs 8.3. | `composer.json:6`, `composer.json:15-17`, `.github/workflows/ci.yml:25` | Verified |
| PHP extensions | `mysqli`, `curl`, `mbstring`, `gd` (with WebP, for image tools), `zlib`. CI also installs `json`. | `README.md:9`, `ci.yml:26` | Verified |
| Database | MariaDB or MySQL. CI tests both MySQL 8.0 and MariaDB 10.11. Production runs MariaDB. | `ci.yml:178-187` | Verified (CI). Production engine version Unverified |
| Composer | Only for `composer validate`, `audit` and dependency changes. `vendor/` is committed. | `CLAUDE.md`, `composer.json:3`, `tools/test-vendor-lock.php` | Verified |
| Node.js + `npx` | For `tools/build-assets.sh` (minified CSS/JS, PurgeCSS) and the `.mjs` browser tests. CI uses Node 22. | `CONTRIBUTING.md:325-328`, `ci.yml:389-392` | Verified |
| Playwright + Chromium | For `tools/test-*.mjs`. CI installs `playwright@1.56.1`. | `ci.yml:397-400` | Verified |
| Python 3 + `fonttools`, `brotli` | Only to rebuild the icon subset (`tools/build-icons.py`). | `CONTRIBUTING.md:362-363` | Verified |
| MaxMind account | Optional. Visitor geolocation database (`cron/geoip-update.php`). | `CONTRIBUTING.md:277-288` | Verified |

## 2. Local setup

These are the documented steps (`README.md:11-15`, `CONTRIBUTING.md:5-14`). **Verified** as documented. This audit ran only `php tools/check-env.php`.

1. Create an empty database and a user for it.
2. Copy the settings template and fill it in. The file is git-ignored and is the only place settings are read from. `db/config.php:15` loads it. Nothing reads a `.env` file.
   ```bash
   cp deploy/env.local.php.example inc/env.local.php
   ```
   At minimum set `DB_*`, `HOME_URL` (for example `http://127.0.0.1:8000`), `CONSUMER_KEY`, `CONSUMER_SECRET`, `GAPI_KEY`, `AWS_ACCESS_KEY`, `AWS_SECRET_KEY` and `RECAPTCHA_SECRET_KEY` (`README.md:12`). Use TicketNetwork **sandbox** credentials, never live ones (`README.md:17`).
3. Check the settings. The script prints set or not set, never a value:
   ```bash
   php tools/check-env.php
   ```
4. Create the schema. This is safe to re-run:
   ```bash
   php db/migrate.php
   ```
5. Start the site:
   ```bash
   php -S 127.0.0.1:8000 -t .
   ```

**Clean URLs locally.** In production, nginx rewrites `/artist/<slug>`, `/event/<slug>`, `/venue/<slug>` and similar paths (`deploy/nginx/seatoutlet.com.vhost:122-129`), and it maps extensionless paths to `<path>.php` (`vhost:187-191`). The built-in PHP server needs a router script for these. No router is committed. CI writes one inline for its browser job (`ci.yml:403-414`), and that is the reference implementation. It handles only `/` and `/<name>` → `<name>.php`, not the slug rewrites. **Verified.**

Audit run (local, no `inc/env.local.php`): `php tools/check-env.php` → `FAIL: 8 BETA: 7 WARN: 13 INFO: 5 OK: 6 – Not ready for production`. This is expected for an empty environment. It confirms the tool runs offline and prints no values.

## 3. Environment variables (names only)

Every value goes in `inc/env.local.php` as `putenv('NAME=value');` lines (`deploy/env.local.php.example`). This table was built by searching every `getenv('…')` outside `vendor/`, `phpmailer/` and `tools/`, plus `db/config.php`. Defaults are as coded. Where a default is an internal identifier, it is described rather than copied.

**Required secrets.** If any is missing, every page answers 503, and the reason goes to the error log (`inc/constants.php:83-126`). **Verified.**

| Name | Purpose | Secret |
|---|---|---|
| `CONSUMER_KEY`, `CONSUMER_SECRET` | TicketNetwork API OAuth client. `CONSUMER_SECRET` also salts IP hashes (`inc/request-guard.php:59-61`). | Yes |
| `GAPI_KEY` | Google APIs key | Yes |
| `AWS_ACCESS_KEY`, `AWS_SECRET_KEY` | S3-compatible (Cloudflare R2) image storage, and the optional S3 backup copy (`cron/backup-db.php:82`) | Yes |
| `RECAPTCHA_SECRET_KEY` | reCAPTCHA v3 server verification | Yes |
| `DB_PASS` | Database password. If empty, the site answers 503 (`db/config.php:57-59`). | Yes |

**Database** (`db/config.php:53-57`): `DB_HOST` (default `127.0.0.1`), `DB_PORT` (3306), `DB_NAME` (beta database name), `DB_USER` (beta user).

**Site identity and TicketNetwork environment** (`inc/constants.php`):

| Name | Default if unset | Purpose | Line |
|---|---|---|---|
| `HOME_URL` | `https://beta.seatoutlet.com` | Absolute links, canonical, email links. A beta, staging or localhost value makes the site noindex. | :23 |
| `SO_PUBLIC_ORIGIN` | `https://seatoutlet.com` | Host used in canonical and `og:url` | :26 |
| `HOME_PATH` | beta web root path | Absolute path of the web root. GeoIP default location. | :27 |
| `SITE_INDEXABLE` | derived from `HOME_URL` | Explicit 1/0 for indexing | :35-38 |
| `BASE_URL` | `https://sandbox.tn-apis.com` | TicketNetwork API host. The live host is `https://www.tn-apis.com` (`env.local.php.example:17`). | :15 |
| `WEBSITE_CONFIG_ID` | 12498 (sandbox) or `WEBSITE_CONFIG_ID_LIVE` when `BASE_URL` is live | Seatics seat map / checkout config | :20 |
| `WEBSITE_CONFIG_ID_LIVE` | 27773 | Live website config | :16 |
| `BROKER_ID`, `SITE_ID` | 9250, 30 | TicketNetwork identifiers | :21-22 |
| `TN_CHECKOUT_URL` | `https://checkout.seatoutlet.com` | Hosted white-label checkout host | :65 |
| `SO_ALLOW_MIXED_ENV` | unset | Allows live API with a beta `HOME_URL`. Otherwise that combination answers 503. | :129-131 |
| `SITE_TIMEZONE` | `America/Los_Angeles` | PHP timezone for "today" in listings | :13 |
| `GTM_ID` | the live container only when the API and `HOME_URL` are both live; otherwise none. `off` disables. | Google Tag Manager | :70-75 |
| `SENTRY_DSN`, `SENTRY_ENVIRONMENT` | empty (Sentry off); environment `production`/`sandbox` from `BASE_URL` | Error monitoring | :77-78 |
| `RECAPTCHA_SITE_KEY` | a committed public site key | reCAPTCHA browser key (public by design) | :40 |
| `AWS_ACCOUNT_ID`, `AWS_BUCKET_NAME`, `AWS_CDN_URL` | committed defaults; CDN `https://cdn-beta.seatoutlet.com/` | R2 account, bucket, public image host | :28-30 |
| `GKGSAPI_KEY`, `THESPORTSDB_KEY`, `PEXELS_API_KEY` | empty / public key `3` / empty | Image sources | :49-52 |
| `GEOIP_DB_PATH` | `geoip/GeoLite2-City.mmdb` beside the web root | MaxMind DB file | :58 |

**TicketNetwork call budget, token and bulk catalog:**

| Name | Purpose | Source |
|---|---|---|
| `TN_CALLS_PER_SECOND` | Shared live-call budget (default 0.75/s; 0 = off) | `inc/tn-budget.php:180` |
| `TN_BUDGET_DIR`, `TN_TOKEN_DIR` | Folder shared by beta and live for the budget and the OAuth token | `inc/tn-budget.php:227`, `functions.php:150` |
| `TN_DEVICE_ID` | Device id sent to TicketNetwork | `inc/tn-budget.php:406` |
| `TN_PROFILE` | Path of a per-request profiling log (debug) | `functions.php:311` |
| `TN_BULK_ENABLED`, `TN_BULK_PER_PAGE`, `TN_BULK_READ` | Bulk catalog import (owner approval required) and its read side | `inc/tn-bulk.php:40,46`, `inc/tn-bulk-read.php:21` |
| `TN_STALE_*`, `TN_LISTING_COPY_TTL` | These are **code constants, not env vars**. See [../reliability.md](../reliability.md). | `functions.php`, `inc/tn-listing-copy.php` |
| `TN_WEBHOOK_SECRET` | HMAC key for the order webhook | `ajax/tn-order-webhook.php:11` |
| `TN_RETURN_SECRET` | HMAC key for signed checkout return links | `order-confirmation.php:58` |

**Email and leads:** `SMTP_HOST` (default `smtp-relay.brevo.com`, `inc/lead-mail.php:42`), `SMTP_PORT` (587, `:47`), `SMTP_USER`, `SMTP_PASS` (`admin/includes/mailer.php:12-13`), `SO_MAIL_FROM` (`inc/lead-mail.php:65`), `SO_MAIL_ADDRESS` (postal footer, `:70`), `SO_LEAD_NOTIFY_TO` (`:163`), `SO_MAIL_DUMP` (dev: write mails to a folder, `:20`), `SO_ALLOW_BETA_MAIL` (`:29`), `BREVO_API_KEY`, `BREVO_LIST_ID`, `BREVO_ATTR_FIRST`, `BREVO_ATTR_LAST` (`inc/leads-core.php:292-315`), `CONTACT_TO`, `CONTACT_TO_PARTNERSHIP` (`inc/contact.php:120-121`), `SO_RECAPTCHA_SKIP` (test only, `inc/leads-core.php:61`).

**Operations and safety:**

| Name | Purpose | Source |
|---|---|---|
| `HEALTH_TOKEN` | Unlocks detailed `/ajax/health.php` (header `X-Health-Token`) | `ajax/health.php:124` |
| `CRON_TOKEN` | Lets cron and tool scripts run over HTTP with `?token=` (discouraged) | `inc/cli-guard.php:20` |
| `SO_AUTO_MIGRATE` | Request-time migrations (on by default only on non-indexable hosts) | `inc/auto-migrate.php:15` |
| `SO_BACKUP_DIR`, `SO_BACKUP_KEEP_DAYS` (14), `SO_BACKUP_S3` | Nightly dump location, retention, optional S3 copy | `cron/backup-db.php:49-51` |
| `SO_SLUG_MIN_ROWS` | Minimum stored slugs before an unknown URL may 404 (default 200; -1 off) | `inc/slugs.php:70` |
| `SO_RL_PER_MIN`, `SO_BOT_ALLOW`, `SO_REFUSE_CRAWLERS`, `SO_TRUSTED_PROXIES` | Crawl guard, crawler refusal (beta only), trusted proxy ranges | `inc/crawl-guard.php:22,121,139`, `inc/request-guard.php:20` |
| `SO_BG_MAX_LOAD`, `SO_SLOW_LOG_MS` | Background-work load ceiling; slow-request log threshold (5000 ms) | `inc/server-load.php:26,84` |
| `HTML_EDGE_CACHE_SECONDS` | Page cache lifetime (120; 0 = no cache headers) | `functions.php:3017` |
| `CSP_ENFORCE` | `1` switches the CSP from report-only to enforced | `functions.php:3003` |
| `ADMIN_REGISTRATION_OPEN` | `1` allows the one-time first-admin registration | `admin/includes/auth.php:173` |
| `IMAGE_WEB_WORKER`, `SITEMAP_WEB_WORKER` | `0` disables the web-triggered image and sitemap workers | `ajax/health.php:115`, `inc/sitemap-build.php:414` |
| `KEYWORD_H1`, `SO_CSS_SPLIT`, `SO_CRITICAL`, `SO_PROMOS_OFF`, `SO_PRECHECKOUT` | Feature switches (H1 strip, CSS split, critical CSS, promos, `review` pre-checkout step) | `header.php:339`, `inc/css-groups.php:106,122`, `inc/page-spec.php:29`, `event.php:188` |
| `SO_BIO_FETCH_CLI`, `SO_FACTS_CLI` | Allow outbound bio and facts lookups from CLI | `functions.php:1525`, `inc/entity-facts.php:62` |
| `SO_INDEXNOW_KEY` | IndexNow key | `cron/indexnow.php:20` |
| `ADSENSE_CLIENT`, `ADSENSE_SLOT_*`, `ADSENSE_PLACEHOLDER` | AdSense | `inc/adsense.php:27-65` |
| `MAXMIND_ACCOUNT_ID`, `MAXMIND_LICENSE_KEY`, `GEOIP_FALLBACK_IPAPI` | GeoIP download and an optional third-party fallback | `cron/geoip-update.php:17-18`, `inc/geoip.php:97` |
| `PIXABAY_API_KEY`, `UNSPLASH_ACCESS_KEY` | City photo sources | `inc/images.php:792,833` |
| `VP_MODE`, `CSS_SPLIT_DEBUG`, `CSS_SPLIT_GROUP` | Development switches (appear only in grep results; purpose not traced) | Unverified |

Variables listed in `.env.example` but **not read by the PHP**: `FTP_HOST`, `FTP_USERNAME`, `FTP_PASSWORD` (the SFTP deploy retired on 18 Nov 2026, `CONTRIBUTING.md:85-91`). **Verified.**

`.env.example` is incomplete. It does not list `TN_WEBHOOK_SECRET`, `TN_RETURN_SECRET`, `TN_TOKEN_DIR`, `TN_BUDGET_DIR`, `SO_BACKUP_*` and many others in the table above. Use this table or `deploy/env.local.php.example`. **Verified.**

## 4. Tests and static checks

Commands are from `README.md:21-25` and `CONTRIBUTING.md:21-33`. **Verified** as documented. Not run in this audit.

```bash
for t in tools/test-*.php; do php "$t" || echo "FAILED: $t"; done
```
```bash
php tools/check-arg-counts.php . && php tools/check-undefined-functions.php .
```
```bash
composer validate --no-check-publish --no-check-all
```
```bash
composer audit
```
```bash
find . -name '*.php' -not -path './vendor/*' -not -path './phpmailer/*' -print0 | xargs -0 -n1 php -l
```

- 101 `tools/test-*.php` files and 7 `tools/test-*.mjs` files exist. Many PHP tests need the database (`DB_*` set). CI runs 101 `php tools/test-…` invocations, and CI is the reference list (`README.md:27`).
- Browser tests (`tools/test-*.mjs`) need a running site and Playwright (`README.md:27`). Asset and icon checks: `tools/build-assets.sh --check`, `python3 tools/build-icons.py --check` (`ci.yml`).
- Required before a PR per `CLAUDE.md`: `php tools/check-env.php`, the test loop, the two static checks, `composer audit`.

## 5. Continuous integration (`.github/workflows/ci.yml`)

**Trigger:** every pull request to `main` and every push to a branch other than `main` (`ci.yml:10-14`). **Permissions:** `contents: read` (`ci.yml:7-8`). All actions are pinned to commit SHAs, and `tools/test-actions-pinned.php` enforces this. **Verified.**

| Job (check name) | Runner | What it does |
|---|---|---|
| **Lint + static analysis** (`lint-and-static-checks`) | ubuntu-latest, PHP 8.3 | `php -l` on every PHP file; `check-arg-counts`; `check-undefined-functions`; SEO title rules; about 60 offline `tools/test-*.php` checks (titles, deploy marker, CSP nonce, pen-test/QA retests, TN budget, bulk importer, listing copies, sitemap, slugs, docs-vs-code constants, PHP security table, crawl guard...); a duplicate-function scan; icon subset check; `tools/build-assets.sh --check`; `composer validate` + `composer install --dry-run`; `composer audit` (`ci.yml:17-171`) |
| **Database migrations apply cleanly** (MySQL 8.0) and **Database migrations apply cleanly (MariaDB 10.11)** (`migrations` matrix) | ubuntu-latest + DB service | `php db/migrate.php` twice (idempotency), then about 40 database-backed tests (slugs, image prefetch, `soDbRetry`, verified orders, leads, bulk read, event redirects, DB error mode, health public view, page cache rules...), then the `page_rules_sample` seed twice (`ci.yml:173-317`) |
| **CSP in a real browser** (`csp-browser`) | ubuntu-24.04 (pinned) + MariaDB | Migrates, installs Playwright 1.56.1 + Chromium, starts `php -S` with a router, runs `test-csp-browser.mjs`, `test-home-feed-cls.mjs`, `test-css-atomic.mjs`, `test-event-widget.mjs`, `test-load-more-click.mjs`, `test-live-watchdog.mjs`. Uses placeholder credentials only (`ci.yml:319-432`). |

**Required checks.** `CONTRIBUTING.md:47` names "Lint + static analysis" and "Database migrations apply cleanly" as required. `promote.yml:55-56` also requires at least two green check runs. The actual branch protection settings were not readable from the repository. **Unverified.**

### Other workflows

| Workflow | Trigger | What it does | Secrets / permissions |
|---|---|---|---|
| `watchdog.yml` "Production watchdog" | cron `7,22,37,52 * * * *` (every 15 min) + manual | `node tools/live-watchdog.mjs https://seatoutlet.com`: read-only GETs checking indexability, host, events, "Invalid event.", robots, health, deploy marker. A failure emails the person who last edited the schedule. | none; `contents: read` |
| `lighthouse.yml` "Lighthouse scores" | Monday 06:00 UTC + manual | Runs Lighthouse 12.8.2 against every sitemap URL except `/event/...` and commits `data/lighthouse-scores.json` (read by `admin/lighthouse-scores.php`) | `contents: write`; repo variable `LIGHTHOUSE_SITE_URL` (`CONTRIBUTING.md:132`) |
| `tn-check.yml` "TicketNetwork check" | manual, or a push changing that file | Requests a TicketNetwork OAuth token and makes sandbox catalog calls; prints only status codes and counts | `CONSUMER_KEY`, `CONSUMER_SECRET` |
| `promote.yml` "Promote to production" | manual (`ref` input) | Verifies CI is green on the commit, then **force-pushes it to the `production` branch** | `contents: write`, `checks: read` |

> **Conflict:** `promote.yml:3-4` says live deploys the `production` branch. `docs/production-safeguards.md:50` (24 Nov 2026, owner decision) says live deploys `main` with `DEPLOY_BRANCH=main`. In that setup, promote has no effect on what goes live. The server's `pull-deploy.conf` decides which is true, and this audit could not read it. **Unverified.** See [open-questions.md](open-questions.md).

> With the Cloudflare challenge seen on 2026-12-01, the watchdog's anonymous GETs probably fail. Check the Actions tab for red runs. **Inferred.**

## 6. Release flow

1. Branch, then pull request to `main` (`CLAUDE.md` working rules). CI must be green. The review bots' P0/P1 findings must be resolved (`CONTRIBUTING.md:45-47`).
2. Squash merge. `CONTRIBUTING.md:45` records a standing owner instruction to merge once CI is green. `CLAUDE.md` says the owner says "merge". These two rules differ, so follow the stricter one (owner says merge).
3. Within about 2 minutes, `deploy/pull-deploy.sh` on the server picks up `main` for beta and, per `docs/production-safeguards.md:50`, for live (**Unverified**).
4. Check beta and live (`CONTRIBUTING.md:49`), as in §8.

There is no CI gate in front of the deploy. Protection relies on `main` branch protection (`CONTRIBUTING.md:85-89`). **Verified** (docs).

## 7. How `deploy/pull-deploy.sh` works

All of this is **Verified** from the script.

| Step | Lines |
|---|---|
| Reads `pull-deploy.conf` next to the script (only `DEPLOY_*` keys; environment variables win) | 38-44 |
| Defaults: `DEPLOY_REPO` (GitHub SSH URL), `DEPLOY_BRANCH=main`, `DEPLOY_WEBROOT`, `DEPLOY_WORKDIR`, `DEPLOY_MIGRATE=1`, `DEPLOY_PHP=php` | 46-51 |
| Refuses (exit 2) when the checkout is the web root or inside it, or the reverse | 57-61 |
| `DEPLOY_SSH_KEY`: fixed key, `BatchMode`, 20 s connect timeout, `accept-new` host key | 64-66 |
| `flock` lock in `<state dir>/.lock`; an overlapping run logs "another deploy is running" and exits 0 | 69-70 |
| Clones on the first run; `git fetch` retried at 0/5/15 s; after 3 failures it logs ERROR and exits 1 | 72-86 |
| `DEPLOY_REF` deploys a chosen commit (rollback) | 87-92 |
| No-op when the target equals `.deployed-commit` | 93-97 |
| `DEPLOY_EXPECT_HOME_URL` guard: refuses unless the web root's `inc/env.local.php` sets that `HOME_URL` (live only) | 99-111 |
| Logs `rollback if this release misbehaves: DEPLOY_REF=<old> <script>` | 113-114 |
| Computes files deleted in git since the marker and since the checkout HEAD, then `git reset --hard` | 117-126 |
| **Self-update:** replaces the cron copy of the script when the checkout's version differs (takes effect next run) | 130-138 |
| Copies code with `tar` (no rsync), excluding `.git`, `cache/`, `inc/env.local.php`, `deploy/`, `.github/`, `docs/`, `*.md` root docs, `composer.*`, `.env.example` | 141-143 |
| Removes files deleted in git (never `cache/`, `inc/env.local.php`, absolute or `..` paths) | 146-151 |
| Removes files listed in `deploy/retired-files.txt` unless the commit ships them | 155-162 |
| Seeds `cache/` files that do not exist yet (never overwrites) | 165-168 |
| Warns if `inc/env.local.php` is missing | 170-172 |
| If `DEPLOY_MIGRATE=1` and migrations are pending: `cron/backup-db.php` first (`DEPLOY_BACKUP`, default 1). On failure it logs a WARNING and continues, or with `DEPLOY_REQUIRE_BACKUP=1` writes `.deploy-error` and exits. | 174-187 |
| Runs `php db/migrate.php`. On failure it logs "MIGRATION FAILED", writes `.deploy-error`, does not update the marker and exits 1 (the next run retries; the code is already live) | 188-192 |
| Writes `.deployed-commit` (0644), removes `.deploy-error`, logs "deployed <sha>" | 195-198 |

**Migrations by environment.** Beta uses `DEPLOY_MIGRATE=1` (default). Live uses `DEPLOY_MIGRATE=0`, because "live shares beta's database; beta's deploy applies migrations" (`docs/production-safeguards.md:50`). **Unverified** (server file). Two consequences follow. First, **the pre-migration dump runs only on beta's deploy, against the shared production database.** Second, `SO_AUTO_MIGRATE` must stay off on live: `CLAUDE.md` and `inc/auto-migrate.php:60-63` refuse an indexable host without a dump less than 36 hours old.

**Script header drift:** the script header (`:3`) still says "Pull-based deploy for Seat Outlet beta", and its default paths are beta's. Live overrides them in its own `pull-deploy.conf`. `pull-deploy.conf.example` shows a `DEPLOY_WEBROOT` ending in `/seat-outlet`, which differs from the beta web root in the script defaults and in `docs/production-safeguards.md:9`. Confirm on the server.

## 8. Rollback and post-deploy checks

**Code rollback** (`docs/pull-deploy.md:36-39`, `:50-53`). Use one of these:
- Set `DEPLOY_REF=<commit>` for one run. The previous SHA is in the deploy log line above. For live, `docs/production-safeguards.md:50` says to put `DEPLOY_REF` in live's `pull-deploy.conf`. The next run without it redeploys the branch tip. Remove it once a revert is merged.
- Revert the merge on `main`. The next cron run deploys the revert.
- Restore files only. The script removes files deleted in git, so a rollback can leave newer files behind. They are unused (`docs/pull-deploy.md:38`).

**Database rollback.** A code rollback does not undo a migration. Restore the pre-migration dump (`gunzip -c <dump> | mysql ...`, `docs/pull-deploy.md:53`). Dumps are written to `SO_BACKUP_DIR` and verified (`cron/backup-db.php --verify=FILE`). Restoring production needs owner approval (`CLAUDE.md`).

**Post-deploy checks** (all read-only):

| Check | Command / URL | Source |
|---|---|---|
| Deployed commit | `GET /ajax/health.php`: public fields `ok`, `time`, `commit`, `commitAgeSeconds`. Compare with `git log -1 --format=%h` on `main`. | `ajax/health.php:124-128`, `docs/pull-deploy.md:46-48` |
| Detailed health | the same URL with header `X-Health-Token: <HEALTH_TOKEN>`: `commitMarker`, `deployError`, `migrations`, `ticketnetwork` (budget, breaker, demand, `noDataRate`, `alert`), `images` | `ajax/health.php`, `docs/reliability.md` |
| Watchdog | `node tools/live-watchdog.mjs https://seatoutlet.com`, or Actions → "Production watchdog" → Run workflow | `docs/production-safeguards.md:52` |
| Post-deploy script | `bash deploy/verify-production.sh [expected-commit]`; `SITE=https://beta.seatoutlet.com bash deploy/verify-production.sh <sha>`; add `HEALTH_TOKEN=…` for detail. Prints PASS/FAIL, exit 1 on failure. | `deploy/verify-production.sh:4-9` |
| Settings | `php tools/check-env.php --production` (as the site user on the server) | `tools/check-env.php`, `docs/production-safeguards.md:52` |
| Checkout host | `php tools/check-checkout-host.php` (DNS plus an HTTPS HEAD to `TN_CHECKOUT_URL`) | `tools/check-checkout-host.php` |
| Page cache | `curl -sI https://seatoutlet.com/ \| grep -i x-cache` twice; the second should be `HIT` | `docs/production-safeguards.md:88` |

## 9. Building front-end assets

Do not hand-edit generated files (`CLAUDE.md`). Rebuild them and commit the output (`CONTRIBUTING.md:325-363`):

```bash
bash tools/build-assets.sh
```
```bash
python3 tools/build-icons.py
```

Critical CSS is generated by `tools/critical-css.cjs` (`CLAUDE.md`). CI fails when minified files are stale (`ci.yml:157-162`). Third-party libraries are pinned in `lib/` via `tools/vendor-assets.sh` (`CONTRIBUTING.md:368-369`). **Verified** (file exists).

## 10. Logs, alerts and where to look

| Signal | Where | Source |
|---|---|---|
| PHP errors and warnings | Sentry when `SENTRY_DSN` is set (`traces_sample_rate` 0.2) | `functions.php:45-49` |
| `error_log()` lines | The PHP error log of the site's PHP-FPM pool (location set by CloudPanel; **Unverified**): failed sign-ups and emails, `Database unavailable: …`, `slow request: …`, `csp-report-only: …`, `cron <name> FAILED: …`, configuration problems | `db/config.php:32`, `inc/server-load.php`, `ajax/csp-report.php:12`, `inc/cron-report.php`, `inc/constants.php:106` |
| Cron failures | `soCronWatch()`: error log, stderr (cron mail), Sentry, exit 1 | `inc/cron-report.php:22` |
| Deploys | `~/deploy/deploy.log` on the server (the cron redirect); `<web root>/.deploy-error`; `<state dir>/.backup-last.log` | `deploy/pull-deploy.sh:7,179,192`, `docs/pull-deploy.md:46` |
| TicketNetwork health | `/ajax/health.php` detail; `cron/check-tn-health.php` sends a Sentry warning with fingerprint `tn-health-check` (every 15 min) | `docs/reliability.md`, `CONTRIBUTING.md:210` |
| PHP security releases | `cron/check-php-version.php` sends a Sentry error with fingerprint `php-security-update` | `CONTRIBUTING.md:211` |
| Public uptime | GitHub Actions "Production watchdog" (red run + email to the schedule's last editor) | `watchdog.yml:3-7` |
| nginx page cache | `X-Cache` response header | `deploy/nginx/seatoutlet.com.vhost:167` |
| Request timing | `Server-Timing` header (`dbconn`, `dbq`, `tn`, `budget`, `cache`) | `docs/resource-use.md` §6 |

Sentry project settings, alert rules and recipients, and the server crontab, live outside the repository. **Unverified.** Required access: the Sentry organisation and shell access as each site user (`crontab -l`).

## 11. Troubleshooting

### Stale or wrong ticket inventory
1. Prices and inventory are owned by TicketNetwork. The hosted checkout always re-prices (`functions.php` comment above `soSendSecurityHeaders`). Page HTML can be up to 120 s old (nginx page cache) plus the API caches: event lists 10 min, search 5 min (`CONTRIBUTING.md:155-161`).
2. During an outage, stale answers are allowed: lists and details for 2 h (`TN_STALE_LISTING`), stored copies for 24 h, reference data for 14 days (`docs/reliability.md`, "Removed events and stale answers").
3. Check the health detail: `ticketnetwork.circuitOpen`, `throttled`, `overBudget`, `noDataWhy`. A high `budget` share means the local limit is the bottleneck. High `throttled` means the TicketNetwork tier.
4. For an urgent fix, purge the nginx cache: `rm -rf /var/cache/nginx/seatoutlet/*` (`docs/production-safeguards.md:89`). This is a server change and needs owner approval. File caches live in `cache/`. **Never delete `cache/` on a live server** (`CLAUDE.md`).

### Missing events or "Invalid event."
1. Clean event URLs resolve only through the `url_slugs` table. If the table holds fewer than `SO_SLUG_MIN_ROWS` (200) rows of a type, unknown URLs answer 503 `Retry-After: 30` instead of 404 (`inc/slugs.php:70`, `docs/production-safeguards.md:59-70`). Check that the install points at the populated database (`DB_NAME`).
2. Removed or passed events are redirected through `event_redirects` and the bulk catalog (`inc/event-redirects.php`, `tools/test-event-redirects-db.php`). A confirmed "not found" deletes the stored copies (`tnForgetEventCopies()`).
3. A new event has no fallback copy until TicketNetwork answers once (`docs/reliability.md`).
4. Bulk catalog (`tn_bulk_events`): check `ticketnetwork.bulk` in the health detail. The hourly cron needs `TN_BULK_ENABLED=1`. **Do not start a full import or change the cron without owner approval** (`CLAUDE.md`).

### Broken checkout handoff
1. `php tools/check-checkout-host.php`: does `TN_CHECKOUT_URL` resolve and answer over HTTPS? The host needs a CNAME set up with TicketNetwork (`CONTRIBUTING.md:231-233`).
2. Environment mismatch: sandbox event IDs need config 12498, and live IDs need 27773. Mixing them makes the seat map call every event expired (`CONTRIBUTING.md:222-227`, `inc/constants.php:16-20`). `BASE_URL` decides the default. An explicit `WEBSITE_CONFIG_ID` overrides it.
3. Live API with a beta `HOME_URL` answers 503 by design (`inc/constants.php:129-131`).
4. Browser behaviour: `tools/test-event-widget.mjs` covers the widget wiring. The pre-checkout step is controlled by `SO_PRECHECKOUT`.
5. Confirmation pages report `purchase_pending` until TicketNetwork sends signed returns or webhooks. That is expected (`docs/launch-checklist.md:32,39`).

### Failed syncs and API errors
- **429 / circuit breaker:** Sentry message `TicketNetwork API unavailable, circuit opened…`. Gateway code 900804 is the subscription-tier throttle (about 1 call/s). Only TicketNetwork can raise it. Raising `TN_CALLS_PER_SECOND` makes it worse (`docs/reliability.md`, "Shared call budget").
- **Token 401 loop** ("token was rejected (401) and replaced"): beta and live must share one token store. Set the same `TN_TOKEN_DIR` and `TN_BUDGET_DIR` in both `inc/env.local.php` files (`CONTRIBUTING.md:187-194`, `docs/production-safeguards.md:39-47`).
- **Crons:** `grep 'cron .* FAILED'` in the error log. Each cron is run as `php cron/<name>.php`. Web requests to `cron/` return 403 unless `CRON_TOKEN` is set (`inc/cli-guard.php`). Schedules are in [integrations-and-jobs.md](integrations-and-jobs.md).
- **Server busy:** warmers skip their turn while `soServerBusy()` (`SO_BG_MAX_LOAD`) is true (`docs/resource-use.md` §4).

### Sitemap problems
- A live sitemap listing `beta.seatoutlet.com` addresses means it was built with beta settings. Rebuild as the live user with `php cron/build-sitemaps.php` (`docs/production-safeguards.md:49`). The watchdog fails on beta addresses in the sitemap (`:33`).
- `/sitemap.xml` 301s to `/sitemaps/sitemap.xml` (`vhost:141-143`). A web hook also rebuilds it in steps (`SITEMAP_WEB_WORKER`). The cron heartbeat makes the web worker stand down (`docs/resource-use.md` §3-4).
- `php tools/check-sitemap-pages.php` checks the page list offline.

### Database unavailable (fast 503 on every page, including health)
`soDbUnavailable()` serves "We will be right back" with `Retry-After: 30` and logs `Database unavailable: <reason>` (`db/config.php:30-45`). `grep 'Database unavailable'` the error log, then compare `Max_used_connections` with `max_connections` (`docs/resource-use.md` §6). A missing `DB_PASS` gives the same page.

### Every page 503 "temporarily unavailable" with "configuration problem" in the log
A required secret is missing, or the live API is paired with a beta `HOME_URL` (`inc/constants.php:105-131`). Run `php tools/check-env.php --production`.

### Site noindex everywhere or robots `Disallow: /` on live
`HOME_URL` is missing or beta in live's `inc/env.local.php` (the 24 Nov 2026 incident). The deploy guard `DEPLOY_EXPECT_HOME_URL` blocks code copies until it is fixed (`deploy/pull-deploy.sh:99-111`).

### Cloudflare challenge (seen 2026-12-01)
Public requests get `cf-mitigated: challenge`. This puts Cloudflare in front, which contradicts the DNS-only documentation. It may block search crawlers, the watchdog, uptime monitors, TicketNetwork order webhooks (`/ajax/tn-order-webhook.php`) and the snapshot warmer if it calls the public host. Someone with Cloudflare dashboard access should check Security → Events and the zone's Bot Fight / Under Attack settings, then compare with `docs/cloudflare-proxy.md`. **Unverified cause.**
