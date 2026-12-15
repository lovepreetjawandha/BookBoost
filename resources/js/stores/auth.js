import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import api, { clearStoredToken, getStoredToken, setStoredToken } from '../services/api';

export const useAuthStore = defineStore('auth', () => {
    const user = ref(null);
    const token = ref(getStoredToken());
    const initialized = ref(false);
    const loading = ref(false);

    let hydratePromise = null;

    const isAuthenticated = computed(() => Boolean(token.value && user.value));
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

    function setSession(userData, tokenValue) {
        user.value = userData;
        token.value = tokenValue;
        setStoredToken(tokenValue);
        initialized.value = true;
    }

    function clearSession() {
        user.value = null;
        token.value = null;
        clearStoredToken();
        initialized.value = true;
    }

    async function hydrate(force = false) {
        if (initialized.value && !force) {
            return user.value;
        }

        if (hydratePromise && !force) {
            return hydratePromise;
        }

        const stored = getStoredToken();
        if (!stored) {
            token.value = null;
            user.value = null;
            initialized.value = true;
            return null;
        }

        token.value = stored;
        loading.value = true;

        hydratePromise = api
            .get('/auth/me')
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
            const response = await api.post('/auth/login', credentials);
            const payload = response.data?.data;
            setSession(payload.user, payload.token);
            return payload.user;
        } finally {
            loading.value = false;
        }
    }

    async function register(payload) {
        loading.value = true;

        try {
            const response = await api.post('/auth/register', payload);
            const data = response.data?.data;
            setSession(data.user, data.token);
            return data.user;
        } finally {
            loading.value = false;
        }
    }

    async function logout() {
        loading.value = true;

        try {
            if (token.value) {
                await api.post('/auth/logout');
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
        token,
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
