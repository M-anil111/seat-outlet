<?php
require_once 'functions.php';

// Public documentation for the read-only events search that AI assistants (Claude, ChatGPT) can connect to.
// This page runs no query and makes no TicketNetwork call of its own (the shared header does its usual page lookup). The server itself is mcp.php (docs/mcp-events.md).
$pageMetaTitle = 'Seat Outlet for AI Assistants: Event Search | Seat Outlet';
$pageMetaDescription = 'Connect Seat Outlet to Claude or another AI assistant to search upcoming concerts, sports and theater events and open the event page to buy.';
$pageCanonicalUrl = HOME_URL . '/ai-assistants';
include 'header.php';
?>
<section>
	<div class="container py-4" style="max-width: 820px;">
		<h1 class="fs-2 fw-bold mb-3">Seat Outlet for AI assistants</h1>
		<p class="lead">Ask an AI assistant to find upcoming concerts, sports and theater events on Seat Outlet. The assistant shows the date, venue, city and the lowest listed price, with a link to the event page where you see current prices and seats and check out.</p>

		<h2 class="fs-4 fw-bold mt-4">What it does</h2>
		<ul>
			<li><strong>Search events</strong> by words in the event or venue name (artist and team names are usually part of the event name), city, state, category and date range, with an optional maximum price. Results are the next upcoming events that have tickets, soonest first, up to 10 at a time.</li>
			<li><strong>Get one event</strong> by its id from a search: date and time, venue, city, lowest listed price and the event page link.</li>
		</ul>
		<p>It only reads event information. It does not buy tickets, create accounts or ask for any personal details, and it needs no sign-in.</p>

		<h2 class="fs-4 fw-bold mt-4">Add it to Claude</h2>
		<ol>
			<li>In Claude, open <strong>Settings</strong>, then <strong>Connectors</strong>, then <strong>Add custom connector</strong>.</li>
			<li>Enter the server address <code>https://seatoutlet.com/mcp</code> and leave sign-in empty.</li>
			<li>Start a chat and ask, for example: <em>Find concerts in Chicago in the next month.</em></li>
		</ol>
		<p>Other assistants that support remote MCP servers can use the same address.</p>

		<h2 class="fs-4 fw-bold mt-4">Example questions</h2>
		<ul>
			<li>Find NBA games in Los Angeles this month under $150.</li>
			<li>What concerts are in Austin next weekend?</li>
			<li>Show me the details for this event.</li>
		</ul>

		<h2 class="fs-4 fw-bold mt-4">Prices and what to expect</h2>
		<p>Seat Outlet is a resale marketplace. Prices are set by sellers and may be above or below face value. The price an assistant shows comes from a saved copy of our event catalog and can be out of date, so confirm the current price on the event page before you buy. Results show US dollar prices only. Checkout is hosted by TicketNetwork, as on the rest of the site.</p>

		<h2 class="fs-4 fw-bold mt-4">Privacy</h2>
		<p>The search does not use accounts or cookies. Requests are rate limited using a short-lived counter based on a hash of the visitor address. The counter expires within about two minutes and is cleared out later. See our <a href="/privacy-policy">privacy policy</a> for how the rest of the site handles data.</p>

		<h2 class="fs-4 fw-bold mt-4">Support</h2>
		<p>Questions or problems: <a href="mailto:support@seatoutlet.com">support@seatoutlet.com</a>, or see <a href="/ticket-customer-service">customer service</a>.</p>
	</div>
</section>
<?php include 'footer.php'; ?>
