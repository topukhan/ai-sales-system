<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const orders = ref([]);
const error = ref('');
const notice = ref('');
const loading = ref(true);
const selectedId = ref(null);
const busy = ref(''); // '' | 'confirmed' | 'cancelled'
const confirmCancel = ref(false);
const drawerError = ref('');
const drawerNotice = ref('');
const panelRef = ref(null);
const closeRef = ref(null);
let lastTrigger = null;

const csrf = document.querySelector('meta[name=csrf-token]').content;
const selected = computed(() => orders.value.find((o) => o.id === selectedId.value) || null);
const summary = computed(() => [
  { label: 'Total', value: orders.value.length, dot: 'bg-indigo-500' },
  { label: 'Pending', value: orders.value.filter((o) => o.status === 'pending').length, dot: 'bg-amber-500' },
  { label: 'Confirmed', value: orders.value.filter((o) => o.status === 'confirmed').length, dot: 'bg-emerald-500' },
  { label: 'Cancelled', value: orders.value.filter((o) => o.status === 'cancelled').length, dot: 'bg-red-500' },
]);

function statusBadge(s) {
  return { pending: 'badge-amber', confirmed: 'badge-green', cancelled: 'badge-red' }[s] || 'badge-slate';
}
function itemCount(o) { return (o.items || []).reduce((n, i) => n + Number(i.quantity || 0), 0); }
function itemsSummary(o) {
  const items = o.items || [];
  if (!items.length) return 'No items';
  const first = `${items[0].name} × ${items[0].quantity}`;
  return items.length > 1 ? `${first} +${items.length - 1} more` : first;
}
function formatDate(value) {
  if (!value) return '';
  const d = new Date(value);
  if (Number.isNaN(d.getTime())) return '';
  return new Intl.DateTimeFormat(undefined, {
    day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit',
  }).format(d);
}
function paymentLabel(o) {
  if (!o.payment_method) return 'Not specified';
  return o.payment_method === 'cod' ? 'Cash on delivery (COD)' : o.payment_method.toUpperCase();
}

async function load() {
  loading.value = true;
  try {
    const res = await fetch('/inbox/orders', { headers: { Accept: 'application/json' } });
    if (!res.ok) throw new Error();
    orders.value = (await res.json()).data || [];
    error.value = '';
  } catch { error.value = 'Could not load orders.'; }
  loading.value = false;
}

async function openOrder(order, event) {
  lastTrigger = event?.currentTarget || null;
  selectedId.value = order.id;
  confirmCancel.value = false;
  drawerError.value = '';
  drawerNotice.value = '';
  await nextTick();
  closeRef.value?.focus();
}
function closeOrder() {
  selectedId.value = null;
  confirmCancel.value = false;
  lastTrigger?.focus?.();
  lastTrigger = null;
}
function onKeydown(e) {
  if (!selected.value) return;
  if (e.key === 'Escape') { closeOrder(); return; }
  if (e.key !== 'Tab' || !panelRef.value) return;
  const focusable = [...panelRef.value.querySelectorAll('button:not([disabled]), a[href]')]
    .filter((el) => el.offsetParent !== null);
  if (!focusable.length) return;
  const first = focusable[0];
  const last = focusable[focusable.length - 1];
  if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
  else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
}
watch(selected, (o) => { document.body.style.overflow = o ? 'hidden' : ''; });

async function setStatus(order, status) {
  if (busy.value) return;
  busy.value = status;
  error.value = ''; notice.value = '';
  drawerError.value = ''; drawerNotice.value = '';
  try {
    const res = await fetch('/inbox/orders/' + order.id + '/status', {
      method: 'PATCH',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
      body: JSON.stringify({ status }),
    });
    if (!res.ok) {
      const d = await res.json().catch(() => ({}));
      drawerError.value = d.errors?.status?.[0] || 'Could not update order. Try again.';
      return;
    }
    confirmCancel.value = false;
    drawerNotice.value = status === 'confirmed' ? 'Order confirmed.' : 'Order cancelled.';
    notice.value = drawerNotice.value;
    await load();
  } catch {
    drawerError.value = 'Could not update order. Check your connection and try again.';
  } finally { busy.value = ''; }
}

onMounted(() => { load(); document.addEventListener('keydown', onKeydown); });
onBeforeUnmount(() => {
  document.removeEventListener('keydown', onKeydown);
  document.body.style.overflow = '';
});
</script>

<template>
<section aria-label="Orders" class="min-w-0">
  <div class="flex flex-wrap items-center justify-between gap-2">
    <div class="min-w-0">
      <h2 class="section-title">Orders</h2>
      <p class="page-sub section-sub">Tap an order for details. Confirm or cancel pending ones.</p>
    </div>
    <button type="button" class="btn-ghost btn-sm shrink-0" :disabled="loading" @click="load">
      {{ loading ? 'Refreshing…' : 'Refresh' }}
    </button>
  </div>

  <p v-if="error" role="alert" class="alert-error mt-3 flex flex-wrap items-center justify-between gap-2">
    <span>{{ error }}</span>
    <button type="button" class="btn-ghost btn-sm" @click="load">Retry</button>
  </p>
  <p v-if="notice && !selected" aria-live="polite" class="alert-ok mt-3">{{ notice }}</p>

  <!-- Compact summary strip -->
  <dl class="card mt-3 grid grid-cols-4 divide-x divide-slate-100 p-0!">
    <div v-for="s in summary" :key="s.label"
      class="flex min-w-0 flex-col px-2 py-2.5 text-center sm:px-4 sm:text-left">
      <dt class="order-2 flex items-center justify-center gap-1.5 truncate text-xs text-slate-500 sm:justify-start">
        <span class="h-1.5 w-1.5 shrink-0 rounded-full" :class="s.dot" aria-hidden="true"></span>{{ s.label }}
      </dt>
      <dd class="order-1 text-lg leading-6 font-bold text-slate-900 tabular-nums">{{ s.value }}</dd>
    </div>
  </dl>

  <p v-if="loading && !orders.length" class="empty mt-3">Loading orders…</p>
  <p v-else-if="!orders.length && !error" class="empty mt-3">
    No orders yet. Orders from customer conversations will appear here.
  </p>

  <!-- Compact order rows -->
  <ul v-else class="card mt-3 divide-y divide-slate-100 overflow-hidden p-0!">
    <li v-for="o in orders" :key="o.id">
      <button type="button" class="order-row" :aria-haspopup="'dialog'"
        :aria-label="`Order ${o.id}, ${o.customer_name || 'unknown customer'}, ${o.status}, total ${o.grand_total ?? o.total}. View details`"
        @click="openOrder(o, $event)">
        <span class="cell-id min-w-0">
          <strong class="text-slate-900">#{{ o.id }}</strong>
          <span v-if="formatDate(o.created_at)" class="date text-xs whitespace-nowrap text-slate-400">{{ formatDate(o.created_at) }}</span>
        </span>
        <span class="cell-customer min-w-0">
          <span class="block truncate font-medium text-slate-800">{{ o.customer_name || '—' }}</span>
          <span v-if="o.customer_phone" class="phone block truncate text-xs text-slate-500">{{ o.customer_phone }}</span>
        </span>
        <span class="cell-items min-w-0">
          <span class="block truncate text-slate-600">{{ itemsSummary(o) }}<span
            v-if="formatDate(o.created_at)" class="text-slate-400 md:hidden"> · {{ formatDate(o.created_at) }}</span></span>
          <span class="count block text-xs text-slate-400 tabular-nums">
            {{ itemCount(o) }} item{{ itemCount(o) === 1 ? '' : 's' }}
          </span>
        </span>
        <span class="cell-total font-semibold whitespace-nowrap text-slate-900 tabular-nums">
          {{ o.grand_total ?? o.total }}
        </span>
        <span class="cell-status"><span class="badge capitalize" :class="statusBadge(o.status)">{{ o.status }}</span></span>
        <span class="cell-chev text-slate-300" aria-hidden="true">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
            stroke-linecap="round" stroke-linejoin="round"><path d="m9 6 6 6-6 6" /></svg>
        </span>
      </button>
    </li>
  </ul>

  <!-- Detail drawer: right on desktop, bottom sheet on mobile -->
  <Teleport to="body">
    <Transition name="drawer">
      <div v-if="selected" class="fixed inset-0 z-50">
        <div class="drawer-backdrop absolute inset-0 bg-slate-900/45" @click="closeOrder"></div>
        <div ref="panelRef" role="dialog" aria-modal="true" aria-labelledby="order-drawer-title"
          class="drawer-panel absolute inset-x-0 bottom-0 flex max-h-[92dvh] flex-col rounded-t-2xl bg-white shadow-2xl
                 sm:inset-x-auto sm:top-0 sm:right-0 sm:bottom-0 sm:max-h-none sm:w-[26rem] sm:max-w-[92vw] sm:rounded-none">
          <div class="mx-auto mt-2 h-1 w-10 shrink-0 rounded-full bg-slate-200 sm:hidden" aria-hidden="true"></div>

          <header class="flex shrink-0 items-start gap-3 border-b border-slate-100 px-5 py-4">
            <div class="min-w-0 flex-1">
              <h3 id="order-drawer-title" class="truncate text-lg font-bold text-slate-900">
                Order #{{ selected.id }}
              </h3>
              <p v-if="formatDate(selected.created_at)" class="text-xs text-slate-500">
                {{ formatDate(selected.created_at) }}
              </p>
            </div>
            <span class="badge mt-1 capitalize" :class="statusBadge(selected.status)">{{ selected.status }}</span>
            <button ref="closeRef" type="button" aria-label="Close order details"
              class="btn-ghost btn-sm -mr-1 shrink-0 px-2.5!" @click="closeOrder">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12" /></svg>
            </button>
          </header>

          <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-5 py-4">
            <p v-if="drawerError" role="alert" class="alert-error mb-4">{{ drawerError }}</p>
            <p v-if="drawerNotice" aria-live="polite" class="alert-ok mb-4">{{ drawerNotice }}</p>

            <section aria-label="Items">
              <h4 class="drawer-label">Items</h4>
              <ul v-if="(selected.items || []).length" class="divide-y divide-slate-50">
                <li v-for="i in selected.items" :key="i.id"
                  class="flex min-w-0 items-baseline justify-between gap-3 py-2 text-sm">
                  <span class="min-w-0">
                    <span class="block break-words font-medium text-slate-800">{{ i.name }}</span>
                    <span class="text-xs text-slate-500 tabular-nums">
                      {{ i.unit_price }} × {{ i.quantity }}
                    </span>
                  </span>
                  <span class="shrink-0 font-medium text-slate-900 tabular-nums">{{ i.line_total }}</span>
                </li>
              </ul>
              <p v-else class="py-1 text-sm text-slate-500">No items.</p>
            </section>

            <section aria-label="Customer" class="mt-5">
              <h4 class="drawer-label">Customer</h4>
              <p class="text-sm font-medium break-words text-slate-800">{{ selected.customer_name || '—' }}</p>
              <p v-if="selected.customer_phone" class="mt-0.5 text-sm break-words text-slate-600">
                <a class="text-indigo-600 hover:underline" :href="`tel:${selected.customer_phone}`">
                  {{ selected.customer_phone }}
                </a>
              </p>
              <p class="mt-1 text-xs" :class="selected.customer_confirmed_at ? 'text-emerald-600' : 'text-amber-600'">
                {{ selected.customer_confirmed_at ? 'Customer confirmed this order' : 'Awaiting customer confirmation' }}
              </p>
            </section>

            <section v-if="selected.delivery_address" aria-label="Delivery address" class="mt-5">
              <h4 class="drawer-label">Delivery address</h4>
              <p class="text-sm break-words whitespace-pre-line text-slate-700">{{ selected.delivery_address }}</p>
            </section>

            <section aria-label="Totals" class="mt-5">
              <h4 class="drawer-label">Totals</h4>
              <dl v-if="selected.grand_total !== undefined && selected.grand_total !== null"
                class="space-y-1.5 text-sm text-slate-600">
                <div class="flex justify-between gap-3"><dt>Subtotal</dt>
                  <dd class="tabular-nums">{{ selected.subtotal }}</dd></div>
                <div v-if="Number(selected.discount) > 0" class="flex justify-between gap-3">
                  <dt>Discount</dt><dd class="tabular-nums">-{{ selected.discount }}</dd></div>
                <div class="flex justify-between gap-3">
                  <dt class="min-w-0 break-words">
                    Delivery<template v-if="selected.delivery_zone_name"> ({{ selected.delivery_zone_name }})</template>
                  </dt>
                  <dd class="shrink-0 tabular-nums">{{ selected.delivery_charge }}</dd></div>
                <div v-if="Number(selected.cod_fee) > 0" class="flex justify-between gap-3">
                  <dt>COD fee</dt><dd class="tabular-nums">{{ selected.cod_fee }}</dd></div>
                <div class="flex justify-between gap-3 border-t border-slate-100 pt-2 font-semibold text-slate-900">
                  <dt>Grand total</dt><dd class="tabular-nums">{{ selected.grand_total }}</dd></div>
              </dl>
              <div v-else class="flex justify-between gap-3 text-sm font-semibold text-slate-900">
                <span>Total</span><span class="tabular-nums">{{ selected.total }}</span>
              </div>
            </section>

            <section aria-label="Payment" class="mt-5">
              <h4 class="drawer-label">Payment</h4>
              <dl class="space-y-1.5 text-sm text-slate-600">
                <div class="flex justify-between gap-3"><dt>Method</dt>
                  <dd class="text-right font-medium text-slate-800">{{ paymentLabel(selected) }}</dd></div>
                <div v-if="Number(selected.advance_paid) > 0" class="flex justify-between gap-3">
                  <dt>Advance paid</dt><dd class="tabular-nums">{{ selected.advance_paid }}</dd></div>
                <div v-if="selected.due_amount !== undefined && selected.due_amount !== null"
                  class="flex justify-between gap-3 font-semibold text-slate-900">
                  <dt>Due</dt><dd class="tabular-nums">{{ selected.due_amount }}</dd></div>
              </dl>
            </section>
          </div>

          <footer class="shrink-0 border-t border-slate-100 px-5 pt-3 pb-[max(1rem,env(safe-area-inset-bottom))]">
            <template v-if="selected.status === 'pending' && !confirmCancel">
              <p v-if="!selected.customer_confirmed_at" class="mb-2 text-xs text-amber-600">
                Confirm unlocks after the customer confirms.
              </p>
              <div class="flex gap-2">
                <button type="button" class="btn-danger flex-1" :disabled="!!busy"
                  @click="confirmCancel = true">Cancel order</button>
                <button type="button" class="btn-primary flex-[2]" :disabled="!!busy || !selected.customer_confirmed_at"
                  @click="setStatus(selected, 'confirmed')">
                  {{ busy === 'confirmed' ? 'Confirming…' : 'Confirm order' }}
                </button>
              </div>
            </template>
            <template v-else-if="selected.status === 'pending' && confirmCancel">
              <p class="mb-2 text-sm font-medium text-slate-800">Cancel this order?</p>
              <div class="flex gap-2">
                <button type="button" class="btn-ghost flex-1" :disabled="!!busy"
                  @click="confirmCancel = false">Keep order</button>
                <button type="button" class="btn-danger flex-1" :disabled="!!busy"
                  @click="setStatus(selected, 'cancelled')">
                  {{ busy === 'cancelled' ? 'Cancelling…' : 'Yes, cancel' }}
                </button>
              </div>
            </template>
            <button v-else type="button" class="btn-ghost w-full" @click="closeOrder">Close</button>
          </footer>
        </div>
      </div>
    </Transition>
  </Teleport>
</section>
</template>

<style scoped>
.order-row {
  display: grid;
  width: 100%;
  min-width: 0;
  align-items: center;
  column-gap: 0.75rem;
  row-gap: 0.125rem;
  padding: 0.625rem 0.875rem;
  text-align: left;
  font-size: 0.875rem;
  cursor: pointer;
  touch-action: manipulation;
  transition: background-color 0.12s ease;
  grid-template-columns: auto minmax(0, 1fr) auto;
  grid-template-areas:
    "id customer total"
    "items items status";
}
.order-row:hover { background: #f8faff; }
.cell-id { grid-area: id; display: flex; align-items: baseline; gap: 0.375rem; }
.cell-customer { grid-area: customer; }
.cell-items { grid-area: items; }
.cell-total { grid-area: total; }
.cell-status { grid-area: status; justify-self: end; }
.cell-chev { display: none; }
.cell-customer .phone, .cell-items .count, .cell-id .date { display: none; }
.cell-items span:first-child { font-size: 0.8125rem; }

@media (min-width: 768px) {
  .order-row {
    padding: 0.625rem 1rem;
    grid-template-columns: 7.5rem minmax(0, 1fr) minmax(0, 1.4fr) auto 6.5rem 1.25rem;
    grid-template-areas: "id customer items total status chev";
  }
  .cell-id { flex-direction: column; align-items: flex-start; gap: 0; }
  .cell-status { justify-self: start; }
  .cell-chev { display: block; grid-area: chev; }
  .cell-customer .phone, .cell-items .count, .cell-id .date { display: block; }
  .cell-items span:first-child { font-size: 0.875rem; }
}

.drawer-label {
  margin-bottom: 0.375rem;
  font-size: 0.6875rem;
  font-weight: 700;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  color: #94a3b8;
}

/* Drawer motion: bottom sheet on mobile, right drawer on desktop */
.drawer-enter-active .drawer-backdrop, .drawer-leave-active .drawer-backdrop {
  transition: opacity 0.2s ease;
}
.drawer-enter-from .drawer-backdrop, .drawer-leave-to .drawer-backdrop { opacity: 0; }
.drawer-enter-active .drawer-panel, .drawer-leave-active .drawer-panel {
  transition: transform 0.24s ease;
}
.drawer-enter-from .drawer-panel, .drawer-leave-to .drawer-panel {
  transform: translateY(100%);
}
@media (min-width: 640px) {
  .drawer-enter-from .drawer-panel, .drawer-leave-to .drawer-panel {
    transform: translateX(100%);
  }
}
@media (prefers-reduced-motion: reduce) {
  .order-row,
  .drawer-enter-active .drawer-backdrop, .drawer-leave-active .drawer-backdrop,
  .drawer-enter-active .drawer-panel, .drawer-leave-active .drawer-panel {
    transition: none;
  }
}
</style>
