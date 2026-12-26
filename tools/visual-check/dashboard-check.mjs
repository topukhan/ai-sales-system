import { chromium } from 'playwright-core';
// Dashboard visual check against a local server (BASE env, default php artisan serve).
// Screenshots every tab at mobile 390 + desktop, fails on horizontal overflow.
const exe = process.env.HOME + '/.cache/ms-playwright/chromium_headless_shell-1259/chrome-headless-shell-linux64/chrome-headless-shell';
const base = process.env.BASE || 'http://127.0.0.1:8899';
const tabs = ['overview', 'products', 'inbox', 'orders', 'widgets', 'messenger', 'pricing', 'settings'];
const browser = await chromium.launch({ executablePath: exe });
let failed = false;
for (const [name, vp] of [['mobile', { width: 390, height: 844 }], ['desktop', { width: 1280, height: 800 }]]) {
  const ctx = await browser.newContext({ viewport: vp });
  const page = await ctx.newPage();
  await page.goto(base + '/#overview', { waitUntil: 'networkidle' });
  for (const tab of tabs) {
    await page.evaluate((t) => { location.hash = t; }, tab);
    await page.waitForTimeout(450);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    console.log(name, tab, 'overflowPx=', overflow);
    if (overflow > 0) failed = true;
    await page.screenshot({ path: `/tmp/dash-${name}-${tab}.png` });
  }
  await ctx.close();
}
await browser.close();
process.exit(failed ? 1 : 0);
