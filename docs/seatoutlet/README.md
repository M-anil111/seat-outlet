# SeatOutlet technical and operational documentation

Audit date: 2026-12-01 · Repository: [M-anil111/seat-outlet](https://github.com/M-anil111/seat-outlet) · Commit: `64861df29d29b4d0e1871011794c129ea629614e` (`main` tip at audit, "Server page cache: nginx keeps good pages 120 s…", 2026-11-25)

**Evidence labels used in every file:**
- **Verified:** read in the code or configuration at this commit.
- **Inferred:** follows from the code but not stated or tested directly.
- **Unverified:** taken from existing documentation, or a claim about production that this audit could not observe.

## What SeatOutlet is

SeatOutlet (`https://seatoutlet.com`) is a ticket resale storefront for concerts, sports, theater, comedy and festivals (North American market: Inferred from the US and Canadian holiday routes in `deploy/nginx/seatoutlet.com.vhost:128`). It is a plain PHP 8.1+ application on MariaDB/MySQL, served by nginx and PHP-FPM on a CloudPanel server. It has no framework, and `vendor/` is committed. (Verified: `CLAUDE.md`, `composer.json`, `deploy/nginx/seatoutlet.com.vhost`.)

**SeatOutlet does not own ticket inventory, prices, payments or orders.** TicketNetwork (TN) supplies all of them:
- The catalog API supplies events, performers, venues, categories and prices.
- The Seatics MapWidget3 seat map on the event page shows the listings.
- Buyers pay on TicketNetwork's hosted white-label checkout.

SeatOutlet owns:
- Discovery pages, URLs and SEO.
- Editorial content (blog, page rules, content blocks, images).
- Email sign-ups and performer or price alerts.
- The contact inbox.
- A record of confirmed orders it has been able to verify.

See [architecture.md](architecture.md#7-data-ownership).

### Who uses it

| User | What they do | Main docs |
|---|---|---|
| Ticket buyers (public) | Find an event, choose seats, pay on the TicketNetwork checkout, return to the confirmation page | [website-and-user-flows.md](website-and-user-flows.md) |
| Search engines and crawlers | Index entity, listing and blog pages; read sitemaps | [seo-content-and-analytics.md](seo-content-and-analytics.md) |
| Admins (single role) | Blog, page rules, content blocks, images, contact messages, SEO and Lighthouse scores in `/admin` | [website-and-user-flows.md](website-and-user-flows.md#5-admin-and-cms-workflows), [security-and-access.md](security-and-access.md) |
| Developers, DevOps, QA | Change, test, deploy and operate the site | [setup-deployment-and-operations.md](setup-deployment-and-operations.md) |
| Support | Answer buyer questions; orders and refunds sit with TicketNetwork (Inferred: no order or refund code in the repository) | [website-and-user-flows.md](website-and-user-flows.md#3-customer-journeys-traced-through-code), [integrations-and-jobs.md](integrations-and-jobs.md) |

### Main user journeys

1. **Discover.** The home page feeds load over AJAX. Search offers suggestions and typo correction. Hub, genre and league pages accept `?when=` and `?sort=` filters. Artist, venue, city, state, country, category and holiday pages are built from TicketNetwork data.
2. **Choose seats.** On `/event/<name-city-state-date>`, the Seatics seat map lists tickets. GA4 events `view_item`, `select_item` and `begin_checkout` fire into the `dataLayer`.
3. **Pay.** The seat map hands the buyer to TicketNetwork's hosted checkout (`TN_CHECKOUT_URL`). Payment and order creation happen there, outside SeatOutlet.
4. **Confirm.** TicketNetwork's post-purchase redirect returns the buyer to `/order-confirmation`. GA4 `purchase` fires only for an order verified by a signed return link or the order webhook. Whether TicketNetwork sends either is **Unverified** ([open-questions.md](open-questions.md) C4).
5. **Stay in touch and get support.** Buyers can sign up for performer and price alerts, read the FAQ and guarantee pages, or use the contact form.

## Documentation index

| # | File | Covers |
|---|---|---|
| 1 | [README.md](README.md) | This index, overview, audit scope and evidence summary |
| 2 | [architecture.md](architecture.md) | Code layout, request lifecycle, environments (local, beta, live), hosting, CDN and storage, system diagram, data ownership, what SeatOutlet controls vs providers |
| 3 | [website-and-user-flows.md](website-and-user-flows.md) | Route inventory with source, data source and indexability; purchase journey; event states (sold out, canceled, postponed, past, missing); admin and CMS workflows; dynamic URL examples |
| 4 | [api-reference.md](api-reference.md) | All 18 `ajax/` endpoints, other non-page endpoints, the order webhook and signed return link, the health endpoint, outbound provider endpoints, sanitized examples, OpenAPI status (none exists) |
| 5 | [database-and-data-flows.md](database-and-data-flows.md) | Engines and access layer, schema dictionary from the 36 migrations, ER diagrams, lineage per entity, the order states SeatOutlet observes, migrations, seeds, sync, backups, restore, retention |
| 6 | [integrations-and-jobs.md](integrations-and-jobs.md) | Every third-party integration (what it owns, data, config names, failure behaviour); the 20 cron scripts, 5 GitHub workflows and web-triggered background work; where to check job health |
| 7 | [seo-content-and-analytics.md](seo-content-and-analytics.md) | URL and canonical rules, metadata, robots and noindex rules, structured data, sitemaps and IndexNow, redirects, publishing workflow, internal linking, GTM/GA4 events, consent, AdSense, Web Vitals |
| 8 | [setup-deployment-and-operations.md](setup-deployment-and-operations.md) | Prerequisites, local setup, environment variable names, tests, CI, release and pull-deploy, migrations, rollback, post-deploy checks, logs and alerts, troubleshooting runbooks |
| 9 | [security-and-access.md](security-and-access.md) | Roles, admin authentication and sessions, service accounts, secret storage, webhook authentication, request guards, CSP and headers, sensitive-data inventory by field name, retention and deletion |
| 10 | [open-questions.md](open-questions.md) | Access this audit lacked, conflicts between code, docs and the live site, and unresolved questions with owners |

These files build on the repository's existing docs, which remain the detailed references:
- `../../CLAUDE.md` (system map and rules)
- [`../../README.md`](../../README.md) and [`../../CONTRIBUTING.md`](../../CONTRIBUTING.md)
- [`../reliability.md`](../reliability.md) (TicketNetwork limits, snapshots, stale data)
- [`../pull-deploy.md`](../pull-deploy.md) and [`../production-safeguards.md`](../production-safeguards.md)
- [`../ticketnetwork-api.md`](../ticketnetwork-api.md)
- [`../server-rewrites.md`](../server-rewrites.md)
- [`../csp.md`](../csp.md) and [`../secret-rotation.md`](../secret-rotation.md)
- [`../resource-use.md`](../resource-use.md)
- [`../seo/`](../seo/) (keyword and page plans)

Where these files and an older doc disagree, these files follow the code at the audited commit and record the disagreement in [open-questions.md](open-questions.md).

## System at a glance

```mermaid
flowchart LR
  B[Browser] -->|HTTPS| CF[Cloudflare<br/>challenge seen 2026-12-01]
  CF --> NG[nginx on CloudPanel<br/>rewrites + page cache]
  NG --> PHP[PHP-FPM app<br/>pages, ajax, admin]
  PHP --> DB[(MariaDB)]
  PHP --> FC[(cache/ files<br/>TN cache, page snapshots)]
  PHP -->|OAuth + catalog API, budgeted| TN[TicketNetwork Catalog API]
  B -->|seat map| SE[Seatics MapWidget3]
  SE -->|buy| TNC[TicketNetwork hosted checkout]
  TNC -->|redirect| NG
  TNC -.->|order webhook, unconfirmed| NG
  PHP --> R2[(Cloudflare R2 images)]
  PHP --> BR[Brevo email]
  PHP --> SN[Sentry]
  B --> GTM[GTM / GA4]
  CRON[Server cron jobs] --> PHP
```

The full diagram, with image sources, MaxMind, reCAPTCHA, Google Places and IndexNow, is in [architecture.md](architecture.md#6-system-diagram).

### Controlled by SeatOutlet vs external providers

| Controlled by SeatOutlet (in this repository or on its server) | Operated by external providers |
|---|---|
| PHP application, nginx Vhost, cron jobs, deploy script, database schema and data, file caches and page snapshots, sitemaps, robots.txt, admin CMS, email templates, CSP | TicketNetwork: catalog, inventory, prices, seat map (Seatics), checkout, payment, orders, refunds, fulfilment |
| | Cloudflare: DNS, proxy and challenge, R2 storage |
| | Brevo (SMTP and contacts), Sentry, Google (GTM/GA4, Places, reCAPTCHA, AdSense) |
| | MaxMind GeoLite2; image sources (Wikidata/Commons, TheSportsDB, Openverse, Pixabay, Unsplash, Pexels); IndexNow; GitHub (code, Actions) |
| | CloudPanel host (server, OS, PHP runtime) |

## Audit scope and evidence summary

| Source | Inspected | Result |
|---|---|---|
| Repository `M-anil111/seat-outlet` at `64861df` | Existing docs and `CLAUDE.md`, `composer.json`/`composer.lock`, the 154 root pages, `functions.php`, `inc/`, `ajax/` (18), `admin/` (22), `cron/` (20), `db/` (36 migrations, seeds), `deploy/` (nginx Vhost, pull-deploy), `.github/workflows/` (5), `tools/` (108 test files) | **Verified.** Claims cite `path:line`. |
| Live site `https://seatoutlet.com` | curl and headless Chromium on `/`, `/robots.txt`, `/sitemaps/sitemap.xml`, `/ajax/health.php` | **Blocked.** Each returned a Cloudflare managed challenge (HTTP 403, `cf-mitigated: challenge`). No production page content was observed. |
| Beta `https://beta.seatoutlet.com` | curl | **Unreachable** from the audit environment (proxy connect failure). |
| Server (crontab, env file names, logs, deployed Vhost) | Not accessible | **Unverified.** Documented schedules and settings are reported as documented. |
| Third-party dashboards (TicketNetwork, Cloudflare, GTM/GA4, Search Console, Sentry, Brevo, GitHub settings) | Not accessible | **Unverified.** |

**Checks run for this documentation set:**
- Every `path:line` citation was resolved against the files at this commit, and a random sample was checked against the cited line's content.
- The route inventory was built from the nginx Vhost rewrites and the root page files. The API inventory was built from every file in `ajax/`.
- The schema dictionary was built from every migration and the one PHP-created table (`schema_migrations`).
- Deployment steps were checked against `deploy/pull-deploy.sh` and `.github/workflows/*.yml`.
- No secret values, credentials, customer data or server addresses appear in these files. Examples are synthetic.

**Rules followed during the audit:**
- Only documentation was written.
- No deploys, migrations, live form submissions, purchases or emails.
- The only local command with effect beyond reading was `php tools/check-env.php`, which prints set or not set and never a value.

### Highest-priority follow-ups

From [open-questions.md](open-questions.md):
1. The Cloudflare challenge on the live site conflicts with the documented DNS-only setup. It may block crawlers, the order webhook and monitoring.
2. Which branch production deploys (`main` or `production`) is documented two ways.
3. GA4 `purchase` and order verification depend on TicketNetwork sending a signed return link or webhook, which nobody has confirmed.
4. Nightly backup and bulk-import failures are not reported to Sentry, and the backup schedule and restore have not been verified.
5. The real server crontab is not in the repository.
