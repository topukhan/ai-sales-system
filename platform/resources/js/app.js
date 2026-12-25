import { createApp } from 'vue';
import Dashboard from './components/Dashboard.vue';
import AuthForm from './components/AuthForm.vue';
const el = document.getElementById('app');
const page = el.dataset.page;
const props = JSON.parse(el.dataset.props || '{}');
createApp(page === 'dashboard' ? Dashboard : AuthForm, page === 'dashboard' ? props : { mode: page, ...props }).mount('#app');
