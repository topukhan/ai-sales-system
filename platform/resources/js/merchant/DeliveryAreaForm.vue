<script setup lang="ts">
import { reactive, watch } from 'vue';
import { send } from './api';
import FormField from './FormField.vue';
import FormFooter from './FormFooter.vue';
import type { DeliveryZone } from './types';
import { useForm } from './useForm';

/** Without an area this form adds one. */
const props = defineProps<{ url: string; currency: string; zone?: DeliveryZone }>();
const emit = defineEmits<{ saved: [] }>();
const input = reactive({ name: '', charge: '', is_active: true });
const { busy, errors, problem, notice, submit } = useForm();

watch(() => JSON.stringify(props.zone), () => {
  if (props.zone) Object.assign(input, { name: props.zone.name, charge: props.zone.charge, is_active: props.zone.is_active });
}, { immediate: true });

const save = () => submit(async () => {
  if (props.zone) {
    await send('PATCH', `${props.url}/${props.zone.id}`, input);
  } else {
    await send('POST', props.url, { name: input.name, charge: input.charge });
    Object.assign(input, { name: '', charge: '' });
  }
  emit('saved');
  return 'Saved.';
});

const remove = () => submit(async () => {
  if (!props.zone || !confirm(`Remove ${props.zone.name}? Orders that used it stay as they are.`)) return '';
  await send('DELETE', `${props.url}/${props.zone.id}`);
  emit('saved');
  return 'Removed.';
});
</script>

<template>
  <form class="space-y-3 border-t border-slate-200 pt-4" novalidate @submit.prevent="save">
    <h3 class="font-semibold">{{ zone ? zone.name : 'Add an area' }}<span v-if="zone && !zone.is_active"> (off)</span></h3>
    <div class="grid gap-3 sm:grid-cols-2">
      <FormField label="Area" :error="errors.name" v-slot="{ field }">
        <input v-bind="field" v-model="input.name" autocomplete="off" class="input min-h-11 text-base">
      </FormField>
      <FormField :label="`Delivery charge (${currency})`" :error="errors.charge" v-slot="{ field }">
        <input v-bind="field" v-model="input.charge" inputmode="decimal" autocomplete="off" class="input min-h-11 text-base">
      </FormField>
    </div>
    <label v-if="zone" class="flex min-h-11 items-center gap-2 text-sm">
      <input v-model="input.is_active" type="checkbox" class="h-5 w-5"> Deliver here
    </label>
    <FormFooter :busy="busy" :problem="problem" :notice="notice" :label="zone ? 'Save area' : 'Add area'" />
    <button v-if="zone" type="button" class="btn-danger min-h-11" :disabled="busy" @click="remove">Remove {{ zone.name }}</button>
  </form>
</template>
