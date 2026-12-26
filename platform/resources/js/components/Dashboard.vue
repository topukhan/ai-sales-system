<script setup>
import { computed, nextTick, onMounted, onUnmounted, reactive, ref } from 'vue';
import Inbox from './Inbox.vue';
import Orders from './Orders.vue';
import Widgets from './Widgets.vue';
import Pricing from './Pricing.vue';
import Messenger from './Messenger.vue';
const props = defineProps({ merchant: String });
const products = ref([]); const loading = ref(true); const saving = ref(false);
const rowSaving = ref(null);
const error = ref(''); const notice = ref('');
const search = ref(''); const importing = ref(false); const importErrors = ref([]);
const importOpen = ref(false); const importFile = ref(null); const importResult = ref(null); const importSheetError = ref('');
const csrf = document.querySelector('meta[name=csrf-token]').content;
const headers = { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf };
async function load() {
  loading.value = true;
  try {
    const qs = search.value.trim() ? '?q=' + encodeURIComponent(search.value.trim()) : '';
    const res = await fetch('/products' + qs, { headers: { Accept: 'application/json' } });
    if (!res.ok) throw new Error();
    products.value = await res.json();
  } catch { error.value = 'Could not load products.'; }
  loading.value = false;
}
// One sheet for add + edit; the list stays first and uncluttered.
const sheetOpen = ref(false);
const sheetError = ref('');
const deleting = ref(false);
const sheet = reactive({ id: null, name: '', price: '', description: '', availability_status: 'in_stock',
  is_active: true, availability_source: null, stock_count: null });
const isEditing = computed(() => sheet.id !== null);
function resetSheet() {
  Object.assign(sheet, { id: null, name: '', price: '', description: '', availability_status: 'in_stock',
    is_active: true, availability_source: null, stock_count: null });
  sheetError.value = '';
}
async function showSheet() {
  sheetOpen.value = true;
  document.body.style.overflow = 'hidden';
  await nextTick();
  document.getElementById('sheet-name')?.focus();
}
function openAdd() { resetSheet(); error.value = ''; notice.value = ''; showSheet(); }
function openEdit(p) {
  resetSheet();
  Object.assign(sheet, { id: p.id, name: p.name, price: p.price, description: p.description || '',
    availability_status: p.availability_status, is_active: !!p.is_active,
    availability_source: p.availability_source ?? null, stock_count: p.stock_count ?? null });
  error.value = ''; notice.value = ''; showSheet();
}
function closeSheet() {
  if (saving.value || deleting.value) return;
  sheetOpen.value = false;
  document.body.style.overflow = '';
  resetSheet();
}
async function submitSheet() {
  sheetError.value = '';
  const name = sheet.name.trim();
  const price = Number(sheet.price);
  if (!name) { sheetError.value = 'Enter a product name.';
    document.getElementById('sheet-name')?.focus(); return; }
  if (sheet.price === '' || !Number.isFinite(price) || price < 0) {
    sheetError.value = 'Enter a valid price (0 or more).';
    document.getElementById('sheet-price')?.focus(); return; }
  saving.value = true;
  const body = { name, price, description: sheet.description.trim() || null };
  // Count-synced availability is read-only: never send it back.
  if (sheet.availability_source !== 'count') body.availability_status = sheet.availability_status;
  if (isEditing.value) body.is_active = sheet.is_active;
  const res = await fetch(isEditing.value ? '/products/' + sheet.id : '/products',
    { method: isEditing.value ? 'PUT' : 'POST', headers, body: JSON.stringify(body) });
  saving.value = false;
  if (!res.ok) { sheetError.value = 'Could not save. Check name and price, then try again.'; return; }
  const wasEditing = isEditing.value;
  sheetOpen.value = false; document.body.style.overflow = ''; resetSheet();
  notice.value = wasEditing ? 'Product updated.' : 'Product added.';
  load();
}
async function deleteFromSheet() {
  if (!isEditing.value || !confirm('Delete ' + sheet.name + '?')) return;
  sheetError.value = ''; deleting.value = true;
  const res = await fetch('/products/' + sheet.id, { method: 'DELETE',
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf } });
  deleting.value = false;
  if (!res.ok) { const d = await res.json().catch(() => ({}));
    sheetError.value = d.message || 'Could not delete product.'; return; }
  sheetOpen.value = false; document.body.style.overflow = ''; resetSheet();
  notice.value = 'Product deleted.'; load();
}
async function setActive(p, event) {
  error.value = ''; notice.value = ''; rowSaving.value = p.id;
  const res = await fetch('/products/' + p.id, { method: 'PUT', headers,
    body: JSON.stringify({ name: p.name, price: p.price, is_active: event.target.checked }) });
  rowSaving.value = null;
  if (!res.ok) { error.value = 'Could not update. Try again.'; load(); return; }
  notice.value = p.name + (event.target.checked ? ' is now active.' : ' is now inactive.');
  load();
}
async function openImport() {
  importOpen.value = true; importFile.value = null; importResult.value = null;
  importErrors.value = []; importSheetError.value = ''; error.value = ''; notice.value = '';
  document.body.style.overflow = 'hidden';
  await nextTick(); document.getElementById('import-template-download')?.focus();
}
function closeImport() {
  if (importing.value) return;
  importOpen.value = false; document.body.style.overflow = '';
  importFile.value = null; importResult.value = null; importErrors.value = []; importSheetError.value = '';
}
function chooseImportFile(event) {
  importFile.value = event.target.files[0] || null;
  importResult.value = null; importErrors.value = []; importSheetError.value = '';
}
function csvCell(value) {
  let text = String(value ?? '');
  if (/^[=+\-@]/.test(text)) text = "'" + text;
  return '"' + text.replaceAll('"', '""') + '"';
}
function downloadImportErrors() {
  const columns = ['row', 'error', 'name', 'price', 'description', 'availability', 'stock_count'];
  const lines = [columns.join(',')];
  for (const e of importErrors.value) {
    lines.push([e.row, e.message, e.values?.name, e.values?.price,
      e.values?.description, e.values?.availability, e.values?.stock_count].map(csvCell).join(','));
  }
  const url = URL.createObjectURL(new Blob([lines.join('\n')], { type: 'text/csv;charset=utf-8' }));
  const a = document.createElement('a');
  a.href = url; a.download = 'product-import-errors.csv'; a.click();
  URL.revokeObjectURL(url);
}
async function importCsv() {
  if (!importFile.value || importing.value) return;
  importSheetError.value = ''; importResult.value = null; importErrors.value = []; importing.value = true;
  const body = new FormData(); body.append('file', importFile.value);
  try {
    const res = await fetch('/products/import', { method: 'POST',
      headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      importSheetError.value = data.message || 'Import failed. Download the template, keep its first row, and try again.';
      await nextTick(); document.getElementById('import-feedback')?.scrollIntoView({ block: 'nearest' });
      return;
    }
    importErrors.value = data.errors || [];
    importResult.value = { imported: data.imported, rejected: importErrors.value.length };
    notice.value = 'Imported ' + data.imported + ' product(s)' +
      (importErrors.value.length ? ', ' + importErrors.value.length + ' row(s) rejected.' : '.');
    importFile.value = null;
    const input = document.getElementById('catalog-import'); if (input) input.value = '';
    load();
    await nextTick(); document.getElementById('import-feedback')?.scrollIntoView({ block: 'nearest' });
  } catch {
    importSheetError.value = 'Import failed. Check your connection and try again.';
    await nextTick(); document.getElementById('import-feedback')?.scrollIntoView({ block: 'nearest' });
  } finally { importing.value = false; }
}
async function logout() { await fetch('/logout', { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf } }); location.href = '/login'; }

// --- Shell navigation: one section at a time, deep-linked by hash. ---
const tabs = [
  { id: 'overview', label: 'Overview', group: 'Main' },
  { id: 'products', label: 'Products', group: 'Main' },
  { id: 'inbox', label: 'Inbox', group: 'Main' },
  { id: 'orders', label: 'Orders', group: 'Main' },
  { id: 'widgets', label: 'Widgets', group: 'Channels' },
  { id: 'messenger', label: 'Messenger', group: 'Channels' },
  { id: 'pricing', label: 'Pricing', group: 'Manage' },
  { id: 'settings', label: 'Settings', group: 'Manage' },
];
// Inline stroke icons (24px grid, currentColor). Static markup only.
const icons = {
  overview: '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
  products: '<path d="M21 8.2v7.6a2 2 0 0 1-1 1.73l-7 4a2 2 0 0 1-2 0l-7-4A2 2 0 0 1 3 15.8V8.2a2 2 0 0 1 1-1.73l7-4a2 2 0 0 1 2 0l7 4a2 2 0 0 1 1 1.73Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/>',
  inbox: '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
  orders: '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/>',
  widgets: '<path d="m8 6-6 6 6 6"/><path d="m16 6 6 6-6 6"/>',
  messenger: '<path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/>',
  pricing: '<path d="M12.6 2.6A2 2 0 0 0 11.2 2H4a2 2 0 0 0-2 2v7.2a2 2 0 0 0 .6 1.4l8.7 8.7a2.4 2.4 0 0 0 3.4 0l6.6-6.6a2.4 2.4 0 0 0 0-3.4Z"/><circle cx="7.5" cy="7.5" r="1" fill="currentColor" stroke="none"/>',
  settings: '<path d="M4 21v-7"/><path d="M4 10V3"/><path d="M12 21v-9"/><path d="M12 8V3"/><path d="M20 21v-5"/><path d="M20 12V3"/><path d="M1.5 14h5"/><path d="M9.5 8h5"/><path d="M17.5 16h5"/>',
  logout: '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
  more: '<circle cx="5" cy="12" r="1.6" fill="currentColor" stroke="none"/><circle cx="12" cy="12" r="1.6" fill="currentColor" stroke="none"/><circle cx="19" cy="12" r="1.6" fill="currentColor" stroke="none"/>',
  check: '<path d="M20 6 9 17l-5-5"/>',
  plus: '<path d="M12 5v14"/><path d="M5 12h14"/>',
  key: '<circle cx="7.5" cy="15.5" r="4.5"/><path d="m11 12 9.5-9.5"/><path d="m15.5 7.5 3 3"/>',
  store: '<path d="m2 7 1.6-4h16.8L22 7"/><path d="M2 7h20v2.5a3 3 0 0 1-6 0 3 3 0 0 1-6 0 3 3 0 0 1-6 0A3 3 0 0 1 2 9.5Z"/><path d="M4 12.5V21h16v-8.5"/><path d="M9.5 21v-5h5v5"/>',
  scale: '<path d="M12 3v18"/><path d="M5 21h14"/><path d="M12 6 5 6l-2.5 6a3.6 3.6 0 0 0 5 0Z"/><path d="m12 6 7 0 2.5 6a3.6 3.6 0 0 1-5 0Z"/>',
  x: '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
  pencil: '<path d="M17 3a2.8 2.8 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/>',
  upload: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m17 8-5-5-5 5"/><path d="M12 3v12"/>',
};
const active = ref('overview');
const moreOpen = ref(false);
const activeTab = computed(() => tabs.find(t => t.id === active.value) || tabs[0]);
const navGroups = computed(() => ['Main', 'Channels', 'Manage'].map(group => ({
  group, items: tabs.filter(t => t.group === group),
})));
const bottomTabs = computed(() => tabs.filter(t =>
  ['overview', 'products', 'inbox', 'orders'].includes(t.id)));
const moreTabs = computed(() => tabs.filter(t =>
  ['widgets', 'messenger', 'pricing', 'settings'].includes(t.id)));
const moreActive = computed(() => moreTabs.value.some(t => t.id === active.value));
const shopInitial = computed(() => (props.merchant || 'M').trim().charAt(0).toUpperCase() || 'M');
function fromHash() {
  const id = location.hash.replace('#', '');
  active.value = tabs.some(t => t.id === id) ? id : 'overview';
  moreOpen.value = false;
  if (active.value === 'overview') loadOverview();
}
function go(id) { moreOpen.value = false; location.hash = id; }
function onKeydown(event) { if (event.key === 'Escape') { moreOpen.value = false; if (importOpen.value) closeImport(); else if (sheetOpen.value) closeSheet(); } }
function availabilityBadge(p) {
  return { in_stock: 'badge-green', low_stock: 'badge-amber', out_of_stock: 'badge-red' }[p.availability_status] || 'badge-slate';
}
function availabilityLabel(p) {
  return { in_stock: 'In stock', low_stock: 'Low stock', out_of_stock: 'Out of stock' }[p.availability_status] || p.availability_status;
}
const overview = reactive({ loading: true, products: null, conversations: null,
  unread: 0, orders: null, pendingOrders: 0, pages: [], widgets: [], aiKey: null });
async function getJson(path) {
  const res = await fetch(path, { headers: { Accept: 'application/json' } });
  if (!res.ok) throw new Error(path);
  return res.json();
}
async function loadOverview() {
  overview.loading = true;
  const [products, conv, orders, pages, widgets, aiKey] = await Promise.allSettled([
    getJson('/products'), getJson('/inbox/conversations'), getJson('/inbox/orders'),
    getJson('/messenger/pages'), getJson('/widgets'), getJson('/ai/key')]);
  if (products.status === 'fulfilled') overview.products = products.value.length;
  if (conv.status === 'fulfilled') {
    overview.conversations = conv.value.conversations.total;
    overview.unread = (conv.value.conversations.data || [])
      .reduce((sum, c) => sum + (c.unread_count || 0), 0);
  }
  if (orders.status === 'fulfilled') {
    overview.orders = orders.value.total;
    overview.pendingOrders = (orders.value.data || [])
      .filter(o => o.status === 'pending').length;
  }
  if (pages.status === 'fulfilled') overview.pages = pages.value;
  if (widgets.status === 'fulfilled') overview.widgets = widgets.value;
  if (aiKey.status === 'fulfilled') overview.aiKey = aiKey.value;
  overview.loading = false;
}
const messengerReady = computed(() =>
  overview.pages.some(p => p.is_active && p.has_token));
const widgetReady = computed(() => overview.widgets.some(w => w.is_active));
const setup = computed(() => [
  { done: (overview.products || 0) > 0, label: 'Add your products',
    hint: 'The AI answers only from your catalog.', tab: 'products' },
  { done: messengerReady.value, label: 'Connect Messenger',
    hint: 'Page connected with a verified token.', tab: 'messenger' },
  { done: widgetReady.value, label: 'Install the website widget',
    hint: 'Optional if you sell only on Messenger.', tab: 'widgets' },
  { done: !!(overview.aiKey && overview.aiKey.has_key), label: 'Add your Gemini key',
    hint: 'Optional: the platform key is used otherwise.', tab: 'messenger' },
]);
const setupDone = computed(() => setup.value.filter(s => s.done).length);
const setupPercent = computed(() =>
  setup.value.length ? Math.round((setupDone.value / setup.value.length) * 100) : 0);

onMounted(() => { fromHash(); load(); loadOverview();
  addEventListener('hashchange', fromHash); addEventListener('keydown', onKeydown); });
onUnmounted(() => { removeEventListener('hashchange', fromHash);
  removeEventListener('keydown', onKeydown); document.body.style.overflow = ''; });
</script>
<template>
<div class="min-h-screen lg:flex">
  <a href="#main" class="sr-only focus:not-sr-only focus:absolute focus:z-50 focus:bg-white focus:px-4 focus:py-2">Skip to content</a>

  <!-- Desktop sidebar: 248px, dark indigo-tinted -->
  <aside class="sticky top-0 hidden h-screen w-[248px] shrink-0 flex-col bg-gradient-to-b from-[#171233] via-[#1e1b4b] to-[#171233] text-indigo-100 lg:flex">
    <div class="flex items-center gap-2.5 px-4 pb-3 pt-4">
      <span aria-hidden="true" class="flex h-9 w-9 shrink-0 items-center justify-center rounded-[10px] bg-gradient-to-br from-indigo-500 to-violet-600 text-white shadow-lg shadow-indigo-950/40">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="h-5 w-5" v-html="icons.inbox"></svg>
      </span>
      <span class="min-w-0">
        <span class="block truncate text-[15px] font-bold leading-tight text-white">AI Sales System</span>
        <span class="block text-xs text-indigo-300">Merchant dashboard</span>
      </span>
    </div>
    <nav aria-label="Dashboard" class="min-h-0 flex-1 overflow-y-auto px-3 pb-3">
      <template v-for="g in navGroups" :key="g.group">
        <p class="px-3 pb-1 pt-3 text-[11px] font-bold uppercase tracking-[0.08em] text-indigo-400 first:pt-1">{{ g.group }}</p>
        <a v-for="t in g.items" :key="t.id" :href="'#' + t.id"
          :aria-current="active === t.id ? 'page' : undefined"
          class="mb-0.5 flex min-h-10 items-center gap-2.5 rounded-[10px] px-3 py-1.5 text-sm font-medium text-indigo-200 transition-colors hover:bg-white/10 hover:text-white"
          :class="active === t.id ? 'bg-indigo-600 font-semibold text-white shadow-md shadow-indigo-950/40 hover:bg-indigo-600' : ''">
          <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="h-5 w-5 shrink-0" v-html="icons[t.id]"></svg>
          <span class="min-w-0 flex-1 truncate">{{ t.label }}</span>
          <span v-if="t.id === 'inbox' && overview.unread" class="badge badge-amber tabular-nums">{{ overview.unread }}</span>
        </a>
      </template>
    </nav>
    <div class="border-t border-white/10 p-3">
      <div class="flex items-center gap-2.5 rounded-[10px] bg-white/5 px-3 py-2">
        <span aria-hidden="true" class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-indigo-500/25 text-sm font-bold text-indigo-100">{{ shopInitial }}</span>
        <span class="min-w-0 flex-1">
          <span class="block truncate text-sm font-semibold text-white">{{ merchant || 'My shop' }}</span>
          <span class="block text-xs text-indigo-300">Your shop</span>
        </span>
      </div>
      <button type="button" class="mt-0.5 flex min-h-10 w-full items-center gap-2.5 rounded-[10px] px-3 py-1.5 text-left text-sm font-medium text-indigo-200 transition-colors hover:bg-white/10 hover:text-white" @click="logout">
        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="h-5 w-5 shrink-0" v-html="icons.logout"></svg>
        Logout
      </button>
    </div>
  </aside>

  <div class="min-w-0 flex-1">
    <!-- Topbar: section + shop + unread (no fake search) -->
    <header class="sticky top-0 z-30 border-b border-slate-200/80 bg-white/85 backdrop-blur">
      <div class="mx-auto flex h-12 w-full max-w-6xl items-center gap-2.5 px-3 sm:px-5">
        <span aria-hidden="true" class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-gradient-to-br from-indigo-500 to-violet-600 text-white lg:hidden">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="h-[18px] w-[18px]" v-html="icons.inbox"></svg>
        </span>
        <div class="min-w-0 flex-1">
          <p class="truncate text-sm font-bold leading-tight text-slate-900">{{ activeTab.label }}</p>
          <p class="truncate text-[11px] leading-tight text-slate-500">{{ merchant || 'My shop' }}</p>
        </div>
        <a v-if="overview.unread" href="#inbox"
          class="badge badge-amber shrink-0 tabular-nums hover:bg-amber-200"
          :aria-label="overview.unread + ' unread messages, open inbox'">
          {{ overview.unread }}<span class="hidden sm:inline">&nbsp;unread</span>
        </a>
        <span class="hidden max-w-48 truncate text-sm font-medium text-slate-600 xl:block">{{ merchant || 'My shop' }}</span>
        <span aria-hidden="true" class="hidden h-8 w-8 shrink-0 items-center justify-center rounded-full bg-indigo-100 text-[13px] font-bold text-indigo-700 sm:flex">{{ shopInitial }}</span>
      </div>
    </header>

    <main id="main" class="mx-auto w-full max-w-6xl overflow-x-hidden px-3 pb-[calc(5rem_+_env(safe-area-inset-bottom))] pt-3 sm:px-5 lg:pb-8 lg:pt-5">
      <!-- Overview -->
      <section v-if="active === 'overview'" aria-labelledby="overview-heading">
        <h1 id="overview-heading" class="section-title">Overview</h1>
        <p class="section-sub">Your shop at a glance.</p>
        <p v-if="overview.loading" class="mt-3 text-sm text-slate-500" aria-live="polite">Loading…</p>
        <template v-else>
          <div class="mt-3 grid grid-cols-3 gap-2 sm:gap-3">
            <a href="#products" class="card block !p-3">
              <span class="flex items-center gap-1.5 text-xs font-medium text-slate-500">
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="h-4 w-4 shrink-0 text-indigo-600" v-html="icons.products"></svg>
                <span class="truncate">Products</span></span>
              <span class="mt-1 block text-[22px] font-bold leading-7 tabular-nums tracking-tight">{{ overview.products ?? '—' }}</span>
              <span class="block truncate text-xs text-slate-500">{{ overview.products ? 'In catalog' : 'Add your first' }}</span>
            </a>
            <a href="#inbox" class="card block !p-3">
              <span class="flex items-center gap-1.5 text-xs font-medium text-slate-500">
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="h-4 w-4 shrink-0 text-indigo-600" v-html="icons.inbox"></svg>
                <span class="truncate">Chats</span></span>
              <span class="mt-1 block text-[22px] font-bold leading-7 tabular-nums tracking-tight">{{ overview.conversations ?? '—' }}</span>
              <span class="block truncate text-xs" :class="overview.unread ? 'font-semibold text-amber-700' : 'text-slate-500'">
                {{ overview.unread ? overview.unread + ' unread' : 'Nothing unread' }}</span>
            </a>
            <a href="#orders" class="card block !p-3">
              <span class="flex items-center gap-1.5 text-xs font-medium text-slate-500">
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="h-4 w-4 shrink-0 text-indigo-600" v-html="icons.orders"></svg>
                <span class="truncate">Orders</span></span>
              <span class="mt-1 block text-[22px] font-bold leading-7 tabular-nums tracking-tight">{{ overview.orders ?? '—' }}</span>
              <span class="block truncate text-xs" :class="overview.pendingOrders ? 'font-semibold text-amber-700' : 'text-slate-500'">
                {{ overview.pendingOrders ? overview.pendingOrders + ' pending' : 'None pending' }}</span>
            </a>
          </div>
          <div class="mt-2 grid grid-cols-3 gap-2 sm:mt-3 sm:gap-3">
            <a href="#messenger" class="card block !p-3">
              <span class="block truncate text-xs font-medium text-slate-500">Messenger</span>
              <span class="badge mt-1.5" :class="messengerReady ? 'badge-green' : 'badge-amber'">
                {{ messengerReady ? 'Connected' : 'Not connected' }}</span>
              <span class="mt-1 hidden truncate text-xs text-slate-500 sm:block">{{ overview.pages.length }} page(s) linked</span>
            </a>
            <a href="#widgets" class="card block !p-3">
              <span class="block truncate text-xs font-medium text-slate-500">Website widget</span>
              <span class="badge mt-1.5" :class="widgetReady ? 'badge-green' : 'badge-slate'">
                {{ widgetReady ? 'Active' : 'Not installed' }}</span>
              <span class="mt-1 hidden truncate text-xs text-slate-500 sm:block">{{ overview.widgets.length }} widget(s)</span>
            </a>
            <a href="#messenger" class="card block !p-3">
              <span class="block truncate text-xs font-medium text-slate-500">AI key</span>
              <span class="badge mt-1.5" :class="overview.aiKey && overview.aiKey.has_key ? 'badge-green' : 'badge-slate'">
                {{ overview.aiKey && overview.aiKey.has_key ? 'Your key saved' : 'Platform key' }}</span>
              <span class="mt-1 hidden truncate text-xs text-slate-500 sm:block">Gemini answers customers</span>
            </a>
          </div>

          <div class="card mt-2 !p-3 sm:mt-3 sm:!p-4">
            <div class="flex items-center justify-between gap-2">
              <h2 class="text-sm font-semibold">Setup checklist</h2>
              <span class="badge badge-indigo tabular-nums">{{ setupDone }} / {{ setup.length }} · {{ setupPercent }}%</span>
            </div>
            <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-slate-100" role="progressbar"
              :aria-valuenow="setupPercent" aria-valuemin="0" aria-valuemax="100"
              :aria-label="'Setup ' + setupPercent + '% complete'">
              <div class="h-full rounded-full bg-indigo-600 transition-[width] duration-300 motion-reduce:transition-none"
                :style="{ width: setupPercent + '%' }"></div>
            </div>
            <ul class="mt-1 divide-y divide-slate-100">
              <li v-for="s in setup" :key="s.label" class="flex items-center gap-2.5 py-2">
                <span aria-hidden="true" class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full"
                  :class="s.done ? 'bg-emerald-100 text-emerald-700' : 'border-2 border-slate-200 text-transparent'">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" class="h-3 w-3" v-html="icons.check"></svg>
                </span>
                <div class="min-w-0 flex-1">
                  <p class="truncate text-sm font-medium" :class="s.done ? 'text-slate-400 line-through' : 'text-slate-800'">{{ s.label }}</p>
                  <p class="truncate text-xs text-slate-500">{{ s.hint }}</p>
                </div>
                <span v-if="s.done" class="badge badge-green shrink-0">Done</span>
                <button v-else type="button" class="btn-ghost btn-sm shrink-0" @click="go(s.tab)">Open</button>
              </li>
            </ul>
          </div>
        </template>
      </section>

      <!-- Products -->
      <section v-if="active === 'products'" aria-labelledby="products-heading">
        <div class="flex items-center justify-between gap-3">
          <div class="min-w-0">
            <h2 id="products-heading" class="section-title">Products</h2>
            <p class="section-sub">The AI answers from these prices.</p>
          </div>
          <button type="button" class="btn-primary shrink-0" @click="openAdd">
            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" class="h-4 w-4" v-html="icons.plus"></svg>
            Add product
          </button>
        </div>

        <div class="mt-3 flex items-center gap-2">
          <div class="min-w-0 flex-1">
            <label for="product-search" class="sr-only">Search products</label>
            <input id="product-search" v-model="search" name="search" type="search" autocomplete="off"
              placeholder="Search by name…" @input="load" class="input">
          </div>
          <button type="button" class="btn-ghost btn-sm shrink-0" @click="openImport">
            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" class="h-3.5 w-3.5" v-html="icons.upload"></svg>
            Import CSV
          </button>
        </div>
        <p v-if="error" role="alert" class="alert-error mt-2">{{ error }}</p>
        <p v-if="notice" aria-live="polite" class="alert-ok mt-2">{{ notice }}</p>

        <p v-if="loading" class="mt-3 text-sm text-slate-500" aria-live="polite">Loading…</p>
        <p v-else-if="!products.length" class="empty mt-3">{{ search ? 'No products match your search.' : 'No products yet. Tap Add product to create your first one.' }}</p>
        <ul v-else class="card mt-3 divide-y divide-slate-100 overflow-hidden !p-0">
          <li v-for="p in products" :key="p.id" class="flex items-center gap-2 px-3 py-2.5 sm:gap-3 sm:px-4"
            :class="p.is_active ? '' : 'bg-slate-50/70'">
            <div class="min-w-0 flex-1">
              <p class="truncate text-sm font-semibold" :class="p.is_active ? 'text-slate-800' : 'text-slate-500'">{{ p.name }}</p>
              <p v-if="p.description" class="truncate text-xs text-slate-500">{{ p.description }}</p>
              <p class="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1">
                <span class="text-sm font-bold tabular-nums text-slate-900">{{ p.price }}</span>
                <span class="badge" :class="availabilityBadge(p)">{{ availabilityLabel(p) }}</span>
                <span v-if="!p.is_active" class="badge badge-slate">Inactive</span>
                <span v-if="p.availability_source === 'count'" class="text-xs tabular-nums text-slate-500">Stock: {{ p.stock_count }}</span>
                <span v-if="rowSaving === p.id" aria-live="polite" class="text-xs text-slate-500">Saving…</span>
              </p>
            </div>
            <label :for="'active-' + p.id" class="relative inline-flex h-10 w-11 shrink-0 cursor-pointer items-center">
              <input :id="'active-' + p.id" type="checkbox" :checked="p.is_active" name="is_active"
                :disabled="rowSaving === p.id" :aria-label="'Active for ' + p.name"
                @change="setActive(p, $event)" class="peer sr-only">
              <span aria-hidden="true" class="block h-6 w-11 rounded-full bg-slate-300 transition-colors peer-checked:bg-indigo-600 peer-focus-visible:ring-2 peer-focus-visible:ring-indigo-500 peer-focus-visible:ring-offset-2 peer-disabled:opacity-50 motion-reduce:transition-none"></span>
              <span aria-hidden="true" class="pointer-events-none absolute left-0.5 top-1/2 h-5 w-5 -translate-y-1/2 rounded-full bg-white shadow transition-transform peer-checked:translate-x-5 motion-reduce:transition-none"></span>
            </label>
            <button type="button" class="icon-btn shrink-0" :aria-label="'Edit ' + p.name" @click="openEdit(p)">
              <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" class="h-[18px] w-[18px]" v-html="icons.pencil"></svg>
            </button>
          </li>
        </ul>
      </section>

      <Inbox v-if="active === 'inbox'" />
      <Orders v-if="active === 'orders'" />
      <Widgets v-if="active === 'widgets'" />
      <Messenger v-if="active === 'messenger'" />
      <Pricing v-if="active === 'pricing'" />

      <!-- Settings -->
      <section v-if="active === 'settings'" aria-labelledby="settings-heading">
        <h2 id="settings-heading" class="section-title">Settings</h2>
        <p class="section-sub">Shop and account basics.</p>
        <div class="mt-3 grid gap-3 md:grid-cols-2">
          <div class="card">
            <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600">
              <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="h-5 w-5" v-html="icons.store"></svg></span>
            <h3 class="mt-2 text-sm font-semibold text-slate-800">Shop</h3>
            <p class="label mt-3">Shop name</p>
            <p class="break-words font-medium text-slate-800">{{ merchant || 'My shop' }}</p>
          </div>
          <div class="card">
            <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600">
              <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="h-5 w-5" v-html="icons.key"></svg></span>
            <h3 class="mt-2 text-sm font-semibold text-slate-800">AI key</h3>
            <p class="mt-2"><span class="badge" :class="overview.aiKey && overview.aiKey.has_key ? 'badge-green' : 'badge-slate'">
              {{ overview.aiKey && overview.aiKey.has_key ? 'Your key saved' : 'Platform key' }}</span></p>
            <p class="mt-2 text-sm text-slate-600">
              {{ overview.aiKey && overview.aiKey.has_key
                ? 'Your Gemini key is saved (encrypted).'
                : 'No key saved: the platform key is used.' }}
            </p>
            <button type="button" class="btn-ghost btn-sm mt-3" @click="go('messenger')">Manage in Messenger</button>
          </div>
          <div class="card">
            <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600">
              <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="h-5 w-5" v-html="icons.scale"></svg></span>
            <h3 class="mt-2 text-sm font-semibold text-slate-800">Legal</h3>
            <p class="mt-2 flex flex-wrap gap-x-4 gap-y-2 text-sm">
              <a class="font-semibold text-indigo-700 underline decoration-indigo-300 underline-offset-2 hover:text-indigo-900" href="/privacy">Privacy policy</a>
              <a class="font-semibold text-indigo-700 underline decoration-indigo-300 underline-offset-2 hover:text-indigo-900" href="/terms">Terms</a>
              <a class="font-semibold text-indigo-700 underline decoration-indigo-300 underline-offset-2 hover:text-indigo-900" href="/data-deletion">Data deletion</a>
            </p>
          </div>
          <div class="card">
            <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600">
              <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="h-5 w-5" v-html="icons.settings"></svg></span>
            <h3 class="mt-2 text-sm font-semibold text-slate-800">Account</h3>
            <p class="mt-1 text-sm text-slate-600">Sign out of this merchant dashboard.</p>
            <button type="button" class="btn-ghost mt-3" @click="logout">
              <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="h-4 w-4" v-html="icons.logout"></svg>
              Logout
            </button>
          </div>
        </div>
      </section>
    </main>
  </div>

  <!-- Add / edit product sheet -->
  <div v-if="sheetOpen" class="fixed inset-0 z-50 flex items-end justify-center sm:items-center sm:p-4">
    <button type="button" aria-label="Close" class="absolute inset-0 h-full w-full cursor-default bg-slate-950/50" @click="closeSheet"></button>
    <form role="dialog" aria-modal="true" :aria-label="isEditing ? 'Edit product' : 'Add product'"
      class="sheet relative max-h-[92dvh] w-full overflow-y-auto rounded-t-2xl bg-white px-4 pb-[calc(1rem_+_env(safe-area-inset-bottom))] pt-3 shadow-2xl [overscroll-behavior:contain] sm:max-w-md sm:rounded-2xl sm:pb-4"
      @submit.prevent="submitSheet">
      <div aria-hidden="true" class="mx-auto mb-2 h-1.5 w-10 rounded-full bg-slate-200 sm:hidden"></div>
      <div class="flex items-center justify-between gap-3">
        <h3 class="text-base font-bold text-slate-900">{{ isEditing ? 'Edit product' : 'Add product' }}</h3>
        <button type="button" aria-label="Close" class="icon-btn -mr-1.5 shrink-0" @click="closeSheet">
          <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" class="h-5 w-5" v-html="icons.x"></svg>
        </button>
      </div>
      <p v-if="sheetError" id="sheet-error" role="alert" class="alert-error mt-2">{{ sheetError }}</p>
      <div class="mt-3">
        <label for="sheet-name" class="label">Product name</label>
        <input id="sheet-name" v-model="sheet.name" name="product_name" autocomplete="off" required
          :aria-invalid="sheetError ? 'true' : undefined" aria-describedby="sheet-error"
          placeholder="Winter jacket…" class="input">
      </div>
      <div class="mt-3">
        <label for="sheet-description" class="label">Description <span class="font-normal text-slate-500">(optional)</span></label>
        <textarea id="sheet-description" v-model="sheet.description" name="description" rows="2" maxlength="2000"
          autocomplete="off" placeholder="What should the AI know about this product?…" class="input resize-y"></textarea>
      </div>
      <div class="mt-3 grid grid-cols-2 gap-3">
        <div class="min-w-0">
          <label for="sheet-price" class="label">Price</label>
          <input id="sheet-price" v-model="sheet.price" name="price" autocomplete="off" required
            inputmode="decimal" type="number" step="0.01" min="0" placeholder="1500" class="input">
        </div>
        <div class="min-w-0">
          <label for="sheet-availability" class="label">Availability</label>
          <select id="sheet-availability" v-model="sheet.availability_status" name="availability_status"
            :disabled="sheet.availability_source === 'count'" class="input disabled:opacity-50">
            <option value="in_stock">In stock</option>
            <option value="low_stock">Low stock</option>
            <option value="out_of_stock">Out of stock</option>
          </select>
        </div>
      </div>
      <p v-if="sheet.availability_source === 'count'" class="mt-1.5 text-xs tabular-nums text-slate-500">
        Stock count: {{ sheet.stock_count }} (synced, read-only)</p>
      <label v-if="isEditing" for="sheet-active" class="mt-3 flex min-h-11 cursor-pointer items-center justify-between gap-3 rounded-xl border border-slate-200 px-3 py-2">
        <span class="min-w-0">
          <span class="block text-sm font-semibold text-slate-800">Active</span>
          <span class="block text-xs text-slate-500">Inactive products are not offered by the AI.</span>
        </span>
        <span class="relative inline-flex h-6 w-11 shrink-0 items-center">
          <input id="sheet-active" v-model="sheet.is_active" type="checkbox" name="is_active" class="peer sr-only">
          <span aria-hidden="true" class="block h-6 w-11 rounded-full bg-slate-300 transition-colors peer-checked:bg-indigo-600 peer-focus-visible:ring-2 peer-focus-visible:ring-indigo-500 peer-focus-visible:ring-offset-2 motion-reduce:transition-none"></span>
          <span aria-hidden="true" class="pointer-events-none absolute left-0.5 h-5 w-5 rounded-full bg-white shadow transition-transform peer-checked:translate-x-5 motion-reduce:transition-none"></span>
        </span>
      </label>
      <div class="mt-4 flex items-center gap-2">
        <button v-if="isEditing" type="button" :disabled="deleting || saving" class="btn-danger shrink-0" @click="deleteFromSheet">
          {{ deleting ? 'Deleting…' : 'Delete' }}</button>
        <span class="flex-1"></span>
        <button type="button" class="btn-ghost shrink-0" @click="closeSheet">Cancel</button>
        <button type="submit" :disabled="saving || deleting" class="btn-primary shrink-0">
          {{ saving ? 'Saving…' : (isEditing ? 'Save changes' : 'Save product') }}</button>
      </div>
    </form>
  </div>


  <!-- Product CSV import sheet: format help before upload -->
  <div v-if="importOpen" class="fixed inset-0 z-50 flex items-end justify-center sm:items-center sm:p-4">
    <button type="button" aria-label="Close import" class="absolute inset-0 h-full w-full cursor-default bg-slate-950/50" @click="closeImport"></button>
    <section role="dialog" aria-modal="true" aria-labelledby="import-heading"
      class="relative max-h-[94dvh] w-full overflow-y-auto rounded-t-2xl bg-white px-4 pb-[calc(1rem_+_env(safe-area-inset-bottom))] pt-3 shadow-2xl [overscroll-behavior:contain] sm:max-w-2xl sm:rounded-2xl sm:pb-4">
      <div aria-hidden="true" class="mx-auto mb-2 h-1.5 w-10 rounded-full bg-slate-200 sm:hidden"></div>
      <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
          <h3 id="import-heading" class="text-base font-bold text-slate-900">Import Products</h3>
          <p class="mt-0.5 text-[13px] leading-5 text-slate-600">Use the template so the format is correct.</p>
        </div>
        <button type="button" aria-label="Close import" class="icon-btn -mr-1.5 shrink-0" @click="closeImport">
          <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" class="h-5 w-5" v-html="icons.x"></svg>
        </button>
      </div>

      <ol class="mt-3 grid grid-cols-3 gap-1.5 text-xs leading-4 text-slate-700 sm:gap-2 sm:text-[13px] sm:leading-5">
        <li class="rounded-xl bg-slate-50 p-2 sm:p-2.5"><strong class="text-slate-900">1. Download</strong><br>Sample file</li>
        <li class="rounded-xl bg-slate-50 p-2 sm:p-2.5"><strong class="text-slate-900">2. Replace</strong><br>Keep first row</li>
        <li class="rounded-xl bg-slate-50 p-2 sm:p-2.5"><strong class="text-slate-900">3. Upload</strong><br>Finished CSV</li>
      </ol>

      <a id="import-template-download" href="/products/import-template" download
        class="btn-primary mt-3 w-full sm:w-auto">
        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" class="h-4 w-4" v-html="icons.upload"></svg>
        Download CSV Template
      </a>

      <div class="mt-3 overflow-x-auto rounded-xl border border-slate-200">
        <table class="min-w-[520px] w-full text-left text-[11px] sm:text-xs">
          <caption class="px-3 pt-2 text-left text-[13px] font-semibold text-slate-800">Example preview <span class="font-normal text-slate-500 sm:hidden">· swipe to see all columns</span></caption>
          <thead class="text-slate-500">
            <tr>
              <th scope="col" class="px-3 py-2 font-semibold">name <span class="text-red-600">required</span></th>
              <th scope="col" class="px-3 py-2 font-semibold">price <span class="text-red-600">required</span></th>
              <th scope="col" class="px-3 py-2 font-semibold">description</th>
              <th scope="col" class="px-3 py-2 font-semibold">availability</th>
              <th scope="col" class="px-3 py-2 font-semibold">stock_count</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100 tabular-nums text-slate-700">
            <tr><td class="px-3 py-2 font-medium text-slate-900">Tallow Moisturizer</td><td class="px-3 py-2">750</td><td class="px-3 py-2">Moisturizing balm for dry skin</td><td class="px-3 py-2">in_stock</td><td class="px-3 py-2 text-slate-400">blank</td></tr>
            <tr><td class="px-3 py-2 font-medium text-slate-900">Magnesium Oil Spray</td><td class="px-3 py-2">560</td><td class="px-3 py-2">Spray for muscle relaxation</td><td class="px-3 py-2">low_stock</td><td class="px-3 py-2">3</td></tr>
          </tbody>
        </table>
      </div>

      <ul class="mt-2.5 list-disc space-y-1 pl-5 text-[13px] leading-5 text-slate-600">
        <li><strong class="text-slate-800">availability</strong> is optional: <code>in_stock</code>, <code>low_stock</code>, or <code>out_of_stock</code>.</li>
        <li><strong class="text-slate-800">stock_count</strong> is optional. If filled, availability is calculated from the count.</li>
        <li>Up to 500 products. Duplicate names are rejected; valid rows still import.</li>
      </ul>

      <div class="mt-3">
        <label for="catalog-import" class="flex min-h-16 cursor-pointer flex-col items-center justify-center rounded-xl border border-dashed border-indigo-300 bg-indigo-50/60 px-3 py-3 text-center hover:bg-indigo-50">
          <span class="text-sm font-semibold text-indigo-800">{{ importFile ? importFile.name : 'Choose Finished CSV' }}</span>
          <span class="mt-0.5 max-w-full truncate text-xs text-slate-500">
            {{ importFile ? Math.max(1, Math.round(importFile.size / 1024)) + ' KB · Tap to choose another file' : 'CSV only, maximum 512 KB' }}
          </span>
        </label>
        <input id="catalog-import" type="file" accept=".csv,text/csv" :disabled="importing"
          @change="chooseImportFile" class="sr-only" aria-label="Choose finished product CSV file">
      </div>

      <div id="import-feedback" class="scroll-mt-3">
      <p v-if="importSheetError" role="alert" class="alert-error mt-3">{{ importSheetError }}</p>
      <div v-if="importResult" aria-live="polite" class="mt-3 rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2.5 text-sm text-emerald-900">
        Imported <strong class="tabular-nums">{{ importResult.imported }}</strong> product(s)<span v-if="importResult.rejected">; <strong class="tabular-nums">{{ importResult.rejected }}</strong> row(s) need fixing</span>.
      </div>
      <div v-if="importErrors.length" class="mt-2 rounded-xl border border-red-200 bg-red-50 px-3 py-2.5">
        <div class="flex items-center justify-between gap-2">
          <h4 class="text-sm font-semibold text-red-800">Rows to Fix</h4>
          <button type="button" class="btn-ghost btn-sm shrink-0" @click="downloadImportErrors">Download Error Report</button>
        </div>
        <ul class="mt-1.5 max-h-36 list-disc overflow-y-auto pl-5 text-[13px] leading-5 text-red-700">
          <li v-for="e in importErrors" :key="e.row" class="break-words">Row {{ e.row }}: {{ e.message }}</li>
        </ul>
      </div>
      </div>

      <div class="mt-4 flex items-center justify-end gap-2">
        <button type="button" class="btn-ghost" @click="closeImport">{{ importResult ? 'Done' : 'Cancel' }}</button>
        <button type="button" :disabled="!importFile || importing" class="btn-primary disabled:cursor-not-allowed disabled:opacity-50" @click="importCsv">
          {{ importing ? 'Importing…' : 'Import Products' }}
        </button>
      </div>
    </section>
  </div>

  <!-- Mobile bottom navigation: 5 items -->
  <nav aria-label="Dashboard" class="fixed inset-x-0 bottom-0 z-40 border-t border-slate-200 bg-white/95 pb-[env(safe-area-inset-bottom)] shadow-[0_-6px_20px_rgb(15_23_42/0.06)] backdrop-blur lg:hidden">
    <div class="mx-auto grid max-w-lg grid-cols-5 px-1">
      <a v-for="t in bottomTabs" :key="t.id" :href="'#' + t.id"
        :aria-current="active === t.id ? 'page' : undefined"
        class="relative flex min-h-[3.25rem] flex-col items-center justify-center gap-0.5 py-1 text-[11px] font-semibold"
        :class="active === t.id ? 'text-indigo-700' : 'text-slate-500 hover:text-slate-800'">
        <span class="relative flex items-center justify-center rounded-full px-3.5 py-0.5"
          :class="active === t.id ? 'bg-indigo-100' : ''">
          <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" class="h-[22px] w-[22px]" v-html="icons[t.id]"></svg>
          <span v-if="t.id === 'inbox' && overview.unread"
            class="absolute -right-0.5 -top-1 flex min-h-[18px] min-w-[18px] items-center justify-center rounded-full bg-amber-500 px-1 text-[10px] font-bold tabular-nums text-white">{{ overview.unread }}</span>
        </span>
        {{ t.label }}
      </a>
      <button type="button" :aria-expanded="moreOpen" aria-haspopup="dialog"
        class="flex min-h-[3.25rem] flex-col items-center justify-center gap-0.5 py-1 text-[11px] font-semibold"
        :class="moreActive || moreOpen ? 'text-indigo-700' : 'text-slate-500 hover:text-slate-800'"
        @click="moreOpen = !moreOpen">
        <span class="flex items-center justify-center rounded-full px-3.5 py-0.5"
          :class="moreActive || moreOpen ? 'bg-indigo-100' : ''">
          <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" class="h-[22px] w-[22px]" v-html="icons.more"></svg>
        </span>
        More
      </button>
    </div>
  </nav>

  <!-- Mobile More sheet -->
  <div v-if="moreOpen" class="fixed inset-0 z-50 lg:hidden">
    <button type="button" aria-label="Close menu" class="absolute inset-0 h-full w-full cursor-default bg-slate-950/50" @click="moreOpen = false"></button>
    <div role="dialog" aria-label="More sections"
      class="absolute inset-x-0 bottom-0 rounded-t-3xl bg-white px-4 pb-[calc(1.25rem_+_env(safe-area-inset-bottom))] pt-3 shadow-2xl [overscroll-behavior:contain]">
      <div aria-hidden="true" class="mx-auto mb-3 h-1.5 w-10 rounded-full bg-slate-200"></div>
      <div class="flex items-center justify-between gap-3">
        <p class="min-w-0 truncate font-bold text-slate-900">{{ merchant || 'My shop' }}</p>
        <button type="button" aria-label="Close menu"
          class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-slate-500 hover:bg-slate-100 hover:text-slate-800"
          @click="moreOpen = false">
          <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" class="h-5 w-5" v-html="icons.x"></svg>
        </button>
      </div>
      <nav aria-label="More" class="mt-2">
        <a v-for="t in moreTabs" :key="t.id" :href="'#' + t.id"
          :aria-current="active === t.id ? 'page' : undefined"
          class="flex min-h-[3.25rem] items-center gap-3 rounded-2xl px-3 py-2.5 text-[15px] font-medium"
          :class="active === t.id ? 'bg-indigo-50 font-semibold text-indigo-800' : 'text-slate-700 hover:bg-slate-50'">
          <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl"
            :class="active === t.id ? 'bg-indigo-100 text-indigo-700' : 'bg-slate-100 text-slate-600'">
            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="h-5 w-5" v-html="icons[t.id]"></svg>
          </span>
          {{ t.label }}
        </a>
        <button type="button"
          class="flex min-h-[3.25rem] w-full items-center gap-3 rounded-2xl px-3 py-2.5 text-left text-[15px] font-medium text-slate-700 hover:bg-slate-50"
          @click="logout">
          <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-slate-100 text-slate-600">
            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="h-5 w-5" v-html="icons.logout"></svg>
          </span>
          Logout
        </button>
      </nav>
    </div>
  </div>
</div>
</template>
