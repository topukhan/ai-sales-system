<script setup lang="ts">
import { send } from './api';
import type { Business } from './types';
import { useForm } from './useForm';

defineProps<{ businesses: Business[]; activeId: number | null }>();
defineEmits<{ create: [] }>();
const { busy, problem, submit } = useForm();

const open = (business: Business) => submit(async () => {
  await send('POST', '/merchant/tenant/switch', { tenant_id: business.id });
  location.assign('/');
  return '';
});
</script>

<template>
  <section class="card space-y-3" aria-labelledby="business-title">
    <h1 id="business-title" class="section-title">{{ businesses.find((business) => business.id === activeId)?.name ?? 'Choose a business' }}</h1>
    <ul v-if="businesses.length > 1" class="space-y-2">
      <li v-for="business in businesses" :key="business.id">
        <button type="button" class="btn-ghost min-h-11 w-full justify-between whitespace-normal text-left" :disabled="busy || business.id === activeId" @click="open(business)">
          <span class="min-w-0 break-words">{{ business.name }}</span><span class="font-normal">{{ business.id === activeId ? 'open now' : business.role }}</span>
        </button>
      </li>
    </ul>
    <p v-if="problem" role="alert" class="text-sm font-medium text-red-700">{{ problem }}</p>
    <button type="button" class="btn-ghost min-h-11" @click="$emit('create')">Create another business</button>
  </section>
</template>
