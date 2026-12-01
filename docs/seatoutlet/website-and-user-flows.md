# Website, routes and customer journeys

Audit date: 2026-12-01 · Repository: M-anil111/seat-outlet · Commit: 64861df29d29b4d0e1871011794c129ea629614e

Evidence labels: **Verified** means read in the code or config at this commit. **Inferred** means reasoned from the code but not run. **Unverified** means it comes from existing docs or production and was not confirmed.

> **Live-site evidence.** On 2026-12-01, `https://seatoutlet.com/` returned a Cloudflare managed challenge (`HTTP 403`, `cf-mitigated: challenge`) to both `curl` and headless Chromium. `beta.seatoutlet.com` could not be reached from the audit environment. Everything below comes from the repository. Production behaviour is **Unverified** unless the repository fixes it (for example, the nginx Vhost file the docs say is pasted into CloudPanel). See [open-questions.md](open-questions.md).

Related documents: [architecture.md](architecture.md) · [api-reference.md](api-reference.md) · [seo-content-and-analytics.md](seo-content-and-analytics.md) · [security-and-access.md](security-and-access.md) · [database-and-data-flows.md](database-and-data-flows.md) · existing [../server-rewrites.md](../server-rewrites.md), [../reliability.md](../reliability.md), [../seatics-checkout-thankyou-implementation.md](../seatics-checkout-thankyou-implementation.md)

---

## 1. How a URL becomes a page

There is no framework router. Routing works in three layers (**Verified**):

1. **nginx Vhost** (`deploy/nginx/seatoutlet.com.vhost`):
   - Clean URLs are rewritten to a root PHP file with `?slug=` (and sometimes `?loc=`/`?holiday=`) (lines 122–129).
   - Repository paths are blocked with 404 (lines 132–136).
   - `/admin` goes to the dashboard (line 139), and robots and sitemap aliases are handled (lines 140–148).
   - Any other path falls through to `$uri.php` (`location @ext`, lines 187–191).
   - Unknown addresses get the branded `404.php` (`error_page 404 /404.php`, line 113).
2. **Bootstrap in `functions.php`** runs on every page that loads it:
   - `soCrawlGuardPublic()` refuses crawlers on non-indexable hosts and rate-limits each address (`functions.php:6981`).
   - `soRedirectCanonicalForm()` lowercases the path, strips a trailing slash, sends `www` to the bare domain and drops a meaningless `?page=` (`functions.php:3261-3292`, called at `functions.php:6987`).
3. **`header.php`** runs before any output:
   - `soRedirectLegacyUrl()` sends `/name.php` to `/name` and `/event?id=N` to the event slug (`functions.php:3294-3320`, called at `header.php:18`).
   - Admin page rules apply through `resolvePageRule()`. A rule with `redirect_to` redirects and exits (`header.php:39`, `functions.php:4088-4097`).
   - The event-page gate handles 404, 503, past and removed events (`header.php:67-127`).
   - Cache headers are sent (`header.php:136`).
   - The robots meta tag is written (`header.php:160`).

**Default indexability rule** (`header.php:160`, `inc/constants.php:33-38`, **Verified**). Precedence, highest first:

1. An admin page rule's `robots` value.
2. A feed-failure state (the page is then a 503, not `noindex`).
3. The page's own `$pageRobots`.
4. The host default.

The host default is `index, follow` when `SITE_INDEXABLE` is true. Otherwise it is `noindex, nofollow`. `SITE_INDEXABLE` defaults to false when `HOME_URL` contains `beta.`, `staging.`, `dev.`, `127.0.0.1` or `localhost`. On a non-indexable host, `robots.php` prints `Disallow: /` (`robots.php`, **Verified**).

Note (**Inferred**): because an admin page rule's `robots` comes first in that order, a page rule can make a page indexable even on beta. Treat page rules as content that affects every install sharing the database.

### Shared listing behaviour (applies to most listing rows below)

- **Filters:**
  - `?when=today|weekend|week|month|YYYY-MM-DD` (`LISTING_WHEN`, `functions.php:2152`; a single day up to 400 days ahead, `functions.php:2154-2172`)
  - `?sort=popular|soonest|price` (`LISTING_SORT`, `functions.php:2181`)
  - `?max=<price>` on hubs (`concert-tickets-for-sale.php:9-10`)

  A filtered or sorted variant is `noindex, follow` (`functions.php:2225-2229`, for example `concert-tickets-for-sale.php:11`). **Verified.**
- **Empty result** (the feed answered, with zero events): `noindex, follow`, and the page is left out of the sitemap:
  - `performer.php:81`
  - `category.php:115`
  - `inc/entity-listing.php:76`
  - `functions.php:5745`, `functions.php:6077`
  - `inc/discovery-pages.php:53`
  - `inc/holidays.php:202`

  Discovery and holiday pages with fewer than 3 events are also noindex (`SO_DISCOVERY_MIN`, `inc/discovery-pages.php:16`; `SO_HOLIDAY_MIN`, `inc/holidays.php:16`). County pages under `SO_SITEMAP_CITYPAGE_MIN` (3) are noindex (`inc/entity-listing.php:77`, `inc/sitemap-build.php:26`). **Verified.**
- **Feed failed** (TicketNetwork did not answer): the page serves its last good snapshot from `cache/pages/`. Without one, it answers `503` + `Retry-After: 30` with a "Live listings are loading slowly" card, and never `noindex` (`soFeedDownGate()`, `functions.php:2888-2894`; the fallback check is in `header.php:133-134`). **Verified.** Details are in [../reliability.md](../reliability.md).
- **Pagination:** `?page=N` is honoured only on `/blog` and the A–Z directories. Anywhere else it is 301-stripped (`functions.php:3276-3286`). Pages 2 and up get a "(Page N)" suffix on the title, description and H1 (`header.php:140-145`). Listing pages load further results by script from `/ajax/load-more-events.php` (`js/events-listing.js:507`). **Verified.**
- **Page cache:** public `GET` 200 pages send `Cache-Control: public, max-age=0, s-maxage=120 …` and `X-Accel-Expires: 120`. A 404 is kept 60 s. A page built without API data sends `no-store`. `/checkout`, `/order-confirmation`, `/thank-you` and `/admin*` always send `private, no-store` (`sendPageCacheHeaders()`, `functions.php:3006-3043`). nginx bypasses its page cache for admin, checkout, order, thank-you, unsubscribe, newsletter, search, cron and tools paths, and for any request carrying the `admin_session` cookie (Vhost lines 116–119). **Verified.**

---

## 2. Route inventory

Abbreviations:

- Data: **TN** = TicketNetwork Catalog API through `tnRequest()`, with file cache, snapshots and the bulk copy as fallbacks. **DB** = MariaDB/MySQL. **Static** = copy in the PHP file. **Cache** = precomputed cron output in `cache/`.
- Index: "Index" means `index, follow` on an indexable host, subject to the shared rules above.

There are 154 root `*.php` files. Their roles (**Verified** by reading each file at this commit):

| Kind | Count | Files |
|---|---|---|
| Real renderers (pages with their own logic) | ~60 | `index`, `event`, `performer`, `venue`, `city`, `state`, `country`, `county`, `category`, `search`, `blog`, `checkout`, `order-confirmation`, the hubs, the directories hub `all-artists-and-teams`, info, legal and partner pages, `sitemap`, `robots`, `unsubscribe`, `thank-you`, `city-events`, `holiday-events`, … |
| Category-by-location wrappers → `renderCategoryLocationPage()` (`functions.php:6031`) | 20 | `concert-{country,venue}`, `concerts-{city,state}`, `event-city`, `events-state`, `festivals-{city,country,state,venue}`, `sports-{city,state}`, `theater-{city,country,state,venue}`, `theatre-{city,country,state,venue}` |
| Artist-by-location wrappers → `renderArtistLocationPage()` (`functions.php:5671`) | 4 | `artist-{city,state,country,venue}` |
| Discovery wrappers → `renderCityDiscoveryPage()` (`inc/discovery-pages.php:24`) | 4 | `last-minute-tickets`, `weekend-events`, `cheap-tickets`, `best-events` |
| Holiday wrapper → `renderCityHolidayPage()` (`inc/holidays.php:172`) | 1 | `holiday-city` |
| Genre/league wrappers (set `$soGenreSlug`, `$_GET['slug']='genre-<id>'`, include `category.php`) | 22 | `alternative-concert-tickets`, `boxing-tickets`, `christmas-shows-near-me`, `classical-music-tickets`, `comedy-show-tickets`, `country-music-tickets`, `electronic-music-tickets`, `hip-hop-tickets`, `jazz-and-blues-tickets`, `las-vegas-shows-tickets`, `latin-music-tickets`, `metal-concert-tickets`, `mlb-tickets`, `mls-tickets`, `nba-tickets`, `nfl-tickets`, `nhl-tickets`, `pop-rock-concert-tickets`, `racing-tickets`, `rnb-soul-concert-tickets`, `soccer-tickets`, `tennis-tickets` |
| Directory wrappers (set `$soDirKey`, include `all-artists-and-teams.php`) | 10 | `broadway-shows`, `comedians-on-tour`, `concert-artists`, `mlb-teams`, `mls-teams`, `music-festivals-list`, `nba-teams`, `nfl-teams`, `nhl-teams`, `sports-teams` |
| Legacy 301 stubs → `inc/legacy-redirect.php` using `$LEGACY_URLS` (`inc/seo-keywords.php:134-155`) | 20 | `about-us`, `bbb`, `buyer-protection`, `cities`, `concerts`, `contact`, `deals-promotions`, `faq`, `festival`, `guarantee`, `performers`, `reviews`, `sports`, `testimonials`, `theater`, `ticketing-truths`, `tickets`, `trust`, `what-we-do`, `why-us` |
| Alias 301 stubs → `soAliasRedirect()` (`functions.php:3328-3345`) | 9 | `about`, `artists`, `contact-us`, `privacy`, `terms`, `terms-conditions`, `terms-of-service`, `terms-of-use`, `venues` |
| Other redirect stubs | 2 | `blog-post.php` (301 to `/blog/<slug>`), `sitemap-page.php` (301 to `/sitemap`) |
| Include-only / partial | 5 | `functions.php`, `header.php`, `footer.php` (guarded: 404 if requested directly), `home-personalized-picks.php` (intentionally unused), `home-teams.php` (see note) |
| Error page | 1 | `404.php` |

Note on partials (**Inferred**): `home-teams.php` is a bare HTML fragment with no include guard, and nothing in the code includes it (`grep -rn home-teams`). Under the `@ext` fallback, `/home-teams` would be served as a fragment with status 200. Recorded in [open-questions.md](open-questions.md).

### 2.1 Home

| Route | Source → renderer | Data | Index |
|---|---|---|---|
| `/` | `index.php` | Server: `cache_get('top_categories')` (`index.php:10`). Browser feeds load after render through `/ajax/get-home-feed.php` (`js/home.js:686`), `/ajax/get-top-performers.php` (`js/home.js:452`), `/ajax/get-nearby-venues.php` (`js/home.js:296`) and `/ajax/get-location-category-events.php` (`js/home.js:71`). Feed sections are `popweekend`, `lastminute`, `weekend`, `trending` and the category tabs (`index.php:63-262`). "Pick up where you left off" comes from the visitor's `localStorage` only. | Index |

### 2.2 Hubs, genres and leagues

| Route | Example | Source → renderer | Data | Index |
|---|---|---|---|---|
| `/buy-tickets-online` | — | `buy-tickets-online.php` | TN `/catalog/v2/events/` (`:9`) | Index; noindex when filtered (`:6`) |
| `/concert-tickets-for-sale`, `/game-day-tickets`, `/buy-broadway-tickets`, `/upcoming-music-festivals` | — | Each hub file, using `categoryListingParams()` → `soRenderListingPage()` (`inc/listing.php:432`) | TN events by category path | Index; noindex when filtered or when `?max=` is set |
| `/<genre>-tickets` (22 pages) | `/nfl-tickets`, `/hip-hop-tickets` | Wrapper → `category.php` with `genre-<id>` (`category.php:16-17`) | TN category + events | Index; noindex when filtered (`category.php:98`) or empty (`:115`) |
| `/category/<slug>` | `/category/example-category` | `category.php` (Vhost `:124`). Resolves through `soSlugResolve('category')` (`category.php:17`). Duplicate categories 301 to the canonical one (`:24`); other spellings and the old name-and-id form 301 (`:59`). | TN `getTnCatById` + events | Same as above. 404 when unknown (`:20`, `:52`) |

### 2.3 Entity pages

All entity pages resolve the slug through the `url_slugs` table first, then through the legacy `<words>-<id>` form (`soSlugResolve()`, `inc/slugs.php:319-349`). A non-canonical spelling 301s to the stored slug (`soRedirectToCanonicalSlug()`, `inc/entity-pages.php:62`). An unknown slug is a 404 + noindex (`renderNotFoundPage()`, `functions.php:2926-2944`). It is a 503 instead when the API failed or when the install's slug registry holds fewer than `SO_SLUG_MIN_ROWS` (default 200) rows (`inc/slugs.php:65-90`). **Verified.**

| Route | Example | Source | Data | Index |
|---|---|---|---|---|
| `/artist/<slug>` (also `/performer/<slug>`) | `/artist/example-band` | `performer.php` (Vhost `:122-123`) | TN performer (`performer.php:19`) + events; DB `get_bio`, images, FAQs | Index; noindex with zero events (`:81`); 503 on feed failure (`:80`) |
| `/venue/<slug>` | `/venue/example-arena-austin-tx` | `venue.php` (Vhost `:124`) | TN venue + events (`venue.php:13-27`) | Index; noindex empty or filtered |
| `/city/<slug>` | `/city/austin-tx` | `city.php` | TN city + events (`city.php:12-24`) | Same |
| `/state/<slug>` | `/state/texas` | `state.php` (Vhost `:125`) | TN state + events | Same |
| `/country/<slug>` | `/country/united-states-us` | `country.php` | TN country (two-letter code) + events | Same |
| `/county/<slug>` | `/county/example-county-tx` | `county.php` | DB county → city list (`soCountyInfo`), then TN events | Same; also noindex under 3 events (`inc/entity-listing.php:77`) |

### 2.4 Category by location and artist by location

| Route pattern | Example | Renderer | Notes |
|---|---|---|---|
| `/{concerts,sports,theater,festivals,events}-{city,state}/<loc>`, `/{concert,theater,festivals}-{country,venue}/<loc>`, `/events-state/<loc>` | `/theater-city/austin-tx` | `renderCategoryLocationPage()` (`functions.php:6031`) | `theatre-*` 301s to `theater-*` (`functions.php:6036-6038`). `event-city` 301s to `/city/<slug>` (`functions.php:6039-6041`). Noindex when empty (`functions.php:6077`). |
| `/artist-{city,state,country,venue}/<artist>/<loc>` | `/artist-city/example-band/austin-tx` | `renderArtistLocationPage()` (`functions.php:5671`), Vhost `:126` passes `slug` and `loc` | Noindex when empty (`functions.php:5745`) |

### 2.5 Discovery and holiday pages

| Route | Example | Renderer | Window or sort | Index |
|---|---|---|---|---|
| `/last-minute-tickets/<city>` | `/last-minute-tickets/austin-tx` | `inc/discovery-pages.php:24` | Next 7 days, soonest first | Noindex under 3 events or when filtered |
| `/weekend-events/<city>` | — | same | Friday to Sunday | same |
| `/cheap-tickets/<city>` | — | same | Lowest price first | same |
| `/best-events/<city>` | — | same | Best sellers | same |
| `/<holiday>-in-<city>` (17 holiday keys) | `/halloween-events-in-austin-tx` | `holiday-city.php` → `renderCityHolidayPage()` (`inc/holidays.php:172`), Vhost `:128` | Dates computed per year | Noindex under 3 events (`inc/holidays.php:202`) |
| `/holiday-events` | — | `holiday-events.php` | `getTopCities(150)` link hub | Index |

Holiday keys, from Vhost line 128: `christmas-shows-near-me`, `new-years-eve-events`, `valentines-day-events`, `st-patricks-day-events`, `easter-weekend-events`, `mothers-day-weekend-events`, `memorial-day-weekend-events`, `victoria-day-weekend-events`, `fathers-day-weekend-events`, `canada-day-events`, `july-4th-events`, `labor-day-weekend-events`, `labour-day-weekend-events`, `halloween-events`, `thanksgiving-weekend-events`, `canadian-thanksgiving-weekend-events`, `boxing-day-events`.

### 2.6 Event

| Route | Example | Source | Data | Index |
|---|---|---|---|---|
| `/event/<slug>` | `/event/example-band-austin-tx-2027-03-14` | `event.php` (Vhost `:124`), gate in `header.php:67-127` | TN `getTnEventById($id, true)` (`event.php:20`). Fallbacks, in order: file copy, then `tn_event_snapshot`, then `tn_bulk_events` (`functions.php:1153-1190`). DB `url_slugs` and `event_redirects`. Seat map from Seatics (external). | Index; noindex when `_metadata.hasTickets === false` (`header.php:126`, `inc/event-redirects.php:148-150`) |
| `/event?id=N`, `/event.php?id=N` | `/event?id=1234567` | `soRedirectLegacyUrl()` (`functions.php:3301-3308`) | TN | 301 to the slug; 404 for an id that does not exist |

Event slug format (**Verified**, `inc/slugs.php:241-271`): `<name words>-<city words>-<st>-<YYYY-MM-DD>`, or `-date-tbd` when the event has no date. The numeric id is **not** in the clean slug; it comes from `url_slugs`. The comment at `header.php:118` still describes a "lowercase name-id slug". That comment is stale.

### 2.7 Search, blog and directories

| Route | Source | Data | Index |
|---|---|---|---|
| `/search?q=` or `?keywordHeader=` (plus `latHeader`, `lngHeader`, `locationInputHeader`, `startInputHeader`, `endInputHeader`, `when`, `sort`, `max`) | `search.php` | TN events `q=` (`search.php:63`); typo correction from `cache/search_vocab.json` (`inc/smart.php`, `search.php:142-171`); zero-result "Popular right now" from `home_events_*` (`search.php:298`) | Always `noindex, follow` (`search.php:134`); 503 on feed failure (`:177`) |
| `/blog`, `/blog?category=&page=` | `blog.php` | DB `blog_posts` where `status='published' AND published_at <= NOW()` (`functions.php:4398-4436`) | Index |
| `/blog/<slug>` | Vhost `:129` → `blog.php` → `inc/blog-post-view.php` | DB (`getBlogPostBySlug`, `functions.php:4383-4395`); optional live event blocks (`live_search`) from TN | Index; unknown or unpublished post → 404 noindex (`inc/blog-post-view.php:10-14`) |
| `/all-artists-and-teams?letter=&page=` and 10 typed directories (`/concert-artists`, `/nfl-teams`, …) | `all-artists-and-teams.php`, `SO_DIRECTORIES` (`inc/directories.php:16`) | TN `getTnPerformers` sorted by name (`all-artists-and-teams.php:43-64`), long cache | Index |
| `/city-events` | `city-events.php` | `getTopCities(150)`, grouped by state | Index |

### 2.8 Info, legal, trust and partner pages

All of these are **Static** PHP pages. Their meta comes from `inc/page-meta.php` or `inc/seo-keywords.php` (`header.php:44-62`). Some of the copy can be overridden through `getContentBlock()` (DB `page_content_blocks`). Each is indexable unless the table says otherwise (**Verified** by grep for `$pageRobots`).

| Group | Routes | Index |
|---|---|---|
| About and trust | `/about-seat-outlet`, `/customer-testimonials`, `/seat-outlet-reviews`, `/seat-outlet-bbb`, `/ticket-buyer-protection`, `/worry-free-guarantee`, `/why-are-concert-tickets-so-expensive`, `/how-to-buy-tickets-online`, `/ticket-faq`, `/tickets-promo-code`, `/ticket-deals`, `/ticket-scanner`, `/grab-tickets-now`, `/hunt-tickets` | Index |
| Support | `/ticket-customer-service` (contact form), `/ticket-partner-program` (partnership form) | Index |
| Legal | `/terms-and-conditions`, `/privacy-policy`, `/cookie-policy`, `/policies` (the TicketNetwork policy script `tickettransaction.com`, `policies.php:17`) | Index |
| Partner and network pages | `/our-network`, `/austin-sign-masters`, `/dotbooker`, `/it-sprinkles`, `/mindshare-consulting`, `/salespeep`, `/signs-n-more`, `/viralpep`, `/wingcms` | `noindex, follow` (for example `dotbooker.php`, `our-network.php`) |
| Credits | `/image-credits` | `noindex, follow` |
| HTML sitemap | `/sitemap` (`sitemap.php`, built from `inc/menu.php` plus a hand list) | Index |

### 2.9 Transaction, account-less and utility routes

| Route | Source | Purpose | Index / cache |
|---|---|---|---|
| `/checkout?eid=&tgid=&qty=&prc=` | `checkout.php` | Branded order-review step that links on to the hosted checkout. **Not linked from the site** (see §3.4). | `noindex, nofollow` (`checkout.php:51`); `private, no-store` |
| `/order-confirmation?oid=&eid=[&total=&ts=&sig=]` | `order-confirmation.php` | Return page from the hosted checkout | `X-Robots-Tag: noindex, nofollow`, `no-store` (`order-confirmation.php:29-30`) |
| `/thank-you` | `thank-you.php` | Target of the retired `newsletter-email.php` POST (`newsletter-email.php:19`) | `noindex, follow` |
| `/unsubscribe?t=<token>` | `unsubscribe.php` | One-click unsubscribe on GET and on RFC 8058 POST; undo by `POST action=resubscribe` (`unsubscribe.php:15-29`) | `noindex, nofollow`, no cache |
| `/newsletter-email` | `newsletter-email.php` | Retired form target: GET 301s to `/`; POST still accepted and logged (`newsletter-email.php:1-17`) | n/a |
| `/robots.txt` | Vhost `:140` → `robots.php` | Per-host robots | — |
| `/sitemap.xml`, `/sitemaps/sitemap-index.xml`, `/sitemaps/sitemap.php` | Vhost `:141-143` | 301 to `/sitemaps/sitemap.xml` (static files written by `inc/sitemap-build.php` / `cron/build-sitemaps.php`) | — |
| `/404` and any unknown address | `404.php` (`soAliasRedirect()` first, then `renderNotFoundPage('Page')`) | Branded 404 | `noindex, follow`, `s-maxage=60` |
| `/sw.js`, `/offline.html`, `/manifest.webmanifest` | Static (Vhost `:146-148`) | PWA. The service worker only shows `/offline.html` when a navigation fails offline. It caches no pages, prices or assets (`sw.js:1-5`). | `no-cache` |

### 2.10 Admin (restricted)

Base path `/admin/…`. Extensionless names work through `@ext`. `/admin` and `/admin/` return 302 to `/admin/dashboard.php` (Vhost `:139`). `/admin/includes/*` returns 404 (Vhost `:134`). Every page except `login`, `register`, `forgot-password`, `reset-password` and `logout` calls `admin_require_login()` (`admin/includes/auth.php:149`). Workflows are in §5. Access control is in [security-and-access.md](security-and-access.md).

### 2.11 JSON endpoints (summary)

`/ajax/*.php` is used by the page scripts. Callers found in `js/*.js`:

| Endpoint | Caller |
|---|---|
| `get-home-feed` | `home.js:686` |
| `get-top-performers` | `home.js:452` |
| `get-nearby-venues` | `home.js:296` |
| `get-location-category-events` | `home.js:71` |
| `get-suggestions` | `search.js:62` |
| `keyword-search` | `main.js:725` |
| `get_ip_details` | `main.js:271` |
| `get-images` | `main.js:893` |
| `resolve-images` | `main.js:914` |
| `load-events` | `events-listing.js:165` |
| `load-more-events` | `events-listing.js:507` |
| `subscribe` | `lead-capture.js:35` |
| `vitals` | `vitals.js:86` |

Server-to-server and other endpoints: `csp-report` (`inc/csp.php:8`), `tn-order-webhook` (from TicketNetwork), `health`. Methods, parameters and responses are in [api-reference.md](api-reference.md).

### 2.12 Blocked paths (nginx 404)

From Vhost lines 132–136 (**Verified** in the file; whether production uses this exact file is **Unverified**):

- dot files, except `/.well-known/`
- `/docs`, `/deploy`, `/tools`, `/db`, `/cron`, `/cache`, `/vendor`, `/phpmailer`, `/inc`, `/test`, `/tests`, `/node_modules`, `/admin/includes`
- `composer.json`, `composer.lock`, `package.json`, `package-lock.json`, `CONTRIBUTING.md`, `README*`
- any `*.md|lock|example|sql|bak|old|orig|swp|log|sh|ini|dist|yml|yaml|gz|zip|tar|tgz|7z|rar|bz2|xz`

The include-only PHP files in `inc/` also return 404 themselves when requested directly (for example `inc/legacy-redirect.php:3`).

---

## 3. Customer journeys (traced through code)

```mermaid
sequenceDiagram
    autonumber
    actor V as Visitor (browser)
    participant SO as seatoutlet.com (nginx + PHP)
    participant TN as TicketNetwork Catalog API
    participant SM as Seatics MapWidget3 (mapwidget3.seatics.com)
    participant CO as Hosted checkout (TN_CHECKOUT_URL, default checkout.seatoutlet.com)
    participant GA as dataLayer / GTM

    V->>SO: GET / (home)
    SO-->>V: HTML shell (page cache 120 s)
    V->>SO: /ajax/get-home-feed.php, get-top-performers.php …
    SO->>TN: /catalog/v2/events (cached, budgeted)
    SO-->>V: JSON feeds
    V->>SO: /search?q=… or /artist/<slug>, /venue/<slug>, /city/<slug>
    SO->>TN: performer/venue/city + events
    SO-->>V: listing (filters ?when= ?sort=, "More events" via /ajax/load-more-events.php)
    V->>SO: GET /event/<slug>
    SO->>SO: url_slugs → event id; header.php gate (404 / 503 / past → 302 to artist)
    SO->>TN: /catalog/v2/events/{id} (fallback: file copy → tn_event_snapshot → tn_bulk_events)
    SO-->>V: event page + widget URL (eventId, websiteConfigId)
    V->>SM: load map script
    SM-->>V: seat map + ticket groups
    V->>GA: view_item (FinishedLoading), select_item (listing click)
    V->>V: Buy click → cookie so_checkout="<unix>.<eventId>" (24 h)
    V->>GA: begin_checkout
    V->>CO: widget deep link ?tgid=&qty=&prc= (payment, fraud check, delivery: TicketNetwork)
    CO-->>V: redirect to /order-confirmation?oid=… (configured by TicketNetwork, Unverified)
    TN-->>SO: POST /ajax/tn-order-webhook.php (signed, optional)
    V->>SO: GET /order-confirmation
    SO->>SO: soOrderDecide(): signed return or webhook row in verified_orders?
    SO-->>V: "Purchase complete" / "Order received" page
    V->>GA: purchase (verified, once per order) or purchase_pending / order_return
```

### 3.1 Discovery

- **Home feeds**: covered in §2.1. Feeds are built server-side from cached TicketNetwork calls (`ajax/get-home-feed.php:68` caches for 600 s, `:142` for 600–900 s) and from hourly cron output (`home_events_*`). The visitor's location comes from the browser (geolocation or a typed city). On the server, `/ajax/get_ip_details.php` uses MaxMind GeoLite2 (`inc/geoip.php`). **Verified.**
- **Search box**: autocomplete calls `/ajax/get-suggestions.php` (`js/search.js:62`). Recent searches and trending performers are shown from `localStorage` before typing (CONTRIBUTING.md §"Smart search"; **Unverified** in JS for this doc).
- **Search results** (`search.php`):
  - The keyword is capped at 100 characters (`:62`).
  - Sorts are `''` (best match), `soonest` and `price` (`:73-75`).
  - With zero results and a keyword, `smartAutoCorrection()` re-runs a confident single-edit correction ("Showing results for …"). Otherwise `smartDidYouMean()` offers close names (`search.php:146-171`, `inc/smart.php:71,123`).
  - Results are re-ranked by name match (`:181-182`). **Verified.**
- **Filters on listings**: `?when=`, `?sort=` and `?max=` (§1). They are plain links, and filtered views are noindex.
- **Personalization**: client-side only, in `localStorage` (recently viewed and recent searches). Nothing is sent to the server (CONTRIBUTING.md; the server side is **Verified** by the absence of cookie and session reads on public pages, `functions.php:2975-2995`).

### 3.2 Performer, venue and city pages

Each page resolves its slug (§2.3), loads the entity and the first 20 events from TicketNetwork, and renders through `soRenderEntityListing()` (`inc/entity-listing.php:60`) or the performer template. Internal links point to the event (`/event/<slug>`), venue, city and artist-by-location pages. The links are built from `url_slugs` (`soSlug()`, `inc/slugs.php:166`). **Verified.**

### 3.3 Event page

1. **Gate in `header.php:67-127`**, before output:
   - The id comes from `url_slugs` (`soSlugResolve('event')`).
   - If `event_redirects` already knows the event ended more than 7 days ago, the page 302s to the performer page with `?so_notice=event-past` without calling TicketNetwork (`header.php:72-75`, `SO_EVENT_OVER_SKIP_DAYS = 7` at `inc/event-redirects.php:140`).
   - Otherwise it calls `getTnEventById($id, true)` and branches into the states in §4.
   - A live event is 301'd to its canonical slug (`header.php:118-124`) and remembered in `event_redirects` (`soEventRemember()`, `functions.php:1133`).
2. **Render in `event.php`**:
   - If the record is a saved copy, prices are removed and the page says "Event details saved on …" (`event.php:22-23`, `:83-84`).
   - The seat-map script URL is `https://mapwidget3.seatics.com/js?eventId=<id>&websiteConfigId=<WEBSITE_CONFIG_ID>&…` (`event.php:34-35`).
   - `WEBSITE_CONFIG_ID` is chosen to match `BASE_URL`: sandbox 12498, live `WEBSITE_CONFIG_ID_LIVE` 27773 (`inc/constants.php:15-20`).
   - Ads are off on event pages (`event.php:1`).
   - A JSON block of page facts (`event.php:162-191`) feeds `js/event-widget.js` and `js/event-actions.js` (calendar file, share, "recently viewed").
3. **Seat map** (`js/event-widget.js`):
   - **Configuration**: `checkoutUrl = TN_CHECKOUT_URL` and `c3CheckoutDomain` (`:232-233`); price-ascending sort; quantity modal; review screen skipped unless `SO_PRECHECKOUT=review` (`:243-244`; `event.php:188`).
   - **Load watchdog**: if the map does not load, the visitor sees "The seat map did not load" and `widget_load_failed` fires (`:200-203`).
   - **Analytics events**: `view_item` once per page view on `FinishedLoading` (`:276-287`), `select_item` on a listing click, and `begin_checkout` on Buy (`:126-160`). These go to `window.dataLayer` (`:31-42`). See [seo-content-and-analytics.md](seo-content-and-analytics.md).
   - **Buy click**: sets the first-party cookie `so_checkout=<unix>.<eventId>` (24 h, `SameSite=Lax`, `Secure` on HTTPS) (`:127-131`). The widget then deep-links the buyer to the hosted checkout (**Inferred** from the widget's `checkoutUrl` setting; the widget's own navigation is third-party code).

### 3.4 Checkout hand-off

- **Actual path (Verified in code)**: the Seatics widget sends the buyer straight to `TN_CHECKOUT_URL` (default `https://checkout.seatoutlet.com`, `inc/constants.php:65`). That host is TicketNetwork's white-label checkout. It holds the tickets, takes payment, screens for fraud and delivers the tickets (`checkout.php:8-18`). SeatOutlet stores no card or payment data.
- **`/checkout` review page (`checkout.php`)**:
  - Validates `eid` (int), `tgid` (digits only), `qty` (0–50) and `prc` (numeric, 2 dp) (`:25-28`).
  - Loads the event live. It passes no `allowBulk`, so prices must be live (`:30`; `functions.php:1178`).
  - Shows the subtotal and "fees calculated at checkout".
  - Links to `TN_CHECKOUT_URL/?tgid=&qty=&prc=` (`:41-45`, `:94`).
  - **It is not linked from any page**: `tools/test-launch-checklist.php:25` asserts the header and footer have no `href="/checkout`, and the widget's `checkoutUrl` points at the hosted checkout. CONTRIBUTING.md describes it as the branded review step, so it is effectively dormant. **Verified** (code); whether TicketNetwork ever links to it is **Unverified**.
- **Health check**: `php tools/check-checkout-host.php` resolves DNS and sends an HTTPS HEAD to `TN_CHECKOUT_URL`. It exits 1 on failure (`tools/check-checkout-host.php:1-30`).
- **Mercury API** (self-hosted checkout) is not available on this subscription. Every `/mercury/v5` call returns 403 (`checkout.php:12-14`; **Unverified** at runtime).

### 3.5 Confirmation

`/order-confirmation` (`order-confirmation.php`) is where TicketNetwork's post-purchase redirect is expected to land. The redirect is configured per website config on TicketNetwork's side (`order-confirmation.php:8`; **Unverified**).

- **Parameters**: `oid` | `orderId` | `order`, plus `eid`. `total`, `ts` and `sig` are honoured only with a valid signature (`:24`, `:32-34`).
- **Display state**:
  - `complete` when the order number is plausible **and** the `so_checkout` cookie is under 24 h old and matches the event.
  - `received` when there is an order number without that.
  - `neutral` otherwise (`:36-45`).
- **Revenue**: `soOrderDecide()` (`inc/order-verify.php:112`) marks an order verified only through one of:
  - a signed return link (`TN_RETURN_SECRET`), or
  - a prior webhook row in `verified_orders` (from `/ajax/tn-order-webhook.php`, `TN_WEBHOOK_SECRET`).

  A verified order fires GA4 `purchase` once, through an atomic claim (`soOrderClaimPurchase()`, `inc/order-verify.php:92`). The value is the **verified** total. The `so_checkout` cookie is cleared afterwards (`order-confirmation.php:63-71`). An unverified return fires `purchase_pending`; an already-counted one fires `order_return` (`:72-74`). The e-mail address is never read from the URL (`:20`). **Verified.** Without the secrets configured, every return stays pending (`:21-22`). Whether production has them is **Unverified**.
- **Cross-sell**: other dates for the same performer, then cached home feeds (`:76-98`).

### 3.6 Support

- **Contact form** (`inc/contact.php`), used on `/ticket-customer-service` (support) and `/ticket-partner-program` (partnership). The POST handler runs these steps in order (`inc/contact.php:11-14`):
  1. same-origin check
  2. signed stateless form token
  3. honeypot
  4. validation
  5. server-side reCAPTCHA v3
  6. rate limit
  7. `INSERT` into `contact_messages`
  8. e-mail to support (`CONTACT_TO`, default `support@seatoutlet.com`) through Brevo SMTP
  9. auto-reply to the sender

  The message is stored before any e-mail is sent. Staff work the messages in Admin → Contact messages (§5).
- **Self-service content**: `/ticket-faq`, `/worry-free-guarantee`, `/ticket-buyer-protection`, `/policies` (TicketNetwork policy script) and the event-page FAQ (`event.php:207-208`, which states the refund policy for cancellations).
- **Order issues**: the policies page points buyers to `support@seatoutlet.com` (`policies.php:22`). SeatOutlet has no order lookup; orders live in TicketNetwork's system. **Verified** (no order table besides `verified_orders`; see [database-and-data-flows.md](database-and-data-flows.md)).
- **Sign-ups and alerts**: `soLeadForm()` posts to `/ajax/subscribe.php` (`js/lead-capture.js:35`). Unsubscribing uses `/unsubscribe?t=` (§2.9).

---

## 4. Event states: what the code does

| State | Detection | Response | Source |
|---|---|---|---|
| **Unknown slug** (not in `url_slugs`, no legacy `-<id>`) | `soSlugResolve()` returns null | 404 + `noindex, follow` and the branded not-found block. 503 instead when the slug registry has fewer than 200 event rows. | `event.php:9-17`; `header.php:105-111`; `inc/slugs.php:65-90` |
| **Removed from catalog**, with a known performer or category | `tnEntityDefinitelyMissing()` (TicketNetwork says "not found"), or the bulk copy shows it gone (`tnBulkEventGone()`, `inc/tn-bulk-read.php:179`) | Redirect to `/artist/<slug>?so_notice=event-gone`: **301** when the performer is known, **302** for a category hub. Stored copies are deleted (`tnForgetEventCopies()`). | `header.php:93-103`; `functions.php:1116-1130`, `:1158`; `inc/event-redirects.php:99-106` |
| **Removed, nothing remembered** | same | 404 + noindex | `header.php:102-111` |
| **Past / expired** (started more than 6 h ago) | `soEventIsOver()` on the live record; or `event_redirects.event_date` more than 30 h past midnight (`soEventKnownOver()`) | **302** to the performer page (or category hub) with `?so_notice=event-past`. After 7 days, no TicketNetwork call is made. | `functions.php:1146-1151`; `inc/event-redirects.php:115-140`; `header.php:72-82`, `:112-116` |
| **No tickets listed** (`_metadata.hasTickets === false`) | `soEventHasNoInventory()` | Page renders (seat-map frame plus a "notify me" form), with `noindex, follow` until tickets appear | `inc/event-redirects.php:148-150`; `header.php:126` |
| **Sold out / no ticket groups in the map** | Widget `noTicketsHandler`, or `FinishedLoading` with `numTicketGroups === 0` | "Tickets are not available" state; dataLayer `no_inventory` | `js/event-widget.js:271`, `:280` |
| **Map says "no event" but the catalog lists tickets** | `noEventHandler` with `hasTickets && tickets > 0` | "The seat map is not ready for this event yet". One automatic reload (guarded by `sessionStorage`); dataLayer `widget_no_event_but_listed`. | `js/event-widget.js:255-270` |
| **Canceled / postponed / rescheduled** | TicketNetwork `scheduleStatus` | **Only** maps to schema.org `eventStatus` (`EventCancelled`, `EventPostponed`, `EventRescheduled`) in structured data. No visible banner, no redirect and no noindex. | `functions.php:4625-4632`, used at `:4735` |
| **TicketNetwork down or throttled** | `tnEntityUnavailable()` | Saved copy (file copy, then `tn_event_snapshot`, then `tn_bulk_events`) when under 24 h old, with prices hidden. Otherwise the page snapshot. Otherwise **503** + `Retry-After: 30`, without noindex. | `functions.php:1164-1190`; `header.php:87-92`; `event.php:22-28` |
| **Notice on the destination page** | `?so_notice=event-past|event-gone` | Dismissible status banner. The parameter is removed from the URL with `history.replaceState`. | `inc/event-notice.php:10-22`; `header.php:480` |

Notes:

- Home-feed structured data always uses `EventScheduled` (`inc/seo.php:121`). **Verified.**
- The "canceled" handling for buyers (refund) belongs to TicketNetwork's checkout and the guarantee policy, not to SeatOutlet code (**Inferred** from `event.php:207-208` and `checkout.php:8-18`).
- `event_redirects` gets rows from page visits, performer-page listings and the bulk importer (`inc/event-redirects.php:3-10`).

---

## 5. Admin and CMS workflows

Sign-in and session security are covered in [security-and-access.md](security-and-access.md). Every state change below is a POST checked by `admin_csrf_verify()`. Deletes are POST-only (for example `admin/blog-post-delete.php:6`). **Verified.**

| Workflow | Steps | Writes | Effect on the site |
|---|---|---|---|
| **First admin** | `/admin/register` works only while `admin_users` is empty (`admin_registration_is_open()`, `admin/includes/auth.php:170`). Fill in name, e-mail and password. | `INSERT admin_users` (`admin/register.php:38`) | Later admins need a manual DB insert (CONTRIBUTING.md) |
| **Sign in / out** | `/admin/login` (POST + CSRF); sign-out is a POST to `/admin/logout` (`admin/logout.php:6`) | session in `admin_session` | nginx bypasses the page cache for that cookie (Vhost `:119`) |
| **Forgot / reset password** | `/admin/forgot-password` → e-mail with a link valid 30 min; older links are invalidated → `/admin/reset-password?token=` | `admin_password_resets` (`forgot-password.php:24-36`), `admin_users.password` (`reset-password.php:23-30`) | Needs SMTP; without it the mail is skipped and logged |
| **Blog post** | Admin → Blog posts → Add/Edit (`blog-post-form.php`). Fields: title, slug (auto if empty; must be unique), content (required), excerpt, focus keyword, meta title/description, category, author, featured image + alt, `live_search` (live event block), status `draft`/`published`, `published_at`. Save → `saveBlogPost()` (`functions.php:4448`). | `blog_posts` | Visible at `/blog/<slug>` only when `status='published'` and `published_at <= NOW()` (scheduling works through a future date). Delete with POST `blog-post-delete`. |
| **Page rules** (per-URL SEO overrides) | Admin → Page rules → form (`page-rule-form.php`). Fields: `url_path`, meta title/description, canonical URL, robots, schema JSON, focus keyword, `redirect_to` + `redirect_code`, `is_active`. Save → `savePageRule()` (`functions.php:3994`). | `page_rules` | Applied on every request by `resolvePageRule()` (`header.php:39`). A redirect rule exits immediately. Robots override the page and host defaults (§1). APCu-cached when available. |
| **Page content blocks** | Admin → Page content → form (`page-content-form.php`): `page_path`, `block_key`, label, content HTML. | `page_content_blocks` | Pages that call `getContentBlock($path, $key, $default)` (`functions.php:4116`) show the stored HTML instead of the default. The editable blocks are listed in `getContentBlockRegistry()` (`:4163`). Cached 60 s (`CONTENT_BLOCK_CACHE_TTL`). Classes typed into blocks must be safelisted for PurgeCSS (CONTRIBUTING.md). |
| **Images** | Admin → Images lists every entity image with its status, source, license and credit. Upload or paste a replacement (`images-form.php`: entity type and name, image file or URL, license, attribution; stored as `manual`). "Re-resolve" one image or a batch sends it back to `pending` (`images-action.php:19`, `:36`). | `images` | Shown on entity cards and pages. `cron/resolve-images.php` re-resolves pending rows. |
| **Contact messages** | Admin → Contact messages lists the stored form submissions; mark handled or reopen (`contact-messages.php:8-11`) | `contact_messages.status` | Internal only |
| **SEO scores** | Admin → SEO scores (`seo-scores.php`, `seo-score-detail.php`) scores pages that have a focus keyword (page rules plus the plan in `inc/seo-keywords.php`) with the site's own engine | none (reads, self-fetches pages) | Read-only report |
| **Lighthouse scores** | Admin → Lighthouse (`lighthouse-scores.php`) shows `data/lighthouse-scores.json`, committed by `.github/workflows/lighthouse.yml` | none | Read-only report |
| **Dashboard** | `/admin/dashboard.php` | none | Overview |

Not in the admin (**Verified** by the absence of such pages): there are no event, performer, venue, price or order management screens. TicketNetwork owns that data. Static page copy outside content blocks, focus keywords in `inc/seo-keywords.php`, and the `inc/seo-copy/*.php` guides change only through code (CONTRIBUTING.md).

---

## 6. Dynamic URL patterns with synthetic examples

| Pattern | Example | Rewritten to |
|---|---|---|
| `/artist/<performer>` | `/artist/example-band` | `performer.php?slug=example-band` |
| `/performer/<performer>` | `/performer/example-band` | same |
| `/event/<name>-<city>-<st>-<date>` | `/event/example-band-austin-tx-2027-03-14` | `event.php?slug=…` |
| `/venue/<venue>[-<place>]` | `/venue/example-arena-austin-tx` | `venue.php?slug=…` |
| `/city/<city>-<st>` | `/city/austin-tx` | `city.php?slug=austin-tx` |
| `/state/<state>` | `/state/texas` | `state.php?slug=texas` |
| `/country/<country>` | `/country/canada` | `country.php?slug=canada` |
| `/county/<county>` | `/county/example-county-tx` | `county.php?slug=…` |
| `/category/<category>` | `/category/example-category` | `category.php?slug=…` |
| `/<kind>-<dimension>/<loc>` | `/concerts-city/austin-tx`, `/sports-state/texas`, `/theater-venue/example-theatre` | `<kind>-<dimension>.php?slug=…` |
| `/artist-<dimension>/<performer>/<loc>` | `/artist-city/example-band/austin-tx` | `artist-city.php?slug=example-band&loc=austin-tx` |
| `/<discovery>/<city>` | `/weekend-events/austin-tx` | `weekend-events.php?slug=austin-tx` |
| `/<holiday>-in-<city>` | `/july-4th-events-in-austin-tx` | `holiday-city.php?holiday=july-4th-events&slug=austin-tx` |
| `/blog/<post>` | `/blog/example-ticket-guide` | `blog.php?slug=example-ticket-guide` |
| Legacy name-and-id forms | `/artist/example-band-1234`, `/event/example-band-1234567` | resolved by id, then 301 to the stored slug |
| Legacy query form | `/event?id=1234567` | 301 to `/event/<slug>` |
| Any `/page.php` | `/ticket-faq.php` | 301 to `/ticket-faq` |
| Filters | `/city/austin-tx?when=weekend&sort=price` | same page, `noindex, follow` |

Slug storage, uniqueness suffixes (`-2` … `-30`) and the `url_slugs` schema are described in [database-and-data-flows.md](database-and-data-flows.md). Slugs are created the first time a link to an entity is rendered (`inc/slugs.php:166-230`).
