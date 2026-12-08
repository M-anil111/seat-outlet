<?php
/**
 * Test: an event's date is read without assuming its fields exist (soEventWhen, inc/page-content.php). Production, 28 Nov to 4 Dec 2026: 3,440 Sentry events
 * "Trying to access array offset on null" from ajax/get-location-category-events.php (the home page's event slider), because events from the local copy
 * of the catalog carry a date but not always its text parts; cards also read "Sat, 12 Dec 26, " with nothing after the comma.
 * No network, no database. Run: php tools/test-event-when.php
 */
require_once __DIR__ . '/../inc/cli-guard.php';
require_once __DIR__ . '/../inc/page-content.php';   // soEventWhen() has no dependencies: no bootstrap, no database

$fail = 0;
function ewCheck(string $what, bool $ok): void {
    global $fail;
    if (!$ok) { echo "FAIL $what\n"; $fail++; }
}
$root = dirname(__DIR__);

// Run each case with warnings turned into exceptions, as Sentry reports them: any "array offset on null" fails the test.
set_error_handler(function ($no, $str) { throw new ErrorException($str, 0, $no); });
$cases = [
    'full'            => [['date' => ['date' => '2026-12-12T20:00:00', 'text' => ['time' => '8:00 PM']]], 'Sat, 12 Dec 26, 8:00 PM'],
    'no time text'    => [['date' => ['date' => '2026-12-12T20:00:00', 'text' => []]], 'Sat, 12 Dec 26'],
    'no text parts'   => [['date' => ['date' => '2026-12-12T20:00:00']], 'Sat, 12 Dec 26'],
    'null time'       => [['date' => ['date' => '2026-12-12T20:00:00', 'text' => ['time' => null]]], 'Sat, 12 Dec 26'],
    'blank time'      => [['date' => ['date' => '2026-12-12T20:00:00', 'text' => ['time' => '  ']]], 'Sat, 12 Dec 26'],
    'no date'         => [['date' => []], ''],
    'no date key'     => [[], ''],
    'date is null'    => [['date' => null], ''],
    'unparseable'     => [['date' => ['date' => 'not a date', 'text' => ['time' => '8:00 PM']]], ''],
    'non-string date' => [['date' => ['date' => ['x']]], ''],
];
foreach ($cases as $name => [$event, $want]) {
    try {
        $w = soEventWhen($event);
        ewCheck("$name: text is \"$want\"", $w['text'] === $want);
        ewCheck("$name: ts is a timestamp only when the date parses", ($w['ts'] !== false) === ($want !== ''));
        ewCheck("$name: the card never ends in a comma", substr($w['text'], -1) !== ',' && substr($w['text'], -2) !== ', ');
    } catch (Throwable $e) {
        ewCheck("$name: raised " . $e->getMessage(), false);
    }
}
restore_error_handler();

// Source guard: the files that build event cards do not read the date's parts without a fallback.
foreach (['ajax/get-location-category-events.php', 'cron/home-events.php'] as $f) {
    $src = (string) file_get_contents($root . '/' . $f);
    ewCheck("$f uses soEventWhen", strpos($src, 'soEventWhen(') !== false);
    // Any read of the date's parts that is not followed by ?? (the possessive time group keeps ['text']['time'] ?? from matching).
    ewCheck("$f reads [date][text][time] and [date][date] only with a fallback", !preg_match('/\$event\[\'date\'\]\[\'(?:text|date)\'\](?:\[\'time\'\])?+(?!\s*\?\?)/', $src));
}
$perf = (string) file_get_contents($root . '/performer.php');
ewCheck("performer.php's row loop reads the event date with a fallback", strpos($perf, "\$eventDateRaw = is_string(\$event['date']['date'] ?? null)") !== false && strpos($perf, "(string) (\$event['date']['date']") === false);

if ($fail) { echo "$fail check(s) failed\n"; exit(1); }
echo "OK event when\n";
