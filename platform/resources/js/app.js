import { createApp } from 'vue';
import Dashboard from './components/Dashboard.vue';
import AuthForm from './components/AuthForm.vue';
import InboxPage from './merchant/inbox/InboxPage.vue';
import OrdersPage from './merchant/orders/OrdersPage.vue';
import MerchantHome from './merchant/MerchantHome.vue';
import ProductsPage from './merchant/products/ProductsPage.vue';

const el = document.getElementById('app');
const page = el.dataset.page;
const props = JSON.parse(el.dataset.props || '{}');
const pages = { dashboard: Dashboard, 'merchant-inbox': InboxPage, 'merchant-home': MerchantHome, 'merchant-products': ProductsPage, 'merchant-orders': OrdersPage };
const mountProps = page in pages ? props : { mode: page, ...props };
createApp(pages[page] ?? AuthForm, mountProps).mount('#app');
