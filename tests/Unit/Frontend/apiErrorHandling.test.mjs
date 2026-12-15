import assert from 'node:assert/strict';
import test from 'node:test';
import axios from 'axios';
import api, { extractApiError } from '../../../resources/js/services/api.js';

const EXPECTED_CSRF_MESSAGE =
    'Your security session expired or browser cookies are blocked. Please enable cookies, refresh the page, and try again.';

test('extractApiError returns friendly guidance for HTTP 419 responses', () => {
    const error = {
        response: {
            status: 419,
            data: {
                success: false,
                error: 'CSRF token mismatch.',
            },
        },
    };

    assert.equal(extractApiError(error), EXPECTED_CSRF_MESSAGE);
});

test('api interceptor refreshes CSRF cookie once on 419 and shows friendly message if retry still returns 419', async () => {
    const originalAxiosAdapter = axios.defaults.adapter;
    const originalApiAdapter = api.defaults.adapter;

    let csrfRequests = 0;
    let apiAttempts = 0;

    axios.defaults.adapter = async (config) => {
        if (config.url === '/sanctum/csrf-cookie') {
            csrfRequests += 1;
            return {
                data: null,
                status: 204,
                statusText: 'No Content',
                headers: {},
                config,
            };
        }

        throw new Error(`Unexpected axios adapter URL: ${config.url}`);
    };

    api.defaults.adapter = async (config) => {
        apiAttempts += 1;
        const err = new axios.AxiosError('Request failed with status code 419', 'ERR_BAD_REQUEST', config, null, {
            status: 419,
            statusText: 'Page Expired',
            headers: {},
            config,
            data: {
                success: false,
                error: 'CSRF token mismatch.',
            },
        });
        throw err;
    };

    try {
        await assert.rejects(
            () => api.post('/auth/login', { email: 'a@b.com', password: 'secret' }),
            (err) => {
                assert.equal(err?.response?.status, 419);
                assert.equal(err?.normalizedMessage, EXPECTED_CSRF_MESSAGE);
                assert.equal(extractApiError(err), EXPECTED_CSRF_MESSAGE);
                return true;
            },
        );

        assert.equal(csrfRequests, 1);
        assert.equal(apiAttempts, 2);
    } finally {
        axios.defaults.adapter = originalAxiosAdapter;
        api.defaults.adapter = originalApiAdapter;
    }
});

test('api interceptor formats Retry-After into human-readable 429 message', async () => {
    const originalApiAdapter = api.defaults.adapter;

    api.defaults.adapter = async (config) => {
        throw new axios.AxiosError('Request failed with status code 429', 'ERR_BAD_REQUEST', config, null, {
            status: 429,
            statusText: 'Too Many Requests',
            headers: {
                'retry-after': '42',
            },
            config,
            data: {
                success: false,
                error: 'Too Many Attempts.',
            },
        });
    };

    try {
        await assert.rejects(
            () => api.post('/auth/login', { email: 'a@b.com', password: 'secret' }),
            (err) => {
                assert.equal(
                    extractApiError(err),
                    'Too many requests. Please wait 42 seconds and try again.',
                );
                return true;
            },
        );
    } finally {
        api.defaults.adapter = originalApiAdapter;
    }
});
