<script setup lang="ts">
import { computed, ref } from 'vue';
import { fieldLabels, shown } from './types';
import type { Field, ImportRow } from './types';

const props = defineProps<{ title: string; rows: ImportRow[] }>();

/** A phone gets slow with thousands of lines at once. */
const STEP = 100;
const count = ref(STEP);
const visible = computed(() => props.rows.slice(0, count.value));
const entries = (row: ImportRow) => Object.entries(row.changes ?? {}) as [Field, { from: string | boolean | null; to: string | boolean | null }][];
</script>

<template>
  <section v-if="rows.length" class="space-y-2">
    <h3 class="font-semibold">{{ title }} ({{ rows.length }})</h3>
    <ul class="divide-y divide-slate-200 text-sm">
      <li v-for="row in visible" :key="row.line" class="py-2 break-words">
        <p><strong>Line {{ row.line }}</strong> · {{ row.sku ?? 'no code' }}<span v-if="row.name"> · {{ row.name }}</span></p>
        <p v-if="row.reason" class="text-red-700">{{ row.reason }}</p>
        <p v-for="[field, change] in entries(row)" :key="field">
          {{ fieldLabels[field] }}: <span class="text-slate-600">{{ shown(field, change.from) }}</span> → <strong>{{ shown(field, change.to) }}</strong>
        </p>
        <p v-if="row.values && !entries(row).length && !row.reason" class="text-slate-600">
          <span v-for="(value, field) in row.values" :key="field" class="mr-3">{{ fieldLabels[field] }}: {{ shown(field, value) }}</span>
        </p>
      </li>
    </ul>
    <button v-if="rows.length > count" type="button" class="btn-ghost min-h-11" @click="count += STEP">Show more ({{ rows.length - count }} left)</button>
  </section>
</template>
