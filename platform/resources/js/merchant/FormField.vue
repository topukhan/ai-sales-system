<script setup lang="ts">
import { computed, useId } from 'vue';

const props = defineProps<{ label: string; error?: string; hint?: string }>();

const id = useId();
const describedBy = computed(() => [props.hint ? `${id}-hint` : '', props.error ? `${id}-error` : ''].filter(Boolean).join(' ') || undefined);
</script>

<template>
  <div class="min-w-0">
    <label :for="id" class="mb-1 block text-sm font-semibold text-slate-700">{{ label }}</label>
    <slot :field="{ id, 'aria-describedby': describedBy, 'aria-invalid': error ? true : undefined }" />
    <p v-if="hint" :id="`${id}-hint`" class="mt-1 text-sm text-slate-600">{{ hint }}</p>
    <p v-if="error" :id="`${id}-error`" class="mt-1 text-sm font-medium text-red-700">{{ error }}</p>
  </div>
</template>
