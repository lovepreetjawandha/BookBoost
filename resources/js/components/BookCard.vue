<script setup>
import { computed } from 'vue';
import { RouterLink } from 'vue-router';
import { BookOpen } from 'lucide-vue-next';
import StatusBadge from './StatusBadge.vue';
import { bookDetailRoute } from '../utils/bookRoutes';
import { resolveBookCoverUrl } from '../utils/coverUrl';

const props = defineProps({
    book: {
        type: Object,
        required: true,
    },
    showStatus: {
        type: Boolean,
        default: false,
    },
    to: {
        type: [String, Object],
        default: null,
    },
});

const targetRoute = computed(
    () => props.to || bookDetailRoute(props.book),
);

const formattedPrice = computed(() => {
    const numeric = Number(props.book?.price ?? 0);
    return `$${numeric.toFixed(2)}`;
});
</script>

<template>
    <article
        class="group flex h-full flex-col overflow-hidden rounded-lg border border-slate-200 bg-white transition hover:border-slate-300"
    >
        <component
            :is="targetRoute ? RouterLink : 'div'"
            v-bind="targetRoute ? { to: targetRoute } : {}"
            class="relative block aspect-[3/4] overflow-hidden border-b border-slate-200 bg-[#F8FAFC]"
        >
            <img
                v-if="resolveBookCoverUrl(book)"
                :src="resolveBookCoverUrl(book)"
                :alt="`Cover for ${book.title}`"
                class="h-full w-full object-cover transition duration-300 group-hover:scale-[1.02]"
                loading="lazy"
            />
            <div
                v-else
                class="flex h-full w-full flex-col items-center justify-center gap-3 px-6 text-center text-[#64748B]"
            >
                <BookOpen class="h-8 w-8 text-slate-400" :stroke-width="1.5" />
                <span class="font-serif text-sm text-[#475569] line-clamp-2">
                    {{ book.title }}
                </span>
            </div>

            <div
                v-if="book.is_featured || (showStatus && book.status)"
                class="absolute left-3 top-3 flex flex-wrap items-center gap-1.5"
            >
                <StatusBadge v-if="book.is_featured" status="featured" label="Featured" />
                <StatusBadge v-if="showStatus && book.status" :status="book.status" />
            </div>
        </component>

        <div class="flex flex-1 flex-col p-4">
            <div class="flex items-start justify-between gap-3">
                <p v-if="book.author?.name" class="text-xs font-medium text-[#64748B]">
                    {{ book.author.name }}
                </p>
                <span class="ml-auto shrink-0 text-sm font-semibold text-[#0F172A] tabular-nums">
                    {{ formattedPrice }}
                </span>
            </div>

            <div v-if="book.genre?.name" class="mt-2">
                <span
                    class="inline-flex items-center rounded-full border border-slate-200 bg-[#F8FAFC] px-2.5 py-0.5 text-xs font-medium text-[#475569]"
                >
                    {{ book.genre.name }}
                </span>
            </div>

            <component
                :is="targetRoute ? RouterLink : 'div'"
                v-bind="targetRoute ? { to: targetRoute } : {}"
                class="mt-1.5 block"
            >
                <h3
                    class="font-serif text-lg font-medium leading-snug text-[#0F172A] transition group-hover:text-[#3B499B] line-clamp-2"
                >
                    {{ book.title }}
                </h3>
            </component>

            <p v-if="book.description" class="mt-2 text-sm leading-relaxed text-[#475569] line-clamp-2">
                {{ book.description }}
            </p>

            <div v-if="$slots.actions" class="mt-auto border-t border-slate-100 pt-3">
                <slot name="actions" />
            </div>
        </div>
    </article>
</template>
