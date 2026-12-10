// CI: a page does not scroll itself on load, and the date strip brings the selected day into view by moving the strip sideways only.
// js/events-listing.js used to call scrollIntoView({ block: 'nearest' }) on the selected pill, which also scrolls the whole page down to the strip
// whenever the strip sits below the first screen (an artist page drifted about 257 px on load with no input).
//
// The check is self-contained: it serves a small page with the strip's real markup (events mode) below a tall spacer, so the strip is well below the
// first screen, and loads the real built script from the site (no ticket data needed, so it runs in CI).
//   node tools/test-no-autoscroll.mjs http://127.0.0.1:8161
// With --real it also loads real listing pages and needs the local fixtures (php tools/seed-critical-fixtures.php, the site running on the bulk copy):
//   node tools/test-no-autoscroll.mjs http://127.0.0.1:8170 --real
import { createRequire } from 'node:module';
const require = createRequire(import.meta.url);
const { chromium } = require('playwright');

const args = process.argv.slice(2);
const base = (args.find((a) => !a.startsWith('--')) || 'http://127.0.0.1:8161').replace(/\/$/, '');
const real = args.includes('--real');
let fail = 0;
const check = (name, ok, detail = '') => { if (!ok) { console.log(`FAIL ${name}${detail ? ': ' + detail : ''}`); fail++; } else console.log(`ok   ${name}`); };

const iso = (offset) => { const d = new Date(Date.now() + offset * 86400000); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };
const rows = Array.from({ length: 14 }, (_, i) => `<div class="performer-event-item" data-so-day="${iso(i * 3 + 1)}">Event ${i + 1}</div>`).join('');
const html = (script) => `<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<style>
  body { margin: 0; font: 16px sans-serif; }
  .spacer { height: 1500px; }
  .so-dates-wrap { padding: 8px; }
  [data-so-subs-track] { display: flex; gap: 8px; overflow-x: auto; width: min(100%, 560px); scroll-behavior: auto; }   /* narrower than its 15 pills at every screen size */
  .so-date { flex: 0 0 72px; height: 72px; display: flex; flex-direction: column; align-items: center; justify-content: center; border: 1px solid #ccc; }
  .performer-event-item { padding: 12px; border-bottom: 1px solid #eee; }
</style></head><body>
<div class="spacer">Content above the date strip</div>
<div class="so-dates-wrap" data-so-dates="events" hidden><div data-so-subs-track></div></div>
<div id="eventsSection">${rows}</div>
<script src="${script}"></script>
</body></html>`;

const browser = await chromium.launch();
for (const [label, viewport, mobile] of [['phone', { width: 412, height: 823 }, true], ['desktop', { width: 1280, height: 900 }, false]]) {
  const ctx = await browser.newContext({ viewport, isMobile: mobile });
  for (const [what, hash] of [['no day selected', ''], ['a later day selected', '#day=' + iso(37)]]) {
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    // Answered here but on the site's own address, so the real script loads from the same origin (a different host is refused as a private-network request).
    await page.route(base + '/__strip-test**', (route) => route.fulfill({ status: 200, contentType: 'text/html', body: html(base + '/js/events-listing.min.js') }));
    await page.addInitScript(() => { window.__sc = 0; window.addEventListener('scroll', () => { window.__sc++; }, { passive: true }); });
    await page.goto(base + '/__strip-test' + hash, { waitUntil: 'load', timeout: 60000 });
    await page.waitForFunction(() => document.querySelectorAll('[data-so-subs-track] .so-date').length > 1, null, { timeout: 15000 }).catch(() => {});
    await page.waitForTimeout(500);
    const r = await page.evaluate(() => {
      const track = document.querySelector('[data-so-subs-track]');
      const on = track.querySelector('.so-date--on');
      const t = track.getBoundingClientRect(), p = on ? on.getBoundingClientRect() : null;
      return { pills: track.querySelectorAll('.so-date').length, y: Math.round(scrollY), scrollEvents: window.__sc, scrollLeft: Math.round(track.scrollLeft), stripTop: Math.round(t.top + scrollY), selectedVisible: !!p && p.left >= t.left - 1 && p.right <= t.right + 1 };
    });
    check(`${label}, ${what}: the strip was built below the first screen`, r.pills > 1 && r.stripTop > viewport.height, JSON.stringify(r));
    check(`${label}, ${what}: the page did not scroll itself`, r.y === 0 && r.scrollEvents === 0, JSON.stringify(r));
    check(`${label}, ${what}: the selected pill is in view inside the strip`, r.selectedVisible, JSON.stringify(r));
    if (hash) check(`${label}, ${what}: the strip itself moved sideways to show it`, r.scrollLeft > 0, JSON.stringify(r));
    check(`${label}, ${what}: no script errors`, errors.length === 0, errors.join(' | '));
    await page.close();
  }
  if (real) {
    for (const path of ['/venue/zq-arena', '/city/zqtown-tx-3', '/category/zq-rock', '/artist/zq-band', '/venue/zq-arena?when=' + iso(40)]) {
      const page = await ctx.newPage();
      await page.addInitScript(() => { window.__sc = 0; window.addEventListener('scroll', () => { window.__sc++; }, { passive: true }); });
      await page.goto(base + path, { waitUntil: 'load', timeout: 90000 });
      await page.waitForTimeout(2500);
      const r = await page.evaluate(() => {
        const on = document.querySelector('.so-date--on:not(.so-date--all)');
        const track = on && on.closest('[data-so-subs-track]');
        const tr = track && track.getBoundingClientRect(), pr = on && on.getBoundingClientRect();
        return { y: Math.round(scrollY), events: window.__sc, pillInStrip: !!on && !!tr && pr.left >= tr.left - 1 && pr.right <= tr.right + 1 };
      });
      check(`${label} ${path}: the page does not scroll itself`, r.y === 0 && r.events === 0, JSON.stringify(r));
      if (path.includes('when=')) check(`${label} ${path}: the picked day is in view inside the strip`, r.pillInStrip, JSON.stringify(r));
      await page.close();
    }
  }
  await ctx.close();
}
await browser.close();
if (fail) { console.log(`${fail} check(s) failed`); process.exit(1); }
console.log('ok: no page scrolls itself on load');
