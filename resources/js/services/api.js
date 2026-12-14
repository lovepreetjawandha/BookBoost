import axios from 'axios';

export const AUTH_TOKEN_KEY = 'bookboost_token';

let unauthorizedHandler = null;
let rateLimitHandler = null;

/**
 * Register a callback invoked when the API returns 401 Unauthorized for an authenticated session.
 */
export function registerUnauthorizedHandler(handler) {
    unauthorizedHandler = handler;
}

/**
 * Register a callback invoked when the API returns 429 Too Many Requests.
 */
export function registerRateLimitHandler(handler) {
    rateLimitHandler = handler;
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

/**
 * Parse the Retry-After response header into a whole number of seconds when available.
 */
function parseRetryAfterSeconds(headers) {
    const rawHeader = headers?.['retry-after'] ?? headers?.['Retry-After'];
    if (rawHeader === undefined || rawHeader === null || rawHeader === '') {
        return null;
    }

    const numeric = Number(rawHeader);
    if (Number.isFinite(numeric) && numeric > 0) {
        return Math.ceil(numeric);
    }

    const retryTimestamp = Date.parse(String(rawHeader));
    if (!Number.isNaN(retryTimestamp)) {
        const deltaSeconds = Math.ceil((retryTimestamp - Date.now()) / 1000);
        return deltaSeconds > 0 ? deltaSeconds : null;
    }

    return null;
}

/**
 * Normalize Laravel validation errors into a flat field -> first message map.
 */
function normalizeValidationErrors(rawErrors) {
    if (!rawErrors || typeof rawErrors !== 'object') {
        return {};
    }

    const normalized = {};

    for (const [field, value] of Object.entries(rawErrors)) {
        if (Array.isArray(value) && value.length > 0) {
            normalized[field] = String(value[0]);
        } else if (typeof value === 'string' && value.length > 0) {
            normalized[field] = value;
        }
    }

    return normalized;
}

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
        } else if (status === 422) {
            error.validationErrors = normalizeValidationErrors(error?.response?.data?.errors);
            error.normalizedMessage = extractApiError(
                error,
                'Please check the highlighted fields.',
            );
        } else if (status === 429) {
            const retrySeconds = parseRetryAfterSeconds(error?.response?.headers);
            const rateLimitMessage = retrySeconds
                ? `Too many requests. Please wait ${retrySeconds} ${retrySeconds === 1 ? 'second' : 'seconds'} and try again.`
                : 'Too many requests. Please slow down and try again shortly.';

            error.normalizedMessage = rateLimitMessage;

            if (typeof rateLimitHandler === 'function') {
                rateLimitHandler(rateLimitMessage, error);
            }
        }

        return Promise.reject(error);
    },
);

/**
 * Extract a human-readable error message from a standardized BookBoost API error response.
 */
export function extractApiError(error, fallback = 'Something went wrong. Please try again.') {
    if (error?.normalizedMessage && typeof error.normalizedMessage === 'string') {
        return error.normalizedMessage;
    }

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
