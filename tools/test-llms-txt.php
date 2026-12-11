<?php
/**
 * CI: llms.txt follows the llms.txt format (llmstxt.org v2.1) and cannot rot. It has one H1, a blockquote summary, H2 sections of
 * "- [name](url): notes" lists; every link is relative to the host that serves it (no hard-coded domain, so beta and live both answer
 * correctly) and points at a page the site itself links to in its header or footer (or at the sitemap), never at a path robots.txt blocks.
 * Run: php tools/test-llms-txt.php   (no database needed)
 */
$root = dirname(__DIR__);
$fail = 0;
function llmsCheck(string $name, bool $ok, string $detail = ''): void { global $fail; if (!$ok) { echo "FAIL $name" . ($detail !== '' ? ": $detail" : '') . "\n"; $fail++; } }

$txt = (string) @file_get_contents($root . '/llms.txt');
llmsCheck('llms.txt exists and is not empty', $txt !== '');
llmsCheck('it stays small enough to read in one piece (under 8 KB)', strlen($txt) > 0 && strlen($txt) < 8192, (string) strlen($txt));
llmsCheck('it is plain UTF-8 text without HTML', preg_match('//u', $txt) === 1 && strpos($txt, '<') === false);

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

// Each page is one the site's own header/footer links to, or the sitemap files, so the file cannot point at a page that was renamed away.
$nav = (string) file_get_contents($root . '/header.php') . (string) file_get_contents($root . '/footer.php');
preg_match_all('#href="(/[A-Za-z0-9/_.-]*)"#', $nav, $n);
$navPaths = array_flip($n[1]);
foreach ($paths as $p) {
    $ok = isset($navPaths[$p]) || $p === '/sitemaps/sitemap.xml' || $p === '/sitemap';
    llmsCheck("link '$p' is linked from the site header or footer", $ok);
}

// Never point an assistant at a path robots.txt blocks (the list is the constant robots.php prints).
$sb = (string) file_get_contents($root . '/inc/sitemap-build.php');
$blockedOk = preg_match('/const SO_ROBOTS_DISALLOW\s*=\s*\[(.*?)\];/s', $sb, $d) === 1 && preg_match_all("#'(/[^']*)'#", $d[1], $dp) >= 5;
llmsCheck('the robots.txt disallow list was found (so the check below is not empty)', $blockedOk);
if ($blockedOk) {
    foreach ($dp[1] as $blocked) {
        foreach ($paths as $p) llmsCheck("link '$p' is not under the robots.txt rule '$blocked'", strpos($p, rtrim($blocked, '/')) !== 0 || ($p !== '/' && strlen(rtrim($blocked, '/')) === 0));
    }
}
if ($fail) { echo "$fail check(s) failed\n"; exit(1); }
echo "OK llms.txt\n";
