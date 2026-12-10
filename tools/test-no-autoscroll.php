<?php
/**
 * Test: a listing, venue, city or artist page must not scroll itself on load. js/events-listing.js used to bring the selected date pill into view with
 * scrollIntoView({ block: 'nearest' }), which also scrolls the page down to the strip when it sits below the first screen (an artist page drifted about
 * 250 px on load with no input, and every scroll event ran performer.js's per-section layout reads). The pill is now revealed by moving the strip sideways.
 * This is a source guard (the browser check needs local fixtures: tools/test-no-autoscroll.mjs). Run: php tools/test-no-autoscroll.php
 */
$root = dirname(__DIR__);
$fail = 0;
function nasCheck(string $what, bool $ok): void {
    global $fail;
    if (!$ok) { echo "FAIL $what\n"; $fail++; }
}
$src = (string) file_get_contents($root . '/js/events-listing.js');
$min = (string) file_get_contents($root . '/js/events-listing.min.js');

// Find the reveal() function of the date strip and read its body.
$pos = strpos($src, 'function reveal(');
nasCheck('the date strip has a reveal() function', $pos !== false);
$body = $pos !== false ? substr($src, $pos, 700) : '';
$body = preg_replace('/\n  (?=\S).*/s', '', $body) ?? $body;   // up to the end of the function (the next line indented by two spaces)
nasCheck('reveal() does not use scrollIntoView (it scrolls the page, not only the strip)', strpos($body, 'scrollIntoView') === false);
nasCheck('reveal() moves the strip sideways (scrollLeft)', strpos($body, 'scrollLeft') !== false);
// No scrollIntoView call anywhere in this script (outside // and /* */ comments): none of its code should move the page by itself.
$code = preg_replace('#/\*.*?\*/#s', '', $src) ?? $src;
$code = preg_replace('#(^|[^:\'"])//[^\n]*#', '$1', $code) ?? $code;
nasCheck('js/events-listing.js calls scrollIntoView nowhere', strpos($code, 'scrollIntoView') === false);
nasCheck('the built bundle has the same fix (no scrollIntoView, the strip moves by scrollLeft)', strpos($min, 'scrollLeft') !== false && strpos($min, 'scrollIntoView') === false);

if ($fail) { echo "$fail check(s) failed\n"; exit(1); }
echo "OK no autoscroll\n";
