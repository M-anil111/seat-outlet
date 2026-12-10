<?php
require_once __DIR__ . '/../inc/cli-guard.php';
/**
 * soDbRetry() when the database stays down (functions.php). No database needed: the server address points at a closed port.
 * Live, 10 Dec 2026 09:02 UTC: a 2-second database outage. The reconnect failed, which leaves the mysqli handle "not fully initialized";
 * soDbRetry() then ran the work on it anyway, PHP raised an Error (not a mysqli_sql_exception), nobody caught it and the visitor got a 500
 * (functions.php getPageRuleByPath and get_bio). Now a failed reconnect throws the usual "gone away" database error (2006), which callers
 * catch, and a later call on the same handle tries to reconnect again instead of failing with an Error.
 * Run: php tools/test-db-retry-down.php
 */
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);   // as db/config.php: every failed call throws
define('DB_HOST', '127.0.0.1');
define('DB_USER', 'nobody');
define('DB_PASS', 'not-a-real-password');
define('DB_NAME', 'none');
define('DB_PORT', 1);   // nothing listens here: every connect is refused at once

$src = (string) file_get_contents(__DIR__ . '/../functions.php');
$helpers = '';
foreach (['soDbReconnect', 'soDbEnsure', 'soDbRetry'] as $fn) {
    if (!preg_match('/^function ' . $fn . '\(.*?\n}\n/ms', $src, $m)) { fwrite(STDERR, "FAIL: $fn not found in functions.php\n"); exit(1); }
    $helpers .= $m[0];
}
eval(str_replace('$mysqli = MYSQLI', '$mysqli = null', $helpers));

$fail = 0;
function ddCheck(string $what, bool $ok): void {
    global $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
}

// A handle whose connect failed, the state a live handle is in after soDbReconnect() gave up.
$dead = mysqli_init();
try { $dead->real_connect(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT); } catch (mysqli_sql_exception $e) { /* refused, as intended */ }
$uninit = null;
try { $dead->query('SELECT 1'); } catch (Throwable $e) { $uninit = $e; }
ddCheck('setup: a handle whose connect failed raises a PHP Error, not a database exception', $uninit instanceof Error && !($uninit instanceof mysqli_sql_exception));

foreach (['first', 'second'] as $round) {
    $ran = 0; $caught = null;
    try {
        soDbRetry(function ($db) use (&$ran) { $ran++; $st = $db->prepare('SELECT 1'); return $st; }, $dead);
    } catch (Throwable $e) {
        $caught = $e;
    }
    ddCheck("$round call on a database that stays down: a mysqli_sql_exception (callers catch it), not a PHP Error", $caught instanceof mysqli_sql_exception);
    ddCheck("$round call: its code is 2006 (server gone away)", $caught instanceof mysqli_sql_exception && $caught->getCode() === 2006);
    ddCheck("$round call: the work never runs on the dead handle", $ran === 0);
}

// A caller that is not a mysqli handle still gets its work run (unchanged behaviour).
ddCheck('a non-mysqli argument still runs the work', soDbRetry(fn($db) => 'ran', null) === 'ran');

// The two callers that crashed live catch the database exception and carry on without the optional data.
ddCheck('getPageRuleByPath catches mysqli_sql_exception around soDbRetry', preg_match('/\nfunction getPageRuleByPath\((?:(?!\nfunction ).)*?soDbRetry\((?:(?!\nfunction ).)*?catch \(mysqli_sql_exception/s', $src) === 1);
ddCheck('getArtistBio catches mysqli_sql_exception around get_bio', preg_match('/\nfunction getArtistBio\((?:(?!\nfunction ).)*?try \{\s*\$bio = get_bio\(\$performerId\);\s*\} catch \(mysqli_sql_exception/s', $src) === 1);

echo $fail ? "$fail failed\n" : "db retry when the database stays down: all passed\n";
exit($fail ? 1 : 0);
