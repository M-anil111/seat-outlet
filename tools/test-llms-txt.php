<?php
/**
 * CI: llms.txt follows the llms.txt format (llmstxt.org v2.1) and cannot rot. It has one H1, a blockquote summary, H2 sections of
 * "- [name](url): notes" lists; every link is relative to the host that serves it (no hard-coded domain, so beta and live both answer
 * correctly) and points at a page the site itself links to in its header or footer (or at the sitemap), never at a path robots.txt blocks.
 * Run: php tools/test-llms-txt.php   (no database needed)
 * The text itself is checked against what event.php says: resale marketplace, seller-set prices in USD, no prices on a saved copy.
 */
$root = dirname(__DIR__);
$fail = 0;
function llmsCheck(string $name, bool $ok, string $detail = ''): void { global $fail; if (!$ok) { echo "FAIL $name" . ($detail !== '' ? ": $detail" : '') . "\n"; $fail++; } }

$txt = (string) @file_get_contents($root . '/llms.txt');
llmsCheck('llms.txt exists and is not empty', $txt !== '');
llmsCheck('it stays small enough to read in one piece (under 8 KB)', strlen($txt) > 0 && strlen($txt) < 8192, (string) strlen($txt));
llmsCheck('it is plain UTF-8 text without HTML', preg_match('//u', $txt) === 1 && strpos($txt, '<') === false);
// Statements an assistant will repeat: they must match what the event page itself says (event.php).
$ev = (string) file_get_contents($root . '/event.php');
llmsCheck('the summary says it is a resale marketplace, as event.php does', stripos($txt, 'resale marketplace') !== false && stripos($ev, 'resale marketplace') !== false);
llmsCheck('the summary says prices are set by sellers and in USD, as event.php does', stripos($txt, 'set by sellers') !== false && stripos($txt, 'USD') !== false && stripos($ev, 'Prices are set by sellers') !== false && stripos($ev, 'All prices in USD') !== false);
llmsCheck('event.php really omits prices on a saved copy and says so (the claim in llms.txt)', strpos($ev, 'Ticket prices are not shown from a saved copy') !== false && strpos($ev, '$eventLowPrice !== \'\' && $evAsOf === null') !== false);
llmsCheck('event.php shows the date, venue and place only when it has them (the qualification in llms.txt)', strpos($ev, '<?php if ($eventTimestamp) {') !== false && strpos($ev, '<?php if ($eventVenueName !== \'\' && $eventVenueParts) {') !== false && strpos($ev, '<?php if ($evPlaceParts) {') !== false);
llmsCheck('the date, venue and city claim is qualified (event.php leaves each out when the listing has none)', stripos($txt, 'when the listing provides them') !== false);
llmsCheck('it does not promise a highest price or that every page shows a price (a saved copy shows none)', stripos($txt, 'highest') === false && stripos($txt, 'saved copy shows no prices') !== false);

$lines = preg_split('/\R/', $txt);
llmsCheck('the first line is the H1 with the site name (the only required part)', ($lines[0] ?? '') === '# Seat Outlet', $lines[0] ?? '');
llmsCheck('there is exactly one H1', count(preg_grep('/^# /', $lines)) === 1);
$firstText = '';
foreach (array_slice($lines, 1) as $l) { if (trim($l) !== '') { $firstText = $l; break; } }
llmsCheck('a blockquote summary follows the H1', strpos($firstText, '> ') === 0, $firstText);
llmsCheck('there are H2 sections', count(preg_grep('/^## /', $lines)) >= 3);

preg_match_all('/\[([^\]]+)\]\(([^)\s]+)\)/', $txt, $m, PREG_SET_ORDER);
llmsCheck('it has links', count($m) >= 10, (string) count($m));
$paths = [];
foreach ($m as $x) {
    $url = $x[2];
    llmsCheck("link '$url' is relative to the serving host (starts with a single /)", $url[0] === '/' && strpos($url, '//') !== 0);
    llmsCheck("link '$url' has no query string or fragment", strpbrk($url, '?#') === false);
    llmsCheck("link text for '$url' is not empty", trim($x[1]) !== '');
    $paths[] = $url;
}
llmsCheck('no link is listed twice', count($paths) === count(array_unique($paths)));
llmsCheck('no hard-coded domain anywhere in the file', !preg_match('#https?://#i', $txt));
foreach (preg_split('/\R/', $txt) as $l) {
    if (preg_match('/^\s*-\s/', $l)) llmsCheck("list line has a link: $l", (bool) preg_match('/\[[^\]]+\]\(\/[^)]*\)/', $l));
}

// Each link is a real route: clean URLs are served by <path>.php in the web root (nginx try_files), and the sitemap index is the one
// address inc/sitemap-build.php writes. It must also be one the site's own header or footer links to, so a page that is renamed or
// dropped from the navigation is noticed here.
$nav = (string) file_get_contents($root . '/header.php') . (string) file_get_contents($root . '/footer.php');
preg_match_all('#href="(/[A-Za-z0-9/_.-]*)"#', $nav, $n);
$navPaths = array_flip($n[1]);
$sitemapBuild = (string) file_get_contents($root . '/inc/sitemap-build.php');
foreach ($paths as $p) {
    if ($p === '/sitemaps/sitemap.xml') { llmsCheck('the XML sitemap address is the one inc/sitemap-build.php writes', strpos($sitemapBuild, '/sitemaps/sitemap.xml') !== false); continue; }
    llmsCheck("link '$p' has a page file in the web root ($p.php)", is_file($root . $p . '.php'));
    llmsCheck("link '$p' is linked from the site header or footer", isset($navPaths[$p]) || $p === '/sitemap');
}

// Never point an assistant at a path robots.txt blocks: run robots.php itself the way an indexable live host would and read its Disallow
// lines (beta and other non-indexable hosts answer "Disallow: /" for everything by design, so the file is only meant for the live host).
$env = 'SITE_INDEXABLE=1 HOME_URL=https://www.example.test CONSUMER_KEY=x CONSUMER_SECRET=x GAPI_KEY=x AWS_ACCESS_KEY=x AWS_SECRET_KEY=x RECAPTCHA_SECRET_KEY=x DB_PASS=x ';
$out = (string) shell_exec($env . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/robots.php') . ' 2>/dev/null');
preg_match_all('/^Disallow:\s*(\/\S*)/m', $out, $dp);
llmsCheck('robots.php answered with its Disallow rules for an indexable host (so the check below is not empty)', count($dp[1]) >= 5 && strpos($out, 'Disallow: /' . "\n") === false, substr($out, 0, 120));
foreach ($dp[1] as $blocked) {
    foreach ($paths as $p) llmsCheck("link '$p' is not under the robots.txt rule '$blocked'", strpos($p, rtrim($blocked, '/')) !== 0);
}
if ($fail) { echo "$fail check(s) failed\n"; exit(1); }
echo "OK llms.txt\n";
