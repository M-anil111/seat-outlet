<?php
// Include-only file: answer 404 if it is requested directly over the web.
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; }
/**
 * Page content built from the events a page lists: the sentences, the questions and the urgency strip that make each page its own.
 *
 * Every statement here comes from the list in hand (the next date, the lowest listed price, the venues and cities of the listed dates, how far the
 * dates run) or repeats a policy the site already states elsewhere (the guarantee, delivery, cancellation). Nothing says "selling fast", counts
 * tickets left or promises a price, and counts are of "listed" dates because a page holds one loaded page of the API's list.
 *
 * Time: pages are cached (and a stored snapshot can be served for days when the feed is down), so the server never writes "today" or "in 3 days".
 * It writes the absolute date, and js/events-listing.js reads data-so-when-date to say Today, Tomorrow or In N days for the visitor's own calendar day
 * (and hides the strip when that date has passed). Without scripting the absolute date is shown, which is never wrong.
 */

/**
 * An event's date as the cards show it, read without assuming the fields exist: events from the local copy of the catalog carry a date but not always its
 * text parts (production, 28 Nov to 4 Dec 2026: "Trying to access array offset on null" 3,440 times from ajax/get-location-category-events.php, each one
 * a Sentry event, and cards that read "Sat, 12 Dec 26, " with nothing after the comma). Returns ts (timestamp or false), time (text, '') and text
 * ("Sat, 12 Dec 26, 8:00 PM", "Sat, 12 Dec 26" when no time is known, '' when no date).
 */
function soEventWhen(array $event): array {
    $raw = $event['date']['date'] ?? '';
    $raw = is_string($raw) ? trim($raw) : '';
    $ts = $raw !== '' ? strtotime($raw) : false;
    $time = $event['date']['text']['time'] ?? '';
    $time = is_string($time) ? trim($time) : '';
    return ['ts' => $ts ?: false, 'time' => $time, 'text' => $ts ? date('D, d M y', $ts) . ($time !== '' ? ', ' . $time : '') : ''];
}

/** Facts of a list of events (the ticket API's records): next, price, venues, cities, span. Past dates are ignored. */
function soPageFacts(array $events, ?int $now = null): array {
    $now = $now ?? time();
    $today = strtotime(date('Y-m-d', $now));
    $dated = [];
    foreach ($events as $e) {
        $raw = (string) ($e['date']['date'] ?? '');
        $ts = $raw !== '' ? strtotime($raw) : false;
        if ($ts && $ts >= $today) $dated[] = ['e' => $e, 'ts' => $ts];
    }
    usort($dated, fn($a, $b) => $a['ts'] <=> $b['ts']);
    $f = ['count' => count($dated), 'next' => null, 'nextTs' => 0, 'last' => null, 'lastTs' => 0, 'lowValue' => null, 'lowText' => '', 'lowEvent' => null, 'lowTs' => 0, 'venues' => [], 'cities' => [], 'names' => []];
    if (!$dated) return $f;
    $f['next'] = $dated[0]['e']; $f['nextTs'] = $dated[0]['ts'];
    $f['last'] = $dated[count($dated) - 1]['e']; $f['lastTs'] = $dated[count($dated) - 1]['ts'];
    foreach ($dated as $d) {
        $e = $d['e'];
        $v = (float) ($e['pricingInfo']['lowPrice']['value'] ?? 0);
        $t = function_exists('eventFromPrice') ? (string) eventFromPrice($e) : '';
        if ($v > 0 && $t !== '' && ($f['lowValue'] === null || $v < $f['lowValue'])) { $f['lowValue'] = $v; $f['lowText'] = $t; $f['lowEvent'] = $e; $f['lowTs'] = $d['ts']; }
        $vn = trim((string) ($e['venue']['text']['name'] ?? ''));
        if ($vn !== '') $f['venues'][$vn] = ($f['venues'][$vn] ?? 0) + 1;
        $cn = trim(trim((string) ($e['city']['text']['name'] ?? '')) . ', ' . (string) ($e['stateProvince']['text']['abbr'] ?? ''), ', ');
        if ($cn !== '') $f['cities'][$cn] = ($f['cities'][$cn] ?? 0) + 1;
        $nm = trim((string) ($e['text']['name'] ?? ''));
        if ($nm !== '' && !in_array($nm, $f['names'], true)) $f['names'][] = $nm;
    }
    arsort($f['venues']); arsort($f['cities']);   // most dates first; ties keep the date order (arsort is stable)
    return $f;
}

/** "A, B and C" from the first $n keys of a count map. */
function soPageList(array $map, int $n = 3): string {
    $names = array_slice(array_keys($map), 0, $n);
    if (count($names) <= 1) return (string) ($names[0] ?? '');
    $last = array_pop($names);
    return implode(', ', $names) . ' and ' . $last;
}

/** Where an event is: "Venue in City, ST". */
function soPageWhere(array $e): string {
    $vn = trim((string) ($e['venue']['text']['name'] ?? ''));
    $cn = trim(trim((string) ($e['city']['text']['name'] ?? '')) . ', ' . (string) ($e['stateProvince']['text']['abbr'] ?? ''), ', ');
    return trim(($vn !== '' ? $vn : '') . ($vn !== '' && $cn !== '' ? ' in ' : '') . $cn);
}

/**
 * One sentence of facts for under an intro: the lowest price and how far the listed dates run. '' when there is nothing dated to say.
 * $scope: "at <name>", "in <place>" or "for <name>" (what the dates are of). $startKnown: the intro has already named the first date, so the
 * sentence says only where the dates run to ("run through Feb 20, 2027") instead of repeating it.
 */
function soPageFactsSentence(array $events, string $scope, ?int $now = null, bool $startKnown = false): string {
    $f = soPageFacts($events, $now);
    if ($f['count'] === 0) return '';
    $parts = [];
    if ($f['lowText'] !== '') $parts[] = 'tickets start from ' . $f['lowText'];
    $first = date('M j, Y', $f['nextTs']); $last = date('M j, Y', $f['lastTs']);
    if ($first === $last) { if (!$startKnown) $parts[] = "the date listed is $first"; }
    else $parts[] = $startKnown ? "the dates listed run through $last" : "the dates listed run from $first to $last";
    if (!$parts) return '';
    return ucfirst(implode(', and ', $parts)) . ' ' . $scope . '.';
}

/**
 * Questions and answers built from the list, for the page kinds venue, city, county, artist, category and location. $c: name (what the page is
 * about), events, kind, noun (plural noun for the events: "events", "concerts", "games", "shows"). Returns [[question, answer], ...], at most $max.
 * The caller puts these after the questions it already has and removes repeats with soPageFaqMerge().
 */
function soPageFaqs(array $c, int $max = 10, ?int $now = null): array {
    $c += ['name' => '', 'events' => [], 'kind' => 'category', 'noun' => 'events'];
    $name = trim((string) $c['name']);
    if ($name === '') return [];
    $kind = (string) $c['kind'];
    $noun = (string) $c['noun'];
    $one = preg_replace('/s$/', '', $noun);
    $at = $kind === 'venue' ? "at $name" : (in_array($kind, ['artist', 'location'], true) ? "for $name" : "in $name");
    $f = soPageFacts((array) $c['events'], $now);
    $out = [];
    if ($f['count'] > 0) {
        $n = $f['next'];
        $nextName = trim((string) ($n['text']['name'] ?? ''));
        $out[] = ["When is the next $one $at?", 'The next date listed is ' . date('l, F j, Y', $f['nextTs']) . ($nextName !== '' ? ": $nextName" : '') . (soPageWhere($n) !== '' ? ' at ' . soPageWhere($n) : '') . '. Dates and times can change, so check the event page before you buy.'];
        if ($f['lowText'] !== '') {
            $lowName = trim((string) ($f['lowEvent']['text']['name'] ?? ''));
            $out[] = ["How much do tickets $at cost?", "Among the dates listed, tickets start from {$f['lowText']}" . ($lowName !== '' ? " for $lowName on " . date('M j', $f['lowTs']) : '') . '. Prices are set by sellers, change with demand and can be above or below face value, so compare sections on the seat map before you choose.'];
        }
        if ($kind === 'venue') {
            $names = array_slice($f['names'], 0, 3);
            if ($names) $out[] = ["What is coming up at $name?", 'The next dates listed include ' . soPageList(array_flip($names), 3) . '. Choose a date above to see its seats and prices.'];
        } else {
            if (count($f['venues']) > 1 || ($kind === 'artist' && $f['venues'])) {
                $out[] = [$kind === 'artist' ? "Which venues is $name playing?" : ($kind === 'location' ? "Where are the $name events held?" : "Which venues have events $at?"), 'The dates listed include ' . soPageList($f['venues'], 3) . '. Open a date to see its seat map.'];
            }
            if ($kind === 'artist' && count($f['cities']) > 1) {
                $out[] = ["Where is $name performing?", "The dates listed are in " . soPageList($f['cities'], 4) . '. Use the location filter above to find the date nearest to you.'];
            }
        }
        if ($f['lastTs'] > $f['nextTs']) {
            $out[] = ["How far ahead can I buy tickets $at?", 'The dates listed run from ' . date('M j, Y', $f['nextTs']) . ' to ' . date('M j, Y', $f['lastTs']) . '. New dates are added as they are announced, so check back or leave your email for an alert.'];
        }
    }
    // Policies the site already states on its event, venue and artist pages, word for word in substance.
    // "tickets for Blue Hall" and "tickets for Jane Doe" read well and do not repeat "<name> tickets" (the page's keyword phrase) once more;
    // "tickets for Austin, TX" and "tickets for Jazz in Austin, TX" do not, so city and location pages ask it without a name.
    $out[] = [in_array($kind, ['venue', 'artist'], true) ? "When will I receive my tickets for $name?" : 'When will I receive my tickets?', 'Tickets ship in time for at least one delivery attempt before the event. The event page shows the delivery options for your order.'];
    $out[] = ['What happens if an event is canceled?', 'You get a full refund (delivery fees excluded). If the event is rescheduled, your tickets stay valid for the new date. Every order is covered by our 100% guarantee.'];
    $out[] = ["Are tickets $at on Seat Outlet guaranteed?", 'Yes. Every order is covered by our 100% guarantee: valid tickets, delivery before the event, and a refund if the event is canceled and not rescheduled. Seat Outlet is a resale marketplace, so prices may be above or below face value.'];
    return array_slice($out, 0, max(0, $max));
}

/**
 * Questions [[q, a], ...] the page has already, then the fact questions, without repeats (same question ignoring case and punctuation), at most $max.
 * Up to $reserve places are kept for the fact questions, so a page with many stored questions still gets its own; stored ones that do not fit after
 * them are added last, and any beyond $max are left out.
 */
function soPageFaqMerge(array $have, array $extra, int $max = 10, int $reserve = 4): array {
    if ($max <= 0) return [];
    $key = fn($q) => trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower((string) $q)));
    $clean = function (array $list) use ($key) {
        $seen = []; $out = [];
        foreach ($list as $qa) {
            $q = (string) ($qa[0] ?? ''); $a = (string) ($qa[1] ?? '');
            if ($q === '' || $a === '' || isset($seen[$key($q)])) continue;
            $seen[$key($q)] = true;
            $out[] = [$q, $a];
        }
        return $out;
    };
    $have = $clean($have);
    $haveKeys = array_flip(array_map(fn($qa) => $key($qa[0]), $have));
    $extra = array_values(array_filter($clean($extra), fn($qa) => !isset($haveKeys[$key($qa[0])])));
    $keepHave = max(0, $max - min(count($extra), max(0, $reserve)));
    $out = array_slice($have, 0, $keepHave);
    foreach ($extra as $qa) { if (count($out) < $max) $out[] = $qa; }
    foreach (array_slice($have, $keepHave) as $qa) { if (count($out) < $max) $out[] = $qa; }
    return $out;
}

/**
 * The urgency strip: the next date, its lowest price and a button to it. data-so-when-date lets the browser say how soon it is (see the file note).
 * '' when no listed date is today or later. $mobileOnly hides it from tablet width up, for pages whose right column already has the same card
 * (it sits below the list on a phone, so the strip is the phone's copy).
 */
function soUrgencyStripHtml(array $events, bool $mobileOnly = false, ?int $now = null): string {
    $f = soPageFacts($events, $now);
    if ($f['count'] === 0 || !function_exists('soEventSlug')) return '';
    $e = $f['next'];
    $name = trim((string) ($e['text']['name'] ?? ''));
    if ($name === '') return '';
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $where = soPageWhere($e);
    $price = function_exists('eventFromPrice') ? (string) eventFromPrice($e) : '';
    $what = $h($name) . ($where !== '' ? ' &middot; ' . $h($where) : '') . ($price !== '' ? ' &middot; ' . $h(preg_match('/^from\b/i', $price) ? lcfirst($price) : 'from ' . $price) : '');
    return '<div class="so-urgent so-urgent--later' . ($mobileOnly ? ' so-urgent--mobile' : '') . '" data-so-urgent data-so-when-date="' . $h(date('Y-m-d', $f['nextTs'])) . '">'
        . '<div class="so-urgent__text"><p class="so-urgent__when"><span class="so-urgent__dot" aria-hidden="true"></span>Soonest on this page: <span data-so-when-text>' . $h(date('D, M j', $f['nextTs'])) . '</span></p>'
        . '<p class="so-urgent__what">' . $what . '</p></div>'
        . '<a class="btn btn-primary so-urgent__cta" data-so-cta href="/event/' . $h(soEventSlug($e)) . '">Get tickets for ' . $h(date('M j', $f['nextTs'])) . '</a>'
        . '</div>';
}
