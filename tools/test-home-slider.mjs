// CI: the home page's event slider starts Slick once, on the real cards (it used to start on placeholder cards, then remove them, add the cards
// and set the position: each of those passes makes Slick measure every slide with a forced layout, about 700 ms of main-thread time on a phone
// at 4x CPU slowdown, the largest script cost on the home page). While the events are on their way the placeholders stay a plain flex row.
// The events endpoint is answered here, so no ticket API call is made.
// Run: node tools/test-home-slider.mjs http://127.0.0.1:8161
import { createRequire } from 'node:module';
const require = createRequire(import.meta.url);
const { chromium } = require('playwright');

const base = (process.argv[2] || 'http://127.0.0.1:8161').replace(/\/$/, '');
let fail = 0;
const check = (name, ok, detail = '') => { if (!ok) { console.log(`FAIL ${name}${detail ? ': ' + detail : ''}`); fail++; } else console.log(`ok   ${name}`); };

const events = (tab) => Array.from({ length: 6 }, (_, i) => ({ id: 9100 + i, name: `Test Show ${i + 1}`, tab, slug: `test-show-${i + 1}-${9100 + i}`, date: 'Sat, Jan 9', iso: '2027-01-09T20:00:00', venue: 'Test Hall', loc: 'Austin, TX', price: '$' + (40 + i) }));

const browser = await chromium.launch();
// Waits (up to 20 s, a slow runner included) until a tab's slider is started and holds six real cards; false if it never does.
const showsCards = (page, sel) => page.waitForFunction((q) => { const s = document.querySelector(q); return !!s && s.classList.contains('slick-initialized') && s.querySelectorAll('.slick-slide .so-evc:not(.so-evc--skeleton)').length === 6; }, sel, { timeout: 20000 }).then(() => true, () => false);
for (const [label, viewport, mobile] of [['phone', { width: 412, height: 823 }, true], ['desktop', { width: 1280, height: 900 }, false]]) {
  const ctx = await browser.newContext({ viewport, isMobile: mobile });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  let calls = 0;
  let release; const held = new Promise((r) => { release = r; });
  await page.route('**/ajax/get-location-category-events.php*', async (route) => {
    const url = new URL(route.request().url());
    if (calls++ === 0) await held;   // the first answer is held until the test has looked at the placeholders
    await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(events(url.searchParams.get('tab') || 'concerts')) }).catch(() => {});
  });
  await page.addInitScript(() => {
    window.__reinit = 0; window.__init = 0; window.__cls = 0;
    new PerformanceObserver((l) => { for (const e of l.getEntries()) if (!e.hadRecentInput) window.__cls += e.value; }).observe({ type: 'layout-shift', buffered: true });
    // Slick fires init and reInit on the slider; counted from document, before the page's own scripts run.
    document.addEventListener('DOMContentLoaded', () => { const $ = window.jQuery; if (!$) return; $(document).on('init', '.custom-slider', () => window.__init++); $(document).on('reInit', '.custom-slider', () => window.__reinit++); });
  });
  await page.goto(base + '/', { waitUntil: 'load', timeout: 90000 });
  await page.waitForTimeout(800);
  const waiting = await page.evaluate(() => { const s = document.querySelector('#concerts .custom-slider'); return { init: s.classList.contains('slick-initialized'), placeholders: s.querySelectorAll('.so-evc--skeleton').length, loading: s.classList.contains('skeleton-loading'), inits: window.__init }; });
  check(`${label}: Slick is not started on placeholder cards`, waiting.init === false && waiting.inits === 0, JSON.stringify(waiting));
  check(`${label}: placeholder cards are on screen while the events load`, waiting.placeholders > 0 && waiting.loading === true, JSON.stringify(waiting));
  release();
  await showsCards(page, '#concerts .custom-slider');
  const done = await page.evaluate(() => { const s = document.querySelector('#concerts .custom-slider'); return { init: s.classList.contains('slick-initialized'), loading: s.classList.contains('skeleton-loading'), cards: s.querySelectorAll('.slick-slide .so-evc:not(.so-evc--skeleton)').length, placeholders: s.querySelectorAll('.so-evc--skeleton').length, arrows: s.querySelectorAll('.slick-arrow').length, inits: window.__init, reinits: window.__reinit, cls: window.__cls }; });
  check(`${label}: the real cards are in a started slider`, done.init && done.cards === 6 && done.placeholders === 0 && done.loading === false, JSON.stringify(done));
  check(`${label}: Slick started once and never re-initialized`, done.inits === 1 && done.reinits === 0, `init ${done.inits}, reInit ${done.reinits}`);
  check(`${label}: the slider has its arrows`, done.arrows >= 1, String(done.arrows));
  // An identical request right after the list answered is skipped (the page asks twice at start); a pause later it goes through again.
  const beforeRepeat = calls;
  await page.evaluate(() => window.loadLocationCategory('concerts', '', '', ''));
  await page.waitForTimeout(300);
  check(`${label}: an identical repeat right after the answer is not fetched again`, calls === beforeRepeat, `${beforeRepeat} -> ${calls}`);
  await page.waitForTimeout(1700);
  await page.evaluate(() => window.loadLocationCategory('concerts', '', '', ''));
  await showsCards(page, '#concerts .custom-slider');
  check(`${label}: the same list asked for again later is fetched again`, calls === beforeRepeat + 1, `${beforeRepeat} -> ${calls}`);
  check(`${label}: layout shift stays small`, done.cls < 0.05, done.cls.toFixed(4));
  // Another tab starts its own slider from placeholders the same way.
  const pill = await page.$('button.category-pill:not(.active)');
  check(`${label}: there is a second tab`, !!pill);
  if (pill) {
    await pill.click();
    await showsCards(page, '.tab-pane.show.active .custom-slider');
    const tab = await page.evaluate(() => { const s = document.querySelector('.tab-pane.show.active .custom-slider'); return { init: s.classList.contains('slick-initialized'), cards: s.querySelectorAll('.slick-slide .so-evc:not(.so-evc--skeleton)').length, loading: s.classList.contains('skeleton-loading') }; });
    check(`${label}: a second tab shows its cards in a started slider`, tab.init && tab.cards === 6 && tab.loading === false, JSON.stringify(tab));
  }
  // Going back to the first tab at once fetches it again (the skip applies to an identical repeat only, never after a different list).
  const callsBefore = calls;
  const firstPill = await page.$('button.category-pill');
  if (firstPill) {
    await firstPill.click();
    await showsCards(page, '#concerts .custom-slider');
    const back = await page.evaluate(() => { const s = document.querySelector('.tab-pane.show.active .custom-slider'); return { id: s.parentElement.id, init: s.classList.contains('slick-initialized'), cards: s.querySelectorAll('.slick-slide .so-evc:not(.so-evc--skeleton)').length }; });
    check(`${label}: going back to the first tab fetches and shows it again`, calls > callsBefore && back.id === 'concerts' && back.init && back.cards === 6, JSON.stringify({ back, calls, callsBefore }));
  }
  check(`${label}: no script errors`, errors.length === 0, errors.join(' | '));
  await ctx.close();
}
// An empty list is an answer: an identical repeat right after it is skipped too, and it says so.
{
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  const page = await ctx.newPage();
  let calls = 0;
  await page.route('**/ajax/get-location-category-events.php*', async (route) => { calls++; await route.fulfill({ status: 200, contentType: 'application/json', body: '[]' }).catch(() => {}); });
  await page.goto(base + '/', { waitUntil: 'load', timeout: 90000 });
  await page.waitForFunction(() => /No events found/.test((document.querySelector('#concerts .custom-slider') || {}).textContent || ''), null, { timeout: 20000 }).catch(() => {});
  const text = await page.evaluate(() => (document.querySelector('#concerts .custom-slider') || {}).textContent || '');
  check('an empty list says there are no events', /No events found/.test(text), text.trim().slice(0, 60));
  const before = calls;
  await page.evaluate(() => window.loadLocationCategory('concerts', '', '', ''));
  await page.waitForTimeout(300);
  check('an identical repeat right after an empty answer is not fetched again', calls === before, `${before} -> ${calls}`);
  await ctx.close();
}
// A failed list says so, and Try Again fetches it again and shows the cards (a failure is never skipped as a repeat).
{
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  const page = await ctx.newPage();
  let calls = 0;
  let failing = true;   // every request fails until the test is ready to retry, however many the page makes at start
  await page.route('**/ajax/get-location-category-events.php*', async (route) => {
    calls++;
    if (failing) return route.fulfill({ status: 500, contentType: 'text/plain', body: 'error' }).catch(() => {});
    await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(events('concerts')) }).catch(() => {});
  });
  await page.goto(base + '/', { waitUntil: 'load', timeout: 90000 });
  const retry = page.locator('#concerts .retry-load-events');
  await retry.waitFor({ timeout: 10000 }).catch(() => {});
  check('a failed list offers Try Again', (await retry.count()) === 1);
  if (await retry.count()) {
    failing = false;
    await retry.click();
    await showsCards(page, '#concerts .custom-slider');
    const after = await page.evaluate(() => { const s = document.querySelector('#concerts .custom-slider'); return { init: s.classList.contains('slick-initialized'), cards: s.querySelectorAll('.slick-slide .so-evc:not(.so-evc--skeleton)').length }; });
    check('Try Again shows the cards', after.init && after.cards === 6, JSON.stringify({ after, calls }));
  }
  await ctx.close();
}
await browser.close();
if (fail) { console.log(`${fail} check(s) failed`); process.exit(1); }
console.log('ok: the home event slider starts once, on the real cards');
