<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import { AlertCircle, BookOpen, CheckCircle2, MailX } from 'lucide-vue-next';
import api, { extractApiError } from '../../services/api';
import { useToastStore } from '../../stores/toast';
import { formatDisplayDate } from '../../utils/formatters';

const route = useRoute();
const toastStore = useToastStore();

const loading = ref(true);
const submitting = ref(false);
const notFound = ref(false);
const loadError = ref('');
const submitError = ref('');
const subscriber = ref(null);
const confirmationMessage = ref('');

const deliveryToken = computed(() => {
    const raw = route.query.delivery;
    const candidate = Array.isArray(raw) ? raw[0] : raw;
    return typeof candidate === 'string' && candidate.trim() !== '' ? candidate.trim() : '';
});

const isUnsubscribed = computed(
    () => subscriber.value?.status === 'unsubscribed' || Boolean(confirmationMessage.value),
);

const isBounced = computed(() => subscriber.value?.status === 'bounced');

async function loadUnsubscribeDetails(token) {
    loading.value = true;
    notFound.value = false;
    loadError.value = '';
    submitError.value = '';
    confirmationMessage.value = '';
    subscriber.value = null;

    if (!token) {
        notFound.value = true;
        loading.value = false;
        return;
    }

    try {
        const response = await api.get(
            `/public/newsletter/unsubscribe/${encodeURIComponent(token)}`,
        );
        subscriber.value = response.data?.data ?? null;
    } catch (error) {
        if (error?.response?.status === 404) {
            notFound.value = true;
        } else {
            loadError.value = extractApiError(
                error,
                'Unable to load unsubscribe details right now.',
            );
        }
    } finally {
        loading.value = false;
    }
}

async function confirmUnsubscribe() {
    const token = route.params.token;
    if (!token || submitting.value) {
        return;
    }

    submitting.value = true;
    submitError.value = '';

    try {
        const payload = deliveryToken.value ? { delivery_token: deliveryToken.value } : {};
        const params = deliveryToken.value ? { delivery: deliveryToken.value } : undefined;
        const response = await api.post(
            `/public/newsletter/unsubscribe/${encodeURIComponent(token)}`,
            payload,
            { params },
        );

        const data = response.data?.data ?? null;
        if (data) {
            subscriber.value = data;
            confirmationMessage.value =
                data.message || 'You have been unsubscribed from BookBoost promotional emails.';
            toastStore.info('You have been unsubscribed.', 'Preferences updated');
        }
    } catch (error) {
        submitError.value = extractApiError(
            error,
            'Unable to complete your unsubscribe request right now.',
        );
    } finally {
        submitting.value = false;
    }
}

watch(
    () => route.params.token,
    (nextToken, prevToken) => {
        if (nextToken && nextToken !== prevToken) {
            loadUnsubscribeDetails(nextToken);
        }
    },
);

onMounted(() => {
    loadUnsubscribeDetails(route.params.token);
});
</script>

<template>
    <section class="mx-auto max-w-xl px-4 py-16 sm:px-6">
        <div class="rounded-lg border border-slate-200 bg-white p-6 sm:p-8">
            <div v-if="loading" class="space-y-4 animate-pulse">
                <div class="h-4 w-32 rounded bg-slate-100" />
                <div class="h-8 w-3/4 rounded bg-slate-200" />
                <div class="h-4 w-full rounded bg-slate-100" />
                <div class="h-10 w-56 rounded bg-slate-200" />
            </div>

            <div v-else-if="notFound" class="py-4 text-center">
                <MailX class="mx-auto h-9 w-9 text-slate-400" :stroke-width="1.5" />
                <h1 class="mt-4 font-serif text-2xl font-medium text-[#0F172A]">
                    Unsubscribe link not found
                </h1>
                <p class="mt-2 text-sm leading-relaxed text-[#475569]">
                    This unsubscribe link may be invalid or no longer active. If you still need assistance, please reach out on our contact page.
                </p>
                <div class="mt-6 flex flex-wrap justify-center gap-3">
                    <RouterLink
                        :to="{ name: 'books.index' }"
                        class="rounded-md bg-[#3B499B] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E]"
                    >
                        Browse catalog
                    </RouterLink>
                    <RouterLink
                        :to="{ name: 'contact' }"
                        class="rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#0F172A] transition hover:bg-slate-50"
                    >
                        Contact support
                    </RouterLink>
                </div>
            </div>

            <div v-else-if="loadError" class="py-4 text-center" role="alert">
                <AlertCircle class="mx-auto h-9 w-9 text-rose-500" :stroke-width="1.5" />
                <p class="mt-3 text-sm text-[#475569]">{{ loadError }}</p>
                <button
                    type="button"
                    class="mt-5 rounded-md bg-[#3B499B] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E]"
                    @click="loadUnsubscribeDetails(route.params.token)"
                >
                    Retry
                </button>
            </div>

            <div v-else-if="isUnsubscribed" class="py-4 text-center">
                <CheckCircle2 class="mx-auto h-10 w-10 text-[#059669]" :stroke-width="1.5" />
                <p class="mt-4 text-xs font-semibold uppercase tracking-wider text-[#059669]">
                    Email Preferences Updated
                </p>
                <h1 class="mt-1 font-serif text-2xl font-medium text-[#0F172A]">
                    You are unsubscribed
                </h1>
                <p class="mt-2 text-sm leading-relaxed text-[#475569]">
                    {{ confirmationMessage || 'This address is already unsubscribed from daily promotional emails.' }}
                </p>
                <p v-if="subscriber?.masked_email" class="mt-3 text-xs text-[#64748B]">
                    Recipient: <span class="font-medium text-[#0F172A]">{{ subscriber.masked_email }}</span>
                    <span v-if="subscriber.unsubscribed_at">
                        · Effective {{ formatDisplayDate(subscriber.unsubscribed_at) }}
                    </span>
                </p>
                <div class="mt-6">
                    <RouterLink
                        :to="{ name: 'books.index' }"
                        class="inline-flex items-center gap-2 rounded-md bg-[#3B499B] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E]"
                    >
                        <BookOpen class="h-4 w-4" :stroke-width="1.5" />
                        <span>Browse BookBoost catalog</span>
                    </RouterLink>
                </div>
            </div>

            <div v-else-if="isBounced" class="py-4 text-center">
                <MailX class="mx-auto h-9 w-9 text-rose-500" :stroke-width="1.5" />
                <h1 class="mt-4 font-serif text-2xl font-medium text-[#0F172A]">
                    Deliveries already paused
                </h1>
                <p class="mt-2 text-sm leading-relaxed text-[#475569]">
                    Promotional emails to <span class="font-medium text-[#0F172A]">{{ subscriber?.masked_email }}</span> are already stopped due to a prior delivery bounce.
                </p>
                <div class="mt-6">
                    <RouterLink
                        :to="{ name: 'books.index' }"
                        class="inline-flex items-center gap-2 rounded-md bg-[#3B499B] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E]"
                    >
                        <span>Return to catalog</span>
                    </RouterLink>
                </div>
            </div>

            <div v-else>
                <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                    Newsletter Preferences
                </p>
                <h1 class="mt-1 font-serif text-2xl font-medium text-[#0F172A] sm:text-3xl">
                    Unsubscribe from daily promotions
                </h1>
                <p class="mt-2 text-sm leading-relaxed text-[#475569]">
                    Confirm below to stop receiving BookBoost's daily featured book digest for
                    <span class="font-medium text-[#0F172A]">{{ subscriber?.masked_email }}</span>.
                </p>

                <div
                    v-if="submitError"
                    class="mt-4 rounded-md border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-xs text-rose-700"
                    role="alert"
                >
                    {{ submitError }}
                </div>

                <div class="mt-6 flex flex-wrap items-center gap-3 border-t border-slate-100 pt-5">
                    <button
                        type="button"
                        :disabled="submitting"
                        class="inline-flex items-center justify-center rounded-md bg-[#3B499B] px-5 py-2.5 text-sm font-medium text-white transition hover:bg-[#2E3A7E] disabled:opacity-60"
                        @click="confirmUnsubscribe"
                    >
                        {{ submitting ? 'Updating...' : 'Unsubscribe from Daily Promotions' }}
                    </button>
                    <RouterLink
                        :to="{ name: 'books.index' }"
                        class="rounded-md border border-slate-200 bg-white px-4 py-2.5 text-sm font-medium text-[#475569] transition hover:bg-slate-50"
                    >
                        Keep subscription &amp; browse books
                    </RouterLink>
                </div>
            </div>
        </div>
    </section>
</template>
