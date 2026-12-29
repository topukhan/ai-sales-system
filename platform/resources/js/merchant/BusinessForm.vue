<script setup lang="ts">
import { reactive } from 'vue';
import { send } from './api';
import FormField from './FormField.vue';
import FormFooter from './FormFooter.vue';
import { useForm } from './useForm';

/** The server makes one key per page. A second click sends the same key and gets the same business back. */
const props = defineProps<{ submissionKey: string }>();
const input = reactive({ name: '', shop_name: '' });
const { busy, errors, problem, notice, submit } = useForm();

const create = () => submit(async () => {
  await send('POST', '/merchant/tenants', { ...input, submission_key: props.submissionKey });
  location.assign('/');
  return 'Created. Opening…';
});
</script>

<template>
  <form class="card space-y-4" novalidate @submit.prevent="create">
    <div>
      <h1 class="section-title">Create your business</h1>
      <p class="text-sm text-slate-600">You become its owner. You can add more shops and people later.</p>
    </div>
    <FormField label="Business name" :error="errors.name" v-slot="{ field }">
      <input v-bind="field" v-model="input.name" name="name" autocomplete="organization" class="input min-h-11 text-base">
    </FormField>
    <FormField label="First shop" hint="The name customers know, such as your page name." :error="errors.shop_name" v-slot="{ field }">
      <input v-bind="field" v-model="input.shop_name" name="shop_name" autocomplete="off" class="input min-h-11 text-base">
    </FormField>
    <FormFooter :busy="busy" :problem="problem" :notice="notice" label="Create business" />
  </form>
</template>
