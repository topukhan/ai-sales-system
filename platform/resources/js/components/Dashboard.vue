<script setup>
import { onMounted, reactive, ref } from 'vue';
import Inbox from './Inbox.vue';
import Orders from './Orders.vue';
const props = defineProps({ merchant: String });
const products = ref([]); const form = reactive({name:'',price:''}); const error = ref('');
const csrf = document.querySelector('meta[name=csrf-token]').content;
async function load(){ products.value = await (await fetch('/products',{headers:{Accept:'application/json'}})).json(); }
async function add(){
  error.value='';
  const res = await fetch('/products',{method:'POST',headers:{'Content-Type':'application/json',Accept:'application/json','X-CSRF-TOKEN':csrf},body:JSON.stringify(form)});
  if(!res.ok){ error.value='Could not save. Check name and price.'; return; }
  form.name=''; form.price=''; load();
}
async function remove(id){ await fetch('/products/'+id,{method:'DELETE',headers:{'X-CSRF-TOKEN':csrf}}); load(); }
async function logout(){ await fetch('/logout',{method:'POST',headers:{'X-CSRF-TOKEN':csrf}}); location.href='/login'; }
onMounted(load);
</script>
<template><main class="mx-auto w-full max-w-3xl overflow-x-hidden px-4 py-10 sm:px-6 sm:py-16">
<div class="flex flex-wrap items-center justify-between gap-2"><h1 class="min-w-0 break-words text-2xl font-semibold sm:text-3xl">{{ merchant || 'AI Sales System' }}</h1>
<button type="button" class="underline focus-visible:outline-2" @click="logout">Logout</button></div>
<p class="mt-2 text-gray-600">Products (your merchant only)</p>
<form class="mt-6 flex flex-col gap-2 sm:flex-row" @submit.prevent="add">
<input v-model="form.name" name="product_name" autocomplete="off" aria-label="Product name" placeholder="Product name…" class="w-full min-w-0 rounded border px-3 py-2">
<input v-model="form.price" name="price" autocomplete="off" aria-label="Price" inputmode="decimal" type="number" step="0.01" min="0" placeholder="Price" class="w-full min-w-0 rounded border px-3 py-2">
<button class="w-full rounded bg-black px-4 py-2 text-white sm:w-auto">Add</button></form>
<p v-if="error" class="mt-2 text-red-600">{{error}}</p>
<ul class="mt-6 space-y-2"><li v-for="p in products" :key="p.id" class="flex flex-wrap justify-between gap-2 rounded border px-4 py-3">
<span>{{p.name}} — {{p.price}}</span><button class="underline" @click="remove(p.id)">Delete</button></li></ul>
<Orders /><Inbox /></main></template>
