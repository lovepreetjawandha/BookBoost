<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import { ArrowLeft, BookOpen, Calendar, ChevronRight, Mail, User } from 'lucide-vue-next';
import StatusBadge from '../../components/StatusBadge.vue';
import api from '../../services/api';
import { useAuthStore } from '../../stores/auth';
import { useBooksStore } from '../../stores/books';
import {
    extractCampaignDeliveryToken,
    markCampaignProceeded,
} from '../../utils/campaignAnalytics';
import { resolveBookCoverUrl } from '../../utils/coverUrl';

const route = useRoute();
const authStore = useAuthStore();
const booksStore = useBooksStore();

const notFound = ref(false);
const loadError = ref('');

const book = computed(() => booksStore.currentBook);

const formattedPrice = computed(() => {
    const numeric = Number(book.value?.price ?? 0);
    return `$${numeric.toFixed(2)}`;
});

const formattedCreatedAt = computed(() => {
    if (!book.value?.created_at) {
        return null;
    }

    const parsed = new Date(book.value.created_at);
    if (Number.isNaN(parsed.getTime())) {
        return null;
    }

    return parsed.toLocaleDateString('en-US', {
        year: 'numeric',
        month: 'long',
        day: 'numeric',
    });
});

async function loadBook(publicToken) {
    notFound.value = false;
    loadError.value = '';
    booksStore.currentBook = null;

    if (!publicToken) {
        notFound.value = true;
        return;
    }

    try {
        const loaded = await booksStore.fetchPublicBook(publicToken);
        if (!loaded) {
            notFound.value = true;
            return;
        }
        document.title = `${loaded.title} — BookBoost`;

        if (typeof window !== 'undefined') {
            const deliveryToken = extractCampaignDeliveryToken(route.query, window.sessionStorage);
            if (deliveryToken) {
                markCampaignProceeded(deliveryToken, window.sessionStorage, api);
            }
        }
    } catch (error) {
        if (error?.response?.status === 404) {
            notFound.value = true;
        } else {
            loadError.value = 'Unable to load book details right now.';
        }
    }
}

watch(
    () => route.params.publicToken,
    (nextToken, prevToken) => {
        if (nextToken && nextToken !== prevToken) {
            loadBook(nextToken);
        }
    },
);

onMounted(() => {
    loadBook(route.params.publicToken);
});
</script>

<template>
    <section class="mx-auto max-w-6xl px-4 py-12 sm:px-6 lg:px-8">
        <!-- Loading State -->
        <div v-if="booksStore.currentBookLoading" class="animate-pulse">
            <div class="h-4 w-48 rounded bg-slate-200" />
            <div class="mt-8 grid gap-10 lg:grid-cols-12">
                <div class="lg:col-span-5">
                    <div class="aspect-[3/4] rounded-lg border border-slate-200 bg-slate-100" />
                </div>
                <div class="space-y-4 lg:col-span-7">
                    <div class="h-5 w-24 rounded-full bg-slate-100" />
                    <div class="h-10 w-3/4 rounded bg-slate-200" />
                    <div class="h-4 w-40 rounded bg-slate-100" />
                    <div class="h-7 w-24 rounded bg-slate-200" />
                    <div class="space-y-2 pt-4">
                        <div class="h-4 w-full rounded bg-slate-100" />
                        <div class="h-4 w-full rounded bg-slate-100" />
                        <div class="h-4 w-2/3 rounded bg-slate-100" />
                    </div>
                </div>
            </div>
        </div>

        <!-- 404 / Missing Book State -->
        <div
            v-else-if="notFound"
            class="mx-auto max-w-xl rounded-lg border border-slate-200 bg-[#F8FAFC] px-6 py-14 text-center"
        >
            <BookOpen class="mx-auto h-9 w-9 text-slate-400" :stroke-width="1.5" />
            <p class="mt-4 text-xs font-semibold uppercase tracking-wider text-[#64748B] tabular-nums">
                404
            </p>
            <h1 class="mt-1 font-serif text-3xl font-medium text-[#0F172A]">
                Book not found
            </h1>
            <p class="mt-2 text-sm leading-relaxed text-[#475569]">
                This title may have been unpublished, removed, or the link may be incorrect.
            </p>
            <div class="mt-6 flex flex-wrap justify-center gap-3">
                <RouterLink
                    :to="{ name: 'books.index' }"
                    class="rounded-md bg-[#3B499B] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E]"
                >
                    Browse catalog
                </RouterLink>
                <RouterLink
                    :to="{ name: 'home' }"
                    class="rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#0F172A] transition hover:bg-slate-50"
                >
                    Return home
                </RouterLink>
            </div>
        </div>

        <!-- Network / Unexpected Error State -->
        <div
            v-else-if="loadError"
            class="mx-auto max-w-xl rounded-lg border border-slate-200 bg-[#F8FAFC] p-6 text-center"
            role="alert"
        >
            <p class="text-sm text-[#475569]">{{ loadError }}</p>
            <div class="mt-4 flex justify-center gap-3">
                <button
                    type="button"
                    class="rounded-md bg-[#3B499B] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E]"
                    @click="loadBook(route.params.publicToken)"
                >
                    Try again
                </button>
                <RouterLink
                    :to="{ name: 'books.index' }"
                    class="rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#0F172A] transition hover:bg-slate-50"
                >
                    Back to catalog
                </RouterLink>
            </div>
        </div>

        <!-- Loaded Book Detail -->
        <div v-else-if="book">
            <!-- Breadcrumb -->
            <nav aria-label="Breadcrumb" class="flex flex-wrap items-center gap-1.5 text-xs text-[#64748B]">
                <RouterLink :to="{ name: 'home' }" class="transition hover:text-[#0F172A]">
                    Home
                </RouterLink>
                <ChevronRight class="h-3.5 w-3.5 text-slate-400" :stroke-width="1.5" />
                <RouterLink :to="{ name: 'books.index' }" class="transition hover:text-[#0F172A]">
                    Books
                </RouterLink>
                <ChevronRight class="h-3.5 w-3.5 text-slate-400" :stroke-width="1.5" />
                <span class="font-medium text-[#0F172A] line-clamp-1">{{ book.title }}</span>
            </nav>

            <div class="mt-8 grid items-start gap-10 lg:grid-cols-12">
                <!-- Cover Column -->
                <div class="lg:col-span-5">
                    <div
                        class="aspect-[3/4] overflow-hidden rounded-lg border border-slate-200 bg-[#F8FAFC]"
                    >
                        <img
                            v-if="resolveBookCoverUrl(book)"
                            :src="resolveBookCoverUrl(book)"
                            :alt="`Cover for ${book.title}`"
                            class="h-full w-full object-cover"
                        />
                        <div
                            v-else
                            class="flex h-full w-full flex-col items-center justify-center gap-4 px-8 text-center text-[#64748B]"
                        >
                            <BookOpen class="h-12 w-12 text-slate-400" :stroke-width="1.5" />
                            <p class="font-serif text-lg text-[#475569]">
                                {{ book.title }}
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Details Column -->
                <div class="lg:col-span-7">
                    <div v-if="book.is_featured || book.genre?.name" class="mb-4 flex flex-wrap items-center gap-2">
                        <span
                            v-if="book.genre?.name"
                            class="inline-flex items-center rounded-full border border-slate-200 bg-[#F8FAFC] px-3 py-0.5 text-xs font-medium text-[#475569]"
                        >
                            {{ book.genre.name }}
                        </span>
                        <StatusBadge v-if="book.is_featured" status="featured" label="Featured" />
                        <span
                            v-if="book.is_featured && book.active_promotion_plan?.name"
                            class="inline-flex items-center rounded-full border border-slate-200 bg-[#F8FAFC] px-3 py-0.5 text-xs font-medium text-[#475569]"
                        >
                            {{ book.active_promotion_plan.name }}
                        </span>
                    </div>

                    <h1 class="font-serif text-3xl font-medium tracking-tight text-[#0F172A] sm:text-4xl">
                        {{ book.title }}
                    </h1>

                    <div class="mt-3 flex flex-wrap items-center gap-x-6 gap-y-2 text-sm text-[#475569]">
                        <div v-if="book.author?.name" class="inline-flex items-center gap-1.5">
                            <User class="h-4 w-4 text-[#64748B]" :stroke-width="1.5" />
                            <span>By <strong class="font-medium text-[#0F172A]">{{ book.author.name }}</strong></span>
                        </div>
                        <div v-if="formattedCreatedAt" class="inline-flex items-center gap-1.5">
                            <Calendar class="h-4 w-4 text-[#64748B]" :stroke-width="1.5" />
                            <span>Listed {{ formattedCreatedAt }}</span>
                        </div>
                    </div>

                    <div class="mt-6 border-y border-slate-200 py-5">
                        <p class="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                            List price
                        </p>
                        <p class="mt-1 font-serif text-3xl font-medium text-[#0F172A] tabular-nums">
                            {{ formattedPrice }}
                        </p>
                    </div>

                    <div class="mt-6">
                        <h2 class="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                            Synopsis
                        </h2>
                        <p class="mt-3 whitespace-pre-line text-base leading-relaxed text-[#475569]">
                            {{ book.description }}
                        </p>
                    </div>

                    <div
                        v-if="book.is_featured && book.active_promotion_plan?.promotion_ends_at"
                        class="mt-6 rounded-lg border border-slate-200 bg-[#F8FAFC] p-4 text-xs text-[#475569]"
                    >
                        Currently featured under the
                        <span class="font-medium text-[#0F172A]">{{ book.active_promotion_plan.name }}</span>
                        placement through
                        <span class="font-medium text-[#0F172A] tabular-nums">{{ book.active_promotion_plan.promotion_ends_at }}</span>.
                    </div>

                    <div class="mt-8 flex flex-wrap items-center gap-3 border-t border-slate-200 pt-6">
                        <RouterLink
                            :to="{ name: 'books.index' }"
                            class="inline-flex items-center gap-2 rounded-md border border-slate-200 bg-white px-4 py-2.5 text-sm font-medium text-[#0F172A] transition hover:bg-[#F8FAFC]"
                        >
                            <ArrowLeft class="h-4 w-4" :stroke-width="1.5" />
                            <span>Back to catalog</span>
                        </RouterLink>

                        <RouterLink
                            :to="{ name: 'contact' }"
                            class="inline-flex items-center gap-2 rounded-md bg-[#3B499B] px-4 py-2.5 text-sm font-medium text-white transition hover:bg-[#2E3A7E]"
                        >
                            <Mail class="h-4 w-4" :stroke-width="1.5" />
                            <span>Inquire about this title</span>
                        </RouterLink>

                        <RouterLink
                            v-if="!authStore.isAuthenticated"
                            :to="{ name: 'register' }"
                            class="ml-auto text-sm font-medium text-[#3B499B] transition hover:text-[#2E3A7E]"
                        >
                            Publish your own book
                        </RouterLink>
                    </div>
                </div>
            </div>
        </div>
    </section>
</template>
