export const THEME_STORAGE_KEY = 'bookboost_theme';

/**
 * Normalize a raw theme string into 'light' or 'dark'.
 *
 * @param {unknown} value
 * @returns {'light' | 'dark'}
 */
export function normalizeTheme(value) {
    if (typeof value !== 'string') {
        return 'light';
    }

    return value.trim().toLowerCase() === 'dark' ? 'dark' : 'light';
}

/**
 * Resolve the initial theme from storage first, then system preference, defaulting to 'light'.
 *
 * @param {{ storage?: Pick<Storage, 'getItem'> | null, matchMedia?: ((query: string) => { matches: boolean }) | null }} [options]
 * @returns {'light' | 'dark'}
 */
export function resolveInitialTheme({ storage = null, matchMedia = null } = {}) {
    if (storage) {
        try {
            const saved = storage.getItem(THEME_STORAGE_KEY);
            if (typeof saved === 'string' && saved.trim() !== '') {
                return normalizeTheme(saved);
            }
        } catch {
            // Storage access may fail in restricted browser privacy modes.
        }
    }

    if (typeof matchMedia === 'function') {
        try {
            const mediaQuery = matchMedia('(prefers-color-scheme: dark)');
            if (mediaQuery && mediaQuery.matches === true) {
                return 'dark';
            }
        } catch {
            // Fall through safely to light theme.
        }
    }

    return 'light';
}

/**
 * Apply the resolved theme to the document root element.
 *
 * @param {'light' | 'dark'} theme
 * @param {HTMLElement | null} [rootElement]
 */
export function applyDocumentTheme(theme, rootElement = null) {
    const normalized = normalizeTheme(theme);
    const target = rootElement ?? (typeof document !== 'undefined' ? document.documentElement : null);

    if (!target) {
        return;
    }

    target.classList?.toggle('dark', normalized === 'dark');

    if (target.dataset) {
        target.dataset.theme = normalized;
    }

    if (target.style) {
        target.style.colorScheme = normalized;
    }
}
