import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import api, { ensureCsrfCookie } from '../services/api';

export const useAuthStore = defineStore('auth', () => {
    const user = ref(null);
    const initialized = ref(false);
    const loading = ref(false);

    let hydratePromise = null;

    const isAuthenticated = computed(() => Boolean(user.value));
    const role = computed(() => user.value?.role ?? null);
    const isAuthor = computed(() => role.value === 'author');
    const isAdmin = computed(() => role.value === 'admin');
    const homeRoute = computed(() => {
        if (isAdmin.value) {
            return { name: 'admin.dashboard' };
        }

        if (isAuthor.value) {
            return { name: 'author.dashboard' };
        }

        return { name: 'home' };
    });

    function setSession(userData) {
        user.value = userData ?? null;
        initialized.value = true;
    }

    function clearSession() {
        user.value = null;
        initialized.value = true;
    }

    async function hydrate(force = false) {
        if (initialized.value && !force) {
            return user.value;
        }

        if (hydratePromise && !force) {
            return hydratePromise;
        }

        loading.value = true;

        hydratePromise = api
            .get('/auth/me', { skipUnauthorizedHandler: true })
            .then((response) => {
                user.value = response.data?.data?.user ?? null;
                initialized.value = true;
                return user.value;
            })
            .catch((error) => {
                const status = error?.response?.status;
                if (status === 401 || status === 403) {
                    clearSession();
                    return null;
                }

                initialized.value = true;
                return user.value;
            })
            .finally(() => {
                loading.value = false;
                hydratePromise = null;
            });

        return hydratePromise;
    }

    async function login(credentials) {
        loading.value = true;

        try {
            await ensureCsrfCookie();
            const response = await api.post('/auth/login', credentials);
            const payload = response.data?.data;
            setSession(payload.user);
            return payload.user;
        } finally {
            loading.value = false;
        }
    }

    async function register(payload) {
        loading.value = true;

        try {
            await ensureCsrfCookie();
            const response = await api.post('/auth/register', payload);
            const data = response.data?.data;
            setSession(data.user);
            return data.user;
        } finally {
            loading.value = false;
        }
    }

    async function logout() {
        loading.value = true;

        try {
            if (user.value) {
                await api.post('/auth/logout', {}, { skipUnauthorizedHandler: true });
            }
        } catch {
            // Revocation failures should still clear local client session state.
        } finally {
            clearSession();
            loading.value = false;
        }
    }

    return {
        user,
        initialized,
        loading,
        isAuthenticated,
        role,
        isAuthor,
        isAdmin,
        homeRoute,
        setSession,
        clearSession,
        hydrate,
        login,
        register,
        logout,
    };
});
