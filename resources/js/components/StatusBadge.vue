<script setup>
import { computed } from 'vue';

const props = defineProps({
    status: {
        type: String,
        required: true,
    },
    label: {
        type: String,
        default: '',
    },
});

const VARIANT_CLASSES = {
    paid: 'border-emerald-200 bg-emerald-50 text-[#059669]',
    published: 'border-emerald-200 bg-emerald-50 text-[#059669]',
    replied: 'border-emerald-200 bg-emerald-50 text-[#059669]',
    featured: 'border-emerald-200 bg-emerald-50 text-[#059669]',
    subscribed: 'border-emerald-200 bg-emerald-50 text-[#059669]',
    completed: 'border-emerald-200 bg-emerald-50 text-[#059669]',
    sent: 'border-emerald-200 bg-emerald-50 text-[#059669]',
    scheduled: 'border-[#3B499B]/25 bg-[#3B499B]/10 text-[#3B499B]',
    daily: 'border-[#3B499B]/25 bg-[#3B499B]/10 text-[#3B499B]',
    active: 'border-emerald-200 bg-emerald-50 text-[#059669]',
    pending: 'border-amber-200 bg-amber-50 text-amber-800',
    dispatching: 'border-amber-200 bg-amber-50 text-amber-800',
    processing: 'border-amber-200 bg-amber-50 text-amber-800',
    completed_with_failures: 'border-amber-200 bg-amber-50 text-amber-800',
    draft: 'border-slate-200 bg-slate-100 text-slate-700',
    test: 'border-slate-200 bg-slate-100 text-slate-700',
    unsubscribed: 'border-slate-200 bg-slate-100 text-slate-700',
    failed: 'border-rose-200 bg-rose-50 text-rose-700',
    bounced: 'border-rose-200 bg-rose-50 text-rose-700',
    cancelled: 'border-rose-200 bg-rose-50 text-rose-700',
    expired: 'border-slate-200 bg-slate-100 text-slate-600',
    author: 'border-[#3B499B]/20 bg-[#3B499B]/5 text-[#3B499B]',
    admin: 'border-slate-300 bg-slate-100 text-[#0F172A]',
};

const normalized = computed(() => props.status.trim().toLowerCase());

const badgeClasses = computed(
    () =>
        VARIANT_CLASSES[normalized.value] ||
        'border-slate-200 bg-slate-100 text-slate-700',
);

const displayText = computed(() => {
    if (props.label) {
        return props.label;
    }

    if (!normalized.value) {
        return '';
    }

    const spaced = normalized.value.replace(/_/g, ' ');
    return spaced.charAt(0).toUpperCase() + spaced.slice(1);
});
</script>

<template>
    <span
        class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-medium leading-4 tracking-tight"
        :class="badgeClasses"
    >
        {{ displayText }}
    </span>
</template>
