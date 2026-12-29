<script setup lang="ts">
import { ref } from 'vue';
import { send } from '../api';
import { useForm } from '../useForm';
import ImportRows from './ImportRows.vue';
import { fieldLabels } from './types';
import type { Columns, Field, Preview, Saved, Upload } from './types';

const props = defineProps<{ url: string }>();
const emit = defineEmits<{ saved: []; cancel: [] }>();

const upload = ref<Upload | null>(null);
const columns = ref<Columns | null>(null);
const preview = ref<Preview | null>(null);
const saved = ref<Saved | null>(null);
const { busy, errors, problem, submit } = useForm();

const choose = (event: Event) => submit(async () => {
  const file = (event.target as HTMLInputElement).files?.[0];
  (event.target as HTMLInputElement).value = '';
  if (!file) return '';
  [upload.value, preview.value, saved.value] = [null, null, null];
  const body = new FormData();
  body.append('file', file);
  upload.value = await send<Upload>('POST', props.url, body);
  columns.value = { ...upload.value.columns };
  return '';
});

const look = () => submit(async () => {
  preview.value = await send<Preview>('PUT', `${props.url}/${upload.value?.id}/columns`, { columns: columns.value });
  return '';
});

const save = () => submit(async () => {
  saved.value = await send<Saved>('POST', `${props.url}/${upload.value?.id}/save`, { revision: preview.value?.revision });
  [upload.value, preview.value] = [null, null];
  emit('saved');
  return '';
});

const fields = Object.keys(fieldLabels) as Field[];
</script>

<template>
  <section class="card space-y-4" aria-labelledby="import-title">
    <h2 id="import-title" class="section-title">Import from a CSV file</h2>
    <p class="text-sm text-slate-600">One product per line, with a code for each. Products that are not in the file stay as they are. At most 1 MB and 2,000 products.</p>
    <label class="block text-sm font-semibold">CSV file
      <input type="file" accept=".csv,.tsv,.txt,text/csv" class="mt-1 block w-full text-base" :disabled="busy" @change="choose">
    </label>
    <p v-for="(message, name) in errors" :key="name" class="text-sm font-medium text-red-700">{{ message }}</p>
    <p v-if="problem" role="alert" class="text-sm font-medium text-red-700">{{ problem }}</p>
    <p v-if="busy" role="status" class="text-sm">Working…</p>

    <form v-if="upload && columns" class="space-y-3" @submit.prevent="look">
      <h3 class="font-semibold">Which column is which? ({{ upload.rows }} lines)</h3>
      <div class="grid gap-3 sm:grid-cols-2">
        <label v-for="field in fields" :key="field" class="block min-w-0 text-sm font-semibold">{{ fieldLabels[field] }}
          <select v-model="columns[field]" class="input mt-1 min-h-11 text-base" @change="preview = null">
            <option :value="null">Not in the file</option>
            <option v-for="(header, index) in upload.headers" :key="index" :value="index">{{ header || `Column ${index + 1}` }}</option>
          </select>
        </label>
      </div>
      <button type="submit" class="btn-primary min-h-11" :disabled="busy || columns.sku === null">Show what will change</button>
    </form>

    <div v-if="preview" class="space-y-4 border-t border-slate-200 pt-4">
      <p role="status" class="font-semibold">{{ preview.new.length }} new, {{ preview.changed.length }} changed, {{ preview.unchanged }} unchanged, {{ preview.bad.length }} cannot be used. Nothing is saved yet.</p>
      <ImportRows title="Cannot be used" :rows="preview.bad" />
      <ImportRows title="Changed" :rows="preview.changed" />
      <ImportRows title="New" :rows="preview.new" />
      <button type="button" class="btn-primary min-h-11" :disabled="busy || (!preview.new.length && !preview.changed.length)" @click="save">Save {{ preview.new.length + preview.changed.length }} products</button>
    </div>

    <div v-if="saved" class="space-y-4 border-t border-slate-200 pt-4">
      <p role="status" class="font-semibold text-emerald-800">Saved: {{ saved.created }} new, {{ saved.updated }} changed, {{ saved.unchanged }} unchanged.</p>
      <ImportRows title="Not saved, changed by someone else" :rows="saved.conflicts" />
      <ImportRows title="Cannot be used" :rows="saved.bad" />
    </div>
    <button type="button" class="btn-ghost min-h-11" @click="emit('cancel')">Close</button>
  </section>
</template>
