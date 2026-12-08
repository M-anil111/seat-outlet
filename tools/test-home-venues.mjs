// CI: the home page's "Top Venues" block is fetched and started when it is near the screen, not at page load. main.js used to call the loader
// directly at start (and again when the place was found), so the venues were fetched and a Slick slider started although the block sits
// thousands of pixels down; a visitor who never scrolls that far cost a request and a layout pass for nothing.
// The venues endpoint is answered here, so no ticket API call is made. Run: node tools/test-home-venues.mjs http://127.0.0.1:8161
import { createRequire } from 'node:module';
const require = createRequire(import.meta.url);
const { chromium } = require('playwright');

const base = (process.argv[2] || 'http://127.0.0.1:8161').replace(/\/$/, '');
let fail = 0;
const check = (name, ok, detail = '') => { if (!ok) { console.log(`FAIL ${name}${detail ? ': ' + detail : ''}`); fail++; } else console.log(`ok   ${name}`); };
const venues = Array.from({ length: 6 }, (_, i) => ({ slug: `test-hall-${i + 1}-${8100 + i}`, name: `Test Hall ${i + 1}`, city: 'Austin', state: 'TX', image: '/images/venue-480.webp' }));

const browser = await chromium.launch();
for (const [label, viewport, mobile] of [['phone', { width: 412, height: 823 }, true], ['desktop', { width: 1280, height: 900 }, false]]) {
  const ctx = await browser.newContext({ viewport, isMobile: mobile });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  let calls = 0;
  await page.route('**/ajax/get-nearby-venues.php*', async (route) => { calls++; await route.fulfill({ status: 200, contentType: 'application/json', headers: { 'X-So-Venue-Scope': 'top' }, body: JSON.stringify(venues) }).catch(() => {}); });
  await page.goto(base + '/', { waitUntil: 'load', timeout: 90000 });
  await page.waitForTimeout(2500);   // the place lookup and every start-up call have run by now
  const top = await page.evaluate(() => { const s = document.querySelector('.venue-section'); return Math.round(s.getBoundingClientRect().top + scrollY) - innerHeight; });
  check(`${label}: the venues block starts outside the observer's 600 px trigger zone (${top} px past the first screen)`, top > 600, String(top));
  check(`${label}: the venues are not fetched at page load`, calls === 0, `${calls} request(s)`);
  const sliderIdle = await page.evaluate(() => !document.querySelector('.venue-slider').classList.contains('slick-initialized'));
  check(`${label}: no slider is started on the venues before they are near`, sliderIdle);
  await page.evaluate(() => document.querySelector('.venue-section').scrollIntoView());
  await page.waitForFunction(() => { const s = document.querySelector('.venue-slider'); return s && s.classList.contains('slick-initialized') && s.querySelectorAll('.slick-slide .so-vc').length === 6; }, null, { timeout: 20000 }).catch(() => {});
  const shown = await page.evaluate(() => { const s = document.querySelector('.venue-slider'); return { init: s.classList.contains('slick-initialized'), cards: s.querySelectorAll('.slick-slide .so-vc').length, title: (document.querySelector('.venue-section h2') || {}).textContent }; });
  check(`${label}: scrolling to the block loads its venues into a started slider`, shown.init && shown.cards === 6, JSON.stringify(shown));
  check(`${label}: the block is fetched exactly once`, calls === 1, `${calls} request(s)`);
  // The same place asked for again later (main.js asks again after its address lookup, up to about 4 seconds on) is not fetched again: no clock decides it.
  await page.waitForTimeout(1800);
  await page.evaluate(() => window.loadNearbyVenues());
  await page.waitForTimeout(400);
  check(`${label}: the same place asked for again after a pause is not fetched again`, calls === 1, `${calls} request(s)`);
  // Once it has loaded, asking again (a new place) loads at once.
  await page.evaluate(() => { document.cookie = 'so_lat=30.27; path=/'; document.cookie = 'so_lng=-97.74; path=/'; window.loadNearbyVenues(); });
  await page.waitForTimeout(800);
  check(`${label}: a later call (a new place) fetches again at once`, calls === 2, `${calls} request(s)`);
  check(`${label}: no script errors`, errors.length === 0, errors.join(' | '));
  await ctx.close();
}
// A visitor near the block (a short page or a tall window) gets it at once.
{
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 9000 } });
  const page = await ctx.newPage();
  let calls = 0;
  await page.route('**/ajax/get-nearby-venues.php*', async (route) => { calls++; await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(venues) }).catch(() => {}); });
  await page.goto(base + '/', { waitUntil: 'load', timeout: 90000 });
  await page.waitForFunction(() => document.querySelectorAll('.venue-slider .slick-slide .so-vc').length === 6, null, { timeout: 20000 }).catch(() => {});
  check('a block that is already on screen loads at once, once', calls === 1 && (await page.evaluate(() => document.querySelectorAll('.venue-slider .slick-slide .so-vc').length)) === 6, `${calls} request(s)`);
  await ctx.close();
}
// A failed block says so and Try Again fetches it again, even straight after the failure (a failure is never skipped as a repeat).
{
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  const page = await ctx.newPage();
  let calls = 0; let failing = true;
  await page.route('**/ajax/get-nearby-venues.php*', async (route) => {
    calls++;
    if (failing) return route.fulfill({ status: 500, contentType: 'text/plain', body: 'error' }).catch(() => {});
    await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(venues) }).catch(() => {});
  });
  await page.goto(base + '/', { waitUntil: 'load', timeout: 90000 });
  await page.evaluate(() => document.querySelector('.venue-section').scrollIntoView());
  const retry = page.locator('.venue-slider .retry-load-venues');
  await retry.waitFor({ timeout: 15000 }).catch(() => {});
  check('a failed block offers Try Again', (await retry.count()) === 1);
  if (await retry.count()) {
    failing = false;
    await retry.click();
    await page.waitForFunction(() => document.querySelectorAll('.venue-slider .slick-slide .so-vc').length === 6, null, { timeout: 20000 }).catch(() => {});
    check('Try Again shows the venues', (await page.evaluate(() => document.querySelectorAll('.venue-slider .slick-slide .so-vc').length)) === 6, `${calls} request(s)`);
  }
  await ctx.close();
}
await browser.close();
if (fail) { console.log(`${fail} check(s) failed`); process.exit(1); }
console.log('ok: the venues block loads when it is near the screen');
