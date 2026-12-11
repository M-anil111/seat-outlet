<?php
require_once __DIR__ . '/../inc/cli-guard.php';
require_once __DIR__ . '/../inc/cron-report.php'; soCronWatch('home-events');   // a failure reaches the error log and Sentry
require_once __DIR__ . '/../functions.php';
soCronYieldIfBusy('home-events');   // background work yields to visitors when the server is busy or short of memory (inc/server-load.php)

$tabs = ['concerts', 'sports', 'theatre', 'festival'];

$categoryMap = [
    'concerts' => '.1859.1986.',
    'sports'   => '.1859.1988.',
    'theatre'  => '.1859.1989.',
    'festival' => '.1859.1986.1877.'
];

foreach ($tabs as $tab) {
    if (!isset($categoryMap[$tab])) {
        continue;
    }

    $rootPath = $categoryMap[$tab];
    if($tab == 'festival') {
        $events = fetchLocationCategoryEvents($rootPath);
    }else{
        $events = fetchGroupedEvents($rootPath);
    }
    
    $output = [];
    if (!empty($events) && is_array($events)) {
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
            ];
        }
    }

    // An empty answer (a throttled or failed fetch) keeps the last good list instead of blanking the home page. Every reader of
    // home_events_* uses a 2-day limit (site pages, search, order confirmation, image warm-up and the SEO schema file).
    if ($output) {
        cache_set("home_events_{$tab}", $output);
    }

}

echo "home events cache refreshed on " . date('Y-m-d H:i:s');