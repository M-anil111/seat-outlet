<?php
/**
 * Test: template-level on-page SEO. (1) The category data lookups (cheapest price, next event) are scoped to the category: they used the
 * undefined variable $filter (a PHP warning on every cold category page, and a query for ALL events instead of the category's).
 * (2) The checklist tool (tools/seo-checklist.php) reads a page the way it says it does. Needs the migrated database, no ticket API.
 * Run: php tools/test-seo-template.php
 */
require_once __DIR__ . '/../inc/cli-guard.php';
foreach (['CONSUMER_KEY', 'CONSUMER_SECRET', 'GAPI_KEY', 'AWS_ACCESS_KEY', 'AWS_SECRET_KEY', 'RECAPTCHA_SECRET_KEY'] as $k) { if ((string) getenv($k) === '') putenv($k . '=test-placeholder'); }
$tmpBudget = sys_get_temp_dir() . '/so-seotpl-budget-' . getmypid() . '/';
@mkdir($tmpBudget, 0700, true);
file_put_contents($tmpBudget . 'tn_bucket.json', json_encode(['tokens' => 0, 't' => microtime(true)]));
putenv('TN_BUDGET_DIR=' . $tmpBudget);          // no call budget: nothing here reaches a ticket API, however slow it is
putenv('TN_CALLS_PER_SECOND=0.00001');
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../inc/seo-category.php';
require_once __DIR__ . '/seo-checklist.php';

$fail = 0;
function stCheck(string $what, $got, $want): void {
    global $fail;
    if ($got !== $want) { echo "FAIL $what: got " . var_export($got, true) . ", wanted " . var_export($want, true) . "\n"; $fail++; }
}

try {
    // (1) no undefined-variable warning, and the two lookups carry the category's own filter.
    $warnings = [];
    set_error_handler(function ($no, $msg) use (&$warnings) { $warnings[] = $msg; return true; });
    soCategoryData(1986);
    restore_error_handler();
    stCheck('soCategoryData raises no PHP warning', array_values(array_filter($warnings, fn($m) => stripos($m, 'undefined') !== false)), []);
    $f = soCategoryEventsFilter(1986);
    stCheck('the category filter names the category', strpos($f, ".1986.") !== false, true);
    $src = (string) file_get_contents(__DIR__ . '/../inc/seo-category.php');
    // The runtime scoping of the two lookups (the requests carry the category id) is asserted in tools/test-category-batch.php, which sees them arrive.
    stCheck('the cheapest and soonest lookups use the category filter', substr_count($src, "locationListingParams(soCategoryEventsFilter(\$id), 1, 1, ''"), 2);
    stCheck('no lookup in seo-category.php uses a bare $filter variable', preg_match('/locationListingParams\(\$filter\b/', $src), 0);

    // (2) the checklist tool.
    $good = '<html><head><title>Zq Band Tickets 2026 Tour Dates & Prices at Seat Outlet</title><meta name="description" content="Zq Band tickets for every tour date. Compare seats and prices from many sellers, with the TicketNetwork buyer guarantee on every order today.">'
        . '<link rel="canonical" href="https://seatoutlet.com/artist/zq-band"><meta property="og:title" content="t"><meta property="og:description" content="d"><meta property="og:image" content="i"><meta name="twitter:card" content="summary">'
        . '<script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":"BreadcrumbList"},{"@type":"MusicGroup"}]}</script></head><body><header><a href="/">Zq Band tickets home</a></header><main>'
        . '<p class="so-keyword-h1">Zq Band Tickets</p><h1>Zq Band Tickets</h1><p>Buy Zq Band tickets for the 2026 tour. ' . str_repeat('Compare seats and prices from many sellers before you buy. ', 8) . '</p>'
        . '<h2>Zq Band tickets by city</h2><p>Zq Band tickets are listed by date. ' . str_repeat('Every order is covered by the buyer guarantee. ', 10) . '</p><h2>Frequently asked questions</h2>'
        . '<a href="/event/one">Zq Band tickets</a><a href="/venue/two">Venue</a><a href="/city/three">City</a><a class="btn" href="/event/one">See tickets</a><a href="https://developers.google.com/search/docs">Google Search guidance</a>'
        . '<img src="/a.webp" alt="Zq Band on stage" width="10" height="10" loading="lazy"></main></body></html>';
    $r = slcAnalyse($good, '/artist/zq-band', 'auto');
    stCheck('auto reads the page focus keyword from the label strip', $r['keyword'], 'Zq Band Tickets');
    $fails = array_keys(array_filter($r['checks'], fn($c) => !$c[0]));
    stCheck('a well-formed page passes every check', $fails, []);
    $silent = slcAnalyse('<html><body><main><h1>Other</h1><p>Nothing about the topic here.</p></main></body></html>', '/x', 'zq band tickets');
    stCheck('a page that never says the keyword fails the keyword count', $silent['checks']['keyword_count'][0], false);
    $noMain = slcAnalyse('<html><body><h1>A</h1><h2>B</h2><h2>C</h2><a class="btn" href="/x">Go</a></body></html>', '/x', 'a');
    stCheck('a page without <main> still gets its headings and CTA read', [$noMain['checks']['heading_outline'][0], $noMain['checks']['call_to_action'][0]], [true, true]);
    $bad = slcAnalyse('<html><head><title>x</title></head><body><main><h1>One</h1><h1>Two</h1><p>text</p><img src="a.png"></main></body></html>', '/x', 'zq band tickets');
    foreach (['title_keyword', 'one_h1', 'h1_keyword', 'description_keyword', 'images_alt', 'canonical', 'og_tags', 'schema_valid', 'call_to_action'] as $k) {
        stCheck("a bare page fails $k", $bad['checks'][$k][0], false);
    }
    // Decorative images (alt="") are valid; a missing alt is not. A skipped heading level fails the outline. External links are counted.
    $deco = slcAnalyse('<html><body><main><h1>A</h1><img src="a.png" alt=""><img src="b.png"></main></body></html>', '/x', 'a');
    stCheck('alt="" counts as present, a missing alt does not', $deco['checks']['images_alt'][1], '1 of 2 images without alt');
    $skip = slcAnalyse('<html><body><main><h1>A</h1><h2>B</h2><h4>C</h4><h2>D</h2></main></body></html>', '/x', 'a');
    stCheck('H2 then H4 skips a level', $skip['checks']['heading_outline'][0], false);
    $ext = slcAnalyse('<html><body><main><h1>A</h1><a href="https://example.com/x">source</a></main></body></html>', '/x', 'a');
    stCheck('an external link is counted', $ext['checks']['external_links'][0], true);
    stCheck('a page without one fails external_links', $bad['checks']['external_links'][0], false);
    $stuffed = slcAnalyse('<html><body><main><h1>Zq Band Tickets</h1><p>' . str_repeat('Zq Band Tickets are here. ', 40) . '</p></main></body></html>', '/x', 'Zq Band Tickets');
    stCheck('a stuffed page fails the keyword count', $stuffed['checks']['keyword_count'][0], false);
} finally {
    foreach (glob($tmpBudget . '*') ?: [] as $bf) { @unlink($bf); }
    @rmdir($tmpBudget);
}
if ($fail) { echo "$fail check(s) failed\n"; exit(1); }
echo "seo template: all passed\n";
