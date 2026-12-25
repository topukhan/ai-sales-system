import { chromium } from 'playwright-core';
const exe = process.env.HOME + '/.cache/ms-playwright/chromium_headless_shell-1259/chrome-headless-shell-linux64/chrome-headless-shell';
const browser = await chromium.launch({ executablePath: exe });
for (const [name, vp] of [['mobile',{width:390,height:844}],['desktop',{width:1280,height:800}]]) {
 const ctx = await browser.newContext({ viewport: vp });
 const page = await ctx.newPage();
 for (const path of ['/privacy','/terms','/data-deletion']) {
  const res = await page.goto('http://127.0.0.1:8899'+path, {waitUntil:'networkidle'});
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  await page.screenshot({path:`/tmp/legal-${name}-${path.slice(1)}.png`});
  console.log(name, path, res.status(), 'overflowPx=', overflow);
 }
 await ctx.close();
}
await browser.close();
