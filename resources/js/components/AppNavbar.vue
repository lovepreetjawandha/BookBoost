<script setup>
import { computed, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { BookOpen, LogOut, Menu, Moon, Sun, X } from 'lucide-vue-next';
import { useAuthStore } from '../stores/auth';
import { useThemeStore } from '../stores/theme';
import { useToastStore } from '../stores/toast';
import StatusBadge from './StatusBadge.vue';

const authStore = useAuthStore();
const themeStore = useThemeStore();
const toastStore = useToastStore();
const route = useRoute();
const router = useRouter();

const mobileMenuOpen = ref(false);

const navLinks = computed(() => {
    const publicLinks = [
        { label: 'Catalog', to: { name: 'books.index' } },
        { label: 'Contact', to: { name: 'contact' } },
    ];

    if (authStore.isAuthor) {
        return [
            ...publicLinks,
            { label: 'Dashboard', to: { name: 'author.dashboard' } },
            { label: 'My books', to: { name: 'author.books' } },
            { label: 'Promote', to: { name: 'author.promote' } },
            { label: 'Orders', to: { name: 'author.promotions' } },
        ];
    }

    if (authStore.isAdmin) {
        return [
            { label: 'Overview', to: { name: 'admin.dashboard' } },
            { label: 'Campaigns', to: { name: 'admin.campaigns' } },
            { label: 'Authors', to: { name: 'admin.authors' } },
            { label: 'Genres', to: { name: 'admin.genres' } },
            { label: 'Orders', to: { name: 'admin.orders' } },
            { label: 'Inquiries', to: { name: 'admin.inquiries' } },
            { label: 'Subscribers', to: { name: 'admin.subscribers' } },
            { label: 'Catalog', to: { name: 'books.index' } },
        ];
    }

    return publicLinks;
});

watch(
    () => route.fullPath,
    () => {
        mobileMenuOpen.value = false;
    },
);

async function handleLogout() {
    await authStore.logout();
    toastStore.info('You have been logged out.', 'Signed out');
    router.push({ name: 'home' });
}
</script>

<template>
    <header class="sticky top-0 z-40 border-b border-slate-200 bg-white/95 backdrop-blur-sm">
        <div class="mx-auto flex h-16 max-w-6xl items-center justify-between gap-3 px-4 sm:px-6 lg:px-8">
            <div class="flex items-center gap-5">
                <RouterLink
                    :to="{ name: 'home' }"
                    class="inline-flex shrink-0 items-center gap-2 text-[#0F172A] transition hover:text-[#3B499B]"
                >
                    <BookOpen class="h-5 w-5 text-[#3B499B]" :stroke-width="1.5" />
                    <span class="font-serif text-xl font-semibold tracking-tight">BookBoost</span>
                </RouterLink>

                <nav class="hidden items-center gap-1 lg:flex" aria-label="Primary">
                    <RouterLink
                        v-for="item in navLinks"
                        :key="item.to.name"
                        :to="item.to"
                        class="whitespace-nowrap rounded-md px-2.5 py-1.5 text-sm font-medium text-[#475569] transition hover:bg-slate-100 hover:text-[#0F172A]"
                        active-class="bg-slate-100 text-[#0F172A]"
                    >
                        {{ item.label }}
                    </RouterLink>
                </nav>
            </div>

            <div class="hidden items-center gap-3 lg:flex">
                <button
                    type="button"
                    data-testid="theme-toggle-desktop"
                    :aria-pressed="themeStore.isDark"
                    :aria-label="themeStore.isDark ? 'Switch to light theme' : 'Switch to dark theme'"
                    :title="themeStore.isDark ? 'Switch to light theme' : 'Switch to dark theme'"
                    class="inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-md border border-slate-200 bg-white px-2.5 py-1.5 text-sm font-medium text-[#475569] transition hover:bg-slate-50 hover:text-[#0F172A]"
                    @click="themeStore.toggleTheme()"
                >
                    <Sun v-if="themeStore.isDark" class="h-4 w-4 text-amber-400" :stroke-width="1.5" />
                    <Moon v-else class="h-4 w-4" :stroke-width="1.5" />
                    <span class="hidden xl:inline">{{ themeStore.isDark ? 'Day' : 'Dark' }}</span>
                </button>

                <template v-if="authStore.isAuthenticated">
                    <div class="flex items-center gap-2 border-r border-slate-200 pr-3">
                        <span class="max-w-[160px] truncate text-sm font-medium text-[#0F172A]">
                            {{ authStore.user?.name }}
                        </span>
                        <StatusBadge v-if="authStore.role" :status="authStore.role" />
                    </div>
                    <button
                        type="button"
                        class="inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-md border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-[#475569] transition hover:bg-slate-50 hover:text-[#0F172A]"
                        @click="handleLogout"
                    >
                        <LogOut class="h-4 w-4" :stroke-width="1.5" />
                        <span>Log out</span>
                    </button>
                </template>
                <template v-else>
                    <RouterLink
                        :to="{ name: 'login' }"
                        class="whitespace-nowrap rounded-md px-3 py-1.5 text-sm font-medium text-[#475569] transition hover:bg-slate-100 hover:text-[#0F172A]"
                    >
                        Log in
                    </RouterLink>
                    <RouterLink
                        :to="{ name: 'register' }"
                        class="whitespace-nowrap rounded-md bg-[#3B499B] px-4 py-1.5 text-sm font-medium text-white transition hover:bg-[#2E3A7E]"
                    >
                        Register as Author
                    </RouterLink>
                </template>
            </div>

            <div class="flex items-center gap-2 lg:hidden">
                <button
                    type="button"
                    data-testid="theme-toggle-mobile"
                    :aria-pressed="themeStore.isDark"
                    :aria-label="themeStore.isDark ? 'Switch to light theme' : 'Switch to dark theme'"
                    :title="themeStore.isDark ? 'Switch to light theme' : 'Switch to dark theme'"
                    class="inline-flex items-center gap-1.5 rounded-md border border-slate-200 bg-white px-2.5 py-2 text-xs font-medium text-[#475569] transition hover:bg-slate-100 hover:text-[#0F172A]"
                    @click="themeStore.toggleTheme()"
                >
                    <Sun v-if="themeStore.isDark" class="h-4 w-4 text-amber-400" :stroke-width="1.5" />
                    <Moon v-else class="h-4 w-4" :stroke-width="1.5" />
                    <span class="hidden sm:inline">{{ themeStore.isDark ? 'Day' : 'Dark' }}</span>
                </button>

                <button
                    type="button"
                    class="inline-flex items-center justify-center rounded-md border border-slate-200 p-2 text-[#475569] transition hover:bg-slate-100 hover:text-[#0F172A]"
                    :aria-expanded="mobileMenuOpen"
                    aria-label="Toggle navigation menu"
                    @click="mobileMenuOpen = !mobileMenuOpen"
                >
                    <X v-if="mobileMenuOpen" class="h-5 w-5" :stroke-width="1.5" />
                    <Menu v-else class="h-5 w-5" :stroke-width="1.5" />
                </button>
            </div>
        </div>

        <div
            v-if="mobileMenuOpen"
            class="border-t border-slate-200 bg-white px-4 py-4 lg:hidden"
        >
            <nav class="flex flex-col gap-1" aria-label="Mobile navigation">
                <RouterLink
                    v-for="item in navLinks"
                    :key="item.to.name"
                    :to="item.to"
                    class="rounded-md px-3 py-2 text-sm font-medium text-[#475569] transition hover:bg-slate-100 hover:text-[#0F172A]"
                    active-class="bg-slate-100 text-[#0F172A]"
                >
                    {{ item.label }}
                </RouterLink>
            </nav>

            <div class="mt-4 border-t border-slate-200 pt-4">
                <template v-if="authStore.isAuthenticated">
                    <div class="mb-3 flex items-center justify-between">
                        <span class="text-sm font-medium text-[#0F172A]">
                            {{ authStore.user?.name }}
                        </span>
                        <StatusBadge v-if="authStore.role" :status="authStore.role" />
                    </div>
                    <button
                        type="button"
                        class="inline-flex w-full items-center justify-center gap-2 rounded-md border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-[#475569] transition hover:bg-slate-50 hover:text-[#0F172A]"
                        @click="handleLogout"
                    >
                        <LogOut class="h-4 w-4" :stroke-width="1.5" />
                        <span>Log out</span>
                    </button>
                </template>
                <template v-else>
                    <div class="flex flex-col gap-2">
                        <RouterLink
                            :to="{ name: 'login' }"
                            class="rounded-md border border-slate-200 px-4 py-2 text-center text-sm font-medium text-[#475569] transition hover:bg-slate-50 hover:text-[#0F172A]"
                        >
                            Log in
                        </RouterLink>
                        <RouterLink
                            :to="{ name: 'register' }"
                            class="rounded-md bg-[#3B499B] px-4 py-2 text-center text-sm font-medium text-white transition hover:bg-[#2E3A7E]"
                        >
                            Register as Author
                        </RouterLink>
                    </div>
                </template>
            </div>
        </div>
    </header>
</template>
