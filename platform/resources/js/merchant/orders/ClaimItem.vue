<script setup lang="ts">
import { ref } from 'vue';
import { send } from '../api';
import { useForm } from '../useForm';
import { money } from './format';
import type { Claim, OrderStatus } from './types';

const props = defineProps<{ base: string; claim: Claim; currency: string; isOwnerOrAdmin: boolean; orders?: { id: number; status: OrderStatus }[] }>();
const emit = defineEmits<{ changed: [] }>();

const { busy, errors, problem, submit } = useForm();
const amount = ref('');
const reason = ref('');
const orderId = ref('');
const statusText = { submitted: 'Not checked', verified: 'Checked', rejected: 'Rejected', removed: 'Removed: it was no payment' } as const;
const flagText = { after_approval: 'Came after the approval.', order_cancelled: 'For a cancelled order.' } as const;

function act(url: string, body: Record<string, unknown>): Promise<void> {
  return submit(async () => {
    await send('POST', `${props.base}${url}`, body);
    emit('changed');
    return '';
  });
}
const verify = (): Promise<void> => act(`/orders/${props.claim.order_id}/payments/${props.claim.id}/verify`, { decision: 'verified', verified_amount: amount.value.trim() });
const reject = (): Promise<void> => act(`/orders/${props.claim.order_id}/payments/${props.claim.id}/verify`, { decision: 'rejected', rejection_reason: reason.value.trim() });
const remove = (): Promise<void> => act(`/claims/${props.claim.id}/remove`, { reason: reason.value.trim() });
const link = (): Promise<void> => act(`/claims/${props.claim.id}/order`, { order_id: Number(orderId.value) });
</script>

<template>
  <li class="space-y-2 rounded border border-slate-200 bg-white p-3 text-sm">
    <p class="flex flex-wrap justify-between gap-2">
      <span class="font-semibold">Payment claim{{ claim.method === 'unknown' ? '' : `, ${claim.method}` }}</span>
      <span class="badge" :class="claim.status === 'verified' ? 'badge-green' : claim.status === 'submitted' ? 'badge-amber' : 'badge-slate'">{{ statusText[claim.status] }}</span>
    </p>
    <p class="break-words text-slate-600">
      {{ claim.order_id ? `Order #${claim.order_id}` : 'No order yet' }}<template v-if="claim.reference"> · Reference {{ claim.reference }}</template><template v-if="claim.verified_amount"> · Received {{ money(claim.verified_amount, currency) }}</template><template v-if="claim.rejection_reason"> · {{ claim.rejection_reason }}</template>
    </p>
    <p v-if="claim.flag" class="font-medium text-amber-800">{{ flagText[claim.flag] }}</p>
    <p v-for="warning in claim.warnings" :key="warning.message" class="font-medium text-amber-800">{{ warning.message }}</p>

    <template v-if="claim.picture === 'stored'">
      <a v-if="isOwnerOrAdmin" :href="`${base}/claims/${claim.id}/picture`" target="_blank" rel="noopener" class="block">
        <img :src="`${base}/claims/${claim.id}/picture`" alt="The picture the customer sent as proof" class="max-h-56 max-w-full rounded border">
      </a>
      <p v-else class="text-slate-600">A picture was sent. Only the Owner or an Admin can see it.</p>
    </template>
    <p v-else-if="claim.picture === 'pending'" class="text-slate-600">The picture is being fetched.</p>
    <p v-else-if="claim.picture === 'unavailable'" class="text-slate-600">A picture was sent. {{ claim.picture_note }}</p>

    <form v-if="!claim.order_id && claim.status === 'submitted' && orders?.length" class="flex flex-wrap items-end gap-2" @submit.prevent="link">
      <label class="min-w-0 flex-1 basis-48">Which order?
        <select v-model="orderId" class="input min-h-11 text-base">
          <option value="">Choose</option>
          <option v-for="order in orders" :key="order.id" :value="String(order.id)">#{{ order.id }} ({{ order.status.toLowerCase() }})</option>
        </select>
      </label>
      <button type="submit" class="btn-ghost min-h-11" :disabled="busy || !orderId">Link</button>
    </form>

    <template v-if="claim.status === 'submitted' && isOwnerOrAdmin">
      <form v-if="claim.order_id" class="flex flex-wrap items-end gap-2" novalidate @submit.prevent="verify">
        <label class="min-w-0 flex-1 basis-48">Amount that really arrived
          <input v-model="amount" inputmode="decimal" autocomplete="off" class="input min-h-11 text-base">
        </label>
        <button type="submit" class="btn-primary min-h-11" :disabled="busy || !amount.trim()">Confirm received</button>
      </form>
      <details>
        <summary class="flex min-h-11 cursor-pointer items-center underline">Reject or remove</summary>
        <label class="block">Reason
          <input v-model="reason" maxlength="255" class="input min-h-11 text-base">
        </label>
        <div class="mt-2 flex flex-wrap gap-2">
          <button v-if="claim.order_id" type="button" class="btn-danger min-h-11" :disabled="busy || !reason.trim()" @click="reject">Reject: money did not arrive</button>
          <button type="button" class="btn-ghost min-h-11" :disabled="busy || !reason.trim()" @click="remove">Remove: not a payment</button>
        </div>
      </details>
    </template>
    <p v-if="problem" role="alert" class="alert-error">{{ errors.verified_amount ?? problem }}</p>
  </li>
</template>
