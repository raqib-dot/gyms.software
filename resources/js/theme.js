/**
 * Theme Manager
 * Handles light/dark mode toggling and persistence
 */

const storage = {
    get(key) {
        try {
            return window.localStorage.getItem(key);
        } catch {
            return null;
        }
    },
    set(key, value) {
        try {
            window.localStorage.setItem(key, value);
        } catch {
            // Ignore storage write failures (private mode, blocked storage, etc.).
        }
    },
    remove(key) {
        try {
            window.localStorage.removeItem(key);
        } catch {
            // Ignore storage write failures (private mode, blocked storage, etc.).
        }
    },
};

const primaryThemeKey = 'gym-software-theme';
const legacyThemeKey = 'theme';

const ThemeManager = {
    init() {
        this.applyTheme();
        this.bindToggleButtons();
        this.listenForSystemChanges();

        // Ensure toggles added later in DOM are also wired.
        document.addEventListener('DOMContentLoaded', () => {
            this.bindToggleButtons();
        });
    },

    // Get current theme from localStorage or system preference
    getTheme() {
        const storedTheme = storage.get(primaryThemeKey) ?? storage.get(legacyThemeKey);
        const hasStoredTheme = storedTheme !== null && storedTheme !== 'system' && storedTheme !== '';

        if (storedTheme === 'dark' || (!hasStoredTheme && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
            return 'dark';
        }
        return 'light';
    },

    // Apply the theme to the document
    applyTheme() {
        const theme = this.getTheme();
        if (theme === 'dark') {
            document.documentElement.classList.add('dark');
        } else {
            document.documentElement.classList.remove('dark');
        }

        window.dispatchEvent(new CustomEvent('theme:changed', {
            detail: { theme },
        }));
    },

    // Toggle between light and dark
    toggle() {
        if (this.getTheme() === 'dark') {
            storage.set(primaryThemeKey, 'light');
            storage.set(legacyThemeKey, 'light');
        } else {
            storage.set(primaryThemeKey, 'dark');
            storage.set(legacyThemeKey, 'dark');
        }
        this.applyTheme();
    },

    // Bind click handlers for any explicit theme toggle controls.
    bindToggleButtons() {
        const toggles = document.querySelectorAll('[data-theme-toggle], #theme-toggle');

        toggles.forEach((toggleEl) => {
            if (toggleEl.dataset.themeToggleBound === '1') {
                return;
            }

            toggleEl.dataset.themeToggleBound = '1';
            toggleEl.addEventListener('click', () => this.toggle());
        });
    },

    // Reset to system preference
    reset() {
        storage.set(primaryThemeKey, 'system');
        storage.remove(legacyThemeKey);
        this.applyTheme();
    },

    // Listen for OS-level theme changes
    listenForSystemChanges() {
        const mediaQuery = window.matchMedia('(prefers-color-scheme: dark)');

        const handleChange = () => {
            const storedTheme = storage.get(primaryThemeKey) ?? storage.get(legacyThemeKey);
            if (storedTheme === null || storedTheme === 'system' || storedTheme === '') {
                this.applyTheme();
            }
        };

        if (mediaQuery.addEventListener) {
            mediaQuery.addEventListener('change', handleChange);
        } else if (mediaQuery.addListener) {
            mediaQuery.addListener(handleChange);
        }
    }
};

// Expose to window for Alpine or inline usage
window.ThemeManager = ThemeManager;

// Initialize immediately
ThemeManager.init();
