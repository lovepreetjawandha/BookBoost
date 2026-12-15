<script setup>
import { computed, ref, watch } from 'vue';
import { BookOpen } from 'lucide-vue-next';

const props = defineProps({
    src: {
        type: String,
        default: null,
    },
    alt: {
        type: String,
        default: '',
    },
    status: {
        type: String,
        default: 'published',
    },
    isDraft: {
        type: Boolean,
        default: undefined,
    },
    imgClass: {
        type: String,
        default: 'h-full w-full object-cover',
    },
    placeholderClass: {
        type: String,
        default: 'flex h-full w-full items-center justify-center text-slate-400',
    },
    iconClass: {
        type: String,
        default: 'h-4 w-4',
    },
});

const failed = ref(false);

const displayedSrc = computed(() => {
    if (!props.src || failed.value) {
        return '';
    }

    return props.src;
});

function handleImageError() {
    failed.value = true;
}

watch(
    () => props.src,
    () => {
        failed.value = false;
    },
);
</script>

<template>
    <img
        v-if="displayedSrc"
        :src="displayedSrc"
        :alt="alt"
        :class="imgClass"
        @error="handleImageError"
    />
    <div v-else :class="placeholderClass">
        <slot name="fallback">
            <BookOpen :class="iconClass" :stroke-width="1.5" />
        </slot>
    </div>
</template>
