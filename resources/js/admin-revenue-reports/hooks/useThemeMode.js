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
 * Chart palettes match admin-system-reports — validated for CVD separation
 * and surface contrast; light and dark are separate steps, not a flip.
 */
export const chartPalette = (mode) => (mode === 'dark'
    ? {
        line: '#3b82f6',
        lineFill: 'rgba(59, 130, 246, 0.16)',
        bar: '#3b82f6',
        donut: ['#3b82f6', '#059669', '#b45309', '#8b5cf6', '#94a3b8'],
        grid: 'rgba(255, 255, 255, 0.08)',
        axis: '#74829b',
        surface: '#0d1526',
    }
    : {
        line: '#006bff',
        lineFill: 'rgba(0, 107, 255, 0.12)',
        bar: '#006bff',
        donut: ['#006bff', '#15803d', '#f59e0b', '#7c3aed', '#94a3b8'],
        grid: '#eef2f8',
        axis: '#8190a7',
        surface: '#ffffff',
    });
