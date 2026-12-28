<script setup lang="ts">
import { computed } from 'vue';
import type { StatusRow } from './types';

const props = defineProps<{ rows: StatusRow[] }>();
const missing = computed(() => props.rows.filter((row) => row.is_missing));
</script>

<template>
  <section class="card space-y-3" aria-labelledby="status-title">
    <h2 id="status-title" class="section-title">Setup status</h2>
    <p v-if="!missing.length" class="alert-ok">Nothing is missing.</p>
    <template v-else>
      <p class="text-sm">{{ missing.length }} of {{ rows.length }} settings are not set yet. Until then this happens:</p>
      <ul class="space-y-2">
        <li v-for="row in missing" :key="row.key" class="rounded-lg border p-3 text-sm" :class="row.blocks ? 'border-red-300 bg-red-50' : 'border-amber-300 bg-amber-50'">
          <p class="font-semibold">{{ row.label }}: not set</p>
          <p>{{ row.default }}</p>
          <p v-if="row.blocks" class="font-medium text-red-800">Does not work yet: {{ row.blocks }}</p>
        </li>
      </ul>
    </template>
  </section>
</template>
