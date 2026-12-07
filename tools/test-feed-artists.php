<?php
/**
 * Test: the "near you" block lists artists (inc/feed-artists.php): grouping of the events sample by performer, ranking, next show, nearest distance,
 * lowest price, wording per category family, paging, placeholders, and that the page and script wire it up. Needs the migrated database
 * (the picture lookup), no ticket API. Run: php tools/test-feed-artists.php
 */
require_once __DIR__ . '/../inc/cli-guard.php';
foreach (['CONSUMER_KEY', 'CONSUMER_SECRET', 'GAPI_KEY', 'AWS_ACCESS_KEY', 'AWS_SECRET_KEY', 'RECAPTCHA_SECRET_KEY'] as $k) { if ((string) getenv($k) === '') putenv($k . '=test-placeholder'); }
require_once __DIR__ . '/../functions.php';

$fail = 0;
function faCheck(string $what, $got, $want): void {
    global $fail;
    if ($got !== $want) { echo "FAIL $what: got " . var_export($got, true) . ", wanted " . var_export($want, true) . "\n"; $fail++; }
}
$root = dirname(__DIR__);

// Wording per page.
faCheck('concert hub', soFeedArtistLabel('concerts', '/concert-tickets-for-sale'), 'artists');
faCheck('sports hub', soFeedArtistLabel('games', '/game-day-tickets'), 'teams');
faCheck('theater hub', soFeedArtistLabel('shows', '/buy-broadway-tickets'), 'shows');
faCheck('festival hub', soFeedArtistLabel('festivals', '/upcoming-music-festivals'), 'festivals');
faCheck('all events hub', soFeedArtistLabel('events', '/buy-tickets-online'), 'artists and teams');
faCheck('a festival category page names festivals, not artists', soFeedArtistLabel('music festivals events', '/concert-tickets-for-sale'), 'music festivals');
faCheck('a genre page names the genre', soFeedArtistLabel('jazz and blues events', '/concert-tickets-for-sale'), 'jazz and blues artists');
faCheck('a league page names the league', soFeedArtistLabel('NBA events', '/game-day-tickets'), 'NBA teams');
faCheck('a theater genre page', soFeedArtistLabel('comedy events', '/buy-broadway-tickets'), 'comedy shows');

// Grouping.
$ev = function (int $pid, string $name, string $iso, string $date, ?int $dist, $price, string $fmt, string $venue = 'V', string $loc = 'Austin, TX') {
    return ['performerId' => $pid, 'performer' => $name, 'iso' => $iso, 'date' => $date, 'dist' => $dist, 'priceValue' => $price, 'price' => $fmt, 'venue' => $venue, 'loc' => $loc, 'tab' => 'concerts', 'defaultCategory' => ['path' => '.1986.1987.']];
};
$events = [
    $ev(11, 'Zq Alpha', '2026-12-20', 'Sun, Dec 20, 8:00 PM', 30, 80.0, '$80', 'Far Hall', 'Dallas, TX'),
    $ev(22, 'Zq Beta', '2026-12-18', 'Fri, Dec 18, 7:00 PM', 12, 55.0, '$55'),
    $ev(11, 'Zq Alpha', '2026-12-19', 'Sat, Dec 19, 8:00 PM', 25, 45.0, '$45', 'Near Hall', 'Plano, TX'),
    $ev(0, 'No Id', '2026-12-21', 'Mon, Dec 21', 5, 10.0, '$10'),
    $ev(33, '', '2026-12-22', 'Tue, Dec 22', 5, 10.0, '$10'),
    $ev(11, 'Zq Alpha', '2027-01-05', 'Tue, Jan 5, 8:00 PM', null, null, ''),
];
$g = soFeedArtistsGroup($events);
faCheck('events without a performer id or name are skipped', array_column($g, 'id'), [11, 22]);
faCheck('artists keep the order of their first event (the API ranking)', array_column($g, 'name'), ['Zq Alpha', 'Zq Beta']);
faCheck('the shows count is the events of the sample', [$g[0]['shows'], $g[1]['shows']], [3, 1]);
faCheck('the next show is the soonest dated event', [$g[0]['nextIso'], $g[0]['next'], $g[0]['venue'], $g[0]['loc']], ['2026-12-19', 'Sat, Dec 19, 8:00 PM', 'Near Hall', 'Plano, TX']);
faCheck('the distance is the nearest event, an undated or unlocated one never replaces it', [$g[0]['dist'], $g[1]['dist']], [25, 12]);
faCheck('the price is the lowest listed value, with its text', [$g[0]['fromValue'], $g[0]['from']], [45.0, '$45']);
// A later show on the same day does not win when the API order is not chronological.
$same = [
    ['performerId' => 5, 'performer' => 'Zq Same', 'iso' => '2026-12-18', 'ts' => strtotime('2026-12-18 21:00:00'), 'date' => 'Fri, Dec 18, 9:00 PM', 'venue' => 'Late Room', 'loc' => 'Austin, TX', 'dist' => null, 'priceValue' => null, 'price' => ''],
    ['performerId' => 5, 'performer' => 'Zq Same', 'iso' => '2026-12-18', 'ts' => strtotime('2026-12-18 14:00:00'), 'date' => 'Fri, Dec 18, 2:00 PM', 'venue' => 'Matinee Room', 'loc' => 'Austin, TX', 'dist' => null, 'priceValue' => null, 'price' => ''],
];
$sg = soFeedArtistsGroup($same);
faCheck('on the same day the earlier show is the next show', [$sg[0]['next'], $sg[0]['venue']], ['Fri, Dec 18, 2:00 PM', 'Matinee Room']);
faCheck('the cap limits the number of artists', count(soFeedArtistsGroup($events, 1)), 1);
faCheck('no events, no artists', soFeedArtistsGroup([]), []);

// Paging and the browser's fields.
$many = [];
for ($i = 1; $i <= 20; $i++) { $many[] = $ev(100 + $i, 'Zq Artist ' . $i, '2026-12-' . sprintf('%02d', $i), 'Day ' . $i, $i, 20.0 + $i, '$' . (20 + $i)); }
$all = soFeedArtistsGroup($many);
$p1 = soFeedArtistsPage($all, 1, 8);
$p3 = soFeedArtistsPage($all, 3, 8);
faCheck('a full page', count($p1), 8);
faCheck('the last page holds the rest', count($p3), 4);
faCheck('a page past the end is empty', soFeedArtistsPage($all, 4, 8), []);
faCheck('a card links to the artist page', $p1[0]['url'], '/artist/' . soSlug('performer', 'Zq Artist 1', 101));
faCheck('a card carries a picture address (stored photo or the category fallback)', is_string($p1[0]['img']) && $p1[0]['img'] !== '', true);
faCheck('a card carries what the browser prints', array_keys($p1[0]), ['id', 'name', 'url', 'img', 'real', 'next', 'nextIso', 'venue', 'loc', 'dist', 'shows', 'from']);

// Placeholders.
faCheck('eight placeholder cards', substr_count(soFeedArtistSkeletonCards(8), 'so-feed-card--skeleton'), 8);
faCheck('none for zero or fewer', [soFeedArtistSkeletonCards(0), soFeedArtistSkeletonCards(-1)], ['', '']);

// Wiring.
$fn = (string) file_get_contents($root . '/functions.php');
faCheck('the explore bar sends the view and the label to the script', strpos($fn, 'data-view="artists" data-artist-label="') !== false, true);
faCheck('the section title uses the artist label', strpos($fn, 'Explore <?php echo htmlspecialchars($artistLabel') !== false, true);
$ajax = (string) file_get_contents($root . '/ajax/get-home-feed.php');
faCheck('events carry a sortable timestamp', strpos($ajax, "'ts' => \$ts ?: null") !== false, true);
faCheck('after the far-location fallback the answer keeps the nearest distance', strpos($ajax, '$closestArtist !== null ? $closestArtist : $closest') !== false, true);
faCheck('the feed answers view=artists from the same wide sample', strpos($ajax, "soQs('view') === 'artists'") !== false && strpos($ajax, 'soFeedArtistsPage(') !== false, true);
faCheck('artist answers have their own cache key', strpos($ajax, "'nearartists_'") !== false, true);
faCheck('events carry the performer id and the numeric price', strpos($ajax, "'performerId' =>") !== false && strpos($ajax, "'priceValue' =>") !== false, true);
$js = (string) file_get_contents($root . '/js/near-you.js');
faCheck('the script asks for the artists view', strpos($js, "(artists ? '&view=artists' : '')") !== false, true);
faCheck('the failure message names what the block lists', strpos($js, "Could not load ' + esc(subject) + ' near you right now.") !== false, true);
faCheck('the script words one show as 1 show', strpos($js, "a.shows === 1 ? ' show' : ' shows'") !== false, true);
faCheck('the script prints artist cards', strpos($js, 'function artistCard(') !== false && strpos($js, 'data.artists') !== false, true);
if ($fail) { echo "$fail check(s) failed\n"; exit(1); }
echo "feed artists: all passed\n";
