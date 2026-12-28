import { createApp } from 'vue';
import Dashboard from './components/Dashboard.vue';
import AuthForm from './components/AuthForm.vue';
import MerchantInbox from './components/MerchantInbox.vue';
import MerchantHome from './merchant/MerchantHome.vue';

const el = document.getElementById('app');
const page = el.dataset.page;
const props = JSON.parse(el.dataset.props || '{}');
const pages = { dashboard: Dashboard, 'merchant-inbox': MerchantInbox, 'merchant-home': MerchantHome };
const mountProps = page in pages ? props : { mode: page, ...props };
createApp(pages[page] ?? AuthForm, mountProps).mount('#app');
