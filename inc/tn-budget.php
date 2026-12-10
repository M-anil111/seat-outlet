<?php
/**
 * Shared budget for live TicketNetwork calls, single-flight on cold keys, and Retry-After handling. Kept apart from functions.php
 * so tools/test-tn-budget.php can load it on its own. Every function takes its file or clock as a parameter where a test needs one.
 *
 * Budget: a token bucket shared by every PHP process (web requests, crons, crawlers). Visitors (web requests) may use the whole
 * bucket and wait up to 1.5 seconds for a token. Background work (CLI crons) may use only the upper half, so a warmer can never
 * use up the calls a visitor needs. The rate is TN_CALLS_PER_SECOND (default 0.75, which is 45 a minute; 0 turns the budget off). Lower it while 429s
 * continue; raise it only when TicketNetwork confirms a higher limit.
 */

/**
 * Each family of live calls has its own circuit, so a throttle on event lists does not stop performer or venue lookups (and the
 * other way round). Calls with no endpoint in hand (crons, the sitemap build) check every family.
 */
const TN_BREAKER_FAMILIES = ['events', 'reference'];

/** The family of an endpoint: event lists, details and search are "events"; everything else is "reference". */
function tnBreakerFamily($endpoint): string {
    $e = trim((string) $endpoint, '/');
    return (strpos($e, 'catalog/v2/events') === 0 || strpos($e, 'events/search') !== false) ? 'events' : 'reference';
}

/**
 * Today's TicketNetwork outcome counts (cache/tn_stats_<date>.json) as per-page shares. "pages" is counted once per visitor page that
 * needed an answer (tnCount), "no_data" once per page that got none, "pages_suspect" once per page that kept a stored list because the
 * live answer came back empty. The alert flag is on when either share passes 20% over at least 50 pages, so a quiet hour with one
 * failure does not page anyone, and a long empty-feed flap is not hidden behind a low no-data rate.
 */
function tnStatsSummary(array $stats): array {
    $pages = (int) ($stats['pages'] ?? 0);
    // Both are counted once per page, so no_data can never exceed pages. A larger value is what a day's file holds when the "pages"
    // counter was added mid-day (deployed after no_data had been counting): clamp, so the share is never over 100% and a stale
    // leftover cannot raise an alert.
    $noData = min($pages, (int) ($stats['no_data'] ?? 0));
    $suspect = min($pages, (int) ($stats['pages_suspect'] ?? 0));
    $rate = $pages > 0 ? $noData / $pages : 0.0;
    $suspectRate = $pages > 0 ? $suspect / $pages : 0.0;
    $liveCalls = (int) ($stats['live_call'] ?? 0);
    $share = fn(int $part, int $whole): float => $whole > 0 ? round(min(1.0, $part / $whole), 3) : 0.0;
    // Visitors only: pages and no-data pages left after the crawlers and the beta-address hits. A crawler held to its share of the
    // budget is expected to get stored copies or a 503, so the alert is about people; the figures above stay for every page. A bot hit on
    // the beta address is in both groups, so the visitor count can be slightly low, never high.
    $visitorPages = max(0, $pages - min($pages, (int) ($stats['pages_bot'] ?? 0)) - min($pages, (int) ($stats['pages_direct'] ?? 0)));
    $visitorNoData = min($visitorPages, max(0, $noData - min($noData, (int) ($stats['no_data_bot'] ?? 0)) - min($noData, (int) ($stats['no_data_direct'] ?? 0))));
    $visitorRate = $visitorPages > 0 ? $visitorNoData / $visitorPages : 0.0;
    // Why pages had no data, for visitors and for crawlers (keys no_data_why_<reason>, with the crawler share under _bot; beta-address hits
    // are not separated here). The reasons are a fixed set written by tnMarkDegraded(): breaker, budget, throttled, api_error, coalesced, unknown.
    $why = ['visitor' => [], 'bot' => []];
    foreach ($stats as $k => $n) {
        if (strpos((string) $k, 'no_data_why_') !== 0 || substr((string) $k, -4) === '_bot' || substr((string) $k, -7) === '_direct') continue;
        $reason = substr((string) $k, strlen('no_data_why_'));
        $bot = min((int) $n, (int) ($stats[$k . '_bot'] ?? 0));
        if ($bot > 0) $why['bot'][$reason] = $bot;
        if ((int) $n - $bot > 0) $why['visitor'][$reason] = (int) $n - $bot;
    }
    $families = [];
    foreach (['google', 'bing', 'search_other', 'seo', 'ai', 'other'] as $fam) {
        $row = ['liveCalls' => (int) ($stats['live_call_bot_' . $fam] ?? 0), 'overBudget' => (int) ($stats['over_budget_bot_' . $fam] ?? 0), 'noData' => (int) ($stats['no_data_bot_' . $fam] ?? 0)];
        if ($row['liveCalls'] || $row['overBudget'] || $row['noData']) $families[$fam] = $row;
    }
    // Visitors who send no browser signals (see soLooksLikeBrowser()): probably scripts the crawler list does not know. The rest are
    // the likely-human pages, the figure that says whether real people are being turned away.
    $nonBrowserPages = min($visitorPages, (int) ($stats['pages_nobrowser'] ?? 0));
    $nonBrowserNoData = min($nonBrowserPages, (int) ($stats['no_data_nobrowser'] ?? 0));
    $humanPages = max(0, $visitorPages - $nonBrowserPages);
    $humanNoData = min($humanPages, max(0, $visitorNoData - $nonBrowserNoData));
    $botPages = min($pages, (int) ($stats['pages_bot'] ?? 0));
    $directPages = min($pages, (int) ($stats['pages_direct'] ?? 0));
    $botCalls = min($liveCalls, (int) ($stats['live_call_bot'] ?? 0));
    $directCalls = min($liveCalls, (int) ($stats['live_call_direct'] ?? 0));
    return ['pages' => $pages, 'noData' => $noData, 'rate' => round($rate, 3), 'visitorPages' => $visitorPages, 'visitorNoData' => $visitorNoData, 'visitorRate' => round($visitorRate, 3), 'likelyHumanPages' => $humanPages, 'likelyHumanNoData' => $humanNoData, 'likelyHumanRate' => $humanPages > 0 ? round($humanNoData / $humanPages, 3) : 0.0, 'nonBrowserPages' => $nonBrowserPages, 'nonBrowserLiveCalls' => min($liveCalls, (int) ($stats['live_call_nobrowser'] ?? 0)), 'suspect' => $suspect, 'suspectRate' => round($suspectRate, 3),
            // per call, not per page: how many live calls the API refused (429) and how many our own budget held back
            'throttled' => (int) ($stats['throttled'] ?? 0), 'overBudget' => (int) ($stats['over_budget'] ?? 0),
            // who asked: crawlers (_bot) and hits on the beta address (_direct), as a share of pages, of the live calls, and of the no-data pages
            'demand' => [
                'botPageShare' => $share($botPages, $pages), 'botCallShare' => $share($botCalls, $liveCalls),
                'botNoDataShare' => $share(min($noData, (int) ($stats['no_data_bot'] ?? 0)), $noData),
                'directPageShare' => $share($directPages, $pages), 'directCallShare' => $share($directCalls, $liveCalls),
                'directNoDataShare' => $share(min($noData, (int) ($stats['no_data_direct'] ?? 0)), $noData),
                'botFamilies' => $families,
            ],
            'noDataWhy' => $why,
            // background refreshes of stored answers: made (each took a budget token) and skipped for lack of one
            'refresh' => ['calls' => (int) ($stats['refresh_call'] ?? 0), 'skipped' => (int) ($stats['refresh_skipped'] ?? 0)],
            'alert' => ($visitorPages >= 50 && $visitorRate > 0.2) || ($pages >= 50 && $suspectRate > 0.2)];
}

/**
 * True when the request is for the public site (seatoutlet.com or www.), false for the beta address or a local call. Live and beta are
 * separate installs served directly by nginx since 24 Nov 2026 (the Cloudflare Worker that fetched live pages from beta is gone), so the
 * Host the request arrived with decides. Proxy headers (X-Forwarded-Host, the Worker's X-SO-Public-Host) are not read: nothing sits in
 * front of the web server, so they are whatever the client sent. Used only to split the health counters. $server and $publicHost are for tests.
 */
function soViaLiveProxy(?array $server = null, ?string $publicHost = null): bool {
    $server = $server ?? $_SERVER;
    $publicHost = strtolower($publicHost ?? (defined('SO_PUBLIC_ORIGIN') ? (string) (parse_url(SO_PUBLIC_ORIGIN, PHP_URL_HOST) ?: rtrim((string) SO_PUBLIC_ORIGIN, '/')) : 'seatoutlet.com'));
    $host = strtolower(trim((string) ($server['HTTP_HOST'] ?? '')));
    $host = (string) preg_replace('/:\d+$/', '', $host);
    return $host !== '' && $publicHost !== '' && ($host === $publicHost || $host === 'www.' . $publicHost);
}

/**
 * Which kind of crawler a user agent is, or '' for a person. Used for the demand counters and for the crawler share of the call budget
 * (never to refuse anyone). The set is small and fixed so the counters cannot grow without limit. A user agent can be faked, so a fake
 * Googlebot only gets the crawler share of the budget, which is capped, never more.
 *   google, bing, search_other  search engines          seo   SEO tools and link crawlers
 *   ai                          AI and data crawlers     other scripts and any other named crawler (not a bare "bot": UptimeRobot, a Cubot phone)
 */
function soCrawlerFamily(?string $userAgent = null): string {
    $ua = $userAgent ?? (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($ua === '') return '';
    if (preg_match('/googlebot|google-inspectiontool|googleother|adsbot-google|mediapartners-google|apis-google|storebot-google/i', $ua)) return 'google';
    if (preg_match('/bingbot|bingpreview|adidxbot|msnbot/i', $ua)) return 'bing';
    if (preg_match('/duckduckbot|applebot|yandex|baiduspider|slurp|sogou|seznambot|naver|yeti\//i', $ua)) return 'search_other';
    if (preg_match('/semrush|ahrefs|mj12|dotbot|serpstat|seranking|se ranking|screaming frog|sitebulb|rogerbot|blexbot|dataforseo|barkrowler|megaindex|zoominfo|seekport|petalbot/i', $ua)) return 'seo';
    if (preg_match('/gptbot|chatgpt-user|oai-searchbot|claudebot|claude-web|anthropic-ai|ccbot|amazonbot|perplexity|bytespider|meta-externalagent|facebookbot|diffbot|cohere-ai|ia_archiver|archive\.org_bot/i', $ua)) return 'ai';
    return preg_match('/\bbot\b|shapbot|facebookexternalhit|crawl|spider|scrapy|python-requests|go-http-client|wget|curl\//i', $ua) === 1 ? 'other' : '';
}

/** A crawler or script rather than a person, for the demand counters only (never to refuse anyone). */
function soClientIsCrawler(?string $userAgent = null): bool {
    return soCrawlerFamily($userAgent) !== '';
}

/**
 * Whether a request carries the signals every real browser sends: an Accept-Language header and either Sec-Fetch-Mode or a cookie.
 * Scripts and many crawlers send neither. Used only to count (health), never to refuse or slow a request, so a privacy tool that strips
 * the headers just lands in the "probably script" count.
 */
function soLooksLikeBrowser(?array $server = null): bool {
    $server = $server ?? $_SERVER;
    $lang = trim((string) ($server['HTTP_ACCEPT_LANGUAGE'] ?? ''));
    return $lang !== '' && (trim((string) ($server['HTTP_SEC_FETCH_MODE'] ?? '')) !== '' || trim((string) ($server['HTTP_COOKIE'] ?? '')) !== '');
}

/** The budget class of a crawler family: search engines share one capped bucket, every other crawler a smaller one. */
function tnCrawlerClass(string $family): string {
    return in_array($family, ['google', 'bing', 'search_other'], true) ? 'search' : 'tool';
}

/**
 * The most of the call rate a crawler class may use: TN_BOT_SHARE for search engines (default 0.35, about 16 calls a minute at the
 * default rate) and TN_TOOL_SHARE for SEO tools, AI crawlers and scripts (default 0.10, about 4 a minute). A share of 0 gives that
 * class no live calls (it is served from stored copies); visitors always get what the crawlers leave, which is the larger part.
 */
function tnCrawlerShare(string $class): float {
    $v = getenv($class === 'search' ? 'TN_BOT_SHARE' : 'TN_TOOL_SHARE');
    $default = $class === 'search' ? 0.35 : 0.10;
    return ($v === false || $v === '' || !is_numeric($v)) ? $default : max(0.0, min(1.0, (float) $v));
}

/**
 * The counters one TicketNetwork outcome bumps in the day's stats file. The outcome itself; "pages" once per page (the first
 * outcome of a page request); "pages_suspect" once per page that kept a stored list; and, for a crawler (_bot) or a hit on the beta
 * address instead of the live Worker (_direct), the same outcome and page again under that suffix, so the health page can say who the
 * demand and the no-data pages are. $nonBrowser marks a request that is not a known crawler and sends none of the signals a browser
 * sends (soLooksLikeBrowser()): the same counters again under _nobrowser, so the health page can show how many of the "visitor" pages
 * are probably scripts. $firstOfPage and $firstSuspect are decided by the caller (once per request).
 */
function tnCountKeys(string $kind, bool $firstOfPage, bool $firstSuspect, bool $crawler, bool $direct, string $family = '', bool $nonBrowser = false): array {
    $keys = [$kind];
    if ($firstOfPage) $keys[] = 'pages';
    if ($firstSuspect) $keys[] = 'pages_suspect';
    $split = ['live_call', 'no_data', 'over_budget', 'throttled', 'stale_on_error'];
    // The reason a page had no data (no_data_why_<reason>) is split like no_data itself.
    $isWhy = strpos($kind, 'no_data_why_') === 0;
    foreach ([['_bot', $crawler], ['_direct', $direct], ['_nobrowser', $nonBrowser]] as [$suffix, $on]) {
        if (!$on) continue;
        if ($isWhy || in_array($kind, $split, true)) $keys[] = $kind . $suffix;
        if ($firstOfPage) $keys[] = 'pages' . $suffix;
    }
    // Which crawler family: only for the three figures worth a breakdown (live calls, calls held back, pages without data).
    if ($crawler && $family !== '' && in_array($kind, ['live_call', 'over_budget', 'no_data'], true)) $keys[] = $kind . '_bot_' . $family;
    return $keys;
}

/** Live calls per second the whole site may make to TicketNetwork. */
function tnCallsPerSecond(): float {
    $v = getenv('TN_CALLS_PER_SECOND');
    // Default 0.75 (45 a minute). TicketNetwork support confirmed on 14 Oct 2026 that the Catalog API limit is 50 requests a minute
    // (code 900804, the subscription tier). Measured on 13 Oct 2026 (ten minutes each): at 1 a second, about 460 calls got through
    // (46 a minute) and 2 were refused; at 2, 37 were refused with the same number getting through. A default of 1 is 60 a minute plus
    // a burst of two, above the limit; 0.75 leaves headroom for the burst and for a window that is not aligned with ours. Only
    // TicketNetwork can raise the tier; a higher rate here just turns budget holds into 429s.
    return ($v === false || $v === '' || !is_numeric($v)) ? 0.75 : max(0.0, (float) $v);
}

/**
 * A caller that may only use the spare part of the budget: a cron (CLI), and a page request the snapshot warmer makes to the site
 * itself (it sends X-SO-Warm with its own user agent, so its visits are not mistaken for visitors and cannot drain the bucket ahead
 * of them). Both are required: a background caller is also left out of the visitor counts on the health page, and a bot must not be
 * able to take its failures out of those counts by sending one header.
 */
function tnBackgroundCaller(): bool {
    return PHP_SAPI === 'cli' || (!empty($_SERVER['HTTP_X_SO_WARM']) && ($_SERVER['HTTP_USER_AGENT'] ?? '') === 'SeatOutletSnapshotWarmer/1.0');
}

/**
 * A background job whose calls cannot be skipped (the sitemap crawl) waits for its budget token instead of failing on the spot: it polls
 * the shared bucket on a background caller's terms (it still leaves visitors the upper half) for up to $maxWait seconds. On success the
 * token is marked as already paid, and the next tnBucketAllow() uses it instead of taking another. 24 Nov 2026: on the live site the
 * crawl's calls were refused by the budget again and again (over_budget 51,712 against 3,615 live calls in a day), each refusal counted
 * as an API failure, and after 12 in a row the crawl restarted from page 1, so the sitemap was never rebuilt.
 */
function tnBudgetPrepay(float $maxWait): bool {
    $rate = tnCallsPerSecond();
    if ($rate <= 0) return true;   // budget off
    $file = tnBudgetDir() . 'tn_bucket.json';
    $deadline = microtime(true) + max(0.0, $maxWait);
    do {
        if (tnBucketTake(true, $rate, $file)) { $GLOBALS['tn_budget_prepaid'] = true; return true; }
        $left = $deadline - microtime(true);
        if ($left <= 0) break;
        usleep((int) (min(0.25, $left) * 1000000));
    } while (microtime(true) < $deadline);
    return false;
}

/**
 * Where the call-budget files live. TicketNetwork's limit (about 50 calls a minute) is per app key, and beta and live are separate installs
 * (separate users and cache folders) that use the same key, so each spending TN_CALLS_PER_SECOND on its own would together go over it.
 * TN_BUDGET_DIR names one folder both installs can write (the same shared folder as TN_TOKEN_DIR, group-writable): then one budget covers
 * both. Unset: this install's cache folder, as before.
 */
function tnBudgetDir(): string {
    $dir = getenv('TN_BUDGET_DIR');
    if ($dir !== false && trim($dir) !== '') return rtrim(trim($dir), '/') . '/';
    return cache_dir();
}

/**
 * A file another install's user must also write (shared budget or token folder): readable and writable by the group, not by others.
 * Only the owner can change the mode, so this is done by whoever created the file, once (a no-op when it is already right).
 */
function tnShareFile(string $path): void {
    clearstatcache(true, $path);   // the caller checked is_file() before creating it; PHP would answer from that cached result
    $me = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();   // getmyuid() is the script file's owner, not the process
    if (!is_file($path) || @fileowner($path) !== $me) return;
    if ((@fileperms($path) & 0777) !== 0660) @chmod($path, 0660);
}

/**
 * Takes one token if the bucket allows it. Background callers need 1 + half the burst, so they leave the rest for visitors.
 * Fails open when the bucket file cannot be locked: a counter fault must never block a visitor.
 */
function tnBucketTake(bool $background, float $rate, string $file, ?float $now = null, ?float $burst = null): bool {
    if ($rate <= 0) return true;
    $now = $now ?? microtime(true);
    $burst = $burst ?? max(2.0, $rate * 2);
    $isNew = !is_file($file . '.lock');
    $fh = @fopen($file . '.lock', 'c');
    if (!$fh) return true;
    if ($isNew) tnShareFile($file . '.lock');
    if (!flock($fh, LOCK_EX)) {   // no lock: do not block and do not count (fail open, as above)
        fclose($fh);
        return true;
    }
    $state = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    $tokens = is_array($state) ? (float) ($state['tokens'] ?? $burst) : $burst;
    $last = is_array($state) ? (float) ($state['t'] ?? $now) : $now;
    $tokens = min($burst, $tokens + max(0.0, $now - $last) * $rate);
    $need = $background ? 1 + $burst / 2 : 1.0;
    $ok = $tokens >= $need;
    if ($ok) $tokens -= 1;
    $isNewState = !is_file($file);
    @file_put_contents($file, json_encode(['tokens' => $tokens, 't' => $now]), LOCK_EX);
    if ($isNewState) tnShareFile($file);
    flock($fh, LOCK_UN);
    fclose($fh);
    return $ok;
}

/**
 * 'background' for crons and the snapshot warmer, 'search' or 'tool' for a named crawler (see tnCrawlerClass()), else 'visitor'.
 * Worked out once per request.
 */
function tnCallerClass(): string {
    static $class = null;
    if ($class !== null) return $class;
    if (tnBackgroundCaller()) return $class = 'background';
    $family = soCrawlerFamily();
    return $class = $family === '' ? 'visitor' : tnCrawlerClass($family);
}

/**
 * One call's place in the shared budget, by caller class. A visitor may use the whole bucket and waits a moment for a token. A cron
 * uses only the upper half and never waits. A crawler first takes a token from its own small bucket (the class share of the rate, with a
 * burst of 4 so the three or four calls of one cold page can all go out; it never waits for this one), then one from the shared bucket on
 * a cron's terms (it leaves the visitors the upper half), waiting up to $maxWait for it as a visitor does. A crawler therefore can never
 * use more than its share, always leaves visitors the rest, and a page of several calls can finish. If the shared bucket gives nothing in
 * time, the class token is given back. $dir is the cache directory (the bucket files live there).
 * $now fixes the clock (tests): every bucket sees the same instant, so no token refills between two calls, and nothing waits.
 */
function tnBudgetWaitRaw(string $class, float $rate, string $dir, float $maxWait = 1.5, ?float $now = null): bool {
    $main = $dir . 'tn_bucket.json';
    if ($class === 'visitor') return $now === null ? tnBucketWait(false, $rate, $main, $maxWait) : tnBucketTake(false, $rate, $main, $now);
    if ($class === 'background') return tnBucketTake(true, $rate, $main, $now);
    if ($rate <= 0) return true;                       // budget off
    $share = tnCrawlerShare($class);
    if ($share <= 0) return false;                     // this class gets stored copies only
    $classRate = $rate * $share;
    $classBurst = max(4.0, $classRate * 2);
    $classFile = $dir . 'tn_bucket_' . $class . '.json';
    if (!tnBucketTake(false, $classRate, $classFile, $now, $classBurst)) return false;
    $deadline = microtime(true) + max(0.0, $maxWait);
    while (true) {
        if (tnBucketTake(true, $rate, $main, $now)) return true;
        $left = $now === null ? $deadline - microtime(true) : 0.0;   // a fixed clock cannot advance: one try
        if ($left <= 0) break;
        usleep((int) (min(0.15, $left) * 1000000));
    }
    tnBucketGive($classFile, $classRate, $classBurst, $now);   // no call was made, so the class does not pay for it
    return false;
}

/** Gives one token back to a bucket (never above $burst), for a call that took a token and then made no call. */
function tnBucketGive(string $file, float $rate, float $burst, ?float $now = null): void {
    if ($rate <= 0) return;
    $now = $now ?? microtime(true);
    $fh = @fopen($file . '.lock', 'c');
    if (!$fh) return;
    if (flock($fh, LOCK_EX)) {
        $state = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        $tokens = is_array($state) ? (float) ($state['tokens'] ?? 0) : 0.0;
        $last = is_array($state) ? (float) ($state['t'] ?? $now) : $now;
        $tokens = min($burst, min($burst, $tokens + max(0.0, $now - $last) * $rate) + 1.0);
        @file_put_contents($file, json_encode(['tokens' => $tokens, 't' => $now]), LOCK_EX);
        flock($fh, LOCK_UN);
    }
    fclose($fh);
}

/** A visitor waits up to $maxWait seconds for a token; a background caller never waits. */
function tnBucketWait(bool $background, float $rate, string $file, float $maxWait = 1.5): bool {
    if ($background) return tnBucketTake(true, $rate, $file);
    $deadline = microtime(true) + $maxWait;
    do {
        if (tnBucketTake(false, $rate, $file)) return true;
        // Sleep no longer than the time left, so the wait never runs past $maxWait by a whole polling step.
        $left = $deadline - microtime(true);
        if ($left <= 0) break;
        usleep((int) (min(0.15, $left) * 1000000));
    } while (microtime(true) < $deadline);
    return false;
}

/** The numeric seconds of a "Retry-After:" response header line, or null (HTTP-date forms are not used by TicketNetwork's throttle). */
function tnRetryAfterFromHeader(string $line): ?int {
    return preg_match('/^retry-after:\s*(\d+)\s*$/i', trim($line), $m) ? (int) $m[1] : null;
}

/** How long the breaker stays open after a throttle: the server's Retry-After (5 to 300 s), else the default. */
function tnThrottleWait(?int $retryAfter, int $default = 60): int {
    return $retryAfter === null ? $default : max(5, min(300, $retryAfter));
}

/**
 * Single-flight on a cold key. The first request opens a lock file and fetches; a second request gets false and waits for the
 * first one's answer. Returns the handle (leader), false (follower), or null when the lock file cannot be opened (no coordination).
 */
function tnFlightOpen(string $path) {
    $fh = @fopen($path, 'c');
    if (!$fh) return null;
    if (flock($fh, LOCK_EX | LOCK_NB)) return $fh;
    fclose($fh);
    return false;
}

function tnFlightClose($fh): void {
    if (is_resource($fh)) {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/**
 * A follower waits for the leader's stored answer ($cached returns it or false). It stops early when the leader has released the
 * lock without storing anything (the fetch failed), and gives up after $maxWait seconds. Returns the answer or false.
 */
function tnFlightWait(string $path, callable $cached, float $maxWait = 3.0) {
    $deadline = microtime(true) + $maxWait;
    do {
        $hit = $cached();
        if ($hit !== false) return $hit;
        $fh = @fopen($path, 'c');
        if (!$fh) return false;
        $free = flock($fh, LOCK_EX | LOCK_NB);
        if ($free) flock($fh, LOCK_UN);
        fclose($fh);
        if ($free) {   // the leader is done: its answer may have been stored just before it let go
            $hit = $cached();
            return $hit !== false ? $hit : false;
        }
        usleep(100000);
    } while (microtime(true) < $deadline);
    return false;
}

/**
 * The device scope this process asks for. TicketNetwork's guide: a new token revokes the previous token with the same scopes, so
 * web requests and cron jobs must not share one token (each one's refresh would log the other out). Web and cron each get their
 * own device token; set TN_DEVICE_ID per server when more than one web host shares the application.
 */
function tnDeviceScope() {
    $id = getenv('TN_DEVICE_ID');
    $id = ($id === false || $id === '') ? '' : preg_replace('/[^a-z0-9_-]/i', '', $id) . '_';
    // The role is part of the scope, so web and cron keep separate tokens even when they share one configured id.
    return 'device_' . $id . (PHP_SAPI === 'cli' ? 'cli' : 'web');
}

/**
 * The scope string asked for in the token request. $extra is one more scope (the bulk catalog: "catalog_bulk_access"); it gets its own
 * token, so the site's token and the bulk importer's never revoke each other ("a new token revokes the previous token with the same scopes").
 */
function tnTokenScope(string $extra = ''): string {
    $extra = preg_replace('/[^a-z0-9_]/i', '', $extra);
    return 'default ' . tnDeviceScope() . ($extra !== '' ? ' ' . $extra : '');
}

/** A token's own key for the shared cache and the file store: '' for the site's token, so its cache key does not change. */
function tnTokenKeySuffix(string $extra = ''): string {
    $extra = preg_replace('/[^a-z0-9_]/i', '', $extra);
    return $extra === '' ? '' : '_' . $extra;
}

/** tnBudgetWaitRaw() with the time it took added to the page's Server-Timing ("budget": a visitor waits here, up to 1.5 s a call, for a token). */
/**
 * Waiting for budget tokens is capped per request, not only per call: a page waits at most TN_BUDGET_PAGE_WAIT seconds in all, then
 * its remaining calls take a token only if one is there at once and otherwise answer from the stored or bulk copy straight away.
 * Live, 10 Dec 2026: a cold event page waited 1.5 s for each of up to five calls (budget;dur=7500 in the slow-request log), took 6 to
 * 9 s in all and usually still got no live data, while its PHP worker slept the whole time.
 */
const TN_BUDGET_PAGE_WAIT = 1.5;

function tnBudgetWait(string $class, float $rate, string $dir, float $maxWait = 1.5, ?float $now = null): bool {
    if ($class !== 'background' && $now === null) {
        $maxWait = min($maxWait, max(0.0, TN_BUDGET_PAGE_WAIT - ($GLOBALS['tn_budget_waited'] ?? 0.0)));
    }
    $t0 = microtime(true);
    $ok = tnBudgetWaitRaw($class, $rate, $dir, $maxWait, $now);
    $spent = microtime(true) - $t0;
    $GLOBALS['tn_budget_waited'] = ($GLOBALS['tn_budget_waited'] ?? 0.0) + $spent;
    $GLOBALS['so_timers']['budget'] = ($GLOBALS['so_timers']['budget'] ?? 0.0) + $spent * 1000;
    return $ok;
}
