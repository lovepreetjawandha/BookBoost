import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { createPinia, setActivePinia } from 'pinia';
import api from '../../../resources/js/services/api.js';
import { useAdminStore } from '../../../resources/js/stores/admin.js';
import { useBooksStore } from '../../../resources/js/stores/books.js';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const ROOT_DIR = path.resolve(__dirname, '..', '..', '..');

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

test('useAdminStore fetches, creates, updates (PATCH preserving books_count), and deletes genres', async () => {
    setActivePinia(createPinia());
    const adminStore = useAdminStore();
    const originalAdapter = api.defaults.adapter;
    const calls = [];

    api.defaults.adapter = async (config) => {
        const parsedData =
            typeof config.data === 'string' ? JSON.parse(config.data) : config.data;
        calls.push({
            method: (config.method || 'get').toUpperCase(),
            url: config.url,
            data: parsedData,
        });

        if (config.url === '/admin/genres' && (config.method || 'get').toUpperCase() === 'GET') {
            return makeJsonResponse(config, [
                { id: 1, name: 'Fantasy', slug: 'fantasy', active: true, books_count: 4 },
                { id: 2, name: 'Science Fiction', slug: 'science-fiction', active: false, books_count: 1 },
            ]);
        }

        if (config.url === '/admin/genres' && (config.method || 'get').toUpperCase() === 'POST') {
            return makeJsonResponse(
                config,
                { id: 3, name: 'Historical Mystery', slug: 'historical-mystery', active: true },
                201,
            );
        }

        if (config.url === '/admin/genres/2' && (config.method || 'get').toUpperCase() === 'PATCH') {
            return makeJsonResponse(config, {
                id: 2,
                name: 'Sci-Fi & Cyberpunk',
                slug: 'science-fiction',
                active: true,
            });
        }

        if (config.url === '/admin/genres/3' && (config.method || 'get').toUpperCase() === 'DELETE') {
            return makeJsonResponse(config, { message: 'Genre deleted successfully.' });
        }

        throw new Error(`Unexpected URL: ${config.method} ${config.url}`);
    };

    try {
        const fetched = await adminStore.fetchGenres();
        assert.equal(fetched.length, 2);
        assert.equal(adminStore.genresLoading, false);

        const created = await adminStore.createGenre({ name: 'Historical Mystery', active: true });
        assert.equal(created.id, 3);
        assert.deepEqual(
            adminStore.genres.map((g) => g.name),
            ['Fantasy', 'Historical Mystery', 'Science Fiction'],
        );

        const updated = await adminStore.updateGenre(2, { name: 'Sci-Fi & Cyberpunk', active: true });
        assert.equal(updated.name, 'Sci-Fi & Cyberpunk');
        const updatedInStore = adminStore.genres.find((g) => g.id === 2);
        assert.equal(updatedInStore.active, true);
        assert.equal(updatedInStore.books_count, 1);

        await adminStore.deleteGenre(3);
        assert.deepEqual(
            adminStore.genres.map((g) => g.id),
            [1, 2],
        );

        assert.deepEqual(
            calls.map((c) => `${c.method} ${c.url}`),
            [
                'GET /admin/genres',
                'POST /admin/genres',
                'PATCH /admin/genres/2',
                'DELETE /admin/genres/3',
            ],
        );
    } finally {
        api.defaults.adapter = originalAdapter;
    }
});

test('useBooksStore fetchAuthorGenres loads active author genres', async () => {
    setActivePinia(createPinia());
    const booksStore = useBooksStore();
    const originalAdapter = api.defaults.adapter;

    api.defaults.adapter = async (config) => {
        if (config.url === '/author/genres') {
            return makeJsonResponse(config, [
                { id: 1, name: 'Fantasy', slug: 'fantasy', active: true },
                { id: 2, name: 'Mystery', slug: 'mystery', active: true },
            ]);
        }

        throw new Error(`Unexpected URL: ${config.method} ${config.url}`);
    };

    try {
        const genres = await booksStore.fetchAuthorGenres();
        assert.equal(genres.length, 2);
        assert.equal(booksStore.genres.length, 2);
        assert.equal(booksStore.genresLoading, false);
    } finally {
        api.defaults.adapter = originalAdapter;
    }
});

test('Admin genres route, navbar, dashboard tile, and AuthorBookFormView genre + promotion_lock wiring exist', async () => {
    const routerSource = await readFrontendFile('resources/js/router/index.js');
    assert.match(routerSource, /path:\s*'\/admin\/genres'/);
    assert.match(routerSource, /name:\s*'admin\.genres'/);

    const navbarSource = await readFrontendFile('resources/js/components/AppNavbar.vue');
    assert.match(navbarSource, /name:\s*'admin\.genres'/);

    const dashboardSource = await readFrontendFile('resources/js/views/admin/AdminDashboardView.vue');
    assert.match(dashboardSource, /name:\s*'admin\.genres'/);

    const bookFormSource = await readFrontendFile('resources/js/views/author/AuthorBookFormView.vue');
    assert.match(bookFormSource, /fetchAuthorGenres/);
    assert.match(bookFormSource, /Please select a book genre\./);
    assert.match(bookFormSource, /payload\.append\('genre_id'/);
    assert.match(bookFormSource, /Enter \$0\.00 for free books \(eligible for Perma Free promotions\)\./);
    assert.match(bookFormSource, /promotion_lock/);
    assert.match(bookFormSource, /isGenreLocked/);
    assert.match(bookFormSource, /isPriceLocked/);
    assert.match(bookFormSource, /isStatusLocked/);
    assert.match(bookFormSource, /_inactiveCurrent/);
});

test('Genre badges and scheduled/cooldown promote locks appear across book lists and detail views', async () => {
    const bookCardSource = await readFrontendFile('resources/js/components/BookCard.vue');
    assert.match(bookCardSource, /book\.genre\?\.name/);

    const homeSource = await readFrontendFile('resources/js/views/public/HomeView.vue');
    assert.match(homeSource, /book\.genre\?\.name/);

    const detailSource = await readFrontendFile('resources/js/views/public/BookDetailView.vue');
    assert.match(detailSource, /book\.genre\?\.name/);

    const authorBooksSource = await readFrontendFile('resources/js/views/author/AuthorBooksView.vue');
    assert.match(authorBooksSource, /book\.genre\?\.name/);
    assert.match(authorBooksSource, /upcoming_promotion_plan/);
    assert.match(authorBooksSource, /promotion_cooldown/);
    assert.match(authorBooksSource, /isBookPromotionBlocked/);

    const authorDashSource = await readFrontendFile('resources/js/views/author/AuthorDashboardView.vue');
    assert.match(authorDashSource, /book\.genre\?\.name/);
    assert.match(authorDashSource, /upcoming_promotion_plan/);
    assert.match(authorDashSource, /promotion_cooldown/);

    const promoteSource = await readFrontendFile('resources/js/views/author/AuthorPromoteView.vue');
    assert.match(promoteSource, /bookPromotionBlock/);
    assert.match(promoteSource, /book_promotion_block/);
});

test('AdminGenresView paginates growing genre lists cleanly via useAdminStore', async () => {
    setActivePinia(createPinia());
    const adminStore = useAdminStore();
    const originalAdapter = api.defaults.adapter;
    const requests = [];

    api.defaults.adapter = async (config) => {
        requests.push({ url: config.url, params: config.params });
        return {
            data: {
                success: true,
                data: [{ id: 10, name: 'Sci-Fi', slug: 'sci-fi', active: true, books_count: 2 }],
                meta: { current_page: 2, last_page: 3, per_page: 12, total: 30 },
                error: null,
            },
            status: 200,
            statusText: 'OK',
            headers: {},
            config,
        };
    };

    try {
        await adminStore.fetchGenres({ page: 2, per_page: 12 });
        assert.deepEqual(requests[0].params, { page: 2, per_page: 12 });
        assert.equal(adminStore.genresMeta?.current_page, 2);
        assert.equal(adminStore.genresMeta?.last_page, 3);
        assert.equal(adminStore.genresMeta?.total, 30);
    } finally {
        api.defaults.adapter = originalAdapter;
    }

    const adminGenresSource = await readFrontendFile('resources/js/views/admin/AdminGenresView.vue');
    assert.match(adminGenresSource, /import Pagination from/);
    assert.match(adminGenresSource, /adminStore\.genresMeta/);
    assert.match(adminGenresSource, /<Pagination/);
});
