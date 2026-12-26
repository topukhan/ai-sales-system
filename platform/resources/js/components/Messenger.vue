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
<section aria-labelledby="messenger-heading" class="min-w-0">
  <header class="page-head flex flex-wrap items-start justify-between gap-3">
    <div class="min-w-0">
      <h2 id="messenger-heading" class="section-title">Messenger</h2>
      <p class="section-sub">Connect your Facebook Page so the assistant can reply there.
        Tokens are verified with Facebook for the Page ID, stored encrypted, and never shown again.</p>
    </div>
    <span v-if="!loading" class="badge shrink-0" :class="pages.length ? 'badge-indigo' : 'badge-slate'">
      {{ pages.length }} {{ pages.length === 1 ? 'page' : 'pages' }} connected
    </span>
  </header>

  <p v-if="error" role="alert" class="alert-error mt-4">{{ error }}</p>
  <p v-if="notice" aria-live="polite" class="alert-ok mt-4">{{ notice }}</p>
  <div v-if="loading" class="empty mt-5" aria-live="polite">Loading Messenger pages…</div>

  <template v-else>
    <form class="card mt-5" @submit.prevent="add">
      <h3 class="text-base font-semibold text-slate-900">Connect a Page</h3>
      <p class="section-sub">Enter the numeric Page ID. You can add the access token now or later.</p>
      <div class="mt-4 grid gap-4 sm:grid-cols-2">
        <div class="min-w-0">
          <label for="messenger-page-id" class="label">Facebook Page ID</label>
          <input id="messenger-page-id" v-model="form.page_id" name="page_id" autocomplete="off"
            required inputmode="numeric" pattern="[0-9]+" placeholder="123456789012345…"
            spellcheck="false" aria-describedby="messenger-page-id-help"
            class="input tabular-nums">
          <p id="messenger-page-id-help" class="mt-1.5 text-xs text-slate-500">Numbers only — the Page ID, not the Page name or URL.</p>
        </div>
        <div class="min-w-0">
          <label for="messenger-token-new" class="label">Page access token</label>
          <input id="messenger-token-new" v-model="form.page_access_token" type="password"
            name="page_access_token" autocomplete="off" spellcheck="false"
            placeholder="Paste token (optional, can add later)…"
            aria-describedby="messenger-token-new-help" class="input">
          <p id="messenger-token-new-help" class="mt-1.5 text-xs text-slate-500">
            Masked as you type. Stored encrypted and never shown again; paste a new one to rotate.
          </p>
        </div>
      </div>
      <button type="submit" :disabled="saving" class="btn-primary mt-4 w-full sm:w-auto">
        {{ saving ? 'Saving…' : 'Connect Page' }}
      </button>
    </form>

    <div class="mt-6 flex flex-wrap items-center justify-between gap-2">
      <h3 class="text-base font-semibold text-slate-900">Connected pages</h3>
      <span v-if="pages.length" class="text-xs font-medium text-slate-500">
        {{ pages.filter(p => p.is_active).length }} active
      </span>
    </div>

    <div v-if="!pages.length" class="empty mt-3">
      <p class="font-semibold text-slate-700">No Messenger page connected yet</p>
      <p class="mt-1">Connect a Page above, then save its access token so replies can be sent.</p>
    </div>
    <ul v-else class="mt-3 space-y-3">
      <li v-for="p in pages" :key="p.id" class="card min-w-0">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div class="min-w-0">
            <p class="text-xs font-semibold tracking-wide text-slate-500 uppercase">Facebook Page ID</p>
            <p class="mt-0.5 font-mono text-sm break-all text-slate-900 tabular-nums" translate="no">{{ p.page_id }}</p>
            <div class="mt-2 flex flex-wrap gap-1.5">
              <span class="badge" :class="p.is_active ? 'badge-indigo' : 'badge-slate'">
                {{ p.is_active ? 'Active' : 'Disabled' }}
              </span>
              <span class="badge" :class="p.has_token ? 'badge-indigo' : 'badge-amber'">
                {{ p.has_token ? 'Token saved' : 'No token saved yet' }}
              </span>
            </div>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <label :for="'messenger-active-' + p.id"
              class="flex min-h-10 cursor-pointer items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 text-sm font-medium text-slate-700">
              <input :id="'messenger-active-' + p.id" type="checkbox" :checked="p.is_active"
                name="is_active" class="h-5 w-5 shrink-0 accent-indigo-600 focus-visible:outline-2"
                @change="toggle(p, $event)">
              Active
            </label>
            <button type="button" class="btn-danger btn-sm"
              :aria-label="'Disconnect page ' + p.page_id" @click="remove(p)">Disconnect</button>
          </div>
        </div>

        <form class="mt-4 border-t border-slate-100 pt-4" @submit.prevent="saveToken(p)">
          <label :for="'messenger-token-' + p.id" class="label">
            {{ p.has_token ? 'Replace Page access token' : 'Add Page access token' }}
          </label>
          <div class="flex min-w-0 flex-col gap-2 sm:flex-row">
            <input :id="'messenger-token-' + p.id" v-model="tokenInputs[p.id]"
              type="password" name="page_access_token" autocomplete="off" required spellcheck="false"
              placeholder="Paste Page access token to save / rotate…"
              :aria-describedby="'messenger-token-help-' + p.id"
              class="input min-w-0 flex-1">
            <button type="submit" class="btn-primary w-full shrink-0 sm:w-auto">Save token</button>
            <button v-if="p.has_token" type="button" @click="removeToken(p)"
              class="btn-danger btn-sm w-full shrink-0 sm:w-auto">Remove token</button>
          </div>
          <p :id="'messenger-token-help-' + p.id" class="mt-1.5 text-xs text-slate-500">
            Masked as you type. Verified for this Page, stored encrypted, and never shown again.
          </p>
        </form>
      </li>
    </ul>

    <div class="card mt-5">
      <div class="flex flex-wrap items-start justify-between gap-2">
        <div class="min-w-0">
          <h3 class="text-base font-semibold text-slate-900">Your Gemini API key <span class="font-normal text-slate-500">(optional)</span></h3>
          <p class="section-sub">
            {{ aiKey && aiKey.has_key ? 'Your key is saved and used for your shop.'
              : 'No key saved: the platform key is used. Add your own to use your quota.' }}
          </p>
        </div>
        <span class="badge shrink-0" :class="aiKey && aiKey.has_key ? 'badge-indigo' : 'badge-slate'">
          {{ aiKey && aiKey.has_key ? 'Your key saved' : 'Platform key' }}
        </span>
      </div>
      <form class="mt-4" @submit.prevent="saveAiKey">
        <label for="gemini-api-key" class="label">
          {{ aiKey && aiKey.has_key ? 'Replace Gemini API key' : 'Gemini API key' }}
        </label>
        <div class="flex min-w-0 flex-col gap-2 sm:flex-row">
          <input id="gemini-api-key" v-model="aiKeyInput" type="password" name="gemini_api_key"
            autocomplete="off" required spellcheck="false"
            placeholder="Paste Gemini API key to save / rotate…"
            aria-describedby="gemini-api-key-help" class="input min-w-0 flex-1">
          <button type="submit" class="btn-primary w-full shrink-0 sm:w-auto">Save key</button>
          <button v-if="aiKey && aiKey.has_key" type="button" @click="removeAiKey"
            class="btn-danger btn-sm w-full shrink-0 sm:w-auto">Remove key</button>
        </div>
        <p id="gemini-api-key-help" class="mt-1.5 text-xs text-slate-500">
          Masked as you type. Stored encrypted and never shown again; paste a new one to rotate.
        </p>
      </form>
    </div>
  </template>
</section>
</template>
