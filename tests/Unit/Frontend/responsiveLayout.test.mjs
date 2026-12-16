import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import test from 'node:test';

const root = resolve(process.cwd());

function readVue(relativePath) {
    return readFileSync(resolve(root, relativePath), 'utf8');
}

test('AppNavbar switches to mobile/tablet drawer below lg and keeps desktop items single-line', () => {
    const navbar = readVue('resources/js/components/AppNavbar.vue');

    assert.match(navbar, /hidden\s+items-center\s+gap-1\s+lg:flex/);
    assert.match(navbar, /hidden\s+items-center\s+gap-3\s+lg:flex/);
    assert.match(navbar, /lg:hidden/);
    assert.doesNotMatch(navbar, /\bmd:flex\b|\bmd:hidden\b/);
    assert.match(navbar, /whitespace-nowrap/);
});

test('AlertToast constrains width within narrow mobile viewports', () => {
    const toast = readVue('resources/js/components/AlertToast.vue');

    assert.match(toast, /\bleft-4\b/);
    assert.match(toast, /\bright-4\b/);
    assert.match(toast, /\bsm:left-auto\b/);
    assert.match(toast, /\bsm:max-w-sm\b/);
});

test('Pagination wraps buttons cleanly on narrow screens', () => {
    const pagination = readVue('resources/js/components/Pagination.vue');

    assert.match(pagination, /flex-wrap/);
    assert.match(pagination, /justify-center/);
});

test('Modals allow internal vertical scrolling on short screens', () => {
    for (const modalPath of [
        'resources/js/components/ConfirmModal.vue',
        'resources/js/components/ReplyModal.vue',
        'resources/js/views/admin/AdminCampaignsView.vue',
    ]) {
        const source = readVue(modalPath);
        assert.match(source, /max-h-\[90vh\]/, `${modalPath} must cap height at 90vh`);
        assert.match(source, /overflow-y-auto/, `${modalPath} must scroll internally when needed`);
    }
});

test('Data table views use mobile/tablet card layout below lg and overflow-x-auto around tables', () => {
    const tableViews = [
        'resources/js/views/author/AuthorBooksView.vue',
        'resources/js/views/author/AuthorPromotionsView.vue',
        'resources/js/views/admin/AdminAuthorsView.vue',
        'resources/js/views/admin/AdminGenresView.vue',
        'resources/js/views/admin/AdminOrdersView.vue',
        'resources/js/views/admin/AdminSubscribersView.vue',
        'resources/js/views/admin/AdminCampaignsView.vue',
    ];

    for (const viewPath of tableViews) {
        const source = readVue(viewPath);
        assert.match(source, /\blg:block\b/, `${viewPath} desktop table should show at lg:`);
        assert.match(source, /\blg:hidden\b/, `${viewPath} card list should stay visible below lg:`);
        assert.match(source, /\boverflow-x-auto\b/, `${viewPath} table should wrap in overflow-x-auto`);
        assert.doesNotMatch(source, /\bmd:block\b|\bmd:hidden\b/, `${viewPath} should not switch to table at md:`);
    }
});

test('Campaign BI flow chart and Chart.js cards prevent mobile horizontal overflow', () => {
    const flowChart = readVue('resources/js/components/CampaignDeliveryFlowChart.vue');
    const campaignsView = readVue('resources/js/views/admin/AdminCampaignsView.vue');

    assert.match(flowChart, /\boverflow-x-auto\b/);
    assert.match(campaignsView, /\bmin-w-0\b/);
    assert.match(campaignsView, /\bpx-4 text-center\b/);
});
