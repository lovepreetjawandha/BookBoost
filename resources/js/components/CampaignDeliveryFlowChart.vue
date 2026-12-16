<script setup>
import { computed } from 'vue';
import {
    AlertTriangle,
    ArrowRight,
    CheckCircle2,
    Clock,
    Eye,
    EyeOff,
    MousePointerClick,
    Send,
    UserMinus,
    Users,
} from 'lucide-vue-next';
import { buildPipelineStages } from '../utils/campaignAnalytics';

const props = defineProps({
    pipeline: {
        type: Object,
        default: () => ({}),
    },
    activeFilterKey: {
        type: String,
        default: '',
    },
    disabled: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits(['select-stage']);

const STAGE_META = {
    eligible: {
        icon: Users,
        accent: 'text-[#3B499B]',
        borderActive: 'border-[#3B499B] ring-2 ring-[#3B499B]/15 bg-[#3B499B]/[0.03]',
        subLabel: 'Subscribed pool',
    },
    pending: {
        icon: Clock,
        accent: 'text-amber-700',
        borderActive: 'border-amber-500 ring-2 ring-amber-500/15 bg-amber-50/40',
        subLabel: 'In Redis queue',
    },
    sent: {
        icon: Send,
        accent: 'text-[#3B499B]',
        borderActive: 'border-[#3B499B] ring-2 ring-[#3B499B]/15 bg-[#3B499B]/[0.03]',
        subLabel: 'Delivered to Brevo',
    },
    opened: {
        icon: Eye,
        accent: 'text-[#059669]',
        borderActive: 'border-[#059669] ring-2 ring-[#059669]/15 bg-emerald-50/40',
        subLabel: 'Pixel or webhook',
    },
    clicked: {
        icon: MousePointerClick,
        accent: 'text-amber-700',
        borderActive: 'border-amber-500 ring-2 ring-amber-500/15 bg-amber-50/40',
        subLabel: 'CTA / book link',
    },
    proceeded: {
        icon: CheckCircle2,
        accent: 'text-[#0F172A]',
        borderActive: 'border-[#0F172A] ring-2 ring-slate-900/10 bg-slate-50',
        subLabel: 'Book or inquiry',
    },
};

const DROP_META = {
    failed: {
        icon: AlertTriangle,
        tone: 'border-rose-200 bg-rose-50/60 text-rose-800 hover:border-rose-300',
        activeTone: 'border-rose-500 ring-2 ring-rose-500/15 bg-rose-50',
    },
    ignored: {
        icon: EyeOff,
        tone: 'border-slate-200 bg-[#F8FAFC] text-[#475569] hover:border-slate-300',
        activeTone: 'border-slate-500 ring-2 ring-slate-500/15 bg-slate-100',
    },
    unsubscribed: {
        icon: UserMinus,
        tone: 'border-amber-200 bg-amber-50/60 text-amber-900 hover:border-amber-300',
        activeTone: 'border-amber-500 ring-2 ring-amber-500/15 bg-amber-50',
    },
};

const computedFlow = computed(() => buildPipelineStages(props.pipeline));

function handleSelect(item) {
    if (props.disabled) {
        return;
    }

    emit('select-stage', {
        key: item.key,
        filterType: item.filterType,
        filterValue: item.filterValue,
        label: item.label,
    });
}
</script>

<template>
    <div class="rounded-lg border border-slate-200 bg-white p-5 sm:p-6">
        <div class="flex flex-col justify-between gap-3 border-b border-slate-100 pb-4 sm:flex-row sm:items-center">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                    Delivery Pipeline Flow
                </p>
                <h2 class="mt-0.5 font-serif text-xl font-medium text-[#0F172A]">
                    Reader journey from dispatch to downstream action
                </h2>
            </div>
            <p class="text-xs text-[#64748B]">
                Click any stage or drop-off node to filter the reader drill-down below.
            </p>
        </div>

        <!-- Primary Linear Funnel Stages -->
        <div class="mt-5 overflow-x-auto pb-2">
            <div class="flex min-w-[820px] items-stretch gap-1.5 lg:min-w-0">
                <template v-for="(stage, idx) in computedFlow.stages" :key="stage.key">
                    <button
                        type="button"
                        :disabled="disabled"
                        class="group flex min-w-[116px] flex-1 flex-col justify-between rounded-lg border p-3.5 text-left transition focus:outline-none disabled:cursor-default"
                        :class="[
                            activeFilterKey === stage.key
                                ? STAGE_META[stage.key].borderActive
                                : 'border-slate-200 bg-white hover:border-slate-300 hover:bg-[#F8FAFC]',
                        ]"
                        @click="handleSelect(stage)"
                    >
                        <div class="flex items-center justify-between gap-1.5">
                            <span class="text-[11px] font-semibold uppercase tracking-wider text-[#64748B]">
                                {{ stage.label }}
                            </span>
                            <component
                                :is="STAGE_META[stage.key].icon"
                                class="h-4 w-4 shrink-0"
                                :class="STAGE_META[stage.key].accent"
                                :stroke-width="1.5"
                            />
                        </div>

                        <div class="mt-3">
                            <p class="font-serif text-2xl font-medium text-[#0F172A] tabular-nums">
                                {{ stage.count.toLocaleString() }}
                            </p>
                            <p class="mt-0.5 text-[11px] text-[#64748B]">
                                {{ STAGE_META[stage.key].subLabel }}
                            </p>
                        </div>

                        <div class="mt-3 flex items-center justify-between border-t border-slate-100 pt-2 text-[11px] tabular-nums">
                            <span class="font-medium text-[#0F172A]">
                                {{ stage.rateFromEligible }}%
                            </span>
                            <span class="text-[#64748B]">
                                of eligible
                            </span>
                        </div>
                    </button>

                    <!-- Stage-to-Stage Arrow Connector -->
                    <div
                        v-if="idx < computedFlow.stages.length - 1"
                        class="flex w-10 shrink-0 flex-col items-center justify-center text-center"
                        aria-hidden="true"
                    >
                        <span class="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold text-[#475569] tabular-nums">
                            {{ computedFlow.stages[idx + 1].rateFromPrevious }}%
                        </span>
                        <ArrowRight class="mt-1 h-4 w-4 text-slate-400" :stroke-width="1.5" />
                    </div>
                </template>
            </div>
        </div>

        <!-- Drop-Off Branches -->
        <div class="mt-5 border-t border-slate-100 pt-4">
            <p class="mb-3 text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                Drop-off &amp; Exit Branches
            </p>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <button
                    v-for="drop in computedFlow.dropOffs"
                    :key="drop.key"
                    type="button"
                    :disabled="disabled"
                    class="flex items-center justify-between gap-3 rounded-lg border px-4 py-3 text-left transition focus:outline-none disabled:cursor-default"
                    :class="
                        activeFilterKey === drop.key
                            ? DROP_META[drop.key].activeTone
                            : DROP_META[drop.key].tone
                    "
                    @click="handleSelect(drop)"
                >
                    <div class="flex items-center gap-3 min-w-0">
                        <component
                            :is="DROP_META[drop.key].icon"
                            class="h-4 w-4 shrink-0"
                            :stroke-width="1.5"
                        />
                        <div class="min-w-0">
                            <p class="text-xs font-semibold uppercase tracking-wider">
                                {{ drop.label }}
                            </p>
                            <p class="mt-0.5 text-[11px] opacity-80 tabular-nums">
                                <template v-if="drop.key === 'failed'">
                                    {{ drop.rateFromEligible }}% of eligible ({{ drop.bouncedCount.toLocaleString() }} bounced)
                                </template>
                                <template v-else>
                                    {{ drop.rateFromSent }}% of sent · {{ drop.rateFromEligible }}% of eligible
                                </template>
                            </p>
                        </div>
                    </div>
                    <span class="font-serif text-xl font-medium tabular-nums">
                        {{ drop.count.toLocaleString() }}
                    </span>
                </button>
            </div>
        </div>
    </div>
</template>
