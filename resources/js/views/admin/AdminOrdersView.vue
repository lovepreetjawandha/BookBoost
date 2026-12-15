<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { BookOpen, ReceiptText } from 'lucide-vue-next';
import Pagination from '../../components/Pagination.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import { extractApiError } from '../../services/api';
import { useAdminStore } from '../../stores/admin';
import { bookDetailRoute } from '../../utils/bookRoutes';
import { resolveBookCoverUrl } from '../../utils/coverUrl';
import { formatCurrency, formatDisplayDate } from '../../utils/formatters';

const route = useRoute();
const router = useRouter();
const adminStore = useAdminStore();

const currentPage = ref(Math.max(1, Number(route.query.page) || 1));
const loadError = ref('');

const totalCount = computed(() =>
    Number(adminStore.ordersMeta?.total ?? adminStore.orders.length ?? 0),
);

function syncPageQuery(page) {
    const query = page > 1 ? { page: String(page) } : {};
    router.replace({ query }).catch(() => {});
}

async function loadOrders(page = currentPage.value) {
    loadError.value = '';
    currentPage.value = page;

    try {
        await adminStore.fetchOrders({ page, per_page: 12 });
    } catch (error) {
        if (error?.response?.status !== 429) {
            loadError.value = extractApiError(
                error,
                'Unable to load promotion orders right now.',
            );
        } else {
            loadError.value =
                'Rate limit reached while loading promotion orders. Please wait a moment and retry.';
        }
    }
}

function handlePageChange(page) {
    syncPageQuery(page);
    loadOrders(page);
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

watch(
    () => route.query,
    (nextQuery) => {
        const nextPage = Math.max(1, Number(nextQuery.page) || 1);
        if (nextPage === currentPage.value) {
            return;
        }

        loadOrders(nextPage);
    },
);

onMounted(() => {
    loadOrders(currentPage.value);
});
</script>

<template>
    <section class="mx-auto max-w-6xl px-4 py-12 sm:px-6 lg:px-8">
        <!-- Header -->
        <div class="border-b border-slate-200 pb-8">
            <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                Promotion Ledger
            </p>
            <h1 class="mt-1 font-serif text-3xl font-medium text-[#0F172A] sm:text-4xl">
                Promotion orders
            </h1>
            <p class="mt-2 max-w-2xl text-sm text-[#475569]">
                Review all author promotion bookings, selected packages, scheduled placement windows, and payment statuses.
            </p>
        </div>

        <!-- Count Summary -->
        <div
            v-if="!adminStore.ordersLoading && !loadError && adminStore.orders.length > 0"
            class="mt-6 text-xs text-[#64748B] tabular-nums"
        >
            Showing {{ adminStore.orders.length }} of {{ totalCount }}
            {{ totalCount === 1 ? 'order' : 'orders' }}
        </div>

        <!-- Loading Skeleton -->
        <div v-if="adminStore.ordersLoading" class="mt-6 space-y-3 animate-pulse">
            <div
                v-for="n in 5"
                :key="n"
                class="flex items-center justify-between gap-4 rounded-lg border border-slate-200 bg-white p-4"
            >
                <div class="flex items-center gap-3.5">
                    <div class="h-14 w-10 rounded bg-slate-100" />
                    <div class="space-y-2">
                        <div class="h-4 w-44 rounded bg-slate-200" />
                        <div class="h-3 w-36 rounded bg-slate-100" />
                    </div>
                </div>
                <div class="h-6 w-20 rounded-full bg-slate-100" />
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
                @click="loadOrders(currentPage)"
            >
                Retry
            </button>
        </div>

        <!-- Empty State -->
        <div
            v-else-if="adminStore.orders.length === 0"
            class="mt-8 rounded-lg border border-slate-200 bg-[#F8FAFC] px-6 py-14 text-center"
        >
            <ReceiptText class="mx-auto h-8 w-8 text-slate-400" :stroke-width="1.5" />
            <h2 class="mt-3 font-serif text-xl font-medium text-[#0F172A]">
                No promotion orders yet
            </h2>
            <p class="mx-auto mt-1.5 max-w-md text-sm text-[#475569]">
                Promotion bookings will appear here once authors select a package and initiate Stripe checkout.
            </p>
        </div>

        <!-- Orders Table & Mobile Cards -->
        <div v-else class="mt-6 space-y-8">
            <!-- Desktop Table -->
            <div class="hidden overflow-hidden rounded-lg border border-slate-200 bg-white lg:block">
                <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-left">
                    <thead class="bg-[#F8FAFC]">
                        <tr>
                            <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                Book
                            </th>
                            <th scope="col" class="px-4 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                Author
                            </th>
                            <th scope="col" class="px-4 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                Plan
                            </th>
                            <th scope="col" class="px-4 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                Promotion Window
                            </th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                Amount
                            </th>
                            <th scope="col" class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                Status
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr
                            v-for="order in adminStore.orders"
                            :key="order.public_token ?? order.id"
                            class="transition hover:bg-slate-50/60"
                        >
                            <td class="px-5 py-4">
                                <div class="flex items-center gap-3.5">
                                    <div class="h-14 w-10 shrink-0 overflow-hidden rounded border border-slate-200 bg-[#F8FAFC]">
                                        <img
                                            v-if="resolveBookCoverUrl(order.book) && order.book?.status === 'published'"
                                            :src="resolveBookCoverUrl(order.book)"
                                            :alt="`Cover for ${order.book.title}`"
                                            class="h-full w-full object-cover"
                                        />
                                        <div v-else class="flex h-full w-full items-center justify-center text-slate-400">
                                            <BookOpen class="h-4 w-4" :stroke-width="1.5" />
                                        </div>
                                    </div>
                                    <div class="min-w-0">
                                        <RouterLink
                                            v-if="order.book?.status === 'published' && bookDetailRoute(order.book)"
                                            :to="bookDetailRoute(order.book)"
                                            class="font-serif text-base font-medium text-[#0F172A] transition hover:text-[#3B499B]"
                                        >
                                            {{ order.book.title }}
                                        </RouterLink>
                                        <p v-else class="font-serif text-base font-medium text-[#0F172A]">
                                            {{ order.book?.title || 'Selected book' }}
                                        </p>
                                        <p class="mt-0.5 text-xs text-[#64748B] tabular-nums">
                                            Order #{{ order.id }}
                                        </p>
                                    </div>
                                </div>
                            </td>

                            <td class="px-4 py-4 align-middle">
                                <p class="text-sm font-medium text-[#0F172A]">
                                    {{ order.user?.name || 'Unknown author' }}
                                </p>
                                <p v-if="order.user?.email" class="text-xs text-[#64748B]">
                                    {{ order.user.email }}
                                </p>
                            </td>

                            <td class="px-4 py-4 align-middle">
                                <p class="text-sm font-medium text-[#0F172A]">
                                    {{ order.plan?.name || `Plan #${order.plan_id}` }}
                                </p>
                                <p v-if="order.plan?.duration_days" class="text-xs text-[#64748B] tabular-nums">
                                    {{ order.plan.duration_days }}
                                    {{ order.plan.duration_days === 1 ? 'day' : 'days' }}
                                </p>
                            </td>

                            <td class="px-4 py-4 align-middle text-sm text-[#0F172A] tabular-nums">
                                <p>{{ formatDisplayDate(order.promotion_date) }}</p>
                                <p class="text-xs text-[#64748B]">
                                    to {{ formatDisplayDate(order.promotion_ends_at) }}
                                </p>
                            </td>

                            <td class="px-4 py-4 text-right align-middle text-sm font-semibold text-[#0F172A] tabular-nums">
                                {{ formatCurrency(order.amount) }}
                            </td>

                            <td class="px-5 py-4 text-right align-middle">
                                <StatusBadge :status="order.status" />
                            </td>
                        </tr>
                    </tbody>
                </table>
                </div>
            </div>

            <!-- Mobile Card List -->
            <div class="space-y-4 lg:hidden">
                <article
                    v-for="order in adminStore.orders"
                    :key="order.public_token ?? order.id"
                    class="rounded-lg border border-slate-200 bg-white p-4"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div class="flex min-w-0 items-center gap-3">
                            <div class="h-14 w-10 shrink-0 overflow-hidden rounded border border-slate-200 bg-[#F8FAFC]">
                                <img
                                    v-if="resolveBookCoverUrl(order.book) && order.book?.status === 'published'"
                                    :src="resolveBookCoverUrl(order.book)"
                                    :alt="`Cover for ${order.book.title}`"
                                    class="h-full w-full object-cover"
                                />
                                <div v-else class="flex h-full w-full items-center justify-center text-slate-400">
                                    <BookOpen class="h-4 w-4" :stroke-width="1.5" />
                                </div>
                            </div>
                            <div class="min-w-0">
                                <p class="truncate font-serif text-base font-medium text-[#0F172A]">
                                    {{ order.book?.title || 'Selected book' }}
                                </p>
                                <p class="truncate text-xs text-[#475569]">
                                    {{ order.user?.name || 'Unknown author' }}
                                    <span v-if="order.user?.email">· {{ order.user.email }}</span>
                                </p>
                                <p class="text-xs text-[#64748B] tabular-nums">
                                    Order #{{ order.id }} · {{ order.plan?.name || `Plan #${order.plan_id}` }}
                                </p>
                            </div>
                        </div>

                        <StatusBadge :status="order.status" />
                    </div>

                    <dl class="mt-4 grid grid-cols-3 gap-2 border-t border-slate-100 pt-3 text-xs">
                        <div>
                            <dt class="text-[#64748B]">Start</dt>
                            <dd class="mt-0.5 font-medium text-[#0F172A] tabular-nums">
                                {{ formatDisplayDate(order.promotion_date) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-[#64748B]">End</dt>
                            <dd class="mt-0.5 font-medium text-[#0F172A] tabular-nums">
                                {{ formatDisplayDate(order.promotion_ends_at) }}
                            </dd>
                        </div>
                        <div class="text-right">
                            <dt class="text-[#64748B]">Amount</dt>
                            <dd class="mt-0.5 font-semibold text-[#0F172A] tabular-nums">
                                {{ formatCurrency(order.amount) }}
                            </dd>
                        </div>
                    </dl>
                </article>
            </div>

            <Pagination
                :meta="adminStore.ordersMeta"
                @page-change="handlePageChange"
            />
        </div>
    </section>
</template>
