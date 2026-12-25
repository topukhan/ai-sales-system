<script setup>
import { onMounted, reactive, ref } from 'vue';
import Inbox from './Inbox.vue';
import Orders from './Orders.vue';
import Widgets from './Widgets.vue';
import Pricing from './Pricing.vue';
import Messenger from './Messenger.vue';
const props = defineProps({ merchant: String });
const products = ref([]); const loading = ref(true); const saving = ref(false);
const form = reactive({ name: '', price: '', availability_status: 'in_stock' });
const rowSaving = ref(null);
const editing = reactive({ id: null, name: '', price: '' });
const error = ref(''); const notice = ref('');
const search = ref(''); const importing = ref(false); const importErrors = ref([]);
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
async function add() {
  error.value = ''; notice.value = ''; saving.value = true;
  const res = await fetch('/products', { method: 'POST', headers, body: JSON.stringify(form) });
  saving.value = false;
  if (!res.ok) { error.value = 'Could not save. Check name and price.'; return; }
  form.name = ''; form.price = ''; form.availability_status = 'in_stock';
  notice.value = 'Product added.'; load();
}
function startEdit(p) { editing.id = p.id; editing.name = p.name; editing.price = p.price; error.value = ''; }
function cancelEdit() { editing.id = null; }
async function saveEdit() {
  error.value = ''; notice.value = ''; saving.value = true;
  const res = await fetch('/products/' + editing.id, { method: 'PUT', headers,
    body: JSON.stringify({ name: editing.name, price: editing.price }) });
  saving.value = false;
  if (!res.ok) { error.value = 'Could not save changes. Check name and price.'; return; }
  editing.id = null; notice.value = 'Product updated.'; load();
}
async function updateAvailability(p, patch, message) {
  error.value = ''; notice.value = ''; rowSaving.value = p.id;
  const res = await fetch('/products/' + p.id, { method: 'PUT', headers,
    body: JSON.stringify({ name: p.name, price: p.price, ...patch }) });
  rowSaving.value = null;
  if (!res.ok) { error.value = 'Could not update availability. Try again.'; load(); return; }
  notice.value = message; load();
}
function setAvailability(p, event) {
  updateAvailability(p, { availability_status: event.target.value },
    p.name + ' availability updated.');
}
function setActive(p, event) {
  updateAvailability(p, { is_active: event.target.checked },
    p.name + (event.target.checked ? ' is now active.' : ' is now inactive.'));
}
async function importCsv(event) {
  const file = event.target.files[0]; if (!file) return;
  error.value = ''; notice.value = ''; importErrors.value = []; importing.value = true;
  const body = new FormData(); body.append('file', file);
  const res = await fetch('/products/import', { method: 'POST',
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, body });
  importing.value = false; event.target.value = '';
  const data = await res.json().catch(() => ({}));
  if (!res.ok) { error.value = data.message || 'Import failed. Use a CSV with header name,price.'; return; }
  importErrors.value = data.errors || [];
  notice.value = 'Imported ' + data.imported + ' product(s)' +
    (importErrors.value.length ? ', ' + importErrors.value.length + ' row(s) rejected:' : '.');
  load();
}
async function remove(p) {
  if (!confirm('Delete ' + p.name + '?')) return;
  error.value = ''; notice.value = '';
  const res = await fetch('/products/' + p.id, { method: 'DELETE',
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf } });
  if (!res.ok) { const d = await res.json().catch(() => ({}));
    error.value = d.message || 'Could not delete product.'; return; }
  notice.value = 'Product deleted.'; load();
}
async function logout() { await fetch('/logout', { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf } }); location.href = '/login'; }
onMounted(load);
</script>
<template>
<main class="mx-auto w-full max-w-3xl overflow-x-hidden px-4 py-10 sm:px-6 sm:py-16">
  <div class="flex flex-wrap items-center justify-between gap-2">
    <h1 class="min-w-0 break-words text-2xl font-semibold sm:text-3xl">{{ merchant || 'AI Sales System' }}</h1>
    <button type="button" class="underline focus-visible:outline-2" @click="logout">Logout</button>
  </div>
  <section aria-labelledby="products-heading" class="mt-8">
    <h2 id="products-heading" class="text-2xl font-semibold">Products</h2>
    <p class="mt-1 text-sm text-gray-600">Your merchant catalog only. The AI answers from these prices.</p>
    <form class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end" @submit.prevent="add">
      <div class="min-w-0 flex-1">
        <label for="product-name" class="text-sm font-medium">Product name</label>
        <input id="product-name" v-model="form.name" name="product_name" autocomplete="off" required
          placeholder="Winter jacket…" class="mt-1 w-full min-w-0 rounded border px-3 py-2 focus-visible:outline-2">
      </div>
      <div class="min-w-0 sm:w-36">
        <label for="product-price" class="text-sm font-medium">Price</label>
        <input id="product-price" v-model="form.price" name="price" autocomplete="off" required
          inputmode="decimal" type="number" step="0.01" min="0" placeholder="1500"
          class="mt-1 w-full min-w-0 rounded border px-3 py-2 focus-visible:outline-2">
      </div>
      <div class="min-w-0 sm:w-40">
        <label for="product-availability" class="text-sm font-medium">Availability</label>
        <select id="product-availability" v-model="form.availability_status" name="availability_status"
          class="mt-1 w-full min-w-0 rounded border bg-white px-3 py-2 text-black focus-visible:outline-2">
          <option value="in_stock">In stock</option>
          <option value="low_stock">Low stock</option>
          <option value="out_of_stock">Out of stock</option>
        </select>
      </div>
      <button type="submit" :disabled="saving"
        class="w-full rounded bg-black px-4 py-2 text-white disabled:opacity-50 sm:w-auto focus-visible:outline-2">
        {{ saving ? 'Saving…' : 'Add' }}</button>
    </form>
    <p v-if="error" role="alert" class="mt-2 text-red-600">{{ error }}</p>
    <p v-if="notice" aria-live="polite" class="mt-2 text-green-700">{{ notice }}</p>
    <div class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end">
      <div class="min-w-0 flex-1">
        <label for="product-search" class="text-sm font-medium">Search products</label>
        <input id="product-search" v-model="search" name="search" type="search" autocomplete="off"
          placeholder="Search by name…" @input="load"
          class="mt-1 w-full min-w-0 rounded border px-3 py-2 focus-visible:outline-2">
      </div>
      <div class="min-w-0">
        <label for="catalog-import" class="text-sm font-medium">Import CSV (name,price)</label>
        <input id="catalog-import" type="file" accept=".csv,text/csv" :disabled="importing" @change="importCsv"
          class="mt-1 block w-full min-w-0 text-sm focus-visible:outline-2">
        <p v-if="importing" aria-live="polite" class="mt-1 text-sm text-gray-500">Importing…</p>
      </div>
    </div>
    <ul v-if="importErrors.length" class="mt-2 list-disc pl-5 text-sm text-red-600">
      <li v-for="e in importErrors" :key="e.row" class="break-words">Row {{ e.row }}: {{ e.message }}</li>
    </ul>
    <p v-if="loading" class="mt-4 text-gray-500">Loading…</p>
    <p v-else-if="!products.length" class="mt-4 text-gray-500">{{ search ? 'No products match your search.' : 'No products yet. Add your first product above.' }}</p>
    <ul v-else class="mt-4 space-y-2">
      <li v-for="p in products" :key="p.id" class="min-w-0 rounded border px-4 py-3">
        <form v-if="editing.id === p.id" class="flex flex-col gap-3 sm:flex-row sm:items-end" @submit.prevent="saveEdit">
          <div class="min-w-0 flex-1">
            <label :for="'edit-name-' + p.id" class="text-sm font-medium">Product name</label>
            <input :id="'edit-name-' + p.id" v-model="editing.name" name="edit_name" autocomplete="off" required
              class="mt-1 w-full min-w-0 rounded border px-3 py-2 focus-visible:outline-2">
          </div>
          <div class="min-w-0 sm:w-36">
            <label :for="'edit-price-' + p.id" class="text-sm font-medium">Price</label>
            <input :id="'edit-price-' + p.id" v-model="editing.price" name="edit_price" autocomplete="off" required
              inputmode="decimal" type="number" step="0.01" min="0"
              class="mt-1 w-full min-w-0 rounded border px-3 py-2 focus-visible:outline-2">
          </div>
          <div class="flex gap-3">
            <button type="submit" :disabled="saving" class="rounded bg-black px-4 py-2 text-white disabled:opacity-50 focus-visible:outline-2">{{ saving ? 'Saving…' : 'Save' }}</button>
            <button type="button" class="underline focus-visible:outline-2" @click="cancelEdit">Cancel</button>
          </div>
        </form>
        <div v-else class="flex flex-col gap-3">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="min-w-0 break-words">{{ p.name }} — <span class="tabular-nums">{{ p.price }}</span>
              <span v-if="!p.is_active" class="text-sm text-gray-500">(inactive)</span></span>
            <span class="flex gap-3">
              <button type="button" class="underline focus-visible:outline-2" @click="startEdit(p)">Edit</button>
              <button type="button" class="text-red-600 underline focus-visible:outline-2" @click="remove(p)">Delete</button>
            </span>
          </div>
          <div class="flex flex-wrap items-end gap-3">
            <div class="min-w-0">
              <label :for="'availability-' + p.id" class="text-sm font-medium">Availability</label>
              <select :id="'availability-' + p.id" :value="p.availability_status" name="availability_status"
                :disabled="rowSaving === p.id || p.availability_source === 'count'"
                :aria-label="'Availability for ' + p.name" @change="setAvailability(p, $event)"
                class="mt-1 block min-w-0 rounded border bg-white px-3 py-2 text-black disabled:opacity-50 focus-visible:outline-2">
                <option value="in_stock">In stock</option>
                <option value="low_stock">Low stock</option>
                <option value="out_of_stock">Out of stock</option>
              </select>
            </div>
            <label :for="'active-' + p.id" class="flex min-h-10 cursor-pointer items-center gap-2 text-sm font-medium">
              <input :id="'active-' + p.id" type="checkbox" :checked="p.is_active" name="is_active"
                :disabled="rowSaving === p.id" @change="setActive(p, $event)"
                class="h-5 w-5 focus-visible:outline-2">
              Active
            </label>
            <p v-if="p.availability_source === 'count'" class="text-sm text-gray-500">
              Stock count: <span class="tabular-nums">{{ p.stock_count }}</span> (synced, read-only)</p>
            <p v-if="rowSaving === p.id" aria-live="polite" class="text-sm text-gray-500">Saving…</p>
          </div>
        </div>
      </li>
    </ul>
  </section>
  <Pricing />
  <Messenger />
  <Widgets />
  <Orders />
  <Inbox />
</main>
</template>
