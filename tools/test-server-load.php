<?php
/**
 * CI: background work yields to visitors (inc/server-load.php). The page warmers, the image queue, the sitemap builder and the top performers
 * refresh share the PHP workers and the CPU with the public pages; on a busy server they skip their turn instead of making it worse. The web
 * triggered image and sitemap workers also stand down while their cron is running (it leaves a heartbeat). Nothing changes when the server is
 * quiet or hides its load. Run: php tools/test-server-load.php
 */
require_once __DIR__ . '/../inc/cli-guard.php';
foreach (['CONSUMER_KEY', 'CONSUMER_SECRET', 'GAPI_KEY', 'AWS_ACCESS_KEY', 'AWS_SECRET_KEY', 'RECAPTCHA_SECRET_KEY'] as $k) { if ((string) getenv($k) === '') putenv($k . '=test-placeholder'); }
putenv('SO_BG_MAX_LOAD');
require_once __DIR__ . '/../functions.php';

$fail = 0;
function slCheck(string $name, $got, $want): void {
    global $fail;
    if ($got !== $want) { echo "FAIL $name: got " . var_export($got, true) . ", wanted " . var_export($want, true) . "\n"; $fail++; }
}
$root = dirname(__DIR__);

// The rule: busy above one load per core, or above SO_BG_MAX_LOAD.
slCheck('quiet: 0.5 on 4 cores', soServerBusy(0.5, 4, 0.0), false);
slCheck('at the limit: 4.0 on 4 cores', soServerBusy(4.0, 4, 0.0), false);
slCheck('busy: 4.1 on 4 cores', soServerBusy(4.1, 4, 0.0), true);
slCheck('one core, load 1.2: busy', soServerBusy(1.2, 1, 0.0), true);
slCheck('an absolute limit wins over the core count', soServerBusy(3.0, 16, 2.0), true);
slCheck('an absolute limit above the load: quiet', soServerBusy(3.0, 1, 5.0), false);
putenv('SO_BG_MAX_LOAD=0.0001');
slCheck('the environment limit is read (always busy at 0.0001)', soServerBusy(0.5, 64), true);
putenv('SO_BG_MAX_LOAD=100000');
slCheck('the environment limit is read (never busy at 100000)', soServerBusy(50.0, 1), false);
putenv('SO_BG_MAX_LOAD=not-a-number');
slCheck('a bad environment value is ignored (falls back to cores)', soServerBusy(0.1, 4), false);
putenv('SO_BG_MAX_LOAD');
slCheck('a negative limit always means busy, whatever the load', soServerBusy(0.0, 64, -1.0), true);
putenv('SO_BG_MAX_LOAD=-1');
slCheck('SO_BG_MAX_LOAD=-1 pauses background work', soServerBusy(), true);
putenv('SO_BG_MAX_LOAD');
slCheck('there is at least one core', soCpuCores() >= 1, true);
$l = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
slCheck('with no argument it reads the real load without failing', is_bool(soServerBusy()), true);

// Memory: free memory below SO_BG_MIN_FREE_PERCENT (default 12) of what the account may use also means busy (the database was being restarted
// by the server when memory ran short, which a CPU load figure never shows).
$mi = "MemTotal:       8000000 kB\nMemFree:         100000 kB\nMemAvailable:   4000000 kB\n";
slCheck('memory: host figure 50% free', soMemoryFreeFraction($mi, null, null) !== null && abs(soMemoryFreeFraction($mi, 0, 0) - 0.5) < 0.001, true);
slCheck('memory: the container figure wins when it is tighter', abs(soMemoryFreeFraction($mi, 900, 1000) - 0.1) < 0.001, true);
slCheck('memory: the host figure wins when it is tighter', abs(soMemoryFreeFraction($mi, 100, 1000) - 0.5) < 0.001, true);
slCheck('memory: no limit in the container is ignored', abs(soMemoryFreeFraction($mi, 5, PHP_INT_MAX) - 0.5) < 0.001, true);
slCheck('memory: an unreadable meminfo is not a figure', soMemoryFreeFraction('garbage', 0, 0), null);
slCheck('memory: 20% free is fine at the default', soMemoryTight(0.20, 12.0), false);
slCheck('memory: 8% free is tight at the default', soMemoryTight(0.08, 12.0), true);
slCheck('memory: exactly at the limit is not tight', soMemoryTight(0.12, 12.0), false);
slCheck('memory: no figure means not tight (nothing changes where it cannot be read)', soMemoryTight(null, 12.0) === (soMemoryFreeFraction() !== null && soMemoryFreeFraction() * 100 < 12.0), true);
slCheck('memory: a limit of 0 turns the check off', soMemoryTight(0.01, 0.0), false);
// The cgroup figure: the process's own cgroup, the first level with a numeric limit, and reclaimable file cache not counted as used.
$cgRoot = sys_get_temp_dir() . '/zq_cg_' . getmypid();
$mk = function (string $dir, array $files) { @mkdir($dir, 0777, true); foreach ($files as $n => $c) file_put_contents($dir . '/' . $n, $c); };
$mk($cgRoot . '/svc/app', ['memory.current' => "900\n", 'memory.max' => "max\n", 'memory.stat' => "anon 500\ninactive_file 300\n"]);
$mk($cgRoot . '/svc', ['memory.current' => "950\n", 'memory.max' => "1000\n", 'memory.stat' => "anon 600\ninactive_file 400\n"]);
$mk($cgRoot, ['memory.current' => "9999\n", 'memory.max' => "max\n"]);
slCheck('cgroup v2: the limit is found on the parent of the process cgroup, cache is subtracted', soCgroupMemory($cgRoot, "0::/svc/app\n"), [550, 1000]);
slCheck('cgroup v2: no numeric limit anywhere gives no figure', soCgroupMemory($cgRoot, "0::/\n"), null);
$mk($cgRoot . '/memory/box', ['memory.usage_in_bytes' => "800\n", 'memory.limit_in_bytes' => "2000\n", 'memory.stat' => "cache 500\ntotal_inactive_file 200\n"]);
slCheck('cgroup v1: the memory controller line is used, total_inactive_file is subtracted', soCgroupMemory($cgRoot, "4:cpu:/x\n3:memory:/box\n"), [600, 2000]);
slCheck('cgroup: a limit near the 64-bit maximum means no limit', (function () use ($cgRoot, $mk) { $mk($cgRoot . '/memory/open', ['memory.usage_in_bytes' => "5\n", 'memory.limit_in_bytes' => "9223372036854771712\n"]); return soCgroupMemory($cgRoot, "3:memory:/open\n"); })(), null);
slCheck('cgroup: a path with .. cannot leave the root', soCgroupMemory($cgRoot, "0::/../../etc\n"), null);
exec('rm -rf ' . escapeshellarg($cgRoot));

// The scheduled jobs yield on memory too; the web-triggered refreshes keep the CPU-only rule (a squeeze must not let their data go stale).
putenv('SO_BG_MIN_FREE_PERCENT=101');   // always tight, whatever the machine has (an unreadable figure is never tight, so skip where there is none)
if (soMemoryFreeFraction() !== null) {
    slCheck('memory: the environment limit is read (tight above 100)', soBackgroundShouldYield(), true);
    slCheck('memory: soServerBusy() stays CPU-only (the web refreshes use it)', soServerBusy(0.1, 4, 0.0), false);
}
putenv('SO_BG_MIN_FREE_PERCENT=not-a-number');
slCheck('memory: a bad environment value falls back to 12 (8% free is tight, 20% is not)', [soMemoryTight(0.08), soMemoryTight(0.20)], [true, false]);
putenv('SO_BG_MIN_FREE_PERCENT');
slCheck('the skip message names memory when memory is the reason', (function () { putenv('SO_BG_MIN_FREE_PERCENT=101'); if (soMemoryFreeFraction() === null) { putenv('SO_BG_MIN_FREE_PERCENT'); return true; } $o = shell_exec('SO_BG_MIN_FREE_PERCENT=101 SO_BG_MAX_LOAD=100000 php -r ' . escapeshellarg("require " . var_export(dirname(__DIR__) . '/inc/server-load.php', true) . "; soCronYieldIfBusy('zq');") . ' 2>&1'); putenv('SO_BG_MIN_FREE_PERCENT'); return strpos((string) $o, 'short of memory') !== false; })(), true);
slCheck('soBackgroundShouldYield follows the CPU rule too', (function () { putenv('SO_BG_MAX_LOAD=-1'); $r = soBackgroundShouldYield(); putenv('SO_BG_MAX_LOAD'); return $r; })(), true);

// Heartbeat.
@unlink($root . '/cache/zq_test.cron');
slCheck('no heartbeat: not recently ran', soCronRecentlyRan('zq_test', 60), false);
soCronHeartbeat('zq_test');
slCheck('after a heartbeat: recently ran', soCronRecentlyRan('zq_test', 60), true);
touch($root . '/cache/zq_test.cron', time() - 120);
slCheck('an old heartbeat does not count', soCronRecentlyRan('zq_test', 60), false);
@unlink($root . '/cache/zq_test.cron');

// The wiring: each cron yields when busy (run for real with a limit nothing can stay under: they exit at once, with no network), the
// web-triggered workers check both, and the heartbeats are written by the crons whose workers they silence.
foreach (['warm-listings', 'warm-event-details', 'resolve-images', 'warm-snapshots', 'resolve-counties', 'build-search-vocab'] as $job) {
    $out = []; $rc = 0;
    exec('SO_BG_MAX_LOAD=-1 php ' . escapeshellarg($root . '/cron/' . $job . '.php') . ' 2>&1', $out, $rc);
    $text = implode("\n", $out);
    slCheck("$job: exits 0 and says it skipped because the server is busy", [$rc, strpos($text, 'the server is busy') !== false], [0, true]);
}
// The senders and indexnow: a real run yields, --help and --dry-run always answer.
foreach (['send-alerts', 'send-price-alerts', 'indexnow'] as $job) {
    $out = []; $rc = 0;
    exec('SO_BG_MAX_LOAD=-1 SO_INDEXNOW_KEY=zqtestkey12345 php ' . escapeshellarg($root . '/cron/' . $job . '.php') . ' --help 2>&1', $out, $rc);
    slCheck("$job --help answers even when the server is busy", [$rc, strpos(implode("\n", $out), 'Usage') !== false], [0, true]);
    $out = []; $rc = 0;
    exec('SO_BG_MAX_LOAD=-1 SO_INDEXNOW_KEY=zqtestkey12345 php ' . escapeshellarg($root . '/cron/' . $job . '.php') . ' 2>&1', $out, $rc);
    slCheck("$job: a real run exits 0 and says it skipped because the server is busy", [$rc, strpos(implode("\n", $out), 'the server is busy') !== false], [0, true]);
    $src = (string) file_get_contents($root . '/cron/' . $job . '.php');
    slCheck("$job yields only after the options are read and only when not a dry run", strpos($src, "if (!\$dry) soCronYieldIfBusy('$job')") > strpos($src, "\$dry = isset(\$opts['dry-run'])"), true);
}
// The feed refreshers do not yield (their cached data ages out of the pages if they skip for long).
foreach (['home-events', 'home-categories', 'home-venues', 'home-top-performers'] as $job) {
    slCheck("$job does not skip on a busy server", strpos((string) file_get_contents($root . '/cron/' . $job . '.php'), 'soCronYieldIfBusy') === false, true);
}
$ws = (string) file_get_contents($root . '/cron/warm-snapshots.php');
slCheck('warm-snapshots reads --status before it yields', strpos($ws, "isset(\$opts['status'])") < strpos($ws, "soCronYieldIfBusy('warm-snapshots')"), true);
slCheck('warm-snapshots also stops in the middle of a run when busy', strpos($ws, '% 25 === 0 && soBackgroundShouldYield()') !== false, true);
slCheck('resolve-images leaves a heartbeat', strpos((string) file_get_contents($root . '/cron/resolve-images.php'), "soCronHeartbeat('image_worker')") !== false, true);
slCheck('build-sitemaps leaves a heartbeat', strpos((string) file_get_contents($root . '/cron/build-sitemaps.php'), "soCronHeartbeat('sitemap_worker')") !== false, true);
slCheck('the image worker stands down for the cron or a busy server', strpos((string) file_get_contents($root . '/inc/images.php'), "soCronRecentlyRan('image_worker', 1800) || soServerBusy()") !== false, true);
slCheck('the sitemap worker stands down for the cron or a busy server', strpos((string) file_get_contents($root . '/inc/sitemap-build.php'), "soCronRecentlyRan('sitemap_worker', 7 * 3600) || soServerBusy()") !== false, true);
slCheck('the top performers refresh yields', strpos((string) file_get_contents($root . '/inc/top-performers.php'), 'if (soServerBusy()) return;') !== false, true);
slCheck('the ticket-catalog import is not touched (it has its own guards and the owner decides)', strpos((string) file_get_contents($root . '/cron/tn-bulk-import.php'), 'soServerBusy') === false, true);

if ($fail) { echo "$fail check(s) failed\n"; exit(1); }
echo "ok: background work yields to visitors and its web duplicates stand down\n";
