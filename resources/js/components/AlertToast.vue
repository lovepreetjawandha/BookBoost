<script setup>
import { AlertCircle, AlertTriangle, CheckCircle2, Info, X } from 'lucide-vue-next';
import { useToastStore } from '../stores/toast';

const toastStore = useToastStore();

const ICON_MAP = {
    success: CheckCircle2,
    error: AlertCircle,
    warning: AlertTriangle,
    info: Info,
};

const BORDER_MAP = {
    success: 'border-l-[#059669]',
    error: 'border-l-rose-600',
    warning: 'border-l-amber-600',
    info: 'border-l-[#3B499B]',
};

const ICON_COLOR_MAP = {
    success: 'text-[#059669]',
    error: 'text-rose-600',
    warning: 'text-amber-600',
    info: 'text-[#3B499B]',
};
</script>

<template>
    <div
        aria-live="polite"
        aria-atomic="true"
        class="pointer-events-none fixed left-4 right-4 top-20 z-50 flex flex-col gap-3 sm:left-auto sm:w-full sm:max-w-sm"
    >
        <div
            v-for="item in toastStore.toasts"
            :key="item.id"
            role="status"
            class="pointer-events-auto flex items-start gap-3 rounded-lg border border-slate-200 border-l-4 bg-white p-4 shadow-sm"
            :class="BORDER_MAP[item.type] || BORDER_MAP.info"
        >
            <component
                :is="ICON_MAP[item.type] || ICON_MAP.info"
                class="mt-0.5 h-[18px] w-[18px] shrink-0"
                :class="ICON_COLOR_MAP[item.type] || ICON_COLOR_MAP.info"
                :stroke-width="1.5"
            />

            <div class="min-w-0 flex-1">
                <p v-if="item.title" class="text-sm font-medium text-[#0F172A]">
                    {{ item.title }}
                </p>
                <p v-if="item.message" class="mt-0.5 text-sm text-[#475569]">
                    {{ item.message }}
                </p>
            </div>

            <button
                type="button"
                aria-label="Dismiss notification"
                class="rounded p-1 text-[#64748B] transition hover:bg-slate-100 hover:text-[#0F172A]"
                @click="toastStore.dismiss(item.id)"
            >
                <X class="h-4 w-4" :stroke-width="1.5" />
            </button>
        </div>
    </div>
</template>
