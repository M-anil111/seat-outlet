<?php
// Include-only file: answer 404 if it is requested directly over the web (it would render a fragment or an error).
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) { http_response_code(404); exit; }
/**
 * Background work yields to visitors.
 *
 * The page warmers, the image queue, the sitemap builder and the top performers refresh all run on the same PHP workers and CPU as the
 * public pages. When the server is already busy they only make it slower (and, on a shared host, push the account over its limits), and
 * nothing is lost by skipping a turn: every one of them runs again at its next turn, and the data they refresh stays valid for hours.
 *
 * soServerBusy() is true when the one-minute load average is above the limit. The limit is SO_BG_MAX_LOAD (an absolute load average)
 * or, when that is not set, one per CPU core; a negative value (-1) means always busy, which pauses the jobs that ask (the page warmers, the
 * image and sitemap workers and the top performers refresh). With no load figure (a host that hides it) it is never busy unless a negative
 * limit is set, so nothing changes there.
 */
function soCpuCores(): int {
    static $n = null;
    if ($n !== null) return $n;
    $cpu = @file_get_contents('/proc/cpuinfo');
    $found = $cpu !== false ? (int) preg_match_all('/^processor\s*:/m', $cpu) : 0;
    return $n = max(1, $found);
}

/**
 * Free memory as a fraction (0 to 1) of what this account may use, or null when it cannot be read. The smaller of the host figure
 * (/proc/meminfo: MemAvailable over MemTotal) and the container figure (cgroup v2 memory.current over memory.max, or v1 usage over limit),
 * because a container is killed at its own limit even when the host has memory left. Only reads two small files.
 * @param string|null $meminfo text of /proc/meminfo (tests); @param int|null $cgCurrent bytes in use (tests); @param int|null $cgMax byte limit (tests)
 */
function soMemoryFreeFraction(?string $meminfo = null, ?int $cgCurrent = null, ?int $cgMax = null): ?float {
    $fractions = [];
    $mi = $meminfo ?? (is_readable('/proc/meminfo') ? @file_get_contents('/proc/meminfo') : false);
    if (is_string($mi) && preg_match('/^MemTotal:\s+(\d+)\s*kB/m', $mi, $t) && preg_match('/^MemAvailable:\s+(\d+)\s*kB/m', $mi, $a) && (int) $t[1] > 0) {
        $fractions[] = min(1.0, (int) $a[1] / (int) $t[1]);
    }
    if ($cgCurrent === null || $cgMax === null) {
        $cgCurrent = null; $cgMax = null;
        foreach ([['/sys/fs/cgroup/memory.current', '/sys/fs/cgroup/memory.max'], ['/sys/fs/cgroup/memory/memory.usage_in_bytes', '/sys/fs/cgroup/memory/memory.limit_in_bytes']] as [$cur, $max]) {
            if (!is_readable($cur) || !is_readable($max)) continue;
            $c = trim((string) @file_get_contents($cur)); $m = trim((string) @file_get_contents($max));
            if (ctype_digit($c) && ctype_digit($m)) { $cgCurrent = (int) $c; $cgMax = (int) $m; break; }   // "max" (no limit) is not a number: skipped
        }
    }
    // A limit near the 64-bit maximum means "no limit" on cgroup v1.
    if ($cgCurrent !== null && $cgMax !== null && $cgMax > 0 && $cgMax < (1 << 60)) {
        $fractions[] = max(0.0, min(1.0, 1 - $cgCurrent / $cgMax));
    }
    return $fractions ? min($fractions) : null;
}

/** True when free memory is below SO_BG_MIN_FREE_PERCENT (default 12) of what the account may use. False when memory cannot be read. */
function soMemoryTight(?float $freeFraction = null, ?float $minPercent = null): bool {
    if ($minPercent === null) { $env = getenv('SO_BG_MIN_FREE_PERCENT'); $minPercent = $env !== false && is_numeric($env) ? (float) $env : 12.0; }
    if ($minPercent <= 0) return false;   // 0 turns the memory check off
    if ($freeFraction === null) $freeFraction = soMemoryFreeFraction();
    return $freeFraction !== null && $freeFraction * 100 < $minPercent;
}

/** @param float|null $load the one-minute load average (tests); @param int|null $cores CPU cores (tests); @param float|null $limit absolute limit (tests) */
function soServerBusy(?float $load = null, ?int $cores = null, ?float $limit = null): bool {
    if ($limit === null) { $env = getenv('SO_BG_MAX_LOAD'); $limit = $env !== false && is_numeric($env) ? (float) $env : 0.0; }
    if ($limit < 0) return true;   // SO_BG_MAX_LOAD=-1 pauses the jobs that ask (and makes the tests independent of the real load)
    if ($load === null) {
        if (soMemoryTight()) return true;   // the real server only (a test that passes a load is not affected by the machine it runs on)
        $l = function_exists('sys_getloadavg') ? @sys_getloadavg() : false;
        if (!is_array($l) || !isset($l[0])) return false;
        $load = (float) $l[0];
    }
    $max = $limit > 0 ? $limit : (float) ($cores ?? soCpuCores());
    return $load > $max;
}

/** The cron scripts: stop quietly (exit 0, so no failure mail) when the server is busy. */
function soCronYieldIfBusy(string $job): void {
    if (soServerBusy()) {
        $l = function_exists('sys_getloadavg') ? @sys_getloadavg() : [0];
        $mem = soMemoryFreeFraction();
        echo $job . ': the server is busy (load ' . round((float) ($l[0] ?? 0), 2) . ($mem !== null ? ', ' . round($mem * 100) . '% memory free' : '') . '), skipping this run; the next run will do the work.' . "\n";
        exit(0);
    }
}

/** A cron that keeps a web-triggered worker's duplicate away: it records that it ran; the worker stands down while the record is fresh. */
function soCronHeartbeat(string $name): void {
    $dir = dirname(__DIR__) . '/cache';
    if (is_dir($dir) && is_writable($dir)) @touch($dir . '/' . $name . '.cron');
}
function soCronRecentlyRan(string $name, int $seconds): bool {
    $f = dirname(__DIR__) . '/cache/' . $name . '.cron';
    clearstatcache(true, $f);   // a worker that lives for a while must not read a remembered time
    return is_file($f) && time() - (int) @filemtime($f) < $seconds;
}

/**
 * One log line for a slow request, or null. $elapsedMs is the PHP run so far, $thresholdMs the limit (0 or less turns the log off), $timing the
 * Server-Timing text (soServerTimingHeader()), $load the one-minute load average or null. Only the path is kept: no query string, no address,
 * no cookie, no user agent. Control characters are removed so a crafted address cannot add lines to the log.
 */
function soSlowRequestLine(float $elapsedMs, string $uri, int $status, string $timing, ?float $load, int $thresholdMs): ?string {
    if ($thresholdMs <= 0 || $elapsedMs < $thresholdMs) return null;
    $path = (string) parse_url($uri, PHP_URL_PATH);
    $path = substr((string) preg_replace('/[^\x20-\x7e]/', '?', $path), 0, 120);
    return 'slow request: ' . ($path !== '' ? $path : '/') . ' status ' . $status . ' took ' . (int) round($elapsedMs) . ' ms'
        . ($load !== null ? ' load ' . round($load, 2) : '') . ' [' . substr((string) preg_replace('/[^\x20-\x7e]/', '?', $timing), 0, 400) . ']';
}

/** The slow request limit in ms from SO_SLOW_LOG_MS: a number is used as given (0 or less turns the log off), anything else (unset, empty, text) is the default 5000. */
function soSlowRequestLimitMs($env): int {
    return is_string($env) && is_numeric($env) ? (int) $env : 5000;
}

/**
 * Shutdown hook (registered first, so it runs before the background jobs): a page that took SO_SLOW_LOG_MS or more (default 5000, 0 turns it off)
 * leaves one line in the PHP error log with the same breakdown as the Server-Timing header, so a slow period can be explained afterwards from
 * the log alone (docs/resource-use.md). The breakdown is built without the query count (soServerTimingHeader(false)): that is one more query,
 * to a database that may be the slow part, and PHP runs this hook before it flushes the page, so the page's own header text does not exist yet.
 * Pages only: command line runs and the background jobs are not logged.
 */
function soSlowRequestLog(): void {
    if (PHP_SAPI === 'cli') return;
    $limit = soSlowRequestLimitMs(getenv('SO_SLOW_LOG_MS'));
    $start = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? 0);
    if ($limit <= 0 || $start <= 0) return;
    $elapsed = (microtime(true) - $start) * 1000;
    if ($elapsed < $limit) return;   // the common case: nothing else is computed
    try {
        $l = function_exists('sys_getloadavg') ? @sys_getloadavg() : false;
        $line = soSlowRequestLine($elapsed, (string) ($_SERVER['REQUEST_URI'] ?? '/'), (int) (http_response_code() ?: 200),
            function_exists('soServerTimingHeader') ? soServerTimingHeader(false) : '', is_array($l) && isset($l[0]) ? (float) $l[0] : null, $limit);
        if ($line !== null) error_log($line);
    } catch (\Throwable $e) { /* diagnostics only: never turn a slow page into a failed one */ }
}
