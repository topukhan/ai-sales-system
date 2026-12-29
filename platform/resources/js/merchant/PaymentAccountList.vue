<script setup lang="ts">
import type { FieldErrors } from './api';
import FormField from './FormField.vue';
import type { PaymentAccount } from './types';

defineProps<{ errors: FieldErrors }>();
const accounts = defineModel<PaymentAccount[]>({ required: true });

const add = () => accounts.value.push({ method: 'bkash', type: 'send_money', number: '' });
const remove = (index: number) => accounts.value.splice(index, 1);
</script>

<template>
  <fieldset class="min-w-0 space-y-3">
    <legend class="mb-1 text-sm font-semibold text-slate-700">How customers can pay</legend>
    <p v-if="errors.payment_accounts" role="alert" class="text-sm font-medium text-red-700">{{ errors.payment_accounts }}</p>
    <div v-for="(account, index) in accounts" :key="index" class="grid gap-2 rounded border border-slate-200 p-3 sm:grid-cols-3">
      <FormField label="Method" :error="errors[`payment_accounts.${index}.method`]" v-slot="{ field }">
        <select v-bind="field" v-model="account.method" class="input min-h-11 text-base">
          <option value="bkash">bKash</option>
          <option value="nagad">Nagad</option>
          <option value="rocket">Rocket</option>
        </select>
      </FormField>
      <FormField label="Type" :error="errors[`payment_accounts.${index}.type`]" v-slot="{ field }">
        <select v-bind="field" v-model="account.type" class="input min-h-11 text-base">
          <option value="send_money">Send Money</option>
          <option value="payment">Payment</option>
          <option value="cash_out">Cash Out</option>
        </select>
      </FormField>
      <FormField label="Number" :error="errors[`payment_accounts.${index}.number`]" v-slot="{ field }">
        <input v-bind="field" v-model="account.number" inputmode="tel" autocomplete="off" class="input min-h-11 text-base">
      </FormField>
      <button type="button" class="min-h-11 justify-self-start text-sm font-semibold text-red-700 sm:col-span-3" @click="remove(index)">Remove this account</button>
    </div>
    <button type="button" class="min-h-11 text-sm font-semibold text-slate-700 underline" @click="add">Add an account</button>
  </fieldset>
</template>
