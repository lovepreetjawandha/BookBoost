import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import {
    THEME_STORAGE_KEY,
    applyDocumentTheme,
    normalizeTheme,
    resolveInitialTheme,
} from '../utils/theme.js';

export const useThemeStore = defineStore('theme', () => {
    const theme = ref('light');
    const initialized = ref(false);

    const isDark = computed(() => theme.value === 'dark');

    function setTheme(nextTheme, { persist = true } = {}) {
        const normalized = normalizeTheme(nextTheme);
        theme.value = normalized;
        initialized.value = true;
        applyDocumentTheme(normalized);

        if (persist && typeof localStorage !== 'undefined') {
            try {
                localStorage.setItem(THEME_STORAGE_KEY, normalized);
            } catch {
                // Ignore storage quota or private browsing errors.
            }
        }

        return normalized;
    }

    function initTheme() {
        const initial = resolveInitialTheme({
            storage: typeof localStorage !== 'undefined' ? localStorage : null,
            matchMedia:
                typeof window !== 'undefined' && typeof window.matchMedia === 'function'
                    ? (query) => window.matchMedia(query)
                    : null,
        });

        return setTheme(initial, { persist: false });
    }

    function toggleTheme() {
        return setTheme(theme.value === 'dark' ? 'light' : 'dark');
    }

    return {
        theme,
        isDark,
        initialized,
        initTheme,
        setTheme,
        toggleTheme,
    };
});
