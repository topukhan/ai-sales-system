<script setup lang="ts">
import { ref } from 'vue';
import { send } from '../api';
import { useForm } from '../useForm';
import type { Question } from './types';

const props = defineProps<{ chatUrl: string; question: Question }>();
const emit = defineEmits<{ saved: [] }>();

const { busy, errors, problem, submit } = useForm();
const answer = ref('');

function save(): Promise<void> {
  return submit(async () => {
    await send<Question>('POST', `${props.chatUrl}/questions/${props.question.id}/answer`, { answer: answer.value.trim() });
    emit('saved');
    return '';
  });
}
</script>

<template>
  <form class="space-y-2 rounded border border-amber-300 bg-amber-50 p-2" @submit.prevent="save">
    <label :for="`answer-${question.id}`" class="block break-words text-sm font-medium">{{ question.question }}</label>
    <p v-if="question.blocked" class="text-xs text-red-800">An answer is saved, but not sent. {{ question.blocked }}.</p>
    <textarea :id="`answer-${question.id}`" v-model="answer" rows="2" maxlength="2000" class="w-full rounded border bg-white p-2 text-base md:text-sm" placeholder="Your answer for the customer"></textarea>
    <p v-if="problem" role="alert" class="text-sm text-red-700">{{ errors.answer ?? problem }}</p>
    <button type="submit" class="min-h-11 w-full rounded bg-slate-900 px-3 py-1.5 text-sm text-white disabled:opacity-50 sm:w-auto md:min-h-0" :disabled="busy || !answer.trim()">{{ busy ? 'Sending…' : 'Send answer' }}</button>
  </form>
</template>
