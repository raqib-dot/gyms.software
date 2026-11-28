import { useEffect, useState } from 'react';

const isDark = () => document.documentElement.classList.contains('dark');

/**
 * Tracks the app layout's html.dark class so chart colors follow the theme.
 */
export default function useThemeMode() {
    const [mode, setMode] = useState(() => (isDark() ? 'dark' : 'light'));

    useEffect(() => {
        const observer = new MutationObserver(() => {
            setMode(isDark() ? 'dark' : 'light');
        });
        observer.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });

        return () => observer.disconnect();
    }, []);

    return mode;
}

/*
 * Chart palettes validated for CVD separation and surface contrast
 * (dataviz validator) — light and dark are separate steps, not a flip.
 */
export const chartPalette = (mode) => (mode === 'dark'
    ? {
        gyms: '#3b82f6',
        users: '#059669',
        memberships: '#b45309',
        revenue: '#f43f5e',
        donut: ['#3b82f6', '#059669', '#b45309', '#8b5cf6', '#f43f5e', '#0d9488'],
        grid: 'rgba(255, 255, 255, 0.08)',
        axis: '#74829b',
        surface: '#0d1526',
    }
    : {
        gyms: '#006bff',
        users: '#15803d',
        memberships: '#f59e0b',
        revenue: '#e11d48',
        donut: ['#006bff', '#15803d', '#f59e0b', '#7c3aed', '#e11d48', '#0d9488'],
        grid: '#eef2f8',
        axis: '#8190a7',
        surface: '#ffffff',
    });
