<script setup>
import { reactive, ref } from 'vue';
const props = defineProps({ mode: String });
const form = reactive({ name:'', merchant_name:'', email:'', password:'', password_confirmation:'' });
const errors = ref({}); const busy = ref(false); const notice = ref('');
async function submit() {
  busy.value = true; errors.value = {};
  const res = await fetch(props.mode === 'register' ? '/register' : '/login', {
    method:'POST', headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},
    body: JSON.stringify(form) });
  if (res.redirected && new URL(res.url).pathname === '/login') { location.href='/login'; return; }
  if (res.ok) {
    const data = await res.clone().json().catch(() => null);
    if (data?.redirect) { notice.value = data.message; busy.value = false; return; }
    Object.keys(form).forEach(k=>form[k]=''); location.href='/'; return;
  }
  errors.value = (await res.json()).errors ?? {}; busy.value = false;
}
</script>
<template><main class="mx-auto max-w-md px-6 py-16">
<h1 class="text-2xl font-semibold">{{ mode==='register'?'Create merchant account':'Login' }}</h1>
<p v-if="notice" role="status" aria-live="polite" class="mt-4 rounded border px-3 py-2">{{notice}} <a class="underline" href="/login">Login</a></p>
<form class="mt-6 space-y-4" @submit.prevent="submit">
<template v-if="mode==='register'">
<input v-model="form.name" placeholder="Your name" class="w-full rounded border px-3 py-2"><p v-if="errors.name" class="text-red-600">{{errors.name[0]}}</p>
<input v-model="form.merchant_name" placeholder="Shop / merchant name" class="w-full rounded border px-3 py-2"><p v-if="errors.merchant_name" class="text-red-600">{{errors.merchant_name[0]}}</p>
</template>
<input v-model="form.email" type="email" placeholder="Email" class="w-full rounded border px-3 py-2"><p v-if="errors.email" class="text-red-600">{{errors.email[0]}}</p>
<input v-model="form.password" type="password" placeholder="Password" class="w-full rounded border px-3 py-2"><p v-if="errors.password" class="text-red-600">{{errors.password[0]}}</p>
<input v-if="mode==='register'" v-model="form.password_confirmation" type="password" placeholder="Confirm password" class="w-full rounded border px-3 py-2">
<button :disabled="busy" class="rounded bg-black px-4 py-2 text-white">{{busy?'Please wait…':(mode==='register'?'Register':'Login')}}</button>
</form>
<a class="mt-4 block underline" :href="mode==='register'?'/login':'/register'">{{mode==='register'?'Already have account? Login':'New? Register'}}</a>
</main></template>
