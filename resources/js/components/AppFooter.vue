<script setup>
import { ref } from 'vue';
import { RouterLink } from 'vue-router';
import { BookOpen, Mail } from 'lucide-vue-next';
import api from '../services/api';
import { useValidation } from '../composables/useValidation';
import { useToastStore } from '../stores/toast';

const toastStore = useToastStore();
const { getError, clearError, clearErrors, setErrorsFromResponse } = useValidation();

const email = ref('');
const submitting = ref(false);

async function handleSubscribe() {
    clearErrors();
    submitting.value = true;

    try {
        const response = await api.post('/public/newsletter', {
            email: email.value,
        });
        const payload = response.data?.data;
        toastStore.success(
            payload?.message || 'Thank you for subscribing to the BookBoost newsletter.',
            payload?.already_subscribed ? 'Already subscribed' : 'Subscribed',
        );

        if (!payload?.already_subscribed) {
            email.value = '';
        }
    } catch (error) {
        const { message } = setErrorsFromResponse(error, 'Unable to subscribe right now.');
        if (error?.response?.status !== 429 && !getError('email')) {
            toastStore.error(message);
        }
    } finally {
        submitting.value = false;
    }
}
</script>

<template>
    <footer class="border-t border-slate-200 bg-[#F8FAFC]">
        <div class="mx-auto max-w-6xl px-4 py-12 sm:px-6 lg:px-8">
            <div class="grid gap-10 md:grid-cols-12">
                <div class="md:col-span-5">
                    <RouterLink
                        :to="{ name: 'home' }"
                        class="inline-flex items-center gap-2 text-[#0F172A]"
                    >
                        <BookOpen class="h-5 w-5 text-[#3B499B]" :stroke-width="1.5" />
                        <span class="font-serif text-xl font-semibold tracking-tight">BookBoost</span>
                    </RouterLink>
                    <p class="mt-3 max-w-sm text-sm leading-relaxed text-[#475569]">
                        An editorial showcase connecting independent authors with attentive readers through curated featured placements.
                    </p>
                </div>

                <div class="grid grid-cols-2 gap-8 md:col-span-3">
                    <div>
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                            Explore
                        </h3>
                        <ul class="mt-3 space-y-2 text-sm">
                            <li>
                                <RouterLink
                                    :to="{ name: 'books.index' }"
                                    class="text-[#475569] transition hover:text-[#0F172A]"
                                >
                                    Catalog
                                </RouterLink>
                            </li>
                            <li>
                                <RouterLink
                                    :to="{ name: 'contact' }"
                                    class="text-[#475569] transition hover:text-[#0F172A]"
                                >
                                    Contact
                                </RouterLink>
                            </li>
                        </ul>
                    </div>

                    <div>
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                            Authors
                        </h3>
                        <ul class="mt-3 space-y-2 text-sm">
                            <li>
                                <RouterLink
                                    :to="{ name: 'login' }"
                                    class="text-[#475569] transition hover:text-[#0F172A]"
                                >
                                    Log in
                                </RouterLink>
                            </li>
                            <li>
                                <RouterLink
                                    :to="{ name: 'register' }"
                                    class="text-[#475569] transition hover:text-[#0F172A]"
                                >
                                    Register
                                </RouterLink>
                            </li>
                        </ul>
                    </div>
                </div>

                <div class="md:col-span-4">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-[#64748B]">
                        Editorial newsletter
                    </h3>
                    <p class="mt-2 text-sm text-[#475569]">
                        Receive curated weekly highlights of featured titles.
                    </p>

                    <form class="mt-3" @submit.prevent="handleSubscribe">
                        <div class="flex flex-col gap-2 sm:flex-row">
                            <label for="footer-newsletter-email" class="sr-only">
                                Email address
                            </label>
                            <div class="relative flex-1">
                                <Mail
                                    class="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-[#64748B]"
                                    :stroke-width="1.5"
                                />
                                <input
                                    id="footer-newsletter-email"
                                    v-model="email"
                                    type="email"
                                    required
                                    placeholder="you@example.com"
                                    class="w-full rounded-md border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm text-[#0F172A] placeholder:text-[#64748B] focus:border-[#3B499B] focus:outline-none"
                                    @input="clearError('email')"
                                />
                            </div>
                            <button
                                type="submit"
                                :disabled="submitting"
                                class="shrink-0 rounded-md bg-[#3B499B] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E] disabled:cursor-not-allowed disabled:opacity-60"
                            >
                                {{ submitting ? 'Joining...' : 'Subscribe' }}
                            </button>
                        </div>
                        <p v-if="getError('email')" class="mt-1.5 text-xs font-medium text-rose-600" role="alert">
                            {{ getError('email') }}
                        </p>
                    </form>
                </div>
            </div>

            <div class="mt-10 flex flex-col items-start justify-between gap-4 border-t border-slate-200 pt-6 text-xs text-[#64748B] sm:flex-row sm:items-center">
                <p>&copy; 2026 BookBoost. All rights reserved.</p>
                <p>Built for independent authors and thoughtful readers.</p>
            </div>
        </div>
    </footer>
</template>
