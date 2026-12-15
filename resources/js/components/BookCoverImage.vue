<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { BookOpen } from 'lucide-vue-next';
import api from '../services/api';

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

const blobUrl = ref('');
const failed = ref(false);
let activeRequestId = 0;
let abortController = null;

const requiresAuthFetch = computed(() => {
    if (!props.src) {
        return false;
    }

    if (props.src.startsWith('blob:') || props.src.startsWith('data:')) {
        return false;
    }

    if (props.isDraft !== undefined) {
        return props.isDraft;
    }

    return props.status !== 'published';
});

const displayedSrc = computed(() => {
    if (!props.src || failed.value) {
        return '';
    }

    return requiresAuthFetch.value ? blobUrl.value : props.src;
});

function revokeBlobUrl() {
    if (blobUrl.value) {
        URL.revokeObjectURL(blobUrl.value);
        blobUrl.value = '';
    }
}

function cancelPendingRequest() {
    if (abortController) {
        abortController.abort();
        abortController = null;
    }
}

function handleImageError() {
    failed.value = true;
}

async function syncCoverSource() {
    activeRequestId += 1;
    const requestId = activeRequestId;

    cancelPendingRequest();
    revokeBlobUrl();
    failed.value = false;

    if (!props.src || !requiresAuthFetch.value) {
        return;
    }

    abortController = new AbortController();
    const requestUrl = props.src.startsWith('/api/') ? props.src.slice(4) : props.src;

    try {
        const response = await api.get(requestUrl, {
            responseType: 'blob',
            signal: abortController.signal,
        });

        if (requestId !== activeRequestId) {
            return;
        }

        const blob = response.data;
        if (!(blob instanceof Blob) || blob.size === 0) {
            failed.value = true;
            return;
        }

        blobUrl.value = URL.createObjectURL(blob);
    } catch (error) {
        if (requestId !== activeRequestId || error?.code === 'ERR_CANCELED') {
            return;
        }

        failed.value = true;
    } finally {
        if (requestId === activeRequestId) {
            abortController = null;
        }
    }
}

watch(
    () => [props.src, requiresAuthFetch.value],
    () => {
        syncCoverSource();
    },
    { immediate: true },
);

onBeforeUnmount(() => {
    activeRequestId += 1;
    cancelPendingRequest();
    revokeBlobUrl();
});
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
