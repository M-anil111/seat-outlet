<?php
/**
 * Test: the right-hand column tools (inc/side-panel.php): the next date and its plain-words urgency, one-tap filter links built on the page's own
 * parameters, the quick find box, and that the pages and the script are wired to them. No database or ticket API. Run: php tools/test-side-panel.php
 */
require_once __DIR__ . '/../inc/cli-guard.php';
foreach (['CONSUMER_KEY', 'CONSUMER_SECRET', 'GAPI_KEY', 'AWS_ACCESS_KEY', 'AWS_SECRET_KEY', 'RECAPTCHA_SECRET_KEY'] as $k) { if ((string) getenv($k) === '') putenv($k . '=test-placeholder'); }
require_once __DIR__ . '/../functions.php';

$fail = 0;
function spCheck(string $what, $ok): void {
    global $fail;
    if (!$ok) { echo "FAIL $what\n"; $fail++; }
}
$root = dirname(__DIR__);
$now = strtotime('2026-06-10 15:00:00');
$ev = fn(int $id, string $name, string $date, string $price = '$40') => [
    'id' => $id, 'text' => ['name' => $name], 'date' => ['date' => $date],
    'venue' => ['id' => 5, 'text' => ['name' => 'Blue Hall']], 'city' => ['id' => 9, 'text' => ['name' => 'Austin']], 'stateProvince' => ['text' => ['abbr' => 'TX']],
    'pricingInfo' => ['lowPrice' => ['value' => (float) ltrim($price, '$'), 'text' => ['formatted' => $price]]],
];

// Next up: the soonest date that has not passed.
$events = [$ev(1, 'Later Show', '2026-07-20 20:00:00'), $ev(2, 'Past Show', '2026-06-01 20:00:00'), $ev(3, 'Soon Show', '2026-06-12 20:00:00'), $ev(4, 'Today Show', '2026-06-10 19:00:00', '$25')];
$n = soSideNextEvent($events, $now);
spCheck('next is today\'s event, a past date is skipped', $n !== null && (int) $n['event']['id'] === 4 && $n['days'] === 0);
spCheck('no dated events gives null', soSideNextEvent([], $now) === null && soSideNextEvent([['text' => ['name' => 'x']]], $now) === null);
spCheck('only past events gives null', soSideNextEvent([$ev(9, 'Old', '2026-05-01 20:00:00')], $now) === null);

// Urgency wording is only the date's distance.
spCheck('today', soSideSoonText(0, $now) === 'Today' && soSideCtaText(0, $now) === 'Get tickets for today');
spCheck('tomorrow', soSideSoonText(1, $now) === 'Tomorrow' && soSideCtaText(1, $now) === 'Get tickets for tomorrow');
spCheck('in days', soSideSoonText(5, $now) === 'In 5 days');
spCheck('far away shows the date', soSideSoonText(60, strtotime('2026-08-09')) === 'Sun, Aug 9');
$html = soSideNextUpHtml($events, $now);
spCheck('next up card says today and the price', strpos($html, 'so-next--now') !== false && strpos($html, 'Soonest on this page &middot; Today') !== false && strpos($html, 'Tickets from $25') !== false);
spCheck('next up links to the event', strpos($html, 'href="/event/') !== false);
spCheck('next up invents no scarcity', !preg_match('/selling fast|only \d+|left|almost gone|hurry/i', $html));
spCheck('week tone', strpos(soSideNextUpHtml([$ev(3, 'Soon Show', '2026-06-12 20:00:00')], $now), 'so-next--week') !== false);
spCheck('later tone', strpos(soSideNextUpHtml([$ev(1, 'Later Show', '2026-07-20 20:00:00')], $now), 'so-next--later') !== false);
spCheck('names are escaped', strpos(soSideNextUpHtml([$ev(7, '<b>x</b>', '2026-06-12 20:00:00')], $now), '<b>x</b>') === false && strpos(soSideNextUpHtml([$ev(7, '<b>x</b>', '2026-06-12 20:00:00')], $now), '&lt;b&gt;x&lt;/b&gt;') !== false);
spCheck('no price, no price line', strpos(soSideNextUpHtml([['id' => 8, 'text' => ['name' => 'NoPrice'], 'date' => ['date' => '2026-06-12 20:00:00']]], $now), 'so-next__price') === false);

// Quick filters reuse the page's own parameters.
spCheck('filter url keeps only set values', soSideFilterUrl('/jazz', ['when' => 'week', 'sort' => 'popular', 'max' => 0], 'popular') === '/jazz?when=week');
spCheck('filter url with nothing is the bare path', soSideFilterUrl('/jazz', ['when' => '', 'sort' => 'popular', 'max' => 0], 'popular') === '/jazz');
$qf = soSideQuickFiltersHtml('/jazz', '', 'popular', 0, 'popular');
spCheck('quick filters list every date option', substr_count($qf, 'href="/jazz?when=') >= count(LISTING_WHEN));
spCheck('quick filters have no clear link when nothing is set', strpos($qf, 'so-qf__clear') === false);
$qf = soSideQuickFiltersHtml('/jazz', 'week', 'price', 50, 'popular');
spCheck('active chips are marked', substr_count($qf, 'is-on') === 3 && substr_count($qf, 'aria-current="true"') === 3);
spCheck('a second tap on an active date clears it, keeping the rest', strpos($qf, 'href="/jazz?sort=price&amp;max=50"') !== false);
spCheck('clear link is there when something is set', strpos($qf, 'so-qf__clear') !== false);

// A picked date and an odd price cap get their own marked chip; entity pages can leave the price chips out.
$qf = soSideQuickFiltersHtml('/jazz', '2026-08-09', 'popular', 25, 'popular');
spCheck('a picked date and a $25 cap are shown as active chips', preg_match('/is-on[^>]*>[^<]*Aug 9/', $qf) === 1 && preg_match('/is-on[^>]*>Under \$25/', $qf) === 1);
spCheck('price chips can be left out', strpos(soSideQuickFiltersHtml('/venue/x', '', 'popular', 0, 'popular', false), 'max=') === false && strpos(soSideQuickFiltersHtml('/venue/x', '', 'popular', 0, 'popular'), 'max=50') !== false);

// Quick find.
$find = soSideFindHtml();
spCheck('find box is printed with its hint region', strpos($find, 'data-so-find') !== false && strpos($find, 'data-so-find-hint') !== false && strpos($find, 'role="status"') !== false);
spCheck('find box is hidden without scripting', strpos($find, '<noscript><style>.so-find{display:none}</style></noscript>') !== false);

// The whole panel (it uses the real clock, so these dates are relative to today).
$d = fn(int $n) => date('Y-m-d 20:00:00', strtotime("+$n days"));
$few = soSidePanel(['events' => [$ev(1, 'A', $d(2))], 'basePath' => '/jazz', 'filters' => true]);
spCheck('few events: no find box', strpos($few, 'data-so-find') === false && strpos($few, 'so-next') !== false && strpos($few, 'so-qf') !== false);
$many = soSidePanel(['events' => [$ev(1, 'A', $d(2)), $ev(2, 'B', $d(3)), $ev(3, 'C', $d(4)), $ev(4, 'D', $d(5))], 'basePath' => '/jazz']);
spCheck('many events, no server filters: find but no quick filters', strpos($many, 'data-so-find') !== false && strpos($many, 'so-qf') === false);
spCheck('next can be turned off', strpos(soSidePanel(['events' => [$ev(1, 'A', $d(2))], 'next' => false]), 'so-next') === false);
spCheck('empty page prints nothing', soSidePanel([]) === '');

// Wiring.
$src = fn(string $f) => (string) file_get_contents($root . '/' . $f);
foreach (['inc/listing.php', 'inc/entity-listing.php', 'performer.php'] as $f) { spCheck("$f prints the panel", strpos($src($f), 'soSidePanel(') !== false); }
spCheck('artist-location and category-location pages print the panel', substr_count($src('functions.php'), 'soSidePanel(') === 2);
spCheck('the script wires the find box', strpos($src('js/events-listing.js'), '[data-so-find]') !== false && strpos($src('js/events-listing.min.js'), 'so-find-hide') !== false);
spCheck('the stylesheet hides found-out rows over the grid rule', strpos($src('css/style.css'), '.performer-event-item.so-find-hide') !== false);

if ($fail) { echo "$fail check(s) failed\n"; exit(1); }
echo "OK side panel\n";
