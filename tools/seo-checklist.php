<?php
require_once __DIR__ . '/../inc/cli-guard.php';
/**
 * On-page SEO checklist, one row per page, read from the page's real HTML.
 *
 *   php tools/seo-checklist.php --base=http://127.0.0.1:8163 --pages=/:event+tickets,/artist/zq-band:zq+band+tickets [--format=md|json]
 *
 * Each page is "path:focus+keyword". The checks follow the owner's on-page checklist (5 Dec 2026): keyword in the title, description, H1, URL and first
 * 100 words, keyword count in the visible copy and in link text, one H1, a heading outline, short paragraphs, internal and external links, image alt
 * text and lazy loading, Open Graph and Twitter tags, canonical, JSON-LD that parses and its types, a visible call to action. It reads HTML only;
 * Lighthouse and the admin SEO score (computeSeoScore) are separate tools.
 *
 * Keyword count: the target is 4 to 5 mentions on a page of 600+ words. Shorter pages scale down (about 1 per 150 words, at least 2, at most 5) because
 * more than that reads as stuffing, which the pasted guidance and the admin score both penalise. The count is made on the page's own sentences: it leaves out the head, the navigation,
 * header and footer chrome and every link's text (event cards and link lists repeat "tickets" by design; link text is checked on its own).
 * Use "auto" as the keyword to read the page's own focus keyword (the strip every template prints above the header).
 */

/** Pure: runs the checklist on one HTML string. Returns ['checks' => [key => [pass(bool), message]], 'facts' => [...]]. */
function slcAnalyse(string $html, string $path, string $keyword): array {
    $dom = new DOMDocument();
    $prevInternal = libxml_use_internal_errors(true);   // restored below: the caller's libxml mode is not ours to change
    $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($prevInternal);
    $xp = new DOMXPath($dom);
    if (strtolower(trim($keyword)) === 'auto') {   // the page's own focus keyword: the label strip every template prints above the header (soFocusKeyword)
        $strip = $xp->query('//*[contains(concat(" ", normalize-space(@class), " "), " so-keyword-h1 ")]')->item(0);
        $keyword = $strip ? trim(preg_replace('/\s+/u', ' ', $strip->textContent)) : '';
    }
    $kw = mb_strtolower(trim($keyword));
    $text = function (?DOMNode $n): string { return $n ? trim(preg_replace('/\s+/u', ' ', $n->textContent)) : ''; };
    $has = fn(string $hay): bool => $kw !== '' && mb_strpos(mb_strtolower($hay), $kw) !== false;
    $words = fn(string $s): int => count(preg_split('/\s+/u', trim($s), -1, PREG_SPLIT_NO_EMPTY));

    $title = $text($xp->query('//title')->item(0));
    $descN = $xp->query('//meta[@name="description"]/@content')->item(0);
    $desc = $descN ? trim($descN->nodeValue) : '';
    $h1s = $xp->query('//h1');
    $h1 = $h1s->length ? $text($h1s->item(0)) : '';

    // Visible copy: the main landmark if there is one, else the body, without scripts, styles, nav, header and footer chrome.
    $main = $xp->query('//main')->item(0) ?: $xp->query('//body')->item(0);
    $clone = $main ? $main->cloneNode(true) : null;
    $body = '';
    if ($clone) {
        $tmp = new DOMDocument(); $tmp->appendChild($tmp->importNode($clone, true));
        $txp = new DOMXPath($tmp);
        // Inside <main> only scripts, styles, nav and link text go: a page's hero is often a <header> inside main, and it is page copy.
        $drop = $xp->query('//main')->length ? '//script|//style|//noscript|//nav|//template|//svg|//a' : '//script|//style|//noscript|//nav|//header|//footer|//template|//svg|//a';
        foreach ($txp->query($drop) as $rm) { if ($rm->parentNode) $rm->parentNode->removeChild($rm); }
        $body = trim(preg_replace('/\s+/u', ' ', $tmp->textContent));
    }
    $wc = $words($body);
    $kwCount = $kw === '' ? 0 : mb_substr_count(mb_strtolower($body), $kw);
    $wantMax = 5;
    $wantMin = $wc >= 600 ? 4 : max(2, min(4, (int) round($wc / 150)));
    $first100 = implode(' ', array_slice(preg_split('/\s+/u', $body, -1, PREG_SPLIT_NO_EMPTY), 0, 100));

    // Links.
    $inLinks = 0; $exLinks = 0; $kwAnchors = 0; $badAnchors = 0;
    foreach ($xp->query('//main//a[@href]|//body//a[@href][not(ancestor::header) and not(ancestor::footer) and not(ancestor::nav)]') as $a) {
        $href = $a->getAttribute('href'); $t = $text($a);
        if (preg_match('#^(https?:)?//#i', $href) && !preg_match('#//(www\.)?(seatoutlet\.com|beta\.seatoutlet\.com|127\.0\.0\.1|localhost)#i', $href)) { $exLinks++; }
        elseif ($href !== '' && $href[0] !== '#' && stripos($href, 'javascript:') !== 0 && stripos($href, 'mailto:') !== 0 && stripos($href, 'tel:') !== 0) { $inLinks++; }
        if ($has($t) || $has($a->getAttribute('aria-label'))) $kwAnchors++;
        if (preg_match('/^(click here|here|read more|more|learn more)$/i', $t)) $badAnchors++;
    }

    // Images.
    $imgs = $xp->query('//img'); $noAlt = 0; $noLazy = 0; $noSize = 0;
    foreach ($imgs as $i => $im) {
        if (!$im->hasAttribute('alt') && $im->getAttribute('role') !== 'presentation' && $im->getAttribute('aria-hidden') !== 'true') $noAlt++;
        if ($i > 1 && $im->getAttribute('loading') !== 'lazy' && $im->getAttribute('fetchpriority') !== 'high') $noLazy++;
        if (!$im->hasAttribute('width') || !$im->hasAttribute('height')) $noSize++;
    }

    // Headings outline and paragraphs.
    $scope = $xp->query('//main')->length ? '//main' : '//body';   // the same fallback as the body text: a page without <main> is still read
    $h2 = $xp->query($scope . '//h2')->length;
    // Outline: levels in page order never jump down by more than one (an H2 followed by an H4 skips a level).
    $outlineJumps = 0; $prevLevel = 0;
    foreach ($xp->query($scope . '//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6]') as $hn) {
        $lvl = (int) substr($hn->nodeName, 1);
        if ($prevLevel > 0 && $lvl > $prevLevel + 1) $outlineJumps++;
        $prevLevel = $lvl;
    }
    $h2Kw = 0; foreach ($xp->query($scope . '//h2|' . $scope . '//h3') as $h) { if ($has($text($h))) $h2Kw++; }
    $longP = 0; foreach ($xp->query($scope . '//p') as $p) { if ($words($text($p)) > 120) $longP++; }

    // Structured data.
    $types = []; $badJson = 0;
    foreach ($xp->query('//script[@type="application/ld+json"]') as $s) {
        $j = json_decode($s->textContent, true);
        if (!is_array($j)) { $badJson++; continue; }
        foreach ((isset($j['@graph']) ? $j['@graph'] : (isset($j[0]) ? $j : [$j])) as $node) { if (isset($node['@type'])) $types[] = is_array($node['@type']) ? implode('/', $node['@type']) : $node['@type']; }
    }
    $meta = function (string $q) use ($xp): string { $n = $xp->query($q)->item(0); return $n ? trim($n->nodeValue) : ''; };
    $slug = trim($path, '/');
    $slugKw = $kw !== '' && (strpos($slug, str_replace(' ', '-', $kw)) !== false || count(array_filter(explode(' ', $kw), fn($w) => strlen($w) > 1 && $w !== 'in' && strpos($slug, $w) !== false)) >= max(1, (int) ceil(count(explode(' ', $kw)) / 2)));
    $cta = $xp->query($scope . '//a[contains(concat(" ", normalize-space(@class), " "), " btn ")]|' . $scope . '//button|' . $scope . '//form')->length;

    $c = [];
    $ck = function (string $k, bool $ok, string $msg) use (&$c) { $c[$k] = [$ok, $msg]; };
    $ck('title_keyword', $has($title), "title: \"$title\"");
    $ck('title_length', mb_strlen($title) >= 30 && mb_strlen($title) <= 65, 'title length ' . mb_strlen($title));
    $ck('description_keyword', $has($desc), 'description length ' . mb_strlen($desc));
    $ck('description_length', mb_strlen($desc) >= 110 && mb_strlen($desc) <= 160, 'description length ' . mb_strlen($desc));
    $ck('one_h1', $h1s->length === 1, $h1s->length . ' H1');
    $ck('h1_keyword', $has($h1), "H1: \"$h1\"");
    $ck('url_keyword', $path === '/' ? true : $slugKw, "url $path");
    $ck('keyword_first_100_words', $has($first100), 'first 100 words');
    $ck('keyword_count', $kwCount >= $wantMin && $kwCount <= $wantMax, "keyword x$kwCount in $wc words (want $wantMin-$wantMax)");
    $ck('keyword_in_anchor', $kwAnchors >= 1, "$kwAnchors link(s) with the keyword");
    $ck('keyword_in_subheading', $h2Kw >= 1, "$h2Kw subheading(s) with the keyword");
    $ck('heading_outline', $h2 >= 2 && $outlineJumps === 0, "$h2 H2 in main, $outlineJumps skipped heading level(s)");
    $ck('short_paragraphs', $longP === 0, "$longP paragraph(s) over 120 words");
    $ck('internal_links', $inLinks >= 3, "$inLinks internal link(s)");
    $ck('external_links', $exLinks >= 1, "$exLinks external link(s)");
    $ck('descriptive_anchors', $badAnchors === 0, "$badAnchors generic anchor(s)");
    $ck('images_alt', $noAlt === 0, "$noAlt of " . $imgs->length . ' images without alt');
    $ck('images_lazy_and_sized', $noLazy === 0 && $noSize === 0, "$noLazy not lazy (after the first two), $noSize without width/height");
    $ck('canonical', $meta('//link[@rel="canonical"]/@href') !== '', 'canonical');
    $ck('og_tags', $meta('//meta[@property="og:title"]/@content') !== '' && $meta('//meta[@property="og:description"]/@content') !== '' && $meta('//meta[@property="og:image"]/@content') !== '', 'og:title/description/image');
    $ck('twitter_tags', $meta('//meta[@name="twitter:card"]/@content') !== '', 'twitter:card');
    $ck('schema_valid', $badJson === 0 && count($types) > 0, count($types) . ' node(s), ' . $badJson . ' invalid block(s)');
    $ck('schema_page_type', (bool) array_intersect($types, ['WebPage', 'CollectionPage', 'AboutPage', 'ContactPage', 'Article', 'BlogPosting', 'Event', 'MusicGroup', 'Place', 'City', 'SportsTeam', 'Person', 'ItemList', 'FAQPage']), implode(',', array_unique($types)));
    $ck('schema_breadcrumb', $path === '/' ? true : in_array('BreadcrumbList', $types, true), 'BreadcrumbList');
    $ck('call_to_action', $cta > 0, "$cta CTA element(s)");
    return ['keyword' => $keyword, 'checks' => $c, 'facts' => ['words' => $wc, 'keyword_count' => $kwCount, 'types' => array_values(array_unique($types))]];
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $opt = getopt('', ['base:', 'pages:', 'format::']);
    $base = rtrim((string) ($opt['base'] ?? ''), '/');
    if ($base === '' || empty($opt['pages'])) { fwrite(STDERR, "Usage: php tools/seo-checklist.php --base=http://127.0.0.1:8163 --pages=/:event+tickets,/artist/x:x+tickets [--format=md|json]\n"); exit(2); }
    $rows = [];
    foreach (explode(',', (string) $opt['pages']) as $spec) {
        [$path, $kwp] = array_pad(explode(':', $spec, 2), 2, '');
        if (trim($kwp) === '') $kwp = 'auto';   // "/path" alone reads the page's own focus keyword
        $ctx = stream_context_create(['http' => ['timeout' => 120, 'ignore_errors' => true, 'header' => "User-Agent: seo-checklist\r\n"]]);
        $html = @file_get_contents($base . $path, false, $ctx);
        $code = 0; foreach ($http_response_header ?? [] as $h) { if (preg_match('#^HTTP/\S+ (\d{3})#', $h, $m)) $code = (int) $m[1]; }
        if ($html === false || $html === '') { $rows[] = ['path' => $path, 'status' => $code, 'error' => 'no body']; continue; }
        $r = slcAnalyse($html, $path, str_replace('+', ' ', $kwp));
        $rows[] = ['path' => $path, 'keyword' => $r['keyword'], 'status' => $code] + $r;
    }
    if (($opt['format'] ?? 'md') === 'json') { echo json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n"; exit(0); }
    $keys = null;
    foreach ($rows as $r) { if (isset($r['checks'])) { $keys = array_keys($r['checks']); break; } }
    echo '| Page | Keyword | HTTP | Pass | Failing checks |', "\n|---|---|---|---|---|\n";
    foreach ($rows as $r) {
        if (!isset($r['checks'])) { echo "| {$r['path']} | - | {$r['status']} | - | {$r['error']} |\n"; continue; }
        $fail = []; foreach ($r['checks'] as $k => [$ok, $msg]) { if (!$ok) $fail[] = "$k ($msg)"; }
        echo '| ' . str_replace('|', '\\|', $r['path']) . " | " . str_replace('|', '\\|', $r['keyword']) . " | {$r['status']} | " . (count($r['checks']) - count($fail)) . '/' . count($r['checks']) . ' | ' . ($fail ? str_replace('|', '\\|', implode('; ', $fail)) : 'none') . " |\n";
    }
}
