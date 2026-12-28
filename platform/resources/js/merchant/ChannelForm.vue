<script setup lang="ts">
import { computed, reactive, watch } from 'vue';
import { send } from './api';
import FormField from './FormField.vue';
import FormFooter from './FormFooter.vue';
import SecretField from './SecretField.vue';
import type { Channel } from './types';
import { useForm } from './useForm';

/** Without a channel this form adds one. */
const props = defineProps<{ url: string; channel?: Channel }>();
const emit = defineEmits<{ saved: [] }>();
const blank = { type: 'messenger', name: '', external_identifier: '', is_active: true, access_token: '', remove_access_token: false };
const input = reactive({ ...blank });
const { busy, errors, problem, notice, submit } = useForm();
const kinds: Record<string, string> = { messenger: 'Messenger', whatsapp: 'WhatsApp', website: 'Website' };
const idLabel = computed(() => (input.type === 'whatsapp' ? 'Phone number ID' : input.type === 'messenger' ? 'Page ID' : 'ID'));

watch(() => JSON.stringify(props.channel), () => {
  const channel = props.channel;
  if (channel) Object.assign(input, { type: channel.type, name: channel.name, external_identifier: channel.external_identifier, is_active: channel.status === 'active' });
}, { immediate: true });

const save = () => submit(async () => {
  const { type, name, external_identifier, access_token } = input;
  if (props.channel) {
    // Before the page is confirmed there is nothing to switch. The server switches it on when it connects.
    const status = props.channel.connection === 'unconfirmed' ? {} : { status: input.is_active ? 'active' : 'inactive' };
    await send('PATCH', `${props.url}/${props.channel.id}`, { name, external_identifier, ...status, access_token, remove_access_token: input.remove_access_token });
    Object.assign(input, { access_token: '', remove_access_token: false });
  } else {
    await send('POST', props.url, { type, name, external_identifier, access_token });
    Object.assign(input, blank);
  }
  emit('saved');
  return 'Saved.';
});
</script>

<template>
  <form class="space-y-4 border-t border-slate-200 pt-4" novalidate @submit.prevent="save">
    <h3 class="font-semibold">{{ channel ? `${kinds[channel.type]}: ${channel.name}` : 'Add a channel' }}<span v-if="channel"> ({{ channel.connection_label }})</span></h3>
    <p v-if="channel?.problem" class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm">{{ channel.problem }}</p>
    <FormField v-if="!channel" label="Type" :error="errors.type" v-slot="{ field }">
      <select v-bind="field" v-model="input.type" class="input min-h-11 text-base">
        <option value="messenger">Messenger</option>
        <option value="whatsapp">WhatsApp</option>
      </select>
    </FormField>
    <FormField label="Name for your team" :error="errors.name" v-slot="{ field }">
      <input v-bind="field" v-model="input.name" autocomplete="off" class="input min-h-11 text-base">
    </FormField>
    <FormField :label="idLabel" hint="Digits only, as shown in your Meta account." :error="errors.external_identifier" v-slot="{ field }">
      <input v-bind="field" v-model="input.external_identifier" inputmode="numeric" autocomplete="off" class="input min-h-11 text-base">
    </FormField>
    <SecretField v-model:value="input.access_token" v-model:remove="input.remove_access_token" label="Access token" :stored="channel?.access_token ?? { is_set: false, last_four: null }" :error="errors.access_token" />
    <label v-if="channel && channel.connection !== 'unconfirmed'" class="flex min-h-11 items-center gap-2 text-sm">
      <input v-model="input.is_active" type="checkbox" class="h-5 w-5"> Use this channel
    </label>
    <FormFooter :busy="busy" :problem="problem" :notice="notice" :label="channel ? 'Save channel' : 'Add channel'" />
  </form>
</template>
