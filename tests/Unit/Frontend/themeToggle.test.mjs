import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import test from 'node:test';
import { createPinia, setActivePinia } from 'pinia';
import {
    THEME_STORAGE_KEY,
    applyDocumentTheme,
    normalizeTheme,
    resolveInitialTheme,
} from '../../../resources/js/utils/theme.js';
import { useThemeStore } from '../../../resources/js/stores/theme.js';

const root = resolve(process.cwd());

function readSource(relativePath) {
    return readFileSync(resolve(root, relativePath), 'utf8');
}

test('normalizeTheme normalizes valid themes and defaults safely to light', () => {
    assert.equal(normalizeTheme('dark'), 'dark');
    assert.equal(normalizeTheme('light'), 'light');
    assert.equal(normalizeTheme('DARK'), 'dark');
    assert.equal(normalizeTheme('invalid'), 'light');
    assert.equal(normalizeTheme(null), 'light');
});

test('resolveInitialTheme reads stored preference first, then matchMedia, then light fallback', () => {
    const darkStorage = { getItem: (key) => (key === THEME_STORAGE_KEY ? 'dark' : null) };
    const lightStorage = { getItem: (key) => (key === THEME_STORAGE_KEY ? 'light' : null) };
    const emptyStorage = { getItem: () => null };
    const throwingStorage = {
        getItem() {
            throw new Error('Blocked');
        },
    };

    assert.equal(
        resolveInitialTheme({
            storage: darkStorage,
            matchMedia: () => ({ matches: false }),
        }),
        'dark',
    );
    assert.equal(
        resolveInitialTheme({
            storage: lightStorage,
            matchMedia: () => ({ matches: true }),
        }),
        'light',
    );
    assert.equal(
        resolveInitialTheme({
            storage: emptyStorage,
            matchMedia: () => ({ matches: true }),
        }),
        'dark',
    );
    assert.equal(
        resolveInitialTheme({
            storage: throwingStorage,
            matchMedia: null,
        }),
        'light',
    );
});

test('applyDocumentTheme updates dark class, data-theme attribute, and colorScheme', () => {
    const classes = new Set();
    const fakeRoot = {
        classList: {
            toggle(name, force) {
                if (force) {
                    classes.add(name);
                } else {
                    classes.delete(name);
                }
            },
        },
        dataset: {},
        style: {},
    };

    applyDocumentTheme('dark', fakeRoot);
    assert.equal(classes.has('dark'), true);
    assert.equal(fakeRoot.dataset.theme, 'dark');
    assert.equal(fakeRoot.style.colorScheme, 'dark');

    applyDocumentTheme('light', fakeRoot);
    assert.equal(classes.has('dark'), false);
    assert.equal(fakeRoot.dataset.theme, 'light');
    assert.equal(fakeRoot.style.colorScheme, 'light');
});

test('useThemeStore toggles themes cleanly and persists preference', () => {
    const saved = {};
    globalThis.localStorage = {
        getItem: (key) => saved[key] ?? null,
        setItem: (key, value) => {
            saved[key] = String(value);
        },
    };
    const rootClasses = new Set();
    globalThis.document = {
        documentElement: {
            classList: {
                toggle(name, force) {
                    if (force) {
                        rootClasses.add(name);
                    } else {
                        rootClasses.delete(name);
                    }
                },
            },
            dataset: {},
            style: {},
        },
    };

    setActivePinia(createPinia());
    const store = useThemeStore();

    store.initTheme();
    assert.equal(store.theme, 'light');
    assert.equal(store.isDark, false);

    store.toggleTheme();
    assert.equal(store.theme, 'dark');
    assert.equal(store.isDark, true);
    assert.equal(saved[THEME_STORAGE_KEY], 'dark');
    assert.equal(rootClasses.has('dark'), true);

    store.toggleTheme();
    assert.equal(store.theme, 'light');
    assert.equal(store.isDark, false);
    assert.equal(saved[THEME_STORAGE_KEY], 'light');
    assert.equal(rootClasses.has('dark'), false);
});

test('AppNavbar header exposes theme toggle for all users across desktop and mobile headers', () => {
    const navbar = readSource('resources/js/components/AppNavbar.vue');
    const css = readSource('resources/css/app.css');
    const appJs = readSource('resources/js/app.js');
    const promoteView = readSource('resources/js/views/author/AuthorPromoteView.vue');
    const campaignsView = readSource('resources/js/views/admin/AdminCampaignsView.vue');

    assert.match(navbar, /useThemeStore/);
    assert.match(navbar, /toggleTheme/);
    assert.match(navbar, /theme-toggle-desktop/);
    assert.match(navbar, /theme-toggle-mobile/);
    assert.match(appJs, /useThemeStore/);
    assert.match(appJs, /initTheme/);
    assert.match(css, /@custom-variant\s+dark/);
    assert.match(css, /html\.dark/);
    assert.match(promoteView, /:dark="themeStore\.isDark"/);
    assert.match(campaignsView, /themeStore\.isDark/);
});
