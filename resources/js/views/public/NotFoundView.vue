<script setup>
import { RouterLink } from 'vue-router';
</script>

<template>
    <section class="mx-auto max-w-2xl px-4 py-20 text-center sm:px-6 lg:px-8">
        <p class="text-xs font-semibold uppercase tracking-wider text-[#64748B]">404</p>
        <h1 class="mt-2 font-serif text-3xl font-medium text-[#0F172A]">Page not found</h1>
        <p class="mt-3 text-sm text-[#475569]">
            The page you are looking for does not exist or has been moved.
        </p>
        <RouterLink
            :to="{ name: 'home' }"
            class="mt-6 inline-flex rounded-md bg-[#3B499B] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E]"
        >
            Return home
        </RouterLink>
    </section>
</template>
