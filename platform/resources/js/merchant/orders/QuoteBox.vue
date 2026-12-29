<script setup lang="ts">
import { ref } from 'vue';
import { send } from '../api';
import FormField from '../FormField.vue';
import { useForm } from '../useForm';
import { messageOf, money } from './format';
import type { Quote } from './types';

/** The quote that counts now, and the order made from it. */
const props = defineProps<{ chatUrl: string; quote: Quote; currency: string; canWrite: boolean }>();
const emit = defineEmits<{ ordered: []; refused: [why: string] }>();

const { busy, errors, problem, notice, submit } = useForm();
const yes = ref('');

const order = (): Promise<void> => submit(async () => {
  try {
    await send('POST', `${props.chatUrl}/orders`, { quote_id: props.quote.id, customer_yes: yes.value.trim() });
  } catch (error) {
    // The quote may be replaced now, and this box with it, so the form says why.
    emit('refused', messageOf(error));
    throw error;
  }
  emit('ordered');
  return 'The order is made.';
});
</script>

<template>
  <div class="space-y-2 rounded border bg-white p-3 text-sm">
    <h3 class="font-semibold">Quote</h3>
    <p v-if="quote.facts.replaces_order_id" class="font-medium">This quote replaces #{{ quote.facts.replaces_order_id }}.</p>
    <ul>
      <li v-for="line in quote.facts.items" :key="line.name" class="break-words">{{ line.name }}: {{ line.quantity }} × {{ money(line.unit_price, currency) }} = {{ money(line.line_total, currency) }}</li>
    </ul>
    <p>Delivery: {{ money(quote.facts.delivery_charge, currency) }} · COD fee: {{ money(quote.facts.cod_fee, currency) }}</p>
    <p class="font-semibold">Total: {{ money(quote.facts.grand_total, currency) }}</p>
    <p v-if="quote.facts.advance_amount">Advance asked: {{ money(quote.facts.advance_amount, currency) }}</p>
    <p class="text-slate-600">{{ quote.delivery ? `In the chat: ${quote.delivery.label}` : 'Not sent in the chat.' }}</p>
    <p v-if="quote.pressed" class="font-medium" :class="quote.pressed.button === 'confirm' ? 'text-emerald-800' : 'text-amber-800'">
      The customer pressed “{{ quote.pressed.button === 'confirm' ? 'Confirm' : 'Change' }}”.
    </p>
    <form class="space-y-2" novalidate @submit.prevent="order">
      <FormField label="How did the customer agree?" hint="For example: by phone, or what they wrote." :error="errors.customer_yes" v-slot="{ field }">
        <input v-bind="field" v-model="yes" maxlength="500" class="input min-h-11 text-base">
      </FormField>
      <button type="submit" class="btn-primary min-h-11" :disabled="!canWrite || busy || !yes.trim()">Create order</button>
      <p v-if="problem" role="alert" class="alert-error">{{ problem }}</p>
      <p v-if="notice" role="status" class="alert-ok">{{ notice }}</p>
    </form>
  </div>
</template>
