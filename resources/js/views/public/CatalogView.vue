<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { BookOpen, Search, X } from 'lucide-vue-next';
import BookCard from '../../components/BookCard.vue';
import Pagination from '../../components/Pagination.vue';
import { useBooksStore } from '../../stores/books';

const route = useRoute();
const router = useRouter();
const booksStore = useBooksStore();

const searchQuery = ref(
    typeof route.query.search === 'string' ? route.query.search : '',
);
const currentPage = ref(Math.max(1, Number(route.query.page) || 1));
const loadError = ref('');

let debounceTimer = null;
let skipSearchWatcher = false;

const totalCount = computed(() => Number(booksStore.publicMeta?.total ?? booksStore.publicBooks.length ?? 0));
const hasActiveSearch = computed(() => searchQuery.value.trim().length > 0);

function syncRouteQuery(page, search) {
    const query = {};
    const trimmed = search.trim();
    if (trimmed) {
        query.search = trimmed;
    }
    if (page > 1) {
        query.page = String(page);
    }

    router.replace({ query }).catch(() => {});
}

async function loadCatalog(page = currentPage.value, search = searchQuery.value) {
    loadError.value = '';
    currentPage.value = page;

    try {
        await booksStore.fetchPublicBooks({
            page,
            per_page: 12,
            search,
        });
    } catch {
        loadError.value = 'Unable to load the book catalog right now.';
    }
}

watch(searchQuery, (nextValue) => {
    if (skipSearchWatcher) {
        skipSearchWatcher = false;
        return;
    }

    if (debounceTimer) {
        clearTimeout(debounceTimer);
    }

    debounceTimer = setTimeout(() => {
        syncRouteQuery(1, nextValue);
        loadCatalog(1, nextValue);
    }, 300);
});

function handlePageChange(page) {
    syncRouteQuery(page, searchQuery.value);
    loadCatalog(page, searchQuery.value);
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function clearSearch() {
    if (debounceTimer) {
        clearTimeout(debounceTimer);
    }
    skipSearchWatcher = true;
    searchQuery.value = '';
    syncRouteQuery(1, '');
    loadCatalog(1, '');
}

watch(
    () => route.query,
    (nextQuery) => {
        const nextSearch = typeof nextQuery.search === 'string' ? nextQuery.search : '';
        const nextPage = Math.max(1, Number(nextQuery.page) || 1);

        if (nextSearch.trim() === searchQuery.value.trim() && nextPage === currentPage.value) {
            return;
        }

        if (debounceTimer) {
            clearTimeout(debounceTimer);
        }

        if (nextSearch !== searchQuery.value) {
            skipSearchWatcher = true;
            searchQuery.value = nextSearch;
        }

        loadCatalog(nextPage, nextSearch);
    },
);

onMounted(() => {
    loadCatalog(currentPage.value, searchQuery.value);
});

onBeforeUnmount(() => {
    if (debounceTimer) {
        clearTimeout(debounceTimer);
    }
});
</script>

<template>
    <section class="mx-auto max-w-6xl px-4 py-12 sm:px-6 lg:px-8">
        <!-- Header & Search Toolbar -->
        <div class="flex flex-col justify-between gap-6 border-b border-slate-200 pb-8 md:flex-row md:items-end">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                    Public Catalog
                </p>
                <h1 class="mt-1 font-serif text-3xl font-medium text-[#0F172A] sm:text-4xl">
                    Published books
                </h1>
                <p class="mt-2 max-w-xl text-sm text-[#475569]">
                    Browse titles from independent authors. Currently featured books appear first.
                </p>
            </div>

            <div class="w-full md:w-80">
                <label for="catalog-search" class="sr-only">
                    Search books by title, description, or author
                </label>
                <div class="relative">
                    <Search
                        class="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-[#64748B]"
                        :stroke-width="1.5"
                    />
                    <input
                        id="catalog-search"
                        v-model="searchQuery"
                        type="search"
                        placeholder="Search by title, author, or keyword..."
                        class="w-full rounded-md border border-slate-200 bg-white py-2 pl-9 pr-9 text-sm text-[#0F172A] placeholder:text-[#64748B] focus:border-[#3B499B] focus:outline-none"
                    />
                    <button
                        v-if="hasActiveSearch"
                        type="button"
                        aria-label="Clear search"
                        class="absolute right-2.5 top-2 rounded p-0.5 text-[#64748B] transition hover:bg-slate-100 hover:text-[#0F172A]"
                        @click="clearSearch"
                    >
                        <X class="h-4 w-4" :stroke-width="1.5" />
                    </button>
                </div>
            </div>
        </div>

        <!-- Results Meta Bar -->
        <div
            v-if="!booksStore.publicLoading && !loadError"
            class="mt-6 flex flex-wrap items-center justify-between gap-3 text-xs text-[#64748B]"
        >
            <p class="tabular-nums">
                Showing {{ booksStore.publicBooks.length }} of {{ totalCount }}
                {{ totalCount === 1 ? 'book' : 'books' }}
                <span v-if="hasActiveSearch">
                    for "<span class="font-medium text-[#0F172A]">{{ searchQuery.trim() }}</span>"
                </span>
            </p>
            <button
                v-if="hasActiveSearch"
                type="button"
                class="font-medium text-[#3B499B] transition hover:text-[#2E3A7E]"
                @click="clearSearch"
            >
                Reset filter
            </button>
        </div>

        <!-- Loading Skeleton Grid -->
        <div
            v-if="booksStore.publicLoading"
            class="mt-6 grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4"
        >
            <div
                v-for="n in 8"
                :key="n"
                class="animate-pulse overflow-hidden rounded-lg border border-slate-200 bg-white"
            >
                <div class="aspect-[3/4] border-b border-slate-200 bg-slate-100" />
                <div class="space-y-2.5 p-4">
                    <div class="flex justify-between gap-2">
                        <div class="h-3 w-1/3 rounded bg-slate-100" />
                        <div class="h-3 w-12 rounded bg-slate-200" />
                    </div>
                    <div class="h-5 w-4/5 rounded bg-slate-200" />
                    <div class="h-3 w-full rounded bg-slate-100" />
                </div>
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
                @click="loadCatalog(currentPage, searchQuery)"
            >
                Retry
            </button>
        </div>

        <!-- Empty State -->
        <div
            v-else-if="booksStore.publicBooks.length === 0"
            class="mt-8 rounded-lg border border-slate-200 bg-[#F8FAFC] px-6 py-14 text-center"
        >
            <BookOpen class="mx-auto h-8 w-8 text-slate-400" :stroke-width="1.5" />
            <h2 class="mt-3 font-serif text-xl font-medium text-[#0F172A]">
                {{ hasActiveSearch ? 'No matching books found' : 'No published books yet' }}
            </h2>
            <p class="mx-auto mt-1.5 max-w-md text-sm text-[#475569]">
                {{
                    hasActiveSearch
                        ? 'Try a different title, author name, or clear the search filter to view the full catalog.'
                        : 'Check back soon as independent authors publish new titles to the catalog.'
                }}
            </p>
            <button
                v-if="hasActiveSearch"
                type="button"
                class="mt-5 inline-flex items-center gap-1.5 rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#0F172A] transition hover:bg-slate-50"
                @click="clearSearch"
            >
                <X class="h-4 w-4" :stroke-width="1.5" />
                <span>Clear search</span>
            </button>
        </div>

        <!-- Catalog Grid + Pagination -->
        <div v-else class="mt-6 space-y-10">
            <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                <BookCard
                    v-for="book in booksStore.publicBooks"
                    :key="book.id"
                    :book="book"
                />
            </div>

            <Pagination
                :meta="booksStore.publicMeta"
                @page-change="handlePageChange"
            />
        </div>
    </section>
</template>
