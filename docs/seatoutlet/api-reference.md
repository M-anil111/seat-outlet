# API reference: endpoints, webhooks and provider calls

Audit date: 2026-12-01 · Repository: M-anil111/seat-outlet · Commit: 64861df29d29b4d0e1871011794c129ea629614e

Legend: **Verified** = read in code or configuration at this commit. **Inferred** = follows from the code but was not run. **Unverified** = not checked against production. On 2026-12-01, seatoutlet.com answered automated requests with a Cloudflare managed challenge (HTTP 403, `cf-mitigated: challenge`), and beta.seatoutlet.com could not be reached from the audit environment. None of the behaviour below was observed on production. Every production claim is **Unverified** unless it says otherwise.

Related: [architecture.md](architecture.md) · [website-and-user-flows.md](website-and-user-flows.md) · [integrations-and-jobs.md](integrations-and-jobs.md) · [security-and-access.md](security-and-access.md) · [open-questions.md](open-questions.md) · existing notes [../ticketnetwork-api.md](../ticketnetwork-api.md), [../reliability.md](../reliability.md), [../csp.md](../csp.md)

---

## 1. Overview

SeatOutlet has no API framework, router or OpenAPI spec. An "endpoint" is a PHP file that nginx serves directly:

- `ajax/*.php`: 18 JSON or beacon endpoints, called by the site's own JavaScript, monitors and one server-to-server webhook.
- Page scripts that also take a POST: the contact form (`soContactRoute()`), `unsubscribe.php` and the retired `newsletter-email.php`.
- `robots.php` (served at `/robots.txt`), the static XML sitemaps under `/sitemaps/`, and the admin forms under `/admin/`.
- Maintenance scripts (`cron/*`, `db/migrate.php`, `tools/*`). Over HTTP they are refused or hidden (§4.4).

**OpenAPI or Swagger: none.** `find . -path ./vendor -prune -o \( -iname '*openapi*' -o -iname '*swagger*' \) -print` returned nothing at this commit (**Verified**), so there is no spec to cross-check. This document is the inventory, built from the files themselves.

**`ajax/check-email.php` does not exist** at this commit (**Verified**: `ls` fails). `.env.example` (reCAPTCHA section), the comment in `inc/leads-core.php:55-56` and `docs/launch-checklist.md:94` still mention it. Those references are stale. See [open-questions.md](open-questions.md).

### Shared conventions (Verified)

| Concern | Behaviour | Source |
|---|---|---|
| Query input | `soQs()` and `soQsInt($name, $default, $min, $max)` read and clamp `$_GET`; `soPost()` reads `$_POST` | used in every `ajax/*.php` |
| Client address | `soClientIp()` uses `REMOTE_ADDR`. It trusts `CF-Connecting-IP` only when the TCP peer is in a trusted Cloudflare range | `inc/request-guard.php:43-56` |
| Address hashing | `soIpHash()` is SHA-256 with a per-install salt built from `DB_NAME` and `CONSUMER_SECRET`. Raw IP addresses are not stored | `inc/request-guard.php:58-65` |
| DB rate limiter | `soRateHit($kind, $subject, $limit, $window)` counts fixed windows in table `rate_limits`. It **fails open** when the DB errors | `inc/request-guard.php:72` onward |
| Crawl guard | Public pages are limited to `SO_RL_PER_MIN` per address per minute (default 120). It **does not apply** to `/ajax`, `/admin`, `/cron`, `/tools`, `/checkout`, `/newsletter`, `/unsubscribe`, `/order-confirmation`, `/thank-you`, robots or sitemaps | `inc/crawl-guard.php:103-105` |
| Crawler refusal | When `SO_REFUSE_CRAWLERS=1` on a non-indexable host (beta), named crawlers get 403 on every path, including `/ajax/get-home-feed.php` and `/ajax/load-events.php` | `inc/crawl-guard.php:110-130`, test `tools/test-ratelimit.php:40` |
| nginx page cache | `fastcgi_cache` keyed on scheme, method, host and URI. Lifetime comes from `X-Accel-Expires` or `Cache-Control`. Bypassed for non-GET/HEAD requests, for `/admin`, `/checkout`, `/order-confirmation`, `/thank-you`, `/unsubscribe`, `/newsletter`, `/search`, `/cron`, `/tools`, and for requests that carry an `admin_session` cookie | `deploy/nginx/seatoutlet.com.vhost:115-119, 159-167` |
| Errors | JSON endpoints return a fixed `error` string. No exception text, query or stack trace is returned | each file; the rule is stated in `CLAUDE.md` |

---

## 2. Endpoint inventory (`ajax/`)

Auth "none" means the endpoint is public and needs no credentials. Line numbers refer to the handler file unless another file is named.

| # | Method | Path | Caller | Auth | Purpose |
|---|---|---|---|---|---|
| 1 | GET | `/ajax/get-home-feed.php` | `js/home.js:686`, `js/near-you.js:126`, `js/menu-near.js:61` | none; live builds limited per address | Home page rows "trending", "lastminute", "popweekend" and the "near you" grids on hub pages |
| 2 | GET | `/ajax/load-events.php` | `js/events-listing.js:165` | none | First page of events for a performer or a location, nearest first |
| 3 | GET | `/ajax/load-more-events.php` | `js/events-listing.js:507` | none; parameter allow-list | "More Events" pagination for listings and search |
| 4 | GET | `/ajax/get-location-category-events.php` | `js/home.js:71` | none | Home category tabs by location |
| 5 | GET | `/ajax/get-suggestions.php` | `js/search.js:62` | none | Search box autocomplete (performers and venues) |
| 6 | GET | `/ajax/keyword-search.php` | `js/main.js:725` | none | Keyword suggestions |
| 7 | GET | `/ajax/get-performers.php` | no caller found in `js/*.js` or PHP (listed in `inc/css-groups.php:26`) | none | A–Z performer directory pages |
| 8 | GET | `/ajax/get-top-performers.php` | `js/home.js:452`, `js/main.js:841` | none | Home page "top performers" cards |
| 9 | GET | `/ajax/get-nearby-venues.php` | `js/home.js:296` | none | Venues near the visitor |
| 10 | GET | `/ajax/get_ip_details.php` | `js/main.js:271`, `tools/live-watchdog.mjs:102` | none | Visitor city from MaxMind GeoLite2 |
| 11 | GET | `/ajax/get-image.php` | none in current JS (only `inc/image-guard.php:5` names it) | none; queuing limited per address | One card image (legacy single version) |
| 12 | POST | `/ajax/get-images.php` | `js/main.js:950` | none; queuing limited per address | Batch card images |
| 13 | POST | `/ajax/resolve-images.php` | `js/main.js:914`, inline script `functions.php:5602` | none; IP gate and site-wide ceiling | Resolves missing "Fans also love" pictures on demand |
| 14 | POST | `/ajax/subscribe.php` | `js/lead-capture.js:35` (forms from `soLeadForm()` in `inc/leads.php`) | reCAPTCHA v3, honeypot, DB rate limits | Email sign-up and performer or price alerts |
| 15 | POST | `/ajax/vitals.php` | `js/vitals.js:86` (`navigator.sendBeacon`, 25% sample, `js/vitals.js:11`) | none; per-address throttle | Real-user Core Web Vitals |
| 16 | POST | `/ajax/csp-report.php` | browsers, through `report-uri` (`inc/csp.php:77`) | none | CSP report-only violation sink |
| 17 | POST | `/ajax/tn-order-webhook.php` | the order system, server to server (sender not yet confirmed) | HMAC-SHA256 `X-Signature` | Records verified orders |
| 18 | GET | `/ajax/health.php` | uptime checks, `tools/live-watchdog.mjs:39`, `deploy/verify-production.sh` | public summary; detail needs `X-Health-Token` | Deploy and health status |

### 2.1 `GET /ajax/get-home-feed.php` (Verified)

- **Inputs:** `kind` is one of `trending` (default), `lastminute`, `popweekend` or `near` (`:27-28`). `lat` and `lng` are snapped to a 0.1° grid and limited to the area the site sells in (`soSnapGeo`, `:31`). For `kind=near` only: `cat` (`concerts|sports|theatre|festival|all`), `catid` (int), `when` (`soWhenParam`), `page` (1–20), `sort` (`distance|soonest|popular|price`), `radius` (25/50/100/250, otherwise 0 for no limit), `max` (a key of `LISTING_PRICE`), and `nw` (nationwide flag) (`:49-66`).
- **Data:** TicketNetwork `GET /catalog/v2/events/` (`:98`, `:114`, `:170`).
- **Caching:** a server file cache with key `home_feed_<kind>_<lat>_<lng|us>` lives 600 s for lastminute and 900 s otherwise (`:141-142`). `near` keys live 600 s (`:68`). Successful answers send `Cache-Control: public, max-age=300`. The cache is written only when the answer has events (`:131`, `:258`).
- **Rate limit:** an uncached ("live") build calls `soRateHit('feed-live', ipHash, 90, 600)`, which allows 90 live builds per address per 10 minutes. Over the limit it returns **429** with `Retry-After: 60` and `Cache-Control: no-store` (`:37-44`).
- **Response:** `{scope: near|national|nearest|nationwide|empty, events: [{id, name, slug, iso, time, date, venue, loc, dist, price, performer, tab, defaultCategory, placeholder, top?}], radius?, limited?, closest?, total?, hasMore?}` (`:122-130`, `:198-213`).
- **Errors:** **500** with `{scope, events: [], error: "Failed to load events"}` (`:135-136`, `:264-265`).

### 2.2 `GET /ajax/load-events.php` (Verified)

- **Inputs:** `lat`/`lng` (snapped), `startDate`/`endDate` (`YYYY-MM-DD`, anything else is dropped, `:22-24`), `pid` (performer id, int), `when` (a quick date chip), and `sort` (empty, `soonest` or `price`).
- **Behaviour:** builds TicketNetwork filters. With no date range it uses US events from today to `soEventHorizon()`. With a location it adds `geoFilter=nearby(lat,lng,3000mi)` sorted by distance. `price` adds `_metadata/hasTickets eq true` (`:40-65`). Fixed page size of 20.
- **Response:** `{events, html, closest, scope: all|near|nearest, params, totalCount, currentPage, nextPage, hasMore}` (`:83-93`). `html` holds server-rendered rows from `soRenderListingRows()`. Each event gains an `so` object of clean slugs.
- **Caching:** `Cache-Control: public, max-age=300` (`:6`).
- **Errors:** **500** with `error: "Failed to load events"` (`:94-103`). The 500 response still carries the 300 s public cache header. Only `load-more-events.php` sets `no-store` on failure. **Inferred:** nginx `fastcgi_cache_valid` is not declared, so whether nginx keeps a 500 depends on `X-Accel-Expires`, and this endpoint does not set it. Production behaviour is **Unverified**.

### 2.3 `GET /ajax/load-more-events.php` (Verified)

- **Inputs:** `page` (1–500), `perPage` (1–100), `type` (`search` or anything else), and `params` (JSON, at most 4,000 characters). The JSON is the object the server first wrote into the page's `data-params`.
- **Allow-list:** only `q`, `filter`, `geoFilter`, `performerFilter`, `sort` and `salesRankOptions` are kept (`:22`). `sort` must be one of seven values (`:27`) and `salesRankOptions` one of three JSON strings (`:28-32`). `q` is truncated to 100 characters. `filter`, `geoFilter` and `performerFilter` must match the shapes in `inc/listing-filter.php` (`soLoadMoreFilterOk`, `LOAD_MORE_GEO_FILTER`, `LOAD_MORE_PERFORMER_FILTER`). A non-matching filter gets an **empty 200 with `no-store`**. It is never forwarded to TicketNetwork and never silently widened (`:50-57`).
- **Data:** `type=search` calls `getHeaderSearchEvents()` → `GET /catalog/v2/events/search` (`functions.php:1864-1866`). Otherwise `getLoadMoreEvents()` → `GET /catalog/v2/events` (`functions.php:1871-1873`).
- **Pagination:** `page`/`perPage` plus `includeTotalCount=true`. `hasMore = page < ceil(totalCount/perPage)`.
- **Response:** `{events, html, totalCount, currentPage, nextPage, hasMore}` (`:83-90`).
- **Caching:** `public, max-age=300`. An empty result is switched to `no-store` (`:75`). Errors are **500** with `no-store` (`:91-101`).

### 2.4 `GET /ajax/get-location-category-events.php` (Verified)

- **Inputs:** `tab` must be `concerts`, `sports`, `theatre` or `festival`. Any other value returns `[]` (`:19-29`). `type`, `loc1` and `loc2` are free strings passed to `fetchGroupedEvents()` or `fetchLocationCategoryEvents()` in `functions.php`.
- **Response:** an array of `{id, name, date, venue, price, loc, performer, tab, defaultCategory, placeholder, edate, slug, iso, time}` (`:60-75`).
- **Fallback:** when the result is empty and `type` is set, it serves cache `home_events_<tab>` (at most 2 days old) with `X-Cache-Fallback: HIT` (`:79-89`).
- **Caching:** `public, max-age=86400` and `X-Cache: HIT`, **even for a live answer** (`:94-95`). **Inferred:** a browser can hold a location tab for up to 24 h.

### 2.5 `GET /ajax/get-suggestions.php` (Verified)

- **Inputs:** `q`, truncated to 100 characters. An empty `q` returns `[]`.
- **Data:** `getKeywordSearchResults()` → `GET /catalog/v2/suggest` (`functions.php:1819-1831`). Then one batched `getTnPerformersByIds()` call (`functions.php:1050`) for categories.
- **Response:** an array of `{type: artist|venue, name, slug, image, meta, category?}` (`:62-84`).
- **Caching:** `public, max-age=3600`. The `/suggest` server cache is also 3,600 s (`functions.php:302`).

### 2.6 `GET /ajax/keyword-search.php` (Verified)

`q` is lower-cased and truncated to 100 characters. It must be at least 2 characters, otherwise the answer is `[]`. Calls `getKeywordSearchSuggestions()` → `GET /catalog/v2/suggest` (`functions.php:1780-1790`). Any exception returns `[]` with 200. Cache header `public, max-age=3600`.

### 2.7 `GET /ajax/get-performers.php` (Verified)

`page` (1–500), `perPage` (1–100), `letter` (`A`–`Z` or `ALL`). Calls `GET /catalog/v2/performers` with `sort=text/name` and a `startswith` filter that is escaped by `tnEscapeFilterValue` (`:16-26`). Response: `{performers: [{name, uriComponent, slug, genre, image}], totalCount, currentPage, nextPage, hasMore}`. On error it returns **500** with `no-store` and `error`. The exception goes to Sentry unless it is a `SoTnUnavailable` (`:62-73`). Cache header `public, max-age=600`.

### 2.8 `GET /ajax/get-top-performers.php` (Verified)

No inputs. Reads the file cache key `top_performers` (up to 30 days old), built by `inc/top-performers.php`. It drops performers whose page now answers 404 (`soDropDeadPerformers`) and fills in stored images without resolving new ones. Response: `{concerts: [...], sports: [...], theater: [...], from: {concerts, sports, theater}}`. With no cache it returns `{}` with `no-store`. Otherwise `public, max-age=900`.

### 2.9 `GET /ajax/get-nearby-venues.php` (Verified)

`solt` and `solg` are snapped coordinates. Calls `getNearbyVenues()` → `GET /catalog/v2/venues/` (`functions.php:1680-1695`). Response: an array of `{slug, name, city, state, image}`. The header `X-So-Venue-Scope` is `near` (`max-age=86400`), `top` (fallback cache `top_venues`, `max-age=3600`) or `none` (empty `[]`, `no-store`) (`:26-43`).

### 2.10 `GET /ajax/get_ip_details.php` (Verified)

No inputs. Resolves `soClientIp()` against the local GeoLite2 file (`inc/geoip.php`). Response: `{city, state, lat, lng, source: ip|unknown, fallback: bool}`. A known city is sent with `Cache-Control: private, max-age=86400`. An unknown address gets empty fields with `no-store` (`:15-27`). No network call per lookup.

### 2.11 `GET /ajax/get-image.php` and `POST /ajax/get-images.php` (Verified)

- **Inputs:** `get-image.php` takes `artist`, `venue`, `tab` and `category` (JSON) as query parameters. `get-images.php` takes a JSON body `{"items": [{artist, venue, tab, category}]}`, using at most 40 items (`:17`).
- **Behaviour:** serve-only. These endpoints never call a third-party image source inside the request. An unknown name is queued (inserted into `images`) only when `soGuardedEntityImage()` accepts it. That requires a plausible name with 2–100 characters and no path or URL characters, a name the search vocabulary or an exact TicketNetwork `/suggest` match knows, and a per-address quota of 60 new names per hour (`soRateHit('img-new', …, 60, 3600)`) (`inc/image-guard.php:16-56`).
- **Response:** `get-image.php` returns `{success, image, credit}` with `public, max-age=600`. `get-images.php` returns `{images: [{image, credit, real, type}]}` in input order and sets no cache header.

### 2.12 `POST /ajax/resolve-images.php` (Verified)

JSON body `{"items": [{name, type: artist|team|festival|venue}]}`, at most 8 items. It looks up only entities that already have an `images` row, and resolves at most 4 per request. Two gates in the system temp directory limit it: each address may trigger a lookup once every 3 s, and the whole site may make at most 20 lookups a minute (`:16-26`). Response: `{images: [url|''], credits: [{text, full, license, source}|null]}`. Failures go to `error_log('resolve-images failed …')` (`:44`). `Cache-Control: no-store`.

### 2.13 `POST /ajax/subscribe.php` (Verified)

- **Inputs (form-encoded):** `email` (required), `fname`, `lname`, `source`, `interest_type`, `interest_id`, `interest_name`, `page`, `alert_kind` (`price` or empty), `baseline_price`, `token` (reCAPTCHA v3, action `lead` or `newsletter`), and `website` (honeypot) (`:21-25`).
- **Checks, in order** (`inc/leads-core.php:152-166`): email validation → `invalid`. Rate limits of 12 per hour per IP hash and 4 per hour per email → `rate`. reCAPTCHA `siteverify` with a score of at least 0.3 and a matching action → `recaptcha` (`inc/leads-core.php:59-84`). A token verified once is accepted again for 10 minutes through a temp-file memo. `SO_RECAPTCHA_SKIP=1` bypasses the check, but only with the placeholder secret or on a non-indexable host.
- **Honeypot:** a non-empty `website` returns a fake `success` and stores nothing (`:17-20`).
- **Duplicates:** the unique email makes the insert fail with error 1062. The handler then adds the interest to the existing lead and returns `duplicate`. **`soLeadPublic()` rewrites `duplicate` to `success` with the same message**, so the endpoint does not reveal whether an address is already on the list (`inc/leads-core.php:253-259`).
- **Status codes** (`inc/leads-core.php:265`): success 200 · invalid 400 · recaptcha 403 · rate 429 · error 500 · wrong method 405 with `Allow: POST`.
- **Response:** `{status, message}`, `Cache-Control: no-store`.
- **Side effects:** a row in `leads` (and its interests). After a new sign-up, `soLeadAfterSignup()` sends the welcome mail through Brevo SMTP and syncs the contact to Brevo. Failures are logged (`lead signup failed: …`) and never shown to the visitor.

### 2.14 `POST /ajax/vitals.php` (Verified)

Body of at most 2,048 bytes of JSON: `{p: pageType, d: mobile|desktop, c: slow-2g|2g|3g|4g, m: {LCP|CLS|INP|FCP|TTFB: {v: number, r: good|needs-improvement|poor}}}`. `p` must be one of 17 page types, and values must fall in per-metric ranges (`:19-22`, `:47-63`). Each address may send 20 reports per minute, counted in a temp file keyed by a hash of address, minute and `DB_NAME`. The address itself is not stored (`:34-45`). The endpoint inserts into `web_vitals`. It **always answers 204** with no body, including on a wrong method, invalid input or a DB error.

### 2.15 `POST /ajax/csp-report.php` (Verified)

Reads at most 8 KB of JSON and accepts both the `csp-report` format and the Reporting API format. It writes one line, `csp-report-only: <directive> blocked=<uri> page=<uri>`, to the PHP error log. Values are cut to 160 printable ASCII characters. It returns 204, or 405 for a non-POST request. Nothing is stored. Summarise the lines with `php tools/csp-report-summary.php`. See [../csp.md](../csp.md).

### 2.16 `POST /ajax/tn-order-webhook.php`: see §3.

### 2.17 `GET /ajax/health.php` (Verified)

- **Public answer** (no token): `{ok, time, commit, commitAgeSeconds}` (`:127-129`). `commit` is the first 8 characters of `.deployed-commit`.
- **Detail answer** (header `X-Health-Token` equal to `HEALTH_TOKEN` under `hash_equals`, or any CLI run; `:124-126`) adds:
  - `commitMarker` (`ok|missing|unreadable`), `deployError` (≤200 chars from `.deploy-error`)
  - `migrations`: `files`, `applied`, `pending`, `pendingNames[≤10]`, `lastAutoRun{secondsAgo, applied, error}`, `autoMigrate`
  - `ticketnetwork`: `today` (raw counters), `callsPerSecond`, `circuitOpen{events, reference}`, `pages`, `noDataRate`, `visitorPages`, `visitorNoDataRate`, `likelyHumanPages`, `likelyHumanNoDataRate`, `nonBrowserPages`, `nonBrowserLiveCalls`, `refresh`, `emptySuspectRate`, `throttled`, `overBudget`, `demand` (includes `botFamilies`), `noDataWhy`, `viaProxy`, `alert`, `bulk{enabled, fullAgeSeconds, changesAgeSeconds, events, lastError, readReady, maxAgeSeconds, servedToday}`
  - `images`: `byStatus{status: count}`, `workerLastRunSecondsAgo`, `lastRun`, `cacheWritable`, `fastcgi`, `webWorkerEnabled`
- `ok` becomes `false` when a migration is pending or `ticketnetwork.alert` is true (`:33`, `:79`). The HTTP status is always 200 and the header is `no-store`. With `HEALTH_TOKEN` unset, no web request can get the detail.

---

## 3. Order webhook and purchase verification

### 3.1 `POST /ajax/tn-order-webhook.php` (Verified in code; **Unverified** in production)

| Item | Implementation |
|---|---|
| Sender | "the order system". The payload format is **SeatOutlet's own**, not a TicketNetwork-defined format. TicketNetwork has not confirmed it can send it (`ajax/tn-order-webhook.php:2-5`, `docs/launch-checklist.md:32, 39`) |
| Method | POST only; anything else returns **405** (`:8`) |
| Body | JSON, read up to 16,384 bytes (`:12`). Fields: `order_id` (string, required), `event_id` (int), `total` (decimal string), `currency` (3 letters, default `USD`) |
| Signature | Header `X-Signature`: lower-case hex HMAC-SHA256 of the **raw body**, keyed with `TN_WEBHOOK_SECRET`. Compared with `hash_equals` (timing-safe). An empty secret or a header that is not 64 hex characters always fails (`inc/order-verify.php:63-66`) |
| Validation | `order_id` goes through `soOrderNumber()`: 4–40 characters of `[A-Za-z0-9-]` with at least one digit. `event_id` is clamped to 0–2,000,000,000. `total` goes through `soOrderAmount()`: at most 6 digits and 2 decimals, greater than 0 and at most 25,000, otherwise stored as NULL (`inc/order-verify.php:13-30`) |
| Storage | `INSERT IGNORE INTO verified_orders (order_id, event_id, total, currency, source='webhook', verified_at=UTC_TIMESTAMP())` (`inc/order-verify.php:69-78`). Migration `0051_verified_orders.sql` |
| Duplicates and replay | A repeated `order_id` is ignored by `INSERT IGNORE` and still answers **200**, so the sender stops retrying (`:4-5`). There is **no timestamp or nonce in the payload**, so a captured, correctly signed body can be replayed. Replay has no effect because the row already exists |
| Status codes | 200 `ok` · 401 bad or missing signature, or no secret · 405 wrong method · 422 unusable `order_id` · 503 no DB handle or insert failed (`:14-23`) |
| Retries | SeatOutlet does no retrying. The design relies on the sender retrying on non-2xx responses (**Inferred**) |
| Logging | The handler writes no log line on success or failure. A DB exception reaches the PHP error log and Sentry through the global handlers (**Inferred** from `CLAUDE.md`: DB errors throw) |
| Headers | `Cache-Control: no-store`, `X-Robots-Tag: noindex, nofollow`. nginx does not cache POST requests |

### 3.2 Signed return link (alternative to the webhook)

`/order-confirmation?oid=&total=&eid=&ts=&sig=` where `sig = hex(HMAC-SHA256("oid|total|eid|ts", TN_RETURN_SECRET))`. The link is honoured for 48 h, plus 5 minutes of allowed clock skew (`inc/order-verify.php:13, 44-60`). A valid link stores the order with `source='signed_return'`.

### 3.3 How `/order-confirmation` uses it (Verified)

1. The order number comes from `oid`, `orderId` or `order`. The email address is never read from the URL (`order-confirmation.php:20, 32`).
2. The Buy-click marker is a first-party cookie `so_checkout = "<unix time>.<event id>"`, set by `js/event-widget.js`. It is valid for 24 h and must match `eid` when `eid` is given (`order-confirmation.php:36-43`).
3. `soOrderDecide()` checks a signature when one is present. A bad signature is rejected and not downgraded. It then looks up `verified_orders`, rejects an event mismatch, and requires the cookie (`inc/order-verify.php:112-134`).
4. When the order is verified, `soOrderClaimPurchase()` runs an atomic `UPDATE … SET ga4_fired_at … WHERE ga4_fired_at IS NULL`, so exactly one page view fires GA4 `purchase`. Its value comes from the stored total, never from the URL. The cookie is then cleared (`order-confirmation.php:63-71`).
5. When the order is not verified, the page fires `purchase_pending`. When it is verified but was already counted, it fires `order_return`. Neither carries revenue (`order-confirmation.php:73-74`).

**Conflict:** `docs/seatics-checkout-thankyou-implementation.md:82` lists `total` and `email` as accepted parameters. The code now ignores `email` and uses `total` only inside a signed link. That document is outdated on this point.

---

## 4. Other non-page endpoints

### 4.1 `GET /robots.txt` → `robots.php` (Verified)

nginx rewrites `/robots.txt` to `robots.php` (`deploy/nginx/seatoutlet.com.vhost:140`). On a non-indexable host (`SITE_INDEXABLE` false) the file is `Disallow: /`. Otherwise it lists `SO_ROBOTS_DISALLOW` (`inc/sitemap-build.php:31`: `/admin/`, `/ajax/`, `/cache/`, `/vendor/`, `/db/`, `/tools/`, `/cron/`, `/deploy/`, `/docs/`, `/inc/`, `/search`, `/checkout`, `/newsletter`, `/unsubscribe`, `/thank-you`, `/order-confirmation`) plus `Sitemap: <HOME_URL>/sitemaps/sitemap.xml`. Header `Cache-Control: public, max-age=3600`.

### 4.2 Sitemaps (Verified)

`/sitemaps/sitemap.xml` (index) and `/sitemaps/<name>.xml` are **static files** written by `inc/sitemap-build.php`. Two things build them: `cron/build-sitemaps.php`, and the post-response hook `soSitemapMaybeRun()` (`functions.php:6984`, `inc/sitemap-build.php:413`). nginx 301-redirects `/sitemap.xml`, `/sitemaps/sitemap-index.xml` and `/sitemaps/sitemap.php` to `/sitemaps/sitemap.xml` (vhost `:141-143`). `/sitemap` (`sitemap.php`) is the human-readable HTML sitemap. Details are in [seo-content-and-analytics.md](seo-content-and-analytics.md).

### 4.3 Admin form actions (Verified; details in [security-and-access.md](security-and-access.md))

Every admin page calls `admin_require_login()` at line 3, except login, register, forgot-password, reset-password and logout. Every state change is a POST checked with `admin_csrf_verify($_POST['csrf_token'])`:

| Path | Method | CSRF check |
|---|---|---|
| `/admin/login.php`, `/admin/register.php`, `/admin/forgot-password.php`, `/admin/reset-password.php` | POST | `:9`, `:16`, `:12`, `:10` |
| `/admin/logout.php` | POST only | `:6` |
| `/admin/blog-post-form.php`, `/admin/blog-post-delete.php` | POST | `:23`, `:6` |
| `/admin/page-rule-form.php`, `/admin/page-rule-delete.php` | POST | `:21`, `:6` |
| `/admin/page-content-form.php`, `/admin/page-content-delete.php` | POST | `:23`, `:6` |
| `/admin/images-form.php`, `/admin/images-action.php` | POST | `:31`, `:6` |
| `/admin/contact-messages.php` | POST | `:8` |
| `/admin/dashboard.php`, `blog-posts.php`, `page-rules.php`, `page-content.php`, `images.php`, `lighthouse-scores.php`, `seo-scores.php`, `seo-score-detail.php` | GET (login only) | n/a |

`/admin` and `/admin/` return 302 to `/admin/dashboard.php`, and `/admin/includes/` returns 404 (vhost `:134`, `:139`).

### 4.4 Maintenance scripts over HTTP (Verified)

- **nginx** returns **404** for anything under `/docs`, `/deploy`, `/tools`, `/db`, `/cron`, `/cache`, `/vendor`, `/phpmailer`, `/inc`, `/tests` and `/node_modules`, for dot files, and for `*.md`, `*.sql`, `*.sh`, `*.yml` and other source types (vhost `:132-136`). On a server running this vhost, cron scripts cannot be reached by URL at all.
- **Defence in depth:** `inc/cli-guard.php` allows the CLI. Over HTTP it returns **403** `Forbidden` unless `CRON_TOKEN` is set and `?token=` matches under `hash_equals` (`inc/cli-guard.php:15-26`). This applies only on a server whose web rules do not block those folders.

### 4.5 Contact form POST (Verified)

- **Where:** `ticket-customer-service.php:4` and `ticket-partner-program.php:3` call `soContactRoute()`. It handles a `POST` that includes `so_contact=1` (`inc/contact.php:295-313`).
- **Fields:** `firstName`, `lastName`, `email`, `phone`, `orderId`, `subject` (`order|refund|technical|partnership|other`), `message` (10–3,000 characters), `form_token`, `recaptcha_token`, and `website` (honeypot).
- **Checks:**
  - The `Origin` or `Referer` host must be the site's own; a request with neither header passes. A stateless HMAC `form_token` must be between 3 s and 24 h old (`inc/contact.php:35-64`).
  - reCAPTCHA.
  - DB rate limits from `contact_messages`: 5 per hour per IP hash, 3 per hour per email, 1 per minute per IP, and 300 per hour site-wide (`:236-256`).
- **Stores** a row in `contact_messages`, then emails support and sends an auto-reply.
- **Response:** with `Accept: application/json` it returns JSON `{status, message, errors}` with 200 (success or spam), 422 (invalid or recaptcha), 429 (rate) or 400 (error). Otherwise it re-renders the page with the same status codes (`:300-309`).

### 4.6 `/unsubscribe` (Verified)

- **GET `?t=<token>`** unsubscribes at once and shows an undo button.
- **POST `action=resubscribe`** undoes it.
- **POST `List-Unsubscribe=One-Click`** (RFC 8058) returns `200 Unsubscribed` or `404 Unknown link` as `text/plain` (`unsubscribe.php:15-22`).

Robots `noindex, nofollow`. Not page-cached by nginx.

### 4.7 `/newsletter-email.php` (retired; Verified)

A GET returns 301 to `/`. A POST is still accepted through `soLeadSubmit()` (honeypot field `company`). It logs `legacy newsletter-email.php POST …` and answers 303 to `/thank-you`, or an HTML error with 400, 429 or 500 (`newsletter-email.php:13-51`). The file is kept until the log shows no more posts.

### 4.8 Checkout handoff (Verified)

- **`GET /checkout?eid=&tgid=&qty=&prc=`:** `eid` is an int. `tgid` keeps digits only. `qty` is clamped to 0–50. `prc` is a number rounded to cents (`checkout.php:25-28`).
- **Handoff:** the page builds `TN_CHECKOUT_URL + "/?" + tgid, qty, prc` (`checkout.php:41-44`). The default host is `https://checkout.seatoutlet.com` (`inc/constants.php:65`). That checkout is hosted by TicketNetwork and takes payment.
- SeatOutlet creates no order and takes no payment.

---

## 5. Outbound provider endpoints

### 5.1 TicketNetwork (catalog data, seat map, checkout)

Base URL `BASE_URL` defaults to `https://sandbox.tn-apis.com` (`inc/constants.php:15`). The live API is detected when `BASE_URL` matches `https://(www.)?tn-apis.com` (`inc/constants.php:19`). `WEBSITE_CONFIG_ID` defaults to 27773 on the live API and 12498 on sandbox (`inc/constants.php:16-20`). All catalog calls go through `tnRequest()` (`functions.php:604`) or `tnRequestMulti()` (`functions.php:784`).

| Endpoint | Call sites (count at this commit) | Default server cache TTL (`tnDefaultTtl`, `functions.php:297-304`) |
|---|---|---|
| `POST https://key-manager.tn-apis.com/oauth2/token` (`grant_type=client_credentials`, `CONSUMER_KEY`/`CONSUMER_SECRET`) | `functions.php:229-237` | until `expires_in` minus a buffer, minimum 60 s (`functions.php:256`) |
| `GET /catalog/v2/events` and `/catalog/v2/events/` | 41 | 600 s; 300 s with `geoFilter` |
| `GET /catalog/v2/events/search` | 2 (`functions.php:1866`) | 300 s |
| `GET /catalog/v2/events/bulk` | `cron/tn-bulk-import.php:23` (only when `TN_BULK_ENABLED=1`) | none (bulk import) |
| `GET /catalog/v2/performers` | 8 | 6 h |
| `GET /catalog/v2/venues/` | 5 | 6 h (300 s with `geoFilter`) |
| `GET /catalog/v2/suggest` | 5 | 1 h |
| `GET /catalog/v2/categories` | 2 | 6 h |
| `GET /catalog/v2/cities`, `/catalog/v2/cities/` | 3 | 6 h |
| `GET /catalog/v2/postalCodes/` | 2 | 6 h |
| Seatics MapWidget3 script `https://mapwidget3.seatics.com/js` | `event.php:35`, preconnect `header.php:172` | browser |
| Hosted checkout `TN_CHECKOUT_URL` | `checkout.php:41` | browser |

**Protection** (Verified; full detail in [../reliability.md](../reliability.md)):

- **Call budget:** a shared token bucket allows `TN_CALLS_PER_SECOND` calls, default 0.75/s, which is 45 a minute against TicketNetwork's stated 50 (`inc/tn-budget.php:179`). Crawlers have their own shares, `TN_BOT_SHARE` and `TN_TOOL_SHARE`.
- **Circuit breaker:** kept per family, `events` and `reference` (`inc/tn-budget.php:16`). It stays open 20 s after a failure and 60 s after a throttle, or for the server's `Retry-After` from 5 to 300 s (`functions.php:378-379`).
- **Stale answers when a live call fails:** event lists up to 2 h (`TN_STALE_LISTING`), stored event copies up to 24 h (`TN_LISTING_COPY_TTL`), reference data up to 14 days (`TN_STALE_ON_ERROR`) (`inc/tn-listing-copy.php:8-23`).
- Other protections: stale-while-revalidate, single-flight, and a shared OAuth token store (`TN_TOKEN_DIR`).

**API documentation:** TicketNetwork's Catalog API reference is not public. Its developer portal is the login-gated https://console.tn-apis.com ([../ticketnetwork-api.md](../ticketnetwork-api.md), line 7). The Mercury order API is not available on the current subscription: every call returns 403 "API Subscription validation failed" (`checkout.php:11-15`).

### 5.2 Other providers

| Provider | Endpoint | Caller | Trigger | Docs |
|---|---|---|---|---|
| Google reCAPTCHA v3 | `POST https://www.google.com/recaptcha/api/siteverify` | `inc/leads-core.php:66`, `inc/contact.php:81` | sign-up, contact form | https://developers.google.com/recaptcha/docs/verify |
| Brevo (contacts) | `https://api.brevo.com/v3` + `/contacts` (`api-key` header) | `inc/leads-core.php:290-300` | after a new sign-up; no-op without `BREVO_API_KEY` | https://developers.brevo.com/reference/create-contact |
| Brevo (SMTP) | `SMTP_HOST`, default `smtp-relay.brevo.com` | `inc/lead-mail.php:42` | welcome, alert and contact mails | https://developers.brevo.com |
| IndexNow | `POST https://api.indexnow.org/IndexNow` | `cron/indexnow.php:52` | cron, new event URLs, at most 500 per run | https://www.indexnow.org/documentation |
| Sentry | DSN from `SENTRY_DSN` (PHP SDK) | `functions.php:45` | errors and warnings | https://docs.sentry.io/platforms/php/ |
| Cloudflare R2 (S3 API) | `https://<AWS_ACCOUNT_ID>.r2.cloudflarestorage.com` | `functions.php:69` | image storage; public URLs on `AWS_CDN_URL` | https://developers.cloudflare.com/r2/api/s3/ |
| MaxMind GeoLite2 | `https://download.maxmind.com/geoip/databases/GeoLite2-City/download` | `cron/geoip-update.php:40` | weekly database download | https://dev.maxmind.com/geoip/updating-databases |
| Wikidata / Wikimedia Commons | `https://www.wikidata.org/w/api.php`, `https://commons.wikimedia.org/w/api.php` | `inc/images.php:546, 658`, `inc/entity-facts.php:103` | image and fact resolution | https://www.mediawiki.org/wiki/API:Main_page |
| Wikipedia | `https://en.wikipedia.org/w/api.php` | `functions.php:1539` | performer bios | https://www.mediawiki.org/wiki/API:Main_page |
| TheSportsDB | `https://www.thesportsdb.com/api/v1/json/<key>/searchteams.php`, `searchvenues.php` | `inc/images.php:701, 726` | team and venue images | https://www.thesportsdb.com/free_sports_api |
| Openverse | `https://api.openverse.org/v1/images/` | `inc/images.php:741` | festival images | https://api.openverse.org/v1/ |
| Pexels | `https://api.pexels.com/v1/search` | `inc/images.php:769` | city images (only with `PEXELS_API_KEY`) | https://www.pexels.com/api/documentation/ |
| Pixabay / Unsplash | `https://pixabay.com/api/`, `https://api.unsplash.com/search/photos` | `inc/images.php:798, 864` | image fallbacks (key-dependent) | https://pixabay.com/api/docs/ · https://unsplash.com/documentation |
| US Census geocoder | `https://geocoding.geo.census.gov/geocoder/geographies/coordinates` | `inc/counties.php:28` | `cron/resolve-counties.php` | https://geocoding.geo.census.gov/geocoder/ |
| Google Maps JS | `https://maps.googleapis.com/maps/api/js` (`GAPI_KEY`) | `footer.php:270` | browser, location picker | https://developers.google.com/maps/documentation/javascript |

Which of these keys are set on production is **Unverified**. `php tools/check-env.php --production` on the server reports whether each key is set without printing any values.

---

## 6. Sanitized examples

Hosts are `example.com`, and the ids, totals and tokens are made up.

**Autocomplete**

```http
GET /ajax/get-suggestions.php?q=adele HTTP/1.1
Host: example.com
```
```json
[{"type":"artist","name":"Adele","slug":"/artist/adele","image":"/images/concert-480.webp","meta":"Pop","category":{"path":".1859.1986.","depth":2}},
 {"type":"venue","name":"Example Arena","slug":"/venue/example-arena-austin-tx","image":"/images/venue-480.webp","meta":"Austin, TX"}]
```

**Load more**

```http
GET /ajax/load-more-events.php?page=2&perPage=20&type=all&params=%7B%22filter%22%3A%22date%2Fdate%20ge%202026-12-01%22%2C%22sort%22%3A%22date%2Fdate%22%7D HTTP/1.1
```
```json
{"events":[{"id":1234567,"text":{"name":"Example Band"},"date":{"date":"2026-12-12T20:00:00"},"so":{"slug":"example-band-austin-2026-12-12"}}],
 "html":"<div class=\"event-row\">…</div>","totalCount":57,"currentPage":2,"nextPage":3,"hasMore":true}
```
If the filter does not match an allowed shape, the answer is `{"events":[],"html":"","totalCount":0,"currentPage":2,"nextPage":null,"hasMore":false}` with `Cache-Control: no-store`.

**Sign-up**

```http
POST /ajax/subscribe.php HTTP/1.1
Content-Type: application/x-www-form-urlencoded
Accept: application/json

email=buyer%40example.com&fname=Sam&source=artist&interest_type=performer&interest_id=12345&interest_name=Example+Band&page=%2Fartist%2Fexample-band&token=<RECAPTCHA_TOKEN>&website=
```
```json
{"status":"success","message":"You are in. Watch your inbox."}
```
Other outcomes: `400 {"status":"invalid",…}`, `403 {"status":"recaptcha",…}`, `429 {"status":"rate",…}`, `500 {"status":"error",…}`.

**Health (public and detail)**

```bash
curl -s https://example.com/ajax/health.php
```
```json
{"ok":true,"time":"2026-12-01T12:00:00+00:00","commit":"64861df2","commitAgeSeconds":540}
```
```bash
curl -s -H "X-Health-Token: <HEALTH_TOKEN>" https://example.com/ajax/health.php
```
The detail answer adds `commitMarker`, `deployError`, `migrations`, `ticketnetwork` and `images` (§2.17).

**Order webhook**

```http
POST /ajax/tn-order-webhook.php HTTP/1.1
Content-Type: application/json
X-Signature: <hex HMAC-SHA256 of the exact body bytes, key TN_WEBHOOK_SECRET>

{"order_id":"SO-100234","event_id":1234567,"total":"249.50","currency":"USD"}
```
Response: `200 ok`. The same body sent again also returns `200 ok`, and no row changes.

Generating a test signature locally, with a synthetic secret and never the production value:

```bash
printf '%s' '{"order_id":"SO-100234","event_id":1234567,"total":"249.50","currency":"USD"}' | openssl dgst -sha256 -hmac 'test-secret-only' | awk '{print $2}'
```

**Vitals beacon**

```json
{"p":"event","d":"mobile","c":"4g","m":{"LCP":{"v":2310,"r":"good"},"CLS":{"v":0.02,"r":"good"}}}
```
Response: `204 No Content`, always.

**CSP report**

```json
{"csp-report":{"document-uri":"https://example.com/event/example","effective-directive":"script-src-elem","blocked-uri":"https://unknown.example.net/x.js"}}
```
Response: `204`. Error-log line: `csp-report-only: script-src-elem blocked=https://unknown.example.net/x.js page=https://example.com/event/example`.

---

## 7. Discrepancies found during this audit

1. `ajax/check-email.php` is referenced but missing: `.env.example` (reCAPTCHA section), `inc/leads-core.php:55-56` and `docs/launch-checklist.md:94` still describe it.
2. `/ajax/get-performers.php` and `/ajax/get-image.php` have no caller in the current `js/*.js` sources. They are probably dead endpoints, but this is **Unverified** because minified or cached pages may still call them.
3. `docs/seatics-checkout-thankyou-implementation.md:82` lists `total` and `email` as confirmation parameters. The code ignores `email` and trusts `total` only when it is signed (§3.3).
4. The webhook payload is SeatOutlet's own format. No evidence in the repository shows TicketNetwork sending it, and nothing shows `TN_WEBHOOK_SECRET` or `TN_RETURN_SECRET` set in production. Until that is confirmed, revenue events stay at `purchase_pending`.
5. `load-events.php` and `get-location-category-events.php` send public cache headers on failure or for 24 h. Whether nginx or browsers keep those responses on production is **Unverified**.
6. `inc/cli-guard.php` describes a `CRON_TOKEN` URL route, but the production vhost returns 404 for `/cron/` and `/db/` before PHP runs. The token route works only on hosts without these rules.
