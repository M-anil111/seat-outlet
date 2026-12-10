<?php
/**
 * Test: page content built from a page's own events (inc/page-content.php): facts, the 5 to 10 customized questions, the intro sentence and the urgency
 * strip; that nothing invents scarcity or writes time-relative words into cached pages; and that the pages use them. No ticket API. Run: php tools/test-page-content.php
 */
require_once __DIR__ . '/../inc/cli-guard.php';
foreach (['CONSUMER_KEY', 'CONSUMER_SECRET', 'GAPI_KEY', 'AWS_ACCESS_KEY', 'AWS_SECRET_KEY', 'RECAPTCHA_SECRET_KEY'] as $k) { if ((string) getenv($k) === '') putenv($k . '=test-placeholder'); }
require_once __DIR__ . '/../functions.php';

$fail = 0;
function soPageContentTestCheck(string $what, $ok): void {
    global $fail;
    if (!$ok) { echo "FAIL $what\n"; $fail++; }
}
$root = dirname(__DIR__);
$now = strtotime('2026-06-10 15:00:00');
$ev = fn(int $id, string $name, string $date, string $venue, string $city, ?string $price) => [
    'id' => $id, 'text' => ['name' => $name], 'date' => ['date' => $date],
    'venue' => ['id' => 5, 'text' => ['name' => $venue]], 'city' => ['id' => 9, 'text' => ['name' => $city]], 'stateProvince' => ['text' => ['abbr' => 'TX']],
    'pricingInfo' => $price === null ? [] : ['lowPrice' => ['value' => (float) ltrim($price, '$'), 'text' => ['formatted' => $price]]],
];
$events = [
    $ev(1, 'Late Show', '2026-09-01 20:00:00', 'Blue Hall', 'Austin', '$80'),
    $ev(2, 'Old Show', '2026-05-01 20:00:00', 'Gone Hall', 'Austin', '$5'),
    $ev(3, 'First Show', '2026-06-12 20:00:00', 'Blue Hall', 'Austin', '$60'),
    $ev(4, 'Middle Show', '2026-07-04 19:30:00', 'Red Arena', 'Dallas', '$35'),
    $ev(5, 'Unpriced Show', '2026-07-05 19:30:00', 'Red Arena', 'Dallas', null),
    $ev(6, 'Extra Show', '2026-07-06 19:30:00', 'Red Arena', 'Dallas', '$50'),
];

// Facts: past dates ignored, soonest first, lowest price over the future dates only.
$f = soPageFacts($events, $now);
soPageContentTestCheck('past dates are ignored', $f['count'] === 5);
soPageContentTestCheck('next is the soonest future date', (int) $f['next']['id'] === 3);
soPageContentTestCheck('last is the latest', (int) $f['last']['id'] === 1);
soPageContentTestCheck('lowest price skips the past event and unpriced ones', $f['lowText'] === '$35' && (int) $f['lowEvent']['id'] === 4);
soPageContentTestCheck('venues are ordered by dates listed (Red Arena has 3, Blue Hall 2)', array_keys($f['venues']) === ['Red Arena', 'Blue Hall'] && $f['venues']['Red Arena'] === 3);
soPageContentTestCheck('cities are named with their state', isset($f['cities']['Austin, TX']) && isset($f['cities']['Dallas, TX']));
soPageContentTestCheck('no events gives zero facts', soPageFacts([], $now)['count'] === 0 && soPageFacts([$events[1]], $now)['count'] === 0);

// The facts sentence.
$s = soPageFactsSentence($events, 'at Blue Hall', $now);
soPageContentTestCheck('sentence names the lowest price and the span', strpos($s, 'Tickets start from $35') === 0 && strpos($s, 'Jun 12, 2026 to Sep 1, 2026') !== false && substr($s, -1) === '.');
soPageContentTestCheck('no dates, no sentence', soPageFactsSentence([], 'at X', $now) === '');
soPageContentTestCheck('when the intro names the first date, the sentence only says where the dates run to', soPageFactsSentence($events, 'at Blue Hall', $now, true) === 'Tickets start from $35, and the dates listed run through Sep 1, 2026 at Blue Hall.');
soPageContentTestCheck('a single date the intro already named adds only the price', soPageFactsSentence([$events[2]], 'at X', $now, true) === 'Tickets start from $60 at X.' && soPageFactsSentence([$ev(9, 'Free', '2026-06-12 20:00:00', 'V', 'C', null)], 'at X', $now, true) === '');
soPageContentTestCheck('one date says "the date listed"', strpos(soPageFactsSentence([$events[2]], 'at X', $now), 'the date listed is Jun 12, 2026') !== false);

// Questions: 5 to 10, built from the list, each page's own words.
$venueFaqs = soPageFaqs(['name' => 'Blue Hall', 'events' => $events, 'kind' => 'venue', 'noun' => 'events'], 10, $now);
$cityFaqs = soPageFaqs(['name' => 'Austin, TX', 'events' => $events, 'kind' => 'city', 'noun' => 'events'], 10, $now);
$artistFaqs = soPageFaqs(['name' => 'Jane Doe', 'events' => $events, 'kind' => 'artist', 'noun' => 'concerts'], 10, $now);
foreach (['venue' => $venueFaqs, 'city' => $cityFaqs, 'artist' => $artistFaqs] as $k => $list) {
    soPageContentTestCheck("$k: at least 5 questions", count($list) >= 5);
    soPageContentTestCheck("$k: at most 10", count($list) <= 10);
    soPageContentTestCheck("$k: every question has an answer", count(array_filter($list, fn($qa) => trim($qa[0]) !== '' && trim($qa[1]) !== '')) === count($list));
    soPageContentTestCheck("$k: no repeated question", count(array_unique(array_map(fn($qa) => $qa[0], $list))) === count($list));
}
soPageContentTestCheck('venue answer names the next date and the venue', strpos($venueFaqs[0][1], 'Friday, June 12, 2026') !== false && strpos($venueFaqs[0][0], 'at Blue Hall') !== false);
soPageContentTestCheck('price answer states the listed price and says sellers set it', strpos($venueFaqs[1][1], '$35') !== false && strpos($venueFaqs[1][1], 'set by sellers') !== false);
soPageContentTestCheck('artist questions are the artist\'s own', strpos(implode(' ', array_map(fn($qa) => $qa[0], $artistFaqs)), 'Jane Doe') !== false && strpos($artistFaqs[0][0], 'next concert') !== false);
soPageContentTestCheck('artist cities question lists the cities', (bool) array_filter($artistFaqs, fn($qa) => strpos($qa[1], 'Austin, TX') !== false && strpos($qa[1], 'Dallas, TX') !== false));
soPageContentTestCheck('page with no dates still answers the policy questions', count(soPageFaqs(['name' => 'X', 'events' => [], 'kind' => 'venue'], 10, $now)) === 3);
soPageContentTestCheck('the limit is respected', count(soPageFaqs(['name' => 'Jane Doe', 'events' => $events, 'kind' => 'artist'], 4, $now)) === 4);
$all = json_encode([$venueFaqs, $cityFaqs, $artistFaqs]);
soPageContentTestCheck('no scarcity or invented claims', !preg_match('/selling fast|only \d+ (left|tickets)|almost gone|hurry|sold out|cheapest|lowest price guaranteed|best price/i', $all));
soPageContentTestCheck('no relative time words in cached text', !preg_match('/\b(today|tomorrow|tonight|this weekend|this week|in \d+ days)\b/i', $all));

// Wording: names go where they read well.
$locFaqs = soPageFaqs(['name' => 'Jane Doe in Austin, TX', 'events' => $events, 'kind' => 'location', 'noun' => 'concerts'], 10, $now);
$locQs = implode(' | ', array_map(fn($qa) => $qa[0], $locFaqs));
soPageContentTestCheck('location questions: venues question and delivery question read naturally', strpos($locQs, 'Where are the Jane Doe in Austin, TX events held?') !== false && strpos($locQs, 'When will I receive my tickets?') !== false && strpos($locQs, 'my Jane Doe in Austin') === false);
soPageContentTestCheck('no question of ours repeats the page keyword phrase "<name> tickets"', !preg_match('/\\b(Blue Hall|Jane Doe) tickets\\b/i', implode(' | ', array_merge(array_map(fn($qa) => $qa[0], $venueFaqs), array_map(fn($qa) => $qa[0], $artistFaqs)))));
soPageContentTestCheck('city questions do not say "my Austin, TX tickets"', strpos(implode(' | ', array_map(fn($qa) => $qa[0], $cityFaqs)), 'my Austin, TX tickets') === false);
soPageContentTestCheck('venue and artist delivery questions name the place or artist without repeating "<name> tickets"', strpos(implode(' | ', array_map(fn($qa) => $qa[0], $venueFaqs)), 'my tickets for Blue Hall') !== false && strpos(implode(' | ', array_map(fn($qa) => $qa[0], $artistFaqs)), 'my tickets for Jane Doe') !== false);

// Merging keeps the page's own questions first and drops repeats.
$m = soPageFaqMerge([['How do I buy tickets?', 'Own answer.'], ['Own only?', 'Yes.']], [['how do I buy tickets', 'Other answer.'], ['New one?', 'Sure.']], 10);
soPageContentTestCheck('own question first, repeat dropped', count($m) === 3 && $m[0][1] === 'Own answer.' && $m[2][0] === 'New one?');
soPageContentTestCheck('merge honours the limit', count(soPageFaqMerge([['a?', '1'], ['b?', '2']], [['c?', '3'], ['d?', '4']], 3)) === 3);
soPageContentTestCheck('merge drops empty answers', count(soPageFaqMerge([['a?', '']], [], 10)) === 0);

// The urgency strip.
$strip = soUrgencyStripHtml($events, false, $now);
soPageContentTestCheck('strip carries the next date for the browser', strpos($strip, 'data-so-when-date="2026-06-12"') !== false && strpos($strip, '<span data-so-when-text>Fri, Jun 12</span>') !== false);
soPageContentTestCheck('strip names the event, place and price and links to it', strpos($strip, 'First Show') !== false && strpos($strip, 'Blue Hall in Austin, TX') !== false && strpos($strip, 'from $60') !== false && strpos($strip, 'href="/event/') !== false);
soPageContentTestCheck('the server writes no relative words in the strip', !preg_match('/Tomorrow|In \d+ days|Today|for today|for tomorrow/', $strip) && strpos($strip, 'Get tickets for Jun 12') !== false);
soPageContentTestCheck('strip starts neutral; the browser sets the tone', strpos($strip, 'so-urgent--later') !== false);
soPageContentTestCheck('strip invents no scarcity', !preg_match('/selling fast|only \d+|left|almost gone|hurry|last chance/i', $strip));
soPageContentTestCheck('no dates, no strip', soUrgencyStripHtml([], false, $now) === '' && soUrgencyStripHtml([$events[1]], false, $now) === '');
soPageContentTestCheck('names are escaped', strpos(soUrgencyStripHtml([$ev(9, '<i>x</i>', '2026-06-12 20:00:00', 'V', 'C', '$9')], false, $now), '&lt;i&gt;x&lt;/i&gt;') !== false && strpos(soUrgencyStripHtml([$ev(9, '<i>x</i>', '2026-06-12 20:00:00', 'V', 'C', '$9')], false, $now), '<i>x</i>') === false);
soPageContentTestCheck('an unpriced next date shows no price', strpos(soUrgencyStripHtml([$ev(9, 'Free', '2026-06-12 20:00:00', 'V', 'C', null)], false, $now), 'from $') === false);

// The strip's date text must not use the date pills' hook (data-so-when): a click on it would reset the artist page's date filter.
soPageContentTestCheck('the strip does not use the date pills\' hook', !preg_match('/data-so-when[ >=]/', $strip) && !preg_match('/data-so-when[ >=]/', soSideNextUpHtml($events, $now)));
soPageContentTestCheck('the strip can be phone-only, with no aria-label that could go stale', strpos(soUrgencyStripHtml($events, true, $now), 'so-urgent--mobile') !== false && strpos($strip, 'so-urgent--mobile') === false && strpos($strip, 'aria-label') === false);
soPageContentTestCheck('a zero or negative limit returns nothing', soPageFaqMerge([['a?', '1']], [['b?', '2']], 0) === [] && soPageFaqMerge([['a?', '1']], [], -3) === []);
$stored = []; foreach (range(1, 12) as $i) { $stored[] = ["Stored $i?", "Answer $i."]; }
$mixed = soPageFaqMerge($stored, [['Own 1?', 'a'], ['Own 2?', 'b'], ['Own 3?', 'c'], ['Own 4?', 'd'], ['Own 5?', 'e']], 10);
soPageContentTestCheck('many stored questions still leave room for the page\'s own (4 reserved)', count($mixed) === 10 && count(array_filter($mixed, fn($qa) => strpos($qa[0], 'Own') === 0)) === 4 && $mixed[0][0] === 'Stored 1?');
soPageContentTestCheck('few stored questions: all kept, the rest filled with the page\'s own', count(soPageFaqMerge([['S1?', 'a']], [['O1?', 'b'], ['O2?', 'c']], 10)) === 3);

// Wiring.
$src = fn(string $f) => (string) file_get_contents($root . '/' . $f);
soPageContentTestCheck('the category and hub pages print the strip', strpos($src('inc/listing.php'), 'soUrgencyStripHtml(') !== false);
foreach (['inc/entity-listing.php', 'performer.php'] as $f) {
    soPageContentTestCheck("$f uses the questions, the sentence and the strip", strpos($src($f), 'soPageFaqs(') !== false && strpos($src($f), 'soPageFactsSentence(') !== false && strpos($src($f), 'soUrgencyStripHtml(') !== false);
}
soPageContentTestCheck('both location pages use the questions and the strip', substr_count($src('functions.php'), 'soPageFaqs(') === 2 && substr_count($src('functions.php'), 'soUrgencyStripHtml(') === 2);
soPageContentTestCheck('the script and its built bundle both read data-so-when-date and use the strip\'s own text hook', strpos($src('js/events-listing.js'), "[data-so-when-date]") !== false && strpos($src('js/events-listing.min.js'), 'data-so-when-date') !== false && strpos($src('js/events-listing.min.js'), 'data-so-when-text') !== false && strpos($src('js/events-listing.js'), "querySelector('[data-so-when]')") === false);
soPageContentTestCheck('the stylesheet has the strip', strpos($src('css/style.css'), '.so-urgent__cta') !== false);

if ($fail) { echo "$fail check(s) failed\n"; exit(1); }
echo "OK page content\n";
