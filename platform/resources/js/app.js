import { createApp } from 'vue';
import Dashboard from './components/Dashboard.vue';
import AuthForm from './components/AuthForm.vue';
import MerchantInbox from './components/MerchantInbox.vue';

const el = document.getElementById('app');
const page = el.dataset.page;
const props = JSON.parse(el.dataset.props || '{}');
const component = page === 'dashboard' ? Dashboard : page === 'merchant-inbox' ? MerchantInbox : AuthForm;
const mountProps = page === 'dashboard' || page === 'merchant-inbox' ? props : { mode: page, ...props };
createApp(component, mountProps).mount('#app');
