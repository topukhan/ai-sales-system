<script setup lang="ts">
import { computed, reactive } from 'vue';
import { send } from './api';
import FormField from './FormField.vue';
import FormFooter from './FormFooter.vue';
import SecretField from './SecretField.vue';
import type { ShopSetup } from './types';
import { useForm } from './useForm';

const props = defineProps<{ url: string; stored: ShopSetup['ai_key']; providers: ShopSetup['ai_providers']; failure: ShopSetup['ai_failure'] }>();
const emit = defineEmits<{ saved: [] }>();
const input = reactive({ provider: props.stored.provider, model: props.stored.model ?? '', api_key: '', remove_api_key: false });
const { busy, errors, problem, notice, submit } = useForm();
const chosen = computed(() => props.providers.find((provider) => provider.name === input.provider) ?? { name: input.provider, label: input.provider, default_model: '' });
// The stored key belongs to the stored provider only.
const stored = computed(() => (input.provider === props.stored.provider ? props.stored : { is_set: false, last_four: null }));

const since = computed(() => (props.failure === null ? '' : new Date(props.failure.since).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' })));

const save = () => submit(async () => {
  await send('PUT', props.url, { ...input });
  Object.assign(input, { api_key: '', remove_api_key: false });
  emit('saved');
  return 'Saved.';
});
</script>

<template>
  <form class="card space-y-4" novalidate @submit.prevent="save">
    <div>
      <h2 class="section-title">AI key</h2>
      <p class="text-sm text-slate-600">Your own {{ chosen.label }} key. Free and paid keys both work.</p>
    </div>
    <p v-if="failure" role="alert" class="alert-error">The AI is not answering since {{ since }}. {{ failure.message }}</p>
    <FormField v-if="providers.length > 1" label="AI provider" :error="errors.provider" v-slot="{ field }">
      <select v-bind="field" v-model="input.provider" class="input min-h-11 text-base">
        <option v-for="provider in providers" :key="provider.name" :value="provider.name">{{ provider.label }}</option>
      </select>
    </FormField>
    <SecretField v-model:value="input.api_key" v-model:remove="input.remove_api_key" :label="`${chosen.label} API key`" :stored="stored" :error="errors.api_key" />
    <FormField label="Model (optional)" :hint="`Leave empty to use ${chosen.default_model}.`" :error="errors.model" v-slot="{ field }">
      <input v-bind="field" v-model="input.model" type="text" autocomplete="off" spellcheck="false" class="input min-h-11 text-base">
    </FormField>
    <FormFooter :busy="busy" :problem="problem" :notice="notice" label="Save AI key" />
  </form>
</template>
