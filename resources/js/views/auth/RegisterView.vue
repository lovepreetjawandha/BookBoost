<script setup>
import { reactive, ref } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { AlertCircle, Eye, EyeOff, UserPlus } from 'lucide-vue-next';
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
    name: '',
    email: '',
    password: '',
    password_confirmation: '',
});

const showPassword = ref(false);
const showPasswordConfirmation = ref(false);

function validateClient() {
    let valid = true;

    const trimmedName = form.name.trim();
    if (!trimmedName) {
        setFieldError('name', 'Please enter your full name.');
        valid = false;
    } else if (trimmedName.length < 2) {
        setFieldError('name', 'Name must be at least 2 characters.');
        valid = false;
    } else if (trimmedName.length > 255) {
        setFieldError('name', 'Name cannot exceed 255 characters.');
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

    if (!form.password) {
        setFieldError('password', 'Please choose a password.');
        valid = false;
    } else if (form.password.length < 8) {
        setFieldError('password', 'Password must be at least 8 characters.');
        valid = false;
    }

    if (!form.password_confirmation) {
        setFieldError('password_confirmation', 'Please confirm your password.');
        valid = false;
    } else if (form.password_confirmation !== form.password) {
        setFieldError('password_confirmation', 'Password confirmation does not match.');
        valid = false;
    }

    return valid;
}

async function handleRegister() {
    clearErrors();

    if (!validateClient()) {
        return;
    }

    try {
        const user = await authStore.register({
            name: form.name.trim(),
            email: form.email.trim(),
            password: form.password,
            password_confirmation: form.password_confirmation,
        });

        toastStore.success('Your author studio is ready.', 'Account created');

        const target = resolvePostAuthTarget(
            router,
            route.query.redirect,
            user?.role,
            authStore.homeRoute,
        );
        await router.push(target);
    } catch (error) {
        setErrorsFromResponse(error, 'Unable to create your account right now.');
    }
}
</script>

<template>
    <section class="mx-auto max-w-md px-4 py-14 sm:px-6 lg:px-8">
        <div class="rounded-lg border border-slate-200 bg-white p-6 sm:p-8">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider text-[#3B499B]">
                    Author Studio
                </p>
                <h1 class="mt-1.5 font-serif text-3xl font-medium text-[#0F172A]">
                    Register as Author
                </h1>
                <p class="mt-2 text-sm text-[#475569]">
                    Create an author profile to list your books and schedule featured catalog placements.
                </p>
            </div>

            <form class="mt-6 space-y-5" novalidate @submit.prevent="handleRegister">
                <div
                    v-if="generalError"
                    class="flex items-start gap-2.5 rounded-md border border-rose-200 bg-rose-50 px-3.5 py-3 text-sm text-rose-700"
                    role="alert"
                >
                    <AlertCircle class="mt-0.5 h-4 w-4 shrink-0" :stroke-width="1.5" />
                    <span>{{ generalError }}</span>
                </div>

                <FormField
                    id="register-name"
                    label="Author name"
                    :error="getError('name')"
                    required
                >
                    <template #default="{ fieldId, hasError }">
                        <input
                            :id="fieldId"
                            v-model="form.name"
                            type="text"
                            autocomplete="name"
                            placeholder="Elena Rostova"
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
                    id="register-email"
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
                            placeholder="elena@example.com"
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
                    id="register-password"
                    label="Password"
                    :error="getError('password')"
                    hint="Use at least 8 characters."
                    required
                >
                    <template #default="{ fieldId, hasError }">
                        <div class="relative">
                            <input
                                :id="fieldId"
                                v-model="form.password"
                                :type="showPassword ? 'text' : 'password'"
                                autocomplete="new-password"
                                placeholder="Minimum 8 characters"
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

                <FormField
                    id="register-password-confirmation"
                    label="Confirm password"
                    :error="getError('password_confirmation')"
                    required
                >
                    <template #default="{ fieldId, hasError }">
                        <div class="relative">
                            <input
                                :id="fieldId"
                                v-model="form.password_confirmation"
                                :type="showPasswordConfirmation ? 'text' : 'password'"
                                autocomplete="new-password"
                                placeholder="Re-enter your password"
                                class="w-full rounded-md border bg-white py-2 pl-3.5 pr-10 text-sm text-[#0F172A] placeholder:text-[#64748B] focus:outline-none"
                                :class="
                                    hasError
                                        ? 'border-rose-400 focus:border-rose-500'
                                        : 'border-slate-200 focus:border-[#3B499B]'
                                "
                                @input="clearError('password_confirmation')"
                            />
                            <button
                                type="button"
                                :aria-label="
                                    showPasswordConfirmation
                                        ? 'Hide password confirmation'
                                        : 'Show password confirmation'
                                "
                                class="absolute right-2.5 top-2 rounded p-0.5 text-[#64748B] transition hover:bg-slate-100 hover:text-[#0F172A]"
                                @click="showPasswordConfirmation = !showPasswordConfirmation"
                            >
                                <EyeOff
                                    v-if="showPasswordConfirmation"
                                    class="h-4 w-4"
                                    :stroke-width="1.5"
                                />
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
                    <UserPlus class="h-4 w-4" :stroke-width="1.5" />
                    <span>{{ authStore.loading ? 'Creating account...' : 'Create author account' }}</span>
                </button>
            </form>

            <p class="mt-6 border-t border-slate-200 pt-5 text-center text-sm text-[#475569]">
                Already have an account?
                <RouterLink
                    :to="{
                        name: 'login',
                        query: route.query.redirect ? { redirect: route.query.redirect } : undefined,
                    }"
                    class="font-medium text-[#3B499B] transition hover:text-[#2E3A7E]"
                >
                    Log in
                </RouterLink>
            </p>
        </div>
    </section>
</template>
