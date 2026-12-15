<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { AlertCircle, CheckCircle2, Inbox, Reply, X } from 'lucide-vue-next';
import Pagination from '../../components/Pagination.vue';
import ReplyModal from '../../components/ReplyModal.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import { extractApiError } from '../../services/api';
import { useAdminStore } from '../../stores/admin';
import { useToastStore } from '../../stores/toast';
import { formatDisplayDate } from '../../utils/formatters';

const FILTER_TABS = [
    { key: '', label: 'All' },
    { key: 'pending', label: 'Pending' },
    { key: 'replied', label: 'Replied' },
];

const route = useRoute();
const router = useRouter();
const adminStore = useAdminStore();
const toastStore = useToastStore();

function normalizeStatusQuery(rawStatus) {
    return rawStatus === 'pending' || rawStatus === 'replied' ? rawStatus : '';
}

const currentPage = ref(Math.max(1, Number(route.query.page) || 1));
const statusFilter = ref(normalizeStatusQuery(route.query.status));
const loadError = ref('');
const actionAlert = ref(null);

const replyModalOpen = ref(false);
const activeInquiry = ref(null);
const replyError = ref('');

const totalCount = computed(() =>
    Number(adminStore.inquiriesMeta?.total ?? adminStore.inquiries.length ?? 0),
);

function syncQueryParams(page, status) {
    const query = {};
    if (status) {
        query.status = status;
    }
    if (page > 1) {
        query.page = String(page);
    }
    router.replace({ query }).catch(() => {});
}

async function loadInquiries(page = currentPage.value, status = statusFilter.value) {
    loadError.value = '';
    currentPage.value = page;
    statusFilter.value = status;

    try {
        await adminStore.fetchInquiries({
            page,
            per_page: 12,
            status,
        });
    } catch (error) {
        if (error?.response?.status !== 429) {
            loadError.value = extractApiError(
                error,
                'Unable to load contact inquiries right now.',
            );
        } else {
            loadError.value =
                'Rate limit reached while loading contact inquiries. Please wait a moment and retry.';
        }
    }
}

function handleFilterChange(status) {
    if (status === statusFilter.value && currentPage.value === 1) {
        return;
    }

    actionAlert.value = null;
    syncQueryParams(1, status);
    loadInquiries(1, status);
}

function handlePageChange(page) {
    syncQueryParams(page, statusFilter.value);
    loadInquiries(page, statusFilter.value);
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

watch(
    () => route.query,
    (nextQuery) => {
        const nextStatus = normalizeStatusQuery(nextQuery.status);
        const nextPage = Math.max(1, Number(nextQuery.page) || 1);

        if (nextStatus === statusFilter.value && nextPage === currentPage.value) {
            return;
        }

        actionAlert.value = null;
        loadInquiries(nextPage, nextStatus);
    },
);

function openReplyModal(inquiry) {
    if (inquiry.status !== 'pending') {
        return;
    }

    actionAlert.value = null;
    replyError.value = '';
    activeInquiry.value = inquiry;
    replyModalOpen.value = true;
}

function closeReplyModal() {
    if (adminStore.replyLoading) {
        return;
    }

    replyModalOpen.value = false;
    activeInquiry.value = null;
    replyError.value = '';
}

async function handleReplySubmit(rawMessage) {
    if (!activeInquiry.value?.public_token || adminStore.replyLoading) {
        return;
    }

    const trimmed = String(rawMessage ?? '').trim();
    if (trimmed.length < 5) {
        replyError.value = 'Reply message must be at least 5 characters.';
        return;
    }

    if (trimmed.length > 3000) {
        replyError.value = 'Reply message must not exceed 3000 characters.';
        return;
    }

    const target = activeInquiry.value;
    replyError.value = '';

    try {
        await adminStore.replyToInquiry(target.public_token, trimmed);
        replyModalOpen.value = false;
        activeInquiry.value = null;
        actionAlert.value = null;
        toastStore.success(
            `Reply delivered to ${target.email} and marked as Replied.`,
            'Reply sent',
        );
    } catch (error) {
        const status = error?.response?.status;

        if (status === 409) {
            const conflictMessage = extractApiError(
                error,
                'This inquiry has already been replied to.',
            );
            replyModalOpen.value = false;
            activeInquiry.value = null;
            replyError.value = '';
            actionAlert.value = {
                type: 'warning',
                title: 'Inquiry already replied',
                message: `${conflictMessage} The inbox has been refreshed to reflect the latest status.`,
            };
            toastStore.warning(conflictMessage, 'Already replied');
            await loadInquiries(currentPage.value, statusFilter.value);
            return;
        }

        if (status === 502) {
            const deliveryMessage = extractApiError(
                error,
                'Email delivery via Brevo failed. Please verify Brevo configuration or retry.',
            );
            replyError.value = deliveryMessage;
            actionAlert.value = {
                type: 'error',
                title: 'Brevo email delivery failed',
                message: `${deliveryMessage} The inquiry remains Pending so no reply was recorded.`,
            };
            toastStore.error(deliveryMessage, 'Email delivery failed');
            return;
        }

        if (status === 422) {
            replyError.value =
                error?.validationErrors?.reply_message ||
                extractApiError(error, 'Please review your reply message and try again.');
            return;
        }

        if (status === 429) {
            // api.js already dispatches the 429 rate-limit toast; avoid double-toasting.
            replyError.value = extractApiError(
                error,
                'Too many requests. Please wait a moment and try again.',
            );
            return;
        }

        const fallbackMessage = extractApiError(
            error,
            'Unable to send reply right now. Please try again.',
        );
        replyError.value = fallbackMessage;
        toastStore.error(fallbackMessage, 'Reply failed');
    }
}

onMounted(() => {
    loadInquiries(currentPage.value, statusFilter.value);
});
</script>

<template>
    <section class="mx-auto max-w-6xl px-4 py-12 sm:px-6 lg:px-8">
        <!-- Header & Filter Tabs -->
        <div class="flex flex-col justify-between gap-6 border-b border-slate-200 pb-8 md:flex-row md:items-end">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                    Support Desk
                </p>
                <h1 class="mt-1 font-serif text-3xl font-medium text-[#0F172A] sm:text-4xl">
                    Contact inquiries
                </h1>
                <p class="mt-2 max-w-2xl text-sm text-[#475569]">
                    Review messages from authors and readers, filter by reply status, and send responses via Brevo email.
                </p>
            </div>

            <div
                class="inline-flex self-start rounded-md border border-slate-200 bg-[#F8FAFC] p-1 md:self-auto"
                role="tablist"
                aria-label="Filter inquiries by status"
            >
                <button
                    v-for="tab in FILTER_TABS"
                    :key="tab.key || 'all'"
                    type="button"
                    role="tab"
                    :aria-selected="statusFilter === tab.key"
                    class="rounded px-3.5 py-1.5 text-sm font-medium transition"
                    :class="
                        statusFilter === tab.key
                            ? 'bg-[#3B499B] text-white'
                            : 'text-[#475569] hover:text-[#0F172A]'
                    "
                    @click="handleFilterChange(tab.key)"
                >
                    {{ tab.label }}
                </button>
            </div>
        </div>

        <!-- Actionable Conflict / Delivery Alert -->
        <div
            v-if="actionAlert"
            class="mt-6 flex items-start justify-between gap-4 rounded-lg border p-4 text-sm"
            :class="
                actionAlert.type === 'warning'
                    ? 'border-amber-200 bg-amber-50 text-amber-900'
                    : 'border-rose-200 bg-rose-50 text-rose-900'
            "
            role="alert"
        >
            <div class="flex items-start gap-3">
                <AlertCircle
                    class="mt-0.5 h-4 w-4 shrink-0"
                    :class="actionAlert.type === 'warning' ? 'text-amber-700' : 'text-rose-700'"
                    :stroke-width="1.5"
                />
                <div>
                    <p class="font-medium">{{ actionAlert.title }}</p>
                    <p
                        class="mt-0.5 text-xs"
                        :class="actionAlert.type === 'warning' ? 'text-amber-800' : 'text-rose-800'"
                    >
                        {{ actionAlert.message }}
                    </p>
                </div>
            </div>
            <button
                type="button"
                aria-label="Dismiss notice"
                class="rounded p-1 transition"
                :class="
                    actionAlert.type === 'warning'
                        ? 'text-amber-700 hover:bg-amber-100'
                        : 'text-rose-700 hover:bg-rose-100'
                "
                @click="actionAlert = null"
            >
                <X class="h-4 w-4" :stroke-width="1.5" />
            </button>
        </div>

        <!-- Count Summary -->
        <div
            v-if="!adminStore.inquiriesLoading && !loadError && adminStore.inquiries.length > 0"
            class="mt-6 text-xs text-[#64748B] tabular-nums"
        >
            Showing {{ adminStore.inquiries.length }} of {{ totalCount }}
            {{ totalCount === 1 ? 'inquiry' : 'inquiries' }}
        </div>

        <!-- Loading Skeleton -->
        <div v-if="adminStore.inquiriesLoading" class="mt-6 space-y-4 animate-pulse">
            <div
                v-for="n in 4"
                :key="n"
                class="rounded-lg border border-slate-200 bg-white p-5"
            >
                <div class="flex items-center justify-between gap-4">
                    <div class="space-y-2">
                        <div class="h-4 w-48 rounded bg-slate-200" />
                        <div class="h-3 w-32 rounded bg-slate-100" />
                    </div>
                    <div class="h-6 w-20 rounded-full bg-slate-100" />
                </div>
                <div class="mt-4 h-12 rounded bg-slate-100" />
            </div>
        </div>

        <!-- Error State -->
        <div
            v-else-if="loadError"
            class="mt-8 flex flex-col items-start justify-between gap-4 rounded-lg border border-slate-200 bg-[#F8FAFC] p-6 sm:flex-row sm:items-center"
            role="alert"
        >
            <p class="text-sm text-[#475569]">{{ loadError }}</p>
            <button
                type="button"
                class="rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#0F172A] transition hover:bg-slate-50"
                @click="loadInquiries(currentPage, statusFilter)"
            >
                Retry
            </button>
        </div>

        <!-- Empty State -->
        <div
            v-else-if="adminStore.inquiries.length === 0"
            class="mt-8 rounded-lg border border-slate-200 bg-[#F8FAFC] px-6 py-14 text-center"
        >
            <Inbox class="mx-auto h-8 w-8 text-slate-400" :stroke-width="1.5" />
            <h2 class="mt-3 font-serif text-xl font-medium text-[#0F172A]">
                {{
                    statusFilter === 'pending'
                        ? 'No pending inquiries'
                        : statusFilter === 'replied'
                          ? 'No replied inquiries yet'
                          : 'No contact inquiries yet'
                }}
            </h2>
            <p class="mx-auto mt-1.5 max-w-md text-sm text-[#475569]">
                {{
                    statusFilter
                        ? 'Try viewing all inquiries to see messages in other statuses.'
                        : 'Messages sent through the public contact form will appear here.'
                }}
            </p>
            <button
                v-if="statusFilter"
                type="button"
                class="mt-5 rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#0F172A] transition hover:bg-slate-50"
                @click="handleFilterChange('')"
            >
                Show all inquiries
            </button>
        </div>

        <!-- Inquiries List -->
        <div v-else class="mt-6 space-y-8">
            <div class="space-y-4">
                <article
                    v-for="inquiry in adminStore.inquiries"
                    :key="inquiry.public_token ?? inquiry.id"
                    class="rounded-lg border border-slate-200 bg-white p-5"
                >
                    <div class="flex flex-col justify-between gap-4 border-b border-slate-100 pb-4 sm:flex-row sm:items-start">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2.5">
                                <h2 class="font-serif text-lg font-medium text-[#0F172A]">
                                    {{ inquiry.name }}
                                </h2>
                                <StatusBadge :status="inquiry.status" />
                            </div>
                            <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-[#64748B]">
                                <span>{{ inquiry.email }}</span>
                                <span aria-hidden="true">·</span>
                                <span class="tabular-nums">
                                    Received {{ formatDisplayDate(inquiry.created_at) }}
                                </span>
                                <span aria-hidden="true">·</span>
                                <span class="tabular-nums">Inquiry #{{ inquiry.id }}</span>
                            </div>
                        </div>

                        <div class="flex shrink-0 items-center gap-2">
                            <button
                                v-if="inquiry.status === 'pending'"
                                type="button"
                                class="inline-flex items-center gap-1.5 rounded-md bg-[#3B499B] px-3.5 py-2 text-xs font-medium text-white transition hover:bg-[#2E3A7E]"
                                @click="openReplyModal(inquiry)"
                            >
                                <Reply class="h-3.5 w-3.5" :stroke-width="1.5" />
                                <span>Reply</span>
                            </button>
                        </div>
                    </div>

                    <div class="mt-4">
                        <p class="text-xs font-medium uppercase tracking-wider text-[#64748B]">
                            Message
                        </p>
                        <p class="mt-1.5 whitespace-pre-line text-sm leading-relaxed text-[#0F172A]">
                            {{ inquiry.message }}
                        </p>
                    </div>

                    <!-- Replied State Block -->
                    <div
                        v-if="inquiry.status === 'replied' && inquiry.reply_message"
                        class="mt-4 rounded-md border border-emerald-200 bg-[#F8FAFC] p-4"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="inline-flex items-center gap-1.5 text-xs font-medium text-[#059669]">
                                <CheckCircle2 class="h-3.5 w-3.5" :stroke-width="1.5" />
                                <span>
                                    Reply sent via Brevo
                                    <template v-if="inquiry.replied_by_admin?.name">
                                        by {{ inquiry.replied_by_admin.name }}
                                    </template>
                                </span>
                            </div>
                            <span
                                v-if="inquiry.replied_at"
                                class="text-xs text-[#64748B] tabular-nums"
                            >
                                {{ formatDisplayDate(inquiry.replied_at) }}
                            </span>
                        </div>
                        <p class="mt-2 whitespace-pre-line text-sm leading-relaxed text-[#0F172A]">
                            {{ inquiry.reply_message }}
                        </p>
                    </div>
                </article>
            </div>

            <Pagination
                :meta="adminStore.inquiriesMeta"
                @page-change="handlePageChange"
            />
        </div>

        <ReplyModal
            :open="replyModalOpen"
            :inquiry="activeInquiry"
            :loading="adminStore.replyLoading"
            :error="replyError"
            @submit="handleReplySubmit"
            @cancel="closeReplyModal"
            @update:open="(val) => { if (!val) closeReplyModal(); }"
        />
    </section>
</template>
