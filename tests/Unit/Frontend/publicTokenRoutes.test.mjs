import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { createPinia, setActivePinia } from 'pinia';
import api from '../../../resources/js/services/api.js';
import { useAdminStore } from '../../../resources/js/stores/admin.js';
import { useBooksStore } from '../../../resources/js/stores/books.js';
import { usePromotionsStore } from '../../../resources/js/stores/promotions.js';
import {
    authorBookEditRoute,
    authorPromoteRoute,
    bookDetailRoute,
} from '../../../resources/js/utils/bookRoutes.js';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const ROOT_DIR = path.resolve(__dirname, '..', '..', '..');

const SAMPLE_BOOK_TOKEN = 'AbCdEf1234567890GhIjKlMn';
const SAMPLE_BOOK_TOKEN_2 = 'ZyXwVu0987654321TsRqPoNm';
const SAMPLE_ORDER_TOKEN = 'OrDeRtOkEn1234567890AbCd';
const SAMPLE_INQUIRY_TOKEN = 'InQuIrYtOkEn1234567890Xy';

async function readFrontendFile(relativePath) {
    return fs.readFile(path.join(ROOT_DIR, relativePath), 'utf8');
}

function makeJsonResponse(config, data, status = 200) {
    return {
        data: { success: true, data, meta: null, error: null },
        status,
        statusText: status === 201 ? 'Created' : 'OK',
        headers: {},
        config,
    };
}

test('bookDetailRoute emits publicToken params and rejects missing or non-string tokens', () => {
    assert.deepEqual(
        bookDetailRoute({ id: 42, public_token: SAMPLE_BOOK_TOKEN }),
        { name: 'books.show', params: { publicToken: SAMPLE_BOOK_TOKEN } },
    );

    assert.deepEqual(
        bookDetailRoute({ id: 42, public_token: `  ${SAMPLE_BOOK_TOKEN}  ` }),
        { name: 'books.show', params: { publicToken: SAMPLE_BOOK_TOKEN } },
    );

    assert.equal(bookDetailRoute({ id: 42 }), null);
    assert.equal(bookDetailRoute({ id: 42, public_token: '' }), null);
    assert.equal(bookDetailRoute({ id: 42, public_token: '   ' }), null);
    assert.equal(bookDetailRoute({ id: 42, public_token: 42 }), null);
    assert.equal(bookDetailRoute(null), null);
    assert.equal(bookDetailRoute(undefined), null);
});

test('authorBookEditRoute emits publicToken params and rejects missing or non-string tokens', () => {
    assert.deepEqual(
        authorBookEditRoute({ id: 42, public_token: SAMPLE_BOOK_TOKEN }),
        { name: 'author.books.edit', params: { publicToken: SAMPLE_BOOK_TOKEN } },
    );

    assert.equal(authorBookEditRoute({ id: 42 }), null);
    assert.equal(authorBookEditRoute({ id: 42, public_token: '' }), null);
    assert.equal(authorBookEditRoute({ id: 42, public_token: 42 }), null);
    assert.equal(authorBookEditRoute(null), null);
});

test('authorPromoteRoute emits book query param and falls back cleanly without numeric id', () => {
    const routeWithToken = authorPromoteRoute({ id: 42, public_token: SAMPLE_BOOK_TOKEN });
    assert.deepEqual(routeWithToken, {
        name: 'author.promote',
        query: { book: SAMPLE_BOOK_TOKEN },
    });
    assert.equal(routeWithToken.query.book_id, undefined);

    assert.deepEqual(authorPromoteRoute({ id: 42 }), { name: 'author.promote' });
    assert.deepEqual(authorPromoteRoute({ id: 42, public_token: '' }), { name: 'author.promote' });
    assert.deepEqual(authorPromoteRoute({ id: 42, public_token: 42 }), { name: 'author.promote' });
    assert.deepEqual(authorPromoteRoute(null), { name: 'author.promote' });
});

test('useBooksStore uses public_token URLs and state matching for fetch, update, and delete', async () => {
    setActivePinia(createPinia());
    const booksStore = useBooksStore();
    const originalAdapter = api.defaults.adapter;
    const calls = [];

    const existingBook = { id: 9, public_token: SAMPLE_BOOK_TOKEN, title: 'First Draft' };
    const secondBook = { id: 10, public_token: SAMPLE_BOOK_TOKEN_2, title: 'Second Book' };
    booksStore.authorBooks = [existingBook, secondBook];
    booksStore.currentBook = existingBook;

    api.defaults.adapter = async (config) => {
        calls.push({
            method: (config.method || 'get').toUpperCase(),
            url: config.url,
            data: config.data,
        });

        if (config.url === `/public/books/${SAMPLE_BOOK_TOKEN}`) {
            return makeJsonResponse(config, {
                public_token: SAMPLE_BOOK_TOKEN,
                title: 'Public Book',
            });
        }

        if (config.url === `/author/books/${SAMPLE_BOOK_TOKEN}`) {
            if ((config.method || 'get').toUpperCase() === 'DELETE') {
                return makeJsonResponse(config, null);
            }

            return makeJsonResponse(config, {
                public_token: SAMPLE_BOOK_TOKEN,
                title: 'Updated Title',
            });
        }

        throw new Error(`Unexpected URL: ${config.method} ${config.url}`);
    };

    try {
        const publicBook = await booksStore.fetchPublicBook(SAMPLE_BOOK_TOKEN);
        assert.equal(publicBook.public_token, SAMPLE_BOOK_TOKEN);

        const authorBook = await booksStore.fetchAuthorBook(SAMPLE_BOOK_TOKEN);
        assert.equal(authorBook.public_token, SAMPLE_BOOK_TOKEN);

        const updatedJson = await booksStore.updateAuthorBook(SAMPLE_BOOK_TOKEN, {
            title: 'Updated Title',
        });
        assert.equal(updatedJson.title, 'Updated Title');
        assert.equal(booksStore.authorBooks[0].title, 'Updated Title');
        assert.equal(booksStore.authorBooks[1].title, 'Second Book');
        assert.equal(booksStore.currentBook.title, 'Updated Title');

        const formData = new FormData();
        formData.append('title', 'Updated Title');
        booksStore.currentBook = secondBook;
        await booksStore.updateAuthorBook(SAMPLE_BOOK_TOKEN, formData);
        assert.equal(formData.get('_method'), 'PUT');
        assert.equal(booksStore.currentBook.public_token, SAMPLE_BOOK_TOKEN_2);

        await booksStore.deleteAuthorBook(SAMPLE_BOOK_TOKEN);
        assert.deepEqual(
            booksStore.authorBooks.map((book) => book.public_token),
            [SAMPLE_BOOK_TOKEN_2],
        );
        assert.equal(booksStore.currentBook.public_token, SAMPLE_BOOK_TOKEN_2);

        booksStore.currentBook = { public_token: SAMPLE_BOOK_TOKEN, title: 'To Delete' };
        booksStore.authorBooks = [booksStore.currentBook, secondBook];
        await booksStore.deleteAuthorBook(SAMPLE_BOOK_TOKEN);
        assert.equal(booksStore.currentBook, null);
        assert.deepEqual(
            booksStore.authorBooks.map((book) => book.public_token),
            [SAMPLE_BOOK_TOKEN_2],
        );

        assert.deepEqual(
            calls.map((c) => `${c.method} ${c.url}`),
            [
                `GET /public/books/${SAMPLE_BOOK_TOKEN}`,
                `GET /author/books/${SAMPLE_BOOK_TOKEN}`,
                `PUT /author/books/${SAMPLE_BOOK_TOKEN}`,
                `POST /author/books/${SAMPLE_BOOK_TOKEN}`,
                `DELETE /author/books/${SAMPLE_BOOK_TOKEN}`,
                `DELETE /author/books/${SAMPLE_BOOK_TOKEN}`,
            ],
        );
    } finally {
        api.defaults.adapter = originalAdapter;
    }
});

test('usePromotionsStore sends book_token on checkout and uses order public_token on confirm', async () => {
    setActivePinia(createPinia());
    const promotionsStore = usePromotionsStore();
    const originalAdapter = api.defaults.adapter;
    const calls = [];

    promotionsStore.orders = [
        { public_token: SAMPLE_ORDER_TOKEN, status: 'pending' },
        { public_token: 'OtHeRoRdErToKeN123456789', status: 'paid' },
    ];

    api.defaults.adapter = async (config) => {
        const parsedData =
            typeof config.data === 'string' ? JSON.parse(config.data) : config.data;
        calls.push({
            method: (config.method || 'get').toUpperCase(),
            url: config.url,
            data: parsedData,
        });

        if (config.url === '/author/checkout') {
            return makeJsonResponse(
                config,
                {
                    order: { public_token: SAMPLE_ORDER_TOKEN, status: 'pending' },
                    client_secret: 'pi_test_secret',
                    publishable_key: 'pk_test_123',
                },
                201,
            );
        }

        if (config.url === `/author/orders/${SAMPLE_ORDER_TOKEN}/confirm`) {
            return makeJsonResponse(config, {
                public_token: SAMPLE_ORDER_TOKEN,
                status: 'paid',
            });
        }

        throw new Error(`Unexpected URL: ${config.method} ${config.url}`);
    };

    try {
        const session = await promotionsStore.createCheckout({
            book_token: SAMPLE_BOOK_TOKEN,
            plan_id: 2,
            promotion_date: '2026-12-20',
        });
        assert.equal(session.order.public_token, SAMPLE_ORDER_TOKEN);

        const confirmed = await promotionsStore.confirmOrder(SAMPLE_ORDER_TOKEN);
        assert.equal(confirmed.status, 'paid');
        assert.equal(promotionsStore.orders[0].status, 'paid');
        assert.equal(promotionsStore.orders[1].public_token, 'OtHeRoRdErToKeN123456789');

        assert.deepEqual(calls[0], {
            method: 'POST',
            url: '/author/checkout',
            data: {
                book_token: SAMPLE_BOOK_TOKEN,
                plan_id: 2,
                promotion_date: '2026-12-20',
            },
        });
        assert.equal('book_id' in calls[0].data, false);
        assert.equal(calls[1].method, 'POST');
        assert.equal(calls[1].url, `/author/orders/${SAMPLE_ORDER_TOKEN}/confirm`);
    } finally {
        api.defaults.adapter = originalAdapter;
    }
});

test('useAdminStore replies via inquiry public_token and updates state by public_token', async () => {
    setActivePinia(createPinia());
    const adminStore = useAdminStore();
    const originalAdapter = api.defaults.adapter;
    const calls = [];

    adminStore.inquiries = [
        { public_token: SAMPLE_INQUIRY_TOKEN, status: 'pending', reply_message: null },
        { public_token: 'OtHeRiNqUiRyToKeN1234567', status: 'pending', reply_message: null },
    ];

    api.defaults.adapter = async (config) => {
        const parsedData =
            typeof config.data === 'string' ? JSON.parse(config.data) : config.data;
        calls.push({
            method: (config.method || 'get').toUpperCase(),
            url: config.url,
            data: parsedData,
        });

        if (config.url === `/admin/inquiries/${SAMPLE_INQUIRY_TOKEN}/reply`) {
            return makeJsonResponse(config, {
                public_token: SAMPLE_INQUIRY_TOKEN,
                status: 'replied',
                reply_message: 'Thank you for reaching out.',
            });
        }

        throw new Error(`Unexpected URL: ${config.method} ${config.url}`);
    };

    try {
        const updated = await adminStore.replyToInquiry(
            SAMPLE_INQUIRY_TOKEN,
            'Thank you for reaching out.',
        );
        assert.equal(updated.status, 'replied');
        assert.equal(adminStore.inquiries[0].status, 'replied');
        assert.equal(adminStore.inquiries[1].status, 'pending');

        assert.deepEqual(calls, [
            {
                method: 'POST',
                url: `/admin/inquiries/${SAMPLE_INQUIRY_TOKEN}/reply`,
                data: { reply_message: 'Thank you for reaching out.' },
            },
        ]);
    } finally {
        api.defaults.adapter = originalAdapter;
    }
});

test('router and SFCs use publicToken params, route.query.book, book_token checkout, and clean fallbacks', async () => {
    const routerSource = await readFrontendFile('resources/js/router/index.js');
    assert.match(routerSource, /path:\s*'\/books\/:publicToken'/);
    assert.match(routerSource, /path:\s*'\/author\/books\/:publicToken\/edit'/);
    assert.doesNotMatch(routerSource, /\/books\/:id/);
    assert.doesNotMatch(routerSource, /\/author\/books\/:id\/edit/);

    const bookDetailSource = await readFrontendFile('resources/js/views/public/BookDetailView.vue');
    assert.match(bookDetailSource, /route\.params\.publicToken/);
    assert.doesNotMatch(bookDetailSource, /route\.params\.id/);

    const bookFormSource = await readFrontendFile('resources/js/views/author/AuthorBookFormView.vue');
    assert.match(bookFormSource, /route\.params\.publicToken/);
    assert.doesNotMatch(bookFormSource, /route\.params\.id/);
    assert.doesNotMatch(bookFormSource, /Number\(raw\)/);

    const promoteViewSource = await readFrontendFile('resources/js/views/author/AuthorPromoteView.vue');
    assert.match(promoteViewSource, /route\.query\.book\b/);
    assert.match(promoteViewSource, /getError\('book_token'\)/);
    assert.match(promoteViewSource, /clearError\('book_token'\)/);
    assert.match(promoteViewSource, /book_token:\s*selectedBookToken\.value/);
    assert.match(promoteViewSource, /checkoutSession\.value\?\.order\?\.public_token/);
    assert.doesNotMatch(promoteViewSource, /book_id/);
    assert.doesNotMatch(promoteViewSource, /checkoutSession\.value\?\.order\?\.id/);

    const inquiriesViewSource = await readFrontendFile('resources/js/views/admin/AdminInquiriesView.vue');
    assert.match(inquiriesViewSource, /replyToInquiry\(target\.public_token/);
    assert.doesNotMatch(inquiriesViewSource, /replyToInquiry\(target\.id/);

    const filesToAuditForLegacyIds = [
        'resources/js/components/BookCard.vue',
        'resources/js/views/public/HomeView.vue',
        'resources/js/views/public/BookDetailView.vue',
        'resources/js/views/author/AuthorBooksView.vue',
        'resources/js/views/author/AuthorBookFormView.vue',
        'resources/js/views/author/AuthorDashboardView.vue',
        'resources/js/views/author/AuthorPromoteView.vue',
        'resources/js/views/author/AuthorPromotionsView.vue',
        'resources/js/views/admin/AdminDashboardView.vue',
        'resources/js/views/admin/AdminOrdersView.vue',
        'resources/js/views/admin/AdminInquiriesView.vue',
    ];

    for (const file of filesToAuditForLegacyIds) {
        const content = await readFrontendFile(file);
        assert.doesNotMatch(content, /\bbook_id\b/, `${file} must not reference book_id`);
        assert.doesNotMatch(content, /params:\s*\{\s*id\b/, `${file} must not emit params: { id }`);
        assert.doesNotMatch(content, /Book #/, `${file} must not display Book # fallback`);
    }

    const fallbackViews = [
        'resources/js/views/author/AuthorDashboardView.vue',
        'resources/js/views/author/AuthorPromotionsView.vue',
        'resources/js/views/admin/AdminDashboardView.vue',
        'resources/js/views/admin/AdminOrdersView.vue',
    ];

    for (const file of fallbackViews) {
        const content = await readFrontendFile(file);
        assert.match(content, /Selected book/, `${file} must render 'Selected book' fallback`);
    }
});
