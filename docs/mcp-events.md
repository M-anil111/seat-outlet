# Events search for AI assistants (`mcp.php`)

A read-only MCP server (Streamable HTTP) so ChatGPT apps and Claude connectors can search upcoming events and send the person to the event page, which shows current prices and sells through the existing TicketNetwork-hosted checkout. Code: `mcp.php` (transport wrapper), `inc/mcp-events.php` (rules and logic). Test: `tools/test-mcp-events.php`.

## What it does

| Tool | Input | Output |
|---|---|---|
| `search_events` | at least one of `query`, `city`, `state`, `category` (concerts, sports, theater, festivals); optional `date_from`, `date_to`, `max_price`, `limit` | up to 10 upcoming events with tickets, soonest first: name, local start, venue, city, state, lowest listed price (USD) with the date of the catalog copy, event page link |
| `get_event` | `event_id` from a search | the same fields for one event |

Every tool carries a title and read-only annotations (`readOnlyHint: true`, `destructiveHint: false`), which Claude's directory requires. Event text from the catalog is stripped of markup and control characters and the tool description tells the assistant it is data, not instructions.

## Why it cannot hurt the site

- **Off by default.** Nothing answers until `SO_MCP=1` is in `inc/env.local.php`. Switched off, `/mcp` answers 404 and does nothing else.
- **Reads only the local catalog copy** (`tn_bulk_events`). No TicketNetwork call, so it cannot spend the call budget. Its one possible write is the clean URL slug of an event it returns (the site's own `soEventSlug()`, which every listing page also calls): idempotent, one small row per event, at most 10 a request, and bounded by the size of the catalog.
- **Yields to visitors.** While the server is busy or short of memory (`inc/server-load.php`, the same rule as the background jobs) it answers 503 with `Retry-After: 30`.
- **Limits.** 30 requests a minute per visitor and 600 a minute overall (429 with `Retry-After`), a 16 KB request cap, one JSON-RPC message per request, a narrowing filter required, a date window of at most 120 days, at most 10 results, and a 2 second statement limit on the database query.
- **No sessions, cookies or accounts.** Public data only. Nothing about a request is stored except the rate-limit counter (a hash of the address, expires in about two minutes). Errors log the class name only.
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

The address is `https://<host>/mcp` (nginx's `try_files $uri $uri.php` serves `mcp.php`) and also `/mcp.php`. `/mcp` is in the robots.txt disallow list and is not a sitemap page.

## Listing it (owner)

- **Claude:** submit at claude.ai/directory/manage ("MCP connector"; any paid Claude plan; no authentication is the documented option for public data). Test it first as a custom connector and call each tool from a conversation. The portal asks for a documentation URL, privacy policy URL, support contact and an icon. Reviewer criteria: <https://claude.com/docs/connectors/building/review-criteria>.
- **ChatGPT:** build and test it as an app with OpenAI's Apps SDK in developer mode. The submission steps were not verified for this document; check OpenAI's current developer documentation before promising a date.
- **Ticket sales through the chat itself** (OpenAI's Instant Checkout and the Agentic Commerce Protocol) is a separate programme, not part of this server. Eligibility for a ticket marketplace is unconfirmed.

## Open questions

- TicketNetwork's terms for showing its inventory and prices through a third-party AI assistant: the owner said on 11 Dec 2026 that TicketNetwork is fine with this. Whether that is written permission from TicketNetwork has not been confirmed: get it in writing before the app is listed.
- Prices come from the catalog copy, which can lag the live price. The tools say so and link to the event page; if that lag proves to be a problem for buyers, the answer is to drop the price from the results, not to call TicketNetwork from here.
