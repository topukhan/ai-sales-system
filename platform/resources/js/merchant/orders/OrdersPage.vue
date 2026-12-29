<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { send } from '../api';
import { age, hasMoney, messageOf, money, statusBadge, statusOf, statusText } from './format';
import OrderDetail from './OrderDetail.vue';
import type { OrderPage } from './types';

const props = defineProps<{ shopId: number; shopName: string; currency: string; isOwnerOrAdmin: boolean }>();
const base = `/merchant/shops/${props.shopId}`;

const status = ref('');
const list = ref<OrderPage | null>(null);
const problem = ref('');
const openId = ref<number | null>(Number(new URLSearchParams(location.search).get('order')) || null);

/** Counts the requests, so a slow old answer never replaces the list somebody asked for later. */
let latest = 0;

async function load(page = 1): Promise<void> {
  const mine = ++latest;
  try {
    const answer = await send<OrderPage>('GET', `${base}/orders?${new URLSearchParams({ status: status.value, page: String(page) })}`);
    if (mine !== latest) return;
    list.value = answer;
    problem.value = '';
  } catch (error) {
    if (mine === latest) problem.value = messageOf(error);
  }
}

/** The address follows, so that a reload shows the same order. */
function show(id: number | null): void {
  openId.value = id;
  history.replaceState(null, '', id === null ? location.pathname : `?order=${id}`);
  window.scrollTo({ top: 0 });
  if (id === null) void load(list.value?.meta.current_page);
}

onMounted(() => load());
</script>

<template>
  <main class="mx-auto max-w-3xl space-y-4 p-4 pb-12">
    <header class="space-y-1 border-b pb-3">
      <nav class="flex gap-4 text-sm">
        <a href="/" class="inline-flex min-h-11 items-center underline">Back to my shops</a>
        <a :href="`${base}/inbox`" class="inline-flex min-h-11 items-center underline">Inbox</a>
      </nav>
      <h1 class="text-lg font-semibold break-words">{{ shopName }} – Orders</h1>
    </header>

    <template v-if="openId !== null">
      <button type="button" class="btn-ghost min-h-11" @click="show(null)">Back to the orders</button>
      <OrderDetail :key="openId" :base="base" :order-id="openId" :currency="currency" :is-owner-or-admin="isOwnerOrAdmin" @open="show" />
    </template>

    <template v-else>
      <label class="flex items-center gap-2 text-sm">Show
        <select v-model="status" class="input min-h-11 w-auto text-base" @change="load()">
          <option value="">All orders</option>
          <option value="pending">Waiting for approval</option>
          <option value="confirmed">Approved</option>
          <option value="cancelled">Cancelled</option>
        </select>
      </label>
      <p v-if="problem" role="alert" class="alert-error">{{ problem }}</p>
      <p v-if="!list && !problem" role="status">Loading…</p>
      <template v-if="list">
        <p v-if="!list.data.length" class="empty">No orders here. An order is made in a chat of the inbox.</p>
        <ul v-else class="space-y-2">
          <li v-for="order in list.data" :key="order.id">
            <button type="button" class="card block w-full space-y-1 text-left" @click="show(order.id)">
              <span class="flex flex-wrap items-center justify-between gap-2">
                <span class="font-semibold">Order #{{ order.id }}</span>
                <span class="badge" :class="statusBadge[statusOf(order.status)]">{{ statusText[statusOf(order.status)] }}</span>
              </span>
              <span class="block break-words text-sm">{{ order.customer_name }} · {{ money(order.grand_total, currency) }}<template v-if="order.grand_total === null"> (total)</template></span>
              <span class="block break-words text-sm text-slate-600">{{ order.items.map((item) => `${item.product_name_snapshot} × ${item.quantity}`).join(', ') }}</span>
              <span class="block text-xs text-slate-600">{{ age(order.created_at) }}</span>
              <span v-if="statusOf(order.status) === 'cancelled' && hasMoney(order.advance_paid)" class="alert-error block">Cancelled, but {{ money(order.advance_paid, currency) }} was paid</span>
              <span v-if="order.duplicate_phone_warning" class="block text-xs font-medium text-amber-800">Another customer has this phone number.</span>
              <span v-for="warning in order.warnings" :key="warning.message" class="block text-xs font-medium text-amber-800">{{ warning.message }}</span>
            </button>
          </li>
        </ul>
        <nav v-if="list.meta.last_page > 1" class="flex items-center justify-between gap-2 text-sm" aria-label="Pages">
          <button type="button" class="btn-ghost min-h-11" :disabled="list.meta.current_page <= 1" @click="load(list.meta.current_page - 1)">Previous</button>
          <span>Page {{ list.meta.current_page }} of {{ list.meta.last_page }}</span>
          <button type="button" class="btn-ghost min-h-11" :disabled="list.meta.current_page >= list.meta.last_page" @click="load(list.meta.current_page + 1)">Next</button>
        </nav>
      </template>
    </template>
  </main>
</template>
