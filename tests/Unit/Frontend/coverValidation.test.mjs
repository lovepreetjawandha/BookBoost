import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import {
    ALLOWED_COVER_EXTENSIONS,
    ALLOWED_COVER_MIMES,
    MAX_COVER_BYTES,
    validateCoverFile,
} from '../../../resources/js/utils/coverValidation.js';
import { resolveBookCoverUrl } from '../../../resources/js/utils/coverUrl.js';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const ROOT_DIR = path.resolve(__dirname, '..', '..', '..');

test('validateCoverFile accepts all allowed raster image formats up to 2 MB', () => {
    const validFiles = [
        { name: 'cover.jpg', type: 'image/jpeg', size: 1024 },
        { name: 'cover.JPEG', type: 'image/jpeg', size: 2048 },
        { name: 'cover.png', type: 'image/png', size: 4096 },
        { name: 'cover.webp', type: 'image/webp', size: 4096 },
        { name: 'cover.gif', type: 'image/gif', size: 4096 },
        { name: 'cover.bmp', type: 'image/bmp', size: 4096 },
        { name: 'cover.bmp', type: 'image/x-ms-bmp', size: 4096 },
        { name: 'cover.avif', type: 'image/avif', size: 4096 },
        // Some Windows browsers leave file.type empty for newer/less-mapped extensions like .avif
        { name: 'cover.avif', type: '', size: 4096 },
    ];

    for (const file of validFiles) {
        const result = validateCoverFile(file);
        assert.equal(result.valid, true, `Expected ${file.name} (${file.type}) to be valid`);
        assert.equal(result.error, '');
    }

    assert.equal(ALLOWED_COVER_EXTENSIONS.includes('avif'), true);
    assert.equal(ALLOWED_COVER_MIMES.includes('image/gif'), true);
    assert.equal(MAX_COVER_BYTES, 2 * 1024 * 1024);
});

test('validateCoverFile rejects disallowed formats with clear allowed-format instructions', () => {
    const invalidFiles = [
        { name: 'vector.svg', type: 'image/svg+xml', size: 1024 },
        { name: 'document.pdf', type: 'application/pdf', size: 1024 },
        { name: 'notes.txt', type: 'text/plain', size: 512 },
        { name: 'photo.heic', type: 'image/heic', size: 1024 },
        { name: 'spoofed.svg', type: 'image/png', size: 1024 },
        { name: 'unknown', type: '', size: 1024 },
    ];

    for (const file of invalidFiles) {
        const result = validateCoverFile(file);
        assert.equal(result.valid, false, `Expected ${file.name} (${file.type}) to be rejected`);
        assert.match(result.error, /allowed image format/i);
        assert.match(result.error, /JPG/);
        assert.match(result.error, /PNG/);
        assert.match(result.error, /WebP/);
        assert.match(result.error, /GIF/);
        assert.match(result.error, /BMP/);
        assert.match(result.error, /AVIF/);
    }
});

test('validateCoverFile rejects files exceeding 2 MB', () => {
    const oversized = { name: 'huge.jpg', type: 'image/jpeg', size: MAX_COVER_BYTES + 1 };
    const result = validateCoverFile(oversized);

    assert.equal(result.valid, false);
    assert.match(result.error, /2 MB/i);
});

test('resolveBookCoverUrl appends cover_version to prevent stale cached covers on view pages', () => {
    assert.equal(resolveBookCoverUrl(null), null);
    assert.equal(resolveBookCoverUrl({ cover_url: null, cover_version: null }), null);

    assert.equal(
        resolveBookCoverUrl({
            cover_url: '/api/public/covers/abc123',
            cover_version: '9f8e7d6c5b4a',
        }),
        '/api/public/covers/abc123?v=9f8e7d6c5b4a',
    );

    assert.equal(
        resolveBookCoverUrl({
            cover_url: '/api/public/covers/abc123?foo=1',
            cover_version: '9f8e7d6c5b4a',
        }),
        '/api/public/covers/abc123?foo=1&v=9f8e7d6c5b4a',
    );

    assert.equal(
        resolveBookCoverUrl({
            cover_url: '/api/public/covers/abc123',
        }),
        '/api/public/covers/abc123',
    );
});

test('book form enforces cover validation before save and view pages resolve versioned cover URLs', async () => {
    const formSource = await fs.readFile(
        path.join(ROOT_DIR, 'resources/js/views/author/AuthorBookFormView.vue'),
        'utf8',
    );

    assert.match(formSource, /validateCoverFile/);
    assert.match(formSource, /COVER_FILE_ACCEPT/);
    assert.match(formSource, /rejectedCoverError/);
    assert.match(formSource, /resolveBookCoverUrl/);

    const viewFiles = [
        'resources/js/views/public/BookDetailView.vue',
        'resources/js/components/BookCard.vue',
        'resources/js/views/public/HomeView.vue',
        'resources/js/views/author/AuthorBooksView.vue',
        'resources/js/views/author/AuthorDashboardView.vue',
        'resources/js/views/author/AuthorPromoteView.vue',
        'resources/js/views/author/AuthorPromotionsView.vue',
        'resources/js/views/admin/AdminOrdersView.vue',
    ];

    for (const file of viewFiles) {
        const content = await fs.readFile(path.join(ROOT_DIR, file), 'utf8');
        assert.match(content, /resolveBookCoverUrl/, `${file} must use resolveBookCoverUrl`);
    }
});
