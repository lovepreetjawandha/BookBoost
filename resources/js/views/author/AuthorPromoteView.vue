<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { loadStripe } from '@stripe/stripe-js';
import { VueDatePicker } from '@vuepic/vue-datepicker';
import '@vuepic/vue-datepicker/dist/main.css';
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
import { useThemeStore } from '../../stores/theme';
import { useToastStore } from '../../stores/toast';
import { authorBookEditRoute } from '../../utils/bookRoutes';
import { resolveBookCoverUrl } from '../../utils/coverUrl';
import {
    addDaysToDateString,
    formatCurrency,
    formatDisplayDate,
    getLocalTodayDateString,
} from '../../utils/formatters';
import {
    findNextEligibleDate,
    formatAllowedWeekdayNames,
    isDateInBlockedWindows,
    isValidPromotionDate,
    isoWeekdaysToDisabledPickerDays,
    parseLocalDateOnly,
} from '../../utils/promotionScheduling';

const route = useRoute();
const router = useRouter();
const booksStore = useBooksStore();
const promotionsStore = usePromotionsStore();
const themeStore = useThemeStore();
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
const promotionDate = ref('');
const preselectedDraftTitle = ref('');

const eligibilityError = ref('');
const planSwitchNotice = ref('');
const dateSwitchNotice = ref('');
let eligibilityRequestCounter = 0;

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

const selectedBook = computed(
    () => publishedBooks.value.find((book) => book.public_token === selectedBookToken.value) ?? null,
);

const currentEligibility = computed(() => {
    const data = promotionsStore.eligibility;
    if (!data || !selectedBookToken.value) {
        return null;
    }

    if (data.book?.public_token && data.book.public_token !== selectedBookToken.value) {
        return null;
    }

    return data;
});

const displayPlans = computed(() => {
    if (Array.isArray(currentEligibility.value?.plans) && currentEligibility.value.plans.length > 0) {
        return currentEligibility.value.plans;
    }

    return promotionsStore.plans;
});

const selectedPlan = computed(
    () => displayPlans.value.find((plan) => plan.id === Number(selectedPlanId.value)) ?? null,
);

const serverToday = computed(
    () => currentEligibility.value?.server_today || getLocalTodayDateString(),
);

const blockedWindows = computed(() => currentEligibility.value?.blocked_windows ?? []);

const bookPromotionBlock = computed(() => currentEligibility.value?.book_promotion_block ?? null);

const minPickerDate = computed(() => parseLocalDateOnly(serverToday.value) ?? new Date());

const pickerStartDate = computed(
    () => parseLocalDateOnly(promotionDate.value) ?? minPickerDate.value,
);

const disabledPickerWeekdays = computed(() =>
    isoWeekdaysToDisabledPickerDays(selectedPlan.value?.allowed_weekdays ?? null),
);

function isPickerDateDisabled(date) {
    return isDateInBlockedWindows(date, blockedWindows.value);
}

const previewEndDate = computed(() => {
    if (!selectedPlan.value || !promotionDate.value) {
        return '';
    }

    return addDaysToDateString(promotionDate.value, selectedPlan.value.duration_days);
});

const canInitiateCheckout = computed(() =>
    Boolean(
        selectedBook.value &&
        !bookPromotionBlock.value?.blocked &&
        selectedPlan.value &&
        selectedPlan.value.eligible !== false &&
        promotionDate.value &&
        !promotionsStore.eligibilityLoading &&
        !eligibilityError.value &&
        !promotionsStore.checkoutLoading,
    ),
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

function applyInitialBookSelection() {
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
        const firstUnblocked = publishedBooks.value.find(
            (book) => !book.promotion_cooldown?.blocked && !book.is_featured && !book.upcoming_promotion_plan,
        );
        selectedBookToken.value = (firstUnblocked ?? publishedBooks.value[0]).public_token ?? '';
    }
}

function syncDateForCurrentSelection({ showSwitchNotice = false } = {}) {
    dateSwitchNotice.value = '';

    if (!selectedBook.value || !selectedPlan.value || selectedPlan.value.eligible === false) {
        promotionDate.value = '';
        return;
    }

    const rules = {
        serverToday: serverToday.value,
        allowedWeekdays: selectedPlan.value.allowed_weekdays ?? null,
        blockedWindows: blockedWindows.value,
    };

    if (promotionDate.value && isValidPromotionDate(promotionDate.value, rules).valid) {
        return;
    }

    const previousDate = promotionDate.value;
    const nextEligible = findNextEligibleDate(serverToday.value, rules);
    promotionDate.value = nextEligible;

    if (showSwitchNotice && previousDate) {
        dateSwitchNotice.value = nextEligible
            ? `Start date updated to the next eligible date (${formatDisplayDate(nextEligible)}) for this package and book.`
            : 'No eligible start dates are available within the next 12 months for this selection.';
    }
}

function reconcilePlanAndDateAfterEligibility(data, { isInitial = false } = {}) {
    if (data?.book_promotion_block?.blocked) {
        selectedPlanId.value = null;
        promotionDate.value = '';
        planSwitchNotice.value = '';
        dateSwitchNotice.value = '';
        return;
    }

    const plans = Array.isArray(data?.plans) ? data.plans : [];
    const previousPlanId = selectedPlanId.value !== null ? Number(selectedPlanId.value) : null;
    const previousPlan = plans.find((plan) => plan.id === previousPlanId) ?? null;

    if (isInitial && previousPlanId === null) {
        const firstEligible = plans.find((plan) => plan.eligible !== false);
        selectedPlanId.value = firstEligible ? firstEligible.id : null;
        planSwitchNotice.value = '';
    } else if (previousPlanId !== null) {
        if (!previousPlan || previousPlan.eligible === false) {
            const bookTitle = data?.book?.title || selectedBook.value?.title || 'this book';
            const reason = previousPlan?.ineligible_reason
                ? ` (${previousPlan.ineligible_reason})`
                : '';
            selectedPlanId.value = null;
            planSwitchNotice.value = previousPlan
                ? `"${previousPlan.name}" is not eligible for "${bookTitle}"${reason}. Please choose an eligible package.`
                : 'Your previously selected promotion package is unavailable for this book. Please choose an eligible package.';
        } else {
            planSwitchNotice.value = '';
        }
    }

    syncDateForCurrentSelection({ showSwitchNotice: !isInitial });
}

async function fetchBookEligibility(bookToken, { isInitial = false } = {}) {
    if (!bookToken) {
        promotionsStore.eligibility = null;
        eligibilityError.value = '';
        selectedPlanId.value = null;
        promotionDate.value = '';
        planSwitchNotice.value = '';
        dateSwitchNotice.value = '';
        return;
    }

    const requestId = ++eligibilityRequestCounter;
    eligibilityError.value = '';
    promotionsStore.eligibility = null;

    try {
        const data = await promotionsStore.fetchEligibility(bookToken);
        if (requestId !== eligibilityRequestCounter || bookToken !== selectedBookToken.value) {
            return;
        }

        reconcilePlanAndDateAfterEligibility(data, { isInitial });
    } catch (error) {
        if (requestId !== eligibilityRequestCounter || bookToken !== selectedBookToken.value) {
            return;
        }

        promotionsStore.eligibility = null;
        selectedPlanId.value = null;
        promotionDate.value = '';
        planSwitchNotice.value = '';
        dateSwitchNotice.value = '';

        if (error?.response?.status === 429) {
            eligibilityError.value =
                'Rate limit reached while checking promotion eligibility. Please wait a moment and retry.';
        } else {
            eligibilityError.value = extractApiError(
                error,
                'Unable to verify package eligibility and blocked dates for this book.',
            );
        }
    }
}

async function loadInitialData() {
    loadingInitial.value = true;
    initialLoadError.value = '';
    eligibilityError.value = '';
    planSwitchNotice.value = '';
    dateSwitchNotice.value = '';

    try {
        await Promise.all([
            promotionsStore.fetchPlans(),
            fetchAllAuthorBooks(),
        ]);
        applyInitialBookSelection();

        if (selectedBookToken.value) {
            await fetchBookEligibility(selectedBookToken.value, { isInitial: true });
        }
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

function handleBookChange() {
    clearError('book_token');
    clearError('plan_id');
    clearError('promotion_date');
    planSwitchNotice.value = '';
    dateSwitchNotice.value = '';
    promotionsStore.eligibility = null;
    fetchBookEligibility(selectedBookToken.value, { isInitial: false });
}

function handleSelectPlan(plan) {
    if (
        Boolean(eligibilityError.value) ||
        Boolean(bookPromotionBlock.value?.blocked) ||
        !plan.eligible ||
        promotionsStore.eligibilityLoading
    ) {
        return;
    }

    selectedPlanId.value = plan.id;
    clearError('plan_id');
    clearError('promotion_date');
    planSwitchNotice.value = '';
    syncDateForCurrentSelection({ showSwitchNotice: true });
}

function handleDatePicked() {
    clearError('promotion_date');
    dateSwitchNotice.value = '';
}

function validateStepOne() {
    let valid = true;

    if (!selectedBook.value) {
        setFieldError('book_token', 'Please select a published book to promote.');
        valid = false;
    } else if (bookPromotionBlock.value?.blocked) {
        setFieldError('book_token', bookPromotionBlock.value.reason);
        valid = false;
    }

    if (!selectedPlan.value || selectedPlan.value.eligible === false) {
        setFieldError(
            'plan_id',
            selectedPlan.value?.ineligible_reason || 'Please select an eligible promotion package.',
        );
        valid = false;
    }

    if (!promotionDate.value) {
        setFieldError('promotion_date', 'Please choose an eligible promotion start date.');
        valid = false;
    } else if (selectedPlan.value) {
        const dateCheck = isValidPromotionDate(promotionDate.value, {
            serverToday: serverToday.value,
            allowedWeekdays: selectedPlan.value.allowed_weekdays ?? null,
            blockedWindows: blockedWindows.value,
        });

        if (!dateCheck.valid) {
            setFieldError('promotion_date', dateCheck.reason);
            valid = false;
        }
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
        if (error?.response?.status === 422 && selectedBookToken.value) {
            try {
                await promotionsStore.fetchEligibility(selectedBookToken.value);
            } catch {
                // Keep checkout 422 field errors visible if the background refresh fails.
            }
        }
    }
}

async function goBackToSelection() {
    if (
        paymentSubmitting.value ||
        promotionsStore.confirmLoading ||
        promotionsStore.cancelLoading
    ) {
        return;
    }

    const orderToken = checkoutSession.value?.order?.public_token;

    if (orderToken) {
        paymentError.value = '';

        try {
            await promotionsStore.cancelOrder(orderToken);
        } catch (error) {
            if (error?.response?.status === 409) {
                teardownStripe();
                checkoutSession.value = null;
                toastStore.success(
                    extractApiError(error, 'Payment already succeeded; your promotion is confirmed.'),
                    'Promotion confirmed',
                );
                await router.push({ name: 'author.promotions' });
                return;
            }

            paymentError.value = extractApiError(
                error,
                'Unable to cancel the pending checkout order. Please try again.',
            );
            return;
        }
    }

    teardownStripe();
    checkoutSession.value = null;
    step.value = 1;

    if (selectedBookToken.value) {
        await fetchBookEligibility(selectedBookToken.value, { isInitial: false });
    }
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
                    Select a published title to verify package eligibility and available dates. Server-verified pricing applies at checkout.
                </p>
            </div>

            <div class="flex items-center gap-2 text-xs font-medium text-[#64748B] tabular-nums">
                <span
                    class="rounded-full border px-2.5 py-1"
                    :class="step === 1 ? 'border-[#3B499B] bg-[#3B499B] text-white' : 'border-slate-200 bg-white text-[#475569]'"
                >
                    1. Book, plan & date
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
                <div class="h-40 rounded-lg border border-slate-200 bg-slate-50" />
                <div class="grid gap-4 sm:grid-cols-2">
                    <div v-for="n in 4" :key="n" class="h-40 rounded-lg border border-slate-200 bg-slate-50" />
                </div>
                <div class="h-36 rounded-lg border border-slate-200 bg-slate-50" />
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

        <!-- STEP 1: Book-First Flow (1. Book -> 2. Promotion Package -> 3. Promotion Date) -->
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

                <!-- 1. Select Published Book -->
                <div class="rounded-lg border border-slate-200 bg-white p-6 space-y-5">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h2 class="font-serif text-xl font-medium text-[#0F172A]">
                            1. Select published book
                        </h2>
                        <span
                            v-if="publishedBooks.length > 0"
                            class="text-xs text-[#64748B] tabular-nums"
                        >
                            {{ publishedBooks.length }} published {{ publishedBooks.length === 1 ? 'title' : 'titles' }}
                        </span>
                    </div>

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

                    <!-- Published book selector + Book metadata pill -->
                    <div v-else class="space-y-4">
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
                                    @change="handleBookChange"
                                >
                                    <option
                                        v-for="book in publishedBooks"
                                        :key="book.public_token ?? book.id"
                                        :value="book.public_token"
                                    >
                                        {{ book.title }}{{ book.genre?.name ? ` — ${book.genre.name}` : '' }} ({{ formatCurrency(book.price) }}){{
                                            book.promotion_cooldown?.blocked
                                                ? ` · ${book.is_featured ? 'Active' : book.upcoming_promotion_plan ? 'Scheduled' : 'Cooldown'} until ${formatDisplayDate(book.promotion_cooldown.next_eligible_date)}`
                                                : ''
                                        }}
                                    </option>
                                </select>
                            </template>
                        </FormField>

                        <div
                            v-if="selectedBook"
                            class="flex flex-wrap items-center justify-between gap-3 rounded-md border border-slate-200 bg-[#F8FAFC] px-4 py-3"
                        >
                            <div class="flex min-w-0 items-center gap-3">
                                <div class="h-12 w-8 shrink-0 overflow-hidden rounded border border-slate-200 bg-white">
                                    <img
                                        v-if="resolveBookCoverUrl(selectedBook)"
                                        :src="resolveBookCoverUrl(selectedBook)"
                                        :alt="`Cover for ${selectedBook.title}`"
                                        class="h-full w-full object-cover"
                                    />
                                    <div v-else class="flex h-full w-full items-center justify-center text-slate-400">
                                        <BookOpen class="h-3.5 w-3.5" :stroke-width="1.5" />
                                    </div>
                                </div>
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-medium text-[#0F172A]">
                                        {{ selectedBook.title }}
                                    </p>
                                    <div class="mt-1 flex flex-wrap items-center gap-2">
                                        <span class="inline-flex items-center rounded-full border border-slate-200 bg-white px-2.5 py-0.5 text-xs font-medium text-[#475569]">
                                            {{ selectedBook.genre?.name || 'No genre assigned' }}
                                        </span>
                                        <span class="text-xs font-medium text-[#0F172A] tabular-nums">
                                            {{ Number(selectedBook.price) === 0 ? 'Free ($0.00)' : formatCurrency(selectedBook.price) }}
                                        </span>
                                    </div>
                                </div>
                            </div>

                            <span
                                v-if="promotionsStore.eligibilityLoading"
                                class="text-xs font-medium text-[#3B499B]"
                            >
                                Checking eligibility...
                            </span>
                        </div>

                        <div
                            v-if="bookPromotionBlock?.blocked"
                            class="rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-950"
                            role="alert"
                        >
                            <div class="flex items-start gap-2.5">
                                <Lock class="mt-0.5 h-4 w-4 shrink-0 text-amber-700" :stroke-width="1.5" />
                                <div>
                                    <p class="font-semibold">
                                        Promotion unavailable during active/scheduled window & 30-day cooldown
                                    </p>
                                    <p class="mt-1 leading-relaxed text-amber-900">
                                        {{ bookPromotionBlock.reason }}
                                    </p>
                                </div>
                            </div>
                        </div>

                        <div
                            v-if="eligibilityError"
                            class="flex flex-col items-start justify-between gap-3 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-rose-800 sm:flex-row sm:items-center"
                            role="alert"
                        >
                            <div class="flex items-start gap-2">
                                <AlertCircle class="mt-0.5 h-4 w-4 shrink-0 text-rose-600" :stroke-width="1.5" />
                                <span>{{ eligibilityError }}</span>
                            </div>
                            <button
                                type="button"
                                class="shrink-0 rounded-md border border-rose-200 bg-white px-3 py-1 font-medium text-[#0F172A] transition hover:bg-slate-50"
                                @click="fetchBookEligibility(selectedBookToken)"
                            >
                                Retry
                            </button>
                        </div>

                        <p
                            v-if="draftBooks.length > 0"
                            class="flex items-center gap-2 text-xs text-[#64748B]"
                        >
                            <Info class="h-3.5 w-3.5 shrink-0" :stroke-width="1.5" />
                            <span>
                                {{ draftBooks.length }} draft {{ draftBooks.length === 1 ? 'book is' : 'books are' }} not listed because only published titles can be promoted.
                            </span>
                        </p>
                    </div>
                </div>

                <!-- 2. Choose Promotion Package -->
                <div v-if="publishedBooks.length > 0">
                    <div class="flex items-baseline justify-between gap-2">
                        <h2 class="font-serif text-xl font-medium text-[#0F172A]">
                            2. Choose promotion package
                        </h2>
                        <span class="text-xs text-[#64748B] tabular-nums">
                            {{ displayPlans.length }} fixed packages
                        </span>
                    </div>

                    <div
                        v-if="planSwitchNotice"
                        class="mt-3 flex items-start gap-2.5 rounded-md border border-amber-200 bg-amber-50 px-3.5 py-3 text-xs text-amber-900"
                        role="status"
                    >
                        <Info class="mt-0.5 h-4 w-4 shrink-0 text-amber-700" :stroke-width="1.5" />
                        <span>{{ planSwitchNotice }}</span>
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
                            v-for="plan in displayPlans"
                            :key="plan.id"
                            type="button"
                            :disabled="Boolean(eligibilityError) || Boolean(bookPromotionBlock?.blocked) || !plan.eligible || promotionsStore.eligibilityLoading"
                            class="flex flex-col rounded-lg border p-5 text-left transition"
                            :class="
                                Boolean(eligibilityError) || Boolean(bookPromotionBlock?.blocked) || !plan.eligible
                                    ? 'cursor-not-allowed border-slate-200 bg-slate-50/70 opacity-75'
                                    : Number(selectedPlanId) === plan.id
                                        ? 'border-[#3B499B] bg-[#F8FAFC] ring-1 ring-[#3B499B]'
                                        : 'border-slate-200 bg-white hover:border-slate-300'
                            "
                            @click="handleSelectPlan(plan)"
                        >
                            <div class="flex w-full items-start justify-between gap-3">
                                <div>
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span class="inline-flex items-center rounded-full border border-slate-200 bg-white px-2.5 py-0.5 text-xs font-medium text-[#475569] tabular-nums">
                                            {{ plan.duration_days }} {{ plan.duration_days === 1 ? 'day' : 'days' }}
                                        </span>
                                        <span
                                            v-if="plan.allowed_weekdays?.length"
                                            class="inline-flex items-center rounded-full border border-slate-200 bg-white px-2.5 py-0.5 text-xs font-medium text-[#475569]"
                                        >
                                            {{ formatAllowedWeekdayNames(plan.allowed_weekdays) }} only
                                        </span>
                                        <span
                                            v-if="plan.eligible === false"
                                            class="inline-flex items-center rounded-full border border-rose-200 bg-rose-50 px-2.5 py-0.5 text-xs font-medium text-rose-700"
                                        >
                                            Ineligible
                                        </span>
                                    </div>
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
                                            Boolean(eligibilityError) || Boolean(bookPromotionBlock?.blocked) || !plan.eligible
                                                ? 'border-slate-200 bg-slate-100'
                                                : Number(selectedPlanId) === plan.id
                                                    ? 'border-[#3B499B] bg-[#3B499B] text-white'
                                                    : 'border-slate-300 bg-white'
                                        "
                                    >
                                        <Check v-if="!eligibilityError && !bookPromotionBlock?.blocked && plan.eligible && Number(selectedPlanId) === plan.id" class="h-3 w-3" :stroke-width="2" />
                                    </span>
                                </div>
                            </div>

                            <p class="mt-2 text-sm leading-relaxed text-[#475569]">
                                {{ plan.description }}
                            </p>

                            <p
                                v-if="plan.eligible === false && plan.ineligible_reason"
                                class="mt-3 rounded-md border border-rose-200 bg-rose-50/70 px-3 py-2 text-xs font-medium text-rose-700"
                            >
                                {{ plan.ineligible_reason }}
                            </p>
                            <p
                                v-else-if="plan.requires_free_book || (!plan.all_genres && plan.allowed_genres?.length)"
                                class="mt-3 text-xs text-[#64748B]"
                            >
                                <template v-if="plan.requires_free_book">
                                    Requires $0.00 book price
                                </template>
                                <template v-if="plan.requires_free_book && !plan.all_genres && plan.allowed_genres?.length">
                                    ·
                                </template>
                                <template v-if="!plan.all_genres && plan.allowed_genres?.length">
                                    Genres: {{ plan.allowed_genres.map((genre) => genre.name).join(', ') }}
                                </template>
                            </p>
                        </button>
                    </div>
                </div>

                <!-- 3. Choose Promotion Date -->
                <div
                    v-if="publishedBooks.length > 0"
                    class="rounded-lg border border-slate-200 bg-white p-6 space-y-5"
                >
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <h2 class="font-serif text-xl font-medium text-[#0F172A]">
                            3. Choose promotion date
                        </h2>
                        <span
                            v-if="selectedPlan?.allowed_weekdays?.length"
                            class="text-xs font-medium text-[#3B499B]"
                        >
                            {{ formatAllowedWeekdayNames(selectedPlan.allowed_weekdays) }} starts only
                        </span>
                    </div>

                    <div
                        v-if="dateSwitchNotice"
                        class="flex items-start gap-2.5 rounded-md border border-slate-200 bg-[#F8FAFC] px-3.5 py-3 text-xs text-[#475569]"
                        role="status"
                    >
                        <Info class="mt-0.5 h-4 w-4 shrink-0 text-[#3B499B]" :stroke-width="1.5" />
                        <span>{{ dateSwitchNotice }}</span>
                    </div>

                    <div
                        v-if="blockedWindows.length > 0"
                        class="rounded-md border border-amber-200 bg-amber-50/70 px-4 py-3 text-xs text-amber-900"
                    >
                        <div class="flex items-start gap-2.5">
                            <Info class="mt-0.5 h-4 w-4 shrink-0 text-amber-700" :stroke-width="1.5" />
                            <div>
                                <p class="font-medium">
                                    30-day spacing applies to existing paid promotions for "{{ selectedBook?.title }}"
                                </p>
                                <ul class="mt-1 space-y-0.5 text-amber-800 tabular-nums">
                                    <li
                                        v-for="(windowItem, index) in blockedWindows"
                                        :key="`${windowItem.source_promotion_date}-${windowItem.start_date}-${index}`"
                                    >
                                        {{ windowItem.plan_name }} on {{ formatDisplayDate(windowItem.source_promotion_date) }}
                                        (blocked {{ formatDisplayDate(windowItem.start_date < serverToday ? serverToday : windowItem.start_date) }} – {{ formatDisplayDate(windowItem.end_date) }})
                                    </li>
                                </ul>
                            </div>
                        </div>
                    </div>

                    <FormField
                        id="promote-date"
                        label="Promotion start date"
                        :error="getError('promotion_date')"
                        :hint="
                            selectedPlan?.allowed_weekdays?.length
                                ? `Available on ${formatAllowedWeekdayNames(selectedPlan.allowed_weekdays)} only. Promotions must be at least 30 days apart.`
                                : 'Choose today or a future date at least 30 days apart from any existing promotion for this book.'
                        "
                        required
                    >
                        <template #default="{ fieldId, hasError }">
                            <div
                                class="bookboost-datepicker"
                                :class="{ 'bookboost-datepicker--error': hasError }"
                            >
                                <VueDatePicker
                                    v-model="promotionDate"
                                    :time-config="{ enableTimePicker: false }"
                                    model-type="yyyy-MM-dd"
                                    :formats="{ input: 'MMM d, yyyy' }"
                                    :auto-apply="true"
                                    :min-date="minPickerDate"
                                    :start-date="pickerStartDate"
                                    :dark="themeStore.isDark"
                                    :filters="{ weekDays: disabledPickerWeekdays }"
                                    :disabled-dates="isPickerDateDisabled"
                                    :disabled="Boolean(eligibilityError) || Boolean(bookPromotionBlock?.blocked) || !selectedBook || !selectedPlan || !selectedPlan.eligible || promotionsStore.eligibilityLoading"
                                    :input-attrs="{ id: fieldId, clearable: false }"
                                    placeholder="Select an eligible start date"
                                    @update:model-value="handleDatePicked"
                                />
                            </div>
                        </template>
                    </FormField>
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
                            <dt class="text-[#64748B]">Package</dt>
                            <dd class="text-right font-medium text-[#0F172A]">
                                {{ selectedPlan && selectedPlan.eligible !== false ? selectedPlan.name : 'None selected' }}
                            </dd>
                        </div>
                        <div class="flex items-start justify-between gap-4">
                            <dt class="text-[#64748B]">Duration</dt>
                            <dd class="text-right text-[#0F172A] tabular-nums">
                                <template v-if="selectedPlan && selectedPlan.eligible !== false">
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
                            {{ selectedPlan && selectedPlan.eligible !== false ? formatCurrency(selectedPlan.price) : '$0.00' }}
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
                        :disabled="paymentSubmitting || promotionsStore.confirmLoading || promotionsStore.cancelLoading"
                        class="mt-6 inline-flex items-center gap-1.5 text-xs font-medium text-[#3B499B] transition hover:text-[#2E3A7E] disabled:opacity-50"
                        @click="goBackToSelection"
                    >
                        <ArrowLeft class="h-3.5 w-3.5" :stroke-width="1.5" />
                        <span>{{ promotionsStore.cancelLoading ? 'Cancelling pending order...' : 'Change plan, book, or date' }}</span>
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

<style>
.bookboost-datepicker .dp--theme-light {
    --dp-font-family: var(--font-sans);
    --dp-border-radius: 6px;
    --dp-cell-border-radius: 6px;
    --dp-font-size: 0.875rem;
    --dp-preview-font-size: 0.75rem;
    --dp-input-padding: 8px 14px 8px 36px;
    --dp-input-icon-padding: 36px;
    --dp-primary-color: #3B499B;
    --dp-primary-disabled-color: #93A0D3;
    --dp-primary-text-color: #FFFFFF;
    --dp-text-color: #0F172A;
    --dp-border-color: #E2E8F0;
    --dp-menu-border-color: #E2E8F0;
    --dp-border-color-hover: #CBD5E1;
    --dp-border-color-focus: #3B499B;
    --dp-hover-color: #F1F5F9;
    --dp-hover-text-color: #0F172A;
    --dp-hover-icon-color: #0F172A;
    --dp-disabled-color: #F8FAFC;
    --dp-disabled-color-text: #CBD5E1;
    --dp-secondary-color: #94A3B8;
    --dp-icon-color: #64748B;
    --dp-danger-color: #FB7185;
}

.bookboost-datepicker .dp--theme-dark {
    --dp-font-family: var(--font-sans);
    --dp-border-radius: 6px;
    --dp-cell-border-radius: 6px;
    --dp-font-size: 0.875rem;
    --dp-preview-font-size: 0.75rem;
    --dp-input-padding: 8px 14px 8px 36px;
    --dp-input-icon-padding: 36px;
    --dp-background-color: #0F172A;
    --dp-text-color: #F1F5F9;
    --dp-primary-color: #6366F1;
    --dp-primary-disabled-color: #4338CA;
    --dp-primary-text-color: #FFFFFF;
    --dp-border-color: #334155;
    --dp-menu-border-color: #334155;
    --dp-border-color-hover: #475569;
    --dp-border-color-focus: #818CF8;
    --dp-hover-color: #1E293B;
    --dp-hover-text-color: #F8FAFC;
    --dp-hover-icon-color: #F8FAFC;
    --dp-disabled-color: #111827;
    --dp-disabled-color-text: #475569;
    --dp-secondary-color: #64748B;
    --dp-icon-color: #94A3B8;
    --dp-danger-color: #FB7185;
}

.bookboost-datepicker--error,
.bookboost-datepicker--error .dp--theme-light,
.bookboost-datepicker--error .dp--theme-dark {
    --dp-border-color: #FB7185;
    --dp-border-color-hover: #F43F5E;
    --dp-border-color-focus: #F43F5E;
}

.bookboost-datepicker .dp--menu {
    box-shadow: 0 10px 25px -5px rgb(15 23 42 / 0.14), 0 4px 10px -6px rgb(15 23 42 / 0.08);
}

.bookboost-datepicker .dp--theme-light .dp--cell-disabled {
    color: #CBD5E1;
    background-color: #F8FAFC;
}

.bookboost-datepicker .dp--theme-dark .dp--cell-disabled {
    color: #475569;
    background-color: rgba(15, 23, 42, 0.55);
}
</style>
