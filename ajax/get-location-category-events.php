<?php
require_once __DIR__ . '/../functions.php';

header('Content-Type: application/json');

/* ==============================
   VALIDATE INPUT
============================== */

$tab  = soQs('tab');
$type = soQs('type');
$loc1 = soQs('loc1');
$loc2 = soQs('loc2');

/* ==============================
   MAP TAB TO TN CATEGORY PATH
============================== */

$categoryMap = [
    'concerts' => '.1859.1986.',
    'sports'   => '.1859.1988.',
    'theatre'  => '.1859.1989.',
    'festival' => '.1859.1986.1877.'
];

if (!isset($categoryMap[$tab])) {
    echo json_encode([]);
    exit;
}

$rootPath = $categoryMap[$tab];

/* ==============================
   FETCH EVENTS FROM TN
============================== */
if($tab == 'festival') {
    $events = fetchLocationCategoryEvents($rootPath, $type, $loc1, $loc2);
}else{
    $events = fetchGroupedEvents($rootPath, $type, $loc1, $loc2);
}

/* ==============================
   FORMAT RESPONSE
============================== */

$output = [];

if (!empty($events)) {

    foreach ($events as $event) {
        $eventName = $event['text']['name'] ?? '';
        $venueName = $event['venue']['text']['name'] ?? '';
        $evtPerformer = $event['performers'][0]['name'] ?? '';
        $when         = soEventWhen($event);   // no assumption that the date's text parts exist (see soEventWhen)
        $timestamp    = $when['ts'];
        $time         = $when['time'];
        $city  = $event['city']['text']['name'] ?? '';
        $state = $event['stateProvince']['text']['abbr'] ?? '';

        $output[] = [
            'id'              => (int)($event['id'] ?? 0),
            'name'            => $eventName,
            'date'            => $when['text'],
            'venue'           => $venueName,
            'price'           => $event['pricingInfo']['lowPrice']['text']['formatted'] ?? '',
            'loc'             => trim($city . ', ' . $state),
            'performer'       => $evtPerformer,
            'tab'             => $tab,
            'defaultCategory' => $event['defaultCategory'] ?? [],
            'placeholder'     => getCategoryFallbackImage($event['defaultCategory'] ?? [], $tab),
            'edate'           => $timestamp ? $timestamp : '',
            'slug'            => soEventSlug($event),
            'iso'             => $timestamp ? date('Y-m-d', $timestamp) : '',
            'time'            => (string)$time,
        ];
    }
}

if (empty($output) && $type !== '') {
    $fallbackKey = "home_events_{$tab}";
    $fallbackCache = cache_get($fallbackKey, 2 * 86400);   // the same 2-day limit as every other reader of the home lists

    if ($fallbackCache !== false) {
        header('Cache-Control: public, max-age=86400');
        header('X-Cache-Fallback: HIT');
        echo json_encode($fallbackCache);
        exit;
    }
}

// Same day: events whose performer has a stored picture come first (the date order itself is kept).
$output = soImageFirst($output, function ($o) { return [imageEntityTypeForPerformer($o['defaultCategory'] ?? []), $o['performer'] !== '' ? $o['performer'] : $o['name'], $o['defaultCategory'] ?? []]; },
    function ($o) { return $o['edate'] !== '' ? date('Y-m-d', (int) $o['edate']) : null; });
header('Cache-Control: public, max-age=86400');
header('X-Cache: HIT');
echo json_encode($output);
exit;