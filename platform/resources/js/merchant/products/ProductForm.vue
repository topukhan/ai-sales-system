<script setup lang="ts">
import { reactive } from 'vue';
import { send } from '../api';
import FormField from '../FormField.vue';
import FormFooter from '../FormFooter.vue';
import { useForm } from '../useForm';
import { availabilityLabels } from './types';
import type { Product } from './types';

/** Without a product this form adds one. */
const props = defineProps<{ url: string; currency: string; product?: Product }>();
const emit = defineEmits<{ saved: []; cancel: [] }>();
const input = reactive({
  name: props.product?.name ?? '',
  sku: props.product?.sku ?? '',
  price: props.product?.price ?? '',
  description: props.product?.description ?? '',
  availability: props.product?.availability ?? 'in_stock',
  is_active: props.product?.is_active ?? true,
});
const { busy, errors, problem, notice, submit } = useForm();

const save = () => submit(async () => {
  await send(props.product ? 'PATCH' : 'POST', props.product ? `${props.url}/${props.product.id}` : props.url, input);
  emit('saved');
  return 'Saved.';
});
</script>

<template>
  <form class="card space-y-3" novalidate @submit.prevent="save">
    <h2 class="section-title break-words">{{ product ? `Edit ${product.name}` : 'Add a product' }}</h2>
    <FormField label="Name" :error="errors.name" v-slot="{ field }">
      <input v-bind="field" v-model="input.name" autocomplete="off" class="input min-h-11 text-base">
    </FormField>
    <div class="grid gap-3 sm:grid-cols-2">
      <FormField label="Code" hint="Needed to update prices from a file." :error="errors.sku" v-slot="{ field }">
        <input v-bind="field" v-model="input.sku" autocomplete="off" class="input min-h-11 text-base">
      </FormField>
      <FormField :label="`Price (${currency})`" :error="errors.price" v-slot="{ field }">
        <input v-bind="field" v-model="input.price" inputmode="decimal" autocomplete="off" class="input min-h-11 text-base">
      </FormField>
    </div>
    <FormField label="Description" :error="errors.description" v-slot="{ field }">
      <textarea v-bind="field" v-model="input.description" rows="3" class="input text-base" />
    </FormField>
    <FormField label="Availability" :error="errors.availability" v-slot="{ field }">
      <select v-bind="field" v-model="input.availability" class="input min-h-11 text-base">
        <option v-for="(label, value) in availabilityLabels" :key="value" :value="value">{{ label }}</option>
      </select>
    </FormField>
    <label class="flex min-h-11 items-center gap-2 text-sm">
      <input v-model="input.is_active" type="checkbox" class="h-5 w-5"> Active: customers can be told about it
    </label>
    <FormFooter :busy="busy" :problem="problem" :notice="notice" :label="product ? 'Save product' : 'Add product'" />
    <button type="button" class="btn-ghost min-h-11" @click="emit('cancel')">Close</button>
  </form>
</template>
