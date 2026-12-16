<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Mail } from 'lucide-vue-next';
import Pagination from '../../components/Pagination.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import { extractApiError } from '../../services/api';
import { useAdminStore } from '../../stores/admin';
import { formatDisplayDate } from '../../utils/formatters';

const route = useRoute();
const router = useRouter();
const adminStore = useAdminStore();

const currentPage = ref(Math.max(1, Number(route.query.page) || 1));
const loadError = ref('');

const totalCount = computed(() =>
    Number(adminStore.subscribersMeta?.total ?? adminStore.subscribers.length ?? 0),
);

function syncPageQuery(page) {
    const query = page > 1 ? { page: String(page) } : {};
    router.replace({ query }).catch(() => {});
}

async function loadSubscribers(page = currentPage.value) {
    loadError.value = '';
    currentPage.value = page;

    try {
        await adminStore.fetchSubscribers({ page, per_page: 12 });
    } catch (error) {
        if (error?.response?.status !== 429) {
            loadError.value = extractApiError(
                error,
                'Unable to load newsletter subscribers right now.',
            );
        } else {
            loadError.value =
                'Rate limit reached while loading subscribers. Please wait a moment and retry.';
        }
    }
}

function handlePageChange(page) {
    syncPageQuery(page);
    loadSubscribers(page);
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

watch(
    () => route.query,
    (nextQuery) => {
        const nextPage = Math.max(1, Number(nextQuery.page) || 1);
        if (nextPage === currentPage.value) {
            return;
        }

        loadSubscribers(nextPage);
    },
);

onMounted(() => {
    loadSubscribers(currentPage.value);
});
</script>

<template>
    <section class="mx-auto max-w-6xl px-4 py-12 sm:px-6 lg:px-8">
        <!-- Header -->
        <div class="border-b border-slate-200 pb-8">
            <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                Audience Ledger
            </p>
            <h1 class="mt-1 font-serif text-3xl font-medium text-[#0F172A] sm:text-4xl">
                Newsletter subscribers
            </h1>
            <p class="mt-2 max-w-2xl text-sm text-[#475569]">
                Reader email addresses subscribed to the BookBoost featured book digest, ordered newest first.
            </p>
        </div>

        <!-- Count Summary -->
        <div
            v-if="!adminStore.subscribersLoading && !loadError && adminStore.subscribers.length > 0"
            class="mt-6 text-xs text-[#64748B] tabular-nums"
        >
            Showing {{ adminStore.subscribers.length }} of {{ totalCount }}
            {{ totalCount === 1 ? 'subscriber' : 'subscribers' }}
        </div>

        <!-- Loading Skeleton -->
        <div v-if="adminStore.subscribersLoading" class="mt-6 space-y-3 animate-pulse">
            <div
                v-for="n in 5"
                :key="n"
                class="flex items-center justify-between gap-4 rounded-lg border border-slate-200 bg-white p-4"
            >
                <div class="h-4 w-56 rounded bg-slate-200" />
                <div class="h-4 w-24 rounded bg-slate-100" />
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
                @click="loadSubscribers(currentPage)"
            >
                Retry
            </button>
        </div>

        <!-- Empty State -->
        <div
            v-else-if="adminStore.subscribers.length === 0"
            class="mt-8 rounded-lg border border-slate-200 bg-[#F8FAFC] px-6 py-14 text-center"
        >
            <Mail class="mx-auto h-8 w-8 text-slate-400" :stroke-width="1.5" />
            <h2 class="mt-3 font-serif text-xl font-medium text-[#0F172A]">
                No newsletter subscribers yet
            </h2>
            <p class="mx-auto mt-1.5 max-w-md text-sm text-[#475569]">
                Reader email addresses submitted through the homepage or footer newsletter form will appear here.
            </p>
        </div>

        <!-- Subscribers Table & Mobile Cards -->
        <div v-else class="mt-6 space-y-8">
            <!-- Desktop Table -->
            <div class="hidden overflow-hidden rounded-lg border border-slate-200 bg-white lg:block">
                <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-left">
                    <thead class="bg-[#F8FAFC]">
                        <tr>
                            <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                Email Address
                            </th>
                            <th scope="col" class="px-4 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                Status
                            </th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                Subscriber ID
                            </th>
                            <th scope="col" class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                Subscribed
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr
                            v-for="subscriber in adminStore.subscribers"
                            :key="subscriber.id"
                            class="transition hover:bg-slate-50/60"
                        >
                            <td class="px-5 py-4 align-middle text-sm font-medium text-[#0F172A]">
                                {{ subscriber.email }}
                            </td>
                            <td class="px-4 py-4 align-middle">
                                <StatusBadge :status="subscriber.status || 'subscribed'" />
                            </td>
                            <td class="px-4 py-4 text-right align-middle text-xs text-[#64748B] tabular-nums">
                                #{{ subscriber.id }}
                            </td>
                            <td class="px-5 py-4 text-right align-middle text-sm text-[#475569] tabular-nums">
                                {{ formatDisplayDate(subscriber.subscribed_at || subscriber.created_at) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
                </div>
            </div>

            <!-- Mobile Card List -->
            <div class="space-y-3 lg:hidden">
                <article
                    v-for="subscriber in adminStore.subscribers"
                    :key="subscriber.id"
                    class="rounded-lg border border-slate-200 bg-white p-4"
                >
                    <div class="flex items-start justify-between gap-3">
                        <p class="min-w-0 truncate text-sm font-medium text-[#0F172A]">
                            {{ subscriber.email }}
                        </p>
                        <StatusBadge :status="subscriber.status || 'subscribed'" />
                    </div>
                    <div class="mt-2 flex items-center justify-between border-t border-slate-100 pt-2 text-xs text-[#475569] tabular-nums">
                        <span>Subscribed {{ formatDisplayDate(subscriber.subscribed_at || subscriber.created_at) }}</span>
                        <span class="text-[#64748B]">#{{ subscriber.id }}</span>
                    </div>
                </article>
            </div>

            <Pagination
                :meta="adminStore.subscribersMeta"
                @page-change="handlePageChange"
            />
        </div>
    </section>
</template>
