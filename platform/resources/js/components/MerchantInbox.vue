<script setup>
import { computed, onMounted, ref } from 'vue';

const props = defineProps({
  shopId: { type: Number, required: true },
  shopName: { type: String, required: true },
});

const baseUrl = computed(() => `/merchant/shops/${props.shopId}/inbox/conversations`);
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

const statusFilter = ref('');
const page = ref(1);
const meta = ref({ current_page: 1, last_page: 1, total: 0 });
const unansweredHandoffCount = ref(0);
const items = ref([]);
const listLoading = ref(false);
const listError = ref('');

const selectedId = ref(null);
const detail = ref(null);
const detailLoading = ref(false);
const actionNotice = ref('');
const actionError = ref('');
const replyBody = ref('');
const sending = ref(false);

async function apiFetch(url, options = {}) {
  const res = await fetch(url, {
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-CSRF-TOKEN': csrf(),
      ...(options.headers || {}),
    },
    ...options,
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data.error || data.message || `Request failed (${res.status})`);
  return data;
}

async function loadList(targetPage = 1) {
  listLoading.value = true;
  listError.value = '';
  try {
    const qs = new URLSearchParams({ page: String(targetPage), per_page: '20' });
    if (statusFilter.value) qs.set('status', statusFilter.value);
    const data = await apiFetch(`${baseUrl.value}?${qs.toString()}`);
    items.value = data.data || [];
    meta.value = data.meta || { current_page: 1, last_page: 1, total: 0 };
    unansweredHandoffCount.value = data.unanswered_handoff_count || 0;
    page.value = meta.value.current_page;
  } catch (e) {
    listError.value = e.message;
  } finally {
    listLoading.value = false;
  }
}

async function openConversation(id) {
  selectedId.value = id;
  detailLoading.value = true;
  actionError.value = '';
  actionNotice.value = '';
  try {
    detail.value = await apiFetch(`${baseUrl.value}/${id}`);
  } catch (e) {
    actionError.value = e.message;
  } finally {
    detailLoading.value = false;
  }
}

async function setStatus(status) {
  if (!selectedId.value) return;
  actionError.value = '';
  actionNotice.value = '';
  try {
    await apiFetch(`${baseUrl.value}/${selectedId.value}/status`, {
      method: 'PATCH',
      body: JSON.stringify({ status }),
    });
    actionNotice.value = `Status updated to ${status.toUpperCase()}.`;
    await Promise.all([loadList(page.value), openConversation(selectedId.value)]);
  } catch (e) {
    actionError.value = e.message;
  }
}

async function setAssignee(event) {
  if (!selectedId.value) return;
  const raw = event.target.value;
  actionError.value = '';
  actionNotice.value = '';
  try {
    await apiFetch(`${baseUrl.value}/${selectedId.value}/assign`, {
      method: 'PATCH',
      body: JSON.stringify({ assigned_user_id: raw ? Number(raw) : null }),
    });
    actionNotice.value = 'Assignment updated.';
    await Promise.all([loadList(page.value), openConversation(selectedId.value)]);
  } catch (e) {
    actionError.value = e.message;
  }
}

async function submitReply() {
  if (!selectedId.value || !replyBody.value.trim()) {
    actionError.value = 'Enter a reply message.';
    return;
  }
  sending.value = true;
  actionError.value = '';
  actionNotice.value = '';
  try {
    await apiFetch(`${baseUrl.value}/${selectedId.value}/replies`, {
      method: 'POST',
      body: JSON.stringify({ body: replyBody.value.trim(), client_message_id: `ui-${Date.now()}` }),
    });
    replyBody.value = '';
    actionNotice.value = 'Manual reply recorded.';
    await Promise.all([loadList(page.value), openConversation(selectedId.value)]);
  } catch (e) {
    actionError.value = e.message;
  } finally {
    sending.value = false;
  }
}

const canReply = computed(() => {
  const c = detail.value?.conversation;
  return Boolean(c && c.inbox_status !== 'closed' && c.handling_mode === 'human');
});

onMounted(() => loadList(1));
</script>

<template>
  <main class="mx-auto max-w-6xl p-4 space-y-4">
    <header class="flex flex-wrap items-center justify-between gap-2 border-b pb-3">
      <div>
        <h1 class="text-lg font-semibold">{{ shopName }} — Inbox</h1>
        <p class="text-xs text-slate-600">Unanswered handoffs: <strong>{{ unansweredHandoffCount }}</strong></p>
      </div>
      <div class="flex items-center gap-2">
        <label for="inbox-filter" class="sr-only">Filter status</label>
        <select id="inbox-filter" v-model="statusFilter" class="rounded border px-2 py-1 text-sm bg-white" @change="loadList(1)">
          <option value="">All</option>
          <option value="open">Open</option>
          <option value="human">Human Handoff</option>
          <option value="closed">Closed</option>
        </select>
        <button type="button" class="rounded border px-3 py-1 text-sm bg-white" @click="loadList(page)">Refresh</button>
      </div>
    </header>

    <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
      <section class="rounded border bg-white p-3 space-y-2">
        <p v-if="listLoading" class="text-sm text-slate-500">Loading conversations...</p>
        <p v-else-if="listError" role="alert" class="text-sm text-red-600">{{ listError }}</p>
        <p v-else-if="!items.length" class="text-sm text-slate-500">No conversations found.</p>
        <ul v-else class="divide-y">
          <li v-for="c in items" :key="c.id" class="py-2">
            <button type="button" class="w-full text-left" @click="openConversation(c.id)">
              <div class="flex items-center justify-between text-sm font-medium">
                <span>{{ c.customer_label }}</span>
                <span class="rounded px-1.5 py-0.5 text-xs uppercase bg-slate-100">{{ c.handling_mode }}</span>
              </div>
              <p class="text-xs text-slate-500">{{ c.channel_type }} · {{ c.inbox_status }} · {{ c.takeover_status }} · apology: {{ c.timeout_apology_status }}</p>
            </button>
          </li>
        </ul>
        <div v-if="meta.last_page > 1" class="flex items-center justify-between pt-2 text-xs">
          <button type="button" class="rounded border px-2 py-1" :disabled="page <= 1" @click="loadList(page - 1)">Prev</button>
          <span>Page {{ meta.current_page }} / {{ meta.last_page }}</span>
          <button type="button" class="rounded border px-2 py-1" :disabled="page >= meta.last_page" @click="loadList(page + 1)">Next</button>
        </div>
      </section>

      <section class="rounded border bg-white p-3 md:col-span-2 space-y-3">
        <p v-if="!selectedId" class="text-sm text-slate-500">Select a conversation to view history and actions.</p>
        <p v-else-if="detailLoading" class="text-sm text-slate-500">Loading conversation...</p>
        <template v-else-if="detail">
          <div class="flex flex-wrap items-center justify-between gap-2 border-b pb-2">
            <div>
              <h2 class="text-sm font-semibold">{{ detail.conversation.customer_label }}</h2>
              <p class="text-xs text-slate-600">Mode: {{ detail.conversation.handling_mode }} · Status: {{ detail.conversation.inbox_status }} · Apology: {{ detail.conversation.timeout_apology_status }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
              <label for="assignee" class="sr-only">Assignee</label>
              <select id="assignee" class="rounded border px-2 py-1 text-xs" :value="detail.conversation.assigned_user_id || ''" @change="setAssignee">
                <option value="">Unassigned</option>
                <option v-for="m in detail.authorized_assignees" :key="m.user_id" :value="m.user_id">{{ m.name }} ({{ m.role }})</option>
              </select>
              <button v-if="detail.conversation.handling_mode !== 'human' && detail.conversation.inbox_status !== 'closed'" type="button" class="rounded border px-2 py-1 text-xs" @click="setStatus('human')">Take Over (HUMAN)</button>
              <button v-if="detail.conversation.handling_mode === 'human' || detail.conversation.inbox_status === 'closed'" type="button" class="rounded border px-2 py-1 text-xs" @click="setStatus('open')">Set OPEN / AI</button>
              <button v-if="detail.conversation.inbox_status !== 'closed'" type="button" class="rounded border px-2 py-1 text-xs" @click="setStatus('closed')">Close</button>
            </div>
          </div>

          <p v-if="actionError" role="alert" class="text-xs text-red-600">{{ actionError }}</p>
          <p v-if="actionNotice" aria-live="polite" class="text-xs text-emerald-700">{{ actionNotice }}</p>

          <div class="max-h-80 space-y-2 overflow-y-auto border rounded p-2 bg-slate-50">
            <p v-if="!detail.messages.length" class="text-xs text-slate-500">No messages yet.</p>
            <article v-for="m in detail.messages" :key="m.id" class="rounded bg-white p-2 text-sm border">
              <div class="flex justify-between text-xs text-slate-500">
                <span class="font-medium uppercase">{{ m.role }}</span>
                <span>{{ m.delivery_status }}</span>
              </div>
              <p class="mt-1 whitespace-pre-wrap">{{ m.body }}</p>
            </article>
          </div>

          <form class="space-y-2" @submit.prevent="submitReply">
            <label for="reply-body" class="block text-xs font-medium">Manual reply</label>
            <textarea id="reply-body" v-model="replyBody" rows="2" class="w-full rounded border p-2 text-sm" :disabled="!canReply || sending" :placeholder="canReply ? 'Type manual reply...' : 'Take over (HUMAN mode) on an open conversation to reply.'"></textarea>
            <button type="submit" class="rounded bg-slate-900 px-3 py-1.5 text-xs text-white disabled:opacity-50" :disabled="!canReply || sending">{{ sending ? 'Sending...' : 'Send Reply' }}</button>
          </form>
        </template>
      </section>
    </div>
  </main>
</template>
