<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { loadStripe } from '@stripe/stripe-js';
import {
    AlertCircle,
    ArrowLeft,
    ArrowRight,
    BookOpen,
    Calendar,
    Check,
    CreditCard,
    Info,
    Lock,
    RefreshCw,
} from 'lucide-vue-next';
import FormField from '../../components/FormField.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import { useValidation } from '../../composables/useValidation';
import api, { extractApiError } from '../../services/api';
import { useBooksStore } from '../../stores/books';
import { usePromotionsStore } from '../../stores/promotions';
import { useToastStore } from '../../stores/toast';
import { authorBookEditRoute } from '../../utils/bookRoutes';
import { resolveBookCoverUrl } from '../../utils/coverUrl';
import {
    addDaysToDateString,
    formatCurrency,
    formatDisplayDate,
    getLocalTodayDateString,
} from '../../utils/formatters';

const route = useRoute();
const router = useRouter();
const booksStore = useBooksStore();
const promotionsStore = usePromotionsStore();
const toastStore = useToastStore();

const {
    generalError,
    getError,
    setFieldError,
    clearError,
    clearErrors,
    setErrorsFromResponse,
} = useValidation();

const loadingInitial = ref(true);
const initialLoadError = ref('');
const allAuthorBooks = ref([]);

const step = ref(1);
const selectedPlanId = ref(null);
const selectedBookToken = ref('');
const todayString = getLocalTodayDateString();
const promotionDate = ref(todayString);
const preselectedDraftTitle = ref('');

const checkoutSession = ref(null);
const paymentMountRef = ref(null);
const stripeMounting = ref(false);
const stripeReady = ref(false);
const stripeLoadError = ref('');
const paymentSubmitting = ref(false);
const paymentError = ref('');
const confirmError = ref('');
const paidOrderTokenAwaitingConfirm = ref(null);

let stripeInstance = null;
let elementsInstance = null;
let paymentElementInstance = null;

const publishedBooks = computed(() =>
    allAuthorBooks.value.filter((book) => book.status === 'published'),
);

const draftBooks = computed(() =>
    allAuthorBooks.value.filter((book) => book.status === 'draft'),
);

const selectedPlan = computed(
    () => promotionsStore.plans.find((plan) => plan.id === Number(selectedPlanId.value)) ?? null,
);

const selectedBook = computed(
    () => publishedBooks.value.find((book) => book.public_token === selectedBookToken.value) ?? null,
);

const previewEndDate = computed(() => {
    if (!selectedPlan.value || !promotionDate.value) {
        return '';
    }

    return addDaysToDateString(promotionDate.value, selectedPlan.value.duration_days);
});

const canInitiateCheckout = computed(() =>
    Boolean(selectedPlan.value && selectedBook.value && promotionDate.value && !promotionsStore.checkoutLoading),
);

function destroyStripeInstances() {
    if (paymentElementInstance) {
        try {
            paymentElementInstance.destroy();
        } catch {
            // Ignore cleanup errors if element already unmounted.
        }
        paymentElementInstance = null;
    }

    elementsInstance = null;
    stripeInstance = null;
}

function teardownStripe() {
    destroyStripeInstances();
    stripeMounting.value = false;
    stripeReady.value = false;
    stripeLoadError.value = '';
    paymentError.value = '';
    confirmError.value = '';
    paidOrderTokenAwaitingConfirm.value = null;
}

async function fetchAllAuthorBooks() {
    const firstPage = await booksStore.fetchAuthorBooks({ page: 1, per_page: 50 });
    const collected = [...firstPage];
    const lastPage = Number(booksStore.authorMeta?.last_page ?? 1);

    for (let page = 2; page <= lastPage && page <= 10; page += 1) {
        const response = await api.get('/author/books', {
            params: { page, per_page: 50 },
        });
        const items = response.data?.data ?? [];
        collected.push(...items);
    }

    allAuthorBooks.value = collected;
}

function applyInitialSelections() {
    if (promotionsStore.plans.length > 0 && !selectedPlanId.value) {
        selectedPlanId.value = promotionsStore.plans[0].id;
    }

    const rawQueryBook = typeof route.query.book === 'string' ? route.query.book.trim() : '';
    if (rawQueryBook) {
        const matchingPublished = publishedBooks.value.find(
            (book) => book.public_token === rawQueryBook,
        );
        if (matchingPublished) {
            selectedBookToken.value = matchingPublished.public_token;
            preselectedDraftTitle.value = '';
            return;
        }

        const matchingDraft = draftBooks.value.find(
            (book) => book.public_token === rawQueryBook,
        );
        if (matchingDraft) {
            preselectedDraftTitle.value = matchingDraft.title;
        }
    }

    if (publishedBooks.value.length > 0 && !selectedBookToken.value) {
        selectedBookToken.value = publishedBooks.value[0].public_token ?? '';
    }
}

async function loadInitialData() {
    loadingInitial.value = true;
    initialLoadError.value = '';

    try {
        await Promise.all([
            promotionsStore.fetchPlans(),
            fetchAllAuthorBooks(),
        ]);
        applyInitialSelections();
    } catch (error) {
        if (error?.response?.status !== 429) {
            initialLoadError.value = extractApiError(
                error,
                'Unable to load promotion plans and books right now.',
            );
        } else {
            initialLoadError.value = 'Rate limit reached while loading promotion options. Please wait a moment and retry.';
        }
    } finally {
        loadingInitial.value = false;
    }
}

function validateStepOne() {
    let valid = true;

    if (!selectedPlan.value) {
        setFieldError('plan_id', 'Please select a promotion plan.');
        valid = false;
    }

    if (!selectedBook.value) {
        setFieldError('book_token', 'Please select a published book to promote.');
        valid = false;
    }

    if (!promotionDate.value) {
        setFieldError('promotion_date', 'Please choose a promotion start date.');
        valid = false;
    } else if (promotionDate.value < todayString) {
        setFieldError('promotion_date', 'Promotion start date must be today or in the future.');
        valid = false;
    }

    return valid;
}

async function mountStripeElements() {
    destroyStripeInstances();

    const session = checkoutSession.value;
    if (!session?.publishable_key || !session?.client_secret) {
        stripeLoadError.value = 'Stripe checkout keys are missing from the server response. Please verify STRIPE_KEY configuration.';
        return;
    }

    stripeMounting.value = true;
    stripeLoadError.value = '';
    stripeReady.value = false;

    try {
        const stripe = await loadStripe(session.publishable_key);
        if (!stripe) {
            stripeLoadError.value = 'Unable to initialize Stripe.js. Please check your network or content security settings.';
            stripeMounting.value = false;
            return;
        }

        await nextTick();
        if (!paymentMountRef.value) {
            stripeLoadError.value = 'Payment form container is unavailable.';
            stripeMounting.value = false;
            return;
        }

        stripeInstance = stripe;
        elementsInstance = stripe.elements({
            clientSecret: session.client_secret,
            appearance: {
                theme: 'stripe',
                variables: {
                    colorPrimary: '#3B499B',
                    colorBackground: '#FFFFFF',
                    colorText: '#0F172A',
                    colorDanger: '#DC2626',
                    borderRadius: '6px',
                    fontFamily: 'Inter, ui-sans-serif, system-ui, sans-serif',
                },
            },
        });

        paymentElementInstance = elementsInstance.create('payment', {
            layout: 'tabs',
        });

        paymentElementInstance.on('ready', () => {
            stripeReady.value = true;
            stripeMounting.value = false;
        });

        paymentElementInstance.on('loaderror', (event) => {
            stripeLoadError.value =
                event?.error?.message ||
                'Unable to load the payment form. Please refresh or check your Stripe configuration.';
            stripeMounting.value = false;
        });

        paymentElementInstance.mount(paymentMountRef.value);
    } catch (error) {
        stripeLoadError.value = error?.message || 'Unable to load Stripe payment form.';
        stripeMounting.value = false;
    }
}

async function handleProceedToCheckout() {
    clearErrors();

    if (!validateStepOne() || promotionsStore.checkoutLoading) {
        return;
    }

    try {
        const session = await promotionsStore.createCheckout({
            book_token: selectedBookToken.value,
            plan_id: Number(selectedPlanId.value),
            promotion_date: promotionDate.value,
        });

        checkoutSession.value = session;
        step.value = 2;
        await nextTick();
        await mountStripeElements();
    } catch (error) {
        setErrorsFromResponse(error, 'Unable to start checkout. Please check your selection.');
    }
}

function goBackToSelection() {
    if (paymentSubmitting.value || promotionsStore.confirmLoading) {
        return;
    }

    teardownStripe();
    checkoutSession.value = null;
    step.value = 1;
}

async function confirmOrderWithServer(orderToken) {
    confirmError.value = '';

    try {
        await promotionsStore.confirmOrder(orderToken);
        toastStore.success('Your book promotion has been confirmed.', 'Promotion booked');
        await router.push({ name: 'author.promotions' });
    } catch (error) {
        const status = error?.response?.status;
        if (status === 429) {
            confirmError.value =
                'Rate limit reached while confirming your payment. Please wait a moment and click Retry confirmation.';
        } else {
            confirmError.value = extractApiError(
                error,
                'Your card payment went through, but we could not verify the order status yet. Please retry confirmation.',
            );
        }
    }
}

async function handleConfirmPayment() {
    if (paymentSubmitting.value || promotionsStore.confirmLoading) {
        return;
    }

    const orderToken = checkoutSession.value?.order?.public_token;
    if (!orderToken) {
        return;
    }

    if (paidOrderTokenAwaitingConfirm.value === orderToken) {
        await confirmOrderWithServer(orderToken);
        return;
    }

    if (!stripeInstance || !elementsInstance || !stripeReady.value) {
        paymentError.value = 'Payment form is still initializing. Please wait a moment.';
        return;
    }

    paymentSubmitting.value = true;
    paymentError.value = '';
    confirmError.value = '';

    try {
        const { error, paymentIntent } = await stripeInstance.confirmPayment({
            elements: elementsInstance,
            confirmParams: {
                return_url: `${window.location.origin}/author/promotions`,
            },
            redirect: 'if_required',
        });

        if (error) {
            paymentError.value =
                error.message || 'Your payment could not be completed. Please check your card details.';
            return;
        }

        if (paymentIntent && !['succeeded', 'processing'].includes(paymentIntent.status)) {
            paymentError.value = `Payment is currently "${paymentIntent.status}". Please try again.`;
            return;
        }

        paidOrderTokenAwaitingConfirm.value = orderToken;
        await confirmOrderWithServer(orderToken);
    } catch (error) {
        paymentError.value = extractApiError(
            error,
            'A network error interrupted payment confirmation. Please try again.',
        );
    } finally {
        paymentSubmitting.value = false;
    }
}

onMounted(() => {
    loadInitialData();
});

onBeforeUnmount(() => {
    teardownStripe();
});
</script>

<template>
    <section class="mx-auto max-w-6xl px-4 py-12 sm:px-6 lg:px-8">
        <!-- Header -->
        <div class="flex flex-col justify-between gap-6 border-b border-slate-200 pb-8 md:flex-row md:items-end">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                    Featured Placements
                </p>
                <h1 class="mt-1 font-serif text-3xl font-medium text-[#0F172A] sm:text-4xl">
                    Promote a book
                </h1>
                <p class="mt-2 max-w-2xl text-sm text-[#475569]">
                    Book a fixed-price featured placement for any published title. Server-verified pricing applies at checkout.
                </p>
            </div>

            <div class="flex items-center gap-2 text-xs font-medium text-[#64748B] tabular-nums">
                <span
                    class="rounded-full border px-2.5 py-1"
                    :class="step === 1 ? 'border-[#3B499B] bg-[#3B499B] text-white' : 'border-slate-200 bg-white text-[#475569]'"
                >
                    1. Plan & book
                </span>
                <span class="text-slate-300">/</span>
                <span
                    class="rounded-full border px-2.5 py-1"
                    :class="step === 2 ? 'border-[#3B499B] bg-[#3B499B] text-white' : 'border-slate-200 bg-white text-[#475569]'"
                >
                    2. Payment
                </span>
            </div>
        </div>

        <!-- Initial Loading State -->
        <div v-if="loadingInitial" class="mt-8 grid gap-8 lg:grid-cols-12 animate-pulse">
            <div class="space-y-4 lg:col-span-8">
                <div class="grid gap-4 sm:grid-cols-2">
                    <div v-for="n in 4" :key="n" class="h-36 rounded-lg border border-slate-200 bg-slate-50" />
                </div>
                <div class="h-44 rounded-lg border border-slate-200 bg-slate-50" />
            </div>
            <div class="h-72 rounded-lg border border-slate-200 bg-slate-50 lg:col-span-4" />
        </div>

        <!-- Initial Load Error -->
        <div
            v-else-if="initialLoadError"
            class="mt-8 flex flex-col items-start justify-between gap-4 rounded-lg border border-rose-200 bg-rose-50/70 p-6 sm:flex-row sm:items-center"
            role="alert"
        >
            <div class="flex items-start gap-3">
                <AlertCircle class="mt-0.5 h-5 w-5 shrink-0 text-rose-600" :stroke-width="1.5" />
                <p class="text-sm text-rose-800">{{ initialLoadError }}</p>
            </div>
            <button
                type="button"
                class="rounded-md border border-rose-200 bg-white px-4 py-2 text-sm font-medium text-[#0F172A] transition hover:bg-slate-50"
                @click="loadInitialData"
            >
                Retry
            </button>
        </div>

        <!-- STEP 1: Plan, Published Book & Start Date -->
        <div v-else-if="step === 1" class="mt-8 grid gap-8 lg:grid-cols-12">
            <div class="space-y-8 lg:col-span-8">
                <div
                    v-if="generalError"
                    class="flex items-start gap-2.5 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700"
                    role="alert"
                >
                    <AlertCircle class="mt-0.5 h-4 w-4 shrink-0" :stroke-width="1.5" />
                    <span>{{ generalError }}</span>
                </div>

                <!-- 1. Select Promotion Plan -->
                <div>
                    <div class="flex items-baseline justify-between">
                        <h2 class="font-serif text-xl font-medium text-[#0F172A]">
                            Choose a promotion plan
                        </h2>
                        <span class="text-xs text-[#64748B] tabular-nums">
                            {{ promotionsStore.plans.length }} fixed packages
                        </span>
                    </div>

                    <p
                        v-if="getError('plan_id')"
                        class="mt-2 text-xs font-medium text-rose-600"
                        role="alert"
                    >
                        {{ getError('plan_id') }}
                    </p>

                    <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <button
                            v-for="plan in promotionsStore.plans"
                            :key="plan.id"
                            type="button"
                            class="flex flex-col rounded-lg border p-5 text-left transition"
                            :class="
                                Number(selectedPlanId) === plan.id
                                    ? 'border-[#3B499B] bg-[#F8FAFC] ring-1 ring-[#3B499B]'
                                    : 'border-slate-200 bg-white hover:border-slate-300'
                            "
                            @click="selectedPlanId = plan.id; clearError('plan_id')"
                        >
                            <div class="flex w-full items-start justify-between gap-3">
                                <div>
                                    <span class="inline-flex items-center rounded-full border border-slate-200 bg-white px-2.5 py-0.5 text-xs font-medium text-[#475569] tabular-nums">
                                        {{ plan.duration_days }} {{ plan.duration_days === 1 ? 'day' : 'days' }}
                                    </span>
                                    <h3 class="mt-2.5 font-serif text-lg font-medium text-[#0F172A]">
                                        {{ plan.name }}
                                    </h3>
                                </div>

                                <div class="flex items-center gap-2">
                                    <span class="text-lg font-semibold text-[#0F172A] tabular-nums">
                                        {{ formatCurrency(plan.price) }}
                                    </span>
                                    <span
                                        class="flex h-5 w-5 items-center justify-center rounded-full border transition"
                                        :class="
                                            Number(selectedPlanId) === plan.id
                                                ? 'border-[#3B499B] bg-[#3B499B] text-white'
                                                : 'border-slate-300 bg-white'
                                        "
                                    >
                                        <Check v-if="Number(selectedPlanId) === plan.id" class="h-3 w-3" :stroke-width="2" />
                                    </span>
                                </div>
                            </div>

                            <p class="mt-2 text-sm leading-relaxed text-[#475569]">
                                {{ plan.description }}
                            </p>
                        </button>
                    </div>
                </div>

                <!-- 2. Select Published Book & Start Date -->
                <div class="rounded-lg border border-slate-200 bg-white p-6 space-y-6">
                    <h2 class="font-serif text-xl font-medium text-[#0F172A]">
                        Select book & start date
                    </h2>

                    <!-- Preselected draft notice -->
                    <div
                        v-if="preselectedDraftTitle"
                        class="flex items-start gap-2.5 rounded-md border border-amber-200 bg-amber-50 px-3.5 py-3 text-xs text-amber-900"
                    >
                        <Info class="mt-0.5 h-4 w-4 shrink-0 text-amber-700" :stroke-width="1.5" />
                        <span>
                            "{{ preselectedDraftTitle }}" is currently saved as a draft. Only published books can be promoted.
                        </span>
                    </div>

                    <!-- No books at all -->
                    <div
                        v-if="allAuthorBooks.length === 0"
                        class="rounded-md border border-slate-200 bg-[#F8FAFC] p-5 text-center"
                    >
                        <BookOpen class="mx-auto h-7 w-7 text-slate-400" :stroke-width="1.5" />
                        <p class="mt-2 text-sm font-medium text-[#0F172A]">
                            You have not added any books yet
                        </p>
                        <p class="mt-1 text-xs text-[#475569]">
                            Add and publish a book before scheduling a featured promotion.
                        </p>
                        <RouterLink
                            :to="{ name: 'author.books.create' }"
                            class="mt-4 inline-flex items-center rounded-md bg-[#3B499B] px-4 py-2 text-xs font-medium text-white transition hover:bg-[#2E3A7E]"
                        >
                            Add your first book
                        </RouterLink>
                    </div>

                    <!-- Only draft books exist -->
                    <div
                        v-else-if="publishedBooks.length === 0"
                        class="rounded-md border border-amber-200 bg-amber-50/80 p-5"
                    >
                        <div class="flex items-start gap-3">
                            <Info class="mt-0.5 h-5 w-5 shrink-0 text-amber-700" :stroke-width="1.5" />
                            <div>
                                <p class="text-sm font-medium text-amber-950">
                                    Only published books are eligible for promotion
                                </p>
                                <p class="mt-1 text-xs leading-relaxed text-amber-900">
                                    You currently have {{ draftBooks.length }} draft
                                    {{ draftBooks.length === 1 ? 'book' : 'books' }}. Draft titles stay private to your author desk and do not appear in the public catalog. Switch a book's status to Published to promote it.
                                </p>
                                <div class="mt-3 flex flex-wrap gap-2">
                                    <RouterLink
                                        :to="{ name: 'author.books' }"
                                        class="inline-flex items-center rounded-md border border-amber-300 bg-white px-3 py-1.5 text-xs font-medium text-[#0F172A] transition hover:bg-amber-100/50"
                                    >
                                        Manage my books
                                    </RouterLink>
                                    <RouterLink
                                        v-if="draftBooks.length === 1 && authorBookEditRoute(draftBooks[0])"
                                        :to="authorBookEditRoute(draftBooks[0])"
                                        class="inline-flex items-center rounded-md bg-[#3B499B] px-3 py-1.5 text-xs font-medium text-white transition hover:bg-[#2E3A7E]"
                                    >
                                        Publish "{{ draftBooks[0].title }}"
                                    </RouterLink>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Published book selector + Start date -->
                    <div v-else class="grid gap-5 sm:grid-cols-2">
                        <FormField
                            id="promote-book"
                            label="Published book"
                            :error="getError('book_token')"
                            required
                        >
                            <template #default="{ fieldId, hasError }">
                                <select
                                    :id="fieldId"
                                    v-model="selectedBookToken"
                                    class="w-full rounded-md border bg-white px-3.5 py-2 text-sm text-[#0F172A] focus:outline-none"
                                    :class="
                                        hasError
                                            ? 'border-rose-400 focus:border-rose-500'
                                            : 'border-slate-200 focus:border-[#3B499B]'
                                    "
                                    @change="clearError('book_token')"
                                >
                                    <option
                                        v-for="book in publishedBooks"
                                        :key="book.public_token ?? book.id"
                                        :value="book.public_token"
                                    >
                                        {{ book.title }} ({{ formatCurrency(book.price) }})
                                    </option>
                                </select>
                            </template>
                        </FormField>

                        <FormField
                            id="promote-date"
                            label="Promotion start date"
                            :error="getError('promotion_date')"
                            hint="Must be today or a future date."
                            required
                        >
                            <template #default="{ fieldId, hasError }">
                                <div class="relative">
                                    <input
                                        :id="fieldId"
                                        v-model="promotionDate"
                                        type="date"
                                        :min="todayString"
                                        class="w-full rounded-md border bg-white px-3.5 py-2 text-sm text-[#0F172A] tabular-nums focus:outline-none"
                                        :class="
                                            hasError
                                                ? 'border-rose-400 focus:border-rose-500'
                                                : 'border-slate-200 focus:border-[#3B499B]'
                                        "
                                        @input="clearError('promotion_date')"
                                    />
                                </div>
                            </template>
                        </FormField>
                    </div>

                    <p
                        v-if="publishedBooks.length > 0 && draftBooks.length > 0"
                        class="flex items-center gap-2 text-xs text-[#64748B]"
                    >
                        <Info class="h-3.5 w-3.5 shrink-0" :stroke-width="1.5" />
                        <span>
                            {{ draftBooks.length }} draft {{ draftBooks.length === 1 ? 'book is' : 'books are' }} not listed because only published titles can be promoted.
                        </span>
                    </p>
                </div>
            </div>

            <!-- Step 1 Ledger Summary Sidebar -->
            <aside class="lg:col-span-4">
                <div class="sticky top-24 rounded-lg border border-slate-200 bg-[#F8FAFC] p-6">
                    <p class="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                        Promotion Summary
                    </p>
                    <h2 class="mt-1 font-serif text-xl font-medium text-[#0F172A]">
                        Order ledger
                    </h2>

                    <dl class="mt-5 space-y-3 border-t border-slate-200 pt-4 text-sm">
                        <div class="flex items-start justify-between gap-4">
                            <dt class="text-[#64748B]">Book</dt>
                            <dd class="text-right font-medium text-[#0F172A]">
                                {{ selectedBook?.title || 'None selected' }}
                            </dd>
                        </div>
                        <div class="flex items-start justify-between gap-4">
                            <dt class="text-[#64748B]">Plan</dt>
                            <dd class="text-right font-medium text-[#0F172A]">
                                {{ selectedPlan?.name || 'None selected' }}
                            </dd>
                        </div>
                        <div class="flex items-start justify-between gap-4">
                            <dt class="text-[#64748B]">Duration</dt>
                            <dd class="text-right text-[#0F172A] tabular-nums">
                                <template v-if="selectedPlan">
                                    {{ selectedPlan.duration_days }} {{ selectedPlan.duration_days === 1 ? 'day' : 'days' }}
                                </template>
                                <template v-else>—</template>
                            </dd>
                        </div>
                        <div class="flex items-start justify-between gap-4">
                            <dt class="text-[#64748B]">Start date</dt>
                            <dd class="text-right text-[#0F172A] tabular-nums">
                                {{ promotionDate ? formatDisplayDate(promotionDate) : '—' }}
                            </dd>
                        </div>
                        <div class="flex items-start justify-between gap-4">
                            <dt class="text-[#64748B]">End date</dt>
                            <dd class="text-right text-[#0F172A] tabular-nums">
                                {{ previewEndDate ? formatDisplayDate(previewEndDate) : '—' }}
                            </dd>
                        </div>
                    </dl>

                    <div class="mt-5 flex items-baseline justify-between border-t border-slate-200 pt-4">
                        <span class="text-sm font-medium text-[#0F172A]">Total due</span>
                        <span class="font-serif text-2xl font-medium text-[#0F172A] tabular-nums">
                            {{ selectedPlan ? formatCurrency(selectedPlan.price) : '$0.00' }}
                        </span>
                    </div>

                    <button
                        type="button"
                        :disabled="!canInitiateCheckout"
                        class="mt-6 inline-flex w-full items-center justify-center gap-2 rounded-md bg-[#3B499B] px-5 py-2.5 text-sm font-medium text-white transition hover:bg-[#2E3A7E] disabled:cursor-not-allowed disabled:opacity-55"
                        @click="handleProceedToCheckout"
                    >
                        <span>{{ promotionsStore.checkoutLoading ? 'Preparing checkout...' : 'Continue to payment' }}</span>
                        <ArrowRight class="h-4 w-4" :stroke-width="1.5" />
                    </button>

                    <p class="mt-3 flex items-center justify-center gap-1.5 text-xs text-[#64748B]">
                        <Lock class="h-3.5 w-3.5" :stroke-width="1.5" />
                        <span>Final price verified server-side via Stripe</span>
                    </p>
                </div>
            </aside>
        </div>

        <!-- STEP 2: Checkout Summary + Stripe PaymentElement -->
        <div v-else class="mt-8 grid gap-8 lg:grid-cols-12">
            <!-- Left: Checkout Summary Ledger -->
            <div class="lg:col-span-5">
                <div class="rounded-lg border border-slate-200 bg-[#F8FAFC] p-6">
                    <div class="flex items-center justify-between gap-4">
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                                Checkout Summary
                            </p>
                            <h2 class="mt-1 font-serif text-xl font-medium text-[#0F172A]">
                                Order #{{ checkoutSession?.order?.id }}
                            </h2>
                        </div>
                        <StatusBadge
                            v-if="checkoutSession?.order?.status"
                            :status="checkoutSession.order.status"
                        />
                    </div>

                    <div class="mt-5 flex items-center gap-3.5 rounded-md border border-slate-200 bg-white p-3.5">
                        <div class="h-16 w-11 shrink-0 overflow-hidden rounded border border-slate-200 bg-[#F8FAFC]">
                            <img
                                v-if="resolveBookCoverUrl(checkoutSession?.order?.book)"
                                :src="resolveBookCoverUrl(checkoutSession?.order?.book)"
                                :alt="`Cover for ${checkoutSession.order.book.title}`"
                                class="h-full w-full object-cover"
                            />
                            <div v-else class="flex h-full w-full items-center justify-center text-slate-400">
                                <BookOpen class="h-4 w-4" :stroke-width="1.5" />
                            </div>
                        </div>
                        <div class="min-w-0">
                            <p class="truncate font-serif text-base font-medium text-[#0F172A]">
                                {{ checkoutSession?.order?.book?.title || selectedBook?.title }}
                            </p>
                            <p class="mt-0.5 text-xs text-[#475569]">
                                {{ checkoutSession?.order?.plan?.name || selectedPlan?.name }}
                            </p>
                        </div>
                    </div>

                    <dl class="mt-5 space-y-3 border-t border-slate-200 pt-4 text-sm">
                        <div class="flex items-center justify-between gap-4">
                            <dt class="flex items-center gap-1.5 text-[#64748B]">
                                <Calendar class="h-3.5 w-3.5" :stroke-width="1.5" />
                                <span>Start date</span>
                            </dt>
                            <dd class="font-medium text-[#0F172A] tabular-nums">
                                {{ formatDisplayDate(checkoutSession?.order?.promotion_date) }}
                            </dd>
                        </div>
                        <div class="flex items-center justify-between gap-4">
                            <dt class="text-[#64748B]">End date</dt>
                            <dd class="font-medium text-[#0F172A] tabular-nums">
                                {{ formatDisplayDate(checkoutSession?.order?.promotion_ends_at) }}
                            </dd>
                        </div>
                        <div class="flex items-center justify-between gap-4">
                            <dt class="text-[#64748B]">Duration</dt>
                            <dd class="text-[#0F172A] tabular-nums">
                                {{ checkoutSession?.order?.plan?.duration_days ?? selectedPlan?.duration_days }}
                                {{ (checkoutSession?.order?.plan?.duration_days ?? selectedPlan?.duration_days) === 1 ? 'day' : 'days' }}
                            </dd>
                        </div>
                    </dl>

                    <div class="mt-5 flex items-baseline justify-between border-t border-slate-200 pt-4">
                        <span class="text-sm font-medium text-[#0F172A]">Amount due</span>
                        <span class="font-serif text-2xl font-medium text-[#0F172A] tabular-nums">
                            {{ formatCurrency(checkoutSession?.order?.amount) }}
                        </span>
                    </div>

                    <button
                        v-if="!paidOrderTokenAwaitingConfirm"
                        type="button"
                        :disabled="paymentSubmitting || promotionsStore.confirmLoading"
                        class="mt-6 inline-flex items-center gap-1.5 text-xs font-medium text-[#3B499B] transition hover:text-[#2E3A7E] disabled:opacity-50"
                        @click="goBackToSelection"
                    >
                        <ArrowLeft class="h-3.5 w-3.5" :stroke-width="1.5" />
                        <span>Change plan, book, or date</span>
                    </button>
                </div>
            </div>

            <!-- Right: Stripe PaymentElement -->
            <div class="lg:col-span-7">
                <div class="rounded-lg border border-slate-200 bg-white p-6">
                    <div class="flex items-center justify-between border-b border-slate-100 pb-4">
                        <div class="flex items-center gap-2">
                            <CreditCard class="h-5 w-5 text-[#3B499B]" :stroke-width="1.5" />
                            <h2 class="font-serif text-xl font-medium text-[#0F172A]">
                                Payment details
                            </h2>
                        </div>
                        <span class="inline-flex items-center gap-1 text-xs text-[#64748B]">
                            <Lock class="h-3.5 w-3.5" :stroke-width="1.5" />
                            <span>Secured by Stripe</span>
                        </span>
                    </div>

                    <!-- Stripe Load / Config Error -->
                    <div
                        v-if="stripeLoadError"
                        class="mt-5 rounded-md border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800"
                        role="alert"
                    >
                        <div class="flex items-start gap-2.5">
                            <AlertCircle class="mt-0.5 h-4 w-4 shrink-0 text-rose-600" :stroke-width="1.5" />
                            <div>
                                <p class="font-medium">{{ stripeLoadError }}</p>
                                <button
                                    type="button"
                                    class="mt-3 inline-flex items-center gap-1.5 rounded-md border border-rose-200 bg-white px-3 py-1.5 text-xs font-medium text-[#0F172A] transition hover:bg-slate-50"
                                    @click="mountStripeElements"
                                >
                                    <RefreshCw class="h-3.5 w-3.5" :stroke-width="1.5" />
                                    <span>Retry loading payment form</span>
                                </button>
                            </div>
                        </div>
                    </div>

                    <form v-else class="mt-5 space-y-5" @submit.prevent="handleConfirmPayment">
                        <!-- Payment card / Stripe error -->
                        <div
                            v-if="paymentError"
                            class="flex items-start gap-2.5 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700"
                            role="alert"
                        >
                            <AlertCircle class="mt-0.5 h-4 w-4 shrink-0" :stroke-width="1.5" />
                            <span>{{ paymentError }}</span>
                        </div>

                        <!-- Server confirm error (retry without re-charging card) -->
                        <div
                            v-if="confirmError"
                            class="flex items-start gap-2.5 rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900"
                            role="alert"
                        >
                            <AlertCircle class="mt-0.5 h-4 w-4 shrink-0 text-amber-700" :stroke-width="1.5" />
                            <span>{{ confirmError }}</span>
                        </div>

                        <!-- Loading indicator while Stripe PaymentElement mounts -->
                        <div
                            v-if="stripeMounting && !stripeReady"
                            class="space-y-3 rounded-md border border-slate-200 bg-[#F8FAFC] p-4 animate-pulse"
                        >
                            <div class="h-4 w-1/3 rounded bg-slate-200" />
                            <div class="h-10 w-full rounded bg-slate-200" />
                            <div class="grid grid-cols-2 gap-3">
                                <div class="h-10 rounded bg-slate-200" />
                                <div class="h-10 rounded bg-slate-200" />
                            </div>
                        </div>

                        <!-- Stripe PaymentElement Mount Container -->
                        <div
                            v-show="!paidOrderTokenAwaitingConfirm"
                            ref="paymentMountRef"
                            class="min-h-[48px]"
                        />

                        <div class="border-t border-slate-100 pt-4">
                            <button
                                type="submit"
                                :disabled="(!stripeReady && !paidOrderTokenAwaitingConfirm) || paymentSubmitting || promotionsStore.confirmLoading"
                                class="inline-flex w-full items-center justify-center gap-2 rounded-md bg-[#3B499B] px-5 py-2.5 text-sm font-medium text-white transition hover:bg-[#2E3A7E] disabled:cursor-not-allowed disabled:opacity-60"
                            >
                                <Lock class="h-4 w-4" :stroke-width="1.5" />
                                <span class="tabular-nums">
                                    <template v-if="promotionsStore.confirmLoading">
                                        Confirming order...
                                    </template>
                                    <template v-else-if="paymentSubmitting">
                                        Processing payment...
                                    </template>
                                    <template v-else-if="paidOrderTokenAwaitingConfirm">
                                        Retry order confirmation
                                    </template>
                                    <template v-else>
                                        Pay {{ formatCurrency(checkoutSession?.order?.amount) }}
                                    </template>
                                </span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </section>
</template>
