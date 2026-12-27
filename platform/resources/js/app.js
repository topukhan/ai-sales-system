import { createApp } from 'vue';
import Dashboard from './components/Dashboard.vue';
import AuthForm from './components/AuthForm.vue';
import M2Inbox from './components/M2Inbox.vue';

const el = document.getElementById('app');
const page = el.dataset.page;
const props = JSON.parse(el.dataset.props || '{}');
const component = page === 'dashboard' ? Dashboard : page === 'm2-inbox' ? M2Inbox : AuthForm;
const mountProps = page === 'dashboard' || page === 'm2-inbox' ? props : { mode: page, ...props };
createApp(component, mountProps).mount('#app');
