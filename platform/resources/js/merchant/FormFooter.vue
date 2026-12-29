<script setup lang="ts">
defineProps<{ busy: boolean; problem: string; notice: string; label: string }>();
</script>

<template>
  <div class="flex flex-wrap items-center gap-3">
    <button type="submit" class="btn-primary min-h-11" :disabled="busy">{{ busy ? 'Saving…' : label }}</button>
    <p role="status" class="text-sm font-medium text-emerald-800">{{ notice }}</p>
    <p v-if="problem" role="alert" class="w-full text-sm font-medium text-red-700">{{ problem }}</p>
  </div>
</template>
