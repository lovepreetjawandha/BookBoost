import axios from 'axios';

export const AUTH_TOKEN_KEY = 'bookboost_token';

let unauthorizedHandler = null;

/**
 * Register a callback invoked when the API returns 401 Unauthorized for an authenticated session.
 */
export function registerUnauthorizedHandler(handler) {
    unauthorizedHandler = handler;
}

export function getStoredToken() {
    try {
        return localStorage.getItem(AUTH_TOKEN_KEY);
    } catch {
        return null;
    }
}

export function setStoredToken(token) {
    try {
        if (token) {
            localStorage.setItem(AUTH_TOKEN_KEY, token);
        } else {
            localStorage.removeItem(AUTH_TOKEN_KEY);
        }
    } catch {
        // Ignore storage write errors in restricted browser contexts.
    }
}

export function clearStoredToken() {
    setStoredToken(null);
}

const api = axios.create({
    baseURL: '/api',
    headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    },
});

api.interceptors.request.use((config) => {
    const token = getStoredToken();

    if (token) {
        config.headers.Authorization = `Bearer ${token}`;
    }

    // Allow browser to compute multipart boundary when sending FormData.
    if (config.data instanceof FormData && config.headers['Content-Type']) {
        delete config.headers['Content-Type'];
    }

    return config;
});

api.interceptors.response.use(
    (response) => response,
    (error) => {
        const status = error?.response?.status;
        const requestUrl = error?.config?.url || '';
        const isAuthCredentialCall =
            requestUrl.includes('/auth/login') || requestUrl.includes('/auth/register');

        if (status === 401 && !isAuthCredentialCall) {
            clearStoredToken();

            if (typeof unauthorizedHandler === 'function') {
                unauthorizedHandler(error);
            }
        }

        return Promise.reject(error);
    },
);

/**
 * Extract a human-readable error message from a standardized BookBoost API error response.
 */
export function extractApiError(error, fallback = 'Something went wrong. Please try again.') {
    const data = error?.response?.data;

    if (data?.error && typeof data.error === 'string') {
        return data.error;
    }

    if (data?.message && typeof data.message === 'string') {
        return data.message;
    }

    if (error?.message && !error?.response) {
        return 'Network error. Please check your connection and try again.';
    }

    return fallback;
}

export default api;
