import { createApp } from 'vue';
import { registerSW } from 'virtual:pwa-register';
import App from './App.vue';
import './index.css';

registerSW({
  onNeedRefresh() {
    console.log('[BWS LIS] Versi baru tersedia.');
  },
  onOfflineReady() {
    console.log('[BWS LIS] Aplikasi siap diakses secara offline.');
  },
});

createApp(App).mount('#app');
