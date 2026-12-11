<?php
/**
 * Read-only events search for AI assistants: an MCP server (Streamable HTTP, JSON answers, no sessions, no event stream).
 *   POST /mcp   Content-Type: application/json   one JSON-RPC message per request
 *
 * Off until SO_MCP=1 is set in inc/env.local.php. It reads only the local catalog copy: no TicketNetwork call. Its only possible write is the
 * clean URL slug of an event it returns (the same registration every listing page does).
 * The rules and the logic are in inc/mcp-events.php (docs/mcp-events.md has the setup and the limits).
 */
// The switch first, before the application (and its database connection) is loaded: a switched-off server must be a plain 404 even if the
// database is down. inc/env.local.php is where the host sets SO_MCP (the same file functions.php loads; robots.php does the same).
foreach ([__DIR__ . '/inc/env.local.php', __DIR__ . '/../inc/env.local.php'] as $mcpEnvFile) {   // the same two files, in the same order, as db/config.php
    if (is_file($mcpEnvFile)) {
        require_once $mcpEnvFile;
        $mcpPass = getenv('DB_PASS');
        if ($mcpPass !== false && $mcpPass !== '') { break; }   // a complete file ends the search; an incomplete one is followed by the parent's
    }
}
if (trim((string) getenv('SO_MCP')) !== '1') {
    http_response_code(404);
    header('Cache-Control: no-store');
    exit;
}
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/inc/mcp-events.php';
require_once __DIR__ . '/inc/tn-bulk-read.php';

$mcpSend = static function (int $status, array $headers, string $body): void {
    http_response_code($status);
    foreach ($headers as $k => $v) header($k . ': ' . $v);
    if ($body !== '') echo $body;
    exit;
};
$mcpPlain = ['Content-Type' => 'application/json; charset=UTF-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'];

// Never compete with visitors: while the server is busy or short of memory, say so and let the client come back.
if (soBackgroundShouldYield()) {
    $mcpSend(503, $mcpPlain + ['Retry-After' => '30'], json_encode(soMcpRpcError(null, -32000, 'The server is busy. Please try again in a minute.')));
}

// Per visitor and global limits (fixed windows; the limiter fails open if its table is unavailable, as everywhere else on the site).
$mcpIp = soIpHash(soClientIp());
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'OPTIONS'
    && (!soRateHit('mcp-ip', $mcpIp, 30, 60) || !soRateHit('mcp-all', 'all', 600, 60))) {
    $mcpSend(429, $mcpPlain + ['Retry-After' => '30'], json_encode(soMcpRpcError(null, -32000, 'Too many requests. Please slow down.')));
}

$mcpHeaders = [];
foreach (['origin' => 'HTTP_ORIGIN', 'content-type' => 'CONTENT_TYPE'] as $k => $key) $mcpHeaders[$k] = (string) ($_SERVER[$key] ?? '');
// Read at most one byte past the cap, never the whole of an oversized body.
$mcpBody = (string) file_get_contents('php://input', false, null, 0, SO_MCP_MAX_BODY + 1);
$mcpHost = (string) (parse_url(HOME_URL, PHP_URL_HOST) ?: '');

$out = soMcpServe((string) ($_SERVER['REQUEST_METHOD'] ?? ''), $mcpHeaders, $mcpBody, $mcpHost, [
    'db' => defined('MYSQLI') && MYSQLI instanceof mysqli ? MYSQLI : null,
    'now' => time(),
    'base' => HOME_URL,
    'ready' => tnBulkReady(),
]);
$mcpSend($out['status'], $out['headers'], $out['body']);
