// Inbox visual check: real built dashboard assets + mocked inbox API.
// Prereq: (cd platform && npm run build). Screenshots land in /tmp/inbox-*.png.
// Fails on horizontal overflow or missing key UI (search, handling toggle,
// inline order cards, linked-orders panel, mobile order bar + detail sheet,
// timeline, pending confirm/cancel, active_order fallback) at 390/1280px.
import { chromium } from 'playwright-core';
import { createServer } from 'node:http';
import { readFileSync, existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join, extname } from 'node:path';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const buildDir = join(root, 'platform', 'public', 'build');
const manifest = JSON.parse(readFileSync(join(buildDir, 'manifest.json'), 'utf8'));
const js = manifest['resources/js/app.js'].file;
const css = manifest['resources/css/app.css'].file;
const mime = { '.js': 'text/javascript', '.css': 'text/css', '.woff2': 'font/woff2', '.woff': 'font/woff' };
const html = `<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="visual-check"><title>Inbox check</title>
<link rel="stylesheet" href="/build/${css}"></head>
<body><div id="app" data-page="dashboard" data-props='{"merchant":"Demo Shop"}'></div>
<script type="module" src="/build/${js}"></script></body></html>`;
const server = createServer((req, res) => {
  const path = decodeURIComponent(req.url.split('?')[0]);
  if (path === '/' || path === '/dashboard') { res.end(html); return; }
  const file = join(buildDir, path.replace('/build/', ''));
  if (path.startsWith('/build/') && existsSync(file)) {
    res.setHeader('Content-Type', mime[extname(file)] || 'application/octet-stream');
    res.end(readFileSync(file)); return;
  }
  res.statusCode = 404; res.end('not found');
});
await new Promise((r) => server.listen(0, '127.0.0.1', r));
const base = `http://127.0.0.1:${server.address().port}`;

const now = Date.now();
const iso = (minsAgo) => new Date(now - minsAgo * 60000).toISOString();
const order = {
  id: 42, status: 'pending', customer_name: 'Fatema Begum', customer_phone: '01712345678',
  delivery_address: 'House 12, Road 5, Mirpur 10, Dhaka 1216 — near the metro station gate',
  items: [
    { id: 1, name: 'Premium Cotton Panjabi (Navy, XL)', quantity: 2, line_total: 2500 },
    { id: 2, name: 'Leather Wallet', quantity: 1, line_total: 850 },
  ],
  subtotal: 3350, delivery_charge: 80, cod_fee: 30, discount: 150,
  grand_total: 3310, due_amount: 3310, payment_method: 'cod',
  created_at: iso(20), customer_confirmed_at: iso(10),
  timeline: [
    { event: 'created', body: 'Order #42 created from this conversation', created_at: iso(20) },
    { event: 'customer_confirmed', body: 'Customer confirmed order #42', created_at: iso(10) },
  ],
};
const order41 = {
  id: 41, status: 'confirmed', customer_name: 'Fatema Begum', customer_phone: '01712345678',
  items: [{ id: 3, name: 'Cotton T-Shirt (Black, L)', quantity: 1, unit_price: 650, line_total: 650 }],
  subtotal: 650, delivery_charge: 80, grand_total: 730, due_amount: 730, payment_method: 'cod',
  created_at: iso(60 * 30), customer_confirmed_at: iso(60 * 29),
  timeline: [
    { event: 'created', body: 'Order #41 created from this conversation', created_at: iso(60 * 30) },
    { event: 'confirmed', body: 'Order #41 confirmed', created_at: iso(60 * 28) },
  ],
};
const order40 = {
  id: 40, status: 'cancelled', customer_name: 'Fatema Begum',
  items: [{ id: 4, name: 'Leather Belt', quantity: 1, unit_price: 450, line_total: 450 }],
  grand_total: 530, created_at: iso(60 * 50),
  timeline: [
    { event: 'created', body: 'Order #40 created from this conversation', created_at: iso(60 * 50) },
    { event: 'cancelled', body: 'Order #40 cancelled', created_at: iso(60 * 49) },
  ],
};
let order42Status = 'pending';
const conversations = [
  { id: 7, channel: 'messenger', status: 'waiting_merchant', handling_mode: 'ai', unread_count: 2,
    customer_name: 'Fatema Begum', assignee: { id: 1, name: 'Topu' }, active_order: order,
    updated_at: iso(5), latest_message: { id: 70, role: 'visitor', body: 'Apu, delivery charge shoho total koto hobe? Kalke pabo to?', created_at: iso(5) } },
  { id: 6, channel: 'website', status: 'open', handling_mode: 'human', unread_count: 0,
    customer_name: 'Rahim Uddin Chowdhury', assignee: null, active_order: null,
    updated_at: iso(65), latest_message: { id: 60, role: 'merchant', body: 'Ji vai, size chart pathiye dilam.', created_at: iso(65) } },
  { id: 5, channel: 'messenger', status: 'waiting_customer', handling_mode: 'ai', unread_count: 0,
    customer_name: 'Nusrat Jahan', assignee: { id: 2, name: 'Shamim' },
    active_order: { id: 41, status: 'confirmed', grand_total: 1200 },
    updated_at: iso(60 * 26), latest_message: { id: 50, role: 'assistant', body: 'Your order is confirmed. We will call before delivery.', created_at: iso(60 * 26) } },
  { id: 4, channel: 'website', status: 'closed', handling_mode: 'ai', unread_count: 0,
    customer_name: null, assignee: null, active_order: null,
    updated_at: iso(60 * 72), latest_message: { id: 40, role: 'system', body: 'Conversation closed', created_at: iso(60 * 72) } },
];
const detail = () => ({
  ...conversations[0], assigned_user_id: 1,
  active_order: { ...order, status: order42Status },
  linked_orders: [order41, { ...order, status: order42Status }, order40],
  messages: [
    { id: 61, role: 'visitor', body: 'Assalamu alaikum, panjabi ta ki XL size e ache?', created_at: iso(40) },
    { id: 62, role: 'assistant', body: 'Wa alaikum assalam! Ji, Premium Cotton Panjabi Navy XL size e ache, dam ৳1,250. Order korte chaile nam, phone ar address din.', created_at: iso(39) },
    { id: 58, role: 'system', body: 'Order #40 cancelled', created_at: iso(60 * 49),
      metadata: { event: 'cancelled', order_id: 40 }, order: order40 },
    { id: 59, role: 'system', body: 'Order #41 confirmed', created_at: iso(60 * 28),
      metadata: { event: 'confirmed', order_id: 41 }, order: order41 },
    { id: 63, role: 'system', body: 'Order #42 created from this conversation', created_at: iso(20),
      metadata: { event: 'created', order_id: 42 }, order: { ...order, status: order42Status } },
    { id: 64, role: 'visitor', body: 'Fatema Begum, 01712345678, House 12 Road 5 Mirpur 10 Dhaka', created_at: iso(18) },
    { id: 65, role: 'merchant', body: 'Dhonnobad apu, order ta confirm kore dilam. Delivery kalke hobe in sha Allah.', created_at: iso(15), delivery_status: 'sent' },
    { id: 70, role: 'visitor', body: 'Apu, delivery charge shoho total koto hobe? Kalke pabo to?', created_at: iso(5) },
  ],
});
// Fallback shape: no linked_orders, no message metadata/order — only
// active_order + an "Order #id" system body (pre-metadata API).
const fallbackDetail = {
  ...conversations[1], assigned_user_id: null,
  active_order: { id: 43, status: 'pending', customer_name: 'Rahim Uddin Chowdhury',
    items: [{ id: 5, name: 'Denim Shirt (Blue, M)', quantity: 1, line_total: 1100 }],
    grand_total: 1180, due_amount: 1180, payment_method: 'cod', created_at: iso(30),
    customer_confirmed_at: iso(28) },
  messages: [
    { id: 80, role: 'visitor', body: 'Denim shirt ta order korte chai', created_at: iso(35) },
    { id: 81, role: 'system', body: 'Order #43 created from this conversation', created_at: iso(30) },
  ],
};
let handling = 'ai';

async function mockApi(page) {
  await page.route('**/*', async (route) => {
    const url = new URL(route.request().url());
    const path = url.pathname;
    const json = (body, status = 200) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) });
    if (path === '/inbox/conversations' && route.request().method() === 'GET') {
      let rows = conversations.map((c) => (c.id === 7 ? { ...c, handling_mode: handling } : c));
      const status = url.searchParams.get('status');
      const channel = url.searchParams.get('channel');
      const q = (url.searchParams.get('q') || '').toLowerCase();
      if (status) rows = rows.filter((c) => c.status === status);
      if (channel) rows = rows.filter((c) => c.channel === channel);
      if (q) rows = rows.filter((c) => JSON.stringify(c).toLowerCase().includes(q));
      return json({ conversations: { data: rows, current_page: 1, last_page: 1, total: rows.length },
        members: [{ id: 1, name: 'Topu' }, { id: 2, name: 'Shamim' }] });
    }
    if (path === '/inbox/conversations/7' && route.request().method() === 'GET') {
      return json({ ...detail(), handling_mode: handling });
    }
    if (path === '/inbox/conversations/6' && route.request().method() === 'GET') {
      return json(fallbackDetail);
    }
    if (path === '/inbox/orders/42/status' && route.request().method() === 'PATCH') {
      order42Status = JSON.parse(route.request().postData() || '{}').status || order42Status;
      return json({ order: { ...order, status: order42Status } });
    }
    if (path === '/inbox/conversations/7/handling') {
      handling = JSON.parse(route.request().postData() || '{}').handling_mode || handling;
      return json({ id: 7, handling_mode: handling });
    }
    if (path.endsWith('/read')) return json({ id: 7, unread_count: 0 });
    if (path.endsWith('/reply')) {
      const body = JSON.parse(route.request().postData() || '{}').body || '';
      return json({ message: { id: 99, role: 'merchant', body, created_at: new Date().toISOString() }, status: 'waiting_customer' }, 201);
    }
    if (path.endsWith('/status')) return json({ id: 7, status: JSON.parse(route.request().postData() || '{}').status });
    if (path.endsWith('/assign')) return json({ id: 7, assigned_user_id: 1, assignee: { id: 1, name: 'Topu' } });
    if (path === '/products') return json([]);
    if (path === '/inbox/orders') return json({ data: [], total: 0 });
    if (path === '/messenger/pages' || path === '/widgets') return json([]);
    if (path === '/ai/key') return json({ has_key: false });
    if (path.startsWith('/build/') || path === '/' || path === '/dashboard') return route.continue();
    return json({});
  });
}

const exe = process.env.HOME + '/.cache/ms-playwright/chromium_headless_shell-1259/chrome-headless-shell-linux64/chrome-headless-shell';
const browser = await chromium.launch({ executablePath: exe });
let failed = false;
const check = async (page, name) => {
  const o = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
  console.log(name, 'overflowPx=', o);
  if (o > 0) failed = true;
  await page.screenshot({ path: `/tmp/inbox-${name}.png` });
};
const expectText = async (page, name, text) => {
  const found = await page.evaluate((t) => document.body.innerText.toLowerCase().includes(t.toLowerCase()), text);
  console.log(name, JSON.stringify(text), found ? 'ok' : 'MISSING');
  if (!found) failed = true;
};

for (const [name, vp] of [['mobile', { width: 390, height: 844 }], ['desktop', { width: 1280, height: 800 }]]) {
  handling = 'ai';
  order42Status = 'pending';
  const ctx = await browser.newContext({ viewport: vp });
  const page = await ctx.newPage();
  await mockApi(page);
  await page.goto(base + '/dashboard#inbox', { waitUntil: 'networkidle' });
  await page.waitForTimeout(700);
  await check(page, `${name}-list`);
  await expectText(page, name, 'Fatema Begum');
  await expectText(page, name, 'Order #42');

  // Search narrows the list (q param through the mock).
  await page.fill('#inbox-search', 'Nusrat');
  await page.waitForTimeout(600);
  await expectText(page, name, 'Nusrat Jahan');
  const fatemaGone = await page.evaluate(() => !document.body.innerText.includes('Fatema Begum'));
  console.log(name, 'search filters list', fatemaGone ? 'ok' : 'FAILED');
  if (!fatemaGone) failed = true;
  await page.fill('#inbox-search', '');
  await page.waitForTimeout(600);

  // Open the thread.
  await page.click('button:has-text("Fatema Begum")');
  await page.waitForTimeout(700);
  await check(page, `${name}-thread`);
  await expectText(page, name, 'AI assistant');
  await expectText(page, name, 'Order #42 created from this conversation');
  await expectText(page, name, 'Human'); // AI/Human handling toggle
  // Inline order cards: pending / confirmed / cancelled events.
  await expectText(page, name, 'Order placed · #42');
  await expectText(page, name, 'Order confirmed · #41');
  await expectText(page, name, 'Order cancelled · #40');

  if (name === 'mobile') {
    // Sticky order bar above the composer, then the detail bottom sheet.
    await expectText(page, name, '+2 more');
    await page.click('button[aria-label^="Order #42, pending"]:visible');
    await page.waitForTimeout(500);
    await check(page, 'mobile-order-detail');
    await expectText(page, name, 'Grand total');
    await expectText(page, name, 'Due (COD)');
    await expectText(page, name, 'Timeline');
    await expectText(page, name, 'Customer confirmed order #42');
    await expectText(page, name, '01712345678');
    // Pending action: confirm through the order status endpoint.
    await page.click('button:text-is("Confirm order"):visible');
    await page.waitForTimeout(600);
    await check(page, 'mobile-order-confirmed');
    await expectText(page, name, 'Order #42 confirmed.');
    await page.keyboard.press('Escape');
    await page.waitForTimeout(300);
    // Customer + linked orders sheet via the top chip.
    await page.click('button:text-is("3 orders")');
    await page.waitForTimeout(500);
    await check(page, 'mobile-sheet');
    await expectText(page, name, 'Linked orders');
    await expectText(page, name, '#40');
    await expectText(page, name, '#41');
    await page.keyboard.press('Escape');
    await page.waitForTimeout(300);
  } else {
    // Right panel: all linked orders as cards.
    await expectText(page, name, 'Linked orders');
    await expectText(page, name, '#40');
    await expectText(page, name, '#41');
    await page.click('button[aria-label^="Order #42, pending"]:visible');
    await page.waitForTimeout(500);
    await check(page, 'desktop-order-detail');
    await expectText(page, name, 'Grand total');
    await expectText(page, name, 'Due (COD)');
    await expectText(page, name, 'Timeline');
    await expectText(page, name, 'Customer confirmed order #42');
    // Cancel is two-step; backing out keeps the order pending.
    await page.click('button:text-is("Cancel order"):visible');
    await page.waitForTimeout(300);
    await expectText(page, name, 'Cancel order #42?');
    await page.click('button:text-is("Keep order"):visible');
    await page.waitForTimeout(300);
    await page.keyboard.press('Escape');
    await page.waitForTimeout(300);
    // Fallback API shape: active_order only, no linked_orders/metadata.
    await page.click('button:has-text("Rahim Uddin Chowdhury")');
    await page.waitForTimeout(600);
    await check(page, 'desktop-fallback');
    await expectText(page, name, 'Order placed · #43');
    await expectText(page, name, 'Linked orders');
    await expectText(page, name, '#43');
    await page.click('button:has-text("Fatema Begum")');
    await page.waitForTimeout(600);
  }

  // Take over as human.
  await page.click('button[aria-label="Human handling"]:visible');
  await page.waitForTimeout(600);
  await check(page, `${name}-human`);
  await expectText(page, name, 'AI replies paused');
  await ctx.close();
}
await browser.close();
server.close();
console.log(failed ? 'INBOX CHECK FAILED' : 'INBOX CHECK PASSED');
process.exit(failed ? 1 : 0);
