<script setup lang="ts">
import { onMounted, ref } from 'vue';
import AiKeyForm from './AiKeyForm.vue';
import { RequestError, send } from './api';
import ChannelForm from './ChannelForm.vue';
import DeliveryAreaForm from './DeliveryAreaForm.vue';
import PaymentForm from './PaymentForm.vue';
import PolicyForm from './PolicyForm.vue';
import SetupStatusList from './SetupStatusList.vue';
import ShopDetailsForm from './ShopDetailsForm.vue';
import type { ShopSetup } from './types';

const props = defineProps<{ shopId: number }>();
const url = `/merchant/shops/${props.shopId}`;
const setup = ref<ShopSetup | null>(null);
const problem = ref('');

/** After each change everything is read again, so the page shows what is stored and the current status. */
async function load(): Promise<void> {
  try {
    setup.value = await send<ShopSetup>('GET', `${url}/setup`);
    problem.value = '';
  } catch (error) {
    problem.value = error instanceof RequestError ? error.message : 'The setup could not be loaded.';
  }
}

onMounted(load);
</script>

<template>
  <div class="space-y-4">
    <p v-if="problem" role="alert" class="alert-error">{{ problem }}</p>
    <p v-if="!setup && !problem" role="status">Loading…</p>
    <template v-if="setup">
      <p v-for="text in setup.server_problems" :key="text" role="alert" class="alert-error">{{ text }}</p>
      <SetupStatusList :rows="setup.status" />
      <ShopDetailsForm :url="url" :shop="setup.shop" @saved="load" />
      <section class="card space-y-4" aria-labelledby="channels-title">
        <h2 id="channels-title" class="section-title">Channels</h2>
        <ChannelForm v-for="channel in setup.channels" :key="channel.id" :url="`${url}/channels`" :channel="channel" @saved="load" />
        <ChannelForm :url="`${url}/channels`" @saved="load" />
      </section>
      <PolicyForm :url="`${url}/policy`" :policy="setup.policy" @saved="load" />
      <section class="card space-y-4" aria-labelledby="areas-title">
        <h2 id="areas-title" class="section-title">Delivery areas</h2>
        <DeliveryAreaForm v-for="zone in setup.delivery_zones" :key="zone.id" :url="`${url}/delivery-zones`" :currency="setup.shop.currency" :zone="zone" @saved="load" />
        <DeliveryAreaForm :url="`${url}/delivery-zones`" :currency="setup.shop.currency" @saved="load" />
      </section>
      <PaymentForm :url="`${url}/policy`" :policy="setup.policy" :currency="setup.shop.currency" @saved="load" />
      <AiKeyForm :url="`${url}/secrets`" :stored="setup.ai_key" :providers="setup.ai_providers" :failure="setup.ai_failure" @saved="load" />
    </template>
  </div>
</template>
