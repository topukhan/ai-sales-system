<script setup lang="ts">
import { ref } from 'vue';
import { send } from '../api';
import type { ProductPage } from '../products/types';
import { messageOf, money } from './format';

const props = defineProps<{ base: string; currency: string }>();
const emit = defineEmits<{ pick: [product: { id: number; name: string; price: string }] }>();

const words = ref('');
const found = ref<ProductPage['data'] | null>(null);
const problem = ref('');

async function search(): Promise<void> {
  try {
    found.value = (await send<ProductPage>('GET', `${props.base}/products?${new URLSearchParams({ q: words.value })}`)).data.filter((product) => product.is_active);
    problem.value = '';
  } catch (error) {
    problem.value = messageOf(error);
  }
}

function pick(product: ProductPage['data'][number]): void {
  emit('pick', { id: product.id, name: product.name, price: product.price });
  found.value = null;
  words.value = '';
}
</script>

<template>
  <div class="space-y-2">
    <div class="flex gap-2">
      <label class="min-w-0 flex-1 text-sm">Add a product
        <input v-model="words" type="search" maxlength="200" class="input min-h-11 text-base" placeholder="Name or code" @keydown.enter.prevent="search">
      </label>
      <button type="button" class="btn-ghost min-h-11 self-end" @click="search">Search</button>
    </div>
    <p v-if="problem" role="alert" class="alert-error">{{ problem }}</p>
    <p v-if="found && !found.length" class="text-sm text-slate-600">No product found.</p>
    <ul v-else-if="found" class="max-h-48 divide-y overflow-y-auto rounded border bg-white">
      <li v-for="product in found" :key="product.id">
        <button type="button" class="flex min-h-11 w-full items-center justify-between gap-2 px-2 text-left text-sm" @click="pick(product)">
          <span class="min-w-0 break-words">{{ product.name }}</span><span class="shrink-0">{{ money(product.price, currency) }}</span>
        </button>
      </li>
    </ul>
  </div>
</template>
