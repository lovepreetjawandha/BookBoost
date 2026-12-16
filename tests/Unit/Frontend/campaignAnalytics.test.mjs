import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { createPinia, setActivePinia } from 'pinia';
import api from '../../../resources/js/services/api.js';
import { useAdminStore } from '../../../resources/js/stores/admin.js';
import {
    CAMPAIGN_DELIVERY_TOKEN_STORAGE_KEY,
    buildCampaignAnalyticsParams,
    buildDailyOutcomeChartData,
    buildDeliveryOutcomeChartData,
    buildEngagementShareChartData,
    buildEngagementTrendChartData,
    buildPipelineStages,
    extractCampaignDeliveryToken,
    markCampaignProceeded,
    resolvePresetDates,
} from '../../../resources/js/utils/campaignAnalytics.js';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const ROOT_DIR = path.resolve(__dirname, '..', '..', '..');

const VALID_DELIVERY_TOKEN = 'DelIvErYtOkEn1234567890A';

async function readFrontendFile(relativePath) {
    return fs.readFile(path.join(ROOT_DIR, relativePath), 'utf8');
}

function createMemoryStorage(initial = {}) {
    const map = new Map(Object.entries(initial));
    return {
        getItem(key) {
            return map.has(key) ? map.get(key) : null;
        },
        setItem(key, value) {
            map.set(key, String(value));
        },
        removeItem(key) {
            map.delete(key);
        },
    };
}

function makeJsonResponse(config, data, meta = null, status = 200) {
    return {
        data: { success: true, data, meta, error: null },
        status,
        statusText: status === 202 ? 'Accepted' : 'OK',
        headers: {},
        config,
    };
}

test('resolvePresetDates resolves 7d, 30d, 90d, and custom ranges accurately without UTC shift', () => {
    assert.deepEqual(resolvePresetDates('7d', '2026-12-16'), {
        from: '2026-12-10',
        to: '2026-12-16',
    });

    assert.deepEqual(resolvePresetDates('30d', '2026-12-16'), {
        from: '2026-11-17',
        to: '2026-12-16',
    });

    assert.deepEqual(resolvePresetDates('90d', '2026-12-16'), {
        from: '2026-09-18',
        to: '2026-12-16',
    });

    assert.deepEqual(resolvePresetDates('custom', '2026-12-16'), {
        from: '',
        to: '',
    });
});

test('buildCampaignAnalyticsParams omits blank campaign_token and all run_type cleanly', () => {
    assert.deepEqual(
        buildCampaignAnalyticsParams({
            from: '2026-12-01',
            to: '2026-12-16',
            run_type: 'all',
            campaign_token: '   ',
        }),
        {
            from: '2026-12-01',
            to: '2026-12-16',
        },
    );

    assert.deepEqual(
        buildCampaignAnalyticsParams({
            from: '2026-12-01',
            to: '2026-12-16',
            run_type: 'daily',
            campaign_token: 'CaMpAiGnToKeN1234567890A',
        }),
        {
            from: '2026-12-01',
            to: '2026-12-16',
            run_type: 'daily',
            campaign_token: 'CaMpAiGnToKeN1234567890A',
        },
    );

    assert.deepEqual(buildCampaignAnalyticsParams({}), {});
});

test('buildEngagementTrendChartData produces Chart.js labels and datasets and handles empty series', () => {
    const empty = buildEngagementTrendChartData([]);
    assert.deepEqual(empty.labels, []);
    assert.equal(empty.datasets.length, 4);
    assert.deepEqual(
        empty.datasets.map((dataset) => dataset.label),
        ['Sent', 'Opened', 'Interested (Clicked)', 'Proceeded'],
    );

    const chart = buildEngagementTrendChartData([
        { date: '2026-12-15', sent: 100, opened: 60, clicked: 25, proceeded: 12 },
        { date: '2026-12-16', sent: 120, opened: 80, clicked: 35, proceeded: 18 },
    ]);

    assert.deepEqual(chart.labels, ['2026-12-15', '2026-12-16']);
    assert.deepEqual(chart.datasets[0].data, [100, 120]);
    assert.deepEqual(chart.datasets[1].data, [60, 80]);
    assert.deepEqual(chart.datasets[2].data, [25, 35]);
    assert.deepEqual(chart.datasets[3].data, [12, 18]);
});

test('buildDeliveryOutcomeChartData, buildDailyOutcomeChartData, and buildEngagementShareChartData build valid Chart.js payloads', () => {
    const outcome = buildDeliveryOutcomeChartData({
        sent_count: 450,
        pending_count: 20,
        failed_count: 30,
        bounced_count: 10,
        opened_count: 300,
        ignored_count: 130,
        unsubscribed_count: 20,
    });

    assert.deepEqual(outcome.labels, [
        'Sent',
        'Pending',
        'Failed / Bounced',
        'Opened',
        'Ignored',
        'Unsubscribed',
    ]);
    assert.equal(outcome.datasets.length, 1);
    assert.deepEqual(outcome.datasets[0].data, [450, 20, 30, 300, 130, 20]);

    const dailyBar = buildDailyOutcomeChartData([
        { date: '2026-12-15', sent: 95, failed: 3, pending: 2 },
        { date: '2026-12-16', sent: 110, failed: 5, pending: 0 },
    ]);
    assert.deepEqual(dailyBar.labels, ['2026-12-15', '2026-12-16']);
    assert.deepEqual(
        dailyBar.datasets.map((d) => d.label),
        ['Sent', 'Failed', 'Pending'],
    );
    assert.deepEqual(dailyBar.datasets[0].data, [95, 110]);
    assert.deepEqual(dailyBar.datasets[1].data, [3, 5]);
    assert.deepEqual(dailyBar.datasets[2].data, [2, 0]);

    const share = buildEngagementShareChartData({
        opened_count: 300,
        ignored_count: 130,
        unsubscribed_count: 20,
    });
    assert.deepEqual(share.labels, ['Opened', 'Ignored', 'Unsubscribed']);
    assert.deepEqual(share.datasets[0].data, [300, 130, 20]);
});

test('buildPipelineStages computes exact funnel stages, drop-off branches, and safe percentages for zero totals', () => {
    const zeroPipeline = buildPipelineStages({
        eligible: 0,
        queued_pending: 0,
        sent: 0,
        opened: 0,
        interested: 0,
        proceeded: 0,
        failed: 0,
        ignored: 0,
        unsubscribed: 0,
        bounced: 0,
    });

    for (const stage of zeroPipeline.stages) {
        assert.equal(stage.count, 0);
        assert.equal(Number.isFinite(stage.rateFromPrevious), true);
        assert.equal(Number.isFinite(stage.rateFromEligible), true);
        assert.equal(stage.rateFromPrevious, 0);
        assert.equal(stage.rateFromEligible, 0);
    }

    for (const dropOff of zeroPipeline.dropOffs) {
        assert.equal(dropOff.count, 0);
        assert.equal(Number.isFinite(dropOff.rateFromEligible), true);
        assert.equal(dropOff.rateFromEligible, 0);
    }

    const pipeline = buildPipelineStages({
        eligible: 1000,
        queued_pending: 50,
        sent: 900,
        opened: 450,
        interested: 180,
        proceeded: 90,
        failed: 50,
        ignored: 420,
        unsubscribed: 30,
        bounced: 15,
    });

    assert.deepEqual(
        pipeline.stages.map((stage) => [stage.key, stage.count]),
        [
            ['eligible', 1000],
            ['pending', 50],
            ['sent', 900],
            ['opened', 450],
            ['clicked', 180],
            ['proceeded', 90],
        ],
    );

    const byKey = Object.fromEntries(pipeline.stages.map((s) => [s.key, s]));
    assert.equal(byKey.eligible.rateFromEligible, 100);
    assert.equal(byKey.sent.rateFromPrevious, 90);
    assert.equal(byKey.opened.rateFromPrevious, 50);
    assert.equal(byKey.clicked.rateFromPrevious, 40);
    assert.equal(byKey.proceeded.rateFromPrevious, 50);
    assert.equal(byKey.proceeded.rateFromEligible, 9);

    const dropByKey = Object.fromEntries(pipeline.dropOffs.map((d) => [d.key, d]));
    assert.equal(dropByKey.failed.count, 50);
    assert.equal(dropByKey.failed.bouncedCount, 15);
    assert.equal(dropByKey.failed.rateFromEligible, 5);
    assert.equal(dropByKey.ignored.count, 420);
    assert.equal(dropByKey.unsubscribed.count, 30);
});

test('extractCampaignDeliveryToken and markCampaignProceeded enforce 24-char token guard and sessionStorage idempotency', async () => {
    const storage = createMemoryStorage();
    const calls = [];
    const mockApi = {
        async post(url, payload) {
            calls.push({ url, payload });
            return {
                data: {
                    success: true,
                    data: { recorded: true, already_recorded: false },
                },
            };
        },
    };

    // Extracts valid query param and saves to sessionStorage
    const extracted = extractCampaignDeliveryToken({ bb_dt: VALID_DELIVERY_TOKEN }, storage);
    assert.equal(extracted, VALID_DELIVERY_TOKEN);
    assert.equal(storage.getItem(CAMPAIGN_DELIVERY_TOKEN_STORAGE_KEY), VALID_DELIVERY_TOKEN);

    // Falls back to stored token on subsequent route transitions
    assert.equal(extractCampaignDeliveryToken({}, storage), VALID_DELIVERY_TOKEN);

    // Rejects invalid/non-24-char query tokens without overwriting valid storage
    assert.equal(extractCampaignDeliveryToken({ bb_dt: 'short-token' }, createMemoryStorage()), null);

    // Rejects non-24-char tokens in markCampaignProceeded without API spam
    const badResult = await markCampaignProceeded('bad_token', storage, mockApi);
    assert.equal(badResult.sent, false);
    assert.equal(calls.length, 0);

    // Posts once for valid token, skips duplicate call in same session
    const first = await markCampaignProceeded(VALID_DELIVERY_TOKEN, storage, mockApi);
    assert.equal(first.sent, true);
    assert.equal(calls.length, 1);
    assert.deepEqual(calls[0], {
        url: '/public/campaigns/track/proceed',
        payload: { delivery_token: VALID_DELIVERY_TOKEN },
    });

    const second = await markCampaignProceeded(VALID_DELIVERY_TOKEN, storage, mockApi);
    assert.equal(second.sent, false);
    assert.equal(second.alreadyRecorded, true);
    assert.equal(calls.length, 1);
});

test('useAdminStore exposes campaign analytics, runs, deliveries, notifications, and CSV export actions', async () => {
    setActivePinia(createPinia());
    const adminStore = useAdminStore();
    const originalAdapter = api.defaults.adapter;
    const calls = [];

    api.defaults.adapter = async (config) => {
        calls.push({
            method: (config.method || 'get').toUpperCase(),
            url: config.url,
            params: config.params,
        });

        if (config.url === '/admin/campaigns/analytics') {
            return makeJsonResponse(config, {
                kpis: { sent_count: 10 },
                daily_series: [],
                pipeline: { eligible: 10, sent: 10 },
                subscriber_health: { subscribed: 10, unsubscribed: 0, bounced: 0, total: 10 },
            });
        }

        if (config.url === '/admin/campaigns') {
            return makeJsonResponse(
                config,
                [{ public_token: 'CaMpAiGn1234567890AbCdEf', status: 'completed' }],
                { current_page: 1, last_page: 1, per_page: 12, total: 1 },
            );
        }

        if (config.url === '/admin/campaigns/CaMpAiGn1234567890AbCdEf/deliveries') {
            return makeJsonResponse(
                config,
                [{ public_token: VALID_DELIVERY_TOKEN, status: 'sent' }],
                { current_page: 1, last_page: 1, per_page: 12, total: 1 },
            );
        }

        if (config.url === '/admin/notifications') {
            return makeJsonResponse(
                config,
                [{ public_token: 'NoTiF1234567890AbCdEfGhI', read_at: null }],
                { current_page: 1, last_page: 1, per_page: 12, total: 1, unread_count: 1 },
            );
        }

        if (config.url === '/admin/notifications/NoTiF1234567890AbCdEfGhI/read') {
            return makeJsonResponse(
                config,
                { public_token: 'NoTiF1234567890AbCdEfGhI', read_at: '2026-12-16T01:00:00Z' },
                { unread_count: 0 },
            );
        }

        throw new Error(`Unexpected URL: ${config.method} ${config.url}`);
    };

    try {
        await adminStore.fetchCampaignAnalytics({ from: '2026-12-01', to: '2026-12-16', run_type: 'all' });
        assert.equal(adminStore.campaignAnalytics.kpis.sent_count, 10);

        await adminStore.fetchCampaigns({ page: 1, per_page: 12 });
        assert.equal(adminStore.campaigns.length, 1);

        await adminStore.fetchCampaignDeliveries('CaMpAiGn1234567890AbCdEf', { page: 1 });
        assert.equal(adminStore.campaignDeliveries.length, 1);

        await adminStore.fetchNotifications();
        assert.equal(adminStore.notificationsUnreadCount, 1);

        await adminStore.markNotificationRead('NoTiF1234567890AbCdEfGhI');
        assert.equal(adminStore.notificationsUnreadCount, 0);
        assert.ok(adminStore.notifications[0].read_at);

        assert.equal(typeof adminStore.runTestCampaign, 'function');
        assert.equal(typeof adminStore.retryFailedCampaignDeliveries, 'function');
        assert.equal(typeof adminStore.downloadCampaignCsv, 'function');
    } finally {
        api.defaults.adapter = originalAdapter;
    }
});

test('router, navbar, campaign views, and public tracking wiring satisfy structural contracts', async () => {
    const routerSource = await readFrontendFile('resources/js/router/index.js');
    assert.match(routerSource, /path:\s*'\/admin\/campaigns'/);
    assert.match(routerSource, /name:\s*'admin\.campaigns'/);
    assert.match(routerSource, /role:\s*'admin'/);
    assert.match(routerSource, /path:\s*'\/unsubscribe\/:token'/);
    assert.match(routerSource, /name:\s*'unsubscribe'/);
    assert.match(routerSource, /extractCampaignDeliveryToken/);

    const navbarSource = await readFrontendFile('resources/js/components/AppNavbar.vue');
    assert.match(navbarSource, /admin\.campaigns/);
    assert.match(navbarSource, /Campaigns/);
    assert.match(navbarSource, /hidden\s+items-center\s+gap-1\s+lg:flex/);
    assert.match(navbarSource, /lg:hidden/);
    assert.match(navbarSource, /whitespace-nowrap/);

    const campaignsViewSource = await readFrontendFile('resources/js/views/admin/AdminCampaignsView.vue');
    assert.match(campaignsViewSource, /from\s+'chart\.js'/);
    assert.match(campaignsViewSource, /from\s+'vue-chartjs'/);
    assert.match(campaignsViewSource, /CampaignDeliveryFlowChart/);
    assert.match(campaignsViewSource, /Run Test Batch/i);
    assert.match(campaignsViewSource, /Retry Failed/i);
    assert.match(campaignsViewSource, /export\/summary/);
    assert.match(campaignsViewSource, /export\/deliveries/);
    assert.match(campaignsViewSource, /notifications/i);
    assert.match(campaignsViewSource, /\blg:block\b/);
    assert.match(campaignsViewSource, /\blg:hidden\b/);
    assert.match(campaignsViewSource, /\boverflow-x-auto\b/);

    const flowChartSource = await readFrontendFile('resources/js/components/CampaignDeliveryFlowChart.vue');
    assert.match(flowChartSource, /select-stage/);
    assert.match(flowChartSource, /Eligible/i);
    assert.match(flowChartSource, /Proceeded/i);

    const unsubscribeSource = await readFrontendFile('resources/js/views/public/UnsubscribeView.vue');
    assert.match(unsubscribeSource, /\/public\/newsletter\/unsubscribe\//);
    assert.match(unsubscribeSource, /route\.query\.delivery/);

    const bookDetailSource = await readFrontendFile('resources/js/views/public/BookDetailView.vue');
    assert.match(bookDetailSource, /markCampaignProceeded/);

    const contactSource = await readFrontendFile('resources/js/views/public/ContactView.vue');
    assert.match(contactSource, /markCampaignProceeded/);

    const catalogSource = await readFrontendFile('resources/js/views/public/CatalogView.vue');
    assert.doesNotMatch(catalogSource, /markCampaignProceeded/);
    assert.doesNotMatch(catalogSource, /campaigns\/track\/proceed/);

    assert.match(campaignsViewSource, /notificationsMeta/);
    assert.doesNotMatch(campaignsViewSource, /notifications\.slice\(/);

    const adminStoreSource = await readFrontendFile('resources/js/stores/admin.js');
    assert.match(adminStoreSource, /notificationsMeta/);
});
