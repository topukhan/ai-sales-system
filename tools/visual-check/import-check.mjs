import { chromium } from 'playwright-core';
import { createServer } from 'node:http';
import { readFileSync, existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join, extname } from 'node:path';
const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const buildDir = join(root, 'platform', 'public', 'build');
const manifest = JSON.parse(readFileSync(join(buildDir, 'manifest.json'), 'utf8'));
const js = manifest['resources/js/app.js'].file, css = manifest['resources/css/app.css'].file;
const jsCss = (manifest['resources/js/app.js'].css || [])[0];
const mime = { '.js':'text/javascript','.css':'text/css','.woff2':'font/woff2','.woff':'font/woff' };
const html = `<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="x"><link rel="stylesheet" href="/build/${css}"><link rel="stylesheet" href="/build/${jsCss}"></head><body><div id="app" data-page="dashboard" data-props='{"merchant":"MTA"}'></div><script type="module" src="/build/${js}"></script></body></html>`;
const server = createServer((req,res)=>{const p=decodeURIComponent(req.url.split('?')[0]);
 if(p==='/'||p==='/dashboard'){res.end(html);return;}
 const f=join(buildDir,p.replace('/build/',''));
 if(p.startsWith('/build/')&&existsSync(f)){res.setHeader('Content-Type',mime[extname(f)]||'application/octet-stream');res.end(readFileSync(f));return;}
 res.statusCode=404;res.end('nf');});
await new Promise(r=>server.listen(0,'127.0.0.1',r));
const base=`http://127.0.0.1:${server.address().port}`;
const products=[{id:1,name:'Tallow Moisturizer',price:'750.00',description:'Moisturizing balm for dry skin',availability_status:'in_stock',is_active:true,availability_source:'status'},
 {id:2,name:'Magnesium Oil Spray',price:'560.00',description:'Spray for muscle relaxation',availability_status:'low_stock',is_active:true,availability_source:'count',stock_count:3}];
async function mock(page){await page.route('**/*',async route=>{const u=new URL(route.request().url()),p=u.pathname;
 const json=b=>route.fulfill({status:200,contentType:'application/json',body:JSON.stringify(b)});
 if(p==='/products')return json(products);
 if(p==='/products/import')return json({imported:1,errors:[{row:3,message:'Availability must be in_stock, low_stock, or out_of_stock (or leave it blank).',values:{name:'Bad Soap',price:'100',availability:'available'}}]});
 if(p==='/inbox/conversations')return json({conversations:{data:[],current_page:1,last_page:1,total:0},members:[]});
 if(p==='/inbox/orders')return json({data:[],total:0});
 if(p==='/messenger/pages'||p==='/widgets')return json([]);
 if(p==='/ai/key')return json({has_key:true});
 if(p.startsWith('/build/')||p==='/'||p==='/dashboard')return route.continue();
 return json({});});}
const exe=process.env.HOME+'/.cache/ms-playwright/chromium_headless_shell-1259/chrome-headless-shell-linux64/chrome-headless-shell';
const browser=await chromium.launch({executablePath:exe});let failed=false;
for(const [name,vp] of [['mobile',{width:390,height:844}],['desktop',{width:1280,height:800}]]){
 const ctx=await browser.newContext({viewport:vp,acceptDownloads:true});const page=await ctx.newPage();await mock(page);
 const shot=async label=>{await page.waitForTimeout(400);
  const o=await page.evaluate(()=>document.documentElement.scrollWidth-innerWidth);
  console.log(name,label,'overflowPx=',o);if(o>0)failed=true;
  await page.screenshot({path:`/tmp/import-${name}-${label}.png`});};
 await page.goto(base+'/dashboard#products',{waitUntil:'networkidle'});
 await page.click('button:text-is("Import CSV")');await shot('sheet');
 const template=await page.getAttribute('#import-template-download','href');
 console.log(name,'template href',template);if(template!=='/products/import-template')failed=true;
 await page.setInputFiles('#catalog-import',{name:'products.csv',mimeType:'text/csv',
  buffer:Buffer.from('name,price,description,availability,stock_count\nSoap,120,Gentle soap,in_stock,\nBad Soap,100,,available,\n')});
 await page.click('button:text-is("Import Products")');
 await page.waitForSelector('text=Rows to Fix');await shot('errors');
 const downloadPromise=page.waitForEvent('download');
 await page.click('button:text-is("Download Error Report")');
 const download=await downloadPromise;
 console.log(name,'error report',download.suggestedFilename());
 if(download.suggestedFilename()!=='product-import-errors.csv')failed=true;
 await ctx.close();}
await browser.close();server.close();process.exit(failed?1:0);
