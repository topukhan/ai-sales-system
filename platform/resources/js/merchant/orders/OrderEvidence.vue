<script setup lang="ts">
import { money, statusOf } from './format';
import type { OrderDetail } from './types';

defineProps<{ order: OrderDetail; currency: string }>();
const at = (time: string | null): string => (time === null ? '' : new Date(time).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' }));
const advanceText = { not_asked: '', received: ', advance received', part_received: ', advance partly received', not_received: ', advance not received' } as const;
const cancelText = { merchant: 'Cancelled', customer_request: 'Cancelled by the customer', replaced: 'Replaced by a changed order' } as const;
</script>

<template>
  <section class="card space-y-2 text-sm" aria-labelledby="yes-title">
    <h2 id="yes-title" class="section-title">The customer's yes</h2>
    <p v-if="!order.yes" class="font-medium text-amber-800">There is no record that the customer agreed.</p>
    <template v-else>
      <template v-if="order.yes.source === 'member'">
        <p class="break-words font-medium">Entered by {{ order.yes.member }}: {{ order.yes.note }} ({{ at(order.yes.at) }})</p>
      </template>
      <p v-else class="break-words font-medium">
        The customer {{ order.yes.source === 'button' ? 'pressed' : 'wrote' }}: “{{ order.yes.message?.body }}” ({{ at(order.yes.message?.at ?? order.yes.at) }})
        <span v-if="order.yes.member" class="block">Entered by {{ order.yes.member }}: {{ order.yes.note }}</span>
      </p>
      <p v-if="order.yes.total_was_unknown" class="font-medium text-amber-800">The customer agreed before the total was known.</p>
      <details v-if="order.yes.quote">
        <summary class="flex min-h-11 cursor-pointer items-center underline">The quote in the chat ({{ at(order.yes.quote.at) }}: {{ order.yes.quote_delivery }})</summary>
        <p class="whitespace-pre-wrap break-words rounded bg-slate-50 p-2">{{ order.yes.quote.body }}</p>
      </details>
      <p v-else class="text-slate-600">No quote was sent in the chat.</p>
    </template>
    <p v-if="order.approved_at" class="break-words border-t pt-2">
      Approved by {{ order.approved_by }}{{ order.advance_at_approval ? advanceText[order.advance_at_approval] : '' }} ({{ at(order.approved_at) }})<template v-if="order.approval_note">: {{ order.approval_note }}</template>
    </p>
    <p v-if="statusOf(order.status) === 'cancelled' && order.cancellation_code" class="break-words border-t pt-2">
      {{ cancelText[order.cancellation_code] }}<template v-if="order.cancelled_by"> by {{ order.cancelled_by }}</template> ({{ at(order.cancelled_at) }})<template v-if="order.cancellation_code === 'merchant' && order.cancellation_reason">: {{ order.cancellation_reason }}</template>
    </p>
    <p v-if="statusOf(order.status) === 'cancelled' && Number(order.advance_paid) > 0" class="text-slate-600">{{ money(order.advance_paid, currency) }} has to be given back or sorted out with the customer.</p>
  </section>
</template>
