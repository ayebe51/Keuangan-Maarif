import { createApp } from 'vue';
import { createPinia } from 'pinia';
import { VueQueryPlugin } from '@tanstack/vue-query';
import { MotionPlugin } from '@vueuse/motion';
import App from '@/App.vue';
import { createAppRouter } from '@/router';
import { applyVisualPreferences } from '@/composables/useTheme';
import { registerUnauthorizedHandler } from '@/services/api';
import { useAuthStore } from '@/stores/authStore';
import { useTenantStore } from '@/stores/tenantStore';
import '@/assets/css/main.css';

applyVisualPreferences();

const app = createApp(App);
const pinia = createPinia();
const router = createAppRouter();

app.use(pinia);
app.use(router);
app.use(VueQueryPlugin);
app.use(MotionPlugin);

registerUnauthorizedHandler(() => {
  const auth = useAuthStore(pinia);
  const tenant = useTenantStore(pinia);
  auth.clearSession();
  tenant.reset();
  if (router.currentRoute.value.path !== '/login') {
    router.replace('/login');
  }
});

app.mount('#app');

if (typeof window !== 'undefined' && 'serviceWorker' in navigator && import.meta.env.PROD) {
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('/sw.js').catch(() => {
      /* Service worker registration is best-effort for offline shell */
    });
  });
}
