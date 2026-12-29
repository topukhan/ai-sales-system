<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { send } from './api';
import FormField from './FormField.vue';
import FormFooter from './FormFooter.vue';
import type { Invitation, Member, NewInvitation, Role, ShopLink } from './types';
import { useForm } from './useForm';

const props = defineProps<{ shops: ShopLink[]; isOwner: boolean }>();
const members = ref<Member[]>([]);
const invitations = ref<Invitation[]>([]);
const newLink = ref('');
const input = reactive<{ email: string; role: Role; shop: string }>({ email: '', role: 'staff', shop: '' });
const { busy, errors, problem, notice, submit } = useForm();

async function load(): Promise<void> {
  const [team, sent] = await Promise.all([
    send<{ data: Member[] }>('GET', '/merchant/memberships'),
    send<{ data: Invitation[] }>('GET', '/merchant/invitations'),
  ]);
  members.value = team.data;
  invitations.value = sent.data.filter((invitation) => invitation.status !== 'accepted');
}

function access(member: Member): string {
  if (member.scope_type === 'tenant') return 'all shops';
  return member.shop_scopes.map((scope) => props.shops.find((shop) => shop.id === scope.shop_id)?.name ?? '').filter(Boolean).join(', ') || 'no shop';
}

const invite = () => submit(async () => {
  const oneShop = input.role === 'staff' && input.shop !== '';
  const created = await send<NewInvitation>('POST', '/merchant/invitations', {
    email: input.email, role: input.role, scope_type: oneShop ? 'shop' : 'tenant', shop_ids: oneShop ? [Number(input.shop)] : [],
  });
  newLink.value = created.link;
  input.email = '';
  await load();
  return created.email_sent ? 'Invitation sent.' : 'No email was sent. Pass the link on yourself.';
});

const change = (question: string, url: string, done: string) => submit(async () => {
  if (!confirm(question)) return '';
  await send('DELETE', url);
  await load();
  return done;
});

onMounted(() => submit(async () => {
  await load();
  return '';
}));
</script>

<template>
  <section class="card space-y-4" aria-labelledby="team-title">
    <h2 id="team-title" class="section-title">Team</h2>
    <ul class="divide-y divide-slate-200">
      <li v-for="member in members" :key="member.id" class="flex flex-wrap items-center justify-between gap-2 py-2">
        <div class="min-w-0">
          <p class="font-medium break-words">{{ member.user.name }}</p>
          <p class="text-sm break-all text-slate-600">{{ member.user.email }}</p>
          <p class="text-sm text-slate-600">{{ member.role }}, {{ access(member) }}</p>
        </div>
        <button type="button" class="btn-danger min-h-11" :disabled="busy" :aria-label="`Remove ${member.user.name}`" @click="change(`Remove ${member.user.name} from this business?`, `/merchant/memberships/${member.id}`, 'Removed.')">Remove</button>
      </li>
      <li v-for="invitation in invitations" :key="`invitation-${invitation.id}`" class="flex flex-wrap items-center justify-between gap-2 py-2">
        <div class="min-w-0">
          <p class="font-medium break-all">{{ invitation.email }}</p>
          <p class="text-sm text-slate-600">{{ invitation.role }}, invitation {{ invitation.status }}</p>
        </div>
        <button v-if="invitation.status === 'pending'" type="button" class="btn-danger min-h-11" :disabled="busy" :aria-label="`Withdraw the invitation to ${invitation.email}`" @click="change(`Withdraw the invitation to ${invitation.email}?`, `/merchant/invitations/${invitation.id}`, 'Withdrawn.')">Withdraw</button>
      </li>
    </ul>

    <form class="space-y-4 border-t border-slate-200 pt-4" novalidate @submit.prevent="invite">
      <h3 class="font-semibold">Invite a person</h3>
      <FormField label="Email" :error="errors.email" v-slot="{ field }">
        <input v-bind="field" v-model="input.email" type="email" autocomplete="off" class="input min-h-11 text-base">
      </FormField>
      <FormField label="Role" hint="Staff work with chats and orders. Admins also change the setup and the team." :error="errors.role" v-slot="{ field }">
        <select v-bind="field" v-model="input.role" class="input min-h-11 text-base">
          <option value="staff">Staff</option>
          <option value="admin">Admin</option>
          <option v-if="isOwner" value="owner">Owner</option>
        </select>
      </FormField>
      <FormField v-if="input.role === 'staff'" label="Works in" :error="errors.shop_ids" v-slot="{ field }">
        <select v-bind="field" v-model="input.shop" class="input min-h-11 text-base">
          <option value="">All shops</option>
          <option v-for="shop in shops" :key="shop.id" :value="String(shop.id)">{{ shop.name }}</option>
        </select>
      </FormField>
      <FormFooter :busy="busy" :problem="problem" :notice="notice" label="Create invitation" />
      <FormField v-if="newLink" label="Invitation link" hint="Shown only once. It works for the invited email address." v-slot="{ field }">
        <input v-bind="field" :value="newLink" readonly class="input min-h-11 text-base" @focus="($event.target as HTMLInputElement).select()">
      </FormField>
    </form>
  </section>
</template>
