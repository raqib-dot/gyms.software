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
        members: '#0d9488',
        newSeries: '#8b5cf6',
        active: '#0d9488',
        trial: '#b45309',
        paused: '#c2410c',
        suspended: '#f43f5e',
        expiring: '#b45309',
        overdue: '#f43f5e',
        grid: 'rgba(255, 255, 255, 0.08)',
        axis: '#74829b',
        surface: '#0d1526',
    }
    : {
        gyms: '#006bff',
        members: '#0d9488',
        newSeries: '#7c3aed',
        active: '#0d9488',
        trial: '#f59e0b',
        paused: '#ea580c',
        suspended: '#e11d48',
        expiring: '#f59e0b',
        overdue: '#e11d48',
        grid: '#eef2f8',
        axis: '#8190a7',
        surface: '#ffffff',
    });
