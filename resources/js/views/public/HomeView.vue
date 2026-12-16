<script setup>
import { computed, onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import {
    ArrowRight,
    BookOpen,
    BookmarkCheck,
    CheckCircle2,
    Compass,
    Layers,
    Mail,
} from 'lucide-vue-next';
import BookCard from '../../components/BookCard.vue';
import FormField from '../../components/FormField.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import api from '../../services/api';
import { isValidEmail, useValidation } from '../../composables/useValidation';
import { useAuthStore } from '../../stores/auth';
import { useBooksStore } from '../../stores/books';
import { useToastStore } from '../../stores/toast';
import { bookDetailRoute } from '../../utils/bookRoutes';
import { resolveBookCoverUrl } from '../../utils/coverUrl';

const authStore = useAuthStore();
const booksStore = useBooksStore();
const toastStore = useToastStore();

const {
    generalError,
    getError,
    setFieldError,
    clearError,
    clearErrors,
    setErrorsFromResponse,
} = useValidation();

const featuredError = ref('');
const newsletterEmail = ref('');
const newsletterSubmitting = ref(false);
const newsletterStatus = ref(null);

const featuredShowcase = computed(() => booksStore.featuredBooks.slice(0, 4));
const deskHighlight = computed(() => featuredShowcase.value[0] ?? null);
const deskList = computed(() => featuredShowcase.value.slice(0, 3));

const secondaryCta = computed(() => {
    if (authStore.isAuthor) {
        return { label: 'Open author dashboard', to: { name: 'author.dashboard' } };
    }

    if (authStore.isAdmin) {
        return { label: 'Open admin overview', to: { name: 'admin.dashboard' } };
    }

    return { label: 'Register as author', to: { name: 'register' } };
});

const HOW_IT_WORKS_STEPS = [
    {
        number: '01',
        title: 'Publish your title',
        description:
            'Create an author account, add your book synopsis, pricing, and cover art in minutes.',
        icon: BookOpen,
    },
    {
        number: '02',
        title: 'Choose a spotlight window',
        description:
            'Select an editorial promotion plan and schedule the dates your book leads the catalog.',
        icon: Layers,
    },
    {
        number: '03',
        title: 'Reach attentive readers',
        description:
            'Featured titles rise to the top of the public catalog and the homepage reading list.',
        icon: Compass,
    },
];

function formatPrice(value) {
    return `$${Number(value ?? 0).toFixed(2)}`;
}

async function loadFeaturedBooks() {
    featuredError.value = '';
    try {
        await booksStore.fetchFeaturedBooks();
    } catch {
        featuredError.value = 'Unable to load featured titles right now.';
    }
}

async function handleNewsletterSubmit() {
    clearErrors();
    newsletterStatus.value = null;

    const trimmedEmail = newsletterEmail.value.trim();
    if (!trimmedEmail) {
        setFieldError('email', 'Please enter your email address.');
        return;
    }

    if (!isValidEmail(trimmedEmail)) {
        setFieldError('email', 'Please enter a valid email address.');
        return;
    }

    newsletterSubmitting.value = true;

    try {
        const response = await api.post('/public/newsletter', {
            email: trimmedEmail,
        });
        const payload = response.data?.data;
        const alreadySubscribed = Boolean(payload?.already_subscribed);
        const message =
            payload?.message ||
            (alreadySubscribed
                ? 'You are already subscribed to our newsletter.'
                : 'Thank you for subscribing to the BookBoost newsletter.');

        newsletterStatus.value = {
            alreadySubscribed,
            message,
        };

        if (alreadySubscribed) {
            toastStore.info(message, 'Already subscribed');
        } else {
            toastStore.success(message, 'Subscribed');
            newsletterEmail.value = '';
        }
    } catch (error) {
        const { message } = setErrorsFromResponse(
            error,
            'Unable to complete your subscription right now.',
        );
        if (error?.response?.status !== 429 && !getError('email')) {
            toastStore.error(message);
        }
    } finally {
        newsletterSubmitting.value = false;
    }
}

onMounted(() => {
    loadFeaturedBooks();
});
</script>

<template>
    <div>
        <!-- Editorial Split Hero -->
        <section class="border-b border-slate-200 bg-white">
            <div class="mx-auto max-w-6xl px-4 py-14 sm:px-6 sm:py-20 lg:px-8">
                <div class="grid items-center gap-12 lg:grid-cols-12">
                    <div class="lg:col-span-7">
                        <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                            Editorial Book Showcase
                        </p>
                        <h1
                            class="mt-3 font-serif text-4xl font-medium tracking-tight text-[#0F172A] sm:text-5xl sm:leading-[1.12]"
                        >
                            Curated books, placed calmly in front of thoughtful readers.
                        </h1>
                        <p class="mt-5 max-w-xl text-base leading-relaxed text-[#475569] sm:text-lg">
                            BookBoost pairs independent authors with an uncluttered catalog. Browse newly published works or reserve a featured window to highlight your latest title.
                        </p>

                        <div class="mt-8 flex flex-wrap items-center gap-3">
                            <RouterLink
                                :to="{ name: 'books.index' }"
                                class="inline-flex items-center gap-2 rounded-md bg-[#3B499B] px-5 py-2.5 text-sm font-medium text-white transition hover:bg-[#2E3A7E]"
                            >
                                <span>Browse catalog</span>
                                <ArrowRight class="h-4 w-4" :stroke-width="1.5" />
                            </RouterLink>
                            <RouterLink
                                :to="secondaryCta.to"
                                class="inline-flex items-center rounded-md border border-slate-200 bg-white px-5 py-2.5 text-sm font-medium text-[#0F172A] transition hover:border-slate-300 hover:bg-[#F8FAFC]"
                            >
                                {{ secondaryCta.label }}
                            </RouterLink>
                        </div>

                        <dl class="mt-10 grid max-w-lg grid-cols-3 gap-6 border-t border-slate-200 pt-6">
                            <div>
                                <dt class="text-xs text-[#64748B]">Editorial focus</dt>
                                <dd class="mt-1 text-sm font-medium text-[#0F172A]">
                                    Verified authors
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs text-[#64748B]">Featured rotation</dt>
                                <dd class="mt-1 text-sm font-medium text-[#0F172A] tabular-nums">
                                    Up to 4 spotlights
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs text-[#64748B]">Reader access</dt>
                                <dd class="mt-1 text-sm font-medium text-[#0F172A]">
                                    Open catalog
                                </dd>
                            </div>
                        </dl>
                    </div>

                    <!-- Bookshop Desk Visual Showcase -->
                    <div class="lg:col-span-5">
                        <div class="rounded-lg border border-slate-200 bg-[#F8FAFC] p-6">
                            <div class="flex items-center justify-between border-b border-slate-200 pb-3">
                                <div class="flex items-center gap-2">
                                    <BookmarkCheck
                                        class="h-4 w-4 text-[#3B499B]"
                                        :stroke-width="1.5"
                                    />
                                    <span class="text-xs font-semibold uppercase tracking-wider text-[#475569]">
                                        On the reading desk
                                    </span>
                                </div>
                                <span
                                    v-if="deskHighlight?.is_featured"
                                    class="text-xs font-medium text-[#059669]"
                                >
                                    Featured selection
                                </span>
                            </div>

                            <!-- Loading Desk Skeleton -->
                            <div v-if="booksStore.featuredLoading" class="mt-4 space-y-3">
                                <div
                                    v-for="n in 3"
                                    :key="n"
                                    class="flex animate-pulse items-center gap-4 rounded-md border border-slate-200 bg-white p-3"
                                >
                                    <div class="h-16 w-12 shrink-0 rounded bg-slate-200" />
                                    <div class="flex-1 space-y-2">
                                        <div class="h-3.5 w-3/4 rounded bg-slate-200" />
                                        <div class="h-3 w-1/2 rounded bg-slate-100" />
                                    </div>
                                </div>
                            </div>

                            <!-- Live Desk List -->
                            <div v-else-if="deskList.length > 0" class="mt-4 space-y-3">
                                <component
                                    :is="bookDetailRoute(book) ? RouterLink : 'div'"
                                    v-for="book in deskList"
                                    :key="book.public_token ?? book.id"
                                    v-bind="bookDetailRoute(book) ? { to: bookDetailRoute(book) } : {}"
                                    class="group flex items-center gap-4 rounded-md border border-slate-200 bg-white p-3 transition hover:border-slate-300"
                                >
                                    <div
                                        class="aspect-[3/4] w-12 shrink-0 overflow-hidden rounded border border-slate-200 bg-[#F8FAFC]"
                                    >
                                        <img
                                            v-if="resolveBookCoverUrl(book)"
                                            :src="resolveBookCoverUrl(book)"
                                            :alt="`Cover for ${book.title}`"
                                            class="h-full w-full object-cover"
                                        />
                                        <div
                                            v-else
                                            class="flex h-full w-full items-center justify-center text-slate-400"
                                        >
                                            <BookOpen class="h-4 w-4" :stroke-width="1.5" />
                                        </div>
                                    </div>

                                    <div class="min-w-0 flex-1">
                                        <h2
                                            class="truncate font-serif text-base font-medium text-[#0F172A] transition group-hover:text-[#3B499B]"
                                        >
                                            {{ book.title }}
                                        </h2>
                                        <p class="mt-0.5 truncate text-xs text-[#64748B]">
                                            {{ book.author?.name || 'Independent author' }}
                                        </p>
                                        <div class="mt-1.5 flex flex-wrap items-center gap-2">
                                            <span
                                                v-if="book.genre?.name"
                                                class="inline-flex items-center rounded-full border border-slate-200 bg-[#F8FAFC] px-2 py-0.5 text-xs font-medium text-[#475569]"
                                            >
                                                {{ book.genre.name }}
                                            </span>
                                            <StatusBadge
                                                v-if="book.is_featured"
                                                status="featured"
                                                label="Featured"
                                            />
                                            <span
                                                class="ml-auto text-xs font-semibold text-[#0F172A] tabular-nums"
                                            >
                                                {{ formatPrice(book.price) }}
                                            </span>
                                        </div>
                                    </div>
                                </component>
                            </div>

                            <!-- Empty Desk Fallback -->
                            <div
                                v-else
                                class="mt-4 rounded-md border border-dashed border-slate-300 bg-white px-5 py-8 text-center"
                            >
                                <BookOpen
                                    class="mx-auto h-7 w-7 text-slate-400"
                                    :stroke-width="1.5"
                                />
                                <p class="mt-3 font-serif text-base font-medium text-[#0F172A]">
                                    Fresh titles arrive weekly
                                </p>
                                <p class="mt-1 text-xs leading-relaxed text-[#64748B]">
                                    Authors can list published books and schedule featured placements from their studio.
                                </p>
                            </div>

                            <div class="mt-4 flex items-center justify-between border-t border-slate-200 pt-3">
                                <span class="text-xs text-[#64748B]">
                                    Updated directly from the catalog
                                </span>
                                <RouterLink
                                    :to="{ name: 'books.index' }"
                                    class="inline-flex items-center gap-1 text-xs font-medium text-[#3B499B] transition hover:text-[#2E3A7E]"
                                >
                                    <span>View all</span>
                                    <ArrowRight class="h-3.5 w-3.5" :stroke-width="1.5" />
                                </RouterLink>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- Featured Books Section -->
        <section class="mx-auto max-w-6xl px-4 py-14 sm:px-6 lg:px-8">
            <div class="flex flex-col justify-between gap-4 border-b border-slate-200 pb-5 sm:flex-row sm:items-end">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                        Spotlight
                    </p>
                    <h2 class="mt-1 font-serif text-3xl font-medium text-[#0F172A]">
                        Featured books
                    </h2>
                    <p class="mt-1 text-sm text-[#475569]">
                        Titles currently promoted by their authors, ranked alongside recent catalog additions.
                    </p>
                </div>

                <RouterLink
                    :to="{ name: 'books.index' }"
                    class="inline-flex items-center gap-1.5 text-sm font-medium text-[#3B499B] transition hover:text-[#2E3A7E]"
                >
                    <span>Explore full catalog</span>
                    <ArrowRight class="h-4 w-4" :stroke-width="1.5" />
                </RouterLink>
            </div>

            <!-- Loading Skeleton Grid -->
            <div
                v-if="booksStore.featuredLoading"
                class="mt-8 grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-4"
            >
                <div
                    v-for="n in 4"
                    :key="n"
                    class="animate-pulse overflow-hidden rounded-lg border border-slate-200 bg-white"
                >
                    <div class="aspect-[3/4] border-b border-slate-200 bg-slate-100" />
                    <div class="space-y-2.5 p-4">
                        <div class="h-3 w-1/2 rounded bg-slate-100" />
                        <div class="h-5 w-4/5 rounded bg-slate-200" />
                        <div class="h-3 w-full rounded bg-slate-100" />
                    </div>
                </div>
            </div>

            <!-- Error State -->
            <div
                v-else-if="featuredError"
                class="mt-8 flex flex-col items-start justify-between gap-4 rounded-lg border border-slate-200 bg-[#F8FAFC] p-6 sm:flex-row sm:items-center"
            >
                <p class="text-sm text-[#475569]">{{ featuredError }}</p>
                <button
                    type="button"
                    class="rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#0F172A] transition hover:bg-slate-50"
                    @click="loadFeaturedBooks"
                >
                    Try again
                </button>
            </div>

            <!-- Empty State -->
            <div
                v-else-if="featuredShowcase.length === 0"
                class="mt-8 rounded-lg border border-slate-200 bg-[#F8FAFC] px-6 py-12 text-center"
            >
                <BookOpen class="mx-auto h-8 w-8 text-slate-400" :stroke-width="1.5" />
                <h3 class="mt-3 font-serif text-xl font-medium text-[#0F172A]">
                    No published books yet
                </h3>
                <p class="mx-auto mt-1.5 max-w-md text-sm text-[#475569]">
                    The showcase updates as soon as authors publish their titles. Register an author account to submit the first book.
                </p>
                <div class="mt-6 flex justify-center gap-3">
                    <RouterLink
                        :to="{ name: 'register' }"
                        class="rounded-md bg-[#3B499B] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E]"
                    >
                        Register as author
                    </RouterLink>
                </div>
            </div>

            <!-- Featured Book Grid -->
            <div
                v-else
                class="mt-8 grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-4"
            >
                <BookCard
                    v-for="book in featuredShowcase"
                    :key="book.public_token ?? book.id"
                    :book="book"
                />
            </div>
        </section>

        <!-- How BookBoost Works -->
        <section class="border-y border-slate-200 bg-[#F8FAFC]">
            <div class="mx-auto max-w-6xl px-4 py-14 sm:px-6 lg:px-8">
                <div class="max-w-2xl">
                    <p class="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                        For authors
                    </p>
                    <h2 class="mt-1 font-serif text-3xl font-medium text-[#0F172A]">
                        How BookBoost works
                    </h2>
                    <p class="mt-2 text-sm leading-relaxed text-[#475569]">
                        A straightforward path from manuscript catalog entry to scheduled homepage placement.
                    </p>
                </div>

                <div class="mt-8 grid gap-6 md:grid-cols-3">
                    <div
                        v-for="step in HOW_IT_WORKS_STEPS"
                        :key="step.number"
                        class="rounded-lg border border-slate-200 bg-white p-6"
                    >
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-semibold tracking-wider text-[#3B499B] tabular-nums">
                                {{ step.number }}
                            </span>
                            <component
                                :is="step.icon"
                                class="h-5 w-5 text-[#475569]"
                                :stroke-width="1.5"
                            />
                        </div>
                        <h3 class="mt-4 font-serif text-xl font-medium text-[#0F172A]">
                            {{ step.title }}
                        </h3>
                        <p class="mt-2 text-sm leading-relaxed text-[#475569]">
                            {{ step.description }}
                        </p>
                    </div>
                </div>
            </div>
        </section>

        <!-- Inline Newsletter Subscribe Form -->
        <section class="mx-auto max-w-6xl px-4 py-14 sm:px-6 lg:px-8">
            <div class="rounded-lg border border-slate-200 bg-white p-6 sm:p-10">
                <div class="grid items-center gap-8 lg:grid-cols-12">
                    <div class="lg:col-span-6">
                        <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                            Weekly Dispatch
                        </p>
                        <h2 class="mt-1 font-serif text-3xl font-medium text-[#0F172A]">
                            Stay close to new featured releases
                        </h2>
                        <p class="mt-2 text-sm leading-relaxed text-[#475569]">
                            Receive a quiet digest when newly featured books enter the BookBoost spotlight. No clutter, unsubscribe anytime.
                        </p>
                    </div>

                    <div class="lg:col-span-6">
                        <form novalidate @submit.prevent="handleNewsletterSubmit">
                            <FormField
                                id="home-newsletter-email"
                                label="Email address"
                                :error="getError('email')"
                                required
                            >
                                <template #default="{ fieldId, hasError }">
                                    <div class="flex flex-col gap-3 sm:flex-row sm:items-start">
                                        <div class="relative flex-1">
                                            <Mail
                                                class="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-[#64748B]"
                                                :stroke-width="1.5"
                                            />
                                            <input
                                                :id="fieldId"
                                                v-model="newsletterEmail"
                                                type="email"
                                                autocomplete="email"
                                                placeholder="reader@example.com"
                                                class="w-full rounded-md border bg-white py-2 pl-9 pr-3 text-sm text-[#0F172A] placeholder:text-[#64748B] focus:outline-none"
                                                :class="
                                                    hasError
                                                        ? 'border-rose-400 focus:border-rose-500'
                                                        : 'border-slate-200 focus:border-[#3B499B]'
                                                "
                                                @input="
                                                    clearError('email');
                                                    newsletterStatus = null;
                                                "
                                            />
                                        </div>

                                        <button
                                            type="submit"
                                            :disabled="newsletterSubmitting"
                                            class="inline-flex shrink-0 items-center justify-center rounded-md bg-[#3B499B] px-5 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E] disabled:cursor-not-allowed disabled:opacity-60"
                                        >
                                            {{ newsletterSubmitting ? 'Subscribing...' : 'Subscribe' }}
                                        </button>
                                    </div>
                                </template>
                            </FormField>

                            <p
                                v-if="generalError && !getError('email')"
                                class="mt-2 text-xs font-medium text-rose-600"
                                role="alert"
                            >
                                {{ generalError }}
                            </p>

                            <div
                                v-if="newsletterStatus"
                                class="mt-3 flex items-start gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-medium text-[#059669]"
                                role="status"
                            >
                                <CheckCircle2 class="mt-0.5 h-4 w-4 shrink-0" :stroke-width="1.5" />
                                <span>{{ newsletterStatus.message }}</span>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </section>
    </div>
</template>
