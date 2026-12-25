<script setup>
const channels = ['Website widget', 'Messenger', 'WhatsApp'];
</script>

<template>
    <main class="mx-auto max-w-3xl px-6 py-16">
        <h1 class="text-3xl font-semibold">AI Sales System</h1>
        <p class="mt-2 text-gray-600">Merchant dashboard — M1 scaffold. One shared sales domain, channels as adapters.</p>
        <ul class="mt-8 space-y-2">
            <li v-for="channel in channels" :key="channel" class="rounded border px-4 py-3">{{ channel }}</li>
        </ul>
    </main>
</template>
