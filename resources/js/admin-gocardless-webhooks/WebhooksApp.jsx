import React, { useCallback, useEffect, useRef, useState } from 'react';
import HeaderBar from './components/HeaderBar';
import StatCards from './components/StatCards';
import FilterBar from './components/FilterBar';
import DeliveryLog from './components/DeliveryLog';
import SecretCard from './components/SecretCard';
import HelpCard from './components/HelpCard';

const buildQuery = (filters) => {
    const params = new URLSearchParams();
    if (filters.hours !== 24) {
        params.set('hours', String(filters.hours));
    }
    if (filters.environment) {
        params.set('environment', filters.environment);
    }
    if (filters.status) {
        params.set('status', filters.status);
    }
    if (filters.eventType) {
        params.set('event_type', filters.eventType);
    }
    return params;
};

export default function WebhooksApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [filters, setFilters] = useState(() => ({
        hours: initialPayload?.filters?.hours ?? 24,
        environment: initialPayload?.filters?.environment ?? '',
        status: initialPayload?.filters?.status ?? '',
        eventType: initialPayload?.filters?.eventType ?? '',
    }));
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);
    const [nowMs, setNowMs] = useState(() => Date.now());
    const abortRef = useRef(null);

    const dataUrl = payload?.urls?.data ?? initialPayload?.urls?.data ?? '';

    useEffect(() => {
        const clock = setInterval(() => setNowMs(Date.now()), 30000);
        return () => clearInterval(clock);
    }, []);

    const fetchData = useCallback(async (nextFilters) => {
        if (!dataUrl) {
            return;
        }
        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;
        setLoading(true);
        setError(null);

        const query = buildQuery(nextFilters).toString();

        try {
            const response = await fetch(query ? `${dataUrl}?${query}` : dataUrl, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            setPayload(await response.json());
        } catch (fetchError) {
            if (fetchError.name !== 'AbortError') {
                console.error('GoCardless webhook diagnostics refresh failed.', fetchError);
                setError('Could not refresh. Showing the last loaded data.');
            }
        } finally {
            if (abortRef.current === controller) {
                setLoading(false);
            }
        }
    }, [dataUrl]);

    const applyFilters = useCallback((patch) => {
        setFilters((prev) => {
            const next = { ...prev, ...patch };
            fetchData(next);
            return next;
        });
    }, [fetchData]);

    const exportUrl = useCallback((format) => {
        if (!dataUrl) {
            return '#';
        }
        const params = buildQuery(filters);
        params.set('export', format);
        return `${dataUrl}?${params.toString()}`;
    }, [dataUrl, filters]);

    if (!payload) {
        return (
            <div className="admin-gcw">
                <section className="gcw-card gcw-panel">
                    <h2>GoCardless Webhook Diagnostics</h2>
                    <p className="gcw-empty">The page data could not be loaded. Refresh the page to try again.</p>
                </section>
            </div>
        );
    }

    return (
        <div className={`admin-gcw${loading ? ' is-loading' : ''}`}>
            <HeaderBar urls={payload.urls} health={payload.health} />

            {error ? (
                <div className="gcw-banner" role="status">
                    <span>{error}</span>
                    <button type="button" onClick={() => setError(null)} aria-label="Dismiss">×</button>
                </div>
            ) : null}

            <StatCards health={payload.health} nowMs={nowMs} />

            <FilterBar
                filters={filters}
                eventTypes={payload.filterOptions?.eventTypes ?? []}
                loading={loading}
                onChange={applyFilters}
                onRefresh={() => fetchData(filters)}
                exportUrl={exportUrl}
            />

            <DeliveryLog
                logs={payload.logs ?? []}
                totalMatching={payload.totalMatching ?? 0}
                displayLimit={payload.displayLimit ?? 200}
                truncated={payload.truncated ?? false}
                webhooksGuideUrl={payload.urls?.webhooksGuide}
                nowMs={nowMs}
            />

            <div className="gcw-bottom-grid">
                <SecretCard secret={payload.secret} webhooksGuideUrl={payload.urls?.webhooksGuide} />
                <HelpCard groups={payload.eventTypeGroups ?? []} webhooksGuideUrl={payload.urls?.webhooksGuide} />
            </div>
        </div>
    );
}
