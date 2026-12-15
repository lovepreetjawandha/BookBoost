import axios from 'axios';

const CSRF_FAILURE_MESSAGE =
    'Your security session expired or browser cookies are blocked. Please enable cookies, refresh the page, and try again.';

let unauthorizedHandler = null;
let rateLimitHandler = null;
let csrfCookiePromise = null;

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

/**
 * Fetch and store the Sanctum XSRF-TOKEN cookie before stateful SPA mutations.
 */
export function ensureCsrfCookie() {
    if (!csrfCookiePromise) {
        csrfCookiePromise = axios
            .get('/sanctum/csrf-cookie', {
                withCredentials: true,
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            })
            .finally(() => {
                csrfCookiePromise = null;
            });
    }

    return csrfCookiePromise;
}

const api = axios.create({
    baseURL: '/api',
    withCredentials: true,
    withXSRFToken: true,
    headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    },
});

api.interceptors.request.use((config) => {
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
    async (error) => {
        const status = error?.response?.status;
        const requestUrl = error?.config?.url || '';
        const isAuthCredentialCall =
            requestUrl.includes('/auth/login') || requestUrl.includes('/auth/register');

        if (status === 419 && error?.config && !error.config._csrfRetried) {
            error.config._csrfRetried = true;

            if (typeof error.config.headers?.delete === 'function') {
                error.config.headers.delete('X-XSRF-TOKEN');
            } else if (error.config.headers) {
                delete error.config.headers['X-XSRF-TOKEN'];
            }

            try {
                await ensureCsrfCookie();
            } catch (csrfError) {
                if (csrfError?.response?.status === 429) {
                    return Promise.reject(csrfError);
                }

                error.normalizedMessage = CSRF_FAILURE_MESSAGE;
                return Promise.reject(error);
            }

            return api(error.config);
        }

        if (status === 419) {
            error.normalizedMessage = CSRF_FAILURE_MESSAGE;
        } else if (status === 401 && !isAuthCredentialCall && !error?.config?.skipUnauthorizedHandler) {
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

    if (error?.response?.status === 419) {
        return CSRF_FAILURE_MESSAGE;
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
