<script setup lang="ts">
import { computed } from 'vue';
import FormField from './FormField.vue';
import type { SecretPreview } from './types';

/** The stored value never reaches the page, so the field starts empty and an empty field keeps what is stored. */
const props = defineProps<{ label: string; stored: SecretPreview; error?: string }>();
const value = defineModel<string>('value', { required: true });
const remove = defineModel<boolean>('remove', { required: true });

const hint = computed(() => {
  if (!props.stored.is_set) return 'Not set.';
  return `Set${props.stored.last_four ? `, ends in ${props.stored.last_four}` : ''}. Leave empty to keep it.`;
});
</script>

<template>
  <div>
    <FormField :label="label" :hint="hint" :error="error" v-slot="{ field }">
      <input v-bind="field" v-model="value" type="password" autocomplete="new-password" spellcheck="false" :disabled="remove" class="input min-h-11 text-base">
    </FormField>
    <label v-if="stored.is_set" class="flex min-h-11 items-center gap-2 text-sm">
      <input v-model="remove" type="checkbox" class="h-5 w-5" @change="value = ''"> Remove the stored value
    </label>
  </div>
</template>
