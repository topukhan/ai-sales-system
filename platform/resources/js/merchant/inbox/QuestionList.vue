<script setup lang="ts">
import { computed } from 'vue';
import QuestionForm from './QuestionForm.vue';
import { timeLabel } from './labels';
import type { Question } from './types';

const props = defineProps<{ chatUrl: string; questions: Question[] }>();
defineEmits<{ saved: [] }>();

const open = computed(() => props.questions.filter((question) => question.state === 'open'));
const answered = computed(() => props.questions.filter((question) => question.state === 'answered'));
</script>

<template>
  <section v-if="questions.length" class="space-y-2" aria-label="Questions for you">
    <template v-if="open.length">
      <h3 class="text-sm font-semibold">The AI could not answer</h3>
      <QuestionForm v-for="question in open" :key="question.id" :chat-url="chatUrl" :question="question" @saved="$emit('saved')" />
    </template>
    <details v-if="answered.length" class="rounded border px-2 py-1 text-sm">
      <summary class="cursor-pointer py-2 text-xs font-medium md:py-1">Answered questions ({{ answered.length }})</summary>
      <dl class="space-y-2 pb-2">
        <div v-for="question in answered" :key="question.id">
          <dt class="break-words font-medium">{{ question.question }}</dt>
          <dd class="whitespace-pre-wrap break-words">{{ question.answer }}</dd>
          <dd class="text-xs text-slate-600">
            {{ question.answered_by }}<template v-if="question.answered_at"> · {{ timeLabel(question.answered_at) }}</template>
            <template v-if="question.delivery"> · {{ question.delivery }}</template>
          </dd>
        </div>
      </dl>
    </details>
  </section>
</template>
