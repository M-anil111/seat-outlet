# Events search for AI assistants (`mcp.php`)

A read-only MCP server (Streamable HTTP) so ChatGPT apps and Claude connectors can search upcoming events and send the person to the event page, which shows current prices and sells through the existing TicketNetwork-hosted checkout. Code: `mcp.php` (transport wrapper), `inc/mcp-events.php` (rules and logic). Test: `tools/test-mcp-events.php`.

## What it does

| Tool | Input | Output |
|---|---|---|
| `search_events` | at least one of `query` (words from the event or venue name; artist and team names are usually in the event name, and the performers list is deliberately not searched because that is the heaviest possible query), `city`, `state`, `category` (concerts, sports, theater, festivals); optional `date_from`, `date_to`, `max_price`, `limit` | up to 10 upcoming events with tickets, soonest first: name, local start, venue, city, state, lowest listed price with the date of the catalog copy (shown only when the catalog says the price is USD), event page link |
| `get_event` | `event_id` from a search | the same fields for one event |

Every tool carries a title and explicit annotations (`readOnlyHint: true`, `destructiveHint: false`, `openWorldHint: false`). Claude's directory requires the title and the read-only or destructive annotation; ChatGPT also requires the explicit `openWorldHint` boolean. Event text from the catalog is stripped of markup and control characters and the tool description tells the assistant it is data, not instructions.

## Why it cannot hurt the site

- **Off by default.** Nothing answers until `SO_MCP=1` is in `inc/env.local.php`. Switched off, `/mcp` answers 404 before the application or the database is even loaded.
- **Reads only the local catalog copy** (`tn_bulk_events`). No TicketNetwork call, so it cannot spend the call budget. It writes only (1) the rate-limit counter (a hash of the visitor address, gone in about two minutes) and (2) the clean URL slug of an event it returns (the site's own `soEventSlug()`, which every listing page also calls): idempotent, one small row per event, at most 10 a request, and bounded by the size of the catalog.
- **Yields to visitors.** While the server is busy or short of memory (`inc/server-load.php`, the same rule as the background jobs) it answers 503 with `Retry-After: 30`.
- **Limits.** 30 requests a minute per visitor and 600 a minute overall (429 with `Retry-After`), a 16 KB request cap, one JSON-RPC message per request, a narrowing filter required, a date window of at most 120 days, at most 10 results, and a 2 second statement limit on both tools' database queries. Searches start no earlier than yesterday (UTC) and `get_event` ignores past events.
- **No sessions, cookies or accounts.** Public data only. Nothing about a request is stored except the rate-limit counter. Its own query errors log the class name only (the shared rate limiter logs its own message if its table is unavailable).
- **Browsers.** A request with an `Origin` header must come from the site itself, `claude.ai`, `claude.com`, `chatgpt.com` or `chat.openai.com`, or an origin listed in `SO_MCP_ORIGINS` (https only). Requests with no `Origin` (how ChatGPT and Claude call a server) pass.

## Turning it on (host or owner; one step at a time)

1. Confirm the catalog copy is on and fresh: `TN_BULK_ENABLED` is set and `/ajax/health.php` (detail view) shows a recent full refresh. If the copy is not ready the tools answer "the catalog is updating" and nothing else happens.
2. Add `putenv('SO_MCP=1');` to `inc/env.local.php` on the live install. No restart or migration is needed.
3. Send one `initialize` request, then one `tools/list`, then one `search_events`, and look at the response times and the error log before telling anyone about the address:

```
curl -s -X POST https://<host>/mcp -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}'
```

4. To switch it off again: remove the line (or set `SO_MCP=`). The address answers 404 at once.

The address is `https://<host>/mcp` (the vhost's `@ext` rewrite serves it as `mcp.php`) and also `/mcp.php`. `/mcp` is in the robots.txt disallow list and is not a sitemap page.

## Listing it (owner)

Use the canonical host `seatoutlet.com` everywhere: the live vhost 301-redirects `www` to it, and an AI client may reject or mishandle a redirect on a POST, so register the final URL. Before listing, check that no Cloudflare rule (bot fight, managed challenge, WAF) blocks `POST /mcp` from Anthropic or OpenAI addresses.

Checked against the vendors' own pages on 11 Dec 2026. Re-read them before submitting, because both change.

### Claude directory (<https://claude.com/docs/connectors/building/submission>)

- Submit at claude.ai/directory/manage, choose "MCP connector". Any paid Claude plan can submit (on Team and Enterprise an Owner submits).
- Needs an `https://` server URL (`https://seatoutlet.com/mcp`), no sign-in (the documented option for public data), a `title` and `readOnlyHint` or `destructiveHint` on every tool (done), and a custom-connector test of every tool from a Claude conversation.
- The portal asks for: server name (up to 100 characters), one-liner (200), description (2,000), one to five categories, documentation URL, privacy policy URL (`/privacy-policy`), support contact, icon, listing slug (permanent), use cases, company name and site, a primary contact, and a data-handling answer. That answer asks whether the data is the submitter's own, proxied from a partner with permission, or a third party's. Ticket data comes from TicketNetwork, so the written permission matters here.
- After an automated policy scan the default outcome is a "Community" listing with no further action; some submissions also get a person's review. Escalations: mcp-review@anthropic.com.

### ChatGPT directory (<https://developers.openai.com/plugins/deploy/submission> and the plugin guidelines)

- Submission is a plugin ZIP containing the remote server entry in `mcp.json` (the Agent Plugins format; `.mcp.json` is the Codex format) (stable public HTTPS URL, `extensions["com.openai"].auth.type` set to `"none"`) plus `plugin.json` (name, description, example prompts, support contact, privacy policy URL, review test cases). An organization owner (or a member with Apps Management Write) submits, and the developer identity must be verified in the OpenAI platform settings.
- Domain verification: the portal shows a token. It must be served as plain text at `https://seatoutlet.com/.well-known/openai-apps-challenge` (the vhost already allows `/.well-known/`). Add the file `.well-known/openai-apps-challenge` containing only that token, through a normal pull request.
- Every tool needs explicit `readOnlyHint`, `destructiveHint` and `openWorldHint` booleans (done). The plugin's subtitle and description must not advertise pricing, free trials, discounts or promotions or compare with other products. Tool names and descriptions must not be promotional or comparative and must not tell the model to prefer this app; explaining that listed prices come from a dated catalog copy is fine.
- **Commerce risk, unresolved.** The guidelines say plugins may conduct commerce only for physical goods and must not link directly to a checkout page. This app links to Seat Outlet's own event pages (external checkout on our domain is the required approach) and never to checkout, but event tickets are not physical goods, so reviewers may reject it or ask for changes. Nobody outside OpenAI can answer this; the review result is the answer. Do not promise a ChatGPT listing date.
- Required before submitting either directory: a support email address and the written TicketNetwork permission below.

### Not part of this server

Ticket sales inside the chat itself (OpenAI's Instant Checkout and the Agentic Commerce Protocol) is a separate programme. The ChatGPT guidelines say it is currently open only to select marketplace partners. Eligibility for a ticket marketplace is unconfirmed.

## Open questions

- TicketNetwork's terms for showing its inventory and prices through a third-party AI assistant: the owner said on 11 Dec 2026 that TicketNetwork is fine with this. Whether that is written permission from TicketNetwork has not been confirmed: get it in writing before the app is listed.
- Prices come from the catalog copy, which can lag the live price. The tools say so and link to the event page; if that lag proves to be a problem for buyers, the answer is to drop the price from the results, not to call TicketNetwork from here.
