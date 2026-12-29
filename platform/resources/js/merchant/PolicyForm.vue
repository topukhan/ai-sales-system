<script setup lang="ts">
import { reactive, watch } from 'vue';
import { send } from './api';
import FormField from './FormField.vue';
import FormFooter from './FormFooter.vue';
import type { Policy } from './types';
import { useForm } from './useForm';

const props = defineProps<{ url: string; policy: Policy }>();
const emit = defineEmits<{ saved: [] }>();
const input = reactive({ refund_policy_text: '', handoff_timeout_minutes: '' });
const { busy, errors, problem, notice, submit } = useForm();

// Two separate sources, so that a reload with the same values leaves unsaved text alone.
watch([() => props.policy.refund_policy_text, () => props.policy.handoff_timeout_minutes], ([text, minutes]) => {
  Object.assign(input, { refund_policy_text: text ?? '', handoff_timeout_minutes: minutes === null ? '' : String(minutes) });
}, { immediate: true });

const save = () => submit(async () => {
  await send('PUT', props.url, input);
  emit('saved');
  return 'Saved.';
});
</script>

<template>
  <form class="card space-y-4" novalidate @submit.prevent="save">
    <h2 class="section-title">Policy</h2>
    <FormField label="Refund and exchange policy" hint="The AI answers refund questions from this text." :error="errors.refund_policy_text" v-slot="{ field }">
      <textarea v-bind="field" v-model="input.refund_policy_text" rows="4" class="input text-base"></textarea>
    </FormField>
    <FormField label="Reply time limit in minutes" hint="When a chat waits longer for a person, one apology is sent. Not while automatic replies are off on this server. Leave empty for none." :error="errors.handoff_timeout_minutes" v-slot="{ field }">
      <input v-bind="field" v-model="input.handoff_timeout_minutes" inputmode="numeric" autocomplete="off" class="input min-h-11 text-base">
    </FormField>
    <FormFooter :busy="busy" :problem="problem" :notice="notice" label="Save policy" />
  </form>
</template>
