<script setup>
import { onMounted, onUnmounted, reactive, ref } from 'vue';
const conversations = ref([]); const members = ref([]);
const selected = ref(null); const filter = ref('');
const reply = reactive({ body: '' });
const error = ref(''); const notice = ref('');
const csrf = document.querySelector('meta[name=csrf-token]').content;
let timer = null;
async function api(path, options = {}) {
  const res = await fetch(path, { headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf }, ...options });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data.message || 'Request failed.');
  return data;
}
async function load() {
  try {
    const q = filter.value ? `?status=${filter.value}` : '';
    const data = await api('/inbox/conversations' + q);
    conversations.value = data.conversations.data; members.value = data.members;
  } catch (e) { error.value = e.message; }
}
async function open(c) {
  error.value = ''; notice.value = '';
  try {
    selected.value = await api(`/inbox/conversations/${c.id}`);
    await api(`/inbox/conversations/${c.id}/read`, { method: 'POST', body: '{}' });
    selected.value.unread_count = 0; load();
  } catch (e) { error.value = e.message; }
}
async function sendReply() {
  error.value = ''; notice.value = '';
  try {
    const data = await api(`/inbox/conversations/${selected.value.id}/reply`,
      { method: 'POST', body: JSON.stringify(reply) });
    selected.value.messages.push(data.message);
    selected.value.status = data.status;
    reply.body = ''; notice.value = 'Reply sent.'; load();
  } catch (e) { error.value = e.message; }
}
async function setStatus(status) {
  error.value = ''; notice.value = '';
  try {
    const data = await api(`/inbox/conversations/${selected.value.id}/status`,
      { method: 'PATCH', body: JSON.stringify({ status }) });
    selected.value.status = data.status; notice.value = 'Status updated.'; load();
  } catch (e) { error.value = e.message; }
}
async function assign(userId) {
  error.value = ''; notice.value = '';
  try {
    const data = await api(`/inbox/conversations/${selected.value.id}/assign`,
      { method: 'PATCH', body: JSON.stringify({ assigned_user_id: userId ? Number(userId) : null }) });
    selected.value.assigned_user_id = data.assigned_user_id;
    selected.value.assignee = data.assignee; notice.value = 'Assignment updated.'; load();
  } catch (e) { error.value = e.message; }
}
onMounted(() => { load(); timer = setInterval(load, 10000); });
onUnmounted(() => clearInterval(timer));
</script>
<template><section class="mt-12">
<h2 class="text-2xl font-semibold">Inbox</h2>
<div class="mt-4 flex items-center gap-2">
<label class="text-sm text-gray-600">Status</label>
<select v-model="filter" class="rounded border px-2 py-1" @change="load">
<option value="">All</option><option value="open">Open</option>
<option value="waiting_merchant">Waiting merchant</option>
<option value="waiting_customer">Waiting customer</option>
<option value="closed">Closed</option></select>
<button class="underline" @click="load">Refresh</button></div>
<p v-if="error" class="mt-2 text-red-600">{{ error }}</p>
<p v-if="notice" class="mt-2 text-green-700">{{ notice }}</p>
<div class="mt-4 grid gap-4 md:grid-cols-2">
<ul class="space-y-2">
<li v-for="c in conversations" :key="c.id">
<button class="w-full rounded border px-4 py-3 text-left" @click="open(c)">
<span class="flex justify-between"><strong>#{{ c.id }} · {{ c.status }}</strong>
<span v-if="c.unread_count" class="rounded-full bg-black px-2 text-white">{{ c.unread_count }}</span></span>
<span class="mt-1 block truncate text-sm text-gray-600">{{ c.latest_message?.body || 'No messages yet' }}</span>
<span v-if="c.assignee" class="text-xs text-gray-500">Assigned: {{ c.assignee.name }}</span>
</button></li>
<li v-if="!conversations.length" class="text-gray-500">No conversations.</li>
</ul>
<div v-if="selected" class="rounded border px-4 py-3">
<div class="flex flex-wrap items-center gap-2">
<strong>#{{ selected.id }} · {{ selected.status }}</strong>
<select :value="selected.status" class="rounded border px-2 py-1" @change="setStatus($event.target.value)">
<option value="open">Open</option><option value="waiting_merchant">Waiting merchant</option>
<option value="waiting_customer">Waiting customer</option><option value="closed">Closed</option></select>
<select :value="selected.assigned_user_id || ''" class="rounded border px-2 py-1" @change="assign($event.target.value)">
<option value="">Unassigned</option>
<option v-for="m in members" :key="m.id" :value="m.id">{{ m.name }}</option></select>
</div>
<ul class="mt-4 space-y-2">
<li v-for="m in selected.messages" :key="m.id" class="rounded bg-gray-50 px-3 py-2">
<span class="text-xs font-semibold uppercase text-gray-500">{{ m.role }}</span>
<p>{{ m.body }}</p></li>
</ul>
<form class="mt-4 flex gap-2" @submit.prevent="sendReply">
<input v-model="reply.body" placeholder="Reply as merchant" class="flex-1 rounded border px-3 py-2">
<button class="rounded bg-black px-4 py-2 text-white">Send</button></form>
</div>
<p v-else class="text-gray-500">Select a conversation.</p>
</div>
</section></template>
