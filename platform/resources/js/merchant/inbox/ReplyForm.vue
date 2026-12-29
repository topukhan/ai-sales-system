<script setup lang="ts">
import { ref, watch } from 'vue';
import { send } from '../api';
import { useForm } from '../useForm';
import type { Message } from './types';

const props = defineProps<{ chatUrl: string; canReply: boolean }>();
const emit = defineEmits<{ saved: [] }>();

const { busy, errors, problem, notice, submit } = useForm();
const body = ref('');

const newKey = (): string => `ui-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
/** Belongs to this text. Sending it again after a lost answer does not write to the customer twice. */
let key = newKey();
watch(body, () => { key = newKey(); });

function save(): Promise<void> {
  return submit(async () => {
    const message = await send<Pick<Message, 'delivery'>>('POST', `${props.chatUrl}/replies`, { body: body.value.trim(), client_message_id: key });
    body.value = '';
    emit('saved');
    return message.delivery?.state === 'skipped' ? message.delivery.label : 'Saved. The chat shows when it is sent.';
  });
}
</script>

<template>
  <form class="space-y-2" @submit.prevent="save">
    <label for="reply-body" class="block text-sm font-medium">Your reply</label>
    <textarea
      id="reply-body"
      v-model="body"
      rows="3"
      maxlength="2000"
      class="w-full rounded border p-2 text-sm disabled:bg-slate-100"
      :disabled="!canReply"
      :aria-describedby="canReply ? undefined : 'reply-hint'"
    ></textarea>
    <p v-if="!canReply" id="reply-hint" class="text-xs text-slate-600">Take over an open chat to answer it yourself.</p>
    <p v-if="problem" role="alert" class="text-sm text-red-700">{{ errors.body ?? problem }}</p>
    <p v-if="notice" role="status" class="text-sm text-emerald-800">{{ notice }}</p>
    <button type="submit" class="rounded bg-slate-900 px-3 py-1.5 text-sm text-white disabled:opacity-50" :disabled="!canReply || busy || !body.trim()">{{ busy ? 'Sending…' : 'Send reply' }}</button>
  </form>
</template>
