<script setup>
import { computed, useId } from 'vue';

const props = defineProps({
    id: {
        type: String,
        default: '',
    },
    label: {
        type: String,
        required: true,
    },
    error: {
        type: String,
        default: '',
    },
    hint: {
        type: String,
        default: '',
    },
    required: {
        type: Boolean,
        default: false,
    },
});

const generatedId = useId();
const fieldId = computed(() => props.id || `field-${generatedId}`);
const hasError = computed(() => Boolean(props.error));
</script>

<template>
    <div class="space-y-1.5">
        <label
            :for="fieldId"
            class="block text-sm font-medium text-[#0F172A]"
        >
            {{ label }}
            <span v-if="required" class="text-rose-600" aria-hidden="true">*</span>
        </label>

        <slot :field-id="fieldId" :has-error="hasError" />

        <p
            v-if="hasError"
            class="text-xs font-medium text-rose-600"
            role="alert"
        >
            {{ error }}
        </p>
        <p
            v-else-if="hint"
            class="text-xs text-[#64748B]"
        >
            {{ hint }}
        </p>
    </div>
</template>
