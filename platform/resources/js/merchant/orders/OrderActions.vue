<script setup lang="ts">
import { computed, ref } from 'vue';
import { send } from '../api';
import FormField from '../FormField.vue';
import { useForm } from '../useForm';
import { statusOf } from './format';
import type { OrderDetail } from './types';

/** What a member can do with an order. The server decides; a refusal is shown and the order is read again. */
const props = defineProps<{ url: string; order: OrderDetail; isOwnerOrAdmin: boolean }>();
const emit = defineEmits<{ changed: [] }>();

const { busy, errors, problem, notice, submit } = useForm();
const status = computed(() => statusOf(props.order.status));
const delivery = ref('');
const codFee = ref('');
const note = ref('');
const toldNote = ref('');
const reason = ref('');
const isCancelling = ref(false);

const needsCharge = computed(() => props.order.delivery_charge === null || props.order.cod_fee === null);
const totalMissing = computed(() => props.order.total_sent !== null && !props.order.total_sent.arrived);
const needsAgreement = computed(() => props.order.total_sent?.needs_agreement === true);

function post(action: 'confirm' | 'cancel' | 'charges', body: Record<string, unknown>, done: string): Promise<void> {
  return submit(async () => {
    try {
      // The version on the screen: when the order changed meanwhile, the server does nothing and says so.
      await send('POST', `${props.url}/${action}`, { version: props.order.version, ...body });
    } finally {
      emit('changed');
    }
    return done;
  });
}

const setCharges = (): Promise<void> =>
  post('charges', { delivery_charge: delivery.value.trim() || null, cod_fee: codFee.value.trim() || null }, 'Saved.');
const approve = (): Promise<void> =>
  post('confirm', { note: note.value.trim() || null, total_told_note: toldNote.value.trim() || null }, 'The order is approved.');
const cancel = (): Promise<void> => post('cancel', { cancellation_reason: reason.value.trim() }, 'The order is cancelled.');
</script>

<template>
  <section v-if="status !== 'cancelled' || problem || notice" class="card space-y-3" aria-label="Actions">
    <p v-if="problem" role="alert" class="alert-error">{{ problem }}</p>
    <p v-if="notice" role="status" class="alert-ok">{{ notice }}</p>

    <form v-if="status === 'pending' && needsCharge" class="space-y-2" novalidate @submit.prevent="setCharges">
      <p class="text-sm font-medium">Fill in what is not set. Type 0 if it is free. The customer is then sent the total.</p>
      <FormField v-if="order.delivery_charge === null" label="Delivery charge (not set)" :error="errors.delivery_charge" v-slot="{ field }">
        <input v-bind="field" v-model="delivery" inputmode="decimal" autocomplete="off" class="input min-h-11 text-base">
      </FormField>
      <FormField v-if="order.cod_fee === null" label="Cash-on-delivery fee (not set)" :error="errors.cod_fee" v-slot="{ field }">
        <input v-bind="field" v-model="codFee" inputmode="decimal" autocomplete="off" class="input min-h-11 text-base">
      </FormField>
      <button type="submit" class="btn-primary min-h-11" :disabled="busy || (!delivery.trim() && !codFee.trim())">Save charges</button>
    </form>
    <button v-if="status === 'pending' && !needsCharge && totalMissing && !needsAgreement" type="button" class="btn-ghost min-h-11" :disabled="busy" @click="post('charges', {}, 'The total is on its way.')">Send the total again</button>

    <form v-if="status === 'pending' && !needsCharge" class="space-y-2" @submit.prevent="approve">
      <FormField label="Note with the approval (optional)" :error="errors.note" v-slot="{ field }">
        <input v-bind="field" v-model="note" maxlength="500" class="input min-h-11 text-base">
      </FormField>
      <FormField v-if="needsAgreement && isOwnerOrAdmin" label="The customer agreed to the total (required)" hint="The customer has not confirmed it on the website: write when and how they agreed." :error="errors.total_told_note" v-slot="{ field }">
        <input v-bind="field" v-model="toldNote" maxlength="500" class="input min-h-11 text-base">
      </FormField>
      <p v-else-if="needsAgreement" class="text-sm font-medium text-amber-800">The customer has not confirmed the total. Only an Owner or Admin can approve this order.</p>
      <FormField v-else-if="totalMissing && isOwnerOrAdmin" label="Total told by phone" hint="Only when Messenger takes no message any more: write when and how you told the total." :error="errors.total_told_note" v-slot="{ field }">
        <input v-bind="field" v-model="toldNote" maxlength="500" class="input min-h-11 text-base">
      </FormField>
      <button type="submit" class="btn-primary min-h-11" :disabled="busy">Approve order</button>
    </form>

    <button v-if="status !== 'cancelled' && !isCancelling" type="button" class="btn-danger min-h-11" @click="isCancelling = true">Cancel order…</button>
    <form v-else-if="status !== 'cancelled'" class="space-y-2 border-t pt-3" novalidate @submit.prevent="cancel">
      <p v-if="status === 'confirmed'" class="text-sm font-medium text-red-700">This order is already approved. Cancel it only on purpose.</p>
      <FormField label="Why (for your team, the customer is not told)" :error="errors.cancellation_reason" v-slot="{ field }">
        <input v-bind="field" v-model="reason" maxlength="255" class="input min-h-11 text-base">
      </FormField>
      <div class="flex flex-wrap gap-2">
        <button type="submit" class="btn-danger min-h-11" :disabled="busy || !reason.trim()">Cancel the order</button>
        <button type="button" class="btn-ghost min-h-11" @click="isCancelling = false">Keep it</button>
      </div>
    </form>
  </section>
</template>
