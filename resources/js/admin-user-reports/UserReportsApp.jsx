import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { ChevronLeft, Download } from 'lucide-react';
import useThemeMode, { chartPalette } from './hooks/useThemeMode';
import FiltersBar from './components/FiltersBar';
import KpiCard from './components/KpiCard';
import GrowthChart from './components/GrowthChart';
import RoleDonut from './components/RoleDonut';
import GymTable from './components/GymTable';
import AccountHealth from './components/AccountHealth';
import InsightCards from './components/InsightCards';

const REFRESH_MS = 60000;

const DEFAULTS = {
    range: 'this_month',
    compare: true,
    gym: 'all',
    role: 'all',
    status: 'all',
    gym_search: '',
    sort: 'users_desc',
};

/**
 * Only non-default values reach the URL, so a clean page has a clean address.
 * `compare` defaults to on, so it is the "off" state that has to be sent.
 */
const buildQuery = (filters) => {
    const query = new URLSearchParams();

    Object.entries(filters).forEach(([key, value]) => {
        if (!(key in DEFAULTS) || value == null || value === DEFAULTS[key]) {
            return;
        }
        query.set(key, typeof value === 'boolean' ? (value ? '1' : '0') : String(value));
    });

    // Custom ranges carry their own dates rather than a preset name.
    if (filters.range === 'custom') {
        query.set('from', filters.from);
        query.set('to', filters.to);
    }

    return query.toString();
};

const isDirty = (filters) => Object.keys(DEFAULTS).some((key) => filters[key] !== DEFAULTS[key])
    || filters.range === 'custom';

export default function UserReportsApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);
    const abortRef = useRef(null);
    const mode = useThemeMode();
    const palette = useMemo(() => chartPalette(mode), [mode]);

    const dataUrl = payload?.urls?.data;
    const filters = payload?.filters;

    const load = useCallback(async (nextFilters, { silent = false } = {}) => {
        if (!dataUrl) {
            return;
        }
        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;
        if (!silent) {
            setLoading(true);
        }
        setError(null);

        try {
            const query = buildQuery(nextFilters);
            const response = await fetch(`${dataUrl}${query ? `?${query}` : ''}`, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            setPayload(await response.json());
            window.history.replaceState({}, '', `${window.location.pathname}${query ? `?${query}` : ''}`);
        } catch (fetchError) {
            if (fetchError.name !== 'AbortError') {
                console.error('User reports refresh failed.', fetchError);
                setError('Could not refresh the figures. The numbers below are from the last successful load.');
            }
        } finally {
            if (abortRef.current === controller) {
                setLoading(false);
            }
        }
    }, [dataUrl]);

    const onChange = useCallback((patch) => {
        setPayload((current) => {
            if (!current) {
                return current;
            }
            const next = { ...current.filters, ...patch };
            load(next);

            return { ...current, filters: next };
        });
    }, [load]);

    // Keep the page current while it sits open on a wall display.
    useEffect(() => {
        if (!filters) {
            return undefined;
        }
        const timer = window.setInterval(() => {
            if (document.visibilityState === 'visible') {
                load(filters, { silent: true });
            }
        }, REFRESH_MS);

        return () => window.clearInterval(timer);
    }, [filters, load]);

    if (!payload) {
        return (
            <div className="admin-user-reports">
                <section className="aur-card">
                    <h1 className="aur-card-title">User reports</h1>
                    <p className="aur-empty">The report data could not be loaded. Refresh the page to try again.</p>
                </section>
            </div>
        );
    }

    const exportHref = `${payload.urls.export}${buildQuery(filters) ? `?${buildQuery(filters)}` : ''}`;

    return (
        <div className={`admin-user-reports${loading ? ' is-loading' : ''}`}>
            <header className="aur-header">
                <div className="aur-header-titles">
                    <h1>User Reports</h1>
                    <p>Understand user growth, activity and distribution across every gym.</p>
                </div>

                <div className="aur-header-actions">
                    <a className="aur-ghost-btn" href={payload.urls.reports}>
                        <ChevronLeft size={14} aria-hidden="true" />
                        Back to reports
                    </a>

                    <a className="aur-primary-btn" href={exportHref}>
                        <Download size={14} aria-hidden="true" />
                        Export report
                    </a>
                </div>
            </header>

            <FiltersBar
                filters={filters}
                options={payload.options}
                loading={loading}
                generatedAt={payload.generatedAt}
                dirty={isDirty(filters)}
                onChange={onChange}
                onReset={() => load({ ...filters, ...DEFAULTS })}
            />

            {error && <div className="aur-card aur-error" role="alert">{error}</div>}

            <div className="aur-kpi-grid">
                {payload.kpis.map((kpi) => (
                    <KpiCard key={kpi.key} kpi={kpi} palette={palette} />
                ))}
            </div>

            <div className="aur-row-upper">
                <GrowthChart
                    growth={payload.growth}
                    palette={palette}
                    exportHref={exportHref}
                    usersHref={payload.urls.users}
                />
                <RoleDonut roles={payload.roles} palette={palette} />
            </div>

            <div className="aur-row-lower">
                <GymTable
                    gyms={payload.gyms}
                    filters={filters}
                    loading={loading}
                    gymsHref={payload.urls.gyms}
                    onChange={onChange}
                />
                <AccountHealth health={payload.health} palette={palette} usersHref={payload.urls.users} />
            </div>

            <InsightCards insights={payload.insights} />
        </div>
    );
}
