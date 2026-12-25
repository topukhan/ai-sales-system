<script setup>
import { onMounted, reactive, ref } from 'vue';
const pages = ref([]); const loading = ref(true); const saving = ref(false);
const error = ref(''); const notice = ref('');
const form = reactive({ page_id: '', page_access_token: '' });
const tokenInputs = reactive({});
const aiKey = ref(null); const aiKeyInput = ref('');
const csrf = document.querySelector('meta[name=csrf-token]').content;
// Show the server's exact validation reason (e.g. token belongs to a
// different Page) instead of a generic failure.
async function serverError(res, fallback) {
  try {
    const data = await res.json();
    return data?.errors?.page_access_token?.[0]
      || data?.errors?.page_id?.[0] || fallback;
  } catch { return fallback; }
}
const headers = { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf };
async function load() {
  loading.value = true;
  try {
    const res = await fetch('/messenger/pages', { headers: { Accept: 'application/json' } });
    if (!res.ok) throw new Error();
    pages.value = await res.json();
    const keyRes = await fetch('/ai/key', { headers: { Accept: 'application/json' } });
    if (keyRes.ok) aiKey.value = await keyRes.json();
  } catch { error.value = 'Could not load Messenger pages.'; }
  loading.value = false;
}
async function add() {
  error.value = ''; notice.value = ''; saving.value = true;
  const res = await fetch('/messenger/pages', { method: 'POST', headers,
    body: JSON.stringify({ page_id: form.page_id.trim(),
      page_access_token: form.page_access_token.trim() || null }) });
  saving.value = false;
  if (!res.ok) { error.value = await serverError(res, 'Could not connect page. Check the numeric Page ID (it may already be connected).'); return; }
  form.page_id = ''; form.page_access_token = ''; notice.value = 'Messenger page connected.'; load();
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
async function saveToken(p) {
  error.value = ''; notice.value = '';
  const res = await fetch('/messenger/pages/' + p.id, { method: 'PATCH', headers,
    body: JSON.stringify({ page_access_token: (tokenInputs[p.id] || '').trim() }) });
  if (!res.ok) { error.value = await serverError(res, 'Could not save token. Paste the full Page access token.'); return; }
  tokenInputs[p.id] = ''; notice.value = 'Page token saved (encrypted).'; load();
}
async function removeToken(p) {
  if (!confirm('Remove the saved token for page ' + p.page_id + '?')) return;
  const res = await fetch('/messenger/pages/' + p.id, { method: 'PATCH', headers,
    body: JSON.stringify({ page_access_token: null }) });
  if (!res.ok) { error.value = 'Could not remove token.'; return; }
  notice.value = 'Page token removed.'; load();
}
async function saveAiKey() {
  error.value = ''; notice.value = '';
  const res = await fetch('/ai/key', { method: 'PUT', headers,
    body: JSON.stringify({ gemini_api_key: aiKeyInput.value.trim() }) });
  if (!res.ok) { error.value = 'Could not save Gemini key. Paste the full key.'; return; }
  aiKeyInput.value = ''; notice.value = 'Gemini key saved (encrypted).'; load();
}
async function removeAiKey() {
  if (!confirm('Remove your Gemini key? The platform key will be used instead.')) return;
  const res = await fetch('/ai/key', { method: 'DELETE',
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf } });
  if (!res.ok) { error.value = 'Could not remove Gemini key.'; return; }
  notice.value = 'Gemini key removed.'; load();
}
onMounted(load);
</script>
<template>
<section class="mt-12" aria-labelledby="messenger-heading">
  <h2 id="messenger-heading" class="text-2xl font-semibold">Messenger</h2>
  <p class="mt-1 text-sm text-gray-600">Connect your Facebook Page and paste its access token.
    Tokens are verified with Facebook for this Page ID, then stored encrypted and never shown again; paste a new one to rotate.</p>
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
        <span class="w-full text-sm" :class="p.has_token ? 'text-green-700' : 'text-amber-700'">
          {{ p.has_token ? 'Token saved' : 'No token saved yet' }}</span>
        <form class="flex w-full min-w-0 flex-col gap-2 sm:flex-row"
          @submit.prevent="saveToken(p)">
          <label class="sr-only" :for="'messenger-token-' + p.id">
            Page access token for {{ p.page_id }}</label>
          <input :id="'messenger-token-' + p.id" v-model="tokenInputs[p.id]"
            type="password" name="page_access_token" autocomplete="off" required
            placeholder="Paste Page access token to save / rotate…"
            class="min-w-0 flex-1 rounded border px-3 py-2 focus-visible:outline-2">
          <button type="submit"
            class="rounded bg-black px-4 py-2 text-white focus-visible:outline-2">Save token</button>
          <button v-if="p.has_token" type="button" @click="removeToken(p)"
            class="text-red-600 underline focus-visible:outline-2">Remove token</button>
        </form>
      </li>
    </ul>
    <form class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end" @submit.prevent="add">
      <div class="min-w-0 flex-1">
        <label for="messenger-page-id" class="text-sm font-medium">Facebook Page ID</label>
        <input id="messenger-page-id" v-model="form.page_id" name="page_id" autocomplete="off"
          required inputmode="numeric" pattern="[0-9]+" placeholder="123456789012345…"
          class="mt-1 w-full min-w-0 rounded border px-3 py-2 tabular-nums focus-visible:outline-2">
      </div>
      <div class="min-w-0 flex-1">
        <label for="messenger-token-new" class="text-sm font-medium">Page access token</label>
        <input id="messenger-token-new" v-model="form.page_access_token" type="password"
          name="page_access_token" autocomplete="off" placeholder="Paste token (optional, can add later)…"
          class="mt-1 w-full min-w-0 rounded border px-3 py-2 focus-visible:outline-2">
      </div>
      <button type="submit" :disabled="saving"
        class="w-full rounded bg-black px-4 py-2 text-white disabled:opacity-50 sm:w-auto focus-visible:outline-2">
        {{ saving ? 'Saving…' : 'Connect Page' }}</button>
    </form>
    <div class="mt-8 rounded border px-4 py-3">
      <h3 class="font-semibold">Your Gemini API key (optional)</h3>
      <p class="mt-1 text-sm text-gray-600">
        {{ aiKey && aiKey.has_key ? 'Your key is saved and used for your shop.'
          : 'No key saved: the platform key is used. Add your own to use your quota.' }}
        Stored encrypted, never shown again.</p>
      <form class="mt-3 flex min-w-0 flex-col gap-2 sm:flex-row" @submit.prevent="saveAiKey">
        <label class="sr-only" for="gemini-api-key">Gemini API key</label>
        <input id="gemini-api-key" v-model="aiKeyInput" type="password" name="gemini_api_key"
          autocomplete="off" required placeholder="Paste Gemini API key to save / rotate…"
          class="min-w-0 flex-1 rounded border px-3 py-2 focus-visible:outline-2">
        <button type="submit"
          class="rounded bg-black px-4 py-2 text-white focus-visible:outline-2">Save key</button>
        <button v-if="aiKey && aiKey.has_key" type="button" @click="removeAiKey"
          class="text-red-600 underline focus-visible:outline-2">Remove key</button>
      </form>
    </div>
  </template>
</section>
</template>
