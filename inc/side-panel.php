<?php
// Include-only file: answer 404 if it is requested directly over the web.
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; }
/**
 * The right-hand column of listing, category, venue and city pages: tools for the list beside it, above the guarantee card and the ads.
 *
 *   Next up       the soonest date on the page, how soon it is in plain words, its lowest listed price and a button to it. Only facts the
 *                 list holds are stated: no "selling fast", no counts of tickets left.
 *   Quick filters one-tap links for dates, price and sort, built on the page's own filter parameters (when, max, sort), so they reuse the
 *                 server-side filtering and the address stays shareable. The active ones are marked and a link clears them.
 *   Quick find    a box that narrows the dates already on the page as you type (js/events-listing.js), with a link to search the whole site.
 *
 * Every function takes the events (the ticket API's records) or plain values, so tests can call them on made-up data.
 */

/** The soonest event that has not passed: ['event' => record, 'ts' => timestamp, 'days' => whole days from today], or null. */
function soSideNextEvent(array $events, ?int $now = null): ?array {
    $now = $now ?? time();
    $today = strtotime(date('Y-m-d', $now));
    $best = null;
    foreach ($events as $e) {
        $raw = (string) ($e['date']['date'] ?? '');
        $ts = $raw !== '' ? strtotime($raw) : false;
        if (!$ts || $ts < $today) continue;
        if ($best === null || $ts < $best['ts']) $best = ['event' => $e, 'ts' => $ts];
    }
    if ($best === null) return null;
    $best['days'] = (int) round((strtotime(date('Y-m-d', $best['ts'])) - $today) / 86400);
    return $best;
}

/** How soon, in plain words: "Today", "Tomorrow", "In 5 days", or the date when it is more than a month away. */
function soSideSoonText(int $days, int $ts): string {
    if ($days <= 0) return 'Today';
    if ($days === 1) return 'Tomorrow';
    if ($days <= 30) return 'In ' . $days . ' days';
    return date('D, M j', $ts);
}

/** The label of the button: the date it is for. */
function soSideCtaText(int $days, int $ts): string {
    if ($days <= 0) return 'Get tickets for today';
    if ($days === 1) return 'Get tickets for tomorrow';
    return 'Get tickets for ' . date('M j', $ts);
}

/** "Next up" card with the urgency of the soonest date. '' when the page has no dated event. */
function soSideNextUpHtml(array $events, ?int $now = null): string {
    $n = soSideNextEvent($events, $now);
    if ($n === null) return '';
    $e = $n['event'];
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $name = trim((string) ($e['text']['name'] ?? ''));
    if ($name === '') return '';
    $venue = trim((string) ($e['venue']['text']['name'] ?? ''));
    $place = trim((string) ($e['city']['text']['name'] ?? '') . ', ' . (string) ($e['stateProvince']['text']['abbr'] ?? ''), ', ');
    $meta = array_filter([date('D, M j', $n['ts']), $venue, $place]);
    $from = function_exists('eventFromPrice') ? (string) eventFromPrice($e) : '';
    $tone = $n['days'] <= 1 ? 'now' : ($n['days'] <= 7 ? 'week' : 'later');
    $out = '<div class="so-side-card so-next so-next--' . $tone . '" data-so-next>'
        . '<p class="so-next__kicker"><span class="so-next__dot" aria-hidden="true"></span>Soonest on this page &middot; ' . $h(soSideSoonText($n['days'], $n['ts'])) . '</p>'
        . '<h2 class="so-side-card__title so-next__name">' . $h($name) . '</h2>'
        . '<p class="so-next__meta">' . $h(implode(' · ', $meta)) . '</p>'
        . ($from !== '' ? '<p class="so-next__price">Tickets ' . $h(preg_match('/^from\b/i', $from) ? lcfirst($from) : 'from ' . $from) . '</p>' : '')
        . '<a class="btn btn-primary so-next__cta" href="/event/' . $h(soEventSlug($e)) . '">' . $h(soSideCtaText($n['days'], $n['ts'])) . '</a>'
        . '</div>';
    return $out;
}

/** The address of the same page with some filter values changed ('' removes one; a default sort is left out). */
function soSideFilterUrl(string $basePath, array $q, string $defaultSort): string {
    if (($q['sort'] ?? '') === $defaultSort) $q['sort'] = '';
    $q = array_filter($q, fn($v) => $v !== '' && $v !== 0 && $v !== null);
    return $basePath . ($q ? '?' . http_build_query($q) : '');
}

/** One-tap date, price and sort links. $when, $sort and $max are the page's current values. */
function soSideQuickFiltersHtml(string $basePath, string $when, string $sort, int $max, string $defaultSort, bool $price = true): string {
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $cur = ['when' => $when, 'sort' => $sort, 'max' => $max];
    $chip = function (string $key, $value, string $label) use ($basePath, $cur, $defaultSort, $h) {
        $on = (string) $cur[$key] === (string) $value;
        $next = $cur; $next[$key] = $on ? ($key === 'sort' ? $defaultSort : '') : $value;   // a second tap on an active chip clears it
        return '<a class="so-qf__chip' . ($on ? ' is-on' : '') . '" href="' . $h(soSideFilterUrl($basePath, $next, $defaultSort)) . '"' . ($on ? ' aria-current="true"' : '') . '>' . $h($label) . '</a>';
    };
    // A value the page is filtered by but the chips do not offer (a picked date, a $25 or $200 cap) gets its own marked chip, so the active state is always visible.
    $whenKeys = array_keys(LISTING_WHEN);
    $whenLabels = LISTING_WHEN;
    if ($when !== '' && !isset(LISTING_WHEN[$when])) {
        $whenKeys[] = $when;
        $whenLabels[$when] = function_exists('soWhenLabel') ? (string) soWhenLabel($when) : $when;
    }
    $priceKeys = array_slice(array_keys(LISTING_PRICE), 1, 2, true);
    if ($max > 0 && isset(LISTING_PRICE[$max]) && !in_array($max, $priceKeys, true)) $priceKeys[] = $max;
    $groups = ['When' => array_map(fn($k) => $chip('when', $k, $whenLabels[$k]), $whenKeys)];
    if ($price) $groups['Price'] = array_map(fn($k) => $chip('max', $k, LISTING_PRICE[$k]), $priceKeys);
    $groups['Sort'] = array_map(fn($k) => $chip('sort', $k, LISTING_SORT[$k]), array_keys(LISTING_SORT));
    $active = ($when !== '' ? 1 : 0) + ($price && $max > 0 ? 1 : 0) + ($sort !== $defaultSort ? 1 : 0);
    $out = '<div class="so-side-card so-qf" data-so-qf><h2 class="so-side-card__title">Quick filters</h2>';
    foreach ($groups as $label => $chips) {
        $out .= '<p class="so-qf__label">' . $h($label) . '</p><div class="so-qf__row">' . implode('', $chips) . '</div>';
    }
    if ($active > 0) $out .= '<a class="so-qf__clear" href="' . $h($basePath) . '">Clear filters</a>';
    return $out . '</div>';
}

/** The quick find box. js/events-listing.js narrows the dates on the page (.performer-event-item rows) as you type. */
function soSideFindHtml(string $placeholder = 'Search dates, venues or cities'): string {
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    // Printed open (a box that appeared after the script ran would push the card and the ad below it down); without scripting it is hidden at once.
    return '<div class="so-side-card so-find" data-so-find-card><noscript><style>.so-find{display:none}</style></noscript>'
        . '<label class="so-side-card__title" for="soFind">Quick find</label>'
        . '<input id="soFind" class="so-find__input" type="search" placeholder="' . $h($placeholder) . '" autocomplete="off" data-so-find>'
        . '<p class="so-find__hint" data-so-find-hint role="status" aria-live="polite"></p>'
        . '</div>';
}

/**
 * The whole panel. $c: events (records), basePath, when, sort, max, defaultSort, filters (bool: the page filters on the server, so show the quick
 * filters), price (bool, default true: the price chips; false where the page takes no price cap), next (bool, default true: show the
 * next-date card), find (bool, default true).
 */
function soSidePanel(array $c): string {
    $c += ['events' => [], 'basePath' => '', 'when' => '', 'sort' => 'popular', 'max' => 0, 'defaultSort' => 'popular', 'filters' => false, 'price' => true, 'next' => true, 'find' => true];
    $out = '';
    if ($c['next']) $out .= soSideNextUpHtml($c['events']);
    if ($c['filters'] && $c['basePath'] !== '') $out .= soSideQuickFiltersHtml($c['basePath'], (string) $c['when'], (string) $c['sort'], (int) $c['max'], (string) $c['defaultSort'], (bool) $c['price']);
    if ($c['find'] && count($c['events']) > 3) $out .= soSideFindHtml();
    return $out;
}
