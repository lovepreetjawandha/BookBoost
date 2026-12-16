<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import {
    ArcElement,
    BarElement,
    CategoryScale,
    Chart as ChartJS,
    Filler,
    Legend,
    LineElement,
    LinearScale,
    PointElement,
    Title,
    Tooltip,
} from 'chart.js';
import { Bar, Doughnut, Line } from 'vue-chartjs';
import {
    AlertCircle,
    Bell,
    Check,
    Download,
    Filter,
    FlaskConical,
    Mail,
    RefreshCw,
    RotateCcw,
    Search,
    Send,
    X,
} from 'lucide-vue-next';
import CampaignDeliveryFlowChart from '../../components/CampaignDeliveryFlowChart.vue';
import Pagination from '../../components/Pagination.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import { extractApiError } from '../../services/api';
import { useAdminStore } from '../../stores/admin';
import { useThemeStore } from '../../stores/theme';
import { useToastStore } from '../../stores/toast';
import {
    buildCampaignAnalyticsParams,
    buildDailyOutcomeChartData,
    buildEngagementShareChartData,
    buildEngagementTrendChartData,
    resolvePresetDates,
} from '../../utils/campaignAnalytics';
import { formatDisplayDate, getLocalTodayDateString } from '../../utils/formatters';

ChartJS.register(
    Title,
    Tooltip,
    Legend,
    LineElement,
    PointElement,
    CategoryScale,
    LinearScale,
    BarElement,
    ArcElement,
    Filler,
);

const adminStore = useAdminStore();
const themeStore = useThemeStore();
const toastStore = useToastStore();

const initialDates = resolvePresetDates('30d', getLocalTodayDateString());

const activePreset = ref('30d');
const filters = reactive({
    from: initialDates.from,
    to: initialDates.to,
    run_type: 'all',
    campaign_token: '',
});

const selectedCampaignToken = ref('');
const activePipelineKey = ref('');
const deliveryFilter = ref('all');
const deliverySearch = ref('');
const deliveryPage = ref(1);
const campaignPage = ref(1);
const notificationPage = ref(1);

const loadError = ref('');
const deliveriesError = ref('');
const exportingSummary = ref(false);
const exportingDeliveries = ref(false);
const markingNotificationToken = ref('');

// Run Test Batch modal state
const testModalOpen = ref(false);
const testMode = ref('emails'); // 'emails' | 'sample'
const testEmailsText = ref('');
const testSampleLimit = ref(5);
const testCampaignDate = ref(getLocalTodayDateString());
const testFormError = ref('');

let searchDebounceTimer = null;

const DELIVERY_FILTER_OPTIONS = [
    { key: 'all', label: 'All', type: 'all', value: '' },
    { key: 'sent', label: 'Sent', type: 'status', value: 'sent' },
    { key: 'pending', label: 'Pending', type: 'status', value: 'pending' },
    { key: 'failed', label: 'Failed', type: 'status', value: 'failed' },
    { key: 'opened', label: 'Opened', type: 'engagement', value: 'opened' },
    { key: 'clicked', label: 'Interested (Clicked)', type: 'engagement', value: 'clicked' },
    { key: 'proceeded', label: 'Proceeded', type: 'engagement', value: 'proceeded' },
    { key: 'ignored', label: 'Ignored', type: 'engagement', value: 'ignored' },
    { key: 'unsubscribed', label: 'Unsubscribed', type: 'engagement', value: 'unsubscribed' },
    { key: 'bounced', label: 'Bounced', type: 'engagement', value: 'bounced' },
];

const kpis = computed(() => adminStore.campaignAnalytics?.kpis ?? {});
const dailySeries = computed(() => adminStore.campaignAnalytics?.daily_series ?? []);
const pipelineTotals = computed(() => adminStore.campaignAnalytics?.pipeline ?? {});
const subscriberHealth = computed(() => adminStore.campaignAnalytics?.subscriber_health ?? {});

const selectedCampaign = computed(
    () =>
        adminStore.campaigns.find(
            (campaign) => campaign.public_token === selectedCampaignToken.value,
        ) ?? null,
);

const campaignOptions = computed(() => {
    const map = new Map();

    for (const item of dailySeries.value) {
        if (item.campaign_token) {
            map.set(item.campaign_token, {
                token: item.campaign_token,
                label: `${item.date} · ${item.run_type === 'test' ? 'Test' : 'Daily'} (${item.sent ?? 0} sent)`,
            });
        }
    }

    for (const campaign of adminStore.campaigns) {
        if (campaign.public_token && !map.has(campaign.public_token)) {
            map.set(campaign.public_token, {
                token: campaign.public_token,
                label: `${campaign.campaign_date} · ${campaign.run_type === 'test' ? 'Test' : 'Daily'} (${campaign.sent_count ?? 0} sent)`,
            });
        }
    }

    return Array.from(map.values());
});

const trendChartData = computed(() => buildEngagementTrendChartData(dailySeries.value));
const dailyOutcomeChartData = computed(() => buildDailyOutcomeChartData(dailySeries.value));
const engagementShareChartData = computed(() => buildEngagementShareChartData(kpis.value));

const chartPalette = computed(() =>
    themeStore.isDark
        ? {
              legend: '#CBD5E1',
              tick: '#94A3B8',
              grid: 'rgba(148, 163, 184, 0.16)',
          }
        : {
              legend: '#475569',
              tick: '#64748B',
              grid: '#F1F5F9',
          },
);

const lineChartOptions = computed(() => ({
    responsive: true,
    maintainAspectRatio: false,
    interaction: { mode: 'index', intersect: false },
    plugins: {
        legend: {
            position: 'bottom',
            labels: { boxWidth: 12, usePointStyle: true, color: chartPalette.value.legend },
        },
    },
    scales: {
        x: { grid: { display: false }, ticks: { color: chartPalette.value.tick, maxRotation: 0 } },
        y: {
            beginAtZero: true,
            grid: { color: chartPalette.value.grid },
            ticks: { color: chartPalette.value.tick, precision: 0 },
        },
    },
}));

const barChartOptions = computed(() => ({
    responsive: true,
    maintainAspectRatio: false,
    plugins: {
        legend: {
            position: 'bottom',
            labels: { boxWidth: 12, usePointStyle: true, color: chartPalette.value.legend },
        },
    },
    scales: {
        x: { stacked: true, grid: { display: false }, ticks: { color: chartPalette.value.tick, maxRotation: 0 } },
        y: {
            stacked: true,
            beginAtZero: true,
            grid: { color: chartPalette.value.grid },
            ticks: { color: chartPalette.value.tick, precision: 0 },
        },
    },
}));

const doughnutChartOptions = computed(() => ({
    responsive: true,
    maintainAspectRatio: false,
    cutout: '64%',
    plugins: {
        legend: {
            position: 'bottom',
            labels: { boxWidth: 12, usePointStyle: true, color: chartPalette.value.legend },
        },
    },
}));

function formatCount(value) {
    return Number(value ?? 0).toLocaleString();
}

function formatRate(value) {
    const num = Number(value ?? 0);
    return Number.isFinite(num) ? `${num.toFixed(1)}%` : '0.0%';
}

function applyPreset(preset) {
    activePreset.value = preset;
    if (preset === 'custom') {
        return;
    }

    const range = resolvePresetDates(preset, getLocalTodayDateString());
    filters.from = range.from;
    filters.to = range.to;
    refreshAnalyticsAndList();
}

function handleCustomDateChange() {
    activePreset.value = 'custom';
    refreshAnalyticsAndList();
}

function handleRunTypeChange() {
    campaignPage.value = 1;
    refreshAnalyticsAndList();
}

function handleCampaignSlicerChange() {
    if (filters.campaign_token) {
        selectedCampaignToken.value = filters.campaign_token;
        deliveryPage.value = 1;
        loadDeliveries(selectedCampaignToken.value, 1);
    }

    loadAnalytics();
}

async function loadAnalytics() {
    loadError.value = '';

    try {
        await adminStore.fetchCampaignAnalytics(filters);
    } catch (error) {
        loadError.value = extractApiError(error, 'Unable to load campaign analytics right now.');
    }
}

async function loadCampaignList(page = campaignPage.value) {
    campaignPage.value = page;

    try {
        const list = await adminStore.fetchCampaigns({
            page,
            per_page: 10,
            run_type: filters.run_type,
        });

        if (!selectedCampaignToken.value && list.length > 0) {
            selectedCampaignToken.value = list[0].public_token;
            await loadDeliveries(selectedCampaignToken.value, 1);
        } else if (
            selectedCampaignToken.value &&
            !list.some((item) => item.public_token === selectedCampaignToken.value) &&
            list.length > 0 &&
            !filters.campaign_token
        ) {
            selectedCampaignToken.value = list[0].public_token;
            await loadDeliveries(selectedCampaignToken.value, 1);
        }
    } catch (error) {
        loadError.value = extractApiError(error, 'Unable to load campaign runs right now.');
    }
}

async function loadDeliveries(campaignToken = selectedCampaignToken.value, page = deliveryPage.value) {
    if (!campaignToken) {
        adminStore.campaignDeliveries = [];
        adminStore.campaignDeliveriesMeta = null;
        return;
    }

    deliveriesError.value = '';
    deliveryPage.value = page;

    const activeOption =
        DELIVERY_FILTER_OPTIONS.find((opt) => opt.key === deliveryFilter.value) ??
        DELIVERY_FILTER_OPTIONS[0];

    try {
        await adminStore.fetchCampaignDeliveries(campaignToken, {
            page,
            per_page: 12,
            status: activeOption.type === 'status' ? activeOption.value : '',
            engagement: activeOption.type === 'engagement' ? activeOption.value : '',
            search: deliverySearch.value,
        });
    } catch (error) {
        deliveriesError.value = extractApiError(error, 'Unable to load campaign deliveries.');
    }
}

async function loadNotifications(page = notificationPage.value) {
    notificationPage.value = page;

    try {
        await adminStore.fetchNotifications({ page, per_page: 4 });
    } catch {
        // Non-blocking strip.
    }
}

async function refreshAnalyticsAndList() {
    await Promise.all([
        loadAnalytics(),
        loadCampaignList(1),
        loadNotifications(notificationPage.value),
    ]);
}

function selectCampaignRow(campaign) {
    if (!campaign?.public_token) {
        return;
    }

    selectedCampaignToken.value = campaign.public_token;
    deliveryPage.value = 1;
    loadDeliveries(campaign.public_token, 1);
}

function handleFlowStageSelect(stage) {
    if (!stage) {
        return;
    }

    if (activePipelineKey.value === stage.key) {
        activePipelineKey.value = '';
        deliveryFilter.value = 'all';
    } else {
        activePipelineKey.value = stage.key;
        deliveryFilter.value = stage.key === 'eligible' ? 'all' : stage.key;
    }

    if (!selectedCampaignToken.value && adminStore.campaigns.length > 0) {
        selectedCampaignToken.value = adminStore.campaigns[0].public_token;
    }

    deliveryPage.value = 1;
    loadDeliveries(selectedCampaignToken.value, 1);
}

function selectDeliveryFilterPill(key) {
    deliveryFilter.value = key;
    activePipelineKey.value = key === 'all' ? '' : key;
    deliveryPage.value = 1;
    loadDeliveries(selectedCampaignToken.value, 1);
}

watch(deliverySearch, () => {
    if (searchDebounceTimer) {
        clearTimeout(searchDebounceTimer);
    }

    searchDebounceTimer = setTimeout(() => {
        deliveryPage.value = 1;
        loadDeliveries(selectedCampaignToken.value, 1);
    }, 300);
});

async function handleExportSummary() {
    exportingSummary.value = true;

    try {
        const params = buildCampaignAnalyticsParams(filters);
        const filename = `campaign-summary-${getLocalTodayDateString()}.csv`;
        await adminStore.downloadCampaignCsv('/admin/campaigns/export/summary', filename, params);
        toastStore.success('Campaign summary CSV downloaded.', 'Export ready');
    } catch (error) {
        toastStore.error(extractApiError(error, 'Failed to export campaign summary CSV.'));
    } finally {
        exportingSummary.value = false;
    }
}

async function handleExportDeliveries(campaignToken = selectedCampaignToken.value) {
    if (!campaignToken) {
        return;
    }

    exportingDeliveries.value = true;

    try {
        const activeOption =
            DELIVERY_FILTER_OPTIONS.find((opt) => opt.key === deliveryFilter.value) ??
            DELIVERY_FILTER_OPTIONS[0];
        const params = {};
        if (activeOption.type === 'status' && activeOption.value) {
            params.status = activeOption.value;
        }
        if (activeOption.type === 'engagement' && activeOption.value) {
            params.engagement = activeOption.value;
        }
        if (deliverySearch.value.trim()) {
            params.search = deliverySearch.value.trim();
        }

        await adminStore.downloadCampaignCsv(
            `/admin/campaigns/${encodeURIComponent(campaignToken)}/export/deliveries`,
            `campaign-deliveries-${campaignToken}.csv`,
            params,
        );
        toastStore.success('Delivery breakdown CSV downloaded.', 'Export ready');
    } catch (error) {
        toastStore.error(extractApiError(error, 'Failed to export delivery CSV.'));
    } finally {
        exportingDeliveries.value = false;
    }
}

async function handleRetryFailed(campaignToken = selectedCampaignToken.value) {
    if (!campaignToken || adminStore.campaignRetryLoading) {
        return;
    }

    try {
        const result = await adminStore.retryFailedCampaignDeliveries(campaignToken);
        const count = Number(result?.requeued_count ?? 0);
        toastStore.success(
            count > 0
                ? `Re-queued ${count} failed ${count === 1 ? 'delivery' : 'deliveries'} onto the campaigns queue.`
                : 'No failed deliveries remain to retry for this campaign.',
            'Retry queued',
        );
        await Promise.all([
            loadAnalytics(),
            loadDeliveries(campaignToken, deliveryPage.value),
        ]);
    } catch (error) {
        toastStore.error(extractApiError(error, 'Unable to retry failed deliveries.'));
    }
}

async function handleMarkNotificationRead(notification) {
    if (!notification?.public_token || notification.read_at) {
        return;
    }

    markingNotificationToken.value = notification.public_token;

    try {
        await adminStore.markNotificationRead(notification.public_token);
    } catch (error) {
        toastStore.error(extractApiError(error, 'Could not mark notification as read.'));
    } finally {
        markingNotificationToken.value = '';
    }
}

function openTestModal() {
    testFormError.value = '';
    testCampaignDate.value = getLocalTodayDateString();
    testModalOpen.value = true;
}

function closeTestModal() {
    if (adminStore.campaignRunLoading) {
        return;
    }

    testModalOpen.value = false;
}

function parseTestEmails(raw) {
    return raw
        .split(/[\s,;]+/)
        .map((email) => email.trim())
        .filter((email) => email.length > 0);
}

async function submitTestBatch() {
    testFormError.value = '';

    const payload = {
        run_type: 'test',
        date: testCampaignDate.value || getLocalTodayDateString(),
    };

    if (testMode.value === 'emails') {
        const emails = parseTestEmails(testEmailsText.value);
        if (emails.length === 0) {
            testFormError.value = 'Enter at least one valid email address (comma or newline separated).';
            return;
        }
        if (emails.length > 25) {
            testFormError.value = 'A test batch can include at most 25 recipient email addresses.';
            return;
        }
        const invalid = emails.find((email) => !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email));
        if (invalid) {
            testFormError.value = `Invalid email address: ${invalid}`;
            return;
        }
        payload.test_emails = emails;
    } else {
        const limit = Number(testSampleLimit.value);
        if (!Number.isInteger(limit) || limit < 1 || limit > 25) {
            testFormError.value = 'Sample limit must be a whole number between 1 and 25.';
            return;
        }
        payload.limit = limit;
    }

    try {
        const created = await adminStore.runTestCampaign(payload);
        testModalOpen.value = false;
        testEmailsText.value = '';

        toastStore.success(
            `Isolated test batch queued for ${created?.total_eligible ?? 0} recipient(s). Tonight's scheduled 00:00 run remains untouched.`,
            'Test batch dispatched',
        );

        if (created?.public_token) {
            selectedCampaignToken.value = created.public_token;
        }

        await Promise.all([
            loadAnalytics(),
            loadCampaignList(1),
            loadDeliveries(selectedCampaignToken.value, 1),
            loadNotifications(),
        ]);
    } catch (error) {
        testFormError.value = extractApiError(error, 'Failed to launch test batch.');
    }
}

onMounted(() => {
    refreshAnalyticsAndList();
});

onBeforeUnmount(() => {
    if (searchDebounceTimer) {
        clearTimeout(searchDebounceTimer);
    }
});
</script>

<template>
    <section class="mx-auto max-w-6xl px-4 py-12 sm:px-6 lg:px-8">
        <!-- Header -->
        <div class="flex flex-col justify-between gap-6 border-b border-slate-200 pb-8 md:flex-row md:items-end">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                    Campaign Intelligence &amp; Delivery Queue
                </p>
                <h1 class="mt-1 font-serif text-3xl font-medium text-[#0F172A] sm:text-4xl">
                    Promotional campaigns
                </h1>
                <p class="mt-2 max-w-2xl text-sm text-[#475569]">
                    Monitor the midnight Redis email dispatch, inspect reader funnel conversion from open to downstream book inquiry, and launch isolated test batches.
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <button
                    type="button"
                    :disabled="exportingSummary"
                    class="inline-flex items-center gap-2 rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#0F172A] transition hover:bg-slate-50 disabled:opacity-60"
                    @click="handleExportSummary"
                >
                    <Download class="h-4 w-4 text-[#475569]" :stroke-width="1.5" />
                    <span>{{ exportingSummary ? 'Exporting...' : 'Export Summary CSV' }}</span>
                </button>
                <button
                    type="button"
                    class="inline-flex items-center gap-2 rounded-md bg-[#3B499B] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E]"
                    @click="openTestModal"
                >
                    <FlaskConical class="h-4 w-4" :stroke-width="1.5" />
                    <span>Run Test Batch</span>
                </button>
            </div>
        </div>

        <!-- Post-Run Notifications Feed -->
        <div
            v-if="adminStore.notifications.length > 0"
            class="mt-6 rounded-lg border border-slate-200 bg-[#F8FAFC] p-4 sm:p-5"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <Bell class="h-4 w-4 text-[#3B499B]" :stroke-width="1.5" />
                    <h2 class="text-sm font-semibold text-[#0F172A]">
                        Post-Run Campaign Alerts
                    </h2>
                    <span
                        v-if="adminStore.notificationsUnreadCount > 0"
                        class="inline-flex items-center rounded-full border border-[#3B499B]/25 bg-[#3B499B]/10 px-2 py-0.5 text-xs font-semibold text-[#3B499B] tabular-nums"
                    >
                        {{ adminStore.notificationsUnreadCount }} unread
                    </span>
                </div>
                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 text-xs font-medium text-[#475569] transition hover:text-[#0F172A]"
                    @click="loadNotifications(notificationPage)"
                >
                    <RefreshCw class="h-3.5 w-3.5" :stroke-width="1.5" />
                    <span>Refresh</span>
                </button>
            </div>

            <ul class="mt-3 divide-y divide-slate-200/80 rounded-md border border-slate-200 bg-white">
                <li
                    v-for="item in adminStore.notifications"
                    :key="item.public_token"
                    class="flex flex-col justify-between gap-3 px-4 py-3 sm:flex-row sm:items-center"
                >
                    <div class="min-w-0">
                        <div class="flex items-center gap-2">
                            <span
                                v-if="!item.read_at"
                                class="h-2 w-2 shrink-0 rounded-full bg-[#3B499B]"
                                aria-label="Unread notification"
                            />
                            <p class="truncate text-sm font-medium text-[#0F172A]">
                                {{ item.title }}
                            </p>
                            <span class="hidden text-xs text-[#64748B] tabular-nums sm:inline">
                                {{ formatDisplayDate(item.created_at) }}
                            </span>
                        </div>
                        <p class="mt-0.5 text-xs text-[#475569]">
                            {{ item.message }}
                        </p>
                    </div>

                    <button
                        v-if="!item.read_at"
                        type="button"
                        :disabled="markingNotificationToken === item.public_token"
                        class="inline-flex shrink-0 items-center gap-1.5 self-start rounded-md border border-slate-200 bg-white px-3 py-1 text-xs font-medium text-[#0F172A] transition hover:bg-slate-50 disabled:opacity-50 sm:self-center"
                        @click="handleMarkNotificationRead(item)"
                    >
                        <Check class="h-3.5 w-3.5 text-[#059669]" :stroke-width="1.5" />
                        <span>Mark read</span>
                    </button>
                    <span
                        v-else
                        class="shrink-0 text-xs text-[#64748B]"
                    >
                        Read
                    </span>
                </li>
            </ul>

            <Pagination
                class="mt-4 pt-4"
                :meta="adminStore.notificationsMeta"
                @page-change="loadNotifications"
            />
        </div>

        <!-- Power BI Slicer Bar -->
        <div class="mt-6 rounded-lg border border-slate-200 bg-white p-4 sm:p-5">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="mr-1 inline-flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                        <Filter class="h-3.5 w-3.5" :stroke-width="1.5" />
                        Range
                    </span>
                    <button
                        v-for="preset in ['7d', '30d', '90d']"
                        :key="preset"
                        type="button"
                        class="rounded-md border px-3 py-1.5 text-xs font-medium uppercase transition"
                        :class="
                            activePreset === preset
                                ? 'border-[#3B499B] bg-[#3B499B] text-white'
                                : 'border-slate-200 bg-white text-[#475569] hover:bg-slate-50 hover:text-[#0F172A]'
                        "
                        @click="applyPreset(preset)"
                    >
                        Last {{ preset }}
                    </button>
                </div>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <label for="slicer-from" class="block text-[11px] font-semibold uppercase tracking-wider text-[#64748B]">
                            From
                        </label>
                        <input
                            id="slicer-from"
                            v-model="filters.from"
                            type="date"
                            class="mt-1 w-full rounded-md border border-slate-200 bg-white px-2.5 py-1.5 text-xs text-[#0F172A] focus:border-[#3B499B] focus:outline-none"
                            @change="handleCustomDateChange"
                        />
                    </div>
                    <div>
                        <label for="slicer-to" class="block text-[11px] font-semibold uppercase tracking-wider text-[#64748B]">
                            To
                        </label>
                        <input
                            id="slicer-to"
                            v-model="filters.to"
                            type="date"
                            class="mt-1 w-full rounded-md border border-slate-200 bg-white px-2.5 py-1.5 text-xs text-[#0F172A] focus:border-[#3B499B] focus:outline-none"
                            @change="handleCustomDateChange"
                        />
                    </div>
                    <div>
                        <label for="slicer-run-type" class="block text-[11px] font-semibold uppercase tracking-wider text-[#64748B]">
                            Run Type
                        </label>
                        <select
                            id="slicer-run-type"
                            v-model="filters.run_type"
                            class="mt-1 w-full rounded-md border border-slate-200 bg-white px-2.5 py-1.5 text-xs text-[#0F172A] focus:border-[#3B499B] focus:outline-none"
                            @change="handleRunTypeChange"
                        >
                            <option value="all">All runs</option>
                            <option value="daily">Daily Midnight</option>
                            <option value="test">Test Batches</option>
                        </select>
                    </div>
                    <div>
                        <label for="slicer-campaign" class="block text-[11px] font-semibold uppercase tracking-wider text-[#64748B]">
                            Campaign
                        </label>
                        <select
                            id="slicer-campaign"
                            v-model="filters.campaign_token"
                            class="mt-1 w-full rounded-md border border-slate-200 bg-white px-2.5 py-1.5 text-xs text-[#0F172A] focus:border-[#3B499B] focus:outline-none"
                            @change="handleCampaignSlicerChange"
                        >
                            <option value="">All in range</option>
                            <option
                                v-for="option in campaignOptions"
                                :key="option.token"
                                :value="option.token"
                            >
                                {{ option.label }}
                            </option>
                        </select>
                    </div>
                </div>
            </div>
        </div>

        <!-- Error State -->
        <div
            v-if="loadError"
            class="mt-6 flex flex-col items-start justify-between gap-4 rounded-lg border border-rose-200 bg-rose-50/70 p-5 sm:flex-row sm:items-center"
            role="alert"
        >
            <div class="flex items-start gap-3">
                <AlertCircle class="mt-0.5 h-5 w-5 shrink-0 text-rose-600" :stroke-width="1.5" />
                <p class="text-sm text-rose-800">{{ loadError }}</p>
            </div>
            <button
                type="button"
                class="rounded-md border border-rose-200 bg-white px-4 py-2 text-sm font-medium text-[#0F172A] transition hover:bg-slate-50"
                @click="refreshAnalyticsAndList"
            >
                Retry
            </button>
        </div>

        <!-- KPI Strip (6 Cards) -->
        <div class="mt-6 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
            <div class="rounded-lg border border-slate-200 bg-white p-4">
                <p class="text-[11px] font-semibold uppercase tracking-wider text-[#64748B]">
                    Sent &amp; Delivery
                </p>
                <p class="mt-2 font-serif text-2xl font-medium text-[#0F172A] tabular-nums">
                    {{ formatRate(kpis.delivery_rate) }}
                </p>
                <p class="mt-1 text-xs text-[#475569] tabular-nums">
                    {{ formatCount(kpis.sent_count) }} / {{ formatCount(kpis.total_eligible) }} sent
                </p>
            </div>

            <div class="rounded-lg border border-slate-200 bg-white p-4">
                <p class="text-[11px] font-semibold uppercase tracking-wider text-[#64748B]">
                    Open Rate
                </p>
                <p class="mt-2 font-serif text-2xl font-medium text-[#059669] tabular-nums">
                    {{ formatRate(kpis.open_rate) }}
                </p>
                <p class="mt-1 text-xs text-[#475569] tabular-nums">
                    {{ formatCount(kpis.opened_count) }} readers opened
                </p>
            </div>

            <div class="rounded-lg border border-slate-200 bg-white p-4">
                <p class="text-[11px] font-semibold uppercase tracking-wider text-[#64748B]">
                    Interested (Click)
                </p>
                <p class="mt-2 font-serif text-2xl font-medium text-[#3B499B] tabular-nums">
                    {{ formatRate(kpis.click_rate) }}
                </p>
                <p class="mt-1 text-xs text-[#475569] tabular-nums">
                    {{ formatCount(kpis.clicked_count) }} clicked CTA
                </p>
            </div>

            <div class="rounded-lg border border-slate-200 bg-white p-4">
                <p class="text-[11px] font-semibold uppercase tracking-wider text-[#64748B]">
                    Proceeded Rate
                </p>
                <p class="mt-2 font-serif text-2xl font-medium text-[#0F172A] tabular-nums">
                    {{ formatRate(kpis.proceed_rate) }}
                </p>
                <p class="mt-1 text-xs text-[#475569] tabular-nums">
                    {{ formatCount(kpis.proceeded_count) }} viewed book / inquired
                </p>
            </div>

            <div class="rounded-lg border border-slate-200 bg-white p-4">
                <p class="text-[11px] font-semibold uppercase tracking-wider text-[#64748B]">
                    Ignored Rate
                </p>
                <p class="mt-2 font-serif text-2xl font-medium text-[#475569] tabular-nums">
                    {{ formatRate(kpis.ignored_rate) }}
                </p>
                <p class="mt-1 text-xs text-[#475569] tabular-nums">
                    {{ formatCount(kpis.ignored_count) }} unopened
                </p>
            </div>

            <div class="rounded-lg border border-slate-200 bg-white p-4">
                <p class="text-[11px] font-semibold uppercase tracking-wider text-[#64748B]">
                    Opt-Out / Bounced
                </p>
                <p class="mt-2 font-serif text-2xl font-medium text-rose-700 tabular-nums">
                    {{ formatRate(kpis.unsubscribe_rate) }}
                </p>
                <p class="mt-1 text-xs text-[#475569] tabular-nums">
                    {{ formatCount(kpis.unsubscribed_count) }} unsub · {{ formatCount(kpis.bounced_count) }} bounced
                </p>
            </div>
        </div>

        <!-- Subscriber Pool Health Strip -->
        <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-slate-200 bg-[#F8FAFC] px-4 py-3 text-xs text-[#475569]">
            <div class="flex items-center gap-2 font-medium text-[#0F172A]">
                <Mail class="h-4 w-4 text-[#3B499B]" :stroke-width="1.5" />
                <span>Subscriber Pool Health</span>
            </div>
            <div class="flex flex-wrap items-center gap-4 tabular-nums">
                <span>
                    <strong class="font-semibold text-[#059669]">{{ formatCount(subscriberHealth.subscribed) }}</strong> subscribed
                </span>
                <span>
                    <strong class="font-semibold text-[#475569]">{{ formatCount(subscriberHealth.unsubscribed) }}</strong> unsubscribed
                </span>
                <span>
                    <strong class="font-semibold text-rose-700">{{ formatCount(subscriberHealth.bounced) }}</strong> bounced
                </span>
                <span class="text-[#64748B]">
                    ({{ formatCount(subscriberHealth.total) }} total records)
                </span>
            </div>
        </div>

        <!-- Delivery Pipeline Flow Chart -->
        <div class="mt-6">
            <CampaignDeliveryFlowChart
                :pipeline="pipelineTotals"
                :active-filter-key="activePipelineKey"
                :disabled="adminStore.campaignAnalyticsLoading"
                @select-stage="handleFlowStageSelect"
            />
        </div>

        <!-- Chart.js Analytical Visualizations -->
        <div class="mt-6 grid grid-cols-1 gap-6 lg:grid-cols-12">
            <!-- Line Chart: Engagement Trend -->
            <div class="min-w-0 rounded-lg border border-slate-200 bg-white p-5 lg:col-span-6">
                <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                    Daily Trajectory
                </p>
                <h2 class="mt-0.5 font-serif text-lg font-medium text-[#0F172A]">
                    Campaign engagement trend
                </h2>
                <div class="relative mt-4 h-64 w-full min-w-0 overflow-hidden">
                    <Line
                        v-if="trendChartData.labels.length > 0"
                        :data="trendChartData"
                        :options="lineChartOptions"
                    />
                    <div
                        v-else
                        class="flex h-full items-center justify-center rounded-md border border-dashed border-slate-200 bg-[#F8FAFC] px-4 text-center text-xs text-[#64748B]"
                    >
                        No campaign series data in the selected date window.
                    </div>
                </div>
            </div>

            <!-- Bar Chart: Daily Delivery Outcomes -->
            <div class="min-w-0 rounded-lg border border-slate-200 bg-white p-5 lg:col-span-3">
                <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                    Queue Health
                </p>
                <h2 class="mt-0.5 font-serif text-lg font-medium text-[#0F172A]">
                    Daily delivery outcomes
                </h2>
                <div class="relative mt-4 h-64 w-full min-w-0 overflow-hidden">
                    <Bar
                        v-if="dailyOutcomeChartData.labels.length > 0"
                        :data="dailyOutcomeChartData"
                        :options="barChartOptions"
                    />
                    <div
                        v-else
                        class="flex h-full items-center justify-center rounded-md border border-dashed border-slate-200 bg-[#F8FAFC] px-4 text-center text-xs text-[#64748B]"
                    >
                        No delivery bars in range.
                    </div>
                </div>
            </div>

            <!-- Doughnut Chart: Engagement Share -->
            <div class="min-w-0 rounded-lg border border-slate-200 bg-white p-5 lg:col-span-3">
                <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                    Audience Response
                </p>
                <h2 class="mt-0.5 font-serif text-lg font-medium text-[#0F172A]">
                    Engagement share
                </h2>
                <div class="relative mt-4 h-64 w-full min-w-0 overflow-hidden">
                    <Doughnut
                        v-if="(kpis.opened_count || 0) + (kpis.ignored_count || 0) + (kpis.unsubscribed_count || 0) > 0"
                        :data="engagementShareChartData"
                        :options="doughnutChartOptions"
                    />
                    <div
                        v-else
                        class="flex h-full items-center justify-center rounded-md border border-dashed border-slate-200 bg-[#F8FAFC] px-4 text-center text-xs text-[#64748B]"
                    >
                        Awaiting sent deliveries.
                    </div>
                </div>
            </div>
        </div>

        <!-- Campaign Run Log -->
        <div class="mt-8 rounded-lg border border-slate-200 bg-white">
            <div class="flex flex-col justify-between gap-3 border-b border-slate-200 px-5 py-4 sm:flex-row sm:items-center">
                <div>
                    <h2 class="font-serif text-xl font-medium text-[#0F172A]">
                        Campaign run log
                    </h2>
                    <p class="text-xs text-[#64748B]">
                        Select any campaign run to inspect per-reader delivery status, retry failed jobs, or export CSV.
                    </p>
                </div>
            </div>

            <div v-if="adminStore.campaignsLoading" class="p-6 space-y-3 animate-pulse">
                <div v-for="n in 4" :key="n" class="h-10 rounded bg-slate-100" />
            </div>

            <div v-else-if="adminStore.campaigns.length === 0" class="px-6 py-12 text-center">
                <Send class="mx-auto h-7 w-7 text-slate-400" :stroke-width="1.5" />
                <p class="mt-2.5 text-sm font-medium text-[#0F172A]">
                    No campaigns recorded yet
                </p>
                <p class="mt-1 text-xs text-[#64748B]">
                    Launch a test batch or wait for tonight's midnight schedule to view delivery logs.
                </p>
            </div>

            <template v-else>
                <!-- Desktop Table -->
                <div class="hidden lg:block">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-slate-200 text-left">
                            <thead class="bg-[#F8FAFC]">
                                <tr>
                                    <th scope="col" class="px-4 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                        Date
                                    </th>
                                    <th scope="col" class="px-3 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                        Type
                                    </th>
                                    <th scope="col" class="px-3 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                        Status
                                    </th>
                                    <th scope="col" class="px-3 py-3 text-right text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                        Eligible
                                    </th>
                                    <th scope="col" class="px-3 py-3 text-right text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                        Sent
                                    </th>
                                    <th scope="col" class="px-3 py-3 text-right text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                        Failed
                                    </th>
                                    <th scope="col" class="px-3 py-3 text-right text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                        Opened
                                    </th>
                                    <th scope="col" class="px-3 py-3 text-right text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                        Clicked
                                    </th>
                                    <th scope="col" class="px-3 py-3 text-right text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                        Proceeded
                                    </th>
                                    <th scope="col" class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr
                                    v-for="campaign in adminStore.campaigns"
                                    :key="campaign.public_token"
                                    class="cursor-pointer transition hover:bg-slate-50/80"
                                    :class="
                                        selectedCampaignToken === campaign.public_token
                                            ? 'bg-[#3B499B]/[0.04]'
                                            : ''
                                    "
                                    @click="selectCampaignRow(campaign)"
                                >
                                    <td class="whitespace-nowrap px-4 py-3.5 text-sm font-medium text-[#0F172A] tabular-nums">
                                        {{ formatDisplayDate(campaign.campaign_date) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-3.5">
                                        <StatusBadge :status="campaign.run_type" />
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-3.5">
                                        <StatusBadge :status="campaign.status" />
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-3.5 text-right text-sm text-[#0F172A] tabular-nums">
                                        {{ formatCount(campaign.total_eligible) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-3.5 text-right text-sm font-medium text-[#059669] tabular-nums">
                                        {{ formatCount(campaign.sent_count) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-3.5 text-right text-sm tabular-nums" :class="campaign.failed_count > 0 ? 'font-medium text-rose-700' : 'text-[#64748B]'">
                                        {{ formatCount(campaign.failed_count) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-3.5 text-right text-sm text-[#0F172A] tabular-nums">
                                        {{ formatCount(campaign.opened_count) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-3.5 text-right text-sm text-[#3B499B] tabular-nums">
                                        {{ formatCount(campaign.clicked_count) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-3.5 text-right text-sm text-[#0F172A] tabular-nums">
                                        {{ formatCount(campaign.proceeded_count) }}
                                    </td>
                                    <td class="whitespace-nowrap px-4 py-3.5 text-right" @click.stop>
                                        <div class="inline-flex items-center gap-2">
                                            <button
                                                v-if="campaign.failed_count > 0"
                                                type="button"
                                                :disabled="adminStore.campaignRetryLoading"
                                                class="inline-flex items-center gap-1 rounded-md border border-amber-200 bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-800 transition hover:bg-amber-100 disabled:opacity-50"
                                                @click="handleRetryFailed(campaign.public_token)"
                                            >
                                                <RotateCcw class="h-3 w-3" :stroke-width="1.5" />
                                                <span>Retry Failed</span>
                                            </button>
                                            <button
                                                type="button"
                                                :disabled="exportingDeliveries"
                                                class="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-2.5 py-1 text-xs font-medium text-[#0F172A] transition hover:bg-slate-50"
                                                @click="handleExportDeliveries(campaign.public_token)"
                                            >
                                                <Download class="h-3 w-3" :stroke-width="1.5" />
                                                <span>CSV</span>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Mobile / Tablet Campaign Cards -->
                <div class="divide-y divide-slate-100 lg:hidden">
                    <article
                        v-for="campaign in adminStore.campaigns"
                        :key="campaign.public_token"
                        class="p-4 transition"
                        :class="selectedCampaignToken === campaign.public_token ? 'bg-[#3B499B]/[0.04]' : 'bg-white'"
                        @click="selectCampaignRow(campaign)"
                    >
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <p class="text-sm font-medium text-[#0F172A] tabular-nums">
                                    {{ formatDisplayDate(campaign.campaign_date) }}
                                </p>
                                <div class="mt-1.5 flex flex-wrap items-center gap-1.5">
                                    <StatusBadge :status="campaign.run_type" />
                                    <StatusBadge :status="campaign.status" />
                                </div>
                            </div>
                            <div class="flex items-center gap-2" @click.stop>
                                <button
                                    v-if="campaign.failed_count > 0"
                                    type="button"
                                    :disabled="adminStore.campaignRetryLoading"
                                    class="inline-flex items-center gap-1 rounded-md border border-amber-200 bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-800"
                                    @click="handleRetryFailed(campaign.public_token)"
                                >
                                    <RotateCcw class="h-3 w-3" :stroke-width="1.5" />
                                    <span>Retry Failed</span>
                                </button>
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-2.5 py-1 text-xs font-medium text-[#0F172A]"
                                    @click="handleExportDeliveries(campaign.public_token)"
                                >
                                    <Download class="h-3 w-3" :stroke-width="1.5" />
                                    <span>CSV</span>
                                </button>
                            </div>
                        </div>

                        <div class="mt-3 grid grid-cols-3 gap-2 border-t border-slate-100 pt-3 text-xs tabular-nums">
                            <div>
                                <span class="text-[#64748B]">Sent:</span>
                                <span class="ml-1 font-medium text-[#059669]">{{ formatCount(campaign.sent_count) }}</span>
                            </div>
                            <div>
                                <span class="text-[#64748B]">Opened:</span>
                                <span class="ml-1 font-medium text-[#0F172A]">{{ formatCount(campaign.opened_count) }}</span>
                            </div>
                            <div>
                                <span class="text-[#64748B]">Proceeded:</span>
                                <span class="ml-1 font-medium text-[#0F172A]">{{ formatCount(campaign.proceeded_count) }}</span>
                            </div>
                        </div>
                    </article>
                </div>

                <div class="px-5 pb-5">
                    <Pagination
                        :meta="adminStore.campaignsMeta"
                        @page-change="loadCampaignList"
                    />
                </div>
            </template>
        </div>

        <!-- Per-Reader Deliveries & Engagement Drill-Down Table -->
        <div class="mt-8 rounded-lg border border-slate-200 bg-white">
            <div class="flex flex-col justify-between gap-4 border-b border-slate-200 px-5 py-4 lg:flex-row lg:items-center">
                <div>
                    <h2 class="font-serif text-xl font-medium text-[#0F172A]">
                        Per-reader deliveries &amp; engagement
                    </h2>
                    <p class="mt-0.5 text-xs text-[#64748B]">
                        <template v-if="selectedCampaign">
                            Inspecting {{ selectedCampaign.run_type === 'test' ? 'Test Batch' : 'Daily Run' }} on
                            <span class="font-medium text-[#0F172A] tabular-nums">{{ formatDisplayDate(selectedCampaign.campaign_date) }}</span>
                            ({{ selectedCampaign.public_token }})
                        </template>
                        <template v-else>
                            Select a campaign above to inspect individual recipient outcomes.
                        </template>
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <div class="relative w-full sm:w-64">
                        <Search
                            class="pointer-events-none absolute left-3 top-2.5 h-3.5 w-3.5 text-[#64748B]"
                            :stroke-width="1.5"
                        />
                        <input
                            v-model="deliverySearch"
                            type="text"
                            placeholder="Search recipient email..."
                            class="w-full rounded-md border border-slate-200 bg-white py-1.5 pl-8 pr-8 text-xs text-[#0F172A] placeholder:text-[#64748B] focus:border-[#3B499B] focus:outline-none"
                        />
                        <button
                            v-if="deliverySearch"
                            type="button"
                            aria-label="Clear delivery search"
                            class="absolute right-2 top-2 text-[#64748B] hover:text-[#0F172A]"
                            @click="deliverySearch = ''"
                        >
                            <X class="h-3.5 w-3.5" :stroke-width="1.5" />
                        </button>
                    </div>

                    <button
                        v-if="selectedCampaign && selectedCampaign.failed_count > 0"
                        type="button"
                        :disabled="adminStore.campaignRetryLoading"
                        class="inline-flex items-center gap-1.5 rounded-md border border-amber-200 bg-amber-50 px-3 py-1.5 text-xs font-medium text-amber-800 transition hover:bg-amber-100 disabled:opacity-50"
                        @click="handleRetryFailed(selectedCampaign.public_token)"
                    >
                        <RotateCcw class="h-3.5 w-3.5" :stroke-width="1.5" />
                        <span>Retry Failed ({{ selectedCampaign.failed_count }})</span>
                    </button>

                    <button
                        v-if="selectedCampaignToken"
                        type="button"
                        :disabled="exportingDeliveries"
                        class="inline-flex items-center gap-1.5 rounded-md border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-[#0F172A] transition hover:bg-slate-50"
                        @click="handleExportDeliveries(selectedCampaignToken)"
                    >
                        <Download class="h-3.5 w-3.5 text-[#475569]" :stroke-width="1.5" />
                        <span>Export Deliveries CSV</span>
                    </button>
                </div>
            </div>

            <!-- Drill-Down Filter Pills -->
            <div class="flex flex-wrap items-center gap-1.5 border-b border-slate-100 bg-[#F8FAFC] px-5 py-3">
                <button
                    v-for="option in DELIVERY_FILTER_OPTIONS"
                    :key="option.key"
                    type="button"
                    class="rounded-full border px-3 py-1 text-xs font-medium transition"
                    :class="
                        deliveryFilter === option.key
                            ? 'border-[#3B499B] bg-[#3B499B] text-white'
                            : 'border-slate-200 bg-white text-[#475569] hover:border-slate-300 hover:text-[#0F172A]'
                    "
                    @click="selectDeliveryFilterPill(option.key)"
                >
                    {{ option.label }}
                </button>
            </div>

            <div v-if="adminStore.campaignDeliveriesLoading" class="p-6 space-y-3 animate-pulse">
                <div v-for="n in 5" :key="n" class="h-9 rounded bg-slate-100" />
            </div>

            <div v-else-if="deliveriesError" class="p-6 text-sm text-rose-700" role="alert">
                {{ deliveriesError }}
            </div>

            <div v-else-if="adminStore.campaignDeliveries.length === 0" class="px-6 py-12 text-center">
                <p class="text-sm font-medium text-[#0F172A]">
                    No matching delivery records
                </p>
                <p class="mt-1 text-xs text-[#64748B]">
                    Try switching the engagement filter pill or clearing the recipient search.
                </p>
            </div>

            <template v-else>
                <!-- Desktop Table -->
                <div class="hidden lg:block">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-slate-200 text-left">
                            <thead class="bg-[#F8FAFC]">
                                <tr>
                                    <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                        Recipient
                                    </th>
                                    <th scope="col" class="px-3 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                        Delivery
                                    </th>
                                    <th scope="col" class="px-3 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                        Subscriber
                                    </th>
                                    <th scope="col" class="px-3 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                        Opened
                                    </th>
                                    <th scope="col" class="px-3 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                        Clicked
                                    </th>
                                    <th scope="col" class="px-3 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                        Proceeded
                                    </th>
                                    <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                        Notes / Outcome
                                    </th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr
                                    v-for="row in adminStore.campaignDeliveries"
                                    :key="row.public_token"
                                    class="hover:bg-slate-50/60"
                                >
                                    <td class="px-5 py-3.5 text-sm font-medium text-[#0F172A]">
                                        {{ row.recipient_email }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-3.5">
                                        <StatusBadge :status="row.status" />
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-3.5">
                                        <StatusBadge
                                            v-if="row.subscriber_status"
                                            :status="row.subscriber_status"
                                        />
                                        <span v-else class="text-xs text-[#64748B]">—</span>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-3.5 text-xs text-[#475569] tabular-nums">
                                        {{ row.opened_at ? `${formatDisplayDate(row.opened_at)} (${row.open_count})` : '—' }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-3.5 text-xs text-[#475569] tabular-nums">
                                        {{ row.clicked_at ? `${formatDisplayDate(row.clicked_at)} (${row.click_count})` : '—' }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-3.5 text-xs text-[#0F172A] tabular-nums">
                                        {{ row.proceeded_at ? formatDisplayDate(row.proceeded_at) : '—' }}
                                    </td>
                                    <td class="max-w-xs truncate px-5 py-3.5 text-xs text-[#475569]">
                                        <span v-if="row.error_message" class="text-rose-700" :title="row.error_message">
                                            {{ row.error_message }}
                                        </span>
                                        <span v-else-if="row.unsubscribed_at" class="text-amber-800">
                                            Unsubscribed
                                        </span>
                                        <span v-else-if="row.is_ignored" class="text-[#64748B]">
                                            Ignored (no open/click)
                                        </span>
                                        <span v-else class="text-[#059669]">
                                            {{ row.proceeded_at ? 'Proceeded to BookBoost' : 'Tracked' }}
                                        </span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Mobile / Tablet Delivery Cards -->
                <div class="divide-y divide-slate-100 lg:hidden">
                    <article
                        v-for="row in adminStore.campaignDeliveries"
                        :key="row.public_token"
                        class="p-4"
                    >
                        <div class="flex items-start justify-between gap-3">
                            <p class="min-w-0 truncate text-sm font-medium text-[#0F172A]">
                                {{ row.recipient_email }}
                            </p>
                            <StatusBadge :status="row.status" />
                        </div>
                        <div class="mt-2 flex flex-wrap items-center gap-2 text-xs text-[#475569] tabular-nums">
                            <StatusBadge v-if="row.subscriber_status" :status="row.subscriber_status" />
                            <span v-if="row.opened_at">Opened ({{ row.open_count }})</span>
                            <span v-if="row.clicked_at">Clicked ({{ row.click_count }})</span>
                            <span v-if="row.proceeded_at" class="font-medium text-[#0F172A]">Proceeded</span>
                            <span v-if="row.is_ignored" class="text-[#64748B]">Ignored</span>
                        </div>
                        <p v-if="row.error_message" class="mt-2 text-xs text-rose-700">
                            {{ row.error_message }}
                        </p>
                    </article>
                </div>

                <div class="px-5 pb-5">
                    <Pagination
                        :meta="adminStore.campaignDeliveriesMeta"
                        @page-change="(page) => loadDeliveries(selectedCampaignToken, page)"
                    />
                </div>
            </template>
        </div>

        <!-- Run Test Batch Modal -->
        <div
            v-if="testModalOpen"
            class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/45 p-4"
            role="dialog"
            aria-modal="true"
            aria-labelledby="test-batch-modal-title"
        >
            <div class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-lg border border-slate-200 bg-white p-6 shadow-lg">
                <div class="flex items-start justify-between gap-4 border-b border-slate-100 pb-4">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                            Isolated Verification Run
                        </p>
                        <h2 id="test-batch-modal-title" class="mt-0.5 font-serif text-xl font-medium text-[#0F172A]">
                            Run test email batch
                        </h2>
                    </div>
                    <button
                        type="button"
                        class="rounded-md p-1 text-[#64748B] transition hover:bg-slate-100 hover:text-[#0F172A]"
                        aria-label="Close modal"
                        @click="closeTestModal"
                    >
                        <X class="h-5 w-5" :stroke-width="1.5" />
                    </button>
                </div>

                <div class="mt-4 rounded-md border border-[#3B499B]/20 bg-[#3B499B]/[0.04] px-3.5 py-2.5 text-xs text-[#0F172A]">
                    Test batches run with <code class="font-mono text-[#3B499B]">run_type = 'test'</code> and will <strong>not</strong> block or alter tonight's scheduled <code class="font-mono">00:00</code> daily campaign.
                </div>

                <div class="mt-5 flex gap-2">
                    <button
                        type="button"
                        class="flex-1 rounded-md border px-3 py-2 text-xs font-medium transition"
                        :class="
                            testMode === 'emails'
                                ? 'border-[#3B499B] bg-[#3B499B] text-white'
                                : 'border-slate-200 bg-white text-[#475569] hover:bg-slate-50'
                        "
                        @click="testMode = 'emails'"
                    >
                        Explicit test emails
                    </button>
                    <button
                        type="button"
                        class="flex-1 rounded-md border px-3 py-2 text-xs font-medium transition"
                        :class="
                            testMode === 'sample'
                                ? 'border-[#3B499B] bg-[#3B499B] text-white'
                                : 'border-slate-200 bg-white text-[#475569] hover:bg-slate-50'
                        "
                        @click="testMode = 'sample'"
                    >
                        Sample active subscribers
                    </button>
                </div>

                <form class="mt-5 space-y-4" @submit.prevent="submitTestBatch">
                    <div
                        v-if="testFormError"
                        class="rounded-md border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-xs text-rose-700"
                        role="alert"
                    >
                        {{ testFormError }}
                    </div>

                    <div v-if="testMode === 'emails'">
                        <label for="test-emails-input" class="block text-xs font-medium text-[#0F172A]">
                            Test recipient email addresses (comma or newline separated, max 25)
                        </label>
                        <textarea
                            id="test-emails-input"
                            v-model="testEmailsText"
                            rows="4"
                            placeholder="qa1@example.com&#10;qa2@example.com"
                            class="mt-1.5 w-full rounded-md border border-slate-200 px-3 py-2 text-sm text-[#0F172A] placeholder:text-[#64748B] focus:border-[#3B499B] focus:outline-none"
                        />
                    </div>

                    <div v-else>
                        <label for="test-limit-input" class="block text-xs font-medium text-[#0F172A]">
                            Subscriber sample size (1 to 25 active readers)
                        </label>
                        <input
                            id="test-limit-input"
                            v-model.number="testSampleLimit"
                            type="number"
                            min="1"
                            max="25"
                            class="mt-1.5 w-full rounded-md border border-slate-200 px-3 py-2 text-sm text-[#0F172A] focus:border-[#3B499B] focus:outline-none"
                        />
                    </div>

                    <div>
                        <label for="test-date-input" class="block text-xs font-medium text-[#0F172A]">
                            Featured books date
                        </label>
                        <input
                            id="test-date-input"
                            v-model="testCampaignDate"
                            type="date"
                            class="mt-1.5 w-full rounded-md border border-slate-200 px-3 py-2 text-sm text-[#0F172A] focus:border-[#3B499B] focus:outline-none"
                        />
                    </div>

                    <div class="flex justify-end gap-3 border-t border-slate-100 pt-4">
                        <button
                            type="button"
                            class="rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#475569] transition hover:bg-slate-50"
                            @click="closeTestModal"
                        >
                            Cancel
                        </button>
                        <button
                            type="submit"
                            :disabled="adminStore.campaignRunLoading"
                            class="inline-flex items-center gap-2 rounded-md bg-[#3B499B] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E] disabled:opacity-60"
                        >
                            <FlaskConical class="h-4 w-4" :stroke-width="1.5" />
                            <span>{{ adminStore.campaignRunLoading ? 'Dispatching...' : 'Dispatch Test Batch' }}</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </section>
</template>
