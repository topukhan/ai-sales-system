import { chromium } from 'playwright-core';
const exe = process.env.HOME + '/.cache/ms-playwright/chromium_headless_shell-1259/chrome-headless-shell-linux64/chrome-headless-shell';
const base = 'http://127.0.0.1:8899';
const browser = await chromium.launch({ executablePath: exe });
for (const [name, vp] of [['mobile', {width:390,height:844}], ['desktop', {width:1280,height:800}]]) {
  const ctx = await browser.newContext({ viewport: vp });
  const page = await ctx.newPage();
  for (const path of ['/login','/register']) {
    await page.goto(base+path, {waitUntil:'networkidle'});
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    await page.screenshot({path:`/tmp/staging-${name}-${path.slice(1)}.png`});
    console.log(name, path, 'overflowPx=', overflow);
  }
  await page.goto(base+'/register', {waitUntil:'networkidle'});
  const inputs = await page.$$('form input');
  const vals = ['Demo Merchant','Demo Shop','demo'+Date.now()+'@test.local','demo-password-123','demo-password-123'];
  for (let i=0;i<inputs.length;i++) await inputs[i].fill(vals[i]||'x');
  await page.click('button[type=submit], form button');
  await page.waitForTimeout(1500);
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  await page.screenshot({path:`/tmp/staging-${name}-dashboard.png`, fullPage:true});
  console.log(name, 'dashboard', page.url(), 'overflowPx=', overflow);
  await ctx.close();
}
await browser.close();
