<script setup>
import { onBeforeUnmount, ref, watch } from 'vue';
import { Send, X } from 'lucide-vue-next';

const props = defineProps({
    open: {
        type: Boolean,
        default: false,
    },
    inquiry: {
        type: Object,
        default: null,
    },
    loading: {
        type: Boolean,
        default: false,
    },
    error: {
        type: String,
        default: '',
    },
});

const emit = defineEmits(['submit', 'cancel', 'update:open']);

const replyMessage = ref('');

function close() {
    if (props.loading) {
        return;
    }
    emit('cancel');
    emit('update:open', false);
}

function handleSubmit() {
    emit('submit', replyMessage.value);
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
            replyMessage.value = props.inquiry?.reply_message || '';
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
            v-if="open && inquiry"
            class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4 backdrop-blur-[1px]"
            role="dialog"
            aria-modal="true"
            aria-label="Reply to inquiry"
            @click.self="close"
        >
            <div class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-lg border border-slate-200 bg-white p-6 shadow-lg">
                <div class="flex items-start justify-between gap-4 border-b border-slate-200 pb-4">
                    <div>
                        <h2 class="font-serif text-xl font-medium text-[#0F172A]">
                            Reply to inquiry
                        </h2>
                        <p class="mt-1 text-sm text-[#64748B]">
                            {{ inquiry.name }} · {{ inquiry.email }}
                        </p>
                    </div>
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

                <div class="mt-4 rounded-md border border-slate-200 bg-[#F8FAFC] p-3.5">
                    <p class="text-xs font-medium text-[#64748B]">Original message</p>
                    <p class="mt-1.5 whitespace-pre-line text-sm text-[#0F172A]">
                        {{ inquiry.message }}
                    </p>
                </div>

                <form class="mt-4 space-y-4" @submit.prevent="handleSubmit">
                    <div>
                        <label
                            for="reply-message-input"
                            class="block text-sm font-medium text-[#0F172A]"
                        >
                            Reply message
                        </label>
                        <textarea
                            id="reply-message-input"
                            v-model="replyMessage"
                            rows="5"
                            required
                            maxlength="3000"
                            placeholder="Write your response to this inquiry..."
                            class="mt-1.5 w-full rounded-md border border-slate-200 bg-white px-3 py-2 text-sm text-[#0F172A] placeholder:text-[#64748B] focus:border-[#3B499B] focus:outline-none"
                        />
                        <div class="mt-1 flex items-center justify-between">
                            <p v-if="error" class="text-xs font-medium text-rose-600" role="alert">
                                {{ error }}
                            </p>
                            <span v-else class="text-xs text-[#64748B]">
                                Sent via Brevo email delivery
                            </span>
                            <span class="text-xs text-[#64748B] tabular-nums">
                                {{ replyMessage.length }} / 3000
                            </span>
                        </div>
                    </div>

                    <div class="flex items-center justify-end gap-3 pt-2">
                        <button
                            type="button"
                            :disabled="loading"
                            class="rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#475569] transition hover:bg-slate-50 hover:text-[#0F172A] disabled:opacity-50"
                            @click="close"
                        >
                            Cancel
                        </button>
                        <button
                            type="submit"
                            :disabled="loading || !replyMessage.trim()"
                            class="inline-flex items-center gap-2 rounded-md bg-[#3B499B] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E] disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            <Send class="h-4 w-4" :stroke-width="1.5" />
                            <span>{{ loading ? 'Sending...' : 'Send reply' }}</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </Teleport>
</template>
