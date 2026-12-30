<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { send } from '../api';
import ClaimList from './ClaimList.vue';
import { age, hasMoney, messageOf, money, statusBadge, statusOf, statusText } from './format';
import OrderActions from './OrderActions.vue';
import OrderEvidence from './OrderEvidence.vue';
import type { OrderDetail } from './types';

const props = defineProps<{ base: string; orderId: number; currency: string; isOwnerOrAdmin: boolean }>();
defineEmits<{ open: [id: number] }>();

const order = ref<OrderDetail | null>(null);
const problem = ref('');

async function load(): Promise<void> {
  try {
    order.value = await send<OrderDetail>('GET', `${props.base}/orders/${props.orderId}`);
    problem.value = '';
  } catch (error) {
    problem.value = messageOf(error);
  }
}

onMounted(load);
</script>

<template>
  <p v-if="problem" role="alert" class="alert-error">{{ problem }}</p>
  <p v-if="!order && !problem" role="status">Loading…</p>
  <div v-if="order" class="space-y-4">
    <p v-if="statusOf(order.status) === 'cancelled' && hasMoney(order.advance_paid)" role="alert" class="alert-error text-base">
      Cancelled, but {{ money(order.advance_paid, currency) }} was paid
    </p>

    <section class="card space-y-2" aria-labelledby="order-title">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 id="order-title" class="section-title">Order #{{ order.id }}</h2>
        <span class="badge" :class="statusBadge[statusOf(order.status)]">{{ statusText[statusOf(order.status)] }}</span>
      </div>
      <p class="text-xs text-slate-600">{{ age(order.created_at) }}</p>
      <p v-if="order.replaces_order_id" class="text-sm">Replaces <button type="button" class="underline" @click="$emit('open', order.replaces_order_id)">order #{{ order.replaces_order_id }}</button></p>
      <p v-if="order.replaced_by_order_id" class="text-sm">Replaced by <button type="button" class="underline" @click="$emit('open', order.replaced_by_order_id)">order #{{ order.replaced_by_order_id }}</button></p>
      <div class="break-words text-sm">
        <p class="font-medium">{{ order.customer_name }} · {{ order.normalized_phone }}</p>
        <p>{{ order.delivery_address }}</p>
        <p class="text-slate-600">Area: {{ order.delivery_zone_name ?? 'Not set' }}</p>
      </div>
      <p v-if="order.duplicate_phone_warning" class="text-sm font-medium text-amber-800">Another customer has this phone number.</p>
      <ul class="divide-y divide-slate-200 text-sm">
        <li v-for="item in order.items" :key="item.id" class="flex justify-between gap-3 py-1">
          <span class="min-w-0 break-words">{{ item.product_name_snapshot }} × {{ item.quantity }}</span>
          <span class="shrink-0">{{ money(item.line_total, currency) }}</span>
        </li>
      </ul>
      <dl class="grid grid-cols-[1fr_auto] gap-x-3 gap-y-1 border-t pt-2 text-sm">
        <dt>Products</dt><dd class="text-right">{{ money(order.subtotal, currency) }}</dd>
        <dt>Delivery</dt><dd class="text-right">{{ money(order.delivery_charge, currency) }}</dd>
        <dt>Cash-on-delivery fee</dt><dd class="text-right">{{ money(order.cod_fee, currency) }}</dd>
        <dt class="font-semibold">Total</dt><dd class="text-right font-semibold">{{ money(order.grand_total, currency) }}</dd>
        <dt>Payment</dt><dd class="text-right">{{ order.payment_method === 'cod' ? 'Cash on delivery' : 'Before delivery' }}</dd>
        <dt>Advance asked</dt><dd class="text-right">{{ order.advance_amount === null ? 'None' : money(order.advance_amount, currency) }}</dd>
        <dt>Received and checked</dt><dd class="text-right">{{ money(order.advance_paid, currency) }}</dd>
        <dt>Still due</dt><dd class="text-right">{{ money(order.due_amount, currency) }}</dd>
        <template v-if="hasMoney(order.overpaid_amount)"><dt class="text-amber-800">Overpaid</dt><dd class="text-right text-amber-800">{{ money(order.overpaid_amount, currency) }}</dd></template>
      </dl>
      <p v-if="order.total_told_at" class="text-sm">{{ order.total_sent?.needs_agreement ? 'Customer agreed to the total, recorded by' : 'Total told by phone by' }} {{ order.total_told_by }} ({{ new Date(order.total_told_at).toLocaleString() }}): {{ order.total_told_note }}</p>
      <p v-else-if="order.total_sent?.needs_agreement" class="text-sm font-medium text-amber-800">{{ order.total_sent.label }}</p>
      <p v-else-if="order.total_sent" class="text-sm" :class="{ 'font-medium text-amber-800': !order.total_sent.arrived }">{{ order.total_sent.arrived ? 'Total sent' : 'Total not sent yet' }}: {{ order.total_sent.label }}</p>
      <ul v-if="order.warnings.length" class="space-y-1">
        <li v-for="warning in order.warnings" :key="warning.message" class="text-sm font-medium text-amber-800">{{ warning.message }}</li>
      </ul>
      <a v-if="order.conversation_id" :href="`${base}/inbox?chat=${order.conversation_id}`" class="inline-flex min-h-11 items-center text-sm underline">Open the chat</a>
    </section>

    <OrderEvidence :order="order" :currency="currency" />
    <OrderActions :url="`${base}/orders/${order.id}`" :order="order" :is-owner-or-admin="isOwnerOrAdmin" @changed="load" />
    <section class="card space-y-3" aria-labelledby="claims-title">
      <h2 id="claims-title" class="section-title">Payments</h2>
      <ClaimList :base="base" :claims="order.claims" :order-id="order.id" :currency="currency" :is-owner-or-admin="isOwnerOrAdmin" @changed="load" />
    </section>
  </div>
</template>
