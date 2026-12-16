<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import {
    AlertCircle,
    ArrowLeft,
    BookOpen,
    Lock,
    Save,
    Upload,
    X,
} from 'lucide-vue-next';
import BookCoverImage from '../../components/BookCoverImage.vue';
import FormField from '../../components/FormField.vue';
import { useValidation } from '../../composables/useValidation';
import { extractApiError } from '../../services/api';
import { useBooksStore } from '../../stores/books';
import { useToastStore } from '../../stores/toast';
import { resolveBookCoverUrl } from '../../utils/coverUrl';
import {
    ALLOWED_COVER_FORMATS_LABEL,
    COVER_FILE_ACCEPT,
    validateCoverFile,
} from '../../utils/coverValidation';
import { formatDisplayDate } from '../../utils/formatters';

const coverFormatHint = `Allowed formats: ${ALLOWED_COVER_FORMATS_LABEL} (up to 2 MB).`;

const route = useRoute();
const router = useRouter();
const booksStore = useBooksStore();
const toastStore = useToastStore();

const {
    generalError,
    getError,
    setFieldError,
    clearError,
    clearErrors,
    setErrorsFromResponse,
} = useValidation();

const bookToken = computed(() => {
    const raw = route.params.publicToken;
    if (typeof raw !== 'string') {
        return null;
    }

    const trimmed = raw.trim();
    return trimmed.length > 0 ? trimmed : null;
});

const isEditMode = computed(() => bookToken.value !== null);

const loadingBook = ref(false);
const loadError = ref('');
const genresLoadError = ref('');
const submitting = ref(false);
const loadedBook = ref(null);

const form = reactive({
    title: '',
    description: '',
    genre_id: '',
    price: '',
    status: 'published',
});

const existingCoverUrl = ref(null);
const existingCoverStatus = ref('published');
const selectedFile = ref(null);
const rejectedCoverError = ref('');
const rejectedFileName = ref('');
const previewObjectUrl = ref(null);
const fileInputRef = ref(null);

const activeCoverPreview = computed(() => previewObjectUrl.value || existingCoverUrl.value);
const descriptionLength = computed(() => form.description.trim().length);

const availableGenres = computed(() => {
    const activeGenres = Array.isArray(booksStore.genres) ? booksStore.genres : [];
    const existingGenre = loadedBook.value?.genre;

    if (
        isEditMode.value &&
        existingGenre &&
        existingGenre.id !== undefined &&
        existingGenre.id !== null &&
        !activeGenres.some((genre) => Number(genre.id) === Number(existingGenre.id))
    ) {
        return [
            ...activeGenres,
            {
                ...existingGenre,
                active: false,
                _inactiveCurrent: true,
            },
        ].sort((a, b) => String(a.name ?? '').localeCompare(String(b.name ?? '')));
    }

    return activeGenres;
});

const promotionLock = computed(() =>
    isEditMode.value ? loadedBook.value?.promotion_lock ?? null : null,
);
const lockedFields = computed(() =>
    Array.isArray(promotionLock.value?.locked_fields) ? promotionLock.value.locked_fields : [],
);
const isPriceLocked = computed(() => lockedFields.value.includes('price'));
const isGenreLocked = computed(() => lockedFields.value.includes('genre_id'));
const isStatusLocked = computed(() => lockedFields.value.includes('status'));

function revokePreviewUrl() {
    if (previewObjectUrl.value) {
        URL.revokeObjectURL(previewObjectUrl.value);
        previewObjectUrl.value = null;
    }
}

function clearSelectedFile() {
    revokePreviewUrl();
    selectedFile.value = null;
    rejectedCoverError.value = '';
    rejectedFileName.value = '';
    if (fileInputRef.value) {
        fileInputRef.value.value = '';
    }
    clearError('cover_image');
}

function resetFormState() {
    clearErrors();
    clearSelectedFile();
    loadError.value = '';
    loadingBook.value = false;
    loadedBook.value = null;
    existingCoverUrl.value = null;
    existingCoverStatus.value = 'published';
    form.title = '';
    form.description = '';
    form.genre_id = '';
    form.price = '';
    form.status = 'published';
}

function applyCoverValidation(file) {
    const result = validateCoverFile(file);
    if (!result.valid) {
        setFieldError('cover_image', result.error);
        return result;
    }

    return result;
}

function handleFileChange(event) {
    clearError('cover_image');
    rejectedCoverError.value = '';
    rejectedFileName.value = '';
    const file = event.target?.files?.[0] ?? null;

    if (!file) {
        return;
    }

    const validation = applyCoverValidation(file);
    if (!validation.valid) {
        revokePreviewUrl();
        selectedFile.value = null;
        rejectedCoverError.value = validation.error;
        rejectedFileName.value = file.name || 'selected file';
        if (fileInputRef.value) {
            fileInputRef.value.value = '';
        }
        return;
    }

    revokePreviewUrl();
    selectedFile.value = file;
    previewObjectUrl.value = URL.createObjectURL(file);
}

function validateClient() {
    let valid = true;

    const trimmedTitle = form.title.trim();
    if (!trimmedTitle) {
        setFieldError('title', 'Book title is required.');
        valid = false;
    } else if (trimmedTitle.length < 2) {
        setFieldError('title', 'Book title must be at least 2 characters.');
        valid = false;
    } else if (trimmedTitle.length > 180) {
        setFieldError('title', 'Book title must not exceed 180 characters.');
        valid = false;
    }

    const trimmedDescription = form.description.trim();
    if (!trimmedDescription) {
        setFieldError('description', 'Book description is required.');
        valid = false;
    } else if (trimmedDescription.length < 10) {
        setFieldError('description', 'Book description must be at least 10 characters.');
        valid = false;
    } else if (trimmedDescription.length > 5000) {
        setFieldError('description', 'Book description must not exceed 5,000 characters.');
        valid = false;
    }

    const rawGenreId = String(form.genre_id ?? '').trim();
    const numericGenreId = Number(rawGenreId);
    if (!rawGenreId || !Number.isInteger(numericGenreId) || numericGenreId <= 0) {
        setFieldError('genre_id', 'Please select a book genre.');
        valid = false;
    }

    const rawPrice = String(form.price).trim();
    const numericPrice = Number(rawPrice);
    if (rawPrice === '' || !Number.isFinite(numericPrice)) {
        setFieldError('price', 'Please enter a valid book price.');
        valid = false;
    } else if (numericPrice < 0 || numericPrice > 999.99) {
        setFieldError('price', 'Price must be between $0.00 and $999.99.');
        valid = false;
    }

    if (!['published', 'draft'].includes(form.status)) {
        setFieldError('status', 'Status must be published or draft.');
        valid = false;
    }

    if (rejectedCoverError.value) {
        setFieldError('cover_image', rejectedCoverError.value);
        generalError.value = `Please fix the cover image before saving: use only allowed image formats (${ALLOWED_COVER_FORMATS_LABEL}) up to 2 MB, or clear the invalid file.`;
        valid = false;
    } else if (selectedFile.value && !applyCoverValidation(selectedFile.value).valid) {
        generalError.value = `Please fix the cover image before saving: use only allowed image formats (${ALLOWED_COVER_FORMATS_LABEL}) up to 2 MB.`;
        valid = false;
    }

    return valid;
}

async function loadGenres() {
    genresLoadError.value = '';

    try {
        await booksStore.fetchAuthorGenres();
    } catch (error) {
        if (error?.response?.status !== 429) {
            genresLoadError.value = extractApiError(error, 'Unable to load genres.');
        } else {
            genresLoadError.value = 'Rate limit reached while loading genres. Please retry.';
        }
    }
}

async function loadExistingBook() {
    resetFormState();

    if (!isEditMode.value) {
        return;
    }

    loadingBook.value = true;
    loadError.value = '';

    try {
        const book = await booksStore.fetchAuthorBook(bookToken.value);
        if (!book) {
            loadError.value = 'Book not found.';
            return;
        }

        loadedBook.value = book;
        form.title = book.title ?? '';
        form.description = book.description ?? '';
        form.genre_id =
            book.genre_id !== undefined && book.genre_id !== null
                ? String(book.genre_id)
                : '';
        form.price = book.price !== undefined && book.price !== null ? String(book.price) : '';
        form.status = book.status === 'draft' ? 'draft' : 'published';
        existingCoverUrl.value = resolveBookCoverUrl(book);
        existingCoverStatus.value = form.status;
        document.title = `Edit ${book.title} — BookBoost`;
    } catch (error) {
        if (error?.response?.status === 404) {
            loadError.value = 'This book could not be found.';
        } else if (error?.response?.status === 403) {
            loadError.value = 'You do not have permission to edit this book.';
        } else if (error?.response?.status !== 429) {
            loadError.value = extractApiError(error, 'Unable to load book details.');
        } else {
            loadError.value = 'Rate limit reached while loading book details. Please wait a moment and retry.';
        }
    } finally {
        loadingBook.value = false;
    }
}

async function handleSubmit() {
    clearErrors();

    if (!validateClient() || submitting.value) {
        return;
    }

    submitting.value = true;

    try {
        const payload = new FormData();
        payload.append('title', form.title.trim());
        payload.append('description', form.description.trim());
        payload.append('genre_id', String(Number(form.genre_id)));
        payload.append('price', Number(form.price).toFixed(2));
        payload.append('status', form.status);

        if (selectedFile.value) {
            payload.append('cover_image', selectedFile.value);
        }

        if (isEditMode.value) {
            await booksStore.updateAuthorBook(bookToken.value, payload);
            toastStore.success('Book changes saved.', 'Book updated');
        } else {
            await booksStore.createAuthorBook(payload);
            toastStore.success('Your book has been added to your desk.', 'Book created');
        }

        await router.push({ name: 'author.books' });
    } catch (error) {
        setErrorsFromResponse(error, 'Unable to save book details. Please check your entries.');
    } finally {
        submitting.value = false;
    }
}

watch(
    () => route.params.publicToken,
    () => {
        if (booksStore.genres.length === 0) {
            loadGenres();
        }
        loadExistingBook();
    },
);

onMounted(() => {
    Promise.all([loadGenres(), loadExistingBook()]);
});

onBeforeUnmount(() => {
    revokePreviewUrl();
});
</script>

<template>
    <section class="mx-auto max-w-4xl px-4 py-12 sm:px-6 lg:px-8">
        <div class="mb-6">
            <RouterLink
                :to="{ name: 'author.books' }"
                class="inline-flex items-center gap-1.5 text-sm font-medium text-[#475569] transition hover:text-[#0F172A]"
            >
                <ArrowLeft class="h-4 w-4" :stroke-width="1.5" />
                <span>Back to my books</span>
            </RouterLink>
        </div>

        <div class="border-b border-slate-200 pb-6">
            <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                {{ isEditMode ? 'Edit Listing' : 'New Listing' }}
            </p>
            <h1 class="mt-1 font-serif text-3xl font-medium text-[#0F172A] sm:text-4xl">
                {{ isEditMode ? 'Edit book details' : 'Add a new book' }}
            </h1>
            <p class="mt-2 text-sm text-[#475569]">
                Provide your title metadata, list price, and optional cover artwork. Only published books appear in the public catalog and qualify for promotion.
            </p>
        </div>

        <!-- Edit Mode Loading Skeleton -->
        <div v-if="loadingBook" class="mt-8 grid gap-8 md:grid-cols-12 animate-pulse">
            <div class="md:col-span-4">
                <div class="aspect-[3/4] rounded-lg border border-slate-200 bg-slate-100" />
            </div>
            <div class="space-y-4 md:col-span-8">
                <div class="h-10 rounded bg-slate-100" />
                <div class="h-32 rounded bg-slate-100" />
                <div class="h-10 w-40 rounded bg-slate-100" />
            </div>
        </div>

        <!-- Edit Load Error -->
        <div
            v-else-if="loadError"
            class="mt-8 flex flex-col items-start justify-between gap-4 rounded-lg border border-rose-200 bg-rose-50/70 p-6 sm:flex-row sm:items-center"
            role="alert"
        >
            <div class="flex items-start gap-3">
                <AlertCircle class="mt-0.5 h-5 w-5 shrink-0 text-rose-600" :stroke-width="1.5" />
                <p class="text-sm text-rose-800">{{ loadError }}</p>
            </div>
            <RouterLink
                :to="{ name: 'author.books' }"
                class="rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#0F172A] transition hover:bg-slate-50"
            >
                Return to my books
            </RouterLink>
        </div>

        <!-- Book Form -->
        <form v-else class="mt-8" novalidate @submit.prevent="handleSubmit">
            <div
                v-if="generalError"
                class="mb-6 flex items-start gap-2.5 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700"
                role="alert"
            >
                <AlertCircle class="mt-0.5 h-4 w-4 shrink-0" :stroke-width="1.5" />
                <span>{{ generalError }}</span>
            </div>

            <div class="grid gap-8 md:grid-cols-12">
                <!-- Cover Preview & Upload Column -->
                <div class="md:col-span-4">
                    <div
                        class="rounded-lg border p-4 transition"
                        :class="
                            getError('cover_image')
                                ? 'border-rose-300 bg-rose-50/40'
                                : 'border-slate-200 bg-[#F8FAFC]'
                        "
                    >
                        <p class="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                            Cover Preview
                        </p>

                        <div class="mt-3 aspect-[3/4] overflow-hidden rounded-md border border-slate-200 bg-white">
                            <BookCoverImage
                                :src="activeCoverPreview"
                                :alt="form.title ? `Cover preview for ${form.title}` : 'Book cover preview'"
                                :status="previewObjectUrl ? 'published' : existingCoverStatus"
                                placeholder-class="flex h-full w-full flex-col items-center justify-center gap-2 px-4 text-center text-[#64748B]"
                                icon-class="h-8 w-8 text-slate-400"
                            >
                                <template #fallback>
                                    <BookOpen class="h-8 w-8 text-slate-400" :stroke-width="1.5" />
                                    <span class="text-xs">No cover uploaded</span>
                                </template>
                            </BookCoverImage>
                        </div>

                        <div class="mt-4">
                            <FormField
                                id="book-cover-input"
                                label="Cover image"
                                :error="getError('cover_image')"
                                :hint="coverFormatHint"
                            >
                                <template #default="{ fieldId }">
                                    <div class="flex flex-col gap-2">
                                        <label
                                            :for="fieldId"
                                            class="inline-flex cursor-pointer items-center justify-center gap-2 rounded-md border border-slate-200 bg-white px-3.5 py-2 text-xs font-medium text-[#0F172A] transition hover:bg-slate-50"
                                        >
                                            <Upload class="h-3.5 w-3.5 text-[#475569]" :stroke-width="1.5" />
                                            <span>{{ selectedFile || existingCoverUrl ? 'Replace cover' : 'Choose image' }}</span>
                                        </label>
                                        <input
                                            :id="fieldId"
                                            ref="fileInputRef"
                                            type="file"
                                            :accept="COVER_FILE_ACCEPT"
                                            class="sr-only"
                                            @change="handleFileChange"
                                        />

                                        <button
                                            v-if="selectedFile || rejectedFileName"
                                            type="button"
                                            class="inline-flex items-center justify-center gap-1.5 rounded-md border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-[#475569] transition hover:bg-slate-50 hover:text-[#0F172A]"
                                            @click="clearSelectedFile"
                                        >
                                            <X class="h-3.5 w-3.5" :stroke-width="1.5" />
                                            <span>{{ rejectedFileName ? 'Clear invalid file' : 'Remove selected file' }}</span>
                                        </button>
                                    </div>
                                </template>
                            </FormField>

                            <p v-if="selectedFile" class="mt-2 truncate text-xs text-[#475569] tabular-nums">
                                {{ selectedFile.name }} ({{ (selectedFile.size / 1024).toFixed(0) }} KB)
                            </p>
                            <p v-else-if="rejectedFileName" class="mt-2 truncate text-xs text-rose-700">
                                Rejected: {{ rejectedFileName }}
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Metadata Fields Column -->
                <div class="space-y-6 md:col-span-8">
                    <div
                        v-if="promotionLock"
                        class="rounded-lg border border-[#3B499B]/25 bg-[#F8FAFC] p-4 text-sm text-[#0F172A]"
                        role="status"
                    >
                        <div class="flex items-start gap-3">
                            <Lock class="mt-0.5 h-4 w-4 shrink-0 text-[#3B499B]" :stroke-width="1.5" />
                            <div class="space-y-1.5">
                                <p class="font-medium text-[#0F172A]">
                                    Promotion edit lock active
                                </p>
                                <p class="text-xs leading-relaxed text-[#475569]">
                                    {{ promotionLock.reason }}
                                </p>
                                <ul
                                    v-if="promotionLock.orders && promotionLock.orders.length > 0"
                                    class="mt-1 space-y-1 text-xs text-[#64748B] tabular-nums"
                                >
                                    <li
                                        v-for="order in promotionLock.orders"
                                        :key="order.public_token"
                                    >
                                        {{ order.plan_name || 'Promotion' }} ({{ order.status }})
                                        <template v-if="order.promotion_date">
                                            · {{ formatDisplayDate(order.promotion_date) }}
                                        </template>
                                        <template v-if="order.promotion_ends_at">
                                            to {{ formatDisplayDate(order.promotion_ends_at) }}
                                        </template>
                                    </li>
                                </ul>
                            </div>
                        </div>
                    </div>

                    <div class="rounded-lg border border-slate-200 bg-white p-6 space-y-5">
                        <FormField
                            id="book-title"
                            label="Book title"
                            :error="getError('title')"
                            hint="Between 2 and 180 characters."
                            required
                        >
                            <template #default="{ fieldId, hasError }">
                                <input
                                    :id="fieldId"
                                    v-model="form.title"
                                    type="text"
                                    maxlength="180"
                                    placeholder="e.g. The Quiet Cartographer"
                                    class="w-full rounded-md border bg-white px-3.5 py-2 text-sm text-[#0F172A] placeholder:text-[#64748B] focus:outline-none"
                                    :class="
                                        hasError
                                            ? 'border-rose-400 focus:border-rose-500'
                                            : 'border-slate-200 focus:border-[#3B499B]'
                                    "
                                    @input="clearError('title')"
                                />
                            </template>
                        </FormField>

                        <FormField
                            id="book-description"
                            label="Synopsis & editorial description"
                            :error="getError('description')"
                            required
                        >
                            <template #default="{ fieldId, hasError }">
                                <textarea
                                    :id="fieldId"
                                    v-model="form.description"
                                    rows="5"
                                    maxlength="5000"
                                    placeholder="Describe the book's premise, setting, and intended readers (at least 10 characters)..."
                                    class="w-full rounded-md border bg-white px-3.5 py-2.5 text-sm leading-relaxed text-[#0F172A] placeholder:text-[#64748B] focus:outline-none"
                                    :class="
                                        hasError
                                            ? 'border-rose-400 focus:border-rose-500'
                                            : 'border-slate-200 focus:border-[#3B499B]'
                                    "
                                    @input="clearError('description')"
                                />
                                <div class="mt-1 flex justify-end text-xs text-[#64748B] tabular-nums">
                                    {{ descriptionLength }} / 5000
                                </div>
                            </template>
                        </FormField>

                        <FormField
                            id="book-genre"
                            label="Genre"
                            :error="getError('genre_id')"
                            hint="Used to categorize your book in the catalog and match promotion eligibility."
                            required
                        >
                            <template #default="{ fieldId, hasError }">
                                <select
                                    :id="fieldId"
                                    v-model="form.genre_id"
                                    :disabled="isGenreLocked || booksStore.genresLoading"
                                    class="w-full rounded-md border bg-white px-3.5 py-2 text-sm text-[#0F172A] focus:outline-none disabled:cursor-not-allowed disabled:bg-slate-50 disabled:text-[#64748B]"
                                    :class="
                                        hasError
                                            ? 'border-rose-400 focus:border-rose-500'
                                            : 'border-slate-200 focus:border-[#3B499B]'
                                    "
                                    @change="clearError('genre_id')"
                                >
                                    <option value="" disabled>
                                        {{ booksStore.genresLoading ? 'Loading genres...' : 'Select a genre' }}
                                    </option>
                                    <option
                                        v-for="genre in availableGenres"
                                        :key="genre.id"
                                        :value="String(genre.id)"
                                    >
                                        {{ genre._inactiveCurrent ? `${genre.name} (inactive — current)` : genre.name }}
                                    </option>
                                </select>
                                <p v-if="genresLoadError" class="mt-1.5 text-xs text-rose-600" role="alert">
                                    {{ genresLoadError }}
                                    <button
                                        type="button"
                                        class="ml-1 font-medium underline hover:text-rose-800"
                                        @click="loadGenres"
                                    >
                                        Retry
                                    </button>
                                </p>
                                <p v-if="isGenreLocked" class="mt-1.5 inline-flex items-center gap-1.5 text-xs text-[#475569]">
                                    <Lock class="h-3.5 w-3.5 shrink-0 text-[#3B499B]" :stroke-width="1.5" />
                                    <span>Genre is locked while a genre-restricted promotion is active, upcoming, or pending.</span>
                                </p>
                            </template>
                        </FormField>

                        <div class="grid gap-5 sm:grid-cols-2">
                            <FormField
                                id="book-price"
                                label="List price (USD)"
                                :error="getError('price')"
                                hint="Between $0.00 and $999.99. Enter $0.00 for free books (eligible for Perma Free promotions)."
                                required
                            >
                                <template #default="{ fieldId, hasError }">
                                    <div class="relative">
                                        <span class="pointer-events-none absolute left-3.5 top-2 text-sm text-[#64748B]">
                                            $
                                        </span>
                                        <input
                                            :id="fieldId"
                                            v-model="form.price"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            max="999.99"
                                            :disabled="isPriceLocked"
                                            placeholder="14.99"
                                            class="w-full rounded-md border bg-white py-2 pl-7 pr-3.5 text-sm text-[#0F172A] tabular-nums placeholder:text-[#64748B] focus:outline-none disabled:cursor-not-allowed disabled:bg-slate-50 disabled:text-[#64748B]"
                                            :class="
                                                hasError
                                                    ? 'border-rose-400 focus:border-rose-500'
                                                    : 'border-slate-200 focus:border-[#3B499B]'
                                            "
                                            @input="clearError('price')"
                                        />
                                    </div>
                                    <p v-if="isPriceLocked" class="mt-1.5 inline-flex items-center gap-1.5 text-xs text-[#475569]">
                                        <Lock class="h-3.5 w-3.5 shrink-0 text-[#3B499B]" :stroke-width="1.5" />
                                        <span>Price is locked at $0.00 while a free-book promotion is active, upcoming, or pending.</span>
                                    </p>
                                </template>
                            </FormField>

                            <FormField
                                id="book-status"
                                label="Publication status"
                                :error="getError('status')"
                                required
                            >
                                <template #default="{ fieldId, hasError }">
                                    <select
                                        :id="fieldId"
                                        v-model="form.status"
                                        :disabled="isStatusLocked"
                                        class="w-full rounded-md border bg-white px-3.5 py-2 text-sm text-[#0F172A] focus:outline-none disabled:cursor-not-allowed disabled:bg-slate-50 disabled:text-[#64748B]"
                                        :class="
                                            hasError
                                                ? 'border-rose-400 focus:border-rose-500'
                                                : 'border-slate-200 focus:border-[#3B499B]'
                                        "
                                        @change="clearError('status')"
                                    >
                                        <option value="published">Published (visible & promotable)</option>
                                        <option value="draft">Draft (private to your desk)</option>
                                    </select>
                                    <p v-if="isStatusLocked" class="mt-1.5 inline-flex items-center gap-1.5 text-xs text-[#475569]">
                                        <Lock class="h-3.5 w-3.5 shrink-0 text-[#3B499B]" :stroke-width="1.5" />
                                        <span>Status cannot be changed while a promotion is active, upcoming, or pending.</span>
                                    </p>
                                </template>
                            </FormField>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center justify-end gap-3">
                        <RouterLink
                            :to="{ name: 'author.books' }"
                            class="rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#475569] transition hover:bg-slate-50 hover:text-[#0F172A]"
                        >
                            Cancel
                        </RouterLink>
                        <button
                            type="submit"
                            :disabled="submitting"
                            class="inline-flex items-center gap-2 rounded-md bg-[#3B499B] px-5 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E] disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            <Save class="h-4 w-4" :stroke-width="1.5" />
                            <span>
                                {{
                                    submitting
                                        ? 'Saving...'
                                        : isEditMode
                                            ? 'Save changes'
                                            : 'Create book'
                                }}
                            </span>
                        </button>
                    </div>
                </div>
            </div>
        </form>
    </section>
</template>
