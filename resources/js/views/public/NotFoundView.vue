<script setup>
import { RouterLink } from 'vue-router';
import { BookOpen } from 'lucide-vue-next';
</script>

<template>
    <section class="mx-auto max-w-2xl px-4 py-20 text-center sm:px-6 lg:px-8">
        <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-full border border-slate-200 bg-[#F8FAFC]">
            <BookOpen class="h-5 w-5 text-[#475569]" :stroke-width="1.5" />
        </div>
        <p class="mt-5 text-xs font-semibold uppercase tracking-wider text-[#64748B] tabular-nums">
            404
        </p>
        <h1 class="mt-2 font-serif text-3xl font-medium text-[#0F172A] sm:text-4xl">
            Page not found
        </h1>
        <p class="mt-3 text-sm leading-relaxed text-[#475569]">
            The page you are looking for does not exist or has been moved. Return to the homepage or browse the published catalog.
        </p>
        <div class="mt-8 flex flex-wrap justify-center gap-3">
            <RouterLink
                :to="{ name: 'home' }"
                class="inline-flex rounded-md bg-[#3B499B] px-4 py-2 text-sm font-medium text-white transition hover:bg-[#2E3A7E]"
            >
                Return home
            </RouterLink>
            <RouterLink
                :to="{ name: 'books.index' }"
                class="inline-flex rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#0F172A] transition hover:bg-[#F8FAFC]"
            >
                Browse catalog
            </RouterLink>
        </div>
    </section>
</template>
