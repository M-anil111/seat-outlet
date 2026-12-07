# Listing page content: right column, intro, questions, urgency strip

How the venue, city, artist, category and hub pages say things that depend on their events, and the rules that keep those pages honest. Code: `inc/side-panel.php` (right column), `inc/page-content.php` (facts, questions, intro sentence, urgency strip), the matching blocks in `js/events-listing.js`, styles in `css/style.css` (`.so-next`, `.so-qf`, `.so-find`, `.so-urgent`).

## What each piece is

| Piece | Where | What it states |
|---|---|---|
| Soonest on this page (card) | right column of listing, category, venue, city and category-in-city pages | the soonest listed date, its venue and place, its lowest listed price, a button to it |
| Quick filters | same, where the page filters on the server | date, price and sort links built on the page's own `when`, `max` and `sort` parameters; a picked date or odd price cap gets its own marked chip. Entity pages (venue, city) leave out the price chips because their routes take no price cap |
| Quick find | same, and artist pages, when more than 3 dates are listed | narrows the dates already on the page as you type; hidden without JavaScript |
| Urgency strip | above the list on every page type above | the same soonest date as a strip; phone-only where the right column has the card |
| Intro sentence | venue, city, artist | count, then a facts sentence: lowest price and how far the listed dates run |
| Questions | venue, city, artist, category-in-city, artist-in-city (5 to 10 each) | next date, lowest price, venues, cities, how far ahead, plus delivery, cancellation and guarantee wording the site already uses elsewhere |

## Rules

1. **Facts only.** Every statement comes from the list the page holds or repeats a policy stated elsewhere on the site. No "selling fast", no counts of tickets left, no price promises. A page holds one loaded page of the API's list, so counts are of dates "listed", and the card says "on this page".
2. **No relative time on the server.** Pages are cached, and a stored snapshot can be served up to 14 days old when the feed is down (`docs/reliability.md`). The server writes absolute dates ("Thu, Dec 10"). `js/events-listing.js` reads `data-so-when-date` and says Today, Tomorrow or In N days for the visitor's own day, sets the tone (`so-next--now|week|later`, `so-urgent--*`), and hides a card whose date has passed. Without JavaScript the absolute date shows, which is never wrong. Questions also use absolute dates only.
3. **Hooks.** The text span is `data-so-when-text`. Do not use `data-so-when`: the date pills use it and a click on it resets the artist page's date filter.
4. **Questions are capped and merged.** `soPageFaqMerge()` keeps the page's own questions first, reserves up to 4 places for the fact questions, drops repeats and stops at 10. The page's FAQPage schema is built from the merged list, so the schema and the visible text match.
5. **Keyword phrase.** Do not add questions that repeat the page's "<name> tickets" phrase; the on-page checklist (`tools/seo-checklist.php`) counts it.

## Tests

`tools/test-page-content.php`, `tools/test-side-panel.php` (both run in CI; they cover the wording rules above, escaping, merge order, the absence of relative words and scarcity claims, and the wiring).

## Not here

Home page loading rules (the event slider starts once on real cards; the venues block loads near the screen) are in the comments of `js/home.js` and covered by `tools/test-home-slider.mjs` and `tools/test-home-venues.mjs`.
