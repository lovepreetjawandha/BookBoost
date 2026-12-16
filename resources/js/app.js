import { createApp } from 'vue';
import { createPinia } from 'pinia';
import App from './App.vue';
import router from './router';
import { registerRateLimitHandler, registerUnauthorizedHandler } from './services/api';
import { useAuthStore } from './stores/auth';
import { useThemeStore } from './stores/theme';
import { useToastStore } from './stores/toast';
import '../css/app.css';

const app = createApp(App);
const pinia = createPinia();

app.use(pinia);
useThemeStore(pinia).initTheme();
app.use(router);

registerUnauthorizedHandler(() => {
    const authStore = useAuthStore(pinia);
    const toastStore = useToastStore(pinia);
    const hadSession = authStore.isAuthenticated;

    authStore.clearSession();

    const currentRoute = router.currentRoute.value;
    if (currentRoute?.meta?.requiresAuth) {
        if (hadSession) {
            toastStore.warning('Your session has expired. Please log in again.', 'Session expired');
        }
        router.push({
            name: 'login',
            query: { redirect: currentRoute.fullPath },
        });
    }
});

registerRateLimitHandler((message) => {
    const toastStore = useToastStore(pinia);
    toastStore.error(message, 'Too many requests');
});

app.mount('#app');
