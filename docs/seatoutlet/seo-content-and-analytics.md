# SEO, Content Publishing and Analytics

Audit date: 2026-12-01 · Repository: M-anil111/seat-outlet · Commit: 64861df29d29b4d0e1871011794c129ea629614e

Legend: **Verified**: read in the code or config at this commit. **Inferred**: concluded from code without running it. **Unverified**: not confirmed against production.

> **Production status.** On 2026-12-01, `https://seatoutlet.com/`, `/robots.txt` and `/sitemaps/sitemap.xml` returned a Cloudflare managed challenge (`HTTP 403`, `cf-mitigated: challenge`, `server: cloudflare`) to both `curl` and headless Chromium from this audit environment. Every statement about live output on this page therefore describes what the code produces. Whether Googlebot and Bingbot also receive the challenge is **Unverified** and is the highest-priority SEO question ([open-questions.md](open-questions.md)). It also contradicts [../production-safeguards.md](../production-safeguards.md), which says the apex record is "DNS only" with no Cloudflare proxy.

Related: [website-and-user-flows.md](website-and-user-flows.md) (routes), [architecture.md](architecture.md), [integrations-and-jobs.md](integrations-and-jobs.md) (crons), [security-and-access.md](security-and-access.md) (consent, cookies). Older planning notes live in [../seo/](../seo/) (`keyword-strategy.md`, `keyword-master-list.md`, `page-spec.md`, `titles-and-metas.md`, `sitemap-requirements.md`, `dynamic-pages-and-blog-plan.md`, `directories.md`, `top-15-pages.md`). Treat those as design intent: where they differ from the code, the code wins. Also relevant: [../server-rewrites.md](../server-rewrites.md), [../reliability.md](../reliability.md), [../adsense-readiness.md](../adsense-readiness.md), [../csp.md](../csp.md).

---

## 1. URL patterns and canonical form

### 1.1 Clean addresses (Verified)

nginx maps clean paths to PHP templates in `deploy/nginx/seatoutlet.com.vhost:122-129`. Anything else with no file falls through to `/<path>.php` (`deploy/nginx/seatoutlet.com.vhost:187-191`).

| Pattern | Example (synthetic) | Template |
|---|---|---|
| `/artist/<slug>` (also `/performer/<slug>`) | `/artist/example-band` | `performer.php` |
| `/event/<slug>` | `/event/example-band-austin-tx-2027-03-14` | `event.php` |
| `/venue/<slug>`, `/city/<slug>`, `/category/<slug>`, `/county/<slug>` | `/city/austin-tx` | `<type>.php` |
| `/<family>/<slug>` for `concerts-city`, `theater-state`, `sports-city`, `festivals-venue`, `state`, `country`, and the other families in `:125` | `/concerts-city/austin-tx` | `<family>.php` |
| `/artist-city|artist-state|artist-country|artist-venue/<artist>/<loc>` | `/artist-city/example-band/austin-tx` | `artist-city.php` and the matching twins |
| `/last-minute-tickets|weekend-events|cheap-tickets|best-events/<slug>` | `/weekend-events/austin-tx` | discovery pages |
| `/<holiday>-in-<city>` (17 holidays, `:128`) | `/halloween-events-in-austin-tx` | `holiday-city.php` |
| `/blog/<slug>` | `/blog/example-post` | `blog.php` |

Slugs carry no TicketNetwork id. `inc/slugs.php:4-28` documents the registry. Table `url_slugs` (migration `0042`) stores one slug per entity, set the first time the site links to it and never changed afterwards. `soSlug()` builds a slug (`inc/slugs.php:166`) and `soSlugResolve()` reads one back (`inc/slugs.php:319`). The resolver also accepts the old `name-<id>` form, and the page then answers 301 to the clean slug. Event slugs come from `soEventSlug()` (`inc/slugs.php:260`). CI runs `tools/check-url-slugs.php` (`.github/workflows/ci.yml:178`), which fails on hand-built slugs or ids printed into template URLs.

### 1.2 Canonicalisation redirects (Verified)

These run in the bootstrap (`functions.php:6987-6988`) and in `header.php:16-17`:

| Rule | Code | Status |
|---|---|---|
| `www.` host → bare host. Only the request's own `Host` is used; `X-Forwarded-Host` is ignored | `functions.php:3212` (`soRedirectWwwHost`), vhost `:100` | 301 |
| Trailing slash removed and path lower-cased. Static files, `/ajax`, `/admin`, `/sitemaps`, `/checkout`, `/order-confirmation` and `/thank-you` are skipped | `functions.php:3261` (`soRedirectCanonicalForm`) | 301, query string kept |
| `?page=N` dropped except on `/blog`, `/all-artists-and-teams` and the A–Z directories (`SO_DIRECTORIES`) | same function | 301 |
| `/name.php` → `/name`; `/event.php?id=N` or `/event?id=N` → `/event/<slug>` (404 if the id does not exist) | `functions.php:3294` (`soRedirectLegacyUrl`) | 301 / 404 |
| Event slug spelled differently from the canonical one → canonical | `header.php:118-124` | 301 |
| Renamed hub and info pages, for example `/concerts` → `/concert-tickets-for-sale` (20 entries) | `$LEGACY_URLS` in `inc/seo-keywords.php:134-155`, served by 2-line stubs via `inc/legacy-redirect.php` | 301, query string kept |
| Commonly guessed addresses (`terms-of-use.php`, `venues.php`, …) | `soAliasRedirect()` `functions.php:3328` | 301 |
| Admin page-rule redirect for an exact path | `resolvePageRule()` `functions.php:4088` | the rule's code (default 301) |
| `/sitemap.xml`, `/sitemaps/sitemap-index.xml`, `/sitemaps/sitemap.php` → `/sitemaps/sitemap.xml`; `/sitemap-page` → `/sitemap` | vhost `:141-144`, `sitemap-page.php` | 301 |

The `soPublicCanonical()` output filter (`functions.php:3242`) rewrites `<link rel="canonical">` and `og:url` to `SO_PUBLIC_ORIGIN` (default `https://seatoutlet.com`, `inc/constants.php:26`) whatever host served the page. It adds the trailing slash on the home page and wraps the body in Cloudflare `email_off` comments.

---

## 2. Titles, descriptions and headings

### 2.1 Precedence, highest first (Verified)

1. **Admin page rule** (`page_rules` table). Its `meta_title`, `meta_description`, `canonical_url`, `schema_json` and `robots` replace everything else (`header.php:229-241`, `:160`). Admin form fields: `url_path`, `meta_title`, `meta_description`, `canonical_url`, `robots`, `schema_json`, `focus_keyword`, `redirect_to`, `redirect_code`, `is_active` (`admin/page-rule-form.php`).
2. **Keyword plan** `$SEO_PLAN` in `inc/seo-keywords.php:27` (about 50 static pages). Each entry sets keyword, title, description and canonical (`header.php:53-63`, `soSeoPlan()` `functions.php:3090`). CI rule `tools/check-seo-titles.php` (`ci.yml:45`): titles of 59 characters or fewer including the brand, no pipes, dashes or colons; descriptions of 120 to 155 characters.
3. **Page-set variables.** A template sets `$pageMetaTitle`, `$pageMetaDescription`, `$pageCanonicalUrl`, `$pageOgImage` and `$pageJsonLdNodes` before including `header.php`. Entity pages build theirs from TicketNetwork data, using wording from `inc/page-spec.php` (event and artist-in-location pages, `inc/page-spec.php:4-15`) and `inc/seo-category.php`.
4. **Static fallback table** `inc/page-meta.php` (`header.php:42-51`).
5. **Per-type includes**: `inc/seo.php` (home), `inc/seo-tickets.php`, `inc/seo-event.php` (`header.php:290-296`).
6. **Generic fallback**: a mechanical title and a self-referencing canonical (`header.php:302-323`).

Clamping: titles go through `seoClampTitle()` with a maximum of 59 by default (`header.php:144`; `SO_TITLE_MAX` is 65 and `SO_TITLE_BRAND` is " at Seat Outlet", `inc/title.php:14,24`). Descriptions go through `seoClampDescription()` at 155 characters (`functions.php`, `soMetaFit` / `seoClampDescription`). Page 2 and later of a listing get a page tag in the title, description and H1 (`header.php:139-145`, `soPageTagH1`).

Open Graph and Twitter tags are emitted alongside (`header.php:259-273`). The default image is `/images/seatoutlet-share-1200x630.jpg`. No `hreflang` is emitted anywhere (Verified by grep).

### 2.2 One H1 per page (Verified)

`header.php:339` reads `KEYWORD_H1` (on unless set to `0`). The header prints the focus keyword in a strip (`<h1 class="so-keyword-h1">`). The `soSingleH1()` output filter (`functions.php:3144`) turns the strip into a `<p>` when the template has a real title, promotes the first hero `<h2>` when it has none, and demotes any further `<h1>` to `<h2 class="h1">`. Event pages have no strip and keep their own H1.

### 2.3 SEO copy blocks (Verified)

`soSeoCopy('<key>')` (`functions.php:3060`) prints `inc/seo-copy/<key>.php` above the footer: guide copy, images and an FAQ. There are 37 copy files at this commit. `soInjectFaqSchema()` (`functions.php:5020`, called from `soSingleMain` in `inc/consent.php`) builds `FAQPage` data from the FAQ shown on the page.

---

## 3. Robots and indexing

### 3.1 Host-level (Verified)

- `SITE_INDEXABLE` (`inc/constants.php:35-38`): an explicit `SITE_INDEXABLE=1/0` wins. Otherwise a `HOME_URL` containing `beta.`, `staging.`, `dev.`, `127.0.0.1` or `localhost` is not indexable. A non-indexable host gets `noindex, nofollow` on every page (`header.php:160`).
- `/robots.txt` is rewritten to `robots.php` (vhost `:140`). On a non-indexable host it prints `Disallow: /`. Otherwise it prints `SO_ROBOTS_DISALLOW` (`inc/sitemap-build.php:31`: `/admin/`, `/ajax/`, `/cache/`, `/vendor/`, `/db/`, `/tools/`, `/cron/`, `/deploy/`, `/docs/`, `/inc/`, `/search`, `/checkout`, `/newsletter`, `/unsubscribe`, `/thank-you`, `/order-confirmation`) and `Sitemap: <HOME_URL>/sitemaps/sitemap.xml` (`robots.php:20-31`).
- `X-Robots-Tag: noindex, nofollow` is sent on `/ajax`, `/admin`, `/cron`, `/tools`, `/checkout`, `/newsletter`, `/unsubscribe`, `/order-confirmation` and `/thank-you` (`soNoindexPrivatePaths()` `functions.php:3226`; also `order-confirmation.php`).
- Repository paths (`/docs`, `/db`, `/vendor`, dot files, `*.md`, `*.sql` and so on) return 404 at nginx (vhost `:132-136`).

### 3.2 Page-level `noindex, follow` (Verified)

| Case | Where |
|---|---|
| Filtered or sorted listing (`?when=`, `?sort=`) | hubs such as `concert-tickets-for-sale.php:11`; `category.php:98`; `inc/entity-listing.php:76`; `inc/discovery-pages.php:53`; `inc/holidays.php:202` |
| Listing with zero results (a real empty answer) | `performer.php:81`, `category.php:115`, `inc/entity-listing.php:76`, `functions.php:5745,6077` |
| County page with fewer than 3 events | `inc/entity-listing.php:77` |
| Event page with `_metadata.hasTickets === false` | `header.php:126`, `soEventHasNoInventory()` `inc/event-redirects.php:148` |
| 404 pages | `renderNotFoundPage()` `functions.php:2935`; `header.php:110`; `inc/blog-post-view.php:14` |
| Search, checkout, thank-you, unsubscribe, order confirmation (`nofollow` on some) | `search.php:134`, `checkout.php:51`, `thank-you.php:7`, `unsubscribe.php:32`, `order-confirmation.php:114` |
| Thin partner pages and image credits | `dotbooker.php:6`, `salespeep.php:6`, `wingcms.php:6`, `our-network.php:82`, `image-credits.php:12`, and others |

**API failure is never `noindex`** (Verified). `soFeedDownGate()` (`functions.php:2888`) and `renderUnavailablePage()` (`functions.php:2907`) first serve the last good page snapshot as a 200 with `X-Page-Snapshot: stale` (`soSnapshotServe()` `functions.php:3456`, kept up to 14 days, `SO_SNAPSHOT_MAX_AGE` `:3413`). With no snapshot they answer **503 + `Retry-After: 30`** without noindex. A feed failure also overrides a page's own "0 results" noindex (`header.php:160`).

> **Conflict:** [../reliability.md](../reliability.md) says "Empty categories and empty location pages are indexable again". The code at this commit noindexes zero-result listing pages (rows above).

### 3.3 Crawler controls that affect SEO (Verified, settings Unverified)

- **Crawl guard:** `inc/crawl-guard.php` allows `SO_RL_PER_MIN` page requests per address per minute (default 120; search bots get 3×) before answering 429.
- **Crawler refusal:** only when `SO_REFUSE_CRAWLERS=1` and the host is not indexable (`inc/crawl-guard.php:115-121`). Intended for beta only.
- **TicketNetwork budget for crawlers:** search engines share `TN_BOT_SHARE` (default 0.35) and SEO tools `TN_TOOL_SHARE` (default 0.10) of the call budget (`inc/tn-budget.php`; details in [../reliability.md](../reliability.md)). A crawler over its share gets a stored copy or a 503.
- **Cloudflare challenge:** applies in front of all of the above on production (observed 2026-12-01). Its rule set is not in the repository.

---

## 4. Structured data (JSON-LD)

All JSON-LD is printed by `outputJsonLdGraph()` (`functions.php:5051`), by `event.php:374` (event FAQ) or by an admin `schema_json` override (`header.php:240`). `soCompletePageGraph()` (`functions.php:4967`) adds the baseline `Organization` (`buildOrganizationSchema` `:4784`), `WebSite` with `SearchAction` (`:4817`), `WebPage` and `BreadcrumbList` to every page that sets `$pageMetaTitle` (`header.php:276-300`).

| Schema | Built by | Emitted on |
|---|---|---|
| `Event` subtype (`MusicEvent`, `SportsEvent`, `TheaterEvent`, `ComedyEvent`, `Festival`) with `Place`, `PostalAddress`, `GeoCoordinates`, `Offer`/`AggregateOffer`, `eventStatus`, `eventAttendanceMode` | `soEventNode()` `functions.php:4701` | event page (`inc/seo-event.php:141-148`), performer page, listings |
| `eventStatus` mapping from TicketNetwork `scheduleStatus` (Cancelled, Postponed, Rescheduled, else Scheduled) | `soEventStatusUrl()` `functions.php:4626-4632` | wherever an Event node is emitted |
| `Offer` only from a real price, never defaulted | `seoOffer()` `functions.php:2763`; `soEventHasOffer()` `:4696` | An event with no price gets **no** Event markup (`inc/seo-event.php:147-148`, `soEventItemList` `:4615`) |
| `ItemList` of up to 20 priced events | `soEventItemList()` `functions.php:4606` | hubs (`buy-tickets-online.php:13`, `concert-tickets-for-sale.php:18`, `game-day-tickets.php:18`, `buy-broadway-tickets.php:18`, `upcoming-music-festivals.php:18`), `category.php:117`, artist-in-location (`functions.php:5787`) |
| `ItemPage` + `BreadcrumbList` (Home › hub › performer › event) | `inc/seo-event.php:150-186` | event page |
| Performer (`MusicGroup`, `SportsTeam`, `TheaterGroup`, `Person` for comedy, `PerformingGroup`) + Events + breadcrumbs | `buildPerformerPageJsonLd()` `functions.php:994`, `soPerformerSchemaType()` | `/artist/<slug>` |
| `FAQPage` | `buildFaqPageSchema()` `functions.php:4879`; `soInjectFaqSchema()` `:5020` | performer (`performer.php:123`), category (`category.php:92`), location pages (`functions.php:5786,6115`), event (`event.php:210,374`), seo-copy FAQs |
| `Article` / `BlogPosting` | `buildArticleSchema()` `functions.php:4905` | blog posts |
| `Organization` / `WebSite` / `SearchAction` | `inc/seo.php` | home page |

Rich-result eligibility in Google Search Console is **Unverified** (no Search Console access).

---

## 5. XML sitemaps and IndexNow

### 5.1 Build (Verified)

`inc/sitemap-build.php:4-20` describes the design. The output is a sitemap **index** at `/sitemaps/sitemap.xml` (`soSitemapIndexUrl()` `:88`) pointing at typed chunk files in `<docroot>/sitemaps/`, which nginx serves as static files.

| File group | Contents | Filter |
|---|---|---|
| `pages-N.xml` | Static pages found by scanning the web root (`soSitemapStaticPaths()` `:48`), `/`, `/blog`, published blog posts (`published_at <= now`), top categories and hub sub-categories | Pages that read a slug, redirect, or set their own noindex are excluded. Categories with no events are dropped when the bulk catalog is fresh (`:288-301`) |
| `events-N.xml` | Every upcoming US event with tickets | Past-dated slugs dropped (`:318`) |
| `performers-N.xml`, `venues-N.xml`, `cities-N.xml` | Entities seen on those events; city pages per kind (`/concerts-city/…`) with 3 or more events | Dead performers (`soDeadPerformerIds`) and zero-result pages seen in the last 14 days (`soZeroPages()` `inc/entity-pages.php:121`) excluded |
| `holiday-events-N.xml` | `/<holiday>-in-<city>` pages with 3 or more events | `SO_SITEMAP_CITYPAGE_MIN = 3` (`:26`) |
| `counties-N.xml` | `/county/<slug>` with 3 or more events across its cities | Needs `city_counties` (migration `0044`) |

Limits: 5,000 URLs per file (`:22`). The crawl reads 200 events per API request, at most 250 requests, with a 0.7 s pause between them (`:23-25`). `<lastmod>` is TicketNetwork's update time. A new cycle starts every 6 hours on an indexable host and every 24 hours otherwise (`soSitemapRebuildAfter()` `:122`). Files are written atomically. `sitemap.xsl` styles them in the browser (served as `text/xsl`, vhost `:145`).

Builders (both share `cache/sitemap.lock`):
- **Web worker:** `soSitemapMaybeRun()` (`:413`) runs a 25-second slice after a public GET at most once a minute. It stands down while the cron's heartbeat is under 7 hours old or the server is busy. Disable it with `SITEMAP_WEB_WORKER=0`.
- **Cron:** `php cron/build-sitemaps.php [--force|--status]` (`cron/build-sitemaps.php:7-30`) runs for up to 15 minutes.

The human sitemap `/sitemap` (`sitemap.php`) is built from the menu, blog categories and the same static-path scan.

CI check: `tools/check-sitemap-pages.php` (`ci.yml:173`) fails when the static scan returns a non-page.

### 5.2 IndexNow (Verified code, Unverified deployment)

`cron/indexnow.php` sends up to 500 newly seen event URLs per run to `https://api.indexnow.org/IndexNow` (Bing, Yandex and other participants; Google does not take part). It needs `SO_INDEXNOW_KEY` and runs only on an indexable host. It writes the key file `<docroot>/<key>.txt` on first run (`:21-23`) and keeps state in `cache/indexnow-seen.json`. The first run only records a baseline. A non-2xx answer exits 1 and the next run retries (`:57`). Documented schedule: every 30 minutes. Whether the key is set and the cron is installed on live is **Unverified**.

> **Minor conflict:** the `cron/indexnow.php:10` comment says the sitemap is "rebuilt hourly". `inc/sitemap-build.php:16,122` says every 6 hours.

---

## 6. Redirects and unavailable events

### 6.1 Event page decision tree (Verified, `header.php:64-127`)

```mermaid
flowchart TD
  A[/event/slug request/] --> B{event_redirects says<br/>over by > 7 days?}
  B -- yes --> R1[302 to performer or hub<br/>?so_notice=event-past<br/>no TicketNetwork call]
  B -- no --> C{TicketNetwork lookup}
  C -- API failed, known over --> R1
  C -- API failed, bulk copy says gone --> G
  C -- API failed --> S[snapshot 200 or 503 Retry-After 30<br/>no noindex]
  C -- not found --> G{performer or category remembered?}
  G -- performer --> R2[301 to /artist/slug<br/>?so_notice=event-gone]
  G -- category only --> R3[302 to category hub]
  G -- nothing --> N[404 noindex<br/>or 503 when slug registry is empty]
  C -- found, event over --> R4[302 to performer page<br/>?so_notice=event-past]
  C -- found, slug differs --> R5[301 to canonical slug]
  C -- found, no tickets --> NI[200 noindex, follow]
  C -- found, on sale --> OK[200 index]
```

- "Over" means 30 hours past midnight of the event date (`soEventKnownOver()` `inc/event-redirects.php:115`). The 7-day shortcut is `SO_EVENT_OVER_SKIP_DAYS` (`:140`).
- Redirect targets come from `soEventRedirectDestination()` (`inc/event-redirects.php:99`): the performer page first, then the hub for the category path (sports `.1988.`, theater `.1989.`, festivals `.1877.`/`.2065.`, concerts `.1986.`), then `/buy-tickets-online`, which callers treat as "unknown" and answer with 404.
- **Cancelled or postponed** events are not redirected. They keep their page while TicketNetwork lists them, and the schema shows `EventCancelled` or `EventPostponed` (`functions.php:4626-4632`). Visible on-page wording for these states is covered in [website-and-user-flows.md](website-and-user-flows.md).
- No code path sends **410** (Verified by reading the decision code above).
- The slug-registry guard answers 503 rather than 404 when `url_slugs` holds fewer than `SO_SLUG_MIN_ROWS` rows, so an empty database cannot deindex the site ([../production-safeguards.md](../production-safeguards.md)).

**SEO effect (Inferred):** past and removed event URLs pass signals to the performer page (301 when the performer is known, 302 otherwise). Temporary API failures return 503, which tells crawlers to retry. The sitemap drops past events at the next build, within about 6 hours.

### 6.2 Other entities (Verified)

`renderNotFoundPage()` (`functions.php:2926`) answers 404 + noindex only for a definite "not found". An API failure, or a request already degraded in this process, becomes `renderUnavailablePage()` (503). Performers that return 404 are remembered for 3 days and removed from chip lists and the sitemap ([../reliability.md](../reliability.md), `inc/dead-performers.php`).

---

## 7. Content publishing workflow

### 7.1 Blog (Verified)

| Step | Detail |
|---|---|
| Author | Admin › Blog posts (`admin/blog-posts.php`, `admin/blog-post-form.php`). Fields: `title`, `slug`, `excerpt`, `content`, `featured_image`, `featured_image_alt`, `category`, `author_name`, `focus_keyword`, `meta_title`, `meta_description`, `live_search`, `status` (draft or published), `published_at`. CSRF token on every save. |
| Publish | `status = 'published'` stamps `published_at` on first publish unless set (`functions.php:4460-4490`). A future `published_at` schedules the post: public queries require `published_at <= NOW()` (`functions.php:4383-4413`). |
| Visibility | `/blog/<slug>` → `blog.php` → `inc/blog-post-view.php`. Unknown, draft or future posts answer 404 + noindex (`inc/blog-post-view.php:12-19`). Listing: `/blog` and `/blog?category=<slug>`, paginated with `?page=`. |
| Body processing | Shortcodes `[events …]` (live TicketNetwork events block), `[newsletter]` and `[cta]` (`soBlogShortcodes()` `inc/blog-render.php:161`). A table of contents is built from `h2`/`h3`. Old `name-<id>` links are rewritten to final slugs at render time (`soBlogModernLinks()` `:185`; test `tools/test-blog-links.php`, `ci.yml:154`). |
| SEO | `Article` schema, the post's meta title and description, and an entry in `pages-N.xml` with `lastmod = updated_at`. |
| Seeded posts | Several launch posts arrive through migrations (`0010`, `0041`, `0043`, `0046`), which means content can change in a deploy. |
| Images | Sourcing rules: [../blog-image-sources.md](../blog-image-sources.md). Library: `blogImageLibrary()` `inc/blog-render.php:289`. |

### 7.2 Page rules, content blocks and copy files (Verified)

- **Page rules** (Admin › Page rules) override meta, canonical, robots and schema per exact path, or redirect it. They take effect on the next request; `page_rules` lookups are cached in APCu when it is available.
- **Content blocks** (Admin › Page content; fields `page_path`, `block_key`, `label`, `content`) replace copy wrapped in `getContentBlock()`. The cache TTL is 60 s (`CONTENT_BLOCK_CACHE_TTL`).
- **Code-owned copy**: `inc/seo-keywords.php` (keyword plan) and `inc/seo-copy/*.php` change only through a pull request and deploy.
- **SEO scores**: Admin › SEO Scores (`admin/seo-scores.php`) scores page-rule pages that have a focus keyword, plus every plan page, with the site's own engine.
- **Caching after an edit**: nginx keeps good pages for 120 s ([../production-safeguards.md](../production-safeguards.md)), so an edit can take up to about 2 minutes to show.

### 7.3 Internal linking rules (Verified)

- Link only to final clean URLs. `soCategoryHref()` sends genre and league links to their clean page (`/nfl-tickets`), not `/category/<name>`, which would 301 (`tools/test-category-links.php`, `ci.yml:69`).
- Event-page breadcrumbs run Home › hub › performer (single performer only) › event (`inc/seo-event.php:150-163`).
- Directories (`/concert-artists`, `/sports-teams`, … from `SO_DIRECTORIES` in `inc/directories.php`) paginate with `?page=`. The menu (`inc/menu.php`), footer and `/sitemap` link the hubs.
- Dead performers are dropped from chip lists, and empty pages are kept out of the sitemap (section 5.1).

---

## 8. Analytics and measurement

### 8.1 Tag loading and consent (Verified)

- **Google Tag Manager.** `GTM_ID` (`inc/constants.php:68-74`): an explicit value wins, and `off`, `none`, `0` or `false` disables it. With no value, a built-in default container ID is used **only** when the live TicketNetwork API is in use and `HOME_URL` is `https://seatoutlet.com`. Beta and local installs get no tags. `window.dataLayer` is always created (`header.php:154`), so events queue even without GTM. A noscript iframe is printed when the ID is set (`header.php:330`).
- **Consent model** (US opt-out, `inc/consent.php:4-36`): tags load by default unless the browser sends Global Privacy Control or the visitor chose Decline. The choice is stored in the first-party cookie `so_consent` (`accept` or `decline`, one year; `js/consent.js`). The head script sets Google Consent Mode defaults (`ad_storage`, `ad_user_data`, `ad_personalization`, `analytics_storage` = granted or denied) and only then loads `gtm.js`. Decline deletes `_ga*`, `_gid`, `_gcl_*`, `_fbp` and similar cookies. The decision runs in the browser because public HTML is cached. No region-specific behaviour exists (no EU/UK opt-in): **Verified** by reading `inc/consent.php`.
- **AdSense.** `inc/adsense.php`: the publisher ID is built in and public (also in `/ads.txt`). `ADSENSE_CLIENT` and `ADSENSE_SLOT_*` override it. The AdSense script loads on first interaction or after 15 s, and is suppressed under opt-out and on zero-result pages (`tools/test-ad-suppress.php`). Readiness notes: [../adsense-readiness.md](../adsense-readiness.md).

### 8.2 dataLayer events (Verified, with source lines)

| Event | Fires when | Source |
|---|---|---|
| `view_item` | Seat-map widget reports loaded (once per page view); value from lowest listed price, flagged `value_estimated: true` | `js/event-widget.js:285-287` |
| `select_item` | Listing clicked in the widget (`event_name_guessed: true`) | `js/event-widget.js:173` |
| `begin_checkout` | Buy clicked in the widget (deduplicated per page view when the review step is on); sets cookie `so_checkout=<unix>.<eventId>` for 24 h | `js/event-widget.js:126-155` |
| `no_inventory`, `widget_load_failed` | Widget reports no tickets, or never loads (12 s watchdog) | `js/event-widget.js:196-197` |
| `seatics_capture` | Debug capture only, with `?so_seatics_debug=1` | `js/event-widget.js:122` |
| `view_cart`, `begin_checkout` | Branded review step `/checkout` | `checkout.php:168,171` |
| `purchase` | **Only** for an order verified on the server (signed return link with `TN_RETURN_SECRET`, or the order webhook with `TN_WEBHOOK_SECRET`) and claimed once in `verified_orders.ga4_fired_at`; value is the verified total, never the URL's | `order-confirmation.php:3-22,220-230`, `inc/order-verify.php` |
| `order_return` / `purchase_pending` | Unverified return; no value; once per order per browser (`localStorage`) | `order-confirmation.php:232-235` |
| `search_submit`, `suggestion_click`, `menu_click`, `feed_card_click`, `promo_copy`, `buy_click` | Site interactions; values scrubbed of anything that looks like an email or a long number | `js/analytics-events.js:1-60` |
| `generate_lead` | Newsletter or alert sign-up succeeded | `js/lead-capture.js:42` |
| `contact_form_submit` | Contact form sent | `js/contact-form.js:65` |
| `recent_event_click` | "Pick up where you left off" card clicked | `js/main.js:1085` |
| idle nudge events | Idle prompt on event and artist pages | `js/idle-nudge.js:17` |
| `so_install_prompt` | PWA install prompt steps | `js/install-prompt.js:31` |
| `so_consent` | Privacy-bar choice | `js/consent.js:28` |
| `web_vitals` | LCP, CLS, INP (approximate), FCP, TTFB per page view | `js/vitals.js:82` |

> **Conflict:** `CONTRIBUTING.md` ("Purchase flow") says the confirmation page "fires the GA4 `purchase` event once per order number". The code now fires `purchase` only for verified orders; unsigned returns fire `order_return` or `purchase_pending`.

### 8.3 Tracking across the checkout handoff (Verified code, Unverified configuration)

Checkout runs on TicketNetwork's hosted white-label checkout at `TN_CHECKOUT_URL` (default `https://checkout.seatoutlet.com`, `inc/constants.php:65`). The repository contains **no** GA cross-domain linker, `_gl` parameter or UTM handling for that hop (grep of `*.php` and `js/*.js`). Attribution across it relies on:

1. the `so_checkout` first-party cookie set at Buy;
2. TicketNetwork's post-purchase redirect to `/order-confirmation?oid=…&eid=…`, configured by TicketNetwork per website config;
3. server-side verification for revenue.

Whether the GTM container configures cross-domain measurement, and whether TicketNetwork's checkout runs any Seat Outlet tags, is **Unverified** and needs GTM and GA4 admin access.

### 8.4 Real-user metrics, Lighthouse and SEO scores (Verified)

- **RUM:** `js/vitals.js` always pushes `web_vitals` and sends a 25% sample (`SAMPLE_RATE` `:11`) by `sendBeacon` to `POST /ajax/vitals.php`. That endpoint stores page type, metric, value, rating, device and connection only (no IP, cookie or URL); it is allow-listed, rate-limited to 20 reports per minute and always answers 204 (`ajax/vitals.php:1-30`). Table `web_vitals` (migration `0009`) is pruned after 90 days (`cron/prune-vitals.php`). Report: `php tools/vitals-report.php [--days=30]`.
- **Lighthouse:** `.github/workflows/lighthouse.yml` runs weekly (Mondays 06:00 UTC, `:25`) against the live sitemap using the `LIGHTHOUSE_SITE_URL` repository variable and commits `data/lighthouse-scores.json`, which `admin/lighthouse-scores.php:6` reads. **At this commit `data/` does not exist in the repository**, so the workflow has not committed results to `main` (the variable may be unset, or runs failed). Whether it can fetch the sitemap through the Cloudflare challenge is **Unverified**.
- **Admin › SEO Scores**: see section 7.2.

### 8.5 Where to verify (all need access this audit did not have)

| What | Tool | Access needed |
|---|---|---|
| Tags fire and consent defaults | GTM Preview (Tag Assistant) on the live container | GTM container access |
| Ecommerce events, `purchase` dedupe | GA4 DebugView and Realtime | GA4 property |
| Indexing, rich results, crawl errors, sitemap read status, whether Googlebot is challenged | Google Search Console (URL Inspection, Sitemaps, Crawl stats) | Search Console property |
| Bing and IndexNow submissions | Bing Webmaster Tools | Bing WMT |
| Challenge rules and bot allow-listing | Cloudflare dashboard (Security › WAF, Bots) | Cloudflare account |
| Sitemap build state | `php cron/build-sitemaps.php --status` on the server | SSH as the site user |
| RUM data | `php tools/vitals-report.php` on the server | SSH or database |
