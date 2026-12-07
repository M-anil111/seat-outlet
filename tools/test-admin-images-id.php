<?php
/**
 * Test: the admin images list reads each row's key whichever way the table spells it. Production, 3 Dec 2026 (Sentry SEAT-OUTLET-2D and 2E): "Undefined array key
 * "ID"" at admin/images.php, because that table's key column is `id` there while migration 0005 says `ID`, and SELECT * returns the name as defined.
 * Source guard (the page needs a signed-in admin). Run: php tools/test-admin-images-id.php
 */
$src = (string) file_get_contents(dirname(__DIR__) . '/admin/images.php');
$fail = 0;
function aiCheck(string $what, bool $ok): void { global $fail; if (!$ok) { echo "FAIL $what\n"; $fail++; } }
aiCheck('the page reads the key with a fallback for either spelling', substr_count($src, "(\$row['ID'] ?? \$row['id'] ?? 0)") === 2);
aiCheck('no bare read of the key remains', substr_count($src, "\$row['ID']") === 2 && substr_count($src, "\$row['ID'] ??") === 2);
if ($fail) { echo "$fail check(s) failed\n"; exit(1); }
echo "OK admin images id\n";
