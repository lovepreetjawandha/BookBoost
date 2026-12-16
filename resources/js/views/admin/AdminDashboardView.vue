<script setup>
import { computed, onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import {
    AlertCircle,
    ArrowRight,
    BarChart3,
    Bell,
    BookOpen,
    Check,
    Inbox,
    Mail,
    ReceiptText,
    Users,
} from 'lucide-vue-next';
import StatusBadge from '../../components/StatusBadge.vue';
import { extractApiError } from '../../services/api';
import { useAdminStore } from '../../stores/admin';
import { useAuthStore } from '../../stores/auth';
import { formatCurrency, formatDisplayDate } from '../../utils/formatters';

const authStore = useAuthStore();
const adminStore = useAdminStore();

const loading = ref(true);
const loadError = ref('');

const totalAuthorsCount = computed(() =>
    Number(adminStore.authorsMeta?.total ?? adminStore.authors.length ?? 0),
);

const totalOrdersCount = computed(() =>
    Number(adminStore.ordersMeta?.total ?? adminStore.orders.length ?? 0),
);

const paidOrdersInRecentCount = computed(
    () => adminStore.orders.filter((order) => order.status === 'paid').length,
);

const recentPaidRevenue = computed(() =>
    adminStore.orders
        .filter((order) => order.status === 'paid')
        .reduce((sum, order) => sum + Number(order.amount ?? 0), 0),
);

const totalInquiriesCount = computed(() =>
    Number(adminStore.inquiriesMeta?.total ?? adminStore.inquiries.length ?? 0),
);

const pendingInquiriesInRecentCount = computed(
    () => adminStore.inquiries.filter((inquiry) => inquiry.status === 'pending').length,
);

const totalSubscribersCount = computed(() =>
    Number(adminStore.subscribersMeta?.total ?? adminStore.subscribers.length ?? 0),
);

const recentOrders = computed(() => adminStore.orders.slice(0, 5));
const recentInquiries = computed(() => adminStore.inquiries.slice(0, 5));
const unreadNotifications = computed(() =>
    adminStore.notifications.filter((item) => !item.read_at).slice(0, 4),
);

async function loadOverview() {
    loading.value = true;
    loadError.value = '';

    try {
        await Promise.all([
            adminStore.fetchAuthors({ page: 1, per_page: 5 }),
            adminStore.fetchOrders({ page: 1, per_page: 12 }),
            adminStore.fetchInquiries({ page: 1, per_page: 12 }),
            adminStore.fetchSubscribers({ page: 1, per_page: 5 }),
            adminStore.fetchNotifications({ page: 1, per_page: 6 }),
        ]);
    } catch (error) {
        if (error?.response?.status !== 429) {
            loadError.value = extractApiError(
                error,
                'Unable to load the admin overview right now.',
            );
        } else {
            loadError.value =
                'Rate limit reached while loading the admin overview. Please wait a moment and retry.';
        }
    } finally {
        loading.value = false;
    }
}

onMounted(() => {
    loadOverview();
});
</script>

<template>
    <section class="mx-auto max-w-6xl px-4 py-12 sm:px-6 lg:px-8">
        <!-- Header -->
        <div class="flex flex-col justify-between gap-6 border-b border-slate-200 pb-8 md:flex-row md:items-end">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                    Editorial Operations Desk
                </p>
                <h1 class="mt-1 font-serif text-3xl font-medium text-[#0F172A] sm:text-4xl">
                    Admin overview
                </h1>
                <p class="mt-2 max-w-2xl text-sm text-[#475569]">
                    Signed in as
                    <span class="font-medium text-[#0F172A]">{{ authStore.user?.name || 'Admin' }}</span>.
                    Review registered authors, monitor promotion orders, reply to contact inquiries, and browse newsletter subscribers.
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <RouterLink
                    :to="{ name: 'admin.campaigns' }"
                    class="inline-flex items-center gap-2 rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#0F172A] transition hover:bg-slate-50"
                >
                    <BarChart3 class="h-4 w-4 text-[#3B499B]" :stroke-width="1.5" />
                    <span>Campaigns &amp; BI</span>
                    <span
                        v-if="adminStore.notificationsUnreadCount > 0"
                        class="inline-flex items-center rounded-full bg-[#3B499B] px-1.5 py-0.5 text-[10px] font-semibold text-white tabular-nums"
                    >
                        {{ adminStore.notificationsUnreadCount }}
                    </span>
                </RouterLink>
                <RouterLink
                    :to="{ name: 'admin.inquiries', query: { status: 'pending' } }"
                    class="inline-flex items-center gap-2 rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#0F172A] transition hover:bg-slate-50"
                >
                    <Inbox class="h-4 w-4 text-[#475569]" :stroke-width="1.5" />
                    <span>Pending inquiries</span>
                </RouterLink>
                <RouterLink
                    :to="{ name: 'admin.orders' }"
                    class="inline-flex items-center gap-2 rounded-md bg-[#3B499B] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E]"
                >
                    <ReceiptText class="h-4 w-4" :stroke-width="1.5" />
                    <span>Promotion orders</span>
                </RouterLink>
            </div>
        </div>

        <!-- Loading Skeleton -->
        <div v-if="loading" class="mt-8 space-y-8 animate-pulse">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div v-for="n in 4" :key="n" class="rounded-lg border border-slate-200 bg-white p-5">
                    <div class="h-3 w-24 rounded bg-slate-100" />
                    <div class="mt-3 h-8 w-16 rounded bg-slate-200" />
                    <div class="mt-2 h-3 w-36 rounded bg-slate-100" />
                </div>
            </div>
            <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                <div class="h-64 rounded-lg border border-slate-200 bg-slate-50" />
                <div class="h-64 rounded-lg border border-slate-200 bg-slate-50" />
            </div>
        </div>

        <!-- Error State -->
        <div
            v-else-if="loadError"
            class="mt-8 flex flex-col items-start justify-between gap-4 rounded-lg border border-rose-200 bg-rose-50/70 p-6 sm:flex-row sm:items-center"
            role="alert"
        >
            <div class="flex items-start gap-3">
                <AlertCircle class="mt-0.5 h-5 w-5 shrink-0 text-rose-600" :stroke-width="1.5" />
                <p class="text-sm text-rose-800">{{ loadError }}</p>
            </div>
            <button
                type="button"
                class="rounded-md border border-rose-200 bg-white px-4 py-2 text-sm font-medium text-[#0F172A] transition hover:bg-slate-50"
                @click="loadOverview"
            >
                Retry
            </button>
        </div>

        <template v-else>
            <!-- Summary Ledger Cards -->
            <div class="mt-8 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div class="rounded-lg border border-slate-200 bg-white p-5">
                    <div class="flex items-center justify-between">
                        <p class="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                            Authors
                        </p>
                        <Users class="h-4 w-4 text-[#64748B]" :stroke-width="1.5" />
                    </div>
                    <p class="mt-3 font-serif text-3xl font-medium text-[#0F172A] tabular-nums">
                        {{ totalAuthorsCount }}
                    </p>
                    <p class="mt-1 text-xs text-[#475569]">
                        Registered author accounts
                    </p>
                </div>

                <div class="rounded-lg border border-slate-200 bg-white p-5">
                    <div class="flex items-center justify-between">
                        <p class="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                            Promotion Orders
                        </p>
                        <ReceiptText class="h-4 w-4 text-[#059669]" :stroke-width="1.5" />
                    </div>
                    <p class="mt-3 font-serif text-3xl font-medium text-[#0F172A] tabular-nums">
                        {{ totalOrdersCount }}
                    </p>
                    <p class="mt-1 text-xs text-[#475569] tabular-nums">
                        {{ paidOrdersInRecentCount }} paid ({{ formatCurrency(recentPaidRevenue) }} recent)
                    </p>
                </div>

                <div class="rounded-lg border border-slate-200 bg-white p-5">
                    <div class="flex items-center justify-between">
                        <p class="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                            Contact Inquiries
                        </p>
                        <Inbox class="h-4 w-4 text-[#3B499B]" :stroke-width="1.5" />
                    </div>
                    <p class="mt-3 font-serif text-3xl font-medium text-[#0F172A] tabular-nums">
                        {{ totalInquiriesCount }}
                    </p>
                    <p class="mt-1 text-xs text-[#475569] tabular-nums">
                        {{ pendingInquiriesInRecentCount }} pending in latest {{ adminStore.inquiries.length }}
                    </p>
                </div>

                <div class="rounded-lg border border-slate-200 bg-white p-5">
                    <div class="flex items-center justify-between">
                        <p class="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                            Subscribers
                        </p>
                        <Mail class="h-4 w-4 text-[#64748B]" :stroke-width="1.5" />
                    </div>
                    <p class="mt-3 font-serif text-3xl font-medium text-[#0F172A] tabular-nums">
                        {{ totalSubscribersCount }}
                    </p>
                    <p class="mt-1 text-xs text-[#475569]">
                        Newsletter digest recipients
                    </p>
                </div>
            </div>

            <!-- Quick Navigation Desk Tiles -->
            <div class="mt-8 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <RouterLink
                    :to="{ name: 'admin.campaigns' }"
                    class="group flex items-start justify-between rounded-lg border border-slate-200 bg-white p-5 transition hover:border-slate-300"
                >
                    <div>
                        <h2 class="font-serif text-lg font-medium text-[#0F172A] group-hover:text-[#3B499B]">
                            Campaigns &amp; BI analytics
                        </h2>
                        <p class="mt-1 text-sm text-[#475569]">
                            Inspect daily email funnel conversion, run test batches, and export CSV reports.
                        </p>
                    </div>
                    <ArrowRight
                        class="mt-1 h-4 w-4 shrink-0 text-[#64748B] transition group-hover:translate-x-0.5 group-hover:text-[#3B499B]"
                        :stroke-width="1.5"
                    />
                </RouterLink>

                <RouterLink
                    :to="{ name: 'admin.authors' }"
                    class="group flex items-start justify-between rounded-lg border border-slate-200 bg-white p-5 transition hover:border-slate-300"
                >
                    <div>
                        <h2 class="font-serif text-lg font-medium text-[#0F172A] group-hover:text-[#3B499B]">
                            Authors
                        </h2>
                        <p class="mt-1 text-sm text-[#475569]">
                            Browse author accounts, emails, book totals, and join dates.
                        </p>
                    </div>
                    <ArrowRight
                        class="mt-1 h-4 w-4 shrink-0 text-[#64748B] transition group-hover:translate-x-0.5 group-hover:text-[#3B499B]"
                        :stroke-width="1.5"
                    />
                </RouterLink>

                <RouterLink
                    :to="{ name: 'admin.genres' }"
                    class="group flex items-start justify-between rounded-lg border border-slate-200 bg-white p-5 transition hover:border-slate-300"
                >
                    <div>
                        <h2 class="font-serif text-lg font-medium text-[#0F172A] group-hover:text-[#3B499B]">
                            Genres
                        </h2>
                        <p class="mt-1 text-sm text-[#475569]">
                            Create, rename, or deactivate catalog genres and review book totals.
                        </p>
                    </div>
                    <ArrowRight
                        class="mt-1 h-4 w-4 shrink-0 text-[#64748B] transition group-hover:translate-x-0.5 group-hover:text-[#3B499B]"
                        :stroke-width="1.5"
                    />
                </RouterLink>

                <RouterLink
                    :to="{ name: 'admin.orders' }"
                    class="group flex items-start justify-between rounded-lg border border-slate-200 bg-white p-5 transition hover:border-slate-300"
                >
                    <div>
                        <h2 class="font-serif text-lg font-medium text-[#0F172A] group-hover:text-[#3B499B]">
                            Promotion orders
                        </h2>
                        <p class="mt-1 text-sm text-[#475569]">
                            Track booked packages, promotion windows, and payment statuses.
                        </p>
                    </div>
                    <ArrowRight
                        class="mt-1 h-4 w-4 shrink-0 text-[#64748B] transition group-hover:translate-x-0.5 group-hover:text-[#3B499B]"
                        :stroke-width="1.5"
                    />
                </RouterLink>

                <RouterLink
                    :to="{ name: 'admin.inquiries' }"
                    class="group flex items-start justify-between rounded-lg border border-slate-200 bg-white p-5 transition hover:border-slate-300"
                >
                    <div>
                        <h2 class="font-serif text-lg font-medium text-[#0F172A] group-hover:text-[#3B499B]">
                            Contact inquiries
                        </h2>
                        <p class="mt-1 text-sm text-[#475569]">
                            Filter pending messages and dispatch replies via Brevo email.
                        </p>
                    </div>
                    <ArrowRight
                        class="mt-1 h-4 w-4 shrink-0 text-[#64748B] transition group-hover:translate-x-0.5 group-hover:text-[#3B499B]"
                        :stroke-width="1.5"
                    />
                </RouterLink>

                <RouterLink
                    :to="{ name: 'admin.subscribers' }"
                    class="group flex items-start justify-between rounded-lg border border-slate-200 bg-white p-5 transition hover:border-slate-300"
                >
                    <div>
                        <h2 class="font-serif text-lg font-medium text-[#0F172A] group-hover:text-[#3B499B]">
                            Subscribers
                        </h2>
                        <p class="mt-1 text-sm text-[#475569]">
                            Inspect newsletter subscriber emails and subscription dates.
                        </p>
                    </div>
                    <ArrowRight
                        class="mt-1 h-4 w-4 shrink-0 text-[#64748B] transition group-hover:translate-x-0.5 group-hover:text-[#3B499B]"
                        :stroke-width="1.5"
                    />
                </RouterLink>
            </div>

            <!-- Unread Campaign Notifications Panel -->
            <div
                v-if="unreadNotifications.length > 0"
                class="mt-8 rounded-lg border border-slate-200 bg-[#F8FAFC] p-5"
            >
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-center gap-2">
                        <Bell class="h-4 w-4 text-[#3B499B]" :stroke-width="1.5" />
                        <h2 class="font-serif text-lg font-medium text-[#0F172A]">
                            Unread campaign alerts
                        </h2>
                        <span class="inline-flex items-center rounded-full border border-[#3B499B]/25 bg-[#3B499B]/10 px-2 py-0.5 text-xs font-semibold text-[#3B499B] tabular-nums">
                            {{ adminStore.notificationsUnreadCount }}
                        </span>
                    </div>
                    <RouterLink
                        :to="{ name: 'admin.campaigns' }"
                        class="text-sm font-medium text-[#3B499B] transition hover:text-[#2E3A7E]"
                    >
                        Open Campaigns BI
                    </RouterLink>
                </div>

                <ul class="mt-3 divide-y divide-slate-200/80 rounded-md border border-slate-200 bg-white">
                    <li
                        v-for="item in unreadNotifications"
                        :key="item.public_token"
                        class="flex flex-col justify-between gap-3 px-4 py-3 sm:flex-row sm:items-center"
                    >
                        <div class="min-w-0">
                            <p class="truncate text-sm font-medium text-[#0F172A]">
                                {{ item.title }}
                            </p>
                            <p class="mt-0.5 text-xs text-[#475569]">
                                {{ item.message }}
                            </p>
                        </div>
                        <button
                            type="button"
                            class="inline-flex shrink-0 items-center gap-1.5 self-start rounded-md border border-slate-200 bg-white px-3 py-1 text-xs font-medium text-[#0F172A] transition hover:bg-slate-50 sm:self-center"
                            @click="adminStore.markNotificationRead(item.public_token)"
                        >
                            <Check class="h-3.5 w-3.5 text-[#059669]" :stroke-width="1.5" />
                            <span>Mark read</span>
                        </button>
                    </li>
                </ul>
            </div>

            <!-- Recent Orders & Recent Inquiries -->
            <div class="mt-10 grid grid-cols-1 gap-8 lg:grid-cols-2">
                <!-- Recent Orders Panel -->
                <div class="rounded-lg border border-slate-200 bg-white">
                    <div class="flex items-center justify-between border-b border-slate-200 px-5 py-4">
                        <h2 class="font-serif text-xl font-medium text-[#0F172A]">
                            Recent promotion orders
                        </h2>
                        <RouterLink
                            :to="{ name: 'admin.orders' }"
                            class="text-sm font-medium text-[#3B499B] transition hover:text-[#2E3A7E]"
                        >
                            View all
                        </RouterLink>
                    </div>

                    <div v-if="recentOrders.length === 0" class="px-5 py-10 text-center">
                        <BookOpen class="mx-auto h-7 w-7 text-slate-400" :stroke-width="1.5" />
                        <p class="mt-2.5 text-sm font-medium text-[#0F172A]">
                            No promotion orders yet
                        </p>
                        <p class="mt-1 text-xs text-[#64748B]">
                            Orders will appear here as authors schedule featured placements.
                        </p>
                    </div>

                    <ul v-else class="divide-y divide-slate-100">
                        <li
                            v-for="order in recentOrders"
                            :key="order.public_token ?? order.id"
                            class="flex items-center justify-between gap-4 px-5 py-3.5"
                        >
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium text-[#0F172A]">
                                    {{ order.book?.title || 'Selected book' }}
                                </p>
                                <p class="mt-0.5 truncate text-xs text-[#475569] tabular-nums">
                                    {{ order.user?.name || 'Author' }} · {{ order.plan?.name || 'Plan' }}
                                    · {{ formatDisplayDate(order.promotion_date) }}
                                </p>
                            </div>

                            <div class="flex shrink-0 items-center gap-3">
                                <span class="text-sm font-semibold text-[#0F172A] tabular-nums">
                                    {{ formatCurrency(order.amount) }}
                                </span>
                                <StatusBadge :status="order.status" />
                            </div>
                        </li>
                    </ul>
                </div>

                <!-- Recent Inquiries Panel -->
                <div class="rounded-lg border border-slate-200 bg-white">
                    <div class="flex items-center justify-between border-b border-slate-200 px-5 py-4">
                        <h2 class="font-serif text-xl font-medium text-[#0F172A]">
                            Recent contact inquiries
                        </h2>
                        <RouterLink
                            :to="{ name: 'admin.inquiries' }"
                            class="text-sm font-medium text-[#3B499B] transition hover:text-[#2E3A7E]"
                        >
                            View all
                        </RouterLink>
                    </div>

                    <div v-if="recentInquiries.length === 0" class="px-5 py-10 text-center">
                        <Inbox class="mx-auto h-7 w-7 text-slate-400" :stroke-width="1.5" />
                        <p class="mt-2.5 text-sm font-medium text-[#0F172A]">
                            No contact inquiries yet
                        </p>
                        <p class="mt-1 text-xs text-[#64748B]">
                            Messages submitted from the public contact page will appear here.
                        </p>
                    </div>

                    <ul v-else class="divide-y divide-slate-100">
                        <li
                            v-for="inquiry in recentInquiries"
                            :key="inquiry.public_token ?? inquiry.id"
                            class="flex items-start justify-between gap-4 px-5 py-3.5"
                        >
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium text-[#0F172A]">
                                    {{ inquiry.name }}
                                    <span class="font-normal text-[#64748B]">· {{ inquiry.email }}</span>
                                </p>
                                <p class="mt-0.5 line-clamp-1 text-xs text-[#475569]">
                                    {{ inquiry.message }}
                                </p>
                            </div>

                            <div class="flex shrink-0 items-center gap-2.5">
                                <span class="hidden text-xs text-[#64748B] tabular-nums sm:inline">
                                    {{ formatDisplayDate(inquiry.created_at) }}
                                </span>
                                <StatusBadge :status="inquiry.status" />
                            </div>
                        </li>
                    </ul>
                </div>
            </div>
        </template>
    </section>
</template>
