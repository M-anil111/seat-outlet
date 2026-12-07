// Browser check (local, needs the fixture pages: php tools/seed-critical-fixtures.php, then run the site): a venue, city, category and artist page
// does not scroll itself on load, and a picked day that sits past the date strip is brought into view inside the strip without moving the page.
// Run: node tools/test-no-autoscroll.mjs http://127.0.0.1:8170
import { createRequire } from 'node:module';
const require = createRequire(import.meta.url);
const { chromium } = require('playwright');
const base = (process.argv[2] || 'http://127.0.0.1:8170').replace(/\/$/, '');
let fail = 0;
const check = (name, ok, detail = '') => { if (!ok) { console.log(`FAIL ${name}${detail ? ': ' + detail : ''}`); fail++; } else console.log(`ok   ${name}`); };
const browser = await chromium.launch();
const pick = new Date(Date.now() + 40 * 86400000); const pickIso = pick.getFullYear() + '-' + String(pick.getMonth() + 1).padStart(2, '0') + '-' + String(pick.getDate()).padStart(2, '0');
for (const [label, viewport, mobile] of [['phone', { width: 412, height: 823 }, true], ['desktop', { width: 1280, height: 900 }, false]]) {
  const ctx = await browser.newContext({ viewport, isMobile: mobile });
  for (const path of ['/venue/zq-arena', '/city/zqtown-tx-3', '/category/zq-rock', '/artist/zq-band', '/venue/zq-arena?when=' + pickIso]) {
    const page = await ctx.newPage();
    await page.addInitScript(() => { window.__sc = 0; window.addEventListener('scroll', () => { window.__sc++; }, { passive: true }); });
    await page.goto(base + path, { waitUntil: 'load', timeout: 90000 });
    await page.waitForTimeout(2500);
    const r = await page.evaluate(() => {
      const on = document.querySelector('.so-date--on:not(.so-date--all)');
      const track = on && on.closest('[data-so-subs-track]');
      const tr = track && track.getBoundingClientRect(), pr = on && on.getBoundingClientRect();
      return { y: Math.round(scrollY), events: window.__sc, pillInStrip: !on || !tr || (pr.left >= tr.left - 1 && pr.right <= tr.right + 1) };
    });
    check(`${label} ${path}: the page does not scroll itself`, r.y === 0 && r.events === 0, JSON.stringify(r));
    if (path.includes('when=')) check(`${label} ${path}: the picked day is in view inside the strip`, r.pillInStrip, JSON.stringify(r));
    await page.close();
  }
  await ctx.close();
}
await browser.close();
if (fail) { console.log(`${fail} check(s) failed`); process.exit(1); }
console.log('ok: no page scrolls itself on load');
