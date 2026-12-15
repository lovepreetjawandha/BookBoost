<script setup>
import { onBeforeUnmount, watch } from 'vue';
import { X } from 'lucide-vue-next';

const props = defineProps({
    open: {
        type: Boolean,
        default: false,
    },
    title: {
        type: String,
        required: true,
    },
    message: {
        type: String,
        required: true,
    },
    confirmLabel: {
        type: String,
        default: 'Confirm',
    },
    cancelLabel: {
        type: String,
        default: 'Cancel',
    },
    variant: {
        type: String,
        default: 'primary',
    },
    loading: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits(['confirm', 'cancel', 'update:open']);

function close() {
    if (props.loading) {
        return;
    }
    emit('cancel');
    emit('update:open', false);
}

function handleKeydown(event) {
    if (event.key === 'Escape' && props.open) {
        close();
    }
}

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen) {
            window.addEventListener('keydown', handleKeydown);
        } else {
            window.removeEventListener('keydown', handleKeydown);
        }
    },
    { immediate: true },
);

onBeforeUnmount(() => {
    window.removeEventListener('keydown', handleKeydown);
});
</script>

<template>
    <Teleport to="body">
        <div
            v-if="open"
            class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4 backdrop-blur-[1px]"
            role="dialog"
            aria-modal="true"
            :aria-label="title"
            @click.self="close"
        >
            <div class="max-h-[90vh] w-full max-w-md overflow-y-auto rounded-lg border border-slate-200 bg-white p-6 shadow-lg">
                <div class="flex items-start justify-between gap-4">
                    <h2 class="font-serif text-xl font-medium text-[#0F172A]">
                        {{ title }}
                    </h2>
                    <button
                        type="button"
                        aria-label="Close modal"
                        :disabled="loading"
                        class="rounded p-1 text-[#64748B] transition hover:bg-slate-100 hover:text-[#0F172A] disabled:opacity-50"
                        @click="close"
                    >
                        <X class="h-4 w-4" :stroke-width="1.5" />
                    </button>
                </div>

                <p class="mt-3 text-sm leading-relaxed text-[#475569]">
                    {{ message }}
                </p>

                <div class="mt-6 flex items-center justify-end gap-3">
                    <button
                        type="button"
                        :disabled="loading"
                        class="rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#475569] transition hover:bg-slate-50 hover:text-[#0F172A] disabled:opacity-50"
                        @click="close"
                    >
                        {{ cancelLabel }}
                    </button>
                    <button
                        type="button"
                        :disabled="loading"
                        class="rounded-md px-4 py-2 text-sm font-medium text-white transition disabled:cursor-not-allowed disabled:opacity-60"
                        :class="
                            variant === 'danger'
                                ? 'bg-rose-600 hover:bg-rose-700'
                                : 'bg-[#3B499B] hover:bg-[#2E3A7E]'
                        "
                        @click="emit('confirm')"
                    >
                        {{ loading ? 'Please wait...' : confirmLabel }}
                    </button>
                </div>
            </div>
        </div>
    </Teleport>
</template>
