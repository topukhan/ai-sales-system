<script setup lang="ts">
import { reactive, watch } from 'vue';
import { send } from './api';
import FormField from './FormField.vue';
import FormFooter from './FormFooter.vue';
import type { ShopDetails } from './types';
import { useForm } from './useForm';

const props = defineProps<{ url: string; shop: ShopDetails }>();
const emit = defineEmits<{ saved: [] }>();
const input = reactive({ name: '', timezone: '' });
const { busy, errors, problem, notice, submit } = useForm();
const zones = Intl.supportedValuesOf('timeZone');

// Two separate sources, so that a reload with the same values leaves unsaved text alone.
watch([() => props.shop.name, () => props.shop.timezone], ([name, timezone]) => Object.assign(input, { name, timezone }), { immediate: true });

const save = () => submit(async () => {
  await send('PATCH', props.url, input);
  emit('saved');
  return 'Saved.';
});
</script>

<template>
  <form class="card space-y-4" novalidate @submit.prevent="save">
    <h2 class="section-title">Shop details</h2>
    <FormField label="Shop name" :error="errors.name" v-slot="{ field }">
      <input v-bind="field" v-model="input.name" name="shop-name" autocomplete="off" class="input min-h-11 text-base">
    </FormField>
    <FormField label="Time zone" :hint="`Amounts are in ${shop.currency}.`" :error="errors.timezone" v-slot="{ field }">
      <select v-bind="field" v-model="input.timezone" class="input min-h-11 text-base">
        <option v-if="!zones.includes(input.timezone)" :value="input.timezone">{{ input.timezone }}</option>
        <option v-for="zone in zones" :key="zone" :value="zone">{{ zone }}</option>
      </select>
    </FormField>
    <FormFooter :busy="busy" :problem="problem" :notice="notice" label="Save shop details" />
  </form>
</template>
