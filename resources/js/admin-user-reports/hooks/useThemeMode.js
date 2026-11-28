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
        users: '#3b82f6',
        previous: '#74829b',
        members: '#3b82f6',
        owners: '#22d3ee',
        trainers: '#a78bfa',
        staff: '#2dd4bf',
        active: '#0d9488',
        onboarding: '#b45309',
        suspended: '#f43f5e',
        emailVerified: '#3b82f6',
        pinEnrolled: '#22d3ee',
        fingerprintEnrolled: '#a78bfa',
        membershipActive: '#2dd4bf',
        grid: 'rgba(255, 255, 255, 0.08)',
        axis: '#74829b',
        surface: '#0d1526',
    }
    : {
        users: '#006bff',
        previous: '#94a3b8',
        members: '#006bff',
        owners: '#06b6d4',
        trainers: '#7c3aed',
        staff: '#0d9488',
        active: '#0d9488',
        onboarding: '#f59e0b',
        suspended: '#e11d48',
        emailVerified: '#006bff',
        pinEnrolled: '#06b6d4',
        fingerprintEnrolled: '#7c3aed',
        membershipActive: '#0d9488',
        grid: '#eef2f8',
        axis: '#8190a7',
        surface: '#ffffff',
    });
