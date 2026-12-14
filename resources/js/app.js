import axios from 'axios';
import { createApp } from 'vue';

window.axios = axios;
window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

const mountEl = document.getElementById('app');

if (mountEl) {
    createApp({}).mount(mountEl);
}
