<script setup>
import { onMounted, reactive, ref } from 'vue';
const loading = ref(true); const saving = ref(false); const addingZone = ref(false);
const error = ref(''); const notice = ref('');
const zones = ref([]);
const form = reactive({ delivery_charge: '', free_delivery_threshold: '', cod_enabled: true, cod_fee: '' });
const saved = reactive({ ...form });
const zoneForm = reactive({ name: '', charge: '' });
const csrf = document.querySelector('meta[name=csrf-token]').content;
const headers = { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf };
function apply(data) {
  form.delivery_charge = data.delivery_charge;
  form.free_delivery_threshold = data.free_delivery_threshold ?? '';
  form.cod_enabled = !!data.cod_enabled;
  form.cod_fee = data.cod_fee;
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
<section class="mt-12" aria-labelledby="pricing-heading">
  <h2 id="pricing-heading" class="text-2xl font-semibold">Delivery &amp; COD</h2>
  <p class="mt-1 text-sm text-gray-600">Your charges only. The AI quotes exactly these amounts, never its own.</p>
  <p v-if="error" role="alert" class="mt-2 text-red-600">{{ error }}</p>
  <p v-if="notice" aria-live="polite" class="mt-2 text-green-700">{{ notice }}</p>
  <p v-if="loading" class="mt-4 text-gray-500">Loading…</p>
  <template v-else>
    <form class="mt-4 flex flex-col gap-3" @submit.prevent="save">
      <div class="flex flex-col gap-3 sm:flex-row">
        <div class="min-w-0 flex-1">
          <label for="delivery-charge" class="text-sm font-medium">Default delivery charge</label>
          <input id="delivery-charge" v-model="form.delivery_charge" name="delivery_charge" autocomplete="off"
            required inputmode="decimal" type="number" step="0.01" min="0" placeholder="60"
            class="mt-1 w-full min-w-0 rounded border px-3 py-2 tabular-nums focus-visible:outline-2">
        </div>
        <div class="min-w-0 flex-1">
          <label for="free-threshold" class="text-sm font-medium">Free delivery at subtotal (optional)</label>
          <input id="free-threshold" v-model="form.free_delivery_threshold" name="free_delivery_threshold"
            autocomplete="off" inputmode="decimal" type="number" step="0.01" min="0" placeholder="2000…"
            class="mt-1 w-full min-w-0 rounded border px-3 py-2 tabular-nums focus-visible:outline-2">
        </div>
        <div class="min-w-0 flex-1">
          <label for="cod-fee" class="text-sm font-medium">COD fee</label>
          <input id="cod-fee" v-model="form.cod_fee" name="cod_fee" autocomplete="off"
            required inputmode="decimal" type="number" step="0.01" min="0" placeholder="0"
            class="mt-1 w-full min-w-0 rounded border px-3 py-2 tabular-nums focus-visible:outline-2">
        </div>
      </div>
      <div class="flex flex-wrap items-center gap-3">
        <label for="cod-enabled" class="flex min-h-10 cursor-pointer items-center gap-2 text-sm font-medium">
          <input id="cod-enabled" v-model="form.cod_enabled" type="checkbox" name="cod_enabled"
            class="h-5 w-5 focus-visible:outline-2">
          Cash on delivery enabled
        </label>
        <button type="submit" :disabled="saving"
          class="rounded bg-black px-4 py-2 text-white disabled:opacity-50 focus-visible:outline-2">
          {{ saving ? 'Saving…' : 'Save Pricing' }}</button>
        <button type="button" class="underline focus-visible:outline-2" @click="resetForm">Reset</button>
      </div>
    </form>
    <h3 class="mt-6 text-lg font-semibold">Delivery Zones</h3>
    <p v-if="!zones.length" class="mt-2 text-gray-500">No zones yet. Orders use the default delivery charge.</p>
    <ul v-else class="mt-2 space-y-2">
      <li v-for="z in zones" :key="z.id"
        class="flex min-w-0 flex-wrap items-center justify-between gap-2 rounded border px-4 py-3">
        <span class="min-w-0 break-words">{{ z.name }} — <span class="tabular-nums">{{ z.charge }}</span></span>
        <button type="button" class="text-red-600 underline focus-visible:outline-2"
          :aria-label="'Delete zone ' + z.name" @click="removeZone(z)">Delete</button>
      </li>
    </ul>
    <form class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end" @submit.prevent="addZone">
      <div class="min-w-0 flex-1">
        <label for="zone-name" class="text-sm font-medium">Zone name</label>
        <input id="zone-name" v-model="zoneForm.name" name="zone_name" autocomplete="off" required
          placeholder="Inside Dhaka…" class="mt-1 w-full min-w-0 rounded border px-3 py-2 focus-visible:outline-2">
      </div>
      <div class="min-w-0 sm:w-36">
        <label for="zone-charge" class="text-sm font-medium">Charge</label>
        <input id="zone-charge" v-model="zoneForm.charge" name="zone_charge" autocomplete="off" required
          inputmode="decimal" type="number" step="0.01" min="0" placeholder="80"
          class="mt-1 w-full min-w-0 rounded border px-3 py-2 tabular-nums focus-visible:outline-2">
      </div>
      <button type="submit" :disabled="addingZone"
        class="w-full rounded bg-black px-4 py-2 text-white disabled:opacity-50 sm:w-auto focus-visible:outline-2">
        {{ addingZone ? 'Saving…' : 'Add Zone' }}</button>
    </form>
  </template>
</section>
</template>
