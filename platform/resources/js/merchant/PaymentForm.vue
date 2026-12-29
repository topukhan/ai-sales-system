<script setup lang="ts">
import { reactive, watch } from 'vue';
import { send } from './api';
import FormField from './FormField.vue';
import FormFooter from './FormFooter.vue';
import PaymentAccountList from './PaymentAccountList.vue';
import type { PaymentAccount, Policy } from './types';
import { useForm } from './useForm';

const props = defineProps<{ url: string; policy: Policy; currency: string }>();
const emit = defineEmits<{ saved: [] }>();
// Empty means: not chosen yet. An empty choice is not sent, so it stays reported as missing.
const input = reactive({ cod_enabled: true, cod_fee: '', free_delivery: '', free_delivery_threshold: '', advance_rule: '', advance_amount: '', payment_accounts: [] as PaymentAccount[], payment_note: '' });
const { busy, errors, problem, notice, submit } = useForm();

watch(() => {
  const { cod_enabled, cod_fee, free_delivery_enabled, free_delivery_threshold, advance_rule, advance_amount, payment_accounts, payment_note } = props.policy;
  return JSON.stringify({
    cod_enabled,
    cod_fee: cod_fee ?? '',
    free_delivery: free_delivery_enabled === null ? '' : free_delivery_enabled ? 'on' : 'off',
    free_delivery_threshold: free_delivery_threshold ?? '',
    advance_rule: advance_rule ?? '',
    advance_amount: advance_amount ?? '',
    payment_accounts: payment_accounts ?? [],
    payment_note: payment_note ?? '',
  });
}, (stored) => Object.assign(input, JSON.parse(stored)), { immediate: true });

const save = () => submit(async () => {
  await send('PUT', props.url, {
    cod_enabled: input.cod_enabled,
    cod_fee: input.cod_fee,
    payment_accounts: input.payment_accounts,
    payment_note: input.payment_note,
    ...(input.free_delivery && { free_delivery_enabled: input.free_delivery === 'on', free_delivery_threshold: input.free_delivery_threshold }),
    ...(input.advance_rule && { advance_rule: input.advance_rule, advance_amount: input.advance_amount }),
  });
  emit('saved');
  return 'Saved.';
});
</script>

<template>
  <form class="card space-y-4" novalidate @submit.prevent="save">
    <h2 class="section-title">Payment and free delivery</h2>
    <label class="flex min-h-11 items-center gap-2 text-sm font-semibold text-slate-700">
      <input v-model="input.cod_enabled" type="checkbox" class="h-5 w-5"> Offer cash on delivery
    </label>
    <FormField v-if="input.cod_enabled" :label="`Cash-on-delivery fee (${currency})`" hint="Enter 0 for no fee." :error="errors.cod_fee" v-slot="{ field }">
      <input v-bind="field" v-model="input.cod_fee" inputmode="decimal" autocomplete="off" class="input min-h-11 text-base">
    </FormField>
    <FormField label="Free delivery" :error="errors.free_delivery_enabled" v-slot="{ field }">
      <select v-bind="field" v-model="input.free_delivery" class="input min-h-11 text-base">
        <option v-if="policy.free_delivery_enabled === null" value="">Not chosen yet</option>
        <option value="off">Never</option>
        <option value="on">From an order total</option>
      </select>
    </FormField>
    <FormField v-if="input.free_delivery === 'on'" :label="`Free from (${currency})`" :error="errors.free_delivery_threshold" v-slot="{ field }">
      <input v-bind="field" v-model="input.free_delivery_threshold" inputmode="decimal" autocomplete="off" class="input min-h-11 text-base">
    </FormField>
    <FormField label="Advance payment" hint="Off and Ask never hold an order back. With Required, an order can only be confirmed after a payment is verified." :error="errors.advance_rule" v-slot="{ field }">
      <select v-bind="field" v-model="input.advance_rule" class="input min-h-11 text-base">
        <option v-if="policy.advance_rule === null" value="">Not chosen yet</option>
        <option value="off">Off</option>
        <option value="ask">Ask</option>
        <option value="required">Required</option>
      </select>
    </FormField>
    <FormField v-if="input.advance_rule === 'ask' || input.advance_rule === 'required'" :label="`Advance amount (${currency})`" :error="errors.advance_amount" v-slot="{ field }">
      <input v-bind="field" v-model="input.advance_amount" inputmode="decimal" autocomplete="off" class="input min-h-11 text-base">
    </FormField>
    <PaymentAccountList v-model="input.payment_accounts" :errors="errors" />
    <FormField label="Note about paying (optional)" hint="Customers get it word for word." :error="errors.payment_note" v-slot="{ field }">
      <textarea v-bind="field" v-model="input.payment_note" rows="2" maxlength="300" class="input text-base"></textarea>
    </FormField>
    <FormFooter :busy="busy" :problem="problem" :notice="notice" label="Save payment settings" />
  </form>
</template>
