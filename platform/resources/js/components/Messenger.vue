<script setup>
import { onMounted, reactive, ref } from 'vue';
const pages = ref([]); const loading = ref(true); const saving = ref(false);
const error = ref(''); const notice = ref('');
const form = reactive({ page_id: '' });
const csrf = document.querySelector('meta[name=csrf-token]').content;
const headers = { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf };
async function load() {
  loading.value = true;
  try {
    const res = await fetch('/messenger/pages', { headers: { Accept: 'application/json' } });
    if (!res.ok) throw new Error();
    pages.value = await res.json();
  } catch { error.value = 'Could not load Messenger pages.'; }
  loading.value = false;
}
async function add() {
  error.value = ''; notice.value = ''; saving.value = true;
  const res = await fetch('/messenger/pages', { method: 'POST', headers,
    body: JSON.stringify({ page_id: form.page_id.trim() }) });
  saving.value = false;
  if (!res.ok) { error.value = 'Could not connect page. Check the numeric Page ID (it may already be connected).'; return; }
  form.page_id = ''; notice.value = 'Messenger page connected.'; load();
}
async function toggle(p, event) {
  error.value = ''; notice.value = '';
  const res = await fetch('/messenger/pages/' + p.id, { method: 'PATCH', headers,
    body: JSON.stringify({ is_active: event.target.checked }) });
  if (!res.ok) { error.value = 'Could not update page.'; load(); return; }
  notice.value = event.target.checked ? 'Page enabled.' : 'Page disabled.'; load();
}
async function remove(p) {
  if (!confirm('Disconnect Messenger page ' + p.page_id + '?')) return;
  error.value = ''; notice.value = '';
  const res = await fetch('/messenger/pages/' + p.id, { method: 'DELETE',
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf } });
  if (!res.ok) { error.value = 'Could not disconnect page.'; return; }
  notice.value = 'Messenger page disconnected.'; load();
}
onMounted(load);
</script>
<template>
<section class="mt-12" aria-labelledby="messenger-heading">
  <h2 id="messenger-heading" class="text-2xl font-semibold">Messenger</h2>
  <p class="mt-1 text-sm text-gray-600">Connect your Facebook Page by its numeric Page ID.
    App secret and page token are set on the server only, never here.</p>
  <p v-if="error" role="alert" class="mt-2 text-red-600">{{ error }}</p>
  <p v-if="notice" aria-live="polite" class="mt-2 text-green-700">{{ notice }}</p>
  <p v-if="loading" class="mt-4 text-gray-500">Loading…</p>
  <template v-else>
    <p v-if="!pages.length" class="mt-4 text-gray-500">No Messenger page connected yet.</p>
    <ul v-else class="mt-4 space-y-2">
      <li v-for="p in pages" :key="p.id"
        class="flex min-w-0 flex-wrap items-center justify-between gap-3 rounded border px-4 py-3">
        <span class="min-w-0 break-all">Page ID <span class="tabular-nums">{{ p.page_id }}</span></span>
        <span class="flex flex-wrap items-center gap-3">
          <label :for="'messenger-active-' + p.id"
            class="flex min-h-10 cursor-pointer items-center gap-2 text-sm font-medium">
            <input :id="'messenger-active-' + p.id" type="checkbox" :checked="p.is_active"
              name="is_active" class="h-5 w-5 focus-visible:outline-2" @change="toggle(p, $event)">
            Active
          </label>
          <button type="button" class="text-red-600 underline focus-visible:outline-2"
            :aria-label="'Disconnect page ' + p.page_id" @click="remove(p)">Disconnect</button>
        </span>
      </li>
    </ul>
    <form class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end" @submit.prevent="add">
      <div class="min-w-0 flex-1">
        <label for="messenger-page-id" class="text-sm font-medium">Facebook Page ID</label>
        <input id="messenger-page-id" v-model="form.page_id" name="page_id" autocomplete="off"
          required inputmode="numeric" pattern="[0-9]+" placeholder="123456789012345…"
          class="mt-1 w-full min-w-0 rounded border px-3 py-2 tabular-nums focus-visible:outline-2">
      </div>
      <button type="submit" :disabled="saving"
        class="w-full rounded bg-black px-4 py-2 text-white disabled:opacity-50 sm:w-auto focus-visible:outline-2">
        {{ saving ? 'Saving…' : 'Connect Page' }}</button>
    </form>
  </template>
</section>
</template>
