<script setup>
import { RouterView } from 'vue-router';
import AppNavbar from './components/AppNavbar.vue';
import AppFooter from './components/AppFooter.vue';
import AlertToast from './components/AlertToast.vue';
</script>

<template>
    <div class="flex min-h-screen flex-col bg-[#FFFFFF] text-[#0F172A]">
        <AppNavbar />

        <main class="flex-1">
            <RouterView />
        </main>

        <AppFooter />
        <AlertToast />
    </div>
</template>
