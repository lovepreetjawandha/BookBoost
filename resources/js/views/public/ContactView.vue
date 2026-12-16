<script setup>
import { computed, reactive, ref } from 'vue';
import { RouterLink } from 'vue-router';
import { AlertCircle, BookOpen, CheckCircle2, Mail, Send } from 'lucide-vue-next';
import FormField from '../../components/FormField.vue';
import api from '../../services/api';
import { isValidEmail, useValidation } from '../../composables/useValidation';
import { useToastStore } from '../../stores/toast';
import {
    extractCampaignDeliveryToken,
    markCampaignProceeded,
} from '../../utils/campaignAnalytics';

const toastStore = useToastStore();

const {
    generalError,
    getError,
    setFieldError,
    clearError,
    clearErrors,
    setErrorsFromResponse,
} = useValidation();

const form = reactive({
    name: '',
    email: '',
    message: '',
});

const submitting = ref(false);
const submittedMessage = ref('');

const messageLength = computed(() => form.message.trim().length);

function validateClient() {
    let valid = true;

    const trimmedName = form.name.trim();
    if (!trimmedName) {
        setFieldError('name', 'Please enter your name.');
        valid = false;
    } else if (trimmedName.length < 2) {
        setFieldError('name', 'Name must be at least 2 characters.');
        valid = false;
    } else if (trimmedName.length > 120) {
        setFieldError('name', 'Name cannot exceed 120 characters.');
        valid = false;
    }

    const trimmedEmail = form.email.trim();
    if (!trimmedEmail) {
        setFieldError('email', 'Please enter your email address.');
        valid = false;
    } else if (!isValidEmail(trimmedEmail)) {
        setFieldError('email', 'Please enter a valid email address.');
        valid = false;
    }

    const trimmedMessage = form.message.trim();
    if (!trimmedMessage) {
        setFieldError('message', 'Please enter a message.');
        valid = false;
    } else if (trimmedMessage.length < 10) {
        setFieldError('message', 'Message must be at least 10 characters.');
        valid = false;
    } else if (trimmedMessage.length > 2000) {
        setFieldError('message', 'Message cannot exceed 2000 characters.');
        valid = false;
    }

    return valid;
}

async function handleSubmit() {
    clearErrors();

    if (!validateClient()) {
        return;
    }

    submitting.value = true;

    try {
        const response = await api.post('/public/contact', {
            name: form.name.trim(),
            email: form.email.trim(),
            message: form.message.trim(),
        });

        const message =
            response.data?.data?.message ||
            'Your message has been received. We will respond shortly.';

        submittedMessage.value = message;
        toastStore.success(message, 'Message sent');

        if (typeof window !== 'undefined') {
            const deliveryToken = extractCampaignDeliveryToken({}, window.sessionStorage);
            if (deliveryToken) {
                markCampaignProceeded(deliveryToken, window.sessionStorage, api);
            }
        }

        form.name = '';
        form.email = '';
        form.message = '';
    } catch (error) {
        const { message } = setErrorsFromResponse(
            error,
            'Unable to send your message right now.',
        );
        if (
            error?.response?.status !== 429 &&
            Object.keys(error?.validationErrors || {}).length === 0
        ) {
            toastStore.error(message);
        }
    } finally {
        submitting.value = false;
    }
}

function startNewInquiry() {
    submittedMessage.value = '';
    clearErrors();
}
</script>

<template>
    <section class="mx-auto max-w-6xl px-4 py-12 sm:px-6 lg:px-8">
        <div class="grid gap-12 lg:grid-cols-12">
            <!-- Editorial Context Sidebar -->
            <div class="lg:col-span-5">
                <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                    Editorial Desk
                </p>
                <h1 class="mt-2 font-serif text-3xl font-medium text-[#0F172A] sm:text-4xl">
                    Contact BookBoost
                </h1>
                <p class="mt-3 text-base leading-relaxed text-[#475569]">
                    Questions about featured placements, author listings, or a specific title in the catalog. Send a note to our editorial team and we will follow up by email.
                </p>

                <div class="mt-8 space-y-4 border-t border-slate-200 pt-6">
                    <div class="flex items-start gap-3">
                        <Mail class="mt-0.5 h-5 w-5 shrink-0 text-[#3B499B]" :stroke-width="1.5" />
                        <div>
                            <h2 class="text-sm font-medium text-[#0F172A]">Direct inquiry review</h2>
                            <p class="mt-0.5 text-sm text-[#475569]">
                                Every submission is logged for our editorial administrators and answered directly.
                            </p>
                        </div>
                    </div>

                    <div class="flex items-start gap-3">
                        <BookOpen class="mt-0.5 h-5 w-5 shrink-0 text-[#3B499B]" :stroke-width="1.5" />
                        <div>
                            <h2 class="text-sm font-medium text-[#0F172A]">Looking to promote a book</h2>
                            <p class="mt-0.5 text-sm text-[#475569]">
                                You can create an author account immediately and schedule a featured placement from your dashboard.
                            </p>
                            <RouterLink
                                :to="{ name: 'register' }"
                                class="mt-1.5 inline-block text-sm font-medium text-[#3B499B] transition hover:text-[#2E3A7E]"
                            >
                                Register as author
                            </RouterLink>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Contact Form Card -->
            <div class="lg:col-span-7">
                <div class="rounded-lg border border-slate-200 bg-white p-6 sm:p-8">
                    <div v-if="submittedMessage" class="py-6 text-center">
                        <CheckCircle2
                            class="mx-auto h-10 w-10 text-[#059669]"
                            :stroke-width="1.5"
                        />
                        <h2 class="mt-4 font-serif text-2xl font-medium text-[#0F172A]">
                            Inquiry received
                        </h2>
                        <p class="mx-auto mt-2 max-w-md text-sm leading-relaxed text-[#475569]">
                            {{ submittedMessage }}
                        </p>
                        <div class="mt-6 flex flex-wrap justify-center gap-3">
                            <button
                                type="button"
                                class="rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#0F172A] transition hover:bg-[#F8FAFC]"
                                @click="startNewInquiry"
                            >
                                Send another message
                            </button>
                            <RouterLink
                                :to="{ name: 'books.index' }"
                                class="rounded-md bg-[#3B499B] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E]"
                            >
                                Browse catalog
                            </RouterLink>
                        </div>
                    </div>

                    <form v-else class="space-y-5" novalidate @submit.prevent="handleSubmit">
                        <div
                            v-if="generalError"
                            class="flex items-start gap-2.5 rounded-md border border-rose-200 bg-rose-50 px-3.5 py-3 text-sm text-rose-700"
                            role="alert"
                        >
                            <AlertCircle class="mt-0.5 h-4 w-4 shrink-0" :stroke-width="1.5" />
                            <span>{{ generalError }}</span>
                        </div>

                        <FormField
                            id="contact-name"
                            label="Your name"
                            :error="getError('name')"
                            required
                        >
                            <template #default="{ fieldId, hasError }">
                                <input
                                    :id="fieldId"
                                    v-model="form.name"
                                    type="text"
                                    autocomplete="name"
                                    placeholder="Clara Vance"
                                    class="w-full rounded-md border bg-white px-3.5 py-2 text-sm text-[#0F172A] placeholder:text-[#64748B] focus:outline-none"
                                    :class="
                                        hasError
                                            ? 'border-rose-400 focus:border-rose-500'
                                            : 'border-slate-200 focus:border-[#3B499B]'
                                    "
                                    @input="clearError('name')"
                                />
                            </template>
                        </FormField>

                        <FormField
                            id="contact-email"
                            label="Email address"
                            :error="getError('email')"
                            required
                        >
                            <template #default="{ fieldId, hasError }">
                                <input
                                    :id="fieldId"
                                    v-model="form.email"
                                    type="email"
                                    autocomplete="email"
                                    placeholder="clara@example.com"
                                    class="w-full rounded-md border bg-white px-3.5 py-2 text-sm text-[#0F172A] placeholder:text-[#64748B] focus:outline-none"
                                    :class="
                                        hasError
                                            ? 'border-rose-400 focus:border-rose-500'
                                            : 'border-slate-200 focus:border-[#3B499B]'
                                    "
                                    @input="clearError('email')"
                                />
                            </template>
                        </FormField>

                        <FormField
                            id="contact-message"
                            label="Message"
                            :error="getError('message')"
                            :hint="`Minimum 10 characters (${messageLength}/2000)`"
                            required
                        >
                            <template #default="{ fieldId, hasError }">
                                <textarea
                                    :id="fieldId"
                                    v-model="form.message"
                                    rows="5"
                                    placeholder="Share details about your question or catalog inquiry..."
                                    class="w-full rounded-md border bg-white px-3.5 py-2.5 text-sm text-[#0F172A] placeholder:text-[#64748B] focus:outline-none"
                                    :class="
                                        hasError
                                            ? 'border-rose-400 focus:border-rose-500'
                                            : 'border-slate-200 focus:border-[#3B499B]'
                                    "
                                    @input="clearError('message')"
                                />
                            </template>
                        </FormField>

                        <div class="pt-1">
                            <button
                                type="submit"
                                :disabled="submitting"
                                class="inline-flex w-full items-center justify-center gap-2 rounded-md bg-[#3B499B] px-5 py-2.5 text-sm font-medium text-white transition hover:bg-[#2E3A7E] disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto"
                            >
                                <Send class="h-4 w-4" :stroke-width="1.5" />
                                <span>{{ submitting ? 'Sending...' : 'Send message' }}</span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </section>
</template>
