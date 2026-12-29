<script setup>
import { computed, reactive, ref } from 'vue';
const props = defineProps({ mode: String, token: String, email: String, accountOnly: Boolean });
const form = reactive({ name:'', merchant_name:'', email: props.email ?? '', password:'', password_confirmation:'', token: props.token ?? '' });
const errors = ref({}); const busy = ref(false); const notice = ref('');
const titles = { register:'Create merchant account', login:'Login', 'forgot-password':'Forgot Password', 'reset-password':'Reset Password' };
const subtitles = {
  register:'Set up your shop and let the AI answer from your own catalog.',
  login:'Welcome back. Open your merchant dashboard.',
  'forgot-password':'Enter your email and we will send a reset link.',
  'reset-password':'Choose a new password for your account.',
};
const actions = { register:'Register', login:'Login', 'forgot-password':'Send Reset Link', 'reset-password':'Reset Password' };
const endpoints = { register:'/register', login:'/login', 'forgot-password':'/forgot-password', 'reset-password':'/reset-password' };
const title = computed(() => titles[props.mode] ?? 'Login');
const subtitle = computed(() => subtitles[props.mode] ?? subtitles.login);
const bullets = [
  { title:'Answers from your catalog', text:'Prices and availability come from your products, not guesses.' },
  { title:'Messenger and website, one inbox', text:'Connect your Facebook Page and embed the website widget.' },
  { title:'Orders captured in chat', text:'Customer orders land in your dashboard, ready to confirm.' },
];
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
<template>
<main class="min-h-screen overflow-x-hidden lg:grid lg:grid-cols-[1.05fr_1fr]">
  <!-- Brand panel: compact header on mobile, full split panel on desktop -->
  <section class="relative overflow-hidden bg-gradient-to-br from-indigo-700 via-[#4F46E5] to-violet-700 text-white">
    <div aria-hidden="true" class="pointer-events-none absolute -right-24 -top-24 h-72 w-72 rounded-full bg-white/10 blur-2xl"></div>
    <div aria-hidden="true" class="pointer-events-none absolute -bottom-32 -left-16 h-80 w-80 rounded-full bg-violet-400/20 blur-3xl"></div>
    <div class="relative mx-auto flex w-full max-w-xl flex-col px-5 py-8 sm:px-8 lg:min-h-screen lg:justify-between lg:py-12">
      <div class="flex items-center gap-3">
        <span aria-hidden="true" class="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-white/15 shadow-inner ring-1 ring-white/25">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="h-6 w-6">
            <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>
          </svg>
        </span>
        <span class="min-w-0">
          <span class="block truncate text-lg font-bold leading-tight">AI Sales System</span>
          <span class="block text-sm text-indigo-100">Merchant dashboard</span>
        </span>
      </div>
      <div class="hidden lg:block">
        <h2 class="max-w-md text-4xl font-bold leading-tight tracking-tight [text-wrap:balance]">
          Your shop, answering customers while you run it.
        </h2>
        <p class="mt-3 max-w-md text-[15px] leading-relaxed text-indigo-100">
          One assistant for Messenger and your website, grounded in your own products and prices.
        </p>
        <ul class="mt-8 space-y-5">
          <li v-for="b in bullets" :key="b.title" class="flex gap-3.5">
            <span aria-hidden="true" class="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-white/15 ring-1 ring-white/25">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" class="h-3.5 w-3.5">
                <path d="M20 6 9 17l-5-5"/>
              </svg>
            </span>
            <span class="min-w-0">
              <span class="block font-semibold">{{ b.title }}</span>
              <span class="mt-0.5 block text-sm leading-relaxed text-indigo-100">{{ b.text }}</span>
            </span>
          </li>
        </ul>
      </div>
      <p class="hidden text-sm text-indigo-200 lg:block">Your catalog stays yours. The AI answers only from it.</p>
    </div>
  </section>

  <!-- Form side -->
  <section class="flex items-start justify-center px-4 py-8 sm:px-6 lg:items-center lg:py-12">
    <div class="card w-full max-w-md p-6 shadow-[0_8px_30px_rgb(15_23_42/0.06)] sm:p-8">
      <h1 class="text-2xl font-bold tracking-tight text-slate-900 [text-wrap:balance]">{{ title }}</h1>
      <p class="mt-1.5 text-sm leading-relaxed text-slate-500">{{ subtitle }}</p>

      <p v-if="notice" role="status" aria-live="polite" class="alert-ok mt-5">
        {{ notice }} <a class="font-semibold underline underline-offset-2" href="/login">Login</a>
      </p>

      <form class="mt-6 space-y-4" @submit.prevent="submit" novalidate>
        <template v-if="mode==='register'">
          <div>
            <label for="name" class="label">Your name</label>
            <input id="name" name="name" autocomplete="name" v-model="form.name" placeholder="Your name…" class="input">
            <p v-if="errors.name" role="alert" class="mt-1.5 text-sm font-medium text-red-600">{{ errors.name[0] }}</p>
          </div>
          <div v-if="!accountOnly">
            <label for="merchant_name" class="label">Shop / merchant name</label>
            <input id="merchant_name" name="merchant_name" autocomplete="organization" v-model="form.merchant_name" placeholder="Shop / merchant name…" class="input">
            <p v-if="errors.merchant_name" role="alert" class="mt-1.5 text-sm font-medium text-red-600">{{ errors.merchant_name[0] }}</p>
          </div>
        </template>
        <div>
          <label for="email" class="label">Email</label>
          <input id="email" name="email" type="email" inputmode="email" autocomplete="email" spellcheck="false" v-model="form.email" placeholder="you@shop.com…" class="input">
          <p v-if="errors.email" role="alert" class="mt-1.5 text-sm font-medium text-red-600">{{ errors.email[0] }}</p>
        </div>
        <template v-if="mode!=='forgot-password'">
          <div>
            <label for="password" class="label">{{ mode==='login' ? 'Password' : 'New password' }}</label>
            <input id="password" name="password" type="password" :autocomplete="mode==='login' ? 'current-password' : 'new-password'" v-model="form.password" placeholder="Password…" class="input">
            <p v-if="errors.password" role="alert" class="mt-1.5 text-sm font-medium text-red-600">{{ errors.password[0] }}</p>
          </div>
          <div v-if="mode==='register' || mode==='reset-password'">
            <label for="password_confirmation" class="label">Confirm password</label>
            <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" v-model="form.password_confirmation" placeholder="Confirm password…" class="input">
          </div>
        </template>
        <button :disabled="busy" class="btn-primary min-h-12 w-full text-[15px]">
          <svg v-if="busy" aria-hidden="true" viewBox="0 0 24 24" fill="none" class="h-4 w-4 animate-spin motion-reduce:animate-none">
            <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" opacity="0.25"/>
            <path d="M22 12a10 10 0 0 0-10-10v3a7 7 0 0 1 7 7h3Z" fill="currentColor"/>
          </svg>
          {{ busy ? 'Please wait…' : actions[mode] }}
        </button>
      </form>

      <div class="mt-6 space-y-2.5 border-t border-slate-100 pt-5 text-sm">
        <a v-if="mode==='login'" class="block font-medium text-indigo-700 underline decoration-indigo-300 underline-offset-2 hover:text-indigo-900" href="/forgot-password">Forgot password?</a>
        <a class="block font-medium text-indigo-700 underline decoration-indigo-300 underline-offset-2 hover:text-indigo-900" :href="mode==='register'?'/login':'/register'">{{ mode==='register' ? 'Already have account? Login' : 'New? Register' }}</a>
      </div>
    </div>
  </section>
</main>
</template>
