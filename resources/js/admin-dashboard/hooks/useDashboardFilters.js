import { useCallback, useEffect, useMemo, useState } from 'react';
import { buildQueryString } from '../services/superAdminDashboardApi';

const filterKeys = [
    'from',
    'to',
    'node_id',
    'gym_id',
    'country',
    'plan',
    'status',
    'payment_status',
    'support_status',
];

const dateToInputValue = (date) => date.toISOString().slice(0, 10);

const last30Days = () => {
    const to = new Date();
    const from = new Date();
    from.setDate(to.getDate() - 29);

    return {
        from: dateToInputValue(from),
        to: dateToInputValue(to),
    };
};

const normalize = (filters) => Object.fromEntries(
    filterKeys.map((key) => [key, filters[key] === '' || filters[key] === undefined ? null : filters[key]])
);

const readFromUrl = (defaults) => {
    const params = new URLSearchParams(window.location.search);
    const next = normalize({
        ...defaults,
        ...Object.fromEntries(filterKeys.map((key) => [key, params.get(key)])),
    });

    next.from = next.from ?? defaults.from;
    next.to = next.to ?? defaults.to;

    return next;
};

const writeToUrl = (filters) => {
    const url = new URL(window.location.href);
    filterKeys.forEach((key) => url.searchParams.delete(key));

    const query = buildQueryString(filters);
    const nextSearch = query ? `?${query}` : '';

    window.history.replaceState({}, '', `${url.pathname}${nextSearch}${url.hash}`);
};

export const resolveDatePreset = (preset) => {
    const now = new Date();
    const to = new Date(now);
    const from = new Date(now);

    if (preset === 'last_7_days') {
        from.setDate(to.getDate() - 6);
    } else if (preset === 'last_90_days') {
        from.setDate(to.getDate() - 89);
    } else if (preset === 'this_month') {
        from.setDate(1);
    } else if (preset === 'last_month') {
        from.setMonth(from.getMonth() - 1, 1);
        to.setDate(0);
    } else {
        from.setDate(to.getDate() - 29);
    }

    return {
        from: dateToInputValue(from),
        to: dateToInputValue(to),
    };
};

export function useDashboardFilters(defaultValues = {}) {
    const defaults = useMemo(() => normalize({
        ...last30Days(),
        ...defaultValues,
    }), [defaultValues]);
    const [filters, setFilterState] = useState(() => readFromUrl(defaults));

    useEffect(() => {
        const onPopState = () => setFilterState(readFromUrl(defaults));
        window.addEventListener('popstate', onPopState);

        return () => window.removeEventListener('popstate', onPopState);
    }, [defaults]);

    const setFilters = useCallback((updates) => {
        setFilterState((current) => {
            const next = normalize({
                ...current,
                ...(typeof updates === 'function' ? updates(current) : updates),
            });

            next.from = next.from ?? defaults.from;
            next.to = next.to ?? defaults.to;
            writeToUrl(next);

            return next;
        });
    }, [defaults]);

    const resetFilters = useCallback(() => {
        setFilterState(defaults);
        writeToUrl(defaults);
    }, [defaults]);

    const setDatePreset = useCallback((preset) => {
        setFilters(resolveDatePreset(preset));
    }, [setFilters]);

    return {
        filters,
        setFilters,
        resetFilters,
        setDatePreset,
    };
}
