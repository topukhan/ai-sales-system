<script setup lang="ts">
import { ref } from 'vue';
import BusinessForm from './BusinessForm.vue';
import BusinessPicker from './BusinessPicker.vue';
import ShopPicker from './ShopPicker.vue';
import ShopSetupPanel from './ShopSetupPanel.vue';
import TeamPanel from './TeamPanel.vue';
import type { ActiveBusiness, Business, ShopLink } from './types';

const props = defineProps<{ businesses: Business[]; active: ActiveBusiness | null; shops: ShopLink[]; submissionKey: string }>();
const isCreating = ref(props.businesses.length === 0);
const shopId = ref<number | null>(props.shops[0]?.id ?? null);
</script>

<template>
  <main class="mx-auto max-w-3xl space-y-4 px-4 pb-12">
    <BusinessPicker v-if="businesses.length" :businesses="businesses" :active-id="active?.id ?? null" @create="isCreating = true" />
    <BusinessForm v-if="isCreating" :submission-key="submissionKey" />
    <template v-if="active">
      <ShopPicker v-model="shopId" :shops="shops" :can-manage="active.can_manage" />
      <template v-if="active.can_manage">
        <ShopSetupPanel v-if="shopId" :key="shopId" :shop-id="shopId" />
        <TeamPanel :shops="shops" :is-owner="active.role === 'owner'" />
      </template>
    </template>
  </main>
</template>
