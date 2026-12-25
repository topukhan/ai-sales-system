<script setup>
import { computed, reactive, ref } from 'vue';
const props = defineProps({ mode: String, token: String, email: String });
const form = reactive({ name:'', merchant_name:'', email: props.email ?? '', password:'', password_confirmation:'', token: props.token ?? '' });
const errors = ref({}); const busy = ref(false); const notice = ref('');
const titles = { register:'Create merchant account', login:'Login', 'forgot-password':'Forgot Password', 'reset-password':'Reset Password' };
const actions = { register:'Register', login:'Login', 'forgot-password':'Send Reset Link', 'reset-password':'Reset Password' };
const endpoints = { register:'/register', login:'/login', 'forgot-password':'/forgot-password', 'reset-password':'/reset-password' };
const title = computed(() => titles[props.mode] ?? 'Login');
async function submit() {
  busy.value = true; errors.value = {}; notice.value = '';
  const res = await fetch(endpoints[props.mode], {
    method:'POST', headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},
    body: JSON.stringify(form) });
  if (res.redirected && new URL(res.url).pathname === '/login') { location.href='/login'; return; }
  if (res.ok) {
    const data = await res.clone().json().catch(() => null);
    if (data?.message && props.mode !== 'login') {
      notice.value = data.message; busy.value = false;
      form.password = ''; form.password_confirmation = '';
      if (data.redirect && props.mode === 'reset-password') setTimeout(() => location.href = data.redirect, 1200);
      return;
    }
    Object.keys(form).forEach(k=>form[k]=''); location.href='/'; return;
  }
  errors.value = (await res.json().catch(() => ({}))).errors ?? {}; busy.value = false;
}
</script>
<template><main class="mx-auto w-full max-w-md overflow-x-hidden px-4 py-16 sm:px-6">
<h1 class="text-2xl font-semibold">{{ title }}</h1>
<p v-if="notice" role="status" aria-live="polite" class="mt-4 rounded border px-3 py-2">{{notice}} <a class="underline focus-visible:outline-2" href="/login">Login</a></p>
<form class="mt-6 space-y-4" @submit.prevent="submit" novalidate>
<template v-if="mode==='register'">
<div><label for="name" class="mb-1 block text-sm font-medium">Your name</label>
<input id="name" name="name" autocomplete="name" v-model="form.name" placeholder="Your name" class="w-full min-w-0 rounded border px-3 py-2 focus-visible:outline-2"><p v-if="errors.name" role="alert" class="mt-1 text-sm text-red-600">{{errors.name[0]}}</p></div>
<div><label for="merchant_name" class="mb-1 block text-sm font-medium">Shop / merchant name</label>
<input id="merchant_name" name="merchant_name" autocomplete="organization" v-model="form.merchant_name" placeholder="Shop / merchant name" class="w-full min-w-0 rounded border px-3 py-2 focus-visible:outline-2"><p v-if="errors.merchant_name" role="alert" class="mt-1 text-sm text-red-600">{{errors.merchant_name[0]}}</p></div>
</template>
<div><label for="email" class="mb-1 block text-sm font-medium">Email</label>
<input id="email" name="email" type="email" inputmode="email" autocomplete="email" v-model="form.email" placeholder="Email" class="w-full min-w-0 rounded border px-3 py-2 focus-visible:outline-2"><p v-if="errors.email" role="alert" class="mt-1 text-sm text-red-600">{{errors.email[0]}}</p></div>
<template v-if="mode!=='forgot-password'">
<div><label for="password" class="mb-1 block text-sm font-medium">{{ mode==='login' ? 'Password' : 'New password' }}</label>
<input id="password" name="password" type="password" :autocomplete="mode==='login' ? 'current-password' : 'new-password'" v-model="form.password" placeholder="Password" class="w-full min-w-0 rounded border px-3 py-2 focus-visible:outline-2"><p v-if="errors.password" role="alert" class="mt-1 text-sm text-red-600">{{errors.password[0]}}</p></div>
<div v-if="mode==='register' || mode==='reset-password'"><label for="password_confirmation" class="mb-1 block text-sm font-medium">Confirm password</label>
<input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" v-model="form.password_confirmation" placeholder="Confirm password" class="w-full min-w-0 rounded border px-3 py-2 focus-visible:outline-2"></div>
</template>
<button :disabled="busy" class="rounded bg-black px-4 py-2 text-white hover:bg-neutral-800 focus-visible:outline-2 disabled:opacity-60">{{busy?'Please wait…':actions[mode]}}</button>
</form>
<a v-if="mode==='login'" class="mt-4 block underline focus-visible:outline-2" href="/forgot-password">Forgot password?</a>
<a class="mt-4 block underline focus-visible:outline-2" :href="mode==='register'?'/login':'/register'">{{mode==='register'?'Already have account? Login':'New? Register'}}</a>
</main></template>
