<script setup>
import { computed } from 'vue';
import { ChevronLeft, ChevronRight } from 'lucide-vue-next';

const props = defineProps({
    meta: {
        type: Object,
        default: null,
    },
});

const emit = defineEmits(['page-change']);

const currentPage = computed(() => Number(props.meta?.current_page ?? 1));
const lastPage = computed(() => Number(props.meta?.last_page ?? 1));
const total = computed(() => Number(props.meta?.total ?? 0));

const pages = computed(() => {
    const totalPages = lastPage.value;
    const current = currentPage.value;

    if (totalPages <= 7) {
        return Array.from({ length: totalPages }, (_, index) => index + 1);
    }

    const items = [1];

    if (current > 3) {
        items.push('...');
    }

    const start = Math.max(2, current - 1);
    const end = Math.min(totalPages - 1, current + 1);

    for (let page = start; page <= end; page += 1) {
        items.push(page);
    }

    if (current < totalPages - 2) {
        items.push('...');
    }

    items.push(totalPages);

    return items;
});

function goToPage(page) {
    if (page < 1 || page > lastPage.value || page === currentPage.value) {
        return;
    }

    emit('page-change', page);
}
</script>

<template>
    <nav
        v-if="meta && lastPage > 1"
        aria-label="Pagination"
        class="flex flex-col items-center justify-between gap-4 border-t border-slate-200 pt-6 sm:flex-row"
    >
        <p class="text-sm text-[#64748B] tabular-nums">
            Page {{ currentPage }} of {{ lastPage }} ({{ total }} total)
        </p>

        <div class="flex flex-wrap items-center justify-center gap-1">
            <button
                type="button"
                class="inline-flex h-9 items-center gap-1 rounded-md border border-slate-200 bg-white px-3 text-sm font-medium text-[#475569] transition hover:bg-slate-50 hover:text-[#0F172A] disabled:cursor-not-allowed disabled:opacity-45"
                :disabled="currentPage <= 1"
                @click="goToPage(currentPage - 1)"
            >
                <ChevronLeft class="h-4 w-4" :stroke-width="1.5" />
                <span>Previous</span>
            </button>

            <template v-for="(item, index) in pages" :key="`${item}-${index}`">
                <span
                    v-if="item === '...'"
                    class="inline-flex h-9 w-9 items-center justify-center text-sm text-[#64748B]"
                >
                    ...
                </span>
                <button
                    v-else
                    type="button"
                    class="inline-flex h-9 w-9 items-center justify-center rounded-md border text-sm font-medium tabular-nums transition"
                    :class="
                        item === currentPage
                            ? 'border-[#3B499B] bg-[#3B499B] text-white'
                            : 'border-slate-200 bg-white text-[#475569] hover:bg-slate-50 hover:text-[#0F172A]'
                    "
                    :aria-current="item === currentPage ? 'page' : undefined"
                    @click="goToPage(item)"
                >
                    {{ item }}
                </button>
            </template>

            <button
                type="button"
                class="inline-flex h-9 items-center gap-1 rounded-md border border-slate-200 bg-white px-3 text-sm font-medium text-[#475569] transition hover:bg-slate-50 hover:text-[#0F172A] disabled:cursor-not-allowed disabled:opacity-45"
                :disabled="currentPage >= lastPage"
                @click="goToPage(currentPage + 1)"
            >
                <span>Next</span>
                <ChevronRight class="h-4 w-4" :stroke-width="1.5" />
            </button>
        </div>
    </nav>
</template>
