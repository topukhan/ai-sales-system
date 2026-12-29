<script setup lang="ts">
import { reasonLabels, statusLabel, timeLabel } from './labels';
import type { ConversationSummary, PageInfo } from './types';

defineProps<{ chats: ConversationSummary[]; page: PageInfo; selectedId: number | null; busy: boolean; problem: string }>();
defineEmits<{ open: [id: number]; go: [page: number] }>();
</script>

<template>
  <section class="space-y-2 rounded border bg-white p-3" aria-label="Chats" :aria-busy="busy">
    <p v-if="problem" role="alert" class="text-sm text-red-700">{{ problem }}</p>
    <p v-else-if="busy && !chats.length" class="text-sm text-slate-600">Loading chats…</p>
    <p v-else-if="!chats.length" class="text-sm text-slate-600">No chats found.</p>
    <ul v-else class="divide-y">
      <li v-for="chat in chats" :key="chat.id">
        <button
          type="button"
          class="w-full rounded px-1 py-2 text-left hover:bg-slate-50"
          :class="{ 'bg-slate-100': chat.id === selectedId }"
          :aria-current="chat.id === selectedId ? 'true' : undefined"
          @click="$emit('open', chat.id)"
        >
          <span class="flex items-center justify-between gap-2 text-sm font-medium">
            <span class="min-w-0 truncate">{{ chat.customer_label }}</span>
            <span class="shrink-0 rounded bg-slate-100 px-1.5 py-0.5 text-xs">{{ chat.handling_mode === 'human' ? 'Person' : 'AI' }}</span>
          </span>
          <span class="block text-xs text-slate-600">{{ chat.channel_type }} · {{ statusLabel(chat) }}</span>
          <span v-if="chat.last_customer_message_at" class="block text-xs text-slate-600">Customer wrote: {{ timeLabel(chat.last_customer_message_at) }}</span>
          <span v-if="chat.inbox_status !== 'closed'" class="block text-xs text-slate-600">Assigned to: {{ chat.assigned_to ?? 'nobody' }}</span>
          <span v-if="chat.open_questions" class="mt-1 inline-block rounded bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-900">{{ chat.open_questions === 1 ? '1 question to answer' : `${chat.open_questions} questions to answer` }}</span>
          <span v-if="chat.pending_orders" class="mt-1 inline-block rounded bg-indigo-100 px-1.5 py-0.5 text-xs font-medium text-indigo-900">{{ chat.pending_orders === 1 ? '1 order to approve' : `${chat.pending_orders} orders to approve` }}</span>
          <span v-for="reason in reasonLabels(chat)" :key="reason" class="block text-xs text-amber-800">{{ reason }}</span>
        </button>
      </li>
    </ul>
    <div v-if="page.last_page > 1" class="flex items-center justify-between pt-2 text-xs">
      <button type="button" class="rounded border px-2 py-1 disabled:opacity-50" :disabled="busy || page.current_page <= 1" @click="$emit('go', page.current_page - 1)">Previous</button>
      <span>Page {{ page.current_page }} of {{ page.last_page }}</span>
      <button type="button" class="rounded border px-2 py-1 disabled:opacity-50" :disabled="busy || page.current_page >= page.last_page" @click="$emit('go', page.current_page + 1)">Next</button>
    </div>
  </section>
</template>
