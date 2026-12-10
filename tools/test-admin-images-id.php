<?php
/**
 * Test: the admin images list reads each row's key whichever way the table spells it. Production, 3 Dec 2026 (Sentry SEAT-OUTLET-2D and 2E): "Undefined array key
 * "ID"" at admin/images.php, because that table's key column is `id` there while migration 0005 says `ID`, and SELECT * returns the name as defined.
 * Source guard (the page needs a signed-in admin). Run: php tools/test-admin-images-id.php
 */
$src = (string) file_get_contents(dirname(__DIR__) . '/admin/images.php');
$fail = 0;
function aiCheck(string $what, bool $ok): void { global $fail; if (!$ok) { echo "FAIL $what\n"; $fail++; } }
// Every read of the key (either quote style) is followed by a fallback to the other spelling, and there is at least one.
$reads = preg_match_all('/\$row\[([\'"])ID\1\]/', $src);
$withFallback = preg_match_all('/\$row\[([\'"])ID\1\]\s*\?\?\s*\$row\[([\'"])id\2\]/', $src);
aiCheck('the page reads the row key at least twice (the link and the form)', $reads >= 2);
aiCheck('every read of the key falls back to the other spelling', $reads === $withFallback);
if ($fail) { echo "$fail check(s) failed\n"; exit(1); }
echo "OK admin images id\n";
