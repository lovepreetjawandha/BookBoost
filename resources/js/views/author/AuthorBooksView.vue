<script setup>
import { computed, onMounted, ref } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import {
    AlertCircle,
    BookOpen,
    ExternalLink,
    Megaphone,
    Pencil,
    Plus,
    Trash2,
    X,
} from 'lucide-vue-next';
import BookCoverImage from '../../components/BookCoverImage.vue';
import ConfirmModal from '../../components/ConfirmModal.vue';
import Pagination from '../../components/Pagination.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import { extractApiError } from '../../services/api';
import { useBooksStore } from '../../stores/books';
import { useToastStore } from '../../stores/toast';
import { authorBookEditRoute, authorPromoteRoute, bookDetailRoute } from '../../utils/bookRoutes';
import { resolveBookCoverUrl } from '../../utils/coverUrl';
import { formatCurrency, formatDisplayDate } from '../../utils/formatters';

const route = useRoute();
const router = useRouter();
const booksStore = useBooksStore();
const toastStore = useToastStore();

const currentPage = ref(Math.max(1, Number(route.query.page) || 1));
const loadError = ref('');
const conflictError = ref('');

const deleteModalOpen = ref(false);
const bookToDelete = ref(null);
const deleting = ref(false);

const totalCount = computed(() =>
    Number(booksStore.authorMeta?.total ?? booksStore.authorBooks.length ?? 0),
);

const deleteModalMessage = computed(() => {
    if (!bookToDelete.value) {
        return 'Are you sure you want to delete this book?';
    }

    return `Delete "${bookToDelete.value.title}"? This removes the book and its cover image permanently. Books with paid promotion orders cannot be deleted.`;
});

function isBookPromotionBlocked(book) {
    return Boolean(
        book?.promotion_cooldown?.blocked ||
        book?.is_featured ||
        book?.upcoming_promotion_plan,
    );
}

function blockedPromoteLabel(book) {
    if (book?.is_featured) {
        return 'Promoted';
    }
    if (book?.upcoming_promotion_plan) {
        return 'Scheduled';
    }
    if (book?.promotion_cooldown?.blocked) {
        return 'Cooldown';
    }
    return 'Promote';
}

function syncPageQuery(page) {
    const query = page > 1 ? { page: String(page) } : {};
    router.replace({ query }).catch(() => {});
}

async function loadBooks(page = currentPage.value) {
    loadError.value = '';
    currentPage.value = page;

    try {
        await booksStore.fetchAuthorBooks({ page, per_page: 12 });
    } catch (error) {
        if (error?.response?.status !== 429) {
            loadError.value = extractApiError(error, 'Unable to load your books right now.');
        } else {
            loadError.value = 'Rate limit reached while loading your books. Please wait a moment and retry.';
        }
    }
}

function handlePageChange(page) {
    syncPageQuery(page);
    loadBooks(page);
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function openDeleteModal(book) {
    conflictError.value = '';
    bookToDelete.value = book;
    deleteModalOpen.value = true;
}

function closeDeleteModal() {
    if (deleting.value) {
        return;
    }

    deleteModalOpen.value = false;
    bookToDelete.value = null;
}

async function confirmDeleteBook() {
    if (!bookToDelete.value?.public_token || deleting.value) {
        return;
    }

    const target = bookToDelete.value;
    deleting.value = true;
    conflictError.value = '';

    try {
        await booksStore.deleteAuthorBook(target.public_token);
        deleteModalOpen.value = false;
        bookToDelete.value = null;
        toastStore.success(`"${target.title}" was deleted.`, 'Book deleted');

        const nextPage =
            booksStore.authorBooks.length === 0 && currentPage.value > 1
                ? currentPage.value - 1
                : currentPage.value;

        syncPageQuery(nextPage);
        await loadBooks(nextPage);
    } catch (error) {
        const status = error?.response?.status;
        deleteModalOpen.value = false;
        bookToDelete.value = null;

        if (status === 409) {
            const message = extractApiError(
                error,
                'Cannot delete a book with paid promotion orders.',
            );
            conflictError.value = `"${target.title}": ${message}`;
            toastStore.error(message, 'Cannot delete book');
        } else if (status !== 429) {
            toastStore.error(
                extractApiError(error, 'Unable to delete this book right now.'),
                'Delete failed',
            );
        }
    } finally {
        deleting.value = false;
    }
}

onMounted(() => {
    loadBooks(currentPage.value);
});
</script>

<template>
    <section class="mx-auto max-w-6xl px-4 py-12 sm:px-6 lg:px-8">
        <!-- Header -->
        <div class="flex flex-col justify-between gap-6 border-b border-slate-200 pb-8 md:flex-row md:items-end">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                    Author Catalog
                </p>
                <h1 class="mt-1 font-serif text-3xl font-medium text-[#0F172A] sm:text-4xl">
                    My books
                </h1>
                <p class="mt-2 max-w-2xl text-sm text-[#475569]">
                    Manage your titles, cover images, and publication status. Published books are eligible for featured promotions.
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <RouterLink
                    :to="{ name: 'author.promote' }"
                    class="inline-flex items-center gap-2 rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#0F172A] transition hover:bg-slate-50"
                >
                    <Megaphone class="h-4 w-4 text-[#475569]" :stroke-width="1.5" />
                    <span>Promote a book</span>
                </RouterLink>
                <RouterLink
                    :to="{ name: 'author.books.create' }"
                    class="inline-flex items-center gap-2 rounded-md bg-[#3B499B] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E]"
                >
                    <Plus class="h-4 w-4" :stroke-width="1.5" />
                    <span>Add book</span>
                </RouterLink>
            </div>
        </div>

        <!-- 409 Conflict Banner -->
        <div
            v-if="conflictError"
            class="mt-6 flex items-start justify-between gap-4 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
            role="alert"
        >
            <div class="flex items-start gap-3">
                <AlertCircle class="mt-0.5 h-4 w-4 shrink-0 text-amber-700" :stroke-width="1.5" />
                <div>
                    <p class="font-medium">{{ conflictError }}</p>
                    <p class="mt-1 text-xs text-amber-800">
                        Paid promotion history must be retained for billing integrity. You can set the book status to Draft if you want to remove it from the public catalog.
                        <RouterLink
                            :to="{ name: 'author.promotions' }"
                            class="ml-1 font-medium underline hover:text-amber-950"
                        >
                            View promotion orders
                        </RouterLink>
                    </p>
                </div>
            </div>
            <button
                type="button"
                aria-label="Dismiss notice"
                class="rounded p-1 text-amber-700 transition hover:bg-amber-100"
                @click="conflictError = ''"
            >
                <X class="h-4 w-4" :stroke-width="1.5" />
            </button>
        </div>

        <!-- Count Summary -->
        <div
            v-if="!booksStore.authorLoading && !loadError && booksStore.authorBooks.length > 0"
            class="mt-6 flex items-center justify-between text-xs text-[#64748B]"
        >
            <p class="tabular-nums">
                Showing {{ booksStore.authorBooks.length }} of {{ totalCount }}
                {{ totalCount === 1 ? 'book' : 'books' }}
            </p>
        </div>

        <!-- Loading Skeleton -->
        <div v-if="booksStore.authorLoading" class="mt-6 space-y-3 animate-pulse">
            <div
                v-for="n in 4"
                :key="n"
                class="flex items-center justify-between gap-4 rounded-lg border border-slate-200 bg-white p-4"
            >
                <div class="flex items-center gap-4">
                    <div class="h-16 w-12 rounded bg-slate-100" />
                    <div class="space-y-2">
                        <div class="h-4 w-48 rounded bg-slate-200" />
                        <div class="h-3 w-32 rounded bg-slate-100" />
                    </div>
                </div>
                <div class="h-8 w-28 rounded bg-slate-100" />
            </div>
        </div>

        <!-- Load Error State -->
        <div
            v-else-if="loadError"
            class="mt-8 flex flex-col items-start justify-between gap-4 rounded-lg border border-slate-200 bg-[#F8FAFC] p-6 sm:flex-row sm:items-center"
            role="alert"
        >
            <p class="text-sm text-[#475569]">{{ loadError }}</p>
            <button
                type="button"
                class="rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#0F172A] transition hover:bg-slate-50"
                @click="loadBooks(currentPage)"
            >
                Retry
            </button>
        </div>

        <!-- Empty State -->
        <div
            v-else-if="booksStore.authorBooks.length === 0"
            class="mt-8 rounded-lg border border-slate-200 bg-[#F8FAFC] px-6 py-14 text-center"
        >
            <BookOpen class="mx-auto h-8 w-8 text-slate-400" :stroke-width="1.5" />
            <h2 class="mt-3 font-serif text-xl font-medium text-[#0F172A]">
                No books added yet
            </h2>
            <p class="mx-auto mt-1.5 max-w-md text-sm text-[#475569]">
                Add your first book with a cover image, description, and price to publish it to the BookBoost catalog.
            </p>
            <RouterLink
                :to="{ name: 'author.books.create' }"
                class="mt-5 inline-flex items-center gap-2 rounded-md bg-[#3B499B] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E]"
            >
                <Plus class="h-4 w-4" :stroke-width="1.5" />
                <span>Add book</span>
            </RouterLink>
        </div>

        <!-- Books Table & Mobile Cards -->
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
                                Status
                            </th>
                            <th scope="col" class="px-4 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                Promotion
                            </th>
                            <th scope="col" class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                Price
                            </th>
                            <th scope="col" class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                Actions
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr
                            v-for="book in booksStore.authorBooks"
                            :key="book.public_token ?? book.id"
                            class="transition hover:bg-slate-50/60"
                        >
                            <td class="px-5 py-4">
                                <div class="flex items-center gap-3.5">
                                    <div class="h-16 w-11 shrink-0 overflow-hidden rounded border border-slate-200 bg-[#F8FAFC]">
                                        <BookCoverImage
                                            :src="resolveBookCoverUrl(book)"
                                            :alt="`Cover for ${book.title}`"
                                            :status="book.status"
                                        />
                                    </div>
                                    <div class="min-w-0 max-w-xs">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <p class="truncate font-serif text-base font-medium text-[#0F172A]">
                                                {{ book.title }}
                                            </p>
                                            <span
                                                v-if="book.genre?.name"
                                                class="inline-flex shrink-0 items-center rounded-full border border-slate-200 bg-[#F8FAFC] px-2.5 py-0.5 text-xs font-medium text-[#475569]"
                                            >
                                                {{ book.genre.name }}
                                            </span>
                                        </div>
                                        <p class="mt-0.5 line-clamp-1 text-xs text-[#64748B]">
                                            {{ book.description }}
                                        </p>
                                    </div>
                                </div>
                            </td>

                            <td class="px-4 py-4 align-middle">
                                <StatusBadge :status="book.status" />
                            </td>

                            <td class="px-4 py-4 align-middle">
                                <div v-if="book.is_featured && book.active_promotion_plan" class="space-y-1">
                                    <StatusBadge status="featured" label="Featured" />
                                    <p class="text-xs text-[#475569] tabular-nums">
                                        {{ book.active_promotion_plan.name }} · until {{ formatDisplayDate(book.active_promotion_plan.promotion_ends_at) }}
                                    </p>
                                </div>
                                <div v-else-if="book.upcoming_promotion_plan" class="space-y-1">
                                    <StatusBadge status="scheduled" label="Scheduled" />
                                    <p class="text-xs text-[#475569] tabular-nums">
                                        {{ book.upcoming_promotion_plan.name }} · {{ formatDisplayDate(book.upcoming_promotion_plan.promotion_date) }}
                                    </p>
                                </div>
                                <div v-else-if="book.promotion_cooldown?.blocked" class="space-y-1">
                                    <StatusBadge status="pending" label="Cooldown" />
                                    <p class="text-xs text-[#475569] tabular-nums">
                                        Eligible {{ formatDisplayDate(book.promotion_cooldown.next_eligible_date) }}
                                    </p>
                                </div>
                                <span v-else class="text-xs text-[#64748B]">
                                    Not featured
                                </span>
                            </td>

                            <td class="px-4 py-4 text-right align-middle text-sm font-semibold text-[#0F172A] tabular-nums">
                                {{ formatCurrency(book.price) }}
                            </td>

                            <td class="px-5 py-4 text-right align-middle">
                                <div class="inline-flex items-center justify-end gap-2">
                                    <RouterLink
                                        v-if="book.status === 'published' && bookDetailRoute(book)"
                                        :to="bookDetailRoute(book)"
                                        title="View public listing"
                                        class="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-[#475569] transition hover:bg-slate-50 hover:text-[#0F172A]"
                                    >
                                        <ExternalLink class="h-3.5 w-3.5" :stroke-width="1.5" />
                                        <span>View</span>
                                    </RouterLink>
                                    <button
                                        v-if="book.status === 'published' && isBookPromotionBlocked(book)"
                                        type="button"
                                        disabled
                                        :title="book.promotion_cooldown?.reason || 'This book already has an active or scheduled promotion.'"
                                        class="inline-flex cursor-not-allowed items-center gap-1 rounded-md border border-slate-200 bg-slate-50 px-2.5 py-1.5 text-xs font-medium text-slate-400"
                                    >
                                        <Megaphone class="h-3.5 w-3.5" :stroke-width="1.5" />
                                        <span>{{ blockedPromoteLabel(book) }}</span>
                                    </button>
                                    <RouterLink
                                        v-else-if="book.status === 'published'"
                                        :to="authorPromoteRoute(book)"
                                        class="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-[#3B499B] transition hover:bg-slate-50"
                                    >
                                        <Megaphone class="h-3.5 w-3.5" :stroke-width="1.5" />
                                        <span>Promote</span>
                                    </RouterLink>
                                    <RouterLink
                                        v-if="authorBookEditRoute(book)"
                                        :to="authorBookEditRoute(book)"
                                        class="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-[#0F172A] transition hover:bg-slate-50"
                                    >
                                        <Pencil class="h-3.5 w-3.5 text-[#475569]" :stroke-width="1.5" />
                                        <span>Edit</span>
                                    </RouterLink>
                                    <button
                                        type="button"
                                        class="inline-flex items-center gap-1 rounded-md border border-rose-200 bg-white px-2.5 py-1.5 text-xs font-medium text-rose-700 transition hover:bg-rose-50"
                                        @click="openDeleteModal(book)"
                                    >
                                        <Trash2 class="h-3.5 w-3.5" :stroke-width="1.5" />
                                        <span>Delete</span>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
                </div>
            </div>

            <!-- Mobile Card List -->
            <div class="space-y-4 lg:hidden">
                <article
                    v-for="book in booksStore.authorBooks"
                    :key="book.public_token ?? book.id"
                    class="rounded-lg border border-slate-200 bg-white p-4"
                >
                    <div class="flex gap-3.5">
                        <div class="h-20 w-14 shrink-0 overflow-hidden rounded border border-slate-200 bg-[#F8FAFC]">
                            <BookCoverImage
                                :src="resolveBookCoverUrl(book)"
                                :alt="`Cover for ${book.title}`"
                                :status="book.status"
                                icon-class="h-5 w-5"
                            />
                        </div>

                        <div class="min-w-0 flex-1">
                            <div class="flex items-start justify-between gap-2">
                                <h2 class="font-serif text-lg font-medium leading-snug text-[#0F172A]">
                                    {{ book.title }}
                                </h2>
                                <span class="shrink-0 text-sm font-semibold text-[#0F172A] tabular-nums">
                                    {{ formatCurrency(book.price) }}
                                </span>
                            </div>

                            <div class="mt-1.5 flex flex-wrap items-center gap-1.5">
                                <StatusBadge :status="book.status" />
                                <span
                                    v-if="book.genre?.name"
                                    class="inline-flex items-center rounded-full border border-slate-200 bg-[#F8FAFC] px-2.5 py-0.5 text-xs font-medium text-[#475569]"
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
                            </div>

                            <p
                                v-if="book.is_featured && book.active_promotion_plan"
                                class="mt-1.5 text-xs text-[#475569] tabular-nums"
                            >
                                {{ book.active_promotion_plan.name }} until {{ formatDisplayDate(book.active_promotion_plan.promotion_ends_at) }}
                            </p>
                            <p
                                v-else-if="book.upcoming_promotion_plan"
                                class="mt-1.5 text-xs text-[#475569] tabular-nums"
                            >
                                {{ book.upcoming_promotion_plan.name }} on {{ formatDisplayDate(book.upcoming_promotion_plan.promotion_date) }}
                            </p>
                            <p
                                v-else-if="book.promotion_cooldown?.blocked"
                                class="mt-1.5 text-xs text-[#475569] tabular-nums"
                            >
                                Next eligible {{ formatDisplayDate(book.promotion_cooldown.next_eligible_date) }}
                            </p>
                        </div>
                    </div>

                    <div class="mt-4 flex flex-wrap items-center gap-2 border-t border-slate-100 pt-3">
                        <button
                            v-if="book.status === 'published' && isBookPromotionBlocked(book)"
                            type="button"
                            disabled
                            :title="book.promotion_cooldown?.reason || 'This book already has an active or scheduled promotion.'"
                            class="inline-flex cursor-not-allowed items-center gap-1 rounded-md border border-slate-200 bg-slate-50 px-3 py-1.5 text-xs font-medium text-slate-400"
                        >
                            <Megaphone class="h-3.5 w-3.5" :stroke-width="1.5" />
                            <span>{{ blockedPromoteLabel(book) }}</span>
                        </button>
                        <RouterLink
                            v-else-if="book.status === 'published'"
                            :to="authorPromoteRoute(book)"
                            class="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-[#3B499B] transition hover:bg-slate-50"
                        >
                            <Megaphone class="h-3.5 w-3.5" :stroke-width="1.5" />
                            <span>Promote</span>
                        </RouterLink>
                        <RouterLink
                            v-if="authorBookEditRoute(book)"
                            :to="authorBookEditRoute(book)"
                            class="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-[#0F172A] transition hover:bg-slate-50"
                        >
                            <Pencil class="h-3.5 w-3.5 text-[#475569]" :stroke-width="1.5" />
                            <span>Edit</span>
                        </RouterLink>
                        <RouterLink
                            v-if="book.status === 'published' && bookDetailRoute(book)"
                            :to="bookDetailRoute(book)"
                            class="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-[#475569] transition hover:bg-slate-50"
                        >
                            <ExternalLink class="h-3.5 w-3.5" :stroke-width="1.5" />
                            <span>View</span>
                        </RouterLink>
                        <button
                            type="button"
                            class="ml-auto inline-flex items-center gap-1 rounded-md border border-rose-200 bg-white px-3 py-1.5 text-xs font-medium text-rose-700 transition hover:bg-rose-50"
                            @click="openDeleteModal(book)"
                        >
                            <Trash2 class="h-3.5 w-3.5" :stroke-width="1.5" />
                            <span>Delete</span>
                        </button>
                    </div>
                </article>
            </div>

            <Pagination
                :meta="booksStore.authorMeta"
                @page-change="handlePageChange"
            />
        </div>

        <ConfirmModal
            :open="deleteModalOpen"
            title="Delete book"
            :message="deleteModalMessage"
            confirm-label="Delete book"
            cancel-label="Keep book"
            variant="danger"
            :loading="deleting"
            @confirm="confirmDeleteBook"
            @cancel="closeDeleteModal"
            @update:open="(val) => { if (!val) closeDeleteModal(); }"
        />
    </section>
</template>
