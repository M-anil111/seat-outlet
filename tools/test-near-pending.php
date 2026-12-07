<?php
/**
 * Test: the "near you" section is printed open with placeholder rows so it holds its place from first paint (layout shift on category pages),
 * and it cannot stay as placeholders forever: near-you.js sets data-so-live when it starts, and an inline timer hides the section after 10 s
 * if the attribute is still missing (script blocked or failed to load). Source and helper checks (the section only prints with ticket data, which CI
 * does not have); the behavior was also checked in Chromium with the script blocked. Run: php tools/test-near-pending.php
 */
require_once __DIR__ . '/../inc/cli-guard.php';
foreach (['CONSUMER_KEY', 'CONSUMER_SECRET', 'GAPI_KEY', 'AWS_ACCESS_KEY', 'AWS_SECRET_KEY', 'RECAPTCHA_SECRET_KEY'] as $k) { if ((string) getenv($k) === '') putenv($k . '=test-placeholder'); }
require_once __DIR__ . '/../functions.php';

$fail = 0;
function npCheck(string $what, $got, $want): void {
    global $fail;
    if ($got !== $want) { echo "FAIL $what: got " . var_export($got, true) . ", wanted " . var_export($want, true) . "\n"; $fail++; }
}
$root = dirname(__DIR__);
npCheck('eight placeholder rows', substr_count(soNearSkeletonRows(8), 'class="so-row-skel"'), 8);
npCheck('no rows for zero or a negative count', [soNearSkeletonRows(0), soNearSkeletonRows(-3)], ['', '']);
npCheck('placeholder rows are hidden from assistive technology', substr_count(soNearSkeletonRows(3), 'aria-hidden="true"'), 3);

$fn = (string) file_get_contents($root . '/functions.php');
npCheck('the section is printed open with the pending class', strpos($fn, '<section class="so-near so-near--pending" data-so-near aria-live="polite">') !== false, true);
npCheck('the section is not printed hidden', strpos($fn, 'class="so-near so-near--pending" data-so-near hidden') === false, true);
npCheck('the artist placeholder cards are printed inside the grid', strpos($fn, 'data-so-near-grid><?php echo soFeedArtistSkeletonCards(8); ?>') !== false, true);
npCheck('the give-up timer hides a section that is still pending after 10 s', preg_match("/<script<\\?php echo soCspNonceAttr\\(\\); \\?>>setTimeout\\(function\\(\\)\\{var s=document\\.querySelector\\('\\[data-so-near\\]:not\\(\\[data-so-live\\]\\)'\\);if\\(s\\)s\\.hidden=true;\\},10000\\);<\\/script>/", $fn), 1);
npCheck('without scripting the section is hidden from the first paint, inline', strpos($fn, '<noscript><style>.so-near--pending{display:none}</style></noscript>') !== false, true);
npCheck('the helper does not live in functions.php (new code goes in inc/)', strpos($fn, 'function soNearSkeletonRows') === false, true);
$ls = (string) file_get_contents($root . '/inc/listing.php');
npCheck('the helper lives in inc/listing.php', strpos($ls, 'function soNearSkeletonRows') !== false, true);

$js = (string) file_get_contents($root . '/js/near-you.js');
npCheck('near-you.js marks itself live when it starts', strpos($js, "near.setAttribute('data-so-live', '1')") !== false, true);
npCheck('near-you.js does not remove the pending class (the critical CSS must keep the no-scripting rule)', strpos($js, "classList.remove('so-near--pending')") === false, true);
npCheck('near-you.js keeps placeholders that are already there', strpos($js, "if (!grid.querySelector('.so-row-skel, .so-feed-card--skeleton')) grid.innerHTML = skeleton(8);") !== false, true);
$css = (string) file_get_contents($root . '/css/style.css');
npCheck('without scripting the pending section is hidden', strpos($css, '@media (scripting: none) { .so-near--pending { display: none; } }') !== false, true);
if ($fail) { echo "$fail check(s) failed\n"; exit(1); }
echo "near pending: all passed\n";
