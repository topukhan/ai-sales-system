<script setup>
import { onMounted, reactive, ref } from 'vue';
const loading = ref(true); const saving = ref(false); const addingZone = ref(false);
const error = ref(''); const notice = ref('');
const zones = ref([]);
const form = reactive({ delivery_charge: '', free_delivery_threshold: '', cod_enabled: true, cod_fee: '', ai_waive_limit: '' });
const saved = reactive({ ...form });
const zoneForm = reactive({ name: '', charge: '' });
const csrf = document.querySelector('meta[name=csrf-token]').content;
const headers = { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf };
function apply(data) {
  form.delivery_charge = data.delivery_charge;
  form.free_delivery_threshold = data.free_delivery_threshold ?? '';
  form.cod_enabled = !!data.cod_enabled;
  form.cod_fee = data.cod_fee;
  form.ai_waive_limit = data.ai_waive_limit ?? '0.00';
  Object.assign(saved, { ...form });
  zones.value = data.zones || [];
}
async function load() {
  loading.value = true;
  try {
    const res = await fetch('/pricing', { headers: { Accept: 'application/json' } });
    if (!res.ok) throw new Error();
    apply(await res.json());
  } catch { error.value = 'Could not load pricing settings.'; }
  loading.value = false;
}
function resetForm() { Object.assign(form, { ...saved }); error.value = ''; notice.value = ''; }
async function save() {
  error.value = ''; notice.value = ''; saving.value = true;
  const res = await fetch('/pricing', { method: 'PUT', headers, body: JSON.stringify({
    delivery_charge: form.delivery_charge,
    free_delivery_threshold: form.free_delivery_threshold === '' ? null : form.free_delivery_threshold,
    cod_enabled: form.cod_enabled,
    cod_fee: form.cod_fee,
    ai_waive_limit: form.ai_waive_limit === '' ? 0 : form.ai_waive_limit,
  }) });
  saving.value = false;
  if (!res.ok) { error.value = 'Could not save pricing. Check the amounts and try again.'; return; }
  apply(await res.json());
  notice.value = 'Pricing saved.';
}
async function addZone() {
  error.value = ''; notice.value = ''; addingZone.value = true;
  const res = await fetch('/pricing/zones', { method: 'POST', headers,
    body: JSON.stringify(zoneForm) });
  addingZone.value = false;
  if (!res.ok) { error.value = 'Could not add zone. Check name and charge.'; return; }
  zoneForm.name = ''; zoneForm.charge = '';
  notice.value = 'Delivery zone added.'; load();
}
async function removeZone(z) {
  if (!confirm('Delete delivery zone ' + z.name + '?')) return;
  error.value = ''; notice.value = '';
  const res = await fetch('/pricing/zones/' + z.id, { method: 'DELETE',
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf } });
  if (!res.ok) { error.value = 'Could not delete zone.'; return; }
  notice.value = 'Delivery zone deleted.'; load();
}
onMounted(load);
</script>
<template>
<section aria-labelledby="pricing-heading" class="min-w-0">
  <header class="page-head flex flex-wrap items-start justify-between gap-3">
    <div class="min-w-0">
      <h2 id="pricing-heading" class="section-title">Delivery &amp; COD</h2>
      <p class="section-sub">Your charges only. The AI quotes exactly these amounts, never its own.</p>
    </div>
    <span v-if="!loading" class="badge shrink-0" :class="saved.cod_enabled ? 'badge-indigo' : 'badge-slate'">
      COD {{ saved.cod_enabled ? 'enabled' : 'off' }}
    </span>
  </header>

  <p v-if="error" role="alert" class="alert-error mt-4">{{ error }}</p>
  <p v-if="notice" aria-live="polite" class="alert-ok mt-4">{{ notice }}</p>
  <div v-if="loading" class="empty mt-5" aria-live="polite">Loading pricing…</div>

  <template v-else>
    <div class="card mt-5" aria-labelledby="pricing-summary-heading">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h3 id="pricing-summary-heading" class="text-base font-semibold text-slate-900">Saved pricing summary</h3>
        <span class="text-xs font-medium text-slate-500">What customers are quoted</span>
      </div>
      <dl class="mt-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="min-w-0 rounded-xl bg-indigo-50 px-3.5 py-3">
          <dt class="text-xs font-semibold tracking-wide text-indigo-700 uppercase">Default delivery</dt>
          <dd class="mt-1 text-lg font-bold break-words text-slate-900 tabular-nums">{{ saved.delivery_charge }}</dd>
        </div>
        <div class="min-w-0 rounded-xl bg-slate-50 px-3.5 py-3">
          <dt class="text-xs font-semibold tracking-wide text-slate-500 uppercase">Free delivery at</dt>
          <dd class="mt-1 text-lg font-bold break-words text-slate-900 tabular-nums">
            {{ saved.free_delivery_threshold === '' ? 'Not set' : saved.free_delivery_threshold }}
          </dd>
        </div>
        <div class="min-w-0 rounded-xl bg-slate-50 px-3.5 py-3">
          <dt class="text-xs font-semibold tracking-wide text-slate-500 uppercase">COD fee</dt>
          <dd class="mt-1 text-lg font-bold break-words text-slate-900 tabular-nums">
            {{ saved.cod_enabled ? saved.cod_fee : 'COD off' }}
          </dd>
        </div>
        <div class="min-w-0 rounded-xl bg-slate-50 px-3.5 py-3">
          <dt class="text-xs font-semibold tracking-wide text-slate-500 uppercase">Delivery zones</dt>
          <dd class="mt-1 text-lg font-bold break-words text-slate-900 tabular-nums">{{ zones.length }}</dd>
        </div>
      </dl>
      <p class="mt-3 text-xs text-slate-500">
        Zone charges replace the default delivery charge for orders in that zone.
        Edits below apply only after you save.
      </p>
    </div>

    <form class="card mt-4" @submit.prevent="save">
      <h3 class="text-base font-semibold text-slate-900">Charges</h3>
      <p class="section-sub">Set the amounts the assistant may quote.</p>
      <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        <div class="min-w-0">
          <label for="delivery-charge" class="label">Default delivery charge</label>
          <input id="delivery-charge" v-model="form.delivery_charge" name="delivery_charge" autocomplete="off"
            required inputmode="decimal" type="number" step="0.01" min="0" placeholder="60"
            aria-describedby="delivery-charge-help" class="input tabular-nums">
          <p id="delivery-charge-help" class="mt-1.5 text-xs text-slate-500">Used when no delivery zone matches.</p>
        </div>
        <div class="min-w-0">
          <label for="free-threshold" class="label">Free delivery at subtotal (optional)</label>
          <input id="free-threshold" v-model="form.free_delivery_threshold" name="free_delivery_threshold"
            autocomplete="off" inputmode="decimal" type="number" step="0.01" min="0" placeholder="2000…"
            aria-describedby="free-threshold-help" class="input tabular-nums">
          <p id="free-threshold-help" class="mt-1.5 text-xs text-slate-500">Leave blank if you do not offer free delivery.</p>
        </div>
        <div class="min-w-0">
          <label for="cod-fee" class="label">COD fee</label>
          <input id="cod-fee" v-model="form.cod_fee" name="cod_fee" autocomplete="off"
            required inputmode="decimal" type="number" step="0.01" min="0" placeholder="0"
            aria-describedby="cod-fee-help" class="input tabular-nums">
          <p id="cod-fee-help" class="mt-1.5 text-xs text-slate-500">Extra fee for cash-on-delivery orders. Use 0 for none.</p>
        </div>
        <div class="min-w-0">
          <label for="ai-waive-limit" class="label">AI waive limit</label>
          <input id="ai-waive-limit" v-model="form.ai_waive_limit" name="ai_waive_limit" autocomplete="off"
            required inputmode="decimal" type="number" step="0.01" min="0" placeholder="0"
            aria-describedby="ai-waive-limit-help" class="input tabular-nums">
          <p id="ai-waive-limit-help" class="mt-1.5 text-xs text-slate-500">Most the AI may waive on its own when a customer negotiates delivery or a discount. 0 = never waive.</p>
        </div>
      </div>
      <div class="mt-4 flex flex-wrap items-center gap-3 border-t border-slate-100 pt-4">
        <label for="cod-enabled"
          class="flex min-h-10 cursor-pointer items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 text-sm font-medium text-slate-700">
          <input id="cod-enabled" v-model="form.cod_enabled" type="checkbox" name="cod_enabled"
            class="h-5 w-5 shrink-0 accent-indigo-600 focus-visible:outline-2">
          Cash on delivery enabled
        </label>
        <span class="badge" :class="form.cod_enabled ? 'badge-indigo' : 'badge-slate'">
          {{ form.cod_enabled ? 'COD on' : 'COD off' }}
        </span>
        <span class="flex w-full flex-wrap gap-2 sm:ml-auto sm:w-auto">
          <button type="submit" :disabled="saving" class="btn-primary flex-1 sm:flex-none">
            {{ saving ? 'Saving…' : 'Save Pricing' }}
          </button>
          <button type="button" class="btn-ghost btn-sm" @click="resetForm">Reset</button>
        </span>
      </div>
    </form>

    <div class="card mt-4">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <div class="min-w-0">
          <h3 class="text-base font-semibold text-slate-900">Delivery zones</h3>
          <p class="section-sub">A zone charge replaces the default delivery charge for that area.</p>
        </div>
        <span class="badge shrink-0" :class="zones.length ? 'badge-indigo' : 'badge-slate'">
          {{ zones.length }} {{ zones.length === 1 ? 'zone' : 'zones' }}
        </span>
      </div>

      <div v-if="!zones.length" class="empty mt-4">
        <p class="font-semibold text-slate-700">No delivery zones yet</p>
        <p class="mt-1">Add a zone below if some areas cost more or less. Until then, every order uses the default delivery charge.</p>
      </div>
      <div v-else class="mt-4 overflow-hidden rounded-xl border border-slate-200">
        <div class="hidden grid-cols-[minmax(0,1fr)_auto_auto] items-center gap-4 bg-slate-50 px-4 py-2.5 text-xs font-semibold tracking-wide text-slate-500 uppercase sm:grid" aria-hidden="true">
          <span>Zone</span>
          <span>Charge</span>
          <span class="w-20 text-right">Action</span>
        </div>
        <ul class="divide-y divide-slate-100">
          <li v-for="z in zones" :key="z.id"
            class="grid min-w-0 grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-1 px-4 py-3 sm:grid-cols-[minmax(0,1fr)_auto_auto]">
            <span class="min-w-0 font-medium break-words text-slate-900">{{ z.name }}</span>
            <span class="text-right">
              <span class="block text-xs text-slate-500 sm:hidden">Charge</span>
              <span class="font-semibold text-slate-900 tabular-nums">{{ z.charge }}</span>
            </span>
            <span class="col-span-2 sm:col-span-1 sm:w-20 sm:text-right">
              <button type="button" class="btn-danger btn-sm"
                :aria-label="'Delete zone ' + z.name" @click="removeZone(z)">Delete</button>
            </span>
          </li>
        </ul>
      </div>

      <form class="mt-4 border-t border-slate-100 pt-4" @submit.prevent="addZone">
        <h4 class="text-sm font-semibold text-slate-900">Add a zone</h4>
        <div class="mt-3 grid gap-3 sm:grid-cols-[minmax(0,1fr)_10rem_auto] sm:items-end">
          <div class="min-w-0">
            <label for="zone-name" class="label">Zone name</label>
            <input id="zone-name" v-model="zoneForm.name" name="zone_name" autocomplete="off" required
              placeholder="Inside Dhaka…" class="input">
          </div>
          <div class="min-w-0">
            <label for="zone-charge" class="label">Charge</label>
            <input id="zone-charge" v-model="zoneForm.charge" name="zone_charge" autocomplete="off" required
              inputmode="decimal" type="number" step="0.01" min="0" placeholder="80"
              class="input tabular-nums">
          </div>
          <button type="submit" :disabled="addingZone" class="btn-primary w-full sm:w-auto">
            {{ addingZone ? 'Saving…' : 'Add Zone' }}
          </button>
        </div>
      </form>
    </div>
  </template>
</section>
</template>
