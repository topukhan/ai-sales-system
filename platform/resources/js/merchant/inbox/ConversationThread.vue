<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { send } from '../api';
import { useForm } from '../useForm';
import MessageItem from './MessageItem.vue';
import ReplyForm from './ReplyForm.vue';
import { adLabel, statusLabel, waitingLabel } from './labels';
import type { ConversationDetail } from './types';

const props = defineProps<{ detail: ConversationDetail; chatUrl: string }>();
const emit = defineEmits<{ changed: [] }>();

const { busy, problem, notice, submit } = useForm();
const chat = computed(() => props.detail.conversation);
const isClosed = computed(() => chat.value.inbox_status === 'closed');
const isHuman = computed(() => chat.value.handling_mode === 'human');

/** The newest message is at the end, so that is where the list starts and stays. */
const list = ref<HTMLElement | null>(null);
watch([list, () => props.detail.messages.at(-1)?.id], () => list.value?.scrollTo({ top: list.value.scrollHeight }), { flush: 'post' });

function change(path: 'status' | 'assign', body: Record<string, unknown>, done: string): Promise<void> {
  return submit(async () => {
    await send('PATCH', `${props.chatUrl}/${path}`, body);
    emit('changed');
    return done;
  });
}

function assign(event: Event): Promise<void> {
  const { value } = event.target as HTMLSelectElement;
  return change('assign', { assigned_user_id: value === '' ? null : Number(value) }, 'Assignment changed.');
}
</script>

<template>
  <div class="space-y-3">
    <div class="flex flex-wrap items-center justify-between gap-2 border-b pb-2">
      <div class="min-w-0">
        <h2 class="truncate text-sm font-semibold">{{ chat.customer_label }}</h2>
        <p class="text-xs text-slate-600">{{ statusLabel(chat) }} · answered by {{ isHuman ? 'a person' : 'the AI' }}</p>
        <p v-if="chat.waiting_reason" class="text-xs text-amber-800">{{ waitingLabel(chat) }}</p>
        <p v-if="chat.ad_reference" class="break-words text-xs text-slate-600">Came through: {{ adLabel(chat.ad_reference) }}</p>
      </div>
      <div class="flex flex-wrap items-center gap-2 text-xs">
        <label for="assignee" class="sr-only">Assigned to</label>
        <select id="assignee" class="rounded border px-2 py-1" :value="chat.assigned_user_id ?? ''" :disabled="busy" @change="assign">
          <option value="">Nobody</option>
          <option v-for="person in detail.authorized_assignees" :key="person.user_id" :value="person.user_id">{{ person.name }} ({{ person.role }})</option>
        </select>
        <button v-if="!isHuman && !isClosed" type="button" class="rounded border px-2 py-1" :disabled="busy" @click="change('status', { status: 'human' }, 'You answer this chat now.')">Take over</button>
        <button v-if="isHuman || isClosed" type="button" class="rounded border px-2 py-1" :disabled="busy" @click="change('status', { status: 'open' }, 'The chat is open and with the AI.')">{{ isClosed ? 'Open again' : 'Give back to the AI' }}</button>
        <button v-if="!isClosed" type="button" class="rounded border px-2 py-1" :disabled="busy" @click="change('status', { status: 'closed' }, 'The chat is closed.')">Close</button>
      </div>
    </div>

    <p v-if="problem" role="alert" class="text-sm text-red-700">{{ problem }}</p>
    <p v-if="notice" role="status" class="text-sm text-emerald-800">{{ notice }}</p>

    <div ref="list" class="max-h-96 space-y-2 overflow-y-auto rounded border bg-slate-50 p-2" tabindex="0" role="log" aria-label="Messages">
      <p v-if="!detail.messages.length" class="text-sm text-slate-600">No messages yet.</p>
      <MessageItem v-for="message in detail.messages" :key="message.id" :message="message" />
    </div>

    <ReplyForm :chat-url="chatUrl" :can-reply="isHuman && !isClosed" @saved="$emit('changed')" />
  </div>
</template>
