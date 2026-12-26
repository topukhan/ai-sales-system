<script setup>
import { computed, nextTick, onMounted, onUnmounted, reactive, ref } from 'vue';

// Standard inbox: list | thread | customer+order (xl), list+thread (lg),
// list -> full-height thread with an order bottom sheet (<lg). Backend contract:
//   GET   /inbox/conversations?status=&q=&channel=  -> {conversations: paginator, members}
//   GET   /inbox/conversations/{id}                 -> conversation + messages + assignee
//                                                      + active_order + handling_mode
//                                                      + linked_orders[] (items + timeline)
//   PATCH /inbox/conversations/{id}/handling        -> {handling_mode: ai|human}
//   PATCH /inbox/orders/{id}/status                 -> {order} (pending -> confirmed|cancelled)
// Order-linked messages: system message metadata {event, order_id} + order
// snapshot. When those fields are absent everything derives from active_order
// (and an "Order #id" system body), so the inbox works on either API shape.
// Shapes are normalised defensively (wrapped or bare, snake or camelCase)
// so a backend variation degrades instead of breaking the inbox.
const conversations = ref([]);
const members = ref([]);
const selected = ref(null);
const filter = ref('');
const channel = ref('');
const search = ref('');
const reply = reactive({ body: '' });
const error = ref('');
const notice = ref('');
const loading = ref(true);
const loadingMore = ref(false);
const opening = ref(false);
const sending = ref(false);
const handlingSaving = ref(false);
const sheetOpen = ref(false);
const detailOrderId = ref(null);
const detailSnapshot = ref(null); // message order snapshot when not in linked_orders
const detailError = ref('');
const detailNotice = ref('');
const orderBusy = ref(''); // `${orderId}:${status}` while a status change runs
const cancelArmId = ref(null); // order id whose cancel needs the second tap
const detailCloseEl = ref(null);
const page = ref(1);
const lastPage = ref(1);
const threadEl = ref(null);
const replyEl = ref(null);
const sheetCloseEl = ref(null);
const csrf = document.querySelector('meta[name=csrf-token]')?.content || '';
let timer = null;
let searchTimer = null;
let noticeTimer = null;

const filters = [
  { value: '', label: 'All' },
  { value: 'open', label: 'Open' },
  { value: 'waiting_merchant', label: 'Waiting merchant' },
  { value: 'waiting_customer', label: 'Waiting customer' },
  { value: 'closed', label: 'Closed' },
];
const channels = [
  { value: '', label: 'All channels' },
  { value: 'messenger', label: 'Messenger' },
  { value: 'website', label: 'Website' },
];
const hasFilters = computed(() => !!(filter.value || channel.value || search.value.trim()));
const activeOrder = computed(() => orderOf(selected.value));
const handlingMode = computed(() => (selected.value?.handling_mode === 'human' ? 'human' : 'ai'));
// Linked orders, newest first. Falls back to active_order plus any order
// snapshots carried by messages when the API has no linked_orders yet.
const linkedOrders = computed(() => {
  const c = selected.value;
  if (!c) return [];
  const rows = Array.isArray(c.linked_orders) ? c.linked_orders.filter((o) => o?.id != null) : [];
  if (rows.length) return [...rows].sort((a, b) => b.id - a.id);
  const byId = new Map();
  for (const m of c.messages || []) if (m?.order?.id != null) byId.set(m.order.id, m.order);
  const active = orderOf(c);
  if (active?.id != null) byId.set(active.id, { ...byId.get(active.id), ...active });
  return [...byId.values()].sort((a, b) => b.id - a.id);
});
const primaryOrder = computed(() => {
  const active = activeOrder.value;
  return linkedOrders.value.find((o) => o.id === active?.id) || linkedOrders.value[0] || null;
});
const detailOrder = computed(() => {
  if (detailOrderId.value == null) return null;
  return linkedOrders.value.find((o) => o.id === detailOrderId.value) || detailSnapshot.value;
});

// Messages decorated for compact rendering: a date separator when the day
// changes, tight spacing inside a same-role run (<=5 min apart), and the
// tiny timestamp only at the end of a run.
const decoratedMessages = computed(() => {
  const list = selected.value?.messages || [];
  return list.map((m, i) => {
    const prev = list[i - 1];
    const next = list[i + 1];
    const day = dayKey(m.created_at);
    const gap = (a, b) => {
      const ta = Date.parse(a?.created_at);
      const tb = Date.parse(b?.created_at);
      return Number.isFinite(ta) && Number.isFinite(tb) ? Math.abs(tb - ta) : Infinity;
    };
    const groupedWithPrev = !!prev && prev.role === m.role && dayKey(prev.created_at) === day
      && gap(prev, m) <= 5 * 60 * 1000;
    const groupedWithNext = !!next && next.role === m.role && dayKey(next.created_at) === day
      && gap(m, next) <= 5 * 60 * 1000;
    return {
      ...m,
      dateLabel: i === 0 || dayKey(prev?.created_at) !== day ? dateLabel(m.created_at) : '',
      groupStart: !groupedWithPrev,
      groupEnd: !groupedWithNext,
    };
  });
});

// --- Normalisation helpers -------------------------------------------------
function orderOf(c) {
  return c?.active_order || c?.activeOrder || c?.order || null;
}
function latestOf(c) {
  return c?.latest_message || c?.latestMessage || null;
}
function customerName(c) {
  const o = orderOf(c);
  return c?.customer_name || c?.customer?.name || c?.visitor_name || c?.contact_name
    || o?.customer_name || `Conversation #${c?.id ?? ''}`;
}
function customerPhone(c) {
  const o = orderOf(c);
  return c?.customer_phone || c?.customer?.phone || c?.phone || o?.customer_phone || '';
}
function customerAddress(c) {
  const o = orderOf(c);
  return c?.delivery_address || c?.customer?.address || c?.address || o?.delivery_address || '';
}
function normaliseDetail(data) {
  const conv = data?.conversation && typeof data.conversation === 'object' ? data.conversation : data;
  return {
    ...conv,
    messages: data?.messages || conv?.messages || [],
    assignee: data?.assignee ?? conv?.assignee ?? null,
    active_order: data?.active_order ?? data?.activeOrder ?? conv?.active_order ?? conv?.activeOrder ?? null,
    linked_orders: data?.linked_orders ?? data?.linkedOrders ?? conv?.linked_orders ?? conv?.linkedOrders ?? null,
    handling_mode: data?.handling_mode ?? conv?.handling_mode ?? 'ai',
    unread_count: data?.unread_count ?? conv?.unread_count ?? 0,
  };
}
function statusLabel(s) { return (s || '').replaceAll('_', ' '); }
function statusBadge(s) {
  return { open: 'badge-indigo', waiting_merchant: 'badge-amber', waiting_customer: 'badge-slate', closed: 'badge-slate' }[s] || 'badge-slate';
}
function statusDot(s) {
  return { open: 'bg-indigo-500', waiting_merchant: 'bg-amber-500', waiting_customer: 'bg-slate-400', closed: 'bg-slate-300' }[s] || 'bg-slate-400';
}
function orderBadge(s) {
  return { pending: 'badge-amber', confirmed: 'badge-green', cancelled: 'badge-red', delivered: 'badge-green' }[s] || 'badge-slate';
}
function channelLabel(c) {
  return { messenger: 'Messenger', whatsapp: 'WhatsApp' }[c?.channel] || 'Website widget';
}
function initials(text) {
  return (text || '?').trim().split(/\s+/).map((w) => w.match(/[A-Za-z]/)?.[0]).filter(Boolean).slice(0, 2).join('').toUpperCase() || '?';
}
function roleLabel(role) {
  return { merchant: 'You · Merchant', assistant: 'AI assistant', visitor: 'Customer', customer: 'Customer' }[role] || role;
}
function previewPrefix(role) {
  return { merchant: 'You: ', assistant: 'AI: ', system: '' }[role] || '';
}
function money(value) {
  const n = Number(value);
  return Number.isFinite(n) ? `৳${new Intl.NumberFormat('en-US').format(n)}` : '—';
}
function itemName(i) { return i?.name || i?.title || i?.product_name || 'Item'; }
function itemQty(i) { return i?.quantity ?? i?.qty ?? 1; }
function itemTotal(i) {
  if (i?.line_total != null) return i.line_total;
  if (i?.total != null) return i.total;
  const unit = Number(i?.unit_price ?? i?.price);
  return Number.isFinite(unit) ? unit * Number(itemQty(i) || 1) : null;
}
// --- Order-linked helpers ----------------------------------------------------
// The order a system message refers to: its snapshot, else metadata.order_id
// resolved against linked orders, else an "Order #id" body matching a known
// order (pre-metadata API). Current fields win over the at-event snapshot.
function messageOrder(m) {
  if (m?.role !== 'system') return null;
  const linked = linkedOrders.value;
  const id = m.order?.id ?? m.metadata?.order_id ?? m.metadata?.orderId
    ?? Number((m.body || '').match(/order\s*#(\d+)/i)?.[1]) ?? null;
  if (id == null || Number.isNaN(id)) return null;
  const current = linked.find((o) => o.id === id);
  if (!current && !m.order) return null;
  return { ...m.order, ...current };
}
// Event kind drives the card colour; the badge always shows current status.
function eventKind(m, order) {
  const event = String(m?.metadata?.event || '').toLowerCase();
  if (/cancel/.test(event)) return 'cancelled';
  if (/confirm/.test(event)) return 'confirmed';
  if (/creat|placed|pending/.test(event)) return 'pending';
  const body = String(m?.body || '').toLowerCase();
  if (/cancelled|canceled/.test(body)) return 'cancelled';
  if (/\bconfirmed\b/.test(body)) return 'confirmed';
  if (/created|placed|pending/.test(body)) return 'pending';
  return order?.status || 'pending';
}
function eventTitle(kind) {
  return { confirmed: 'Order confirmed', cancelled: 'Order cancelled', pending: 'Order placed' }[kind] || 'Order update';
}
function orderCardClass(kind) {
  return {
    confirmed: 'border-emerald-300 bg-emerald-50 hover:bg-emerald-100/70',
    cancelled: 'border-red-300 bg-red-50 hover:bg-red-100/70',
    pending: 'border-amber-300 bg-amber-50 hover:bg-amber-100/70',
  }[kind] || 'border-slate-300 bg-white hover:bg-slate-50';
}
function orderDotClass(status) {
  return { confirmed: 'bg-emerald-500', cancelled: 'bg-red-500', pending: 'bg-amber-500', delivered: 'bg-emerald-500' }[status] || 'bg-slate-400';
}
function orderTotal(o) { return o?.grand_total ?? o?.total ?? o?.due_amount ?? null; }
function itemsSummary(o) {
  const items = o?.items || [];
  if (!items.length) return 'No items listed';
  const first = `${itemName(items[0])} × ${itemQty(items[0])}`;
  return items.length > 1 ? `${first} +${items.length - 1} more` : first;
}
function itemCount(o) {
  return (o?.items || []).reduce((n, i) => n + (Number(itemQty(i)) || 0), 0);
}
// Timeline from the API, else derived from this order's system messages.
function timelineOf(order) {
  if (Array.isArray(order?.timeline) && order.timeline.length) return order.timeline;
  return (selected.value?.messages || [])
    .filter((m) => m.role === 'system'
      && (m.order?.id ?? m.metadata?.order_id) === order?.id)
    .map((m) => ({ event: eventKind(m, order), body: m.body, created_at: m.created_at }));
}
function timelineKind(t, order) {
  const event = String(t?.event || '').toLowerCase();
  if (event) {
    if (/cancel/.test(event)) return 'cancelled';
    if (/creat|placed|pending/.test(event)) return 'pending';
    if (/confirm|deliver/.test(event)) return 'confirmed';
    return order?.status || 'pending';
  }
  const body = String(t?.body || '').toLowerCase();
  if (/cancelled|canceled/.test(body)) return 'cancelled';
  if (/\bconfirmed\b/.test(body)) return 'confirmed';
  return 'pending';
}
// Confirm unlocks only after the customer confirms (server enforces too).
// Unknown field (older API shape) lets the attempt through to the server.
function confirmBlocked(o) {
  if (!o) return true;
  if (o.customer_confirmed === false) return true;
  return 'customer_confirmed_at' in o && !o.customer_confirmed_at;
}
function when(value) {
  if (!value) return '';
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? '' : d.toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' });
}
function timeOnly(value) {
  if (!value) return '';
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? '' : d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
}
function dayKey(value) {
  if (!value) return '';
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? '' : d.toDateString();
}
function dateLabel(value) {
  if (!value) return '';
  const d = new Date(value);
  if (Number.isNaN(d.getTime())) return '';
  const now = new Date();
  if (d.toDateString() === now.toDateString()) return 'Today';
  const yesterday = new Date(now); yesterday.setDate(now.getDate() - 1);
  if (d.toDateString() === yesterday.toDateString()) return 'Yesterday';
  return d.toLocaleDateString([], d.getFullYear() === now.getFullYear()
    ? { weekday: 'short', day: 'numeric', month: 'short' }
    : { day: 'numeric', month: 'short', year: 'numeric' });
}
function shortTime(value) {
  if (!value) return '';
  const d = new Date(value);
  if (Number.isNaN(d.getTime())) return '';
  const now = new Date();
  const sameDay = d.toDateString() === now.toDateString();
  if (sameDay) return d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
  const yesterday = new Date(now); yesterday.setDate(now.getDate() - 1);
  if (d.toDateString() === yesterday.toDateString()) return 'Yesterday';
  return d.toLocaleDateString([], d.getFullYear() === now.getFullYear()
    ? { day: 'numeric', month: 'short' }
    : { day: 'numeric', month: 'short', year: 'numeric' });
}
function listTime(c) {
  return shortTime(latestOf(c)?.created_at || c?.last_customer_message_at || c?.updated_at);
}

// --- API -------------------------------------------------------------------
async function api(path, options = {}) {
  const res = await fetch(path, {
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
    ...options,
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    throw new Error(data.errors?.status?.[0] || data.errors?.body?.[0] || data.message || data.error || 'Request failed. Try again.');
  }
  return data;
}
async function load({ append = false, silent = false } = {}) {
  if (append) loadingMore.value = true;
  else if (!silent) loading.value = true;
  try {
    const params = new URLSearchParams();
    if (filter.value) params.set('status', filter.value);
    if (channel.value) params.set('channel', channel.value);
    if (search.value.trim()) params.set('q', search.value.trim());
    if (append) params.set('page', String(page.value + 1));
    const qs = params.toString();
    const data = await api('/inbox/conversations' + (qs ? `?${qs}` : ''));
    const paginator = data.conversations ?? data;
    const rows = Array.isArray(paginator) ? paginator : (paginator.data || []);
    if (append) {
      const seen = new Set(conversations.value.map((c) => c.id));
      conversations.value = [...conversations.value, ...rows.filter((c) => !seen.has(c.id))];
    } else {
      conversations.value = rows;
    }
    page.value = paginator.current_page ?? (append ? page.value + 1 : 1);
    lastPage.value = paginator.last_page ?? page.value;
    if (Array.isArray(data.members)) members.value = data.members;
    if (!silent) error.value = '';
  } catch (e) {
    if (!silent) error.value = e.message;
  }
  loading.value = false;
  loadingMore.value = false;
}
function setFilter(value) { filter.value = value; load(); }
function setChannel(value) { channel.value = value; load(); }
function onSearch() {
  clearTimeout(searchTimer);
  clearTimeout(noticeTimer);
  searchTimer = setTimeout(() => load(), 300);
}
function clearSearch() { search.value = ''; load(); }
function clearFilters() { filter.value = ''; channel.value = ''; search.value = ''; load(); }

function showNotice(message) {
  notice.value = message;
  clearTimeout(noticeTimer);
  noticeTimer = setTimeout(() => { notice.value = ''; }, 4000);
}
function syncListItem(patch) {
  const row = conversations.value.find((c) => c.id === selected.value?.id);
  if (row) Object.assign(row, patch);
}
async function scrollThread() {
  await nextTick();
  if (threadEl.value) threadEl.value.scrollTop = threadEl.value.scrollHeight;
}
async function open(c) {
  error.value = ''; notice.value = ''; opening.value = true;
  try {
    selected.value = normaliseDetail(await api(`/inbox/conversations/${c.id}`));
    sheetOpen.value = false;
    detailOrderId.value = null; detailSnapshot.value = null; cancelArmId.value = null;
    // Marking read must not lose the thread if it fails.
    api(`/inbox/conversations/${c.id}/read`, { method: 'POST', body: '{}' }).catch(() => {});
    selected.value.unread_count = 0;
    syncListItem({ unread_count: 0 });
    scrollThread();
  } catch (e) { error.value = e.message; }
  opening.value = false;
}
function back() {
  selected.value = null; sheetOpen.value = false;
  detailOrderId.value = null; detailSnapshot.value = null;
  document.documentElement.style.overflow = '';
}
function autoGrow() {
  const el = replyEl.value;
  if (!el) return;
  el.style.height = 'auto';
  el.style.height = `${Math.min(el.scrollHeight, 112)}px`;
}
async function sendReply() {
  if (!reply.body.trim() || sending.value) return;
  error.value = ''; notice.value = ''; sending.value = true;
  try {
    const data = await api(`/inbox/conversations/${selected.value.id}/reply`,
      { method: 'POST', body: JSON.stringify({ body: reply.body.trim() }) });
    if (data.message) selected.value.messages.push(data.message);
    if (data.status) selected.value.status = data.status;
    if (data.handling_mode) selected.value.handling_mode = data.handling_mode;
    reply.body = '';
    await nextTick();
    if (replyEl.value) replyEl.value.style.height = '';
    showNotice('Reply sent.');
    syncListItem({ status: selected.value.status, handling_mode: selected.value.handling_mode,
      latest_message: data.message || latestOf(selected.value) });
    scrollThread();
  } catch (e) { error.value = e.message; }
  sending.value = false;
}
function onReplyKeydown(event) {
  if (event.key === 'Enter' && !event.shiftKey) {
    event.preventDefault();
    sendReply();
  }
}
async function setStatus(status) {
  error.value = ''; notice.value = '';
  try {
    const data = await api(`/inbox/conversations/${selected.value.id}/status`,
      { method: 'PATCH', body: JSON.stringify({ status }) });
    selected.value.status = data.status || status;
    showNotice('Status updated.');
    syncListItem({ status: selected.value.status });
  } catch (e) { error.value = e.message; }
}
async function assign(userId) {
  error.value = ''; notice.value = '';
  try {
    const data = await api(`/inbox/conversations/${selected.value.id}/assign`,
      { method: 'PATCH', body: JSON.stringify({ assigned_user_id: userId ? Number(userId) : null }) });
    selected.value.assigned_user_id = data.assigned_user_id ?? (userId ? Number(userId) : null);
    selected.value.assignee = data.assignee
      ?? members.value.find((m) => m.id === selected.value.assigned_user_id) ?? null;
    showNotice('Assignment updated.');
    syncListItem({ assignee: selected.value.assignee, assigned_user_id: selected.value.assigned_user_id });
  } catch (e) { error.value = e.message; }
}
async function setHandling(mode) {
  if (!selected.value || handlingMode.value === mode || handlingSaving.value) return;
  const previous = handlingMode.value;
  error.value = ''; notice.value = ''; handlingSaving.value = true;
  selected.value.handling_mode = mode; // optimistic, reverted on failure
  try {
    const data = await api(`/inbox/conversations/${selected.value.id}/handling`,
      { method: 'PATCH', body: JSON.stringify({ handling_mode: mode }) });
    selected.value.handling_mode = data.handling_mode || data.conversation?.handling_mode || mode;
    if (data.status) selected.value.status = data.status;
    showNotice(selected.value.handling_mode === 'human'
      ? 'Human handling on — AI replies paused for this conversation.'
      : 'AI handling on — the assistant will reply again.');
    syncListItem({ handling_mode: selected.value.handling_mode, status: selected.value.status });
  } catch (e) {
    selected.value.handling_mode = previous;
    error.value = e.message;
  }
  handlingSaving.value = false;
}

// --- Order details + actions -------------------------------------------------
async function openOrder(order) {
  if (!order?.id) return;
  detailOrderId.value = order.id;
  detailSnapshot.value = order;
  detailError.value = ''; detailNotice.value = ''; cancelArmId.value = null;
  document.documentElement.style.overflow = 'hidden';
  await nextTick();
  detailCloseEl.value?.focus();
}
function closeOrder() {
  detailOrderId.value = null;
  detailSnapshot.value = null;
  cancelArmId.value = null;
  if (!sheetOpen.value) document.documentElement.style.overflow = '';
}
// Merge a status-change result everywhere the order is shown: linked list,
// active_order, message snapshots, and the conversation list row.
function applyOrderUpdate(updated, status) {
  const c = selected.value;
  if (!c) return;
  const merge = (o) => (o?.id === updated.id
    ? { ...o, ...updated, timeline: updated.timeline ?? o.timeline } : o);
  if (Array.isArray(c.linked_orders)) c.linked_orders = c.linked_orders.map(merge);
  if (c.active_order?.id === updated.id) c.active_order = merge(c.active_order);
  for (const m of c.messages || []) if (m.order?.id === updated.id) m.order = merge(m.order);
  if (detailSnapshot.value?.id === updated.id) detailSnapshot.value = merge(detailSnapshot.value);
  const row = conversations.value.find((r) => r.id === c.id);
  if (row?.active_order?.id === updated.id) row.active_order = merge(row.active_order);
  // Reflect the event in an existing API timeline immediately.
  const linked = (c.linked_orders || []).find((o) => o.id === updated.id);
  if (linked && Array.isArray(linked.timeline)
    && String(linked.timeline.at(-1)?.event || '').toLowerCase() !== status) {
    linked.timeline = [...linked.timeline,
      { event: status, body: `Order ${status}`, created_at: new Date().toISOString() }];
  }
}
async function setOrderStatus(order, status) {
  if (!order?.id || orderBusy.value) return;
  orderBusy.value = `${order.id}:${status}`;
  detailError.value = ''; detailNotice.value = ''; error.value = ''; notice.value = '';
  try {
    const data = await api(`/inbox/orders/${order.id}/status`,
      { method: 'PATCH', body: JSON.stringify({ status }) });
    const updated = data.order && typeof data.order === 'object'
      ? data.order : { ...order, status: data.status || status };
    applyOrderUpdate(updated, status);
    cancelArmId.value = null;
    const message = status === 'confirmed' ? `Order #${order.id} confirmed.` : `Order #${order.id} cancelled.`;
    if (detailOrderId.value === order.id) detailNotice.value = message;
    else showNotice(message);
  } catch (e) {
    // api() surfaces validation text; order errors carry it under status.
    if (detailOrderId.value === order.id) detailError.value = e.message;
    else error.value = e.message;
  }
  orderBusy.value = '';
}

// --- Order sheet (mobile / lg) ---------------------------------------------
async function openSheet() {
  sheetOpen.value = true;
  document.documentElement.style.overflow = 'hidden';
  await nextTick();
  sheetCloseEl.value?.focus();
}
function closeSheet() {
  sheetOpen.value = false;
  document.documentElement.style.overflow = '';
}
function onKeydown(event) {
  if (event.key !== 'Escape') return;
  if (detailOrderId.value != null) closeOrder();
  else if (sheetOpen.value) closeSheet();
}

onMounted(() => {
  load();
  timer = setInterval(() => load({ silent: true }), 10000);
  addEventListener('keydown', onKeydown);
});
onUnmounted(() => {
  clearInterval(timer);
  clearTimeout(searchTimer);
  clearTimeout(noticeTimer);
  removeEventListener('keydown', onKeydown);
  document.documentElement.style.overflow = '';
});
</script>
<template>
<section aria-label="Inbox" class="min-w-0">
  <!-- Compact head: title + refresh on one line (hidden on mobile thread) -->
  <div class="items-center justify-between gap-3" :class="selected ? 'hidden lg:flex' : 'flex'">
    <div class="flex min-w-0 items-baseline gap-2.5">
      <h2 class="section-title text-xl! leading-7!">Inbox</h2>
      <p class="hidden truncate text-xs text-slate-500 md:block">Messenger &amp; website widget conversations</p>
    </div>
    <button type="button" class="btn-ghost btn-sm min-h-9! shrink-0" @click="load()">Refresh</button>
  </div>

  <!-- Search + one scrollable chip row -->
  <div class="mt-2.5 min-w-0 lg:flex lg:items-center lg:gap-2.5" :class="selected ? 'hidden lg:flex' : 'block'">
    <div class="relative min-w-0 lg:w-60 lg:shrink-0">
      <label class="sr-only" for="inbox-search">Search conversations</label>
      <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
        stroke-linecap="round" class="pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-slate-400">
        <circle cx="11" cy="11" r="7" /><path d="m21 21-4.3-4.3" /></svg>
      <input id="inbox-search" v-model="search" name="q" type="search" autocomplete="off"
        placeholder="Search name, phone, message…" class="input min-h-10! py-2! pl-9! text-sm!" @input="onSearch">
      <button v-if="search" type="button" aria-label="Clear search"
        class="absolute top-1/2 right-1.5 flex h-8 w-8 -translate-y-1/2 items-center justify-center rounded-full text-slate-500 hover:bg-slate-100 hover:text-slate-800"
        @click="clearSearch">✕</button>
    </div>
    <div class="mt-2 flex min-w-0 items-center gap-1.5 overflow-x-auto pb-0.5 [scrollbar-width:none] lg:mt-0 lg:flex-1 [&::-webkit-scrollbar]:hidden">
      <div class="flex shrink-0 gap-1.5" role="group" aria-label="Filter by status">
        <button v-for="f in filters" :key="f.value" type="button" :aria-pressed="filter === f.value"
          class="h-8 shrink-0 rounded-full border px-3 text-[13px] font-medium whitespace-nowrap transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600"
          :class="filter === f.value
            ? 'border-indigo-600 bg-indigo-600 text-white'
            : 'border-slate-300 bg-white text-slate-700 hover:border-indigo-300 hover:text-indigo-700'"
          @click="setFilter(f.value)">{{ f.label }}</button>
      </div>
      <span aria-hidden="true" class="h-5 w-px shrink-0 bg-slate-200"></span>
      <div class="flex shrink-0 gap-1.5" role="group" aria-label="Filter by channel">
        <button v-for="ch in channels" :key="ch.value" type="button" :aria-pressed="channel === ch.value"
          class="h-8 shrink-0 rounded-full border px-3 text-[13px] font-medium whitespace-nowrap transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600"
          :class="channel === ch.value
            ? 'border-slate-800 bg-slate-800 text-white'
            : 'border-slate-300 bg-white text-slate-600 hover:border-slate-400 hover:text-slate-900'"
          @click="setChannel(ch.value)">{{ ch.label }}</button>
      </div>
    </div>
  </div>

  <!-- Feedback: inline normally, a toast over the mobile thread so it
       never pushes the composer down -->
  <p v-if="error" role="alert" class="alert-error mt-2.5 flex flex-wrap items-center gap-2 px-3! py-2! text-[13px]!"
    :class="selected ? 'max-lg:fixed max-lg:inset-x-3 max-lg:top-[4.5rem] max-lg:z-40 max-lg:mt-0 max-lg:shadow-lg' : ''">
    <span class="min-w-0 flex-1">{{ error }}</span>
    <button type="button" class="btn-ghost btn-sm min-h-8! shrink-0" @click="load()">Retry</button>
  </p>
  <p v-if="notice" aria-live="polite" class="alert-ok mt-2.5 px-3! py-2! text-[13px]!"
    :class="selected ? 'max-lg:fixed max-lg:inset-x-3 max-lg:top-[4.5rem] max-lg:z-40 max-lg:mt-0 max-lg:shadow-lg' : ''">{{ notice }}</p>

  <div class="grid min-w-0 items-start gap-3 lg:h-[calc(100dvh-12.75rem)] lg:min-h-[24rem] lg:grid-cols-[17rem_minmax(0,1fr)] xl:grid-cols-[17.5rem_minmax(0,1fr)_16rem]"
    :class="selected ? 'mt-0 lg:mt-3' : 'mt-3'">
    <!-- Conversation list -->
    <div class="card min-w-0 p-1.5! lg:h-full lg:overflow-y-auto" :class="selected ? 'hidden lg:block' : 'block'">
      <p v-if="loading" class="empty p-6!" aria-live="polite">Loading conversations…</p>
      <div v-else-if="!conversations.length" class="empty p-6!">
        <p>{{ hasFilters ? 'No conversations match your search or filters.' : 'No conversations yet. Customer messages will appear here.' }}</p>
        <button v-if="hasFilters" type="button" class="btn-ghost btn-sm mt-3" @click="clearFilters">Clear search &amp; filters</button>
      </div>
      <template v-else>
        <ul class="min-w-0">
          <li v-for="c in conversations" :key="c.id" class="min-w-0">
            <button type="button" :aria-current="selected?.id === c.id ? 'true' : undefined"
              class="flex w-full min-w-0 items-center gap-2.5 rounded-lg px-2.5 py-2 text-left transition-colors focus-visible:outline-2 focus-visible:outline-indigo-600"
              :class="selected?.id === c.id ? 'bg-indigo-50 ring-1 ring-indigo-200' : 'hover:bg-slate-50'"
              @click="open(c)">
              <span aria-hidden="true"
                class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-indigo-100 text-xs font-semibold text-indigo-700">
                {{ initials(customerName(c)) }}</span>
              <span class="min-w-0 flex-1">
                <span class="flex min-w-0 items-center gap-1.5">
                  <strong class="min-w-0 flex-1 truncate text-sm leading-tight text-slate-900"
                    :class="c.unread_count ? 'font-bold' : 'font-semibold'">{{ customerName(c) }}</strong>
                  <span v-if="listTime(c)" class="shrink-0 text-[11px] whitespace-nowrap text-slate-400"
                    :title="when(latestOf(c)?.created_at || c.updated_at)">{{ listTime(c) }}</span>
                  <span v-if="c.unread_count" :aria-label="c.unread_count + ' unread'"
                    class="flex h-[18px] min-w-[18px] shrink-0 items-center justify-center rounded-full bg-amber-500 px-1 text-[10px] font-bold text-white tabular-nums">
                    {{ c.unread_count }}</span>
                </span>
                <span class="block truncate text-[13px] leading-snug"
                  :class="c.unread_count ? 'font-medium text-slate-800' : 'text-slate-500'">
                  {{ latestOf(c) ? previewPrefix(latestOf(c).role) + (latestOf(c).body || '') : 'No messages yet' }}</span>
                <span class="flex min-w-0 items-center gap-1 truncate text-[11px] leading-snug text-slate-400">
                  <span aria-hidden="true" class="h-1.5 w-1.5 shrink-0 rounded-full" :class="statusDot(c.status)"></span>
                  <span class="truncate capitalize">{{ statusLabel(c.status) }} · {{ channelLabel(c) }}<template v-if="c.handling_mode"> · {{ c.handling_mode === 'human' ? 'Human' : 'AI' }}</template><template v-if="orderOf(c)"> · Order #{{ orderOf(c).id }} {{ statusLabel(orderOf(c).status) }}</template><template v-if="c.assignee"> · {{ c.assignee.name }}</template></span>
                </span>
              </span>
            </button>
          </li>
        </ul>
        <button v-if="page < lastPage" type="button" class="btn-ghost btn-sm mt-1.5 w-full"
          :disabled="loadingMore" @click="load({ append: true })">
          {{ loadingMore ? 'Loading…' : 'Load more conversations' }}</button>
      </template>
    </div>

    <!-- Thread: full-height between topbar and bottom nav on mobile -->
    <div v-if="selected"
      class="card flex min-w-0 flex-col overflow-hidden p-0! max-lg:fixed max-lg:inset-x-0 max-lg:top-16 max-lg:bottom-[calc(4.0625rem+env(safe-area-inset-bottom))] max-lg:z-30 max-lg:rounded-none! max-lg:border-x-0! lg:h-full lg:min-h-0">
      <!-- Compact top bar: back · avatar · name · AI/Human toggle · order chip -->
      <div class="flex min-w-0 shrink-0 items-center gap-2 border-b border-slate-200 px-3 py-2 lg:px-4 lg:py-2.5">
        <button type="button" aria-label="Back to conversations"
          class="-ml-1.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-slate-600 transition-colors hover:bg-slate-100 hover:text-slate-900 focus-visible:outline-2 focus-visible:outline-indigo-600 lg:hidden"
          @click="back">
          <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"
            stroke-linecap="round" stroke-linejoin="round" class="h-5 w-5"><path d="m14.5 5.5-6 6.5 6 6.5" /></svg>
        </button>
        <span aria-hidden="true"
          class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-indigo-100 text-[11px] font-semibold text-indigo-700">
          {{ initials(customerName(selected)) }}</span>
        <div class="min-w-0 flex-1">
          <strong class="block truncate text-sm leading-tight text-slate-900">{{ customerName(selected) }}</strong>
          <span class="block truncate text-[11px] leading-tight text-slate-500">
            <span class="capitalize">{{ statusLabel(selected.status) }}</span> · {{ channelLabel(selected) }}<template v-if="customerPhone(selected)"><span class="hidden sm:inline"> · {{ customerPhone(selected) }}</span></template></span>
        </div>
        <div class="flex shrink-0 rounded-full bg-slate-100 p-0.5 ring-1 ring-slate-200" role="group"
          aria-label="Who handles this conversation"
          :title="handlingMode === 'human' ? 'You are handling this chat — AI replies are paused.' : 'The AI assistant replies automatically. Switch to Human to take over.'">
          <button type="button" aria-label="AI handling" :aria-pressed="handlingMode === 'ai'" :disabled="handlingSaving"
            class="h-7 rounded-full px-2.5 text-xs font-semibold transition-colors focus-visible:outline-2 focus-visible:outline-indigo-600 disabled:opacity-60"
            :class="handlingMode === 'ai' ? 'bg-indigo-600 text-white shadow-sm' : 'text-slate-600 hover:text-slate-900'"
            @click="setHandling('ai')">AI</button>
          <button type="button" aria-label="Human handling" :aria-pressed="handlingMode === 'human'" :disabled="handlingSaving"
            class="h-7 rounded-full px-2.5 text-xs font-semibold transition-colors focus-visible:outline-2 focus-visible:outline-amber-600 disabled:opacity-60"
            :class="handlingMode === 'human' ? 'bg-amber-500 text-white shadow-sm' : 'text-slate-600 hover:text-slate-900'"
            @click="setHandling('human')">Human</button>
        </div>
        <span class="sr-only" aria-live="polite">{{ handlingSaving ? 'Saving handling mode…' : '' }}</span>
        <button type="button" class="badge shrink-0 px-2.5! py-1.5! transition-colors focus-visible:outline-2 focus-visible:outline-indigo-600 xl:hidden"
          :class="primaryOrder ? orderBadge(primaryOrder.status) : 'badge-slate'"
          :aria-label="primaryOrder ? `${linkedOrders.length} linked order${linkedOrders.length === 1 ? '' : 's'}, latest #${primaryOrder.id} ${statusLabel(primaryOrder.status)} — view customer and orders` : 'View customer details'"
          @click="openSheet">
          {{ primaryOrder ? (linkedOrders.length > 1 ? `${linkedOrders.length} orders` : `Order #${primaryOrder.id}`) : 'Details' }}
          <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"
            stroke-linecap="round" stroke-linejoin="round" class="h-3 w-3"><path d="m6 9.5 6 6 6-6" /></svg>
        </button>
      </div>

      <p v-if="opening" class="grid flex-1 place-items-center p-6 text-sm text-slate-500" aria-live="polite">Loading messages…</p>
      <ul v-else-if="decoratedMessages.length" ref="threadEl"
        class="min-h-0 min-w-0 flex-1 overflow-y-auto overscroll-contain bg-slate-50/70 px-3 py-3 lg:px-4">
        <li v-for="m in decoratedMessages" :key="m.id" class="min-w-0"
          :class="m.dateLabel ? 'mt-4 first:mt-0' : m.groupStart ? 'mt-3 first:mt-0' : 'mt-0.5'">
          <div v-if="m.dateLabel" class="mb-2.5 flex items-center gap-3" aria-hidden="true">
            <span class="h-px flex-1 bg-slate-200"></span>
            <span class="rounded-full bg-white px-2.5 py-0.5 text-[11px] font-medium text-slate-500 ring-1 ring-slate-200">{{ m.dateLabel }}</span>
            <span class="h-px flex-1 bg-slate-200"></span>
          </div>
          <!-- System event: inline order card when linked to an order -->
          <div v-if="m.role === 'system' && messageOrder(m)" class="flex justify-center px-1">
            <button type="button"
              class="w-full max-w-[26rem] min-w-0 rounded-xl border border-l-4 px-3 py-2 text-left shadow-sm transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600"
              :class="orderCardClass(eventKind(m, messageOrder(m)))"
              :aria-label="`${eventTitle(eventKind(m, messageOrder(m)))} #${messageOrder(m).id}, currently ${statusLabel(messageOrder(m).status)}, total ${money(orderTotal(messageOrder(m)))}. View order details`"
              @click="openOrder(messageOrder(m))">
              <span class="flex min-w-0 items-center gap-1.5">
                <span aria-hidden="true" class="h-2 w-2 shrink-0 rounded-full"
                  :class="orderDotClass(eventKind(m, messageOrder(m)))"></span>
                <strong class="min-w-0 flex-1 truncate text-[13px] text-slate-900">
                  {{ eventTitle(eventKind(m, messageOrder(m))) }} · #{{ messageOrder(m).id }}</strong>
                <span class="badge shrink-0 px-1.5! py-0! text-[10px]! capitalize"
                  :class="orderBadge(messageOrder(m).status)">{{ statusLabel(messageOrder(m).status) }}</span>
              </span>
              <span class="mt-0.5 flex min-w-0 items-baseline justify-between gap-2">
                <span class="min-w-0 truncate text-xs text-slate-600">{{ itemsSummary(messageOrder(m)) }}</span>
                <strong v-if="orderTotal(messageOrder(m)) != null"
                  class="shrink-0 text-[13px] text-slate-900 tabular-nums">{{ money(orderTotal(messageOrder(m))) }}</strong>
              </span>
              <span class="mt-0.5 flex min-w-0 items-baseline justify-between gap-2 text-[11px] text-slate-500">
                <span class="min-w-0 truncate">{{ m.body }}<template v-if="timeOnly(m.created_at)"> · {{ timeOnly(m.created_at) }}</template></span>
                <span class="shrink-0 font-medium text-indigo-700">Details ›</span>
              </span>
            </button>
          </div>
          <div v-else-if="m.role === 'system'" class="flex justify-center px-2">
            <p class="max-w-full rounded-full bg-slate-200/70 px-2.5 py-0.5 text-center text-[11px] break-words text-slate-500">
              {{ m.body }}<template v-if="timeOnly(m.created_at)"> · {{ timeOnly(m.created_at) }}</template></p>
          </div>
          <!-- Chat message: no per-message label, tiny AI tag on a run only -->
          <div v-else class="flex min-w-0 flex-col" :class="m.role === 'merchant' ? 'items-end' : 'items-start'">
            <span v-if="m.role === 'assistant' && m.groupStart"
              class="mb-0.5 ml-1 rounded bg-violet-100 px-1 py-px text-[9px] font-bold tracking-wide text-violet-700 uppercase">AI</span>
            <div class="min-w-0 max-w-[82%] rounded-2xl px-3 py-1.5 sm:max-w-[72%]"
              :class="[
                m.role === 'merchant' ? 'bg-indigo-600 text-white'
                  : m.role === 'assistant' ? 'bg-violet-50 text-slate-800 ring-1 ring-violet-200'
                  : 'bg-white text-slate-800 ring-1 ring-slate-200',
                m.role === 'merchant'
                  ? 'rounded-br-md' + (m.groupStart ? '' : ' rounded-tr-md')
                  : 'rounded-bl-md' + (m.groupStart ? '' : ' rounded-tl-md'),
              ]">
              <span class="sr-only">{{ roleLabel(m.role) }}:</span>
              <p class="text-sm leading-snug break-words whitespace-pre-wrap">{{ m.body }}</p>
            </div>
            <span v-if="m.groupEnd && (timeOnly(m.created_at) || m.delivery_status)"
              class="mt-0.5 text-[10px] leading-none text-slate-400 tabular-nums"
              :class="m.role === 'merchant' ? 'mr-1' : 'ml-1'"
              :title="when(m.created_at)">
              {{ timeOnly(m.created_at) }}<template v-if="m.delivery_status"> · {{ m.delivery_status }}</template></span>
          </div>
        </li>
      </ul>
      <p v-else class="grid flex-1 place-items-center bg-slate-50/70 p-6 text-sm text-slate-500">No messages in this conversation yet.</p>

      <!-- Sticky order bar above the composer (below xl, where there is no
           right panel): latest linked order, tap for details + actions -->
      <button v-if="primaryOrder" type="button"
        class="flex min-w-0 shrink-0 items-center gap-2 border-t border-slate-200 bg-white px-3 py-2 text-left transition-colors hover:bg-slate-50 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-indigo-600 xl:hidden"
        :aria-label="`Order #${primaryOrder.id}, ${statusLabel(primaryOrder.status)}, total ${money(orderTotal(primaryOrder))}${linkedOrders.length > 1 ? `, ${linkedOrders.length} linked orders` : ''}. View order details`"
        @click="openOrder(primaryOrder)">
        <span aria-hidden="true" class="h-2 w-2 shrink-0 rounded-full" :class="orderDotClass(primaryOrder.status)"></span>
        <span class="min-w-0 flex-1">
          <span class="flex min-w-0 items-center gap-1.5">
            <strong class="shrink-0 text-[13px] text-slate-900">Order #{{ primaryOrder.id }}</strong>
            <span class="badge shrink-0 px-1.5! py-0! text-[10px]! capitalize"
              :class="orderBadge(primaryOrder.status)">{{ statusLabel(primaryOrder.status) }}</span>
            <span v-if="linkedOrders.length > 1" class="shrink-0 text-[11px] text-slate-400">
              +{{ linkedOrders.length - 1 }} more</span>
          </span>
          <span class="block truncate text-[11px] leading-tight text-slate-500">{{ itemsSummary(primaryOrder) }}</span>
        </span>
        <strong v-if="orderTotal(primaryOrder) != null"
          class="shrink-0 text-sm text-slate-900 tabular-nums">{{ money(orderTotal(primaryOrder)) }}</strong>
        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"
          stroke-linecap="round" stroke-linejoin="round" class="h-4 w-4 shrink-0 text-slate-400"><path d="m9 6 6 6-6 6" /></svg>
      </button>

      <!-- Composer, directly above the bottom nav on mobile -->
      <div class="shrink-0 border-t border-slate-200 bg-white px-2.5 py-2 lg:px-3.5 lg:py-2.5">
        <p v-if="selected.status === 'closed'" class="mb-1.5 px-1 text-xs text-slate-500">
          This conversation is closed — reopen it from the customer panel before replying.</p>
        <form class="flex min-w-0 items-end gap-2" @submit.prevent="sendReply">
          <label class="sr-only" for="inbox-reply">Reply as merchant</label>
          <textarea id="inbox-reply" ref="replyEl" v-model="reply.body" name="reply" rows="1" autocomplete="off" required
            :disabled="selected.status === 'closed'"
            placeholder="Reply as merchant…" title="Enter to send, Shift+Enter for a new line"
            class="input max-h-28 min-h-10! min-w-0 flex-1 resize-none rounded-2xl! px-3.5! py-2! text-sm! leading-snug"
            @keydown="onReplyKeydown" @input="autoGrow"></textarea>
          <button class="btn-primary min-h-10! shrink-0 rounded-full! px-4! py-2! text-sm!"
            :disabled="sending || selected.status === 'closed' || !reply.body.trim()">
            {{ sending ? 'Sending…' : 'Send' }}</button>
        </form>
      </div>
    </div>
    <p v-else class="empty hidden p-10! lg:block">Select a conversation to read and reply.</p>

    <!-- Customer + order panel: right column on xl, bottom sheet below xl -->
    <template v-if="selected">
      <div v-if="sheetOpen" class="fixed inset-0 z-50 bg-slate-900/50 xl:hidden" aria-hidden="true" @click="closeSheet"></div>
      <aside aria-label="Customer and order"
        class="card min-w-0 overscroll-contain p-4! lg:max-h-full lg:overflow-y-auto"
        :class="sheetOpen
          ? 'fixed inset-x-0 bottom-0 z-50 max-h-[86dvh] overflow-y-auto rounded-b-none! rounded-t-3xl! pt-2.5! pb-[max(1rem,env(safe-area-inset-bottom))]! shadow-2xl xl:static xl:z-auto xl:max-h-full xl:rounded-2xl! xl:pt-4! xl:shadow-sm'
          : 'hidden xl:block'">
        <div aria-hidden="true" class="mx-auto mb-2 h-1.5 w-10 rounded-full bg-slate-200 xl:hidden"></div>
        <div class="flex min-w-0 items-center gap-2.5">
          <span aria-hidden="true"
            class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-indigo-100 text-xs font-semibold text-indigo-700">
            {{ initials(customerName(selected)) }}</span>
          <div class="min-w-0 flex-1">
            <p class="truncate text-sm font-semibold leading-tight text-slate-900">{{ customerName(selected) }}</p>
            <p class="truncate text-[11px] leading-tight text-slate-500">{{ channelLabel(selected) }} · Conversation #{{ selected.id }}</p>
          </div>
          <button ref="sheetCloseEl" type="button" aria-label="Close customer and order panel"
            class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-slate-500 transition-colors hover:bg-slate-100 hover:text-slate-900 focus-visible:outline-2 focus-visible:outline-indigo-600 xl:hidden"
            @click="closeSheet">
            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"
              stroke-linecap="round" class="h-4.5 w-4.5"><path d="M6 6l12 12M18 6L6 18" /></svg>
          </button>
        </div>
        <dl class="mt-3 space-y-1.5 text-sm">
          <div v-if="customerPhone(selected)" class="flex min-w-0 items-center justify-between gap-2">
            <dt class="shrink-0 text-slate-500">Phone</dt>
            <dd class="min-w-0 truncate"><a class="font-medium break-all text-indigo-700 hover:underline"
              :href="'tel:' + customerPhone(selected)">{{ customerPhone(selected) }}</a></dd>
          </div>
          <div v-if="customerAddress(selected)" class="flex min-w-0 items-start justify-between gap-3">
            <dt class="shrink-0 text-slate-500">Address</dt>
            <dd class="min-w-0 text-right font-medium break-words text-slate-800">{{ customerAddress(selected) }}</dd>
          </div>
          <div class="flex min-w-0 items-center justify-between gap-2">
            <dt class="text-slate-500">Handling</dt>
            <dd><span class="badge px-2! py-0.5! text-[11px]!" :class="handlingMode === 'human' ? 'badge-amber' : 'badge-indigo'">
              {{ handlingMode === 'human' ? 'Human' : 'AI' }}</span></dd>
          </div>
          <div class="flex min-w-0 items-center justify-between gap-2">
            <dt class="text-slate-500">Status</dt>
            <dd><span class="badge px-2! py-0.5! text-[11px]! capitalize" :class="statusBadge(selected.status)">{{ statusLabel(selected.status) }}</span></dd>
          </div>
          <div class="flex min-w-0 items-center justify-between gap-2">
            <dt class="text-slate-500">Assignee</dt>
            <dd class="min-w-0 truncate font-medium text-slate-800">{{ selected.assignee?.name || 'Unassigned' }}</dd>
          </div>
          <div v-if="when(selected.updated_at)" class="flex min-w-0 items-center justify-between gap-2">
            <dt class="text-slate-500">Updated</dt>
            <dd class="min-w-0 truncate text-slate-800">{{ when(selected.updated_at) }}</dd>
          </div>
        </dl>

        <!-- Linked orders: every order from this conversation, newest first -->
        <div class="mt-3.5 border-t border-slate-200 pt-3.5">
          <div class="flex min-w-0 items-center justify-between gap-2">
            <h3 class="text-[11px] font-semibold tracking-wider text-slate-500 uppercase">Linked orders</h3>
            <span v-if="linkedOrders.length" class="text-[11px] text-slate-400 tabular-nums">{{ linkedOrders.length }}</span>
          </div>
          <p v-if="!linkedOrders.length" class="mt-1.5 text-sm text-slate-500">No orders in this conversation yet.</p>
          <ul v-else class="mt-2 min-w-0 space-y-2">
            <li v-for="o in linkedOrders" :key="o.id"
              class="min-w-0 rounded-xl border border-slate-200 bg-white shadow-sm">
              <button type="button"
                class="block w-full min-w-0 rounded-t-xl px-2.5 py-2 text-left transition-colors hover:bg-slate-50 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-indigo-600"
                :class="o.status === 'pending' ? '' : 'rounded-b-xl'"
                :aria-label="`Order #${o.id}, ${statusLabel(o.status)}, total ${money(orderTotal(o))}. View order details`"
                @click="openOrder(o)">
                <span class="flex min-w-0 items-center gap-1.5">
                  <span aria-hidden="true" class="h-2 w-2 shrink-0 rounded-full" :class="orderDotClass(o.status)"></span>
                  <strong class="shrink-0 text-[13px] text-slate-900">#{{ o.id }}</strong>
                  <span class="badge shrink-0 px-1.5! py-0! text-[10px]! capitalize"
                    :class="orderBadge(o.status)">{{ statusLabel(o.status) }}</span>
                  <span v-if="when(o.created_at)" class="min-w-0 flex-1 truncate text-right text-[11px] text-slate-400">{{ when(o.created_at) }}</span>
                </span>
                <span class="mt-0.5 flex min-w-0 items-baseline justify-between gap-2">
                  <span class="min-w-0 truncate text-xs text-slate-600">{{ itemsSummary(o) }}</span>
                  <strong v-if="orderTotal(o) != null"
                    class="shrink-0 text-[13px] text-slate-900 tabular-nums">{{ money(orderTotal(o)) }}</strong>
                </span>
              </button>
              <div v-if="o.status === 'pending'" class="border-t border-slate-100 px-2.5 py-2">
                <p v-if="confirmBlocked(o)" class="mb-1.5 text-[11px] text-amber-600">
                  Confirm unlocks after the customer confirms.</p>
                <div v-if="cancelArmId !== o.id" class="flex gap-1.5">
                  <button type="button" class="btn-danger min-h-8! flex-1 px-2! py-1! text-xs!"
                    :disabled="!!orderBusy" @click="cancelArmId = o.id">Cancel</button>
                  <button type="button" class="btn-primary min-h-8! flex-[2] px-2! py-1! text-xs!"
                    :disabled="!!orderBusy || confirmBlocked(o)" @click="setOrderStatus(o, 'confirmed')">
                    {{ orderBusy === `${o.id}:confirmed` ? 'Confirming…' : 'Confirm order' }}</button>
                </div>
                <div v-else class="flex items-center gap-1.5">
                  <span class="min-w-0 flex-1 text-xs font-medium text-slate-700">Cancel #{{ o.id }}?</span>
                  <button type="button" class="btn-ghost min-h-8! px-2! py-1! text-xs!"
                    :disabled="!!orderBusy" @click="cancelArmId = null">Keep</button>
                  <button type="button" class="btn-danger min-h-8! px-2! py-1! text-xs!"
                    :disabled="!!orderBusy" @click="setOrderStatus(o, 'cancelled')">
                    {{ orderBusy === `${o.id}:cancelled` ? 'Cancelling…' : 'Yes, cancel' }}</button>
                </div>
              </div>
            </li>
          </ul>
        </div>

        <!-- Status / assign controls -->
        <div class="mt-3.5 grid grid-cols-2 gap-2.5 border-t border-slate-200 pt-3.5 xl:grid-cols-1">
          <div class="min-w-0">
            <label class="label mb-1! text-xs!" for="inbox-status">Conversation status</label>
            <select id="inbox-status" :value="selected.status" name="status" class="input min-h-10! w-full py-2! text-sm!"
              @change="setStatus($event.target.value)">
              <option value="open">Open</option>
              <option value="waiting_merchant">Waiting merchant</option>
              <option value="waiting_customer">Waiting customer</option>
              <option value="closed">Closed</option>
            </select>
          </div>
          <div class="min-w-0">
            <label class="label mb-1! text-xs!" for="inbox-assignee">Assignee</label>
            <select id="inbox-assignee" :value="selected.assigned_user_id || ''" name="assignee" class="input min-h-10! w-full py-2! text-sm!"
              @change="assign($event.target.value)">
              <option value="">Unassigned</option>
              <option v-for="m in members" :key="m.id" :value="m.id">{{ m.name }}</option>
            </select>
          </div>
        </div>
      </aside>
    </template>
    <aside v-else class="card hidden min-w-0 p-4! xl:block" aria-label="Customer and order">
      <h3 class="text-[11px] font-semibold tracking-wider text-slate-500 uppercase">Customer &amp; order</h3>
      <p class="mt-1.5 text-sm text-slate-500">Customer details and linked orders will appear here.</p>
    </aside>
  </div>
  <!-- Order details: bottom sheet on mobile, right drawer on desktop -->
  <Teleport to="body">
    <div v-if="detailOrder" class="fixed inset-0 z-[60]">
      <div class="absolute inset-0 bg-slate-900/50" aria-hidden="true" @click="closeOrder"></div>
      <div role="dialog" aria-modal="true" :aria-label="`Order #${detailOrder.id} details`"
        class="absolute inset-x-0 bottom-0 flex max-h-[88dvh] min-w-0 flex-col rounded-t-3xl bg-white shadow-2xl
               sm:inset-x-auto sm:top-0 sm:right-0 sm:bottom-0 sm:max-h-none sm:w-[24rem] sm:max-w-[92vw] sm:rounded-none">
        <div aria-hidden="true" class="mx-auto mt-2 h-1.5 w-10 shrink-0 rounded-full bg-slate-200 sm:hidden"></div>
        <header class="flex min-w-0 shrink-0 items-center gap-2 border-b border-slate-100 px-4 py-3">
          <span aria-hidden="true" class="h-2.5 w-2.5 shrink-0 rounded-full" :class="orderDotClass(detailOrder.status)"></span>
          <div class="min-w-0 flex-1">
            <h3 class="truncate text-base leading-tight font-bold text-slate-900">Order #{{ detailOrder.id }}</h3>
            <p v-if="when(detailOrder.created_at)" class="truncate text-[11px] text-slate-500">{{ when(detailOrder.created_at) }}</p>
          </div>
          <span class="badge shrink-0 px-2! py-0.5! text-[11px]! capitalize"
            :class="orderBadge(detailOrder.status)">{{ statusLabel(detailOrder.status) }}</span>
          <button ref="detailCloseEl" type="button" aria-label="Close order details"
            class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-slate-500 transition-colors hover:bg-slate-100 hover:text-slate-900 focus-visible:outline-2 focus-visible:outline-indigo-600"
            @click="closeOrder">
            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"
              stroke-linecap="round" class="h-4.5 w-4.5"><path d="M6 6l12 12M18 6L6 18" /></svg>
          </button>
        </header>

        <div class="min-h-0 min-w-0 flex-1 overflow-y-auto overscroll-contain px-4 py-3">
          <p v-if="detailError" role="alert" class="alert-error mb-3 px-3! py-2! text-[13px]!">{{ detailError }}</p>
          <p v-if="detailNotice" aria-live="polite" class="alert-ok mb-3 px-3! py-2! text-[13px]!">{{ detailNotice }}</p>

          <section aria-label="Customer">
            <p class="truncate text-sm font-semibold text-slate-900">
              {{ detailOrder.customer_name || customerName(selected) }}</p>
            <p v-if="detailOrder.customer_phone || customerPhone(selected)" class="mt-0.5 text-sm">
              <a class="break-all text-indigo-700 hover:underline"
                :href="'tel:' + (detailOrder.customer_phone || customerPhone(selected))">
                {{ detailOrder.customer_phone || customerPhone(selected) }}</a></p>
            <p v-if="detailOrder.delivery_address || customerAddress(selected)"
              class="mt-0.5 text-[13px] break-words text-slate-600">
              {{ detailOrder.delivery_address || customerAddress(selected) }}</p>
            <p v-if="detailOrder.status === 'pending'" class="mt-1 text-xs"
              :class="confirmBlocked(detailOrder) ? 'text-amber-600' : 'text-emerald-600'">
              {{ confirmBlocked(detailOrder)
                ? 'Awaiting customer confirmation — confirm unlocks after they confirm.'
                : 'Customer confirmed this order.' }}</p>
          </section>

          <section aria-label="Items" class="mt-4">
            <h4 class="text-[11px] font-semibold tracking-wider text-slate-500 uppercase">
              Items<template v-if="itemCount(detailOrder)"> · {{ itemCount(detailOrder) }}</template></h4>
            <ul v-if="detailOrder.items?.length" class="mt-1.5 min-w-0 space-y-1.5 text-sm text-slate-700">
              <li v-for="(i, idx) in detailOrder.items" :key="i.id ?? idx"
                class="flex min-w-0 justify-between gap-2">
                <span class="min-w-0 break-words">{{ itemName(i) }} × {{ itemQty(i) }}
                  <span v-if="i.unit_price != null" class="text-xs text-slate-400 tabular-nums">
                    ({{ money(i.unit_price) }} each)</span></span>
                <span v-if="itemTotal(i) != null" class="shrink-0 tabular-nums">{{ money(itemTotal(i)) }}</span>
              </li>
            </ul>
            <p v-else class="mt-1.5 text-sm text-slate-500">No items listed.</p>
            <dl class="mt-2.5 space-y-1 border-t border-slate-100 pt-2.5 text-sm text-slate-600">
              <div v-if="detailOrder.subtotal != null" class="flex min-w-0 flex-wrap justify-between gap-2">
                <dt>Subtotal</dt><dd class="tabular-nums">{{ money(detailOrder.subtotal) }}</dd></div>
              <div v-if="Number(detailOrder.discount) > 0" class="flex min-w-0 flex-wrap justify-between gap-2">
                <dt>Discount</dt><dd class="tabular-nums">-{{ money(detailOrder.discount) }}</dd></div>
              <div v-if="detailOrder.delivery_charge != null" class="flex min-w-0 flex-wrap justify-between gap-2">
                <dt>Delivery charge</dt><dd class="tabular-nums">{{ money(detailOrder.delivery_charge) }}</dd></div>
              <div v-if="Number(detailOrder.cod_fee) > 0" class="flex min-w-0 flex-wrap justify-between gap-2">
                <dt>COD fee</dt><dd class="tabular-nums">{{ money(detailOrder.cod_fee) }}</dd></div>
              <div v-if="orderTotal(detailOrder) != null"
                class="flex min-w-0 flex-wrap justify-between gap-2 font-semibold text-slate-900">
                <dt>Grand total</dt><dd class="tabular-nums">{{ money(orderTotal(detailOrder)) }}</dd></div>
              <div v-if="detailOrder.due_amount != null" class="flex min-w-0 flex-wrap justify-between gap-2 font-semibold text-slate-900">
                <dt>Due<template v-if="detailOrder.payment_method"> ({{ String(detailOrder.payment_method).toUpperCase() }})</template></dt>
                <dd class="tabular-nums">{{ money(detailOrder.due_amount) }}</dd></div>
              <div v-else-if="detailOrder.payment_method" class="flex min-w-0 flex-wrap justify-between gap-2">
                <dt>Payment</dt><dd class="uppercase">{{ detailOrder.payment_method }}</dd></div>
            </dl>
          </section>

          <section aria-label="Order timeline" class="mt-4">
            <h4 class="text-[11px] font-semibold tracking-wider text-slate-500 uppercase">Timeline</h4>
            <ol v-if="timelineOf(detailOrder).length" class="mt-2 min-w-0">
              <li v-for="(t, idx) in timelineOf(detailOrder)" :key="idx" class="relative flex min-w-0 gap-2.5 pb-3 last:pb-0">
                <span v-if="idx < timelineOf(detailOrder).length - 1" aria-hidden="true"
                  class="absolute top-3 left-[3.5px] h-full w-px bg-slate-200"></span>
                <span aria-hidden="true" class="relative mt-1 h-2 w-2 shrink-0 rounded-full ring-2 ring-white"
                  :class="orderDotClass(timelineKind(t, detailOrder))"></span>
                <span class="min-w-0 flex-1">
                  <span class="block text-[13px] leading-snug break-words text-slate-800">
                    {{ t.body || eventTitle(timelineKind(t, detailOrder)) }}</span>
                  <span v-if="when(t.created_at)" class="block text-[11px] text-slate-400">{{ when(t.created_at) }}</span>
                </span>
              </li>
            </ol>
            <p v-else class="mt-1.5 text-sm text-slate-500">No timeline events yet.</p>
          </section>
        </div>

        <footer class="shrink-0 border-t border-slate-100 px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
          <template v-if="detailOrder.status === 'pending' && cancelArmId !== detailOrder.id">
            <div class="flex gap-2">
              <button type="button" class="btn-danger min-h-10! flex-1"
                :disabled="!!orderBusy" @click="cancelArmId = detailOrder.id">Cancel order</button>
              <button type="button" class="btn-primary min-h-10! flex-[2]"
                :disabled="!!orderBusy || confirmBlocked(detailOrder)"
                @click="setOrderStatus(detailOrder, 'confirmed')">
                {{ orderBusy === `${detailOrder.id}:confirmed` ? 'Confirming…' : 'Confirm order' }}</button>
            </div>
          </template>
          <template v-else-if="detailOrder.status === 'pending'">
            <p class="mb-2 text-sm font-medium text-slate-800">Cancel order #{{ detailOrder.id }}?</p>
            <div class="flex gap-2">
              <button type="button" class="btn-ghost min-h-10! flex-1"
                :disabled="!!orderBusy" @click="cancelArmId = null">Keep order</button>
              <button type="button" class="btn-danger min-h-10! flex-1"
                :disabled="!!orderBusy" @click="setOrderStatus(detailOrder, 'cancelled')">
                {{ orderBusy === `${detailOrder.id}:cancelled` ? 'Cancelling…' : 'Yes, cancel' }}</button>
            </div>
          </template>
          <p v-else class="text-center text-[13px] text-slate-500">
            This order is {{ statusLabel(detailOrder.status) }} — no further action here.</p>
        </footer>
      </div>
    </div>
  </Teleport>
</section>
</template>
