import { useCallback, useEffect, useState } from 'react';

const legacyKey = 'theme';

const systemPrefersDark = () => window.matchMedia?.('(prefers-color-scheme: dark)').matches ?? false;

const resolveTheme = (value) => {
    if (value === 'system') {
        return systemPrefersDark() ? 'dark' : 'light';
    }

    return value === 'dark' ? 'dark' : 'light';
};

const readPreference = (key) => {
    try {
        return window.localStorage.getItem(key)
            ?? window.localStorage.getItem(legacyKey)
            ?? 'system';
    } catch {
        return 'system';
    }
};

const writePreference = (key, value) => {
    try {
        window.localStorage.setItem(key, value);
        window.localStorage.setItem(legacyKey, value === 'system' ? '' : value);
        if (value === 'system') {
            window.localStorage.removeItem(legacyKey);
        }
    } catch {
        // Storage can fail in private browsing. The in-memory theme still applies.
    }
};

export function useThemePreference(storageKey = 'gym-software-theme') {
    const [preference, setPreference] = useState(() => readPreference(storageKey));
    const theme = resolveTheme(preference);

    useEffect(() => {
        document.documentElement.classList.toggle('dark', theme === 'dark');
        window.dispatchEvent(new CustomEvent('theme:changed', { detail: { theme, preference } }));
    }, [preference, theme]);

    useEffect(() => {
        const media = window.matchMedia?.('(prefers-color-scheme: dark)');
        if (!media) {
            return undefined;
        }

        const onChange = () => {
            if (preference === 'system') {
                setPreference('system');
            }
        };

        media.addEventListener?.('change', onChange);

        return () => media.removeEventListener?.('change', onChange);
    }, [preference]);

    const setThemePreference = useCallback((value) => {
        setPreference(value);
        writePreference(storageKey, value);

        if (window.ThemeManager?.applyTheme && value !== 'system') {
            window.ThemeManager.applyTheme();
        }
    }, [storageKey]);

    const toggleTheme = useCallback(() => {
        setThemePreference(theme === 'dark' ? 'light' : 'dark');
    }, [setThemePreference, theme]);

    return {
        preference,
        theme,
        setThemePreference,
        toggleTheme,
    };
}
