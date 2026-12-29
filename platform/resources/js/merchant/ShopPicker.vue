<script setup lang="ts">
import { ref } from 'vue';
import { send } from './api';
import FormField from './FormField.vue';
import FormFooter from './FormFooter.vue';
import type { ShopLink } from './types';
import { useForm } from './useForm';

const props = defineProps<{ shops: ShopLink[]; canManage: boolean }>();
const selected = defineModel<number | null>({ required: true });
const isAdding = ref(false);
const name = ref('');
const { busy, errors, problem, notice, submit } = useForm();

const add = () => submit(async () => {
  await send('POST', '/merchant/shops', { name: name.value });
  location.reload();
  return 'Added.';
});
</script>

<template>
  <section class="card space-y-3" aria-labelledby="shops-title">
    <h2 id="shops-title" class="section-title">Shops</h2>
    <p v-if="!props.shops.length" class="text-sm">You have no shop here yet. Ask an owner or admin for access.</p>
    <ul class="divide-y divide-slate-200">
      <li v-for="shop in props.shops" :key="shop.id" class="flex flex-wrap items-center justify-between gap-2 py-2">
        <span class="min-w-0 font-medium break-words">{{ shop.name }}</span>
        <span class="flex flex-wrap gap-2">
          <button v-if="canManage" type="button" class="btn-ghost min-h-11" :aria-pressed="selected === shop.id" @click="selected = shop.id">{{ selected === shop.id ? 'Setup shown below' : 'Set up' }}</button>
          <a class="btn-ghost min-h-11" :href="`/merchant/shops/${shop.id}/catalog`" :aria-label="`Products of ${shop.name}`">Products</a>
          <a class="btn-ghost min-h-11" :href="`/merchant/shops/${shop.id}/order-list`" :aria-label="`Orders of ${shop.name}`">Orders</a>
          <a class="btn-primary min-h-11" :href="`/merchant/shops/${shop.id}/inbox`" :aria-label="`Inbox of ${shop.name}`">Inbox</a>
        </span>
      </li>
    </ul>
    <template v-if="canManage">
      <button v-if="!isAdding" type="button" class="btn-ghost min-h-11" @click="isAdding = true">Add another shop</button>
      <form v-else class="space-y-3" novalidate @submit.prevent="add">
        <FormField label="Name of the new shop" :error="errors.name" v-slot="{ field }">
          <input v-bind="field" v-model="name" autocomplete="off" class="input min-h-11 text-base">
        </FormField>
        <FormFooter :busy="busy" :problem="problem" :notice="notice" label="Add shop" />
      </form>
    </template>
  </section>
</template>
