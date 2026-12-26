import { chromium } from 'playwright-core';
import { createServer } from 'node:http';
import { readFileSync, existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join, extname } from 'node:path';
const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const buildDir = join(root, 'platform', 'public', 'build');
const manifest = JSON.parse(readFileSync(join(buildDir, 'manifest.json'), 'utf8'));
const js = manifest['resources/js/app.js'].file, css = manifest['resources/css/app.css'].file, jsCss = (manifest['resources/js/app.js'].css||[])[0];
const mime = { '.js':'text/javascript','.css':'text/css','.woff2':'font/woff2','.woff':'font/woff' };
const html = `<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="x"><link rel="stylesheet" href="/build/${css}"><link rel="stylesheet" href="/build/${jsCss}"></head><body><div id="app" data-page="dashboard" data-props='{"merchant":"MTA"}'></div><script type="module" src="/build/${js}"></script></body></html>`;
const server = createServer((req,res)=>{const p=decodeURIComponent(req.url.split('?')[0]);
 if(p==='/'||p==='/dashboard'){res.end(html);return;}
 const f=join(buildDir,p.replace('/build/',''));
 if(p.startsWith('/build/')&&existsSync(f)){res.setHeader('Content-Type',mime[extname(f)]||'application/octet-stream');res.end(readFileSync(f));return;}
 res.statusCode=404;res.end('nf');});
await new Promise(r=>server.listen(0,'127.0.0.1',r));
const base=`http://127.0.0.1:${server.address().port}`;
const now=Date.now(), iso=m=>new Date(now-m*60000).toISOString();
const order={id:1,status:'pending',created_at:iso(60),customer_name:'Topu',customer_phone:'01878787867',delivery_address:'Dhaka, Bangladesh',customer_confirmed_at:iso(55),items:[{id:1,name:'Tallow Moisturizer',quantity:1,unit_price:750,line_total:750}],subtotal:750,discount:0,delivery_charge:70,cod_fee:0,grand_total:820,due_amount:820,advance_paid:0,payment_method:'cod'};
const conv={id:7,channel:'messenger',status:'waiting_customer',handling_mode:'ai',unread_count:2,customer_name:'Topu',active_order:order,updated_at:iso(5),latest_message:{id:70,role:'visitor',body:'Cancel koren',created_at:iso(5)}};
const detail={...conv,messages:[
 {id:1,role:'visitor',body:'Hae tallow',created_at:iso(90)},
 {id:2,role:'assistant',body:'Order confirm hoyeche (#1). Tallow Moisturizer × 1 — 750.00. Delivery charge: 70.00. COD: 820.00',created_at:iso(89)},
 {id:3,role:'visitor',body:'I need free delivery',created_at:iso(80)},
 {id:4,role:'assistant',body:'Free delivery available na. Order rakhben naki cancel korben?',created_at:iso(79)},
 {id:5,role:'visitor',body:'Cancel koren',created_at:iso(5)},
 {id:6,role:'assistant',body:'Order #1 cancel korte chan? Nishchit hole "ha, confirm" likhun.',created_at:iso(4)}]};
const products=[{id:1,name:'Tallow Moisturizer',price:'750.00',availability_status:'in_stock',is_active:true,availability_source:'status'},
 {id:2,name:'Magnesium Oil Spray',price:'560.00',availability_status:'in_stock',is_active:true,availability_source:'status'}];
async function mock(page){await page.route('**/*',async route=>{const u=new URL(route.request().url()),p=u.pathname;
 const json=b=>route.fulfill({status:200,contentType:'application/json',body:JSON.stringify(b)});
 if(p==='/products')return json(products);
 if(p==='/inbox/conversations')return json({conversations:{data:[conv],current_page:1,last_page:1,total:1},members:[{id:1,name:'Topu'}]});
 if(p==='/inbox/conversations/7')return json(detail);
 if(p.endsWith('/read'))return json({});
 if(p==='/inbox/orders')return json({data:[order],total:1});
 if(p==='/messenger/pages')return json([{id:1,page_id:'674860299054709',is_active:true,has_token:true}]);
 if(p==='/widgets')return json([]);
 if(p==='/ai/key')return json({has_key:true});
 if(p.startsWith('/build/')||p==='/'||p==='/dashboard')return route.continue();
 return json({});});}
const exe=process.env.HOME+'/.cache/ms-playwright/chromium_headless_shell-1259/chrome-headless-shell-linux64/chrome-headless-shell';
const browser=await chromium.launch({executablePath:exe});let failed=false;
for(const [name,vp] of [['mobile',{width:390,height:844}],['desktop',{width:1280,height:800}]]){
 const ctx=await browser.newContext({viewport:vp});const page=await ctx.newPage();await mock(page);
 const shot=async(label)=>{await page.waitForTimeout(500);const o=await page.evaluate(()=>document.documentElement.scrollWidth-innerWidth);
  console.log(name,label,'overflowPx=',o);if(o>0)failed=true;await page.screenshot({path:`/tmp/compact-${name}-${label}.png`});};
 await page.goto(base+'/dashboard#overview',{waitUntil:'networkidle'});await shot('overview');
 await page.evaluate(()=>location.hash='products');await shot('products');
 const addCount=await page.evaluate(()=>[...document.querySelectorAll('button')].filter(b=>b.innerText.trim()==='Add product').length);
 console.log(name,'add buttons',addCount);if(addCount!==1)failed=true;
 await page.click('button:text-is("Add product")');await shot('product-add');
 await page.keyboard.press('Escape');
 await page.evaluate(()=>location.hash='inbox');await shot('inbox-list');
 await page.click('button:has-text("Topu")');await shot('inbox-thread');
 if(name==='mobile'){await page.locator('button:text-is("Order #1")').click();await shot('inbox-order-sheet');await page.keyboard.press('Escape');}
 await page.evaluate(()=>location.hash='orders');await shot('orders');
 await page.click('button:has-text("Order #1"), button:has-text("#1")').catch(async()=>{await page.locator('button').filter({hasText:'#1'}).first().click();});
 await shot('order-detail');
 await ctx.close();}
await browser.close();server.close();process.exit(failed?1:0);
