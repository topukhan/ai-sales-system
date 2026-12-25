<script setup>
import { onMounted, reactive, ref } from 'vue';
const widgets = ref([]); const loading = ref(true); const saving = ref(false);
const error = ref(''); const notice = ref('');
const form = reactive({ name: '', origins: '' });
const csrf = document.querySelector('meta[name=csrf-token]').content;
const headers = { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf };
function snippet(w) {
  return `<script src="${location.origin}/widget.js" data-public-id="${w.public_id}" async><\/script>`;
}
async function load() {
  loading.value = true; error.value = '';
  try {
    const res = await fetch('/widgets', { headers: { Accept: 'application/json' } });
    if (!res.ok) throw new Error();
    widgets.value = await res.json();
  } catch { error.value = 'Could not load widgets.'; }
  loading.value = false;
}
async function create() {
  error.value = ''; notice.value = ''; saving.value = true;
  const origins = form.origins.split(/[\n,]+/).map(s => s.trim()).filter(Boolean);
  const res = await fetch('/widgets', { method: 'POST', headers,
    body: JSON.stringify({ name: form.name || null, allowed_origins: origins }) });
  saving.value = false;
  if (!res.ok) {
    const data = await res.json().catch(() => ({}));
    error.value = Object.values(data.errors || {}).flat()[0] || 'Could not create widget. Origins must look like https://yourshop.com';
    return;
  }
  form.name = ''; form.origins = ''; notice.value = 'Widget created.';
  load();
}
async function toggle(w) {
  error.value = ''; notice.value = '';
  const res = await fetch('/widgets/' + w.id, { method: 'PATCH', headers,
    body: JSON.stringify({ is_active: !w.is_active }) });
  if (!res.ok) { error.value = 'Could not update widget.'; return; }
  notice.value = w.is_active ? 'Widget disabled.' : 'Widget enabled.';
  load();
}
async function remove(w) {
  if (!confirm('Delete this widget? Its install snippet will stop working.')) return;
  const res = await fetch('/widgets/' + w.id, { method: 'DELETE', headers: { 'X-CSRF-TOKEN': csrf } });
  if (!res.ok) { error.value = 'Could not delete widget.'; return; }
  notice.value = 'Widget deleted.'; load();
}
async function copy(w) {
  try { await navigator.clipboard.writeText(snippet(w)); notice.value = 'Install snippet copied.'; }
  catch { error.value = 'Copy failed — select the snippet text manually.'; }
}
onMounted(load);
</script>
<template>
<section class="mt-12" aria-labelledby="widgets-heading">
  <h2 id="widgets-heading" class="text-2xl font-semibold">Website widget</h2>
  <p class="mt-1 text-sm text-gray-600">Add the snippet to your shop site. Only the origins you list can use it.</p>
  <form class="mt-4 space-y-3" @submit.prevent="create">
    <div>
      <label for="widget-name" class="text-sm font-medium">Name</label>
      <input id="widget-name" v-model="form.name" name="widget_name" autocomplete="off"
        placeholder="Main shop…" class="mt-1 w-full min-w-0 rounded border px-3 py-2 focus-visible:outline-2">
    </div>
    <div>
      <label for="widget-origins" class="text-sm font-medium">Allowed origins (one per line)</label>
      <textarea id="widget-origins" v-model="form.origins" name="allowed_origins" rows="2" required
        placeholder="https://yourshop.com…" spellcheck="false"
        class="mt-1 w-full min-w-0 rounded border px-3 py-2 focus-visible:outline-2"></textarea>
    </div>
    <button type="submit" :disabled="saving"
      class="w-full rounded bg-black px-4 py-2 text-white disabled:opacity-50 sm:w-auto focus-visible:outline-2">
      {{ saving ? 'Creating…' : 'Create widget' }}</button>
  </form>
  <p v-if="error" role="alert" class="mt-2 text-red-600">{{ error }}</p>
  <p v-if="notice" aria-live="polite" class="mt-2 text-green-700">{{ notice }}</p>
  <p v-if="loading" class="mt-4 text-gray-500">Loading…</p>
  <p v-else-if="!widgets.length" class="mt-4 text-gray-500">No widgets yet. Create one above to get your install snippet.</p>
  <ul v-else class="mt-4 space-y-3">
    <li v-for="w in widgets" :key="w.id" class="min-w-0 rounded border px-4 py-3">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <strong class="min-w-0 break-words">{{ w.name || 'Untitled widget' }}</strong>
        <span :class="w.is_active ? 'text-green-700' : 'text-gray-500'" class="text-sm">{{ w.is_active ? 'Active' : 'Disabled' }}</span>
      </div>
      <p class="mt-1 break-all text-sm text-gray-600">ID: {{ w.public_id }}</p>
      <p class="mt-1 break-all text-sm text-gray-600">Origins: {{ (w.allowed_origins || []).join(', ') }}</p>
      <label :for="'snippet-' + w.id" class="mt-3 block text-sm font-medium">Install snippet</label>
      <textarea :id="'snippet-' + w.id" readonly rows="2" :value="snippet(w)" spellcheck="false"
        class="mt-1 w-full min-w-0 break-all rounded bg-gray-50 px-3 py-2 text-xs focus-visible:outline-2"></textarea>
      <div class="mt-2 flex flex-wrap gap-3">
        <button type="button" class="underline focus-visible:outline-2" @click="copy(w)">Copy snippet</button>
        <button type="button" class="underline focus-visible:outline-2" @click="toggle(w)">{{ w.is_active ? 'Disable' : 'Enable' }}</button>
        <button type="button" class="text-red-600 underline focus-visible:outline-2" @click="remove(w)">Delete</button>
      </div>
    </li>
  </ul>
</section>
</template>
