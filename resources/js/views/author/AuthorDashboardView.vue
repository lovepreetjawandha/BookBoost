<script setup>
import { computed, onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import {
    AlertCircle,
    ArrowRight,
    BookOpen,
    Megaphone,
    Plus,
    ReceiptText,
    Sparkles,
} from 'lucide-vue-next';
import BookCoverImage from '../../components/BookCoverImage.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import { extractApiError } from '../../services/api';
import { useAuthStore } from '../../stores/auth';
import { useBooksStore } from '../../stores/books';
import { usePromotionsStore } from '../../stores/promotions';
import { authorBookEditRoute, authorPromoteRoute } from '../../utils/bookRoutes';
import { resolveBookCoverUrl } from '../../utils/coverUrl';
import { formatCurrency, formatDisplayDate } from '../../utils/formatters';

const authStore = useAuthStore();
const booksStore = useBooksStore();
const promotionsStore = usePromotionsStore();

const loading = ref(true);
const loadError = ref('');

const totalBooksCount = computed(() =>
    Number(booksStore.authorMeta?.total ?? booksStore.authorBooks.length ?? 0),
);

const publishedBooksCount = computed(
    () => booksStore.authorBooks.filter((book) => book.status === 'published').length,
);

const draftBooksCount = computed(
    () => booksStore.authorBooks.filter((book) => book.status === 'draft').length,
);

const featuredBooksCount = computed(
    () => booksStore.authorBooks.filter((book) => Boolean(book.is_featured)).length,
);

const totalOrdersCount = computed(() =>
    Number(promotionsStore.ordersMeta?.total ?? promotionsStore.orders.length ?? 0),
);

const paidOrdersCount = computed(
    () => promotionsStore.orders.filter((order) => order.status === 'paid').length,
);

const recentBooks = computed(() => booksStore.authorBooks.slice(0, 5));
const recentOrders = computed(() => promotionsStore.orders.slice(0, 5));

async function loadWorkspace() {
    loading.value = true;
    loadError.value = '';

    try {
        await Promise.all([
            booksStore.fetchAuthorBooks({ page: 1, per_page: 50 }),
            promotionsStore.fetchMyPromotions({ page: 1, per_page: 12 }),
        ]);
    } catch (error) {
        if (error?.response?.status !== 429) {
            loadError.value = extractApiError(
                error,
                'Unable to load your author workspace right now.',
            );
        } else {
            loadError.value = 'Rate limit reached while loading your workspace. Please wait a moment and retry.';
        }
    } finally {
        loading.value = false;
    }
}

onMounted(() => {
    loadWorkspace();
});
</script>

<template>
    <section class="mx-auto max-w-6xl px-4 py-12 sm:px-6 lg:px-8">
        <!-- Workspace Header -->
        <div class="flex flex-col justify-between gap-6 border-b border-slate-200 pb-8 md:flex-row md:items-end">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                    Author Workspace
                </p>
                <h1 class="mt-1 font-serif text-3xl font-medium text-[#0F172A] sm:text-4xl">
                    Author dashboard
                </h1>
                <p class="mt-2 max-w-2xl text-sm text-[#475569]">
                    Signed in as <span class="font-medium text-[#0F172A]">{{ authStore.user?.name || 'Author' }}</span>.
                    Manage your book catalog, schedule featured placements, and review promotion orders.
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <RouterLink
                    :to="{ name: 'author.books.create' }"
                    class="inline-flex items-center gap-2 rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#0F172A] transition hover:bg-slate-50"
                >
                    <Plus class="h-4 w-4 text-[#475569]" :stroke-width="1.5" />
                    <span>Add book</span>
                </RouterLink>
                <RouterLink
                    :to="{ name: 'author.promote' }"
                    class="inline-flex items-center gap-2 rounded-md bg-[#3B499B] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E]"
                >
                    <Megaphone class="h-4 w-4" :stroke-width="1.5" />
                    <span>Promote a book</span>
                </RouterLink>
            </div>
        </div>

        <!-- Loading State -->
        <div v-if="loading" class="mt-8 space-y-8 animate-pulse">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div v-for="n in 4" :key="n" class="rounded-lg border border-slate-200 bg-white p-5">
                    <div class="h-3 w-24 rounded bg-slate-100" />
                    <div class="mt-3 h-8 w-14 rounded bg-slate-200" />
                    <div class="mt-2 h-3 w-32 rounded bg-slate-100" />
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
                @click="loadWorkspace"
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
                            Total Books
                        </p>
                        <BookOpen class="h-4 w-4 text-[#64748B]" :stroke-width="1.5" />
                    </div>
                    <p class="mt-3 font-serif text-3xl font-medium text-[#0F172A] tabular-nums">
                        {{ totalBooksCount }}
                    </p>
                    <p class="mt-1 text-xs text-[#475569] tabular-nums">
                        {{ publishedBooksCount }} published, {{ draftBooksCount }} draft
                    </p>
                </div>

                <div class="rounded-lg border border-slate-200 bg-white p-5">
                    <div class="flex items-center justify-between">
                        <p class="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                            Active Features
                        </p>
                        <Sparkles class="h-4 w-4 text-[#059669]" :stroke-width="1.5" />
                    </div>
                    <p class="mt-3 font-serif text-3xl font-medium text-[#0F172A] tabular-nums">
                        {{ featuredBooksCount }}
                    </p>
                    <p class="mt-1 text-xs text-[#475569]">
                        Currently spotlighted on BookBoost
                    </p>
                </div>

                <div class="rounded-lg border border-slate-200 bg-white p-5">
                    <div class="flex items-center justify-between">
                        <p class="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                            Promotion Orders
                        </p>
                        <ReceiptText class="h-4 w-4 text-[#64748B]" :stroke-width="1.5" />
                    </div>
                    <p class="mt-3 font-serif text-3xl font-medium text-[#0F172A] tabular-nums">
                        {{ totalOrdersCount }}
                    </p>
                    <p class="mt-1 text-xs text-[#475569] tabular-nums">
                        {{ paidOrdersCount }} paid in recent orders
                    </p>
                </div>

                <div class="rounded-lg border border-slate-200 bg-[#F8FAFC] p-5">
                    <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                        Next Step
                    </p>
                    <p class="mt-2 font-serif text-lg font-medium text-[#0F172A]">
                        {{
                            publishedBooksCount > 0
                                ? 'Book a featured placement'
                                : 'Publish your first title'
                        }}
                    </p>
                    <RouterLink
                        :to="publishedBooksCount > 0 ? { name: 'author.promote' } : { name: 'author.books.create' }"
                        class="mt-3 inline-flex items-center gap-1.5 text-sm font-medium text-[#3B499B] transition hover:text-[#2E3A7E]"
                    >
                        <span>{{ publishedBooksCount > 0 ? 'Choose a plan' : 'Add a book' }}</span>
                        <ArrowRight class="h-4 w-4" :stroke-width="1.5" />
                    </RouterLink>
                </div>
            </div>

            <!-- Quick Navigation Desk Tiles -->
            <div class="mt-8 grid grid-cols-1 gap-4 md:grid-cols-3">
                <RouterLink
                    :to="{ name: 'author.books' }"
                    class="group flex items-start justify-between rounded-lg border border-slate-200 bg-white p-5 transition hover:border-slate-300"
                >
                    <div>
                        <h2 class="font-serif text-lg font-medium text-[#0F172A] group-hover:text-[#3B499B]">
                            My books
                        </h2>
                        <p class="mt-1 text-sm text-[#475569]">
                            Create, edit cover art, toggle draft or published status, and manage titles.
                        </p>
                    </div>
                    <ArrowRight class="mt-1 h-4 w-4 shrink-0 text-[#64748B] transition group-hover:translate-x-0.5 group-hover:text-[#3B499B]" :stroke-width="1.5" />
                </RouterLink>

                <RouterLink
                    :to="{ name: 'author.promote' }"
                    class="group flex items-start justify-between rounded-lg border border-slate-200 bg-white p-5 transition hover:border-slate-300"
                >
                    <div>
                        <h2 class="font-serif text-lg font-medium text-[#0F172A] group-hover:text-[#3B499B]">
                            Promote a book
                        </h2>
                        <p class="mt-1 text-sm text-[#475569]">
                            Select a fixed promotion package, pick a start date, and complete Stripe checkout.
                        </p>
                    </div>
                    <ArrowRight class="mt-1 h-4 w-4 shrink-0 text-[#64748B] transition group-hover:translate-x-0.5 group-hover:text-[#3B499B]" :stroke-width="1.5" />
                </RouterLink>

                <RouterLink
                    :to="{ name: 'author.promotions' }"
                    class="group flex items-start justify-between rounded-lg border border-slate-200 bg-white p-5 transition hover:border-slate-300"
                >
                    <div>
                        <h2 class="font-serif text-lg font-medium text-[#0F172A] group-hover:text-[#3B499B]">
                            My promotions
                        </h2>
                        <p class="mt-1 text-sm text-[#475569]">
                            Track scheduled promotion windows, payment statuses, and booking receipts.
                        </p>
                    </div>
                    <ArrowRight class="mt-1 h-4 w-4 shrink-0 text-[#64748B] transition group-hover:translate-x-0.5 group-hover:text-[#3B499B]" :stroke-width="1.5" />
                </RouterLink>
            </div>

            <!-- Recent Books & Recent Promotion Orders -->
            <div class="mt-10 grid grid-cols-1 gap-8 lg:grid-cols-2">
                <!-- Recent Books Panel -->
                <div class="rounded-lg border border-slate-200 bg-white">
                    <div class="flex items-center justify-between border-b border-slate-200 px-5 py-4">
                        <h2 class="font-serif text-xl font-medium text-[#0F172A]">
                            Recent books
                        </h2>
                        <RouterLink
                            :to="{ name: 'author.books' }"
                            class="text-sm font-medium text-[#3B499B] transition hover:text-[#2E3A7E]"
                        >
                            View all
                        </RouterLink>
                    </div>

                    <div v-if="recentBooks.length === 0" class="px-5 py-10 text-center">
                        <BookOpen class="mx-auto h-7 w-7 text-slate-400" :stroke-width="1.5" />
                        <p class="mt-2.5 text-sm font-medium text-[#0F172A]">
                            No books in your desk yet
                        </p>
                        <p class="mt-1 text-xs text-[#64748B]">
                            Add a book to list it in the catalog or schedule a promotion.
                        </p>
                        <RouterLink
                            :to="{ name: 'author.books.create' }"
                            class="mt-4 inline-flex items-center gap-1.5 rounded-md bg-[#3B499B] px-3.5 py-2 text-xs font-medium text-white transition hover:bg-[#2E3A7E]"
                        >
                            <Plus class="h-3.5 w-3.5" :stroke-width="1.5" />
                            <span>Add book</span>
                        </RouterLink>
                    </div>

                    <ul v-else class="divide-y divide-slate-100">
                        <li
                            v-for="book in recentBooks"
                            :key="book.public_token ?? book.id"
                            class="flex items-center justify-between gap-4 px-5 py-3.5"
                        >
                            <div class="flex min-w-0 items-center gap-3.5">
                                <div class="h-14 w-10 shrink-0 overflow-hidden rounded border border-slate-200 bg-[#F8FAFC]">
                                    <BookCoverImage
                                        :src="resolveBookCoverUrl(book)"
                                        :alt="`Cover for ${book.title}`"
                                        :status="book.status"
                                    />
                                </div>
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-medium text-[#0F172A]">
                                        {{ book.title }}
                                    </p>
                                    <div class="mt-1 flex flex-wrap items-center gap-1.5">
                                        <StatusBadge :status="book.status" />
                                        <span
                                            v-if="book.genre?.name"
                                            class="inline-flex items-center rounded-full border border-slate-200 bg-[#F8FAFC] px-2 py-0.5 text-xs font-medium text-[#475569]"
                                        >
                                            {{ book.genre.name }}
                                        </span>
                                        <StatusBadge
                                            v-if="book.is_featured"
                                            status="featured"
                                            label="Featured"
                                        />
                                        <StatusBadge
                                            v-else-if="book.upcoming_promotion_plan"
                                            status="scheduled"
                                            label="Scheduled"
                                        />
                                        <StatusBadge
                                            v-else-if="book.promotion_cooldown?.blocked"
                                            status="pending"
                                            label="Cooldown"
                                        />
                                        <span class="text-xs text-[#64748B] tabular-nums">
                                            {{ formatCurrency(book.price) }}
                                        </span>
                                    </div>
                                </div>
                            </div>

                            <div class="flex shrink-0 items-center gap-2">
                                <button
                                    v-if="book.status === 'published' && (book.promotion_cooldown?.blocked || book.is_featured || book.upcoming_promotion_plan)"
                                    type="button"
                                    disabled
                                    :title="book.promotion_cooldown?.reason || 'This book already has an active or scheduled promotion.'"
                                    class="cursor-not-allowed rounded-md border border-slate-200 bg-slate-50 px-2.5 py-1 text-xs font-medium text-slate-400"
                                >
                                    {{ book.is_featured ? 'Promoted' : book.upcoming_promotion_plan ? 'Scheduled' : 'Cooldown' }}
                                </button>
                                <RouterLink
                                    v-else-if="book.status === 'published'"
                                    :to="authorPromoteRoute(book)"
                                    class="rounded-md border border-slate-200 bg-white px-2.5 py-1 text-xs font-medium text-[#3B499B] transition hover:bg-slate-50"
                                >
                                    Promote
                                </RouterLink>
                                <RouterLink
                                    v-if="authorBookEditRoute(book)"
                                    :to="authorBookEditRoute(book)"
                                    class="rounded-md border border-slate-200 bg-white px-2.5 py-1 text-xs font-medium text-[#475569] transition hover:bg-slate-50 hover:text-[#0F172A]"
                                >
                                    Edit
                                </RouterLink>
                            </div>
                        </li>
                    </ul>
                </div>

                <!-- Recent Orders Panel -->
                <div class="rounded-lg border border-slate-200 bg-white">
                    <div class="flex items-center justify-between border-b border-slate-200 px-5 py-4">
                        <h2 class="font-serif text-xl font-medium text-[#0F172A]">
                            Recent promotion orders
                        </h2>
                        <RouterLink
                            :to="{ name: 'author.promotions' }"
                            class="text-sm font-medium text-[#3B499B] transition hover:text-[#2E3A7E]"
                        >
                            View all
                        </RouterLink>
                    </div>

                    <div v-if="recentOrders.length === 0" class="px-5 py-10 text-center">
                        <Megaphone class="mx-auto h-7 w-7 text-slate-400" :stroke-width="1.5" />
                        <p class="mt-2.5 text-sm font-medium text-[#0F172A]">
                            No promotion bookings yet
                        </p>
                        <p class="mt-1 text-xs text-[#64748B]">
                            Feature a published book on the homepage and newsletter when you are ready.
                        </p>
                        <RouterLink
                            :to="{ name: 'author.promote' }"
                            class="mt-4 inline-flex items-center gap-1.5 rounded-md border border-slate-200 bg-white px-3.5 py-2 text-xs font-medium text-[#0F172A] transition hover:bg-slate-50"
                        >
                            <span>Explore promotion plans</span>
                        </RouterLink>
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
                                <p class="mt-0.5 text-xs text-[#475569] tabular-nums">
                                    {{ order.plan?.name || 'Promotion plan' }}
                                    · {{ formatDisplayDate(order.promotion_date) }} to {{ formatDisplayDate(order.promotion_ends_at) }}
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
            </div>
        </template>
    </section>
</template>
