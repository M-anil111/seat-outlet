<?php
/**
 * CI: the public documentation page for the AI-assistant events search (ai-assistants.php) stays true to the server it describes
 * (mcp.php, inc/mcp-events.php). Claude's directory needs a documentation URL; a page that drifts from the code would mislead reviewers and users.
 * Run: php tools/test-ai-assistants-page.php   (no database needed)
 */
$root = dirname(__DIR__);
$fail = 0;
function aiCheck(string $name, bool $ok, string $detail = ''): void { global $fail; if (!$ok) { echo "FAIL $name" . ($detail !== '' ? ": $detail" : '') . "\n"; $fail++; } }

$page = (string) @file_get_contents($root . '/ai-assistants.php');
$mcp = (string) @file_get_contents($root . '/inc/mcp-events.php');
aiCheck('the page exists', $page !== '');
aiCheck('it has one H1 and a canonical URL on the site', substr_count($page, '<h1') === 1 && strpos($page, "HOME_URL . '/ai-assistants'") !== false);
aiCheck('it is a static page: no database, TicketNetwork or cache call', !preg_match('/MYSQLI|tnRequest|tnBulk|soCache/', $page));
aiCheck('it gives the canonical host address (the www host redirects and breaks a POST)', strpos($page, 'https://seatoutlet.com/mcp') !== false && strpos($page, 'www.seatoutlet.com') === false);
aiCheck('it links the privacy policy and names the support address', strpos($page, 'href="/privacy-policy"') !== false && strpos($page, 'support@seatoutlet.com') !== false);
aiCheck('it says the price can be out of date and is set by sellers (as the tools do)', stripos($page, 'can be out of date') !== false && stripos($page, 'set by sellers') !== false);
aiCheck('it says the tool only reads and needs no sign-in', stripos($page, 'only reads') !== false && stripos($page, 'no sign-in') !== false);
aiCheck('it does not promise a lowest or best price', !preg_match('/\b(cheapest|best price|guarantee[sd]? (the )?lowest)\b/i', $page));
// The numbers it states match the code.
preg_match('/const SO_MCP_MAX_RESULTS\s*=\s*(\d+);/', $mcp, $m);
aiCheck('the result cap on the page matches SO_MCP_MAX_RESULTS', isset($m[1]) && strpos($page, 'up to ' . $m[1] . ' at a time') !== false, $m[1] ?? 'constant not found');
aiCheck('both tools it describes exist', strpos($mcp, "'name' => 'search_events'") !== false && strpos($mcp, "'name' => 'get_event'") !== false);

echo $fail ? "ai assistants page: $fail failed\n" : "ai assistants page: all passed\n";
exit($fail ? 1 : 0);
