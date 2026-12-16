import { addDaysToDateString, getLocalTodayDateString } from './formatters.js';

export const CAMPAIGN_DELIVERY_TOKEN_STORAGE_KEY = 'bookboost_campaign_dt';
export const CAMPAIGN_PROCEEDED_STORAGE_PREFIX = 'bookboost_campaign_proceeded_';

const DELIVERY_TOKEN_REGEX = /^[A-Za-z0-9]{24}$/;

const PRESET_DAY_SPAN = {
    '7d': 6,
    '30d': 29,
    '90d': 89,
};

function toDateOnlyString(referenceDate) {
    if (referenceDate instanceof Date && !Number.isNaN(referenceDate.getTime())) {
        const year = referenceDate.getFullYear();
        const month = String(referenceDate.getMonth() + 1).padStart(2, '0');
        const day = String(referenceDate.getDate()).padStart(2, '0');
        return `${year}-${month}-${day}`;
    }

    if (typeof referenceDate === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(referenceDate.trim())) {
        return referenceDate.trim();
    }

    return getLocalTodayDateString();
}

function toCount(value) {
    const parsed = Number(value ?? 0);
    return Number.isFinite(parsed) && parsed > 0 ? Math.trunc(parsed) : 0;
}

function safePercent(numerator, denominator) {
    if (!Number.isFinite(numerator) || !Number.isFinite(denominator) || denominator <= 0) {
        return 0;
    }

    return Math.round((numerator / denominator) * 1000) / 10;
}

function normalizeTotals(totals) {
    const source = totals && typeof totals === 'object' ? totals : {};

    return {
        eligible: toCount(source.eligible ?? source.total_eligible),
        pending: toCount(source.queued_pending ?? source.pending_count ?? source.pending),
        sent: toCount(source.sent ?? source.sent_count),
        failed: toCount(source.failed ?? source.failed_count),
        opened: toCount(source.opened ?? source.opened_count),
        clicked: toCount(source.interested ?? source.clicked ?? source.clicked_count),
        proceeded: toCount(source.proceeded ?? source.proceeded_count),
        ignored: toCount(source.ignored ?? source.ignored_count),
        unsubscribed: toCount(source.unsubscribed ?? source.unsubscribed_count),
        bounced: toCount(source.bounced ?? source.bounced_count),
    };
}

function aggregateSeriesByDate(dailySeries) {
    const rows = Array.isArray(dailySeries) ? dailySeries : [];
    const byDate = new Map();

    for (const row of rows) {
        const date = typeof row?.date === 'string' ? row.date.trim() : '';
        if (!date) {
            continue;
        }

        const existing = byDate.get(date) ?? {
            date,
            sent: 0,
            failed: 0,
            pending: 0,
            opened: 0,
            clicked: 0,
            proceeded: 0,
        };

        existing.sent += toCount(row.sent ?? row.sent_count);
        existing.failed += toCount(row.failed ?? row.failed_count);
        existing.pending += toCount(row.pending ?? row.pending_count);
        existing.opened += toCount(row.opened ?? row.opened_count);
        existing.clicked += toCount(row.clicked ?? row.clicked_count ?? row.interested);
        existing.proceeded += toCount(row.proceeded ?? row.proceeded_count);

        byDate.set(date, existing);
    }

    return Array.from(byDate.values()).sort((a, b) => a.date.localeCompare(b.date));
}

/**
 * Resolve inclusive YYYY-MM-DD slicer dates for presets (7d, 30d, 90d) or custom range.
 */
export function resolvePresetDates(preset, referenceDate = null) {
    if (!Object.hasOwn(PRESET_DAY_SPAN, preset)) {
        return { from: '', to: '' };
    }

    const to = toDateOnlyString(referenceDate);
    const from = addDaysToDateString(to, -PRESET_DAY_SPAN[preset]);

    return { from, to };
}

/**
 * Serialize active BI slicer filters into clean query params, omitting blank values and 'all' run_type.
 */
export function buildCampaignAnalyticsParams(filters = {}) {
    const params = {};

    if (typeof filters?.from === 'string' && filters.from.trim() !== '') {
        params.from = filters.from.trim();
    }

    if (typeof filters?.to === 'string' && filters.to.trim() !== '') {
        params.to = filters.to.trim();
    }

    if (typeof filters?.campaign_token === 'string' && filters.campaign_token.trim() !== '') {
        params.campaign_token = filters.campaign_token.trim();
    }

    if (filters?.run_type === 'daily' || filters?.run_type === 'test') {
        params.run_type = filters.run_type;
    }

    return params;
}

/**
 * Build Chart.js Line chart data for daily Sent, Opened, Interested (Clicked), and Proceeded trends.
 */
export function buildEngagementTrendChartData(dailySeries = []) {
    const aggregated = aggregateSeriesByDate(dailySeries);
    const labels = aggregated.map((entry) => entry.date);

    return {
        labels,
        datasets: [
            {
                label: 'Sent',
                data: aggregated.map((entry) => entry.sent),
                borderColor: '#3B499B',
                backgroundColor: 'rgba(59, 73, 155, 0.1)',
                tension: 0.25,
                borderWidth: 2,
                pointRadius: 3,
                fill: false,
            },
            {
                label: 'Opened',
                data: aggregated.map((entry) => entry.opened),
                borderColor: '#059669',
                backgroundColor: 'rgba(5, 150, 105, 0.1)',
                tension: 0.25,
                borderWidth: 2,
                pointRadius: 3,
                fill: false,
            },
            {
                label: 'Interested (Clicked)',
                data: aggregated.map((entry) => entry.clicked),
                borderColor: '#D97706',
                backgroundColor: 'rgba(217, 119, 6, 0.1)',
                tension: 0.25,
                borderWidth: 2,
                pointRadius: 3,
                fill: false,
            },
            {
                label: 'Proceeded',
                data: aggregated.map((entry) => entry.proceeded),
                borderColor: '#0F172A',
                backgroundColor: 'rgba(15, 23, 42, 0.08)',
                tension: 0.25,
                borderWidth: 2,
                pointRadius: 3,
                fill: false,
            },
        ],
    };
}

/**
 * Build Chart.js Bar/Summary chart data covering delivery and engagement outcomes.
 */
export function buildDeliveryOutcomeChartData(totals = {}) {
    const normalized = normalizeTotals(totals);

    return {
        labels: ['Sent', 'Pending', 'Failed / Bounced', 'Opened', 'Ignored', 'Unsubscribed'],
        datasets: [
            {
                label: 'Recipients',
                data: [
                    normalized.sent,
                    normalized.pending,
                    normalized.failed,
                    normalized.opened,
                    normalized.ignored,
                    normalized.unsubscribed,
                ],
                backgroundColor: [
                    '#3B499B',
                    '#D97706',
                    '#E11D48',
                    '#059669',
                    '#94A3B8',
                    '#475569',
                ],
                borderRadius: 6,
            },
        ],
    };
}

/**
 * Build Chart.js stacked/grouped Bar chart data for daily Sent, Failed, and Pending delivery outcomes.
 */
export function buildDailyOutcomeChartData(dailySeries = []) {
    const aggregated = aggregateSeriesByDate(dailySeries);

    return {
        labels: aggregated.map((entry) => entry.date),
        datasets: [
            {
                label: 'Sent',
                data: aggregated.map((entry) => entry.sent),
                backgroundColor: '#059669',
                borderRadius: 4,
            },
            {
                label: 'Failed',
                data: aggregated.map((entry) => entry.failed),
                backgroundColor: '#E11D48',
                borderRadius: 4,
            },
            {
                label: 'Pending',
                data: aggregated.map((entry) => entry.pending),
                backgroundColor: '#D97706',
                borderRadius: 4,
            },
        ],
    };
}

/**
 * Build Chart.js Doughnut chart data for Opened vs Ignored vs Unsubscribed reader share.
 */
export function buildEngagementShareChartData(totals = {}) {
    const normalized = normalizeTotals(totals);

    return {
        labels: ['Opened', 'Ignored', 'Unsubscribed'],
        datasets: [
            {
                data: [normalized.opened, normalized.ignored, normalized.unsubscribed],
                backgroundColor: ['#059669', '#CBD5E1', '#E11D48'],
                borderColor: '#FFFFFF',
                borderWidth: 2,
            },
        ],
    };
}

/**
 * Build ordered Delivery Pipeline Flow Chart stages and drop-off branches with safe conversion percentages.
 */
export function buildPipelineStages(totals = {}) {
    const normalized = normalizeTotals(totals);
    const { eligible, pending, sent, failed, opened, clicked, proceeded, ignored, unsubscribed, bounced } =
        normalized;

    return {
        stages: [
            {
                key: 'eligible',
                label: 'Eligible Readers',
                count: eligible,
                rateFromPrevious: eligible > 0 ? 100 : 0,
                rateFromEligible: eligible > 0 ? 100 : 0,
                filterType: 'all',
                filterValue: '',
            },
            {
                key: 'pending',
                label: 'Queued',
                count: pending,
                rateFromPrevious: safePercent(pending, eligible),
                rateFromEligible: safePercent(pending, eligible),
                filterType: 'status',
                filterValue: 'pending',
            },
            {
                key: 'sent',
                label: 'Sent',
                count: sent,
                rateFromPrevious: safePercent(sent, eligible),
                rateFromEligible: safePercent(sent, eligible),
                filterType: 'status',
                filterValue: 'sent',
            },
            {
                key: 'opened',
                label: 'Opened',
                count: opened,
                rateFromPrevious: safePercent(opened, sent),
                rateFromEligible: safePercent(opened, eligible),
                filterType: 'engagement',
                filterValue: 'opened',
            },
            {
                key: 'clicked',
                label: 'Interested',
                count: clicked,
                rateFromPrevious: safePercent(clicked, opened),
                rateFromEligible: safePercent(clicked, eligible),
                filterType: 'engagement',
                filterValue: 'clicked',
            },
            {
                key: 'proceeded',
                label: 'Proceeded',
                count: proceeded,
                rateFromPrevious: safePercent(proceeded, clicked),
                rateFromEligible: safePercent(proceeded, eligible),
                filterType: 'engagement',
                filterValue: 'proceeded',
            },
        ],
        dropOffs: [
            {
                key: 'failed',
                label: 'Failed / Bounced',
                count: failed,
                bouncedCount: bounced,
                rateFromEligible: safePercent(failed, eligible),
                rateFromSent: 0,
                filterType: 'status',
                filterValue: 'failed',
            },
            {
                key: 'ignored',
                label: 'Ignored',
                count: ignored,
                bouncedCount: 0,
                rateFromEligible: safePercent(ignored, eligible),
                rateFromSent: safePercent(ignored, sent),
                filterType: 'engagement',
                filterValue: 'ignored',
            },
            {
                key: 'unsubscribed',
                label: 'Unsubscribed',
                count: unsubscribed,
                bouncedCount: 0,
                rateFromEligible: safePercent(unsubscribed, eligible),
                rateFromSent: safePercent(unsubscribed, sent),
                filterType: 'engagement',
                filterValue: 'unsubscribed',
            },
        ],
    };
}

function safeStorageGet(storage, key) {
    try {
        return storage && typeof storage.getItem === 'function' ? storage.getItem(key) : null;
    } catch {
        return null;
    }
}

function safeStorageSet(storage, key, value) {
    try {
        if (storage && typeof storage.setItem === 'function') {
            storage.setItem(key, value);
        }
    } catch {
        // Ignore storage errors in restricted browser contexts.
    }
}

function normalizeToken(raw) {
    const candidate = Array.isArray(raw) ? raw[0] : raw;
    if (typeof candidate !== 'string') {
        return null;
    }

    const trimmed = candidate.trim();
    return DELIVERY_TOKEN_REGEX.test(trimmed) ? trimmed : null;
}

/**
 * Extract a valid 24-char campaign delivery token from ?bb_dt= or sessionStorage, persisting valid tokens.
 */
export function extractCampaignDeliveryToken(query = {}, storage = null) {
    const fromQuery = normalizeToken(query?.bb_dt);
    if (fromQuery) {
        safeStorageSet(storage, CAMPAIGN_DELIVERY_TOKEN_STORAGE_KEY, fromQuery);
        return fromQuery;
    }

    return normalizeToken(safeStorageGet(storage, CAMPAIGN_DELIVERY_TOKEN_STORAGE_KEY));
}

/**
 * Emit POST /public/campaigns/track/proceed at most once per deliveryToken per browser session.
 */
export async function markCampaignProceeded(deliveryToken, storage = null, apiClient = null) {
    const token = normalizeToken(deliveryToken);
    if (!token || !apiClient || typeof apiClient.post !== 'function') {
        return { sent: false, reason: 'invalid_token' };
    }

    const markerKey = `${CAMPAIGN_PROCEEDED_STORAGE_PREFIX}${token}`;
    if (safeStorageGet(storage, markerKey) === '1') {
        return { sent: false, alreadyRecorded: true };
    }

    try {
        const response = await apiClient.post('/public/campaigns/track/proceed', {
            delivery_token: token,
        });
        safeStorageSet(storage, markerKey, '1');

        return {
            sent: true,
            alreadyRecorded: Boolean(response?.data?.data?.already_recorded),
        };
    } catch {
        return { sent: false, error: true };
    }
}
