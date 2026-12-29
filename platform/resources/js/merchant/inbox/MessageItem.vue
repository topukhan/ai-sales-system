<script setup lang="ts">
import { attachmentLabel, isTrouble, roleLabel, timeLabel } from './labels';
import type { Message } from './types';

defineProps<{ message: Message; busy: boolean }>();
defineEmits<{ mark: [messageId: number] }>();
</script>

<template>
  <article class="rounded border p-2 text-sm" :class="isTrouble(message) ? 'border-red-300 bg-red-50' : 'bg-white'">
    <div class="flex flex-wrap justify-between gap-x-2 text-xs text-slate-600">
      <span><span class="font-medium">{{ roleLabel(message.role) }}</span> · {{ timeLabel(message.created_at) }}</span>
      <span v-if="message.delivery" :class="{ 'font-medium text-red-800': isTrouble(message) }">{{ message.delivery.label }}</span>
    </div>
    <!-- The type only. The address comes from outside, so the server does not send it and nothing is loaded. -->
    <p v-for="(attachment, index) in message.attachments" :key="index" class="mt-1 text-slate-700">
      <span class="rounded bg-slate-100 px-1.5 py-0.5 text-xs font-medium">{{ attachmentLabel(attachment.type) }}</span>
      <span class="ml-1 text-xs">Open the channel's own inbox to see it.</span>
    </p>
    <p v-if="message.body" class="mt-1 whitespace-pre-wrap break-words">{{ message.body }}</p>
    <template v-if="message.role === 'customer'">
      <p v-if="message.claim && message.claim.status !== 'removed'" class="mt-1 text-xs font-medium text-amber-800">Payment claim{{ message.claim.order_id ? ` for order #${message.claim.order_id}` : '' }}</p>
      <button v-else-if="!message.claim" type="button" class="mt-1 min-h-11 text-xs underline disabled:opacity-50" :disabled="busy" @click="$emit('mark', message.id)">Mark as payment</button>
    </template>
  </article>
</template>
