# Security, access and data handling

Audit date: 2026-12-01 · Repository: M-anil111/seat-outlet · Commit: 64861df29d29b4d0e1871011794c129ea629614e

Legend: **Verified** means read in code or config at this commit. **Inferred** means concluded from code or docs but not observed running. **Unverified** means stated in existing docs or expected, with no evidence available to this audit.

This file describes controls as implemented in the repository. Server configuration (php.ini, CloudPanel, firewall, Cloudflare, database grants) could not be inspected. Those items are **Unverified** and listed in [open-questions.md](open-questions.md). Notes on privacy law below are engineering findings, not legal advice.

Related: [setup-deployment-and-operations.md](setup-deployment-and-operations.md) · [api-reference.md](api-reference.md) · [database-and-data-flows.md](database-and-data-flows.md) · [../csp.md](../csp.md) · [../secret-rotation.md](../secret-rotation.md) · [../security-php-2026-10.md](../security-php-2026-10.md)

---

## 1. Who can do what

| Actor | How they authenticate | What they can do | Source |
|---|---|---|---|
| Visitor (anonymous) | None. Public pages read no cookie or session on the server. | Browse; sign up for alerts (`ajax/subscribe.php`); send the contact form; start checkout (handed to TicketNetwork) | `functions.php:2975-2987` (cache contract), `inc/leads-core.php`, `inc/contact.php` |
| Buyer | Authenticates with **TicketNetwork's hosted checkout**, not with Seat Outlet. SeatOutlet holds no customer accounts. | Pays on `TN_CHECKOUT_URL`. Payment data never reaches this code. | `inc/constants.php:60-65`, `CONTRIBUTING.md:231-236`. Account tables were dropped in `db/migrations/0049_drop_account_tables.sql`. **Verified** |
| Admin | Email + password, PHP session `admin_session` | Everything in `/admin`: blog, page rules, page content, images, contact messages, SEO and Lighthouse scores | `admin/includes/auth.php` |
| Order system (TicketNetwork, pending) | HMAC-SHA256 of the body (`TN_WEBHOOK_SECRET`) | `POST /ajax/tn-order-webhook.php` records a verified order | `ajax/tn-order-webhook.php:2-14` |
| Operator with `HEALTH_TOKEN` | `X-Health-Token` header, constant-time compare | Reads detailed `/ajax/health.php` | `ajax/health.php:124-128` |
| Server shell user (beta, live) | SSH / CloudPanel (outside the repo) | Runs cron, `db/migrate.php`, tools; edits `inc/env.local.php` | `inc/cli-guard.php`, `docs/production-safeguards.md:36-52` |
| GitHub Actions | Repository secrets and `GITHUB_TOKEN` | CI (read), Lighthouse commit (write), promote branch (write), TicketNetwork check | `.github/workflows/*.yml` |

**Roles.** There is **one admin role**. `admin_users` has `ID`, `name`, `email`, `password`, `created_at`, `updated_at` and no role or permission column (`db/migrations/0001_admin_auth.sql`). Every signed-in admin can use every admin page. **Verified.**

## 2. Admin authentication and sessions (`admin/includes/auth.php`)

| Control | Implementation | Lines |
|---|---|---|
| Password storage | `password_hash(..., PASSWORD_BCRYPT)` on register and reset; `password_verify` on login | `admin/register.php:40`, `admin/reset-password.php:21`, `admin/login.php:26` |
| Password policy | At least 12 characters with a letter, a digit and a symbol | `auth.php:179-181` |
| Session cookie | Name `admin_session`, `HttpOnly`, `SameSite=Lax`, `use_strict_mode`; `Secure` when HTTPS or `X-Forwarded-Proto: https` | `auth.php:9-25` |
| Session storage | Private folder per system user `<tmp>/so_admin_sessions_<uid>` (0700); `gc_maxlifetime` 30 days | `auth.php:16-23` |
| Idle timeout | 2 hours (`SO_ADMIN_IDLE_SECONDS = 7200`) | `auth.php:7`, `:80-91` |
| "Keep me signed in" | Cookie and idle limit up to 30 days (`SO_ADMIN_REMEMBER_SECONDS = 2592000`); absolute session age 30 days | `auth.php:8`, `:109-128` |
| Session fixation | `session_regenerate_id(true)` on sign-in | `auth.php:110` |
| Password change signs others out | Each request compares a stamp of the stored hash with the session's copy | `auth.php:72-74`, `:92-104` |
| Login throttling | 5 failures per email or 20 per IP hash in 15 min lock the form; each failure adds up to 3 s delay; counters in `rate_limits` | `auth.php:130-147` |
| CSRF | 32-byte session token; `hash_equals` verification on every state change | `auth.php:46-56`; for example `admin/contact-messages.php:8` |
| Logout | POST with CSRF token only | `admin/logout.php:4-6` |
| Registration | Open only when `ADMIN_REGISTRATION_OPEN=1` **and** `admin_users` is empty | `auth.php:170-177` |
| Password reset | 32 random bytes; only the SHA-256 is stored; expires in 30 min on the database clock; single use (`used_at`) | `admin/forgot-password.php:30-36`, `auth.php:193-203` |
| Admin response headers | `Cache-Control: private, no-store`, `X-Frame-Options: DENY`, `frame-ancestors 'none'`, `nosniff`, `Referrer-Policy: same-origin`, `X-Robots-Tag: noindex, nofollow`, restrictive `Permissions-Policy`, HSTS with `includeSubDomains` over HTTPS | `auth.php:29-39` |
| Reset email | Sent by SMTP (Brevo); skipped and logged without `SMTP_USER`/`SMTP_PASS` | `admin/includes/mailer.php:12-15,85` |

**Gaps and findings**
- There is no MFA, no audit log of admin actions, and no invite flow. A second admin needs a manual database insert (`CONTRIBUTING.md:147-151`). **Verified.**
- `CONTRIBUTING.md:147-149` says registration works "when zero admin accounts exist". The code also requires `ADMIN_REGISTRATION_OPEN=1`. The docs are out of date, and the code is stricter. **Verified.**
- The nginx page cache skips any request carrying the `admin_session` cookie, `/admin` paths, and non-GET requests (`deploy/nginx/seatoutlet.com.vhost:116-119`). **Verified** (config). Live deployment of this config is **Unverified**.

## 3. Service accounts and machine credentials

| Credential | Used by | Scope / notes | Status |
|---|---|---|---|
| GitHub deploy key (`DEPLOY_SSH_KEY`) | `deploy/pull-deploy.sh` on each server | Read-only deploy key: "a stolen server cannot push" (`docs/pull-deploy.md:40-44`, `docs/production-safeguards.md:50`) | Unverified (GitHub settings) |
| TicketNetwork app key (`CONSUMER_KEY`/`CONSUMER_SECRET`) | Web and cron on beta and live; `tn-check.yml` | **One key shared by beta and live.** Its token and call budget must live in a shared folder (`TN_TOKEN_DIR`, `TN_BUDGET_DIR`, files 0660) or the installs revoke each other's tokens (`docs/production-safeguards.md:32,39-47`). The bulk importer requests the `catalog_bulk_access` scope (`ci.yml`, `tools/test-tn-token-scope.php`). | Verified (code), Unverified (server) |
| Database user (`DB_USER`/`DB_PASS`) | Web, cron, migrations | Live and beta **share one database** (`docs/production-safeguards.md:50`). Whether the web user can run DDL (migrations run as the same user) is not shown in the repo. | Unverified |
| R2/S3 keys (`AWS_ACCESS_KEY`/`AWS_SECRET_KEY`) | Image uploads; optional backup copy to `SO_BACKUP_S3` through the `aws` CLI | Bucket policy and key scope are not in the repo. Same keys used for images and backups. | Unverified |
| Brevo (`SMTP_USER`/`SMTP_PASS`, `BREVO_API_KEY`) | Lead email, admin reset email, contact form; contact sync and unsubscribe block | | Verified (code) |
| reCAPTCHA (`RECAPTCHA_SECRET_KEY`) | Lead sign-up (score floor 0.3) and contact form | `inc/leads-core.php:59-78`, `inc/contact.php:78-93` | Verified |
| Sentry DSN | PHP SDK | Send-only key | Verified |
| `HEALTH_TOKEN`, `CRON_TOKEN` | Operator detail view; optional HTTP cron | Compared with `hash_equals` | Verified |
| `TN_WEBHOOK_SECRET`, `TN_RETURN_SECRET` | Order verification | Not yet issued to TicketNetwork per `docs/launch-checklist.md:39` | Unverified |
| GitHub Actions secrets | `CONSUMER_KEY`, `CONSUMER_SECRET` (only ones still read); the rest are leftovers the owner can delete | `CONTRIBUTING.md:108-114` | Verified (docs) |
| `GITHUB_TOKEN` write scopes | `lighthouse.yml` (`contents: write`, commits scores); `promote.yml` (`contents: write`, force-pushes `production`) | Every workflow declares least privilege (`CONTRIBUTING.md:92-93`) | Verified |

## 4. Secret storage and rotation

- **Runtime secrets:** only in `inc/env.local.php` on each server (`putenv()` lines). The file is git-ignored, excluded from every deploy copy (`deploy/pull-deploy.sh:141`) and never deleted by a deploy (`:148`). Its template is `deploy/env.local.php.example` (no values). **Verified.**
- **The file sits inside the web root.** Direct requests are blocked: `inc/` returns 404 in nginx (`vhost:133`), and `*.php` files under `inc/` that are include-only answer 404 themselves (for example `inc/constants.php:3`). **Verified** (config and code).
- **Repository secrets:** GitHub Actions. Names only in `.env.example`.
- **Committed defaults that are not secrets** but are worth knowing: the reCAPTCHA *site* key (public by design), an R2 account identifier and bucket name, and the GTM container id (`inc/constants.php:28-30,40,74`). **Verified.**
- **Exposure history.** `docs/secret-rotation.md` records a reCAPTCHA secret and a mail relay password in old public git revisions, and refers to `docs/launch-checklist.md` for database, TicketNetwork, Google API and AWS exposures. Whether rotation finished is **Unverified**. `promote.yml:7` describes the repository as public. Its current visibility is **Unverified**.
- **Rotation side effect.** IP hashes are salted with `DB_NAME` + `CONSUMER_SECRET` (`inc/request-guard.php:58-61`). Rotating the TicketNetwork secret changes every new IP hash. That resets rate-limit counters and breaks the link with older `ip_hash` values in `leads` and `contact_messages`. **Inferred.**

## 5. Webhook and signed-return authentication

`POST /ajax/tn-order-webhook.php` (`ajax/tn-order-webhook.php`):
- The method must be POST; anything else gets 405 (`:8`). The body is read up to 16 KB (`:12`).
- Header `X-Signature` must be the lowercase hex HMAC-SHA256 of the raw body with `TN_WEBHOOK_SECRET`. It is compared with `hash_equals`. An empty secret never matches, so every request returns **401** (`:11-14`, `inc/order-verify.php:63-66`).
- No timestamp or nonce is used, so a captured valid body could be replayed. A replay is harmless because inserts are `INSERT IGNORE` on the `order_id` primary key (`inc/order-verify.php:69-79`). A duplicate answers 200, so the sender stops retrying (`:5`).
- Invalid order id → 422. Database not available → 503 (`:17,21`). Requests are not logged. Responses carry `no-store` and `noindex`.
- **Who sends it:** nobody yet. The payload format is SeatOutlet's own design, and TicketNetwork still has to agree to it (`docs/launch-checklist.md:32,39`). **Unverified.**

Signed return link on `/order-confirmation` (`inc/order-verify.php:32-61`): `sig` = HMAC-SHA256 of `oid|total|eid|ts` with `TN_RETURN_SECRET`, valid from −5 min to +48 h (`SO_ORDER_SIG_MAX_AGE = 172800`, `:13`). A bad signature is rejected outright. A revenue `purchase` also needs the first-party `so_checkout` cookie set at the Buy click (`order-confirmation.php:37-44`). Revenue values come from the stored record, never from the URL (`inc/order-verify.php:101-135`). **Verified.**

## 6. Guards on scripts, requests and forms

| Guard | Behaviour | Source |
|---|---|---|
| Maintenance scripts | `cron/*`, `db/migrate.php`, `tools/*` include `cli-guard.php`. Over HTTP they return 403 unless `CRON_TOKEN` is set and matches `?token=`. nginx also 404s `cron`, `db`, `tools`, `deploy`, `docs`, `cache`, `vendor`, `inc`, `phpmailer`, dot files, `*.md`, `*.sql`, `*.sh`, archives, `composer.*`. | `inc/cli-guard.php:15-27`, `vhost:132-136` |
| Admin includes | `/admin/includes/` → 404 | `vhost:134` |
| Crawl guard | Per-address page limit `SO_RL_PER_MIN` (120/min; search bots 3x) → 429 with `Retry-After` before any page build or API call | `inc/crawl-guard.php:22`, `docs/reliability.md` "Crawl guard" |
| Crawler refusal | `SO_REFUSE_CRAWLERS=1` on non-indexable hosts (beta only) → 403 for named crawlers; `SO_BOT_ALLOW` exceptions | `inc/crawl-guard.php:121-139`, `docs/production-safeguards.md:51` |
| Client IP | `REMOTE_ADDR`; `CF-Connecting-IP` only when the connection comes from Cloudflare ranges (plus `SO_TRUSTED_PROXIES`). nginx `set_real_ip_from` mirrors the same list. `X-Forwarded-Host` is not trusted. | `inc/request-guard.php:15-56`, `vhost:21-96` (`set_real_ip_from` … `real_ip_header CF-Connecting-IP`), `docs/production-safeguards.md:31` |
| Generic rate limiter | Fixed window in the `rate_limits` table; **fails open** on database errors | `inc/request-guard.php:67-100` |
| Lead sign-up | Honeypot field `website`; reCAPTCHA v3 (actions `lead`/`newsletter`, score ≥ 0.3); 12/hour per IP hash, 4/hour per email; same public answer for new and repeat emails | `ajax/subscribe.php:4-5`, `inc/leads-core.php:59-78,152-165,253` |
| Contact form | Same-origin `Origin`/`Referer` check; signed form token; reCAPTCHA; max 3,000 characters; limits 5/hour per IP hash, 3/hour per email, 1/minute per IP, 300/hour site-wide; spam gets a fake success | `inc/contact.php:48-64,192-256` |
| CSP reports | POST only, 8 KB, printable characters only, written as one error-log line, nothing stored | `ajax/csp-report.php` |
| SQL | Prepared statements. Dynamic clauses are built from fixed lists or integer casts (`CLAUDE.md`). The few `query()` calls with interpolation cast to int (for example `inc/request-guard.php:91`). | Verified (sampled) |
| Public errors | DB failure shows a generic 503 "We will be right back" with the reason only in the log (`db/config.php:28-45`). Configuration failures behave the same way (`inc/constants.php:104-122`). The public health view shows only `ok`, `time`, `commit`, `commitAgeSeconds` (`ajax/health.php:120-128`). | Verified |

## 7. Browser security headers and CSP

Public pages (`soSendSecurityHeaders()`, `functions.php:2989-3004`):
- `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy: camera=(), microphone=(), geolocation=(self)`. `X-Powered-By` is removed.
- HSTS `max-age=31536000` over HTTPS only, without `includeSubDomains`.
- **CSP is report-only** unless `CSP_ENFORCE=1`. The policy is in `inc/csp.php` (`soCspPolicy`), with a per-request nonce (`soCspNonce`, `inc/csp.php:58-68`) required on inline scripts. Reports go to `/ajax/csp-report.php`. The policy leaves out `'unsafe-eval'`, which the Seatics map needs, so enforcing it requires a decision first (`functions.php:2998-3000`). Checklist: [../csp.md](../csp.md). Checked by `tools/check-csp.php`, `tools/test-csp-nonce.php` and the `csp-browser` CI job.
- nginx adds `Referrer-Policy` for all responses (`vhost:69`).

`php tools/check-env.php` warns while `CSP_ENFORCE` is unset. The production value is **Unverified**.

## 8. PHP and dependency patching

- `cron/check-php-version.php` (daily) raises a Sentry error with fingerprint `php-security-update` while the running PHP is older than the fixed release in `inc/php-security.php` (`CONTRIBUTING.md:211`, [../security-php-2026-10.md](../security-php-2026-10.md)). The `tools/test-php-patch.php` CI test covers it.
- `composer audit` runs in CI. Committed `vendor/` must match `composer.lock` (`tools/test-vendor-lock.php`).
- The production PHP version, `display_errors`, `expose_php` and other php.ini settings are **Unverified**. `check-env.php` reminds the operator to confirm that `display_errors` is off for the web SAPI.

## 9. Sensitive data inventory (field names only)

| Data | Collected at | Stored in | Sent to | Logged | Source |
|---|---|---|---|---|---|
| Lead email, first/last name, interest, source page, IP **hash**, timestamps, unsubscribe token | `POST /ajax/subscribe.php` | `leads` (`email`, `fname`, `lname`, `interest_*`, `page`, `ip_hash`, `confirmed_at`, `unsubscribed_at`, `unsubscribe_token`, `welcome_sent_at`, `notified_at`, `brevo_synced_at`), `lead_interests` (incl. `alert_kind`, `baseline_price` for price alerts) | Brevo SMTP (welcome/alerts); Brevo Contacts API when `BREVO_API_KEY` is set; `SO_LEAD_NOTIFY_TO` gets a note per sign-up | Failures only (no email in the log lines found) | `db/migrations/0014_leads.sql`, `0039_price_alerts.sql`, `inc/leads-core.php:184,291-330`, `inc/lead-mail.php:163` |
| Legacy newsletter rows: `first_name`, `last_name`, `email`, **`ip_address` (raw)** | Retired form (`newsletter-email.php` now only logs a POST) | `newsletter_leads`, still created by migration 0005 and never dropped | none | | `db/migrations/0005_…sql:49-60`, `0014_leads.sql:47-49`, `newsletter-email.php:17` |
| Contact: `name`, `email`, `phone`, `order_ref`, `subject`, `message`, `page`, `ip_hash`, `user_agent`, `recaptcha_score`, `email_status`, `status` | Contact form | `contact_messages` | Support inbox (`CONTACT_TO`), auto-reply to the sender, by SMTP | Mail failures, with message id only | `db/migrations/0035_contact_messages.sql`, `inc/contact.php:126-190,264` |
| Verified orders: `order_id`, `event_id`, `total`, `currency`, `source`, `verified_at`, `ga4_fired_at` (no name, email or payment data) | Webhook or signed return | `verified_orders` | GA4 `purchase` via dataLayer | | `0051_verified_orders.sql` |
| Order-confirmation URL params `oid`, `total`, `eid`, `ts`, `sig` | TicketNetwork redirect | Not stored unless verified | GA4 (page URL, if tags load) | Web server access log (**Inferred**) | `order-confirmation.php:32-58` |
| Admin `name`, `email`, bcrypt `password`; reset `token_hash` | Admin register/reset | `admin_users`, `admin_password_resets` | Reset email by SMTP | | `0001_admin_auth.sql` |
| Rate-limit keys (hashed subject) | Sign-in, leads | `rate_limits` (`k`, `hits`, `expires_at`) | | | `0015_rate_limits.sql` |
| Web vitals: page type, metric, value, rating, device, connection (no IP, cookie or URL) | `POST /ajax/vitals.php` (25% sample) | `web_vitals` | GA4 via dataLayer | | `CONTRIBUTING.md:386-389` |
| Visitor IP | Every request | Not stored raw by the app (hashed where kept); GeoLite2 lookup is local | Optional `GEOIP_FALLBACK_IPAPI` sends it to a third-party geo API | nginx access log (`{{nginx_access_log}}`, **Unverified** retention) | `inc/geoip.php:97`, `vhost:65` |
| Browser-only data | Recently viewed, recent searches (`localStorage`), `so_consent`, `so_checkout` cookies | Visitor's browser | Not sent to the server | | `CONTRIBUTING.md:265-269`, `inc/consent.php:7-10` |
| Payment card, billing and delivery address, buyer account | TicketNetwork hosted checkout | **Never on SeatOutlet servers** | | | `inc/constants.php:60-65`, `CONTRIBUTING.md:231-236` |
| Error telemetry | PHP errors | Sentry | Sentry SaaS | `\Sentry\init` sets only `dsn`, `environment`, `traces_sample_rate` 0.2 (`functions.php:45-49`). `send_default_pii` is not set, so the SDK default (off) applies. **Inferred** | |
| Database dumps | Nightly / pre-migration | `SO_BACKUP_DIR` outside the web root; optional `SO_BACKUP_S3` | S3/R2 | "Dumps hold customer email addresses: keep the folder and the bucket private" (`cron/backup-db.php:13`) | |

**Doc drift:** `CONTRIBUTING.md:238` documents `/order-confirmation?oid=&total=&email=&eid=`. The code does not read an `email` parameter (`order-confirmation.php:32-58`). If TicketNetwork's redirect appends an email anyway, it would sit in access logs and analytics page URLs. Confirm the real redirect format with TicketNetwork. **Unverified.**

## 10. Consent

The model is US opt-out. GTM loads by default. It is blocked when the browser sends Global Privacy Control or the visitor chose Decline (`so_consent=decline`). Google Consent Mode defaults are set to the same state (`inc/consent.php:7-10,20-30`). GTM loads only on the live site with the live API, unless `GTM_ID` is set (`inc/constants.php:70-75`). There is no opt-in mode for EU/UK visitors in code. **Verified** (code). Whether that is acceptable for SeatOutlet's audience is a legal and owner question.

## 11. Retention and deletion

| Data | Rule in code | Source |
|---|---|---|
| `web_vitals` | Deleted after 90 days (`cron/prune-vitals.php`, weekly) | `cron/prune-vitals.php:9` |
| `rate_limits` | Expired rows swept on about 1 call in 50 | `inc/request-guard.php:91` |
| `tn_event_snapshot` | Pruned after 180 days unseen | `cron/warm-event-details.php:57` |
| Database dumps | `SO_BACKUP_KEEP_DAYS` (default 14) | `cron/backup-db.php:50` |
| Admin reset tokens | Expire after 30 min and are marked used. Rows are not deleted (removed by FK cascade only when the admin is deleted). | `admin/forgot-password.php:36`, `0001_admin_auth.sql` |
| Leads | **No deletion code.** Unsubscribe sets `unsubscribed_at` (idempotent, 40-hex token) and blacklists the email in Brevo; `/unsubscribe` also supports re-subscribe. | `inc/leads-core.php:330-365` |
| Contact messages | **No deletion code.** Admin can only set `status` to new/read/closed. | `admin/contact-messages.php:8-20` |
| `newsletter_leads` (legacy, raw IP) | **No deletion code.** Still present unless dropped by hand. | `0005_…sql` |
| `verified_orders` | **No deletion code.** | `0051_verified_orders.sql` |
| Logs, Sentry, Brevo, nginx cache | Not controlled by the repo | Unverified |

No data-subject export or erasure procedure exists in code or docs. An erasure request today means manual SQL on `leads`, `lead_interests` (cascades from `leads`), `contact_messages` and `newsletter_leads`, plus Brevo and the 14 days of dumps. That needs owner approval (`CLAUDE.md`). **Verified** (absence, by searching every `DELETE FROM` outside `tools/`).

## 12. Findings to follow up

1. The live site sits behind a Cloudflare managed challenge (2026-12-01) that the docs do not describe. It may block the order webhook, crawlers and the watchdog.
2. There is a single admin role with no MFA and no admin audit trail.
3. The legacy `newsletter_leads` table keeps raw IP addresses with no retention.
4. There is no retention or erasure for `leads`, `contact_messages` and `verified_orders`.
5. The webhook has no replay window (harmless today because inserts are idempotent).
6. CSP is report-only. Enforcing it needs the `'unsafe-eval'` decision for Seatics.
7. One TicketNetwork key, one database and (per docs) one deploy branch are shared by beta and live, so a beta mistake reaches production data.
8. Rotation of the historically exposed secrets is not confirmed (`docs/secret-rotation.md`).
