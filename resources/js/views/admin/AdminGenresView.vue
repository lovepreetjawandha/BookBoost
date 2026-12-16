<script setup>
import { computed, onMounted, ref } from 'vue';
import { AlertCircle, Check, Pencil, Plus, Tag, Trash2, X } from 'lucide-vue-next';
import ConfirmModal from '../../components/ConfirmModal.vue';
import Pagination from '../../components/Pagination.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import { extractApiError } from '../../services/api';
import { useAdminStore } from '../../stores/admin';
import { useToastStore } from '../../stores/toast';

const adminStore = useAdminStore();
const toastStore = useToastStore();

const loadError = ref('');
const actionAlert = ref(null);

const createName = ref('');
const createActive = ref(true);
const createError = ref('');
const creating = ref(false);

const editingGenreId = ref(null);
const editingName = ref('');
const editingError = ref('');
const savingEditId = ref(null);
const togglingGenreId = ref(null);

const deleteModalOpen = ref(false);
const genreToDelete = ref(null);
const deleting = ref(false);
const currentPage = ref(1);

const totalCount = computed(() =>
    Number(adminStore.genresMeta?.total ?? adminStore.genres.length ?? 0),
);
const deleteModalMessage = computed(() =>
    genreToDelete.value
        ? `Delete "${genreToDelete.value.name}"? Genres referenced by existing books or promotion plans cannot be deleted.`
        : '',
);

function extractGenreValidationMessage(error, fallback) {
    return (
        error?.validationErrors?.name ||
        error?.validationErrors?.slug ||
        error?.validationErrors?.active ||
        extractApiError(error, fallback)
    );
}

async function loadGenres(page = currentPage.value) {
    loadError.value = '';
    currentPage.value = page;

    try {
        await adminStore.fetchGenres({ page, per_page: 12 });
    } catch (error) {
        if (error?.response?.status !== 429) {
            loadError.value = extractApiError(
                error,
                'Unable to load catalog genres right now.',
            );
        } else {
            loadError.value =
                'Rate limit reached while loading genres. Please wait a moment and retry.';
        }
    }
}

async function handleCreateGenre() {
    if (creating.value) {
        return;
    }

    createError.value = '';
    actionAlert.value = null;

    const trimmed = createName.value.trim();
    if (!trimmed) {
        createError.value = 'Genre name is required.';
        return;
    }
    if (trimmed.length < 2) {
        createError.value = 'Genre name must be at least 2 characters.';
        return;
    }
    if (trimmed.length > 80) {
        createError.value = 'Genre name must not exceed 80 characters.';
        return;
    }

    creating.value = true;

    try {
        const created = await adminStore.createGenre({
            name: trimmed,
            active: createActive.value,
        });
        createName.value = '';
        createActive.value = true;
        toastStore.success(
            `"${created?.name ?? trimmed}" has been added to the catalog.`,
            'Genre created',
        );
        await loadGenres(currentPage.value);
    } catch (error) {
        const status = error?.response?.status;
        if (status === 422) {
            createError.value = extractGenreValidationMessage(
                error,
                'Please enter a valid, unique genre name.',
            );
            return;
        }

        const message = extractApiError(error, 'Unable to create genre right now.');
        createError.value = message;
        if (status !== 429) {
            toastStore.error(message, 'Create failed');
        }
    } finally {
        creating.value = false;
    }
}

function startEditing(genre) {
    actionAlert.value = null;
    editingGenreId.value = genre.id;
    editingName.value = genre.name ?? '';
    editingError.value = '';
}

function cancelEditing() {
    if (savingEditId.value !== null) {
        return;
    }
    editingGenreId.value = null;
    editingName.value = '';
    editingError.value = '';
}

async function saveRename(genre) {
    if (savingEditId.value !== null) {
        return;
    }

    editingError.value = '';
    const trimmed = editingName.value.trim();

    if (!trimmed) {
        editingError.value = 'Genre name is required.';
        return;
    }
    if (trimmed.length < 2) {
        editingError.value = 'Genre name must be at least 2 characters.';
        return;
    }
    if (trimmed.length > 80) {
        editingError.value = 'Genre name must not exceed 80 characters.';
        return;
    }

    if (trimmed === genre.name) {
        cancelEditing();
        return;
    }

    savingEditId.value = genre.id;

    try {
        const updated = await adminStore.updateGenre(genre.id, { name: trimmed });
        editingGenreId.value = null;
        editingName.value = '';
        toastStore.success(
            `Genre renamed to "${updated?.name ?? trimmed}".`,
            'Genre updated',
        );
    } catch (error) {
        const status = error?.response?.status;
        if (status === 422) {
            editingError.value = extractGenreValidationMessage(
                error,
                'Please enter a valid, unique genre name.',
            );
            return;
        }

        const message = extractApiError(error, 'Unable to rename genre right now.');
        editingError.value = message;
        if (status !== 429) {
            toastStore.error(message, 'Update failed');
        }
    } finally {
        savingEditId.value = null;
    }
}

async function toggleActive(genre) {
    if (togglingGenreId.value !== null) {
        return;
    }

    actionAlert.value = null;
    togglingGenreId.value = genre.id;
    const nextActive = !genre.active;

    try {
        await adminStore.updateGenre(genre.id, { active: nextActive });
        toastStore.success(
            `"${genre.name}" is now ${nextActive ? 'active' : 'inactive'}.`,
            nextActive ? 'Genre activated' : 'Genre deactivated',
        );
    } catch (error) {
        const status = error?.response?.status;
        const message = extractApiError(error, 'Unable to update genre status.');
        actionAlert.value = {
            type: 'error',
            title: 'Status update failed',
            message,
        };
        if (status !== 429) {
            toastStore.error(message, 'Update failed');
        }
    } finally {
        togglingGenreId.value = null;
    }
}

function promptDelete(genre) {
    actionAlert.value = null;
    genreToDelete.value = genre;
    deleteModalOpen.value = true;
}

function closeDeleteModal() {
    if (deleting.value) {
        return;
    }
    deleteModalOpen.value = false;
    genreToDelete.value = null;
}

async function confirmDelete() {
    if (!genreToDelete.value || deleting.value) {
        return;
    }

    const target = genreToDelete.value;
    deleting.value = true;

    try {
        await adminStore.deleteGenre(target.id);
        deleteModalOpen.value = false;
        genreToDelete.value = null;
        toastStore.success(`"${target.name}" was deleted.`, 'Genre deleted');
        const nextPage =
            adminStore.genres.length === 0 && currentPage.value > 1
                ? currentPage.value - 1
                : currentPage.value;
        await loadGenres(nextPage);
    } catch (error) {
        const status = error?.response?.status;
        deleteModalOpen.value = false;
        genreToDelete.value = null;

        if (status === 409) {
            const conflictMessage = extractApiError(
                error,
                'Cannot delete a genre that is referenced by existing books or promotion plans.',
            );
            actionAlert.value = {
                type: 'warning',
                title: 'Genre cannot be deleted',
                message: `${conflictMessage} You can deactivate it instead so authors cannot select it for new books.`,
            };
            toastStore.warning(conflictMessage, 'Genre in use');
            return;
        }

        const message = extractApiError(error, 'Unable to delete genre right now.');
        actionAlert.value = {
            type: 'error',
            title: 'Delete failed',
            message,
        };
        if (status !== 429) {
            toastStore.error(message, 'Delete failed');
        }
    } finally {
        deleting.value = false;
    }
}

onMounted(() => {
    loadGenres();
});
</script>

<template>
    <section class="mx-auto max-w-6xl px-4 py-12 sm:px-6 lg:px-8">
        <!-- Header -->
        <div class="border-b border-slate-200 pb-8">
            <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                Catalog Taxonomy
            </p>
            <h1 class="mt-1 font-serif text-3xl font-medium text-[#0F172A] sm:text-4xl">
                Genres
            </h1>
            <p class="mt-2 max-w-2xl text-sm text-[#475569]">
                Manage the book genres available to authors when publishing titles and matching promotion plan eligibility. Slugs remain fixed after creation.
            </p>
        </div>

        <!-- Create Genre Form -->
        <form
            class="mt-8 rounded-lg border border-slate-200 bg-white p-5"
            novalidate
            @submit.prevent="handleCreateGenre"
        >
            <div class="flex flex-col gap-4 sm:flex-row sm:items-end">
                <div class="flex-1 space-y-1.5">
                    <label
                        for="new-genre-name"
                        class="block text-sm font-medium text-[#0F172A]"
                    >
                        New genre name
                        <span class="text-rose-600" aria-hidden="true">*</span>
                    </label>
                    <input
                        id="new-genre-name"
                        v-model="createName"
                        type="text"
                        maxlength="80"
                        placeholder="e.g. Historical Mystery"
                        class="w-full rounded-md border bg-white px-3.5 py-2 text-sm text-[#0F172A] placeholder:text-[#64748B] focus:outline-none"
                        :class="
                            createError
                                ? 'border-rose-400 focus:border-rose-500'
                                : 'border-slate-200 focus:border-[#3B499B]'
                        "
                        @input="createError = ''"
                    />
                </div>

                <label class="inline-flex cursor-pointer items-center gap-2 pb-2 text-sm text-[#475569] sm:px-2">
                    <input
                        v-model="createActive"
                        type="checkbox"
                        class="h-4 w-4 rounded border-slate-300 text-[#3B499B] focus:ring-[#3B499B]"
                    />
                    <span>Active</span>
                </label>

                <button
                    type="submit"
                    :disabled="creating"
                    class="inline-flex shrink-0 items-center justify-center gap-1.5 rounded-md bg-[#3B499B] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E] disabled:cursor-not-allowed disabled:opacity-60"
                >
                    <Plus class="h-4 w-4" :stroke-width="1.5" />
                    <span>{{ creating ? 'Adding...' : 'Add genre' }}</span>
                </button>
            </div>

            <p
                v-if="createError"
                class="mt-2 text-xs font-medium text-rose-600"
                role="alert"
            >
                {{ createError }}
            </p>
            <p v-else class="mt-2 text-xs text-[#64748B]">
                Between 2 and 80 characters. URL slug is generated automatically from the name.
            </p>
        </form>

        <!-- Actionable Conflict / Error Alert -->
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
            v-if="!adminStore.genresLoading && !loadError && adminStore.genres.length > 0"
            class="mt-6 text-xs text-[#64748B] tabular-nums"
        >
            Showing {{ totalCount }} {{ totalCount === 1 ? 'genre' : 'genres' }}
        </div>

        <!-- Loading Skeleton -->
        <div v-if="adminStore.genresLoading" class="mt-6 space-y-3 animate-pulse">
            <div
                v-for="n in 5"
                :key="n"
                class="flex items-center justify-between gap-4 rounded-lg border border-slate-200 bg-white p-4"
            >
                <div class="space-y-2">
                    <div class="h-4 w-40 rounded bg-slate-200" />
                    <div class="h-3 w-28 rounded bg-slate-100" />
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
                @click="loadGenres"
            >
                Retry
            </button>
        </div>

        <!-- Empty State -->
        <div
            v-else-if="adminStore.genres.length === 0"
            class="mt-8 rounded-lg border border-slate-200 bg-[#F8FAFC] px-6 py-14 text-center"
        >
            <Tag class="mx-auto h-8 w-8 text-slate-400" :stroke-width="1.5" />
            <h2 class="mt-3 font-serif text-xl font-medium text-[#0F172A]">
                No genres configured yet
            </h2>
            <p class="mx-auto mt-1.5 max-w-md text-sm text-[#475569]">
                Add your first genre above so authors can categorize new books and target genre-specific promotions.
            </p>
        </div>

        <!-- Genres Table & Mobile Cards -->
        <div v-else class="mt-6 space-y-6">
            <!-- Desktop Table -->
            <div class="hidden overflow-hidden rounded-lg border border-slate-200 bg-white lg:block">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-left">
                        <thead class="bg-[#F8FAFC]">
                            <tr>
                                <th scope="col" class="px-5 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                    Genre
                                </th>
                                <th scope="col" class="px-4 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                    Slug
                                </th>
                                <th scope="col" class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                    Books
                                </th>
                                <th scope="col" class="px-4 py-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                    Status
                                </th>
                                <th scope="col" class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                    Actions
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <tr
                                v-for="genre in adminStore.genres"
                                :key="genre.id"
                                class="transition hover:bg-slate-50/60"
                            >
                                <td class="px-5 py-4 align-middle">
                                    <div v-if="editingGenreId === genre.id" class="space-y-1.5">
                                        <div class="flex items-center gap-2">
                                            <input
                                                v-model="editingName"
                                                type="text"
                                                maxlength="80"
                                                aria-label="Edit genre name"
                                                class="w-56 rounded-md border bg-white px-3 py-1.5 text-sm text-[#0F172A] focus:outline-none"
                                                :class="
                                                    editingError
                                                        ? 'border-rose-400 focus:border-rose-500'
                                                        : 'border-slate-200 focus:border-[#3B499B]'
                                                "
                                                @input="editingError = ''"
                                                @keydown.enter.prevent="saveRename(genre)"
                                                @keydown.escape.prevent="cancelEditing"
                                            />
                                            <button
                                                type="button"
                                                :disabled="savingEditId === genre.id"
                                                class="inline-flex items-center gap-1 rounded-md bg-[#3B499B] px-2.5 py-1.5 text-xs font-medium text-white transition hover:bg-[#2E3A7E] disabled:opacity-60"
                                                @click="saveRename(genre)"
                                            >
                                                <Check class="h-3.5 w-3.5" :stroke-width="1.5" />
                                                <span>{{ savingEditId === genre.id ? 'Saving...' : 'Save' }}</span>
                                            </button>
                                            <button
                                                type="button"
                                                :disabled="savingEditId === genre.id"
                                                class="rounded-md border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-[#475569] transition hover:bg-slate-50"
                                                @click="cancelEditing"
                                            >
                                                Cancel
                                            </button>
                                        </div>
                                        <p v-if="editingError" class="text-xs font-medium text-rose-600" role="alert">
                                            {{ editingError }}
                                        </p>
                                    </div>
                                    <p v-else class="font-serif text-base font-medium text-[#0F172A]">
                                        {{ genre.name }}
                                    </p>
                                </td>

                                <td class="px-4 py-4 align-middle font-mono text-xs text-[#64748B]">
                                    {{ genre.slug }}
                                </td>

                                <td class="px-4 py-4 text-right align-middle text-sm font-semibold text-[#0F172A] tabular-nums">
                                    {{ genre.books_count ?? 0 }}
                                </td>

                                <td class="px-4 py-4 align-middle">
                                    <StatusBadge
                                        :status="genre.active ? 'active' : 'inactive'"
                                        :label="genre.active ? 'Active' : 'Inactive'"
                                    />
                                </td>

                                <td class="px-5 py-4 text-right align-middle">
                                    <div class="inline-flex items-center justify-end gap-2">
                                        <button
                                            v-if="editingGenreId !== genre.id"
                                            type="button"
                                            class="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-[#475569] transition hover:bg-slate-50 hover:text-[#0F172A]"
                                            @click="startEditing(genre)"
                                        >
                                            <Pencil class="h-3.5 w-3.5" :stroke-width="1.5" />
                                            <span>Rename</span>
                                        </button>
                                        <button
                                            type="button"
                                            :disabled="togglingGenreId === genre.id"
                                            class="rounded-md border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-[#475569] transition hover:bg-slate-50 hover:text-[#0F172A] disabled:opacity-60"
                                            @click="toggleActive(genre)"
                                        >
                                            {{
                                                togglingGenreId === genre.id
                                                    ? 'Updating...'
                                                    : genre.active
                                                      ? 'Deactivate'
                                                      : 'Activate'
                                            }}
                                        </button>
                                        <button
                                            type="button"
                                            class="inline-flex items-center gap-1 rounded-md border border-rose-200 bg-white px-2.5 py-1.5 text-xs font-medium text-rose-700 transition hover:bg-rose-50"
                                            @click="promptDelete(genre)"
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

            <!-- Mobile / Tablet Card List -->
            <div class="space-y-4 lg:hidden">
                <article
                    v-for="genre in adminStore.genres"
                    :key="genre.id"
                    class="rounded-lg border border-slate-200 bg-white p-4"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0 flex-1">
                            <div v-if="editingGenreId === genre.id" class="space-y-2">
                                <input
                                    v-model="editingName"
                                    type="text"
                                    maxlength="80"
                                    aria-label="Edit genre name"
                                    class="w-full rounded-md border bg-white px-3 py-1.5 text-sm text-[#0F172A] focus:outline-none"
                                    :class="
                                        editingError
                                            ? 'border-rose-400 focus:border-rose-500'
                                            : 'border-slate-200 focus:border-[#3B499B]'
                                    "
                                    @input="editingError = ''"
                                    @keydown.enter.prevent="saveRename(genre)"
                                    @keydown.escape.prevent="cancelEditing"
                                />
                                <p v-if="editingError" class="text-xs font-medium text-rose-600" role="alert">
                                    {{ editingError }}
                                </p>
                                <div class="flex items-center gap-2">
                                    <button
                                        type="button"
                                        :disabled="savingEditId === genre.id"
                                        class="inline-flex items-center gap-1 rounded-md bg-[#3B499B] px-3 py-1.5 text-xs font-medium text-white transition hover:bg-[#2E3A7E] disabled:opacity-60"
                                        @click="saveRename(genre)"
                                    >
                                        <Check class="h-3.5 w-3.5" :stroke-width="1.5" />
                                        <span>{{ savingEditId === genre.id ? 'Saving...' : 'Save' }}</span>
                                    </button>
                                    <button
                                        type="button"
                                        :disabled="savingEditId === genre.id"
                                        class="rounded-md border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-[#475569] transition hover:bg-slate-50"
                                        @click="cancelEditing"
                                    >
                                        Cancel
                                    </button>
                                </div>
                            </div>
                            <template v-else>
                                <h2 class="truncate font-serif text-base font-medium text-[#0F172A]">
                                    {{ genre.name }}
                                </h2>
                                <p class="mt-0.5 truncate font-mono text-xs text-[#64748B]">
                                    {{ genre.slug }}
                                </p>
                            </template>
                        </div>

                        <StatusBadge
                            :status="genre.active ? 'active' : 'inactive'"
                            :label="genre.active ? 'Active' : 'Inactive'"
                        />
                    </div>

                    <div class="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3">
                        <span class="text-xs text-[#64748B] tabular-nums">
                            <strong class="font-semibold text-[#0F172A]">{{ genre.books_count ?? 0 }}</strong>
                            {{ (genre.books_count ?? 0) === 1 ? 'book' : 'books' }}
                        </span>

                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                v-if="editingGenreId !== genre.id"
                                type="button"
                                class="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-[#475569] transition hover:bg-slate-50 hover:text-[#0F172A]"
                                @click="startEditing(genre)"
                            >
                                <Pencil class="h-3.5 w-3.5" :stroke-width="1.5" />
                                <span>Rename</span>
                            </button>
                            <button
                                type="button"
                                :disabled="togglingGenreId === genre.id"
                                class="rounded-md border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-[#475569] transition hover:bg-slate-50 hover:text-[#0F172A] disabled:opacity-60"
                                @click="toggleActive(genre)"
                            >
                                {{
                                    togglingGenreId === genre.id
                                        ? 'Updating...'
                                        : genre.active
                                          ? 'Deactivate'
                                          : 'Activate'
                                }}
                            </button>
                            <button
                                type="button"
                                class="inline-flex items-center gap-1 rounded-md border border-rose-200 bg-white px-2.5 py-1.5 text-xs font-medium text-rose-700 transition hover:bg-rose-50"
                                @click="promptDelete(genre)"
                            >
                                <Trash2 class="h-3.5 w-3.5" :stroke-width="1.5" />
                                <span>Delete</span>
                            </button>
                        </div>
                    </div>
                </article>
            </div>
        </div>

        <Pagination
            class="mt-6"
            :meta="adminStore.genresMeta"
            @page-change="loadGenres"
        />

        <ConfirmModal
            :open="deleteModalOpen"
            title="Delete genre"
            :message="deleteModalMessage"
            confirm-label="Delete genre"
            variant="danger"
            :loading="deleting"
            @confirm="confirmDelete"
            @cancel="closeDeleteModal"
            @update:open="(val) => { if (!val) closeDeleteModal(); }"
        />
    </section>
</template>
