<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { RequestError, send } from '../api';
import ImportPanel from './ImportPanel.vue';
import ProductForm from './ProductForm.vue';
import { availabilityLabels } from './types';
import type { Product, ProductPage } from './types';

const props = defineProps<{ shopId: number; shopName: string; currency: string; canManage: boolean }>();
const base = `/merchant/shops/${props.shopId}`;

const words = ref('');
const list = ref<ProductPage | null>(null);
const problem = ref('');
/** What is open above the list: nothing, the import, a new product, or one being edited. */
const open = ref<null | 'import' | 'new' | Product>(null);

/** Counts the requests, so a slow old answer never replaces the list somebody asked for later. */
let latest = 0;

async function load(page = 1): Promise<void> {
  const mine = ++latest;
  try {
    const answer = await send<ProductPage>('GET', `${base}/products?${new URLSearchParams({ q: words.value, page: String(page) })}`);
    if (mine !== latest) return;
    list.value = answer;
    problem.value = '';
  } catch (error) {
    if (mine === latest) problem.value = error instanceof RequestError ? error.message : 'The products could not be loaded.';
  }
}

function show(what: 'import' | 'new' | Product): void {
  open.value = what;
  window.scrollTo({ top: 0 });
}

const reload = () => load(list.value?.meta.page ?? 1);
const done = () => {
  open.value = null;
  void reload();
};

onMounted(() => load());
</script>

<template>
  <main class="mx-auto max-w-3xl space-y-4 p-4 pb-12">
    <header class="space-y-1 border-b pb-3">
      <a href="/" class="inline-flex min-h-11 items-center text-sm underline">Back to my shops</a>
      <h1 class="text-lg font-semibold break-words">{{ shopName }} – Products</h1>
    </header>

    <div v-if="canManage && open === null" class="flex flex-wrap gap-2">
      <button type="button" class="btn-primary min-h-11" @click="show('new')">Add product</button>
      <button type="button" class="btn-ghost min-h-11" @click="show('import')">Import CSV</button>
    </div>
    <ImportPanel v-if="open === 'import'" :url="`${base}/imports`" @saved="reload" @cancel="done" />
    <ProductForm v-else-if="open" :key="open === 'new' ? 'new' : open.id" :url="`${base}/products`" :currency="currency" :product="open === 'new' ? undefined : open" @saved="done" @cancel="open = null" />

    <form class="flex gap-2" role="search" @submit.prevent="load()">
      <label for="product-search" class="sr-only">Search products</label>
      <input id="product-search" v-model="words" type="search" maxlength="200" placeholder="Name, code or description" class="input min-h-11 min-w-0 flex-1 text-base">
      <button type="submit" class="btn-ghost min-h-11">Search</button>
    </form>

    <p v-if="problem" role="alert" class="alert-error">{{ problem }}</p>
    <p v-if="!list && !problem" role="status">Loading…</p>
    <template v-if="list">
      <p role="status" class="text-sm text-slate-600">{{ list.meta.total }} {{ list.meta.total === 1 ? 'product' : 'products' }}</p>
      <ul class="space-y-2">
        <li v-for="product in list.data" :key="product.id" class="card flex flex-wrap items-start justify-between gap-2">
          <div class="min-w-0 flex-1 break-words">
            <p class="font-semibold">{{ product.name }}<span v-if="!product.is_active" class="font-normal text-slate-600"> (not active)</span></p>
            <p class="text-sm">{{ currency }} {{ product.price }} · {{ product.availability ? availabilityLabels[product.availability] : 'Availability not set' }}</p>
            <p class="text-sm text-slate-600">{{ product.sku ? `Code ${product.sku}` : 'No code' }}</p>
            <p v-if="!product.editable" class="text-sm text-slate-600">Comes from your connected system.</p>
          </div>
          <button v-if="canManage && product.editable" type="button" class="btn-ghost min-h-11" :aria-label="`Edit ${product.name}`" @click="show(product)">Edit</button>
        </li>
      </ul>
      <nav v-if="list.meta.last_page > 1" class="flex items-center justify-between gap-2 text-sm" aria-label="Pages">
        <button type="button" class="btn-ghost min-h-11" :disabled="list.meta.page <= 1" @click="load(list.meta.page - 1)">Previous</button>
        <span>Page {{ list.meta.page }} of {{ list.meta.last_page }}</span>
        <button type="button" class="btn-ghost min-h-11" :disabled="list.meta.page >= list.meta.last_page" @click="load(list.meta.page + 1)">Next</button>
      </nav>
    </template>
  </main>
</template>
