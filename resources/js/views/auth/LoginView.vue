<script setup>
import { reactive, ref } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { AlertCircle, Eye, EyeOff, LogIn } from 'lucide-vue-next';
import FormField from '../../components/FormField.vue';
import { isValidEmail, useValidation } from '../../composables/useValidation';
import { useAuthStore } from '../../stores/auth';
import { useToastStore } from '../../stores/toast';
import { resolvePostAuthTarget } from '../../utils/authRedirect';

const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();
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
    email: '',
    password: '',
});

const showPassword = ref(false);

function validateClient() {
    let valid = true;

    const trimmedEmail = form.email.trim();
    if (!trimmedEmail) {
        setFieldError('email', 'Please enter your email address.');
        valid = false;
    } else if (!isValidEmail(trimmedEmail)) {
        setFieldError('email', 'Please enter a valid email address.');
        valid = false;
    }

    if (!form.password) {
        setFieldError('password', 'Please enter your password.');
        valid = false;
    }

    return valid;
}

async function handleLogin() {
    clearErrors();

    if (!validateClient()) {
        return;
    }

    try {
        const user = await authStore.login({
            email: form.email.trim(),
            password: form.password,
        });

        toastStore.success(`Signed in as ${user?.name || 'member'}.`, 'Welcome back');

        const target = resolvePostAuthTarget(
            router,
            route.query.redirect,
            user?.role,
            authStore.homeRoute,
        );
        await router.push(target);
    } catch (error) {
        setErrorsFromResponse(error, 'Unable to sign in. Please check your credentials.');
    }
}
</script>

<template>
    <section class="mx-auto max-w-md px-4 py-14 sm:px-6 lg:px-8">
        <div class="rounded-lg border border-slate-200 bg-white p-6 sm:p-8">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                    Account Access
                </p>
                <h1 class="mt-1.5 font-serif text-3xl font-medium text-[#0F172A]">
                    Log in
                </h1>
                <p class="mt-2 text-sm text-[#475569]">
                    Sign in to manage your published titles, featured promotions, or editorial administration.
                </p>
            </div>

            <form class="mt-6 space-y-5" novalidate @submit.prevent="handleLogin">
                <div
                    v-if="generalError"
                    class="flex items-start gap-2.5 rounded-md border border-rose-200 bg-rose-50 px-3.5 py-3 text-sm text-rose-700"
                    role="alert"
                >
                    <AlertCircle class="mt-0.5 h-4 w-4 shrink-0" :stroke-width="1.5" />
                    <span>{{ generalError }}</span>
                </div>

                <FormField
                    id="login-email"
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
                            placeholder="author@example.com"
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
                    id="login-password"
                    label="Password"
                    :error="getError('password')"
                    required
                >
                    <template #default="{ fieldId, hasError }">
                        <div class="relative">
                            <input
                                :id="fieldId"
                                v-model="form.password"
                                :type="showPassword ? 'text' : 'password'"
                                autocomplete="current-password"
                                placeholder="Enter your password"
                                class="w-full rounded-md border bg-white py-2 pl-3.5 pr-10 text-sm text-[#0F172A] placeholder:text-[#64748B] focus:outline-none"
                                :class="
                                    hasError
                                        ? 'border-rose-400 focus:border-rose-500'
                                        : 'border-slate-200 focus:border-[#3B499B]'
                                "
                                @input="clearError('password')"
                            />
                            <button
                                type="button"
                                :aria-label="showPassword ? 'Hide password' : 'Show password'"
                                class="absolute right-2.5 top-2 rounded p-0.5 text-[#64748B] transition hover:bg-slate-100 hover:text-[#0F172A]"
                                @click="showPassword = !showPassword"
                            >
                                <EyeOff v-if="showPassword" class="h-4 w-4" :stroke-width="1.5" />
                                <Eye v-else class="h-4 w-4" :stroke-width="1.5" />
                            </button>
                        </div>
                    </template>
                </FormField>

                <button
                    type="submit"
                    :disabled="authStore.loading"
                    class="inline-flex w-full items-center justify-center gap-2 rounded-md bg-[#3B499B] px-5 py-2.5 text-sm font-medium text-white transition hover:bg-[#2E3A7E] disabled:cursor-not-allowed disabled:opacity-60"
                >
                    <LogIn class="h-4 w-4" :stroke-width="1.5" />
                    <span>{{ authStore.loading ? 'Signing in...' : 'Log in' }}</span>
                </button>
            </form>

            <p class="mt-6 border-t border-slate-200 pt-5 text-center text-sm text-[#475569]">
                New to BookBoost as an author?
                <RouterLink
                    :to="{
                        name: 'register',
                        query: route.query.redirect ? { redirect: route.query.redirect } : undefined,
                    }"
                    class="font-medium text-[#3B499B] transition hover:text-[#2E3A7E]"
                >
                    Register an account
                </RouterLink>
            </p>
        </div>
    </section>
</template>
