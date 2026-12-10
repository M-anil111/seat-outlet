<?php
require_once __DIR__ . '/../inc/cli-guard.php';
/**
 * The per-request cap on waiting for TicketNetwork budget tokens (inc/tn-budget.php, TN_BUDGET_PAGE_WAIT). No network, no database.
 * Live, 10 Dec 2026: a cold event page waited 1.5 s for each of up to five calls (budget;dur=7500), took 6 to 9 s and still got no
 * data. Now a page waits at most 1.5 s in all; later calls take a token only if one is there at once.
 * Run: php tools/test-budget-page-wait.php
 */
require_once __DIR__ . '/../inc/tn-budget.php';

$fail = 0;
function bwCheck(string $what, bool $ok, string $detail = ''): void {
    global $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($detail !== '' ? " ($detail)" : '') . "\n";
    if (!$ok) $fail++;
}

$dir = sys_get_temp_dir() . '/so-budget-page-wait-' . getmypid() . '/';
@mkdir($dir, 0777, true);
$reset = function () use ($dir) {
    foreach (glob($dir . '*') ?: [] as $f) @unlink($f);
    // An empty bucket: no token for a long while at this rate
    file_put_contents($dir . 'tn_bucket.json', json_encode(['tokens' => 0.0, 't' => microtime(true)]));
    unset($GLOBALS['tn_budget_waited'], $GLOBALS['so_timers']);
};
$rate = 0.01;   // one token every 100 s: every wait below runs to its limit

// 1. A visitor page making five calls against an empty bucket waits about 1.5 s in all, not 5 x 1.5 s.
$reset();
$t0 = microtime(true);
$got = 0;
for ($i = 0; $i < 5; $i++) $got += tnBudgetWait('visitor', $rate, $dir) ? 1 : 0;
$took = microtime(true) - $t0;
bwCheck('five refused calls on one page wait about 1.5 s in all', $took >= 1.3 && $took < 2.2, sprintf('%.2f s', $took));
bwCheck('none of them got a token (the bucket is empty)', $got === 0);
bwCheck('the wait is recorded for the slow-request log', ($GLOBALS['so_timers']['budget'] ?? 0) >= 1300);

// 2. After the page's wait is used up, a token that is already there is still taken at once.
file_put_contents($dir . 'tn_bucket.json', json_encode(['tokens' => 2.0, 't' => microtime(true)]));
$t0 = microtime(true);
$ok = tnBudgetWait('visitor', $rate, $dir);
bwCheck('a token that is there is still taken after the wait is used up', $ok && microtime(true) - $t0 < 0.2);

// 3. A crawler class is capped too (its wait on the main bucket counts toward the same page limit).
$reset();
$t0 = microtime(true);
for ($i = 0; $i < 3; $i++) tnBudgetWait('search', $rate, $dir);   // its own class bucket starts full; the shared bucket is empty
$took = microtime(true) - $t0;
bwCheck('a crawler page also waits about 1.5 s in all at most', $took >= 1.3 && $took < 2.2, sprintf('%.2f s', $took));

// 4. Background (cron) callers never wait and are not capped by a page's wait.
$reset();
$GLOBALS['tn_budget_waited'] = 99.0;
$t0 = microtime(true);
tnBudgetWait('background', $rate, $dir);
bwCheck('a background caller returns at once', microtime(true) - $t0 < 0.2);

// 5. A fixed clock (unit tests of the bucket) is left alone.
$reset();
$GLOBALS['tn_budget_waited'] = 99.0;
file_put_contents($dir . 'tn_bucket.json', json_encode(['tokens' => 2.0, 't' => 5000.0]));
bwCheck('a fixed-clock call still takes a token that is there', tnBudgetWait('visitor', 1.0, $dir, 1.5, 5000.0) === true);

foreach (glob($dir . '*') ?: [] as $f) @unlink($f);
@rmdir($dir);
echo $fail ? "$fail failed\n" : "budget page wait: all passed\n";
exit($fail ? 1 : 0);
