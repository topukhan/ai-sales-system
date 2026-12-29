<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { send } from '../api';
import { useForm } from '../useForm';
import ChatOrders from './ChatOrders.vue';
import MessageItem from './MessageItem.vue';
import QuestionList from './QuestionList.vue';
import ReplyForm from './ReplyForm.vue';
import { adLabel, reasonLabels, statusLabel } from './labels';
import type { ConversationDetail } from './types';

const props = defineProps<{ detail: ConversationDetail; chatUrl: string; base: string; currency: string; isOwnerOrAdmin: boolean }>();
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

function markPayment(messageId: number): Promise<void> {
  return submit(async () => {
    await send('POST', `${props.base}/claims`, { message_id: messageId });
    emit('changed');
    return 'Marked as a payment claim. Check it under Payments.';
  });
}

function retry(): Promise<void> {
  return submit(async () => {
    const { retrying } = await send<{ retrying: boolean }>('POST', `${props.chatUrl}/retry`);
    emit('changed');
    return retrying ? 'The AI tries again.' : 'There is nothing to try again now.';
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
        <p v-for="reason in reasonLabels(chat)" :key="reason" class="text-xs text-amber-800">{{ reason }}</p>
        <p v-if="chat.ad_reference" class="break-words text-xs text-slate-600">Came through: {{ adLabel(chat.ad_reference) }}</p>
      </div>
      <div class="flex flex-wrap items-center gap-2 text-xs">
        <label for="assignee">Assigned to</label>
        <select id="assignee" class="rounded border px-2 py-1" :value="chat.assigned_user_id ?? ''" :disabled="busy" @change="assign">
          <option value="">Nobody</option>
          <option v-for="person in detail.authorized_assignees" :key="person.user_id" :value="person.user_id">{{ person.name }} ({{ person.role }})</option>
        </select>
        <button v-if="chat.can_retry" type="button" class="min-h-11 rounded bg-slate-900 px-3 py-1 text-white disabled:opacity-50 md:min-h-0" :disabled="busy" @click="retry">Try again</button>
        <button v-if="!isHuman && !isClosed" type="button" class="rounded border px-2 py-1" :disabled="busy" @click="change('status', { status: 'human' }, 'You answer this chat now.')">Take over</button>
        <button v-if="isHuman || isClosed" type="button" class="rounded border px-2 py-1" :disabled="busy" @click="change('status', { status: 'open' }, 'The chat is open and with the AI.')">{{ isClosed ? 'Open again' : 'Give back to the AI' }}</button>
        <button v-if="!isClosed" type="button" class="rounded border px-2 py-1" :disabled="busy" @click="change('status', { status: 'closed' }, 'The chat is closed.')">Close</button>
      </div>
    </div>

    <p v-if="problem" role="alert" class="text-sm text-red-700">{{ problem }}</p>
    <p v-if="notice" role="status" class="text-sm text-emerald-800">{{ notice }}</p>

    <QuestionList :questions="detail.questions" :chat-url="chatUrl" @saved="$emit('changed')" />

    <div ref="list" class="max-h-96 space-y-2 overflow-y-auto rounded border bg-slate-50 p-2" tabindex="0" role="log" aria-label="Messages">
      <p v-if="!detail.messages.length" class="text-sm text-slate-600">No messages yet.</p>
      <MessageItem v-for="message in detail.messages" :key="message.id" :message="message" :busy="busy" @mark="markPayment" />
    </div>

    <ChatOrders :detail="detail" :chat-url="chatUrl" :base="base" :currency="currency" :is-owner-or-admin="isOwnerOrAdmin" @changed="$emit('changed')" />

    <ReplyForm :chat-url="chatUrl" :can-reply="isHuman && !isClosed" @saved="$emit('changed')" />
  </div>
</template>
