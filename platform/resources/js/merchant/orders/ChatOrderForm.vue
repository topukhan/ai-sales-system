<script setup lang="ts">
import { onMounted, reactive, ref, watch } from 'vue';
import { send } from '../api';
import FormField from '../FormField.vue';
import { useForm } from '../useForm';
import { messageOf, money } from './format';
import ProductPicker from './ProductPicker.vue';
import QuoteBox from './QuoteBox.vue';
import type { Draft, Quote } from './types';

/** The order form of a chat: the draft, a quote of it, and the order. Prices and totals are the server's. */
const props = defineProps<{ base: string; chatUrl: string; currency: string; canWrite: boolean }>();
const emit = defineEmits<{ changed: [] }>();

const { busy, errors, problem, notice, submit } = useForm();
const loaded = ref<Draft | null>(null);
const loadProblem = ref('');
const quote = ref<Quote | null>(null);
const items = ref<{ product_id: number; quantity: number; name: string; price: string }[]>([]);
const form = reactive({ customer_name: '', phone: '', delivery_address: '', area: '', delivery_zone_id: '', payment_method: '' });
const isDirty = ref(false);

async function load(): Promise<void> {
  try {
    const answer = await send<Draft>('GET', `${props.chatUrl}/order-draft`);
    const saved = answer.draft;
    loaded.value = answer;
    quote.value = answer.quote;
    items.value = saved.items.map((item) => {
      const product = answer.products.find((candidate) => candidate.id === item.product_id);
      return { ...item, name: product?.name ?? `Product ${item.product_id} (gone)`, price: product?.price ?? '0.00' };
    });
    Object.assign(form, {
      customer_name: saved.customer_name ?? '', phone: saved.phone ?? '', delivery_address: saved.delivery_address ?? '',
      area: saved.area ?? '', delivery_zone_id: saved.delivery_zone_id === null ? '' : String(saved.delivery_zone_id),
      payment_method: saved.payment_method ?? '',
    });
    loadProblem.value = '';
    // The watcher below runs after this.
    queueMicrotask(() => { isDirty.value = false; });
  } catch (error) {
    loadProblem.value = messageOf(error);
  }
}

function add(product: { id: number; name: string; price: string }): void {
  const line = items.value.find((item) => item.product_id === product.id);
  if (line) line.quantity += 1;
  else items.value.push({ product_id: product.id, quantity: 1, name: product.name, price: product.price });
}

function dropChange(): Promise<void> {
  return submit(async () => {
    await send('PUT', `${props.chatUrl}/order-draft`, { drop_change: true });
    await load();
    emit('changed');
    return 'The change is dropped. The order stays as it is.';
  });
}

function quoteIt(sends: boolean): Promise<void> {
  return submit(async () => {
    await send('PUT', `${props.chatUrl}/order-draft`, {
      ...form, delivery_zone_id: form.delivery_zone_id === '' ? null : Number(form.delivery_zone_id),
      payment_method: form.payment_method || null, items: items.value.map(({ product_id, quantity }) => ({ product_id, quantity })),
    });
    const made = await send<Quote>('POST', `${props.chatUrl}/order-quotes`, { send: sends });
    await load();
    quote.value = made;
    emit('changed');
    if (!sends) return 'The quote is saved and not sent.';
    return made.not_sent ? 'The quote is saved. No message can be sent to this customer now.' : 'The quote is on its way.';
  });
}

async function ordered(): Promise<void> {
  await load();
  notice.value = 'The order is made.';
  emit('changed');
}

async function refused(why: string): Promise<void> {
  await load();
  problem.value = why;
}

watch([form, items], () => { isDirty.value = true; }, { deep: true });
onMounted(load);

const stages: Record<Draft['stage'], string> = {
  collecting_details: 'Collecting details',
  ready_for_summary: 'Ready for the summary',
  waiting_for_yes: "Waiting for the customer's yes",
  ordered: 'Ordered',
};
const fields: Record<string, string> = { items: 'a product', customer_name: 'customer name', phone: 'phone number', delivery_address: 'delivery address' };
function stageText(draft: Draft): string {
  const missing = draft.stage === 'collecting_details' ? draft.missing.map((field) => fields[field] ?? field).join(', ') : '';
  return `${stages[draft.stage]}${missing ? `. Still missing: ${missing}` : ''}.`;
}
</script>

<template>
  <section class="space-y-3 rounded border border-indigo-200 bg-indigo-50/40 p-3" aria-label="Order form">
    <p v-if="loadProblem" role="alert" class="alert-error">{{ loadProblem }}</p>
    <p v-if="!loaded && !loadProblem" role="status" class="text-sm">Loading…</p>
    <template v-if="loaded">
      <ul v-if="loaded.orders.length" class="text-sm">
        <li v-for="order in loaded.orders" :key="order.id">
          <a :href="`${base}/order-list?order=${order.id}`" class="inline-flex min-h-11 items-center underline">Order #{{ order.id }}: {{ order.status.toLowerCase() }}, total {{ money(order.grand_total, currency) }}</a>
        </li>
      </ul>
      <p v-if="!canWrite" class="text-sm font-medium text-amber-800">Take over this chat (or open it again) to order for the customer.</p>
      <p role="status" class="text-sm text-slate-700">{{ stageText(loaded) }}</p>
      <p v-if="loaded.draft.replaces_order_id" class="flex flex-wrap items-center gap-2 text-sm font-medium">
        This order replaces #{{ loaded.draft.replaces_order_id }}.
        <button type="button" class="btn-ghost min-h-11" :disabled="!canWrite || busy" @click="dropChange">Drop the change</button>
      </p>
      <form class="space-y-3" novalidate @submit.prevent="quoteIt(true)">
        <fieldset class="min-w-0 space-y-3" :disabled="!canWrite || busy">
          <ul v-if="items.length" class="space-y-2">
            <li v-for="(item, index) in items" :key="item.product_id" class="flex flex-wrap items-center justify-between gap-2 rounded border bg-white p-2 text-sm">
              <span class="min-w-0 flex-1 basis-40 break-words">{{ item.name }} · {{ money(item.price, currency) }}</span>
              <label class="flex items-center gap-1">Qty <input v-model.number="item.quantity" type="number" min="1" max="1000" inputmode="numeric" class="input min-h-11 w-20 text-base"></label>
              <button type="button" class="btn-ghost min-h-11" :aria-label="`Remove ${item.name}`" @click="items.splice(index, 1)">Remove</button>
            </li>
          </ul>
          <p v-else class="text-sm text-slate-600">No product yet.</p>
          <ProductPicker :base="base" :currency="currency" @pick="add" />
          <div class="grid gap-3 sm:grid-cols-2">
            <FormField label="Customer name" :error="errors.customer_name" v-slot="{ field }"><input v-bind="field" v-model="form.customer_name" maxlength="191" class="input min-h-11 text-base"></FormField>
            <FormField label="Phone" :error="errors.phone" v-slot="{ field }"><input v-bind="field" v-model="form.phone" inputmode="tel" maxlength="40" class="input min-h-11 text-base"></FormField>
            <FormField label="Delivery address" :error="errors.delivery_address" v-slot="{ field }"><textarea v-bind="field" v-model="form.delivery_address" rows="2" maxlength="1000" class="input text-base"></textarea></FormField>
            <FormField label="Area as the customer says it" :error="errors.area" v-slot="{ field }"><input v-bind="field" v-model="form.area" maxlength="191" class="input min-h-11 text-base"></FormField>
            <FormField label="Delivery area" :error="errors.delivery_zone_id" v-slot="{ field }">
              <select v-bind="field" v-model="form.delivery_zone_id" class="input min-h-11 text-base">
                <option value="">Not known (charge not set)</option>
                <option v-for="zone in loaded.zones" :key="zone.id" :value="String(zone.id)">{{ zone.name }} ({{ money(zone.charge, currency) }})</option>
              </select>
            </FormField>
            <FormField label="Payment" :error="errors.payment_method" v-slot="{ field }">
              <select v-bind="field" v-model="form.payment_method" class="input min-h-11 text-base">
                <option value="">As the shop usually does</option><option value="cod">Cash on delivery</option><option value="prepaid">Before delivery</option>
              </select>
            </FormField>
          </div>
          <div class="flex flex-wrap gap-2">
            <button type="submit" class="btn-primary min-h-11">Send quote to the customer</button>
            <button type="button" class="btn-ghost min-h-11" @click="quoteIt(false)">Quote without sending</button>
          </div>
        </fieldset>
        <p v-if="problem" role="alert" class="alert-error">{{ problem }}</p>
        <p v-if="notice" role="status" class="alert-ok">{{ notice }}</p>
      </form>
      <p v-if="quote && isDirty" class="text-sm text-slate-600">The form changed. Make a new quote before ordering.</p>
      <QuoteBox v-else-if="quote && quote.result === 'open'" :key="quote.id" :chat-url="chatUrl" :quote="quote" :currency="currency" :can-write="canWrite" @ordered="ordered" @refused="refused" />
    </template>
  </section>
</template>
