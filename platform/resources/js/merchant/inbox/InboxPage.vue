<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { RequestError, send } from '../api';
import ConversationList from './ConversationList.vue';
import ConversationThread from './ConversationThread.vue';
import type { ConversationDetail, ConversationPage, StatusFilter } from './types';

const props = defineProps<{ shopId: number; shopName: string; currency: string; isOwnerOrAdmin: boolean }>();
const shopUrl = `/merchant/shops/${props.shopId}`;
const baseUrl = computed(() => `/merchant/shops/${props.shopId}/inbox/conversations`);

const filter = ref<StatusFilter>('');
const list = ref<ConversationPage>({ unanswered_handoff_count: 0, unprocessed_messages: 0, server_problems: [], channel_problems: [], data: [], meta: { current_page: 1, last_page: 1, total: 0 } });
const listBusy = ref(false);
const listProblem = ref('');
const selectedId = ref<number | null>(null);
const detail = ref<ConversationDetail | null>(null);
const detailProblem = ref('');

const messageOf = (error: unknown): string => (error instanceof RequestError ? error.message : 'Something went wrong. Reload the page.');

/** Counts the requests, so a slow old answer never replaces the list somebody asked for later. */
let latest = 0;

async function loadList(page: number): Promise<void> {
  const mine = ++latest;
  listBusy.value = true;
  try {
    const wanted: Record<string, string> = filter.value === 'unassigned' ? { status: 'open', assigned_user_id: 'unassigned' } : { status: filter.value };
    const query = new URLSearchParams({ page: String(page), per_page: '20', ...wanted });
    const answer = await send<ConversationPage>('GET', `${baseUrl.value}?${query}`);
    if (mine !== latest) return;
    list.value = answer;
    listProblem.value = '';
  } catch (error) {
    if (mine === latest) listProblem.value = messageOf(error);
  } finally {
    if (mine === latest) listBusy.value = false;
  }
}

async function open(id: number): Promise<void> {
  if (id !== selectedId.value) detail.value = null;
  selectedId.value = id;
  detailProblem.value = '';
  try {
    const answer = await send<ConversationDetail>('GET', `${baseUrl.value}/${id}`);
    // Another chat may have been opened while this one was on its way.
    if (selectedId.value === id) detail.value = answer;
  } catch (error) {
    if (selectedId.value === id) detailProblem.value = messageOf(error);
  }
}

async function refresh(): Promise<void> {
  await Promise.all([loadList(list.value.meta.current_page), selectedId.value === null ? undefined : open(selectedId.value)]);
}

function close(): void {
  selectedId.value = null;
  detail.value = null;
  detailProblem.value = '';
}

/** New messages appear without a click. A page nobody looks at asks nothing. */
const REFRESH_MS = 30_000;
let timer: number | undefined;
onMounted(() => {
  void loadList(1);
  // "Open the chat" on an order leads here.
  const wanted = Number(new URLSearchParams(location.search).get('chat'));
  if (wanted) void open(wanted);
  timer = window.setInterval(() => { if (!document.hidden && !listBusy.value) void refresh(); }, REFRESH_MS);
});
onBeforeUnmount(() => window.clearInterval(timer));
</script>

<template>
  <main class="mx-auto max-w-6xl space-y-4 p-4">
    <header class="flex flex-wrap items-center justify-between gap-2 border-b pb-3">
      <div>
        <h1 class="text-lg font-semibold">{{ shopName }} – Inbox</h1>
        <p class="text-xs text-slate-600">Chats handed to a person and not answered yet: <strong>{{ list.unanswered_handoff_count }}</strong></p>
      </div>
      <div class="flex flex-wrap items-center gap-2 text-sm">
        <a :href="`${shopUrl}/order-list`" class="inline-flex min-h-11 items-center underline">Orders</a>
        <label for="inbox-filter" class="sr-only">Show</label>
        <select id="inbox-filter" v-model="filter" class="rounded border bg-white px-2 py-1" @change="loadList(1)">
          <option value="">All chats</option>
          <option value="open">Not closed</option>
          <option value="waiting_merchant">Waiting for you</option>
          <option value="unassigned">Assigned to nobody</option>
          <option value="human">With a person</option>
          <option value="closed">Closed</option>
        </select>
        <button type="button" class="rounded border bg-white px-3 py-1" @click="refresh">Refresh</button>
      </div>
    </header>

    <p v-for="text in list.server_problems" :key="text" role="alert" class="rounded border border-red-300 bg-red-50 p-3 text-sm">{{ text }}</p>
    <p v-for="channel in list.channel_problems" :key="channel" role="alert" class="rounded border border-red-300 bg-red-50 p-3 text-sm">{{ channel }}</p>
    <p v-if="list.unprocessed_messages > 0" role="alert" class="rounded border border-amber-300 bg-amber-50 p-3 text-sm">
      {{ list.unprocessed_messages }} {{ list.unprocessed_messages === 1 ? 'message' : 'messages' }} from customers could not be processed and cannot be shown here. Look at the channel's own inbox.
    </p>

    <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
      <!-- On a phone there is room for one of them: the chats, or the one that is open. -->
      <ConversationList :class="{ 'hidden md:block': selectedId !== null }" :chats="list.data" :page="list.meta" :selected-id="selectedId" :busy="listBusy" :problem="listProblem" @open="open" @go="loadList" />
      <section class="min-w-0 rounded border bg-white p-3 md:col-span-2" :class="{ 'hidden md:block': selectedId === null }" aria-label="Chat">
        <button v-if="selectedId !== null" type="button" class="mb-3 rounded border px-3 py-1 text-sm md:hidden" @click="close">Back to the chats</button>
        <p v-if="selectedId === null" class="text-sm text-slate-600">Choose a chat to read and answer it.</p>
        <p v-if="detailProblem" role="alert" class="text-sm text-red-700">{{ detailProblem }}</p>
        <p v-else-if="selectedId !== null && !detail" class="text-sm text-slate-600">Loading the chat…</p>
        <ConversationThread v-if="detail" :key="detail.conversation.id" :detail="detail" :chat-url="`${baseUrl}/${detail.conversation.id}`" :base="shopUrl" :currency="currency" :is-owner-or-admin="isOwnerOrAdmin" @changed="refresh" />
      </section>
    </div>
  </main>
</template>
