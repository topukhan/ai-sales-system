<script setup lang="ts">
import { ref, watch } from 'vue';
import { send } from '../api';
import ChatOrderForm from '../orders/ChatOrderForm.vue';
import ClaimList from '../orders/ClaimList.vue';
import { messageOf } from '../orders/format';
import type { Claim, Draft } from '../orders/types';
import type { ConversationDetail } from './types';

/** The order form and the payments of the open chat, each opened by a button. */
const props = defineProps<{ detail: ConversationDetail; chatUrl: string; base: string; currency: string; isOwnerOrAdmin: boolean }>();
const emit = defineEmits<{ changed: [] }>();

const open = ref<'' | 'order' | 'payments'>('');
const claims = ref<Claim[]>([]);
const orders = ref<Draft['orders']>([]);
const problem = ref('');

async function load(): Promise<void> {
  try {
    const id = props.detail.conversation.id;
    const [found, draft] = await Promise.all([
      send<{ data: Claim[] }>('GET', `${props.base}/claims?conversation_id=${id}`),
      send<Draft>('GET', `${props.chatUrl}/order-draft`),
    ]);
    claims.value = found.data;
    orders.value = draft.orders;
    problem.value = '';
  } catch (error) {
    problem.value = messageOf(error);
  }
}

// The chat is read again every now and then, and after each change.
watch(() => props.detail, load, { immediate: true });
const toggle = (what: 'order' | 'payments'): void => { open.value = open.value === what ? '' : what; };
</script>

<template>
  <div class="space-y-2">
    <div class="flex flex-wrap gap-2">
      <button type="button" class="btn-ghost min-h-11" :aria-expanded="open === 'order'" @click="toggle('order')">Order form{{ detail.conversation.pending_orders ? ` (${detail.conversation.pending_orders} waiting)` : '' }}</button>
      <button type="button" class="btn-ghost min-h-11" :aria-expanded="open === 'payments'" @click="toggle('payments')">Payments ({{ claims.filter((claim) => claim.status === 'submitted').length }} to check)</button>
    </div>
    <p v-if="problem" role="alert" class="alert-error">{{ problem }}</p>
    <ChatOrderForm v-if="open === 'order'" :base="base" :chat-url="chatUrl" :currency="currency" :can-write="detail.conversation.handling_mode === 'human' && detail.conversation.inbox_status !== 'closed'" @changed="$emit('changed')" />
    <ClaimList v-if="open === 'payments'" :base="base" :claims="claims" :orders="orders" :currency="currency" :is-owner-or-admin="isOwnerOrAdmin" @changed="emit('changed')" />
  </div>
</template>
