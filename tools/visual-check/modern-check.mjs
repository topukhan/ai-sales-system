import { chromium } from 'playwright-core';
const exe = process.env.HOME + '/.cache/ms-playwright/chromium_headless_shell-1259/chrome-headless-shell-linux64/chrome-headless-shell';
const base = 'http://127.0.0.1:8899';
const tabs = ['overview','products','inbox','orders','widgets','messenger','pricing','settings'];
const browser = await chromium.launch({ executablePath: exe });
let failed = false;
for (const [name, vp] of [['mobile',{width:390,height:844}],['desktop',{width:1280,height:800}]]) {
  const ctx = await browser.newContext({ viewport: vp });
  const page = await ctx.newPage();
  for (const p of ['login','register']) {
    await page.goto(base+'/'+p,{waitUntil:'networkidle'});
    const o = await page.evaluate(()=>document.documentElement.scrollWidth-innerWidth);
    console.log(name,p,'overflowPx=',o); if(o>0)failed=true;
    await page.screenshot({path:`/tmp/modern-${name}-${p}.png`});
  }
  await page.goto(base+'/register',{waitUntil:'networkidle'});
  const inputs = await page.$$('form input');
  const vals=['Demo Merchant','Demo Shop','demo'+Date.now()+name+'@test.local','demo-password-123','demo-password-123'];
  for(let i=0;i<inputs.length;i++) await inputs[i].fill(vals[i]||'x');
  await page.click('form button');
  await page.waitForTimeout(1800);
  console.log(name,'after register',page.url());
  for (const tab of tabs) {
    await page.evaluate(t=>{location.hash=t},tab);
    await page.waitForTimeout(600);
    const o = await page.evaluate(()=>document.documentElement.scrollWidth-innerWidth);
    console.log(name,tab,'overflowPx=',o); if(o>0)failed=true;
    await page.screenshot({path:`/tmp/modern-${name}-${tab}.png`});
  }
  if (name==='mobile') {
    // More sheet
    const btns = await page.$$('nav button, button');
    for (const b of btns) { const t=(await b.innerText().catch(()=>''))||''; if(t.trim().startsWith('More')){await b.click();break;} }
    await page.waitForTimeout(500);
    await page.screenshot({path:'/tmp/modern-mobile-more.png'});
    console.log('mobile more sheet shot');
  }
  await ctx.close();
}
await browser.close();
process.exit(failed?1:0);
