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
nasCheck('nothing on load scrolls the page to the date strip', !preg_match('/\.so-date--on[^;\n]*scrollIntoView/', $src));
nasCheck('the built bundle has the same fix', strpos($min, 'scrollLeft') !== false && !preg_match('/so-date--on[^;]*scrollIntoView/', $min));

if ($fail) { echo "$fail check(s) failed\n"; exit(1); }
echo "OK no autoscroll\n";
