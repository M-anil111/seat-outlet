<?php
require_once __DIR__ . '/../inc/cli-guard.php';
/**
 * tnRequestMulti() (functions.php) answers from the local catalog copy the same way single calls do. No network, no database: the
 * functions it depends on are stubbed. Live, 10 Dec 2026: the page prefetch (performer, category and artist-city pages) never tried the
 * copy. It spent budget tokens on listings the copy could answer and, when the budget refused, marked the page "no data" although the
 * readers below then filled it from the copy. That counter drove /ajax/health.php to ok:false (visitor no-data rate 0.78), and a page
 * marked that way is never kept by the page cache, so it was rebuilt, and asked the API again, on every view.
 * Run: php tools/test-multi-bulk-fallback.php
 */
$src = (string) file_get_contents(__DIR__ . '/../functions.php');
$code = '';
foreach (['tnUnanswered', 'tnMultiUnanswered', 'tnRequestMulti'] as $fn) {
    if (!preg_match('/^function ' . $fn . '\(.*?\n}\n/ms', $src, $m)) { echo "FAIL $fn not found in functions.php\n"; exit(1); }
    $code .= $m[0];
}

const TN_NEGATIVE_TTL = 300;
// Stubs: a scripted world. $W is reset per case. They are made from closures, so the repo-wide duplicate-function check (ci.yml) does
// not see a second top-level definition of a real function name.
$W = [];
$stubs = [
    'tnDefaultTtl' => fn($e, $p) => 600,
    'tnCacheKey' => fn($e, $p, $m) => 'k_' . md5($e . json_encode($p)),
    'tnCacheEntry' => function ($key) { global $W; return $W['stored'][$key] ?? null; },
    'tnGrace' => fn($ttl) => 60,
    'tnProfile' => fn(...$a) => null,
    'tnIdOutOfRange' => fn($e) => false,
    'cache_get' => fn($k, $ttl) => false,
    'tnStaleLimit' => fn($e) => 86400,
    'getTnAccessToken' => fn() => 'test-token',
    'tnCallerClass' => fn() => 'visitor',
    'tnBreakerOpen' => function ($f = null) { global $W; return !empty($W['breaker']); },
    'tnBreakerFamily' => fn($e) => 'events',
    'tnCallsPerSecond' => fn() => 0.75,
    'tnBudgetDir' => fn() => sys_get_temp_dir() . '/',
    'tnBudgetWait' => function (...$a) { global $W; $W['budgetAsked']++; return false; },   // the budget refuses every call
    'tnCount' => function ($k) { global $W; $W['count'][$k] = ($W['count'][$k] ?? 0) + 1; },
    'tnMarkDegraded' => function ($why = 'unknown') { global $W; $W['degraded'][] = $why; $GLOBALS['tn_degraded'] = true; },
    'tnBulkFallback' => function ($endpoint, array $params, bool $failed = false) {
        global $W;
        $W['bulkAsked'][] = $failed ? 'failed' : 'first';
        return $W['bulk'][$failed ? 'failed' : 'first'] ?? null;
    },
];
$GLOBALS['MBF_STUBS'] = $stubs;
foreach (array_keys($stubs) as $name) eval('function ' . $name . '(...$a) { return $GLOBALS[\'MBF_STUBS\'][\'' . $name . '\'](...$a); }');
eval($code);

$fail = 0;
function mbfCheck(string $what, bool $ok): void { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n"; if (!$ok) $fail++; }
function mbfReset(array $w = []): void {
    global $W;
    $W = array_merge(['stored' => [], 'breaker' => false, 'bulk' => [], 'budgetAsked' => 0, 'count' => [], 'degraded' => [], 'bulkAsked' => []], $w);
    unset($GLOBALS['tn_degraded'], $GLOBALS['tn_bulk_memo']);
}
$listing = ['/catalog/v2/events', ['filter' => 'x', 'perPage' => 10]];
$entity = ['/catalog/v2/performers/123', []];
$rows = ['results' => [['id' => 1]], 'totalCount' => 1];
$key = tnCacheKey($listing[0], $listing[1], 'GET');

// 1. A listing the copy answers: no budget token, page not degraded, the answer is kept for the readers below.
mbfReset(['bulk' => ['first' => $rows]]);
$out = tnRequestMulti([$listing]);
mbfCheck('a listing the copy can answer comes from the copy', ($out[0] ?? null) === $rows);
mbfCheck('... without asking the call budget', $W['budgetAsked'] === 0);
mbfCheck('... and the page is not marked "no data"', $W['degraded'] === [] && empty($GLOBALS['tn_degraded']));
mbfCheck('... and the readers below reuse it in this request (no second query)', ($GLOBALS['tn_bulk_memo'][$key] ?? null) === $rows);

// 2. The copy answers only after a failure (one performer by id): the budget refuses, the copy answers, the page is fine.
mbfReset(['bulk' => ['failed' => $rows]]);
$out = tnRequestMulti([$entity]);
mbfCheck('refused by the budget, then answered from the copy', ($out[0] ?? null) === $rows);
mbfCheck('... the refusal is still counted (over_budget)', ($W['count']['over_budget'] ?? 0) === 1);
mbfCheck('... and the page is not marked "no data"', $W['degraded'] === []);

// 3. Nothing anywhere: refused and no copy, the page is degraded with the reason (unchanged behaviour).
mbfReset();
$out = tnRequestMulti([$listing]);
mbfCheck('no stored copy and no catalog copy: the page is degraded, reason budget', $W['degraded'] === ['budget'] && ($out[0] ?? null) === []);

// 4. A stored copy inside its stale window stands and is counted as stale; the catalog copy is not needed.
mbfReset(['stored' => [$key => ['age' => 5000, 'data' => ['old' => true]]]]);
$out = tnRequestMulti([$listing]);
mbfCheck('a stale stored copy stands when the budget refuses', ($out[0] ?? null) === ['old' => true] && ($W['count']['stale_on_error'] ?? 0) === 1 && $W['degraded'] === []);
mbfCheck('... without a failure query on the catalog copy', !in_array('failed', $W['bulkAsked'], true));

// 5. Circuit open: the copy answers, as on the single-call path.
mbfReset(['breaker' => true, 'bulk' => ['failed' => $rows]]);
$out = tnRequestMulti([$entity]);
mbfCheck('circuit open: answered from the copy, page not degraded', ($out[0] ?? null) === $rows && $W['degraded'] === []);
mbfReset(['breaker' => true]);
tnRequestMulti([$entity]);
mbfCheck('circuit open and no copy: degraded, reason breaker', $W['degraded'] === ['breaker']);

// 6. The single-call reader uses what the prefetch read.
mbfCheck('tnRequestRaw checks the prefetch answer before querying the copy again',
    preg_match("/function tnRequestRaw\\((?:(?!\\nfunction ).)*?tn_bulk_memo'\\]\\[\\\$key\\].*?tnBulkFallback\\(\\\$endpoint, \\\$params\\);/s", $src) === 1);

echo $fail ? "$fail failed\n" : "multi bulk fallback: all passed\n";
exit($fail ? 1 : 0);
