<?php
require_once __DIR__ . '/../inc/cli-guard.php';
require_once __DIR__ . '/../inc/cron-report.php'; soCronWatch('home-venues');   // a failure reaches the error log and Sentry
require_once __DIR__ . '/../functions.php';
soCronYieldIfBusy('home-venues');   // background work yields to visitors when the server is busy or short of memory (inc/server-load.php)

$topVenues = getTopVenues(6);

$output = [];    

if (!empty($topVenues)) {
    foreach ($topVenues as $venue) {        
        $output[] = [
            'slug'  => soVenueSlug((string) ($venue['text']['name'] ?? ''), (int) ($venue['id'] ?? 0), trim((string) ($venue['city']['text']['name'] ?? '') . ', ' . (string) ($venue['stateProvince']['text']['abbr'] ?? ''), ', ')),
            'name'  => $venue['text']['name'] ?? '',
            'city'  => $venue['city']['text']['name'] ?? '',
            'state' => $venue['stateProvince']['text']['abbr'] ?? '',
            'image' => "/images/venue-480.webp"
        ];       
    }
}

$cacheKey = "top_venues";
cache_set($cacheKey, $output);
    
echo "home venues cache refreshed on " . date('Y-m-d H:i:s');