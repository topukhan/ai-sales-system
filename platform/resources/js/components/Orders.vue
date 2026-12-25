<script setup>
import { onMounted, ref } from 'vue';
const orders = ref([]); const error = ref(''); const notice = ref(''); const loading = ref(true);
const csrf = document.querySelector('meta[name=csrf-token]').content;
async function load(){
  loading.value = true;
  try {
    const res = await fetch('/inbox/orders',{headers:{Accept:'application/json'}});
    if(!res.ok) throw new Error();
    orders.value = (await res.json()).data || [];
  } catch { error.value = 'Could not load orders.'; }
  loading.value = false;
}
async function setStatus(order, status){
  error.value=''; notice.value='';
  if(status==='cancelled' && !confirm('Cancel this order?')) return;
  const res = await fetch('/inbox/orders/'+order.id+'/status',{method:'PATCH',
    headers:{'Content-Type':'application/json',Accept:'application/json','X-CSRF-TOKEN':csrf},
    body:JSON.stringify({status})});
  if(!res.ok){ const d = await res.json().catch(()=>({}));
    error.value = d.errors?.status?.[0] || 'Could not update order.'; return; }
  notice.value = 'Order '+status+'.'; load();
}
onMounted(load);
</script>
<template><section class="mt-12" aria-label="Orders">
<div class="flex flex-wrap items-center justify-between gap-2">
<h2 class="text-2xl font-semibold">Orders</h2>
<button type="button" class="underline focus-visible:outline-2" @click="load">Refresh</button></div>
<p v-if="error" role="alert" class="mt-2 text-red-600">{{ error }}</p>
<p v-if="notice" aria-live="polite" class="mt-2 text-green-700">{{ notice }}</p>
<p v-if="loading" class="mt-4 text-gray-500">Loading…</p>
<p v-else-if="!orders.length" class="mt-4 text-gray-500">No orders yet.</p>
<ul v-else class="mt-4 space-y-2">
<li v-for="o in orders" :key="o.id" class="rounded border px-4 py-3">
<div class="flex flex-wrap justify-between gap-2">
<strong class="min-w-0 break-words">#{{ o.id }} · {{ o.status }}</strong>
<span class="tabular-nums">Total {{ o.total }}</span></div>
<ul class="mt-1 text-sm text-gray-600">
<li v-for="i in o.items" :key="i.id" class="break-words">{{ i.name }} × {{ i.quantity }} — <span class="tabular-nums">{{ i.line_total }}</span></li></ul>
<dl v-if="o.grand_total !== undefined && o.grand_total !== null" class="mt-2 space-y-0.5 text-sm text-gray-600">
<div class="flex flex-wrap justify-between gap-2"><dt>Subtotal</dt><dd class="tabular-nums">{{ o.subtotal }}</dd></div>
<div v-if="Number(o.discount) > 0" class="flex flex-wrap justify-between gap-2"><dt>Discount</dt><dd class="tabular-nums">-{{ o.discount }}</dd></div>
<div class="flex flex-wrap justify-between gap-2"><dt class="min-w-0 break-words">Delivery{{ o.delivery_zone_name ? ' (' + o.delivery_zone_name + ')' : '' }}</dt><dd class="tabular-nums">{{ o.delivery_charge }}</dd></div>
<div v-if="Number(o.cod_fee) > 0" class="flex flex-wrap justify-between gap-2"><dt>COD fee</dt><dd class="tabular-nums">{{ o.cod_fee }}</dd></div>
<div class="flex flex-wrap justify-between gap-2 font-medium text-black"><dt>Grand total</dt><dd class="tabular-nums">{{ o.grand_total }}</dd></div>
<div v-if="Number(o.advance_paid) > 0" class="flex flex-wrap justify-between gap-2"><dt>Advance paid</dt><dd class="tabular-nums">{{ o.advance_paid }}</dd></div>
<div class="flex flex-wrap justify-between gap-2"><dt>Due{{ o.payment_method ? ' (' + o.payment_method.toUpperCase() + ')' : '' }}</dt><dd class="tabular-nums">{{ o.due_amount }}</dd></div>
</dl>
<p class="mt-1 text-xs text-gray-500">{{ o.customer_confirmed_at ? 'Customer confirmed' : 'Awaiting customer confirmation' }}</p>
<div v-if="o.status==='pending'" class="mt-2 flex flex-wrap gap-2">
<button type="button" class="rounded bg-black px-3 py-1 text-white focus-visible:outline-2" @click="setStatus(o,'confirmed')">Confirm</button>
<button type="button" class="rounded border px-3 py-1 focus-visible:outline-2" @click="setStatus(o,'cancelled')">Cancel</button>
</div></li></ul></section></template>
