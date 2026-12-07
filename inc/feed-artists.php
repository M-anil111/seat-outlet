<?php
// Include-only file: answer 404 if it is requested directly over the web.
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; }
/**
 * The "near you" block on category and hub pages lists the artists (or teams, shows, festivals) performing near the visitor, or the popular
 * ones nationwide when no location is known, instead of repeating the event rows the national list below it already shows.
 *
 * It costs no extra ticket API call: ajax/get-home-feed.php already fetches a wide sample of events for the visitor's filters (dates, distance,
 * price, sort); the events of that sample are grouped by performer here, in the order the API returned them, so "nearest first", "soonest",
 * "best sellers" and "lowest price" rank the artists the same way they ranked the events.
 */

/** What the thing that performs is called on this page: the plural noun used in the block's title ("Popular jazz and blues artists"). */
function soFeedArtistNoun(string $family): string {
    switch ($family) {
        case 'sports':
        case '/game-day-tickets':        return 'teams';
        case 'theatre':
        case '/buy-broadway-tickets':    return 'shows';
        case 'festival':
        case '/upcoming-music-festivals': return 'festivals';
        case 'all':
        case '/buy-tickets-online':      return 'artists and teams';
        default:                         return 'artists';
    }
}

/**
 * The block's title phrase: the page's own category name plus what performs ("jazz and blues artists", "NBA teams"), or just the noun on a hub.
 * $pageNoun is the page's noun for events ("jazz and blues events" on a category page, "concerts" on a hub).
 */
function soFeedArtistLabel(string $pageNoun, string $family): string {
    $noun = soFeedArtistNoun($family);
    $pageNoun = trim($pageNoun);
    if (preg_match('/^(.+?)\s+events$/i', $pageNoun, $m) && $m[1] !== '') {
        // A festival category page sits under the concerts family but lists festivals ("music festivals"), not artists performing at them.
        if (preg_match('/festival/i', $m[1])) return $m[1];
        return $m[1] . ' ' . $noun;
    }
    return $noun;
}

/**
 * Groups formatted events (soHomeFeedFormat()) by performer. The order is the order of each performer's first event, so the API's ranking carries over.
 * Events without a performer id and name are skipped. Each artist: id, name, nextTs, nextIso, next (the next date as text), venue, loc, dist (the
 * nearest of its events, miles, or null), shows (how many of its events the sample holds), from (the lowest listed price as text), fromValue,
 * category (for the fallback picture).
 *
 * "shows" is a count within the sample the API returned for these filters, not the artist's total, so the page never words it as a total.
 */
function soFeedArtistsGroup(array $events, int $max = 48): array {
    $out = [];
    foreach ($events as $e) {
        $id = (int) ($e['performerId'] ?? 0);
        $name = trim((string) ($e['performer'] ?? ''));
        if ($id <= 0 || $name === '') continue;
        $iso = (string) ($e['iso'] ?? '');
        // The sortable moment of the event (date and time): a later show on the same day must not win over an earlier one when the API order is not chronological.
        $ts = isset($e['ts']) && is_numeric($e['ts']) ? (int) $e['ts'] : ($iso !== '' ? (int) strtotime($iso) : 0);
        $dist = isset($e['dist']) && $e['dist'] !== null ? (int) $e['dist'] : null;
        $val = isset($e['priceValue']) && is_numeric($e['priceValue']) && (float) $e['priceValue'] > 0 ? (float) $e['priceValue'] : null;
        if (!isset($out[$id])) {
            if (count($out) >= $max) continue;
            $out[$id] = [
                'id' => $id, 'name' => $name, 'nextTs' => $ts,
                'nextIso' => $iso, 'next' => (string) ($e['date'] ?? ''), 'venue' => (string) ($e['venue'] ?? ''), 'loc' => (string) ($e['loc'] ?? ''),
                'dist' => $dist, 'shows' => 0, 'from' => '', 'fromValue' => null,
                'category' => $e['defaultCategory'] ?? [], 'tab' => (string) ($e['tab'] ?? ''),
            ];
        }
        $a = &$out[$id];
        $a['shows']++;
        // The soonest dated event is the "next show"; an undated one never replaces a dated one.
        if ($iso !== '' && ($a['nextIso'] === '' || $ts < $a['nextTs'])) {
            $a['nextTs'] = $ts; $a['nextIso'] = $iso; $a['next'] = (string) ($e['date'] ?? ''); $a['venue'] = (string) ($e['venue'] ?? ''); $a['loc'] = (string) ($e['loc'] ?? '');
        }
        if ($dist !== null && ($a['dist'] === null || $dist < $a['dist'])) $a['dist'] = $dist;
        if ($val !== null && ($a['fromValue'] === null || $val < $a['fromValue'])) { $a['fromValue'] = $val; $a['from'] = (string) ($e['price'] ?? ''); }
        unset($a);
    }
    return array_values($out);
}

/**
 * One page of artists for the browser: adds the picture (a stored photo with its credit, else the category's fallback image; never an outside
 * lookup from here) and drops what the browser does not need.
 */
function soFeedArtistsPage(array $artists, int $page, int $per): array {
    $slice = array_slice($artists, max(0, ($page - 1) * $per), $per);
    // One query for the page's slugs and one for its pictures, not one of each per card.
    $warm = []; $keys = [];
    foreach ($slice as $a) {
        $warm[] = ['performer', (int) $a['id']];
        $keys[] = imageEntityKey(imageEntityTypeForPerformer(is_array($a['category']) ? $a['category'] : []), $a['name']);
    }
    if ($warm) { soSlugWarm($warm); imagePrefetch($keys); }
    $out = [];
    foreach ($slice as $a) {
        $cat = is_array($a['category']) ? $a['category'] : [];
        $img = ['url' => '', 'real' => false];
        try {
            $img = getEntityImage(imageEntityTypeForPerformer($cat), $a['name'], ['category' => $cat, 'tab' => $a['tab']]);
        } catch (\Throwable $e) {
            // A picture is decoration: the card shows the category's fallback instead of failing the block.
        }
        $out[] = [
            'id' => $a['id'], 'name' => $a['name'], 'url' => '/artist/' . soSlug('performer', $a['name'], (int) $a['id']), 'img' => (string) ($img['url'] ?? ''), 'real' => !empty($img['real']),
            'next' => $a['next'], 'nextIso' => $a['nextIso'], 'venue' => $a['venue'], 'loc' => $a['loc'], 'dist' => $a['dist'], 'shows' => $a['shows'], 'from' => $a['from'],
        ];
    }
    return $out;
}

/** n placeholder cards for the artist block (the same markup near-you.js prints while it loads), so the block holds its place from the first paint. */
function soFeedArtistSkeletonCards(int $n): string {
    return str_repeat('<div class="so-feed-card so-feed-card--skeleton so-art" aria-hidden="true"><div class="so-feed-card__img"></div><div class="so-feed-card__line"></div><div class="so-feed-card__line so-feed-card__line--short"></div><div class="so-feed-card__line so-feed-card__line--short"></div></div>', max(0, $n));
}
