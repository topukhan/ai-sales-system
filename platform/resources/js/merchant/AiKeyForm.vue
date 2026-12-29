<script setup lang="ts">
import { reactive } from 'vue';
import { send } from './api';
import FormFooter from './FormFooter.vue';
import SecretField from './SecretField.vue';
import type { ShopSetup } from './types';
import { useForm } from './useForm';

const props = defineProps<{ url: string; stored: ShopSetup['ai_key'] }>();
const emit = defineEmits<{ saved: [] }>();
const input = reactive({ api_key: '', remove_api_key: false });
const { busy, errors, problem, notice, submit } = useForm();

const save = () => submit(async () => {
  await send('PUT', props.url, { provider: props.stored.provider, ...input });
  Object.assign(input, { api_key: '', remove_api_key: false });
  emit('saved');
  return 'Saved.';
});
</script>

<template>
  <form class="card space-y-4" novalidate @submit.prevent="save">
    <div>
      <h2 class="section-title">AI key</h2>
      <p class="text-sm text-slate-600">Your own Google Gemini key. Free and paid keys both work.</p>
    </div>
    <SecretField v-model:value="input.api_key" v-model:remove="input.remove_api_key" label="Gemini API key" :stored="stored" :error="errors.api_key" />
    <FormFooter :busy="busy" :problem="problem" :notice="notice" label="Save AI key" />
  </form>
</template>
