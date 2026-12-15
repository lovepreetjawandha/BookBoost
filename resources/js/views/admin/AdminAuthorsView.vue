<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Users } from 'lucide-vue-next';
import Pagination from '../../components/Pagination.vue';
import { extractApiError } from '../../services/api';
import { useAdminStore } from '../../stores/admin';
import { formatDisplayDate } from '../../utils/formatters';

const route = useRoute();
const router = useRouter();
const adminStore = useAdminStore();

const currentPage = ref(Math.max(1, Number(route.query.page) || 1));
const loadError = ref('');

const totalCount = computed(() =>
    Number(adminStore.authorsMeta?.total ?? adminStore.authors.length ?? 0),
);

function syncPageQuery(page) {
    const query = page > 1 ? { page: String(page) } : {};
    router.replace({ query }).catch(() => {});
}

async function loadAuthors(page = currentPage.value) {
    loadError.value = '';
    currentPage.value = page;

    try {
        await adminStore.fetchAuthors({ page, per_page: 12 });
    } catch (error) {
        if (error?.response?.status !== 429) {
            loadError.value = extractApiError(
                error,
                'Unable to load registered authors right now.',
            );
        } else {
            loadError.value =
                'Rate limit reached while loading authors. Please wait a moment and retry.';
        }
    }
}

function handlePageChange(page) {
    syncPageQuery(page);
    loadAuthors(page);
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

watch(
    () => route.query,
    (nextQuery) => {
        const nextPage = Math.max(1, Number(nextQuery.page) || 1);
        if (nextPage === currentPage.value) {
            return;
        }

        loadAuthors(nextPage);
    },
);

onMounted(() => {
    loadAuthors(currentPage.value);
});
</script>

<template>
    <section class="mx-auto max-w-6xl px-4 py-12 sm:px-6 lg:px-8">
        <!-- Header -->
        <div class="border-b border-slate-200 pb-8">
            <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                Author Directory
            </p>
            <h1 class="mt-1 font-serif text-3xl font-medium text-[#0F172A] sm:text-4xl">
                Authors
            </h1>
            <p class="mt-2 max-w-2xl text-sm text-[#475569]">
                Registered author accounts on BookBoost with catalog book totals and join dates.
            </p>
        </div>

        <!-- Count Summary -->
        <div
            v-if="!adminStore.authorsLoading && !loadError && adminStore.authors.length > 0"
            class="mt-6 text-xs text-[#64748B] tabular-nums"
        >
            Showing {{ adminStore.authors.length }} of {{ totalCount }}
            {{ totalCount === 1 ? 'author' : 'authors' }}
        </div>

        <!-- Loading Skeleton -->
        <div v-if="adminStore.authorsLoading" class="mt-6 space-y-3 animate-pulse">
            <div
                v-for="n in 5"
                :key="n"
                class="flex items-center justify-between gap-4 rounded-lg border border-slate-200 bg-white p-4"
            >
                <div class="space-y-2">
                    <div class="h-4 w-40 rounded bg-slate-200" />
                    <div class="h-3 w-52 rounded bg-slate-100" />
                </div>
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
                @click="loadAuthors(currentPage)"
            >
                Retry
            </button>
        </div>

        <!-- Empty State -->
        <div
            v-else-if="adminStore.authors.length === 0"
            class="mt-8 rounded-lg border border-slate-200 bg-[#F8FAFC] px-6 py-14 text-center"
        >
            <Users class="mx-auto h-8 w-8 text-slate-400" :stroke-width="1.5" />
            <h2 class="mt-3 font-serif text-xl font-medium text-[#0F172A]">
                No authors registered yet
            </h2>
            <p class="mx-auto mt-1.5 max-w-md text-sm text-[#475569]">
                Author accounts will appear here as writers register to list and promote their books.
            </p>
        </div>

        <!-- Authors Table & Mobile Cards -->
        <div v-else class="mt-6 space-y-8">
            <!-- Desktop Table -->
            <div class="hidden overflow-hidden rounded-lg border border-slate-200 bg-white lg:block">
                <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-left">
                    <thead class="bg-[#F8FAFC]">
                        <tr>
                            <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                Author
                            </th>
                            <th scope="col" class="px-4 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                Email
                            </th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                Books
                            </th>
                            <th scope="col" class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                Joined
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr
                            v-for="author in adminStore.authors"
                            :key="author.id"
                            class="transition hover:bg-slate-50/60"
                        >
                            <td class="px-5 py-4 align-middle">
                                <p class="font-serif text-base font-medium text-[#0F172A]">
                                    {{ author.name }}
                                </p>
                                <p class="mt-0.5 text-xs text-[#64748B] tabular-nums">
                                    Author #{{ author.id }}
                                </p>
                            </td>
                            <td class="px-4 py-4 align-middle text-sm text-[#475569]">
                                {{ author.email }}
                            </td>
                            <td class="px-4 py-4 text-right align-middle text-sm font-semibold text-[#0F172A] tabular-nums">
                                {{ author.books_count ?? 0 }}
                            </td>
                            <td class="px-5 py-4 text-right align-middle text-sm text-[#475569] tabular-nums">
                                {{ formatDisplayDate(author.created_at) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
                </div>
            </div>

            <!-- Mobile Card List -->
            <div class="space-y-4 lg:hidden">
                <article
                    v-for="author in adminStore.authors"
                    :key="author.id"
                    class="rounded-lg border border-slate-200 bg-white p-4"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h2 class="truncate font-serif text-base font-medium text-[#0F172A]">
                                {{ author.name }}
                            </h2>
                            <p class="mt-0.5 truncate text-xs text-[#475569]">
                                {{ author.email }}
                            </p>
                        </div>
                        <span class="shrink-0 text-xs text-[#64748B] tabular-nums">
                            #{{ author.id }}
                        </span>
                    </div>

                    <dl class="mt-4 grid grid-cols-2 gap-2 border-t border-slate-100 pt-3 text-xs">
                        <div>
                            <dt class="text-[#64748B]">Books</dt>
                            <dd class="mt-0.5 font-semibold text-[#0F172A] tabular-nums">
                                {{ author.books_count ?? 0 }}
                            </dd>
                        </div>
                        <div class="text-right">
                            <dt class="text-[#64748B]">Joined</dt>
                            <dd class="mt-0.5 font-medium text-[#0F172A] tabular-nums">
                                {{ formatDisplayDate(author.created_at) }}
                            </dd>
                        </div>
                    </dl>
                </article>
            </div>

            <Pagination
                :meta="adminStore.authorsMeta"
                @page-change="handlePageChange"
            />
        </div>
    </section>
</template>
