<?php
/**
 * CI (needs the migrated database): an /event/ page for an event we already know is over redirects to the performer page instead of
 * answering 503 when the ticket call budget refuses the lookup. Search Console (18 Nov 2026) counted 11,582 "Server error (5xx)" pages;
 * a sample of the listed URLs showed past-dated and old-form event pages answering 503 after a 5 second wait.
 * Runs the real event gate (header.php) through PHP's built-in server with the call budget used up.
 * Event ids 9100201 and up; removed at the end. Run: php tools/test-event-over-redirect.php
 */
require_once __DIR__ . '/../inc/cli-guard.php';
foreach (['CONSUMER_KEY', 'CONSUMER_SECRET', 'GAPI_KEY', 'AWS_ACCESS_KEY', 'AWS_SECRET_KEY', 'RECAPTCHA_SECRET_KEY'] as $k) { if ((string) getenv($k) === '') putenv($k . '=test-placeholder'); }
require_once __DIR__ . '/../functions.php';

$fail = 0;
function eoCheck(string $name, $got, $want): void {
    global $fail;
    if ($got !== $want) { echo "FAIL $name: got " . var_export($got, true) . ", wanted " . var_export($want, true) . "\n"; $fail++; }
}
$root = dirname(__DIR__);
$clean = function () {
    MYSQLI->query("DELETE FROM event_redirects WHERE event_id BETWEEN 9100201 AND 9100299");
};
$clean();
$ev = fn(int $id, string $name, string $date, int $perfId = 9100201, string $perf = 'Zq Over Band') => [
    'id' => $id, 'text' => ['name' => $name], 'date' => ['date' => $date . 'T19:30:00'],
    'city' => ['text' => ['name' => 'Austin']], 'stateProvince' => ['text' => ['abbr' => 'TX']],
    'performers' => [['id' => $perfId, 'name' => $perf]], 'defaultCategory' => ['path' => '.1986.1987.'],
];
$day = fn(int $n) => date('Y-m-d', time() + $n * 86400);

// The helper, with a fixed clock.
soEventRememberMany([$ev(9100201, 'Zq Over Old', $day(-30)), $ev(9100202, 'Zq Over Recent', $day(-2)), $ev(9100203, 'Zq Upcoming', $day(10)), $ev(9100204, 'Zq Today', $day(0))], 'visit');
$old = soEventKnownOver(9100201);
eoCheck('a past event is known over', $old !== null, true);
eoCheck('it carries the performer', [$old['performer_id'], $old['performer_name']], [9100201, 'Zq Over Band']);
eoCheck('and an age past the skip threshold', $old['age'] > SO_EVENT_OVER_SKIP_DAYS * 86400, true);
$recent = soEventKnownOver(9100202);
eoCheck('an event over two days ago is known over, but younger than the skip threshold', $recent !== null && $recent['age'] < SO_EVENT_OVER_SKIP_DAYS * 86400, true);
eoCheck('an upcoming event is not known over', soEventKnownOver(9100203), null);
eoCheck('an event dated today is not known over (30 hour margin: no time of day is stored)', soEventKnownOver(9100204), null);
eoCheck('an event never seen is not known over', soEventKnownOver(9100299), null);
eoCheck('an invalid id is not known over', soEventKnownOver(0), null);
$fixedNow = strtotime($day(0) . ' 00:00:00') + 29 * 3600;
eoCheck('29 hours after the date: not over yet', soEventKnownOver(9100204, $fixedNow), null);
eoCheck('31 hours after the date: over', soEventKnownOver(9100204, $fixedNow + 2 * 3600) !== null, true);
soEventRememberMany([$ev(9100205, 'Zq No Date', '')], 'bulk');
MYSQLI->query("UPDATE event_redirects SET event_date = NULL WHERE event_id = 9100205");
eoCheck('a row without a date is not known over', soEventKnownOver(9100205), null);

// The redirect address: a visitor gets the notice, a search crawler the bare address.
eoCheck('a visitor keeps the notice', soEventNoticeLocation('/artist/x-1', 'event-past', 'Mozilla/5.0 Chrome/120'), '/artist/x-1?so_notice=event-past');
eoCheck('Googlebot gets none', soEventNoticeLocation('/artist/x-1', 'event-past', 'Mozilla/5.0 (compatible; Googlebot/2.1)'), '/artist/x-1');
eoCheck('Bingbot gets none', soEventNoticeLocation('/artist/x-1', 'event-gone', 'Mozilla/5.0 (compatible; bingbot/2.0)'), '/artist/x-1');
eoCheck('an empty user agent is a visitor', soEventNoticeLocation('/artist/x-1', 'event-past', ''), '/artist/x-1?so_notice=event-past');

// The gate in header.php uses it, before and after the lookup.
$h = (string) file_get_contents($root . '/header.php');
eoCheck('header.php checks the remembered date before the lookup', strpos($h, 'soEventKnownOver($soEvId)') !== false && strpos($h, 'soEventKnownOver($soEvId)') < strpos($h, 'getTnEventById($soEvId, true)'), true);

// End to end: the call budget is used up, so every live lookup is refused.
$cache = $root . '/cache/';
foreach (glob($cache . 'tn_bucket*.json') ?: [] as $b) { @unlink($b); }
file_put_contents($cache . 'tn_bucket.json', json_encode(['tokens' => 0, 't' => microtime(true)]));
$router = sys_get_temp_dir() . '/so-eo-router-' . getmypid() . '.php';
file_put_contents($router, "<?php\n\$p = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);\nchdir(" . var_export($root, true) . ");\nif (preg_match('#^/event/([a-z0-9-]+)\$#', \$p, \$m)) { \$_GET['slug'] = \$m[1]; \$_SERVER['SCRIPT_NAME'] = '/event.php'; require " . var_export($root . '/event.php', true) . "; return true; }\nreturn false;\n");
$env = 'TN_CALLS_PER_SECOND=0.00001 ';
foreach (['CONSUMER_KEY', 'CONSUMER_SECRET', 'GAPI_KEY', 'AWS_ACCESS_KEY', 'AWS_SECRET_KEY', 'RECAPTCHA_SECRET_KEY'] as $k) { if ((string) getenv($k) === '') $env .= $k . '=test-placeholder '; }
$port = 8400 + random_int(0, 80);
$proc = proc_open('exec env ' . $env . 'php -S 127.0.0.1:' . $port . ' ' . escapeshellarg($router), [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
usleep(900000);
$get = function (string $path, string $ua = 'Mozilla/5.0 (Windows NT 10.0) Chrome/120') use ($port) {
    $ctx = stream_context_create(['http' => ['user_agent' => $ua, 'timeout' => 40, 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 0]]);
    @file_get_contents('http://127.0.0.1:' . $port . $path, false, $ctx);
    $code = 0; $loc = ''; $GLOBALS['eoVary'] = '';
    foreach ($http_response_header ?? [] as $hd) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $hd, $m)) $code = (int) $m[1];
        if (stripos($hd, 'Location:') === 0) $loc = trim(substr($hd, 9));
        if (stripos($hd, 'Vary:') === 0) $GLOBALS['eoVary'] .= ' ' . strtolower(trim(substr($hd, 5)));
    }
    return [$code, $loc];
};
[$c1, $l1] = $get('/event/zq-over-old-9100201');
eoCheck('over for weeks, performer known, budget used up: a permanent 301, not a 503', $c1, 301);
eoCheck('it goes to the performer page, marked as a past event', strpos($l1, '/artist/') === 0 && strpos($l1, 'so_notice=event-past') !== false, true);
eoCheck('the redirect says Vary: User-Agent (its address depends on the visitor)', strpos($GLOBALS['eoVary'], 'user-agent') !== false, true);
[$c1b, $l1b] = $get('/event/zq-over-old-9100201', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)');
eoCheck('a search crawler gets the same 301 to the bare performer address (no ?so_notice)', [$c1b, strpos($l1b, '/artist/') === 0, strpos($l1b, '?') === false], [301, true, true]);
eoCheck('the crawler redirect says Vary: User-Agent too', strpos($GLOBALS['eoVary'], 'user-agent') !== false, true);
[$c2, $l2] = $get('/event/zq-over-recent-9100202');
eoCheck('over two days ago, lookup refused: 302 to the performer page, not 503', [$c2, strpos($l2, '/artist/') === 0], [302, true]);
eoCheck('the 302 says Vary: User-Agent as well', strpos($GLOBALS['eoVary'], 'user-agent') !== false, true);
[$c3] = $get('/event/zq-upcoming-9100203');
eoCheck('an upcoming event whose lookup is refused still answers 503 (retry later)', $c3, 503);
[$c4] = $get('/event/zq-never-seen-9100298');
eoCheck('an event nothing is known about, lookup refused: 503', $c4, 503);
proc_terminate($proc); proc_close($proc);   // exec: the server is the child itself, so this stops it (no orphan left)
@unlink($router);
$clean();
if ($fail) { echo "$fail check(s) failed\n"; exit(1); }
echo "ok: a known-over event redirects instead of answering 503\n";
