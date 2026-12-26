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
<section aria-labelledby="widgets-heading" class="min-w-0">
  <header class="page-head flex flex-wrap items-start justify-between gap-3">
    <div class="min-w-0">
      <h2 id="widgets-heading" class="section-title">Website widget</h2>
      <p class="section-sub">Add the install snippet to your shop site. Only the origins you list can use it.</p>
    </div>
    <span v-if="!loading" class="badge shrink-0" :class="widgets.length ? 'badge-indigo' : 'badge-slate'">
      {{ widgets.length }} {{ widgets.length === 1 ? 'widget' : 'widgets' }}
    </span>
  </header>

  <p v-if="error" role="alert" class="alert-error mt-4">{{ error }}</p>
  <p v-if="notice" aria-live="polite" class="alert-ok mt-4">{{ notice }}</p>

  <form class="card mt-5" @submit.prevent="create">
    <h3 class="text-base font-semibold text-slate-900">Create a widget</h3>
    <p class="section-sub">Name it for your own reference, then list every site allowed to load it.</p>
    <div class="mt-4 grid gap-4 sm:grid-cols-2">
      <div class="min-w-0">
        <label for="widget-name" class="label">Name</label>
        <input id="widget-name" v-model="form.name" name="widget_name" autocomplete="off"
          placeholder="Main shop…" class="input">
        <p class="mt-1.5 text-xs text-slate-500">Optional. Only you see this name.</p>
      </div>
      <div class="min-w-0">
        <label for="widget-origins" class="label">Allowed origins (one per line)</label>
        <textarea id="widget-origins" v-model="form.origins" name="allowed_origins" rows="2" required
          placeholder="https://yourshop.com…" spellcheck="false" aria-describedby="widget-origins-help"
          class="input"></textarea>
        <p id="widget-origins-help" class="mt-1.5 text-xs text-slate-500">
          One origin per line, e.g. https://yourshop.com. The widget will not load anywhere else.
        </p>
      </div>
    </div>
    <div class="mt-4 flex flex-wrap items-center gap-3">
      <button type="submit" :disabled="saving" class="btn-primary w-full sm:w-auto">
        {{ saving ? 'Creating…' : 'Create widget' }}
      </button>
      <p class="text-xs text-slate-500">You will get the install snippet as soon as it is created.</p>
    </div>
  </form>

  <div class="mt-6 flex flex-wrap items-center justify-between gap-2">
    <h3 class="text-base font-semibold text-slate-900">Your widgets</h3>
    <span v-if="!loading && widgets.length" class="text-xs font-medium text-slate-500">
      {{ widgets.filter(w => w.is_active).length }} active
    </span>
  </div>

  <div v-if="loading" class="empty mt-3" aria-live="polite">Loading widgets…</div>
  <div v-else-if="!widgets.length" class="empty mt-3">
    <p class="font-semibold text-slate-700">No widgets yet</p>
    <p class="mt-1">Create one above to get your install snippet, then paste it into your shop site.</p>
  </div>
  <ul v-else class="mt-3 space-y-3">
    <li v-for="w in widgets" :key="w.id" class="card min-w-0">
      <div class="flex flex-wrap items-start justify-between gap-2">
        <strong class="min-w-0 break-words text-slate-900">{{ w.name || 'Untitled widget' }}</strong>
        <span class="badge shrink-0" :class="w.is_active ? 'badge-indigo' : 'badge-slate'">
          {{ w.is_active ? 'Active' : 'Disabled' }}
        </span>
      </div>

      <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
        <div class="min-w-0">
          <dt class="text-xs font-semibold tracking-wide text-slate-500 uppercase">Widget ID</dt>
          <dd class="mt-1 font-mono text-xs break-all text-slate-700" translate="no">{{ w.public_id }}</dd>
        </div>
        <div class="min-w-0">
          <dt class="text-xs font-semibold tracking-wide text-slate-500 uppercase">Allowed origins</dt>
          <dd class="mt-1.5 flex flex-wrap gap-1.5">
            <span v-for="origin in (w.allowed_origins || [])" :key="origin"
              class="max-w-full rounded-full bg-indigo-50 px-2.5 py-1 text-xs font-medium break-all text-indigo-700">
              {{ origin }}
            </span>
            <span v-if="!(w.allowed_origins || []).length" class="text-slate-500">None listed</span>
          </dd>
        </div>
      </dl>

      <div class="mt-4 overflow-hidden rounded-xl bg-slate-900">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-800 px-3.5 py-2">
          <span :id="'snippet-label-' + w.id" class="text-xs font-semibold tracking-wide text-slate-300 uppercase">
            Install snippet
          </span>
          <button type="button"
            class="inline-flex min-h-9 items-center rounded-lg border border-slate-700 bg-slate-800 px-3 text-xs font-semibold text-white transition-colors hover:bg-slate-700 focus-visible:outline-2 focus-visible:outline-indigo-400"
            :aria-label="'Copy install snippet for ' + (w.name || 'untitled widget')" @click="copy(w)">
            Copy snippet
          </button>
        </div>
        <pre :aria-labelledby="'snippet-label-' + w.id"
          class="overflow-x-auto px-3.5 py-3 select-all"><code class="font-mono text-xs leading-5 break-all whitespace-pre-wrap text-slate-100" translate="no">{{ snippet(w) }}</code></pre>
      </div>
      <p class="mt-1.5 text-xs text-slate-500">Paste this into your shop site on one of the allowed origins above.</p>

      <div class="mt-4 flex flex-wrap gap-2 border-t border-slate-100 pt-4">
        <button type="button" class="btn-ghost btn-sm"
          :aria-label="(w.is_active ? 'Disable ' : 'Enable ') + (w.name || 'untitled widget')"
          @click="toggle(w)">{{ w.is_active ? 'Disable' : 'Enable' }}</button>
        <button type="button" class="btn-danger btn-sm"
          :aria-label="'Delete ' + (w.name || 'untitled widget')" @click="remove(w)">Delete</button>
      </div>
    </li>
  </ul>
</section>
</template>
