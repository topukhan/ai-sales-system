<script setup lang="ts">
import { ref } from 'vue';
import { send } from '../api';
import { useForm } from '../useForm';
import ClaimItem from './ClaimItem.vue';
import type { Claim, OrderStatus } from './types';

/** Claims of payments, of one order or of one chat. Only a checked claim counts as money. */
const props = defineProps<{
  base: string;
  claims: Claim[];
  currency: string;
  isOwnerOrAdmin: boolean;
  /** Set on the screen of an order: a claim can be written down there. */
  orderId?: number;
  /** Set in a chat: a claim without an order can be given one of these. */
  orders?: { id: number; status: OrderStatus }[];
}>();
const emit = defineEmits<{ changed: [] }>();

const { busy, problem, notice, submit } = useForm();
const method = ref('bkash');
const reference = ref('');

const add = (): Promise<void> => submit(async () => {
  await send('POST', `${props.base}/orders/${props.orderId}/payments`, { method: method.value, reference: reference.value.trim() || null });
  reference.value = '';
  emit('changed');
  return 'Written down. It counts once it is checked.';
});
</script>

<template>
  <div class="space-y-3">
    <p v-if="!claims.length" class="text-sm text-slate-600">No payment has been claimed.</p>
    <ul v-else class="space-y-2">
      <ClaimItem v-for="claim in claims" :key="claim.id" :base="base" :claim="claim" :orders="orders" :currency="currency" :is-owner-or-admin="isOwnerOrAdmin" @changed="$emit('changed')" />
    </ul>
    <details v-if="orderId">
      <summary class="flex min-h-11 cursor-pointer items-center text-sm underline">Write down a payment the customer told you about</summary>
      <form class="flex flex-wrap items-end gap-2" @submit.prevent="add">
        <label class="text-sm">Method
          <select v-model="method" class="input min-h-11 text-base">
            <option value="bkash">bKash</option><option value="nagad">Nagad</option><option value="rocket">Rocket</option>
          </select>
        </label>
        <label class="min-w-0 flex-1 text-sm">Reference
          <input v-model="reference" maxlength="191" autocomplete="off" class="input min-h-11 text-base">
        </label>
        <button type="submit" class="btn-ghost min-h-11" :disabled="busy">Add</button>
      </form>
    </details>
    <p v-if="problem" role="alert" class="alert-error">{{ problem }}</p>
    <p v-if="notice" role="status" class="text-sm text-emerald-800">{{ notice }}</p>
  </div>
</template>
