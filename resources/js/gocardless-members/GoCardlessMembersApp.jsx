import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { ArrowLeft, CircleCheck, TriangleAlert } from 'lucide-react';

import StatCards from './components/StatCards';
import Toolbar from './components/Toolbar';
import MembersTable from './components/MembersTable';
import SummaryFooter from './components/SummaryFooter';

const queryToParams = (query) => {
    const params = new URLSearchParams();

    if (query.filter) params.set('filter', query.filter);
    if (query.search) params.set('search', query.search);
    if (query.from) params.set('from', query.from);
    if (query.to) params.set('to', query.to);
    if (query.statuses?.length) params.set('statuses', query.statuses.join(','));
    if (query.sort) {
        params.set('sort', query.sort);
        params.set('dir', query.dir === 'desc' ? 'desc' : 'asc');
    }
    if (query.page > 1) params.set('page', String(query.page));

    return params;
};

export default function GoCardlessMembersApp({ payload: initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [query, setQuery] = useState(initialPayload?.query ?? {
        filter: '', search: '', from: null, to: null, statuses: [], sort: '', dir: 'asc', page: 1,
    });
    const [loading, setLoading] = useState(false);
    const [flash, setFlash] = useState(null);
    const flashTimer = useRef(null);
    const requestId = useRef(0);

    const showFlash = useCallback((tone, message) => {
        setFlash({ tone, message });
        window.clearTimeout(flashTimer.current);
        flashTimer.current = window.setTimeout(() => setFlash(null), 6000);
    }, []);

    const fetchData = useCallback(async (nextQuery) => {
        const id = requestId.current + 1;
        requestId.current = id;
        setLoading(true);

        const params = queryToParams(nextQuery);

        try {
            const response = await fetch(`${payload.routes.data}?${params.toString()}`, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error('The member list could not be refreshed. Try again.');
            }

            const data = await response.json();

            if (requestId.current === id && data.payload) {
                setPayload(data.payload);
                const url = params.toString()
                    ? `${window.location.pathname}?${params.toString()}`
                    : window.location.pathname;
                window.history.replaceState(null, '', url);
            }
        } catch (error) {
            if (requestId.current === id) {
                showFlash('bad', error.message);
            }
        } finally {
            if (requestId.current === id) {
                setLoading(false);
            }
        }
    }, [payload?.routes?.data, showFlash]);

    const apply = useCallback((changes) => {
        setQuery((current) => {
            const next = { ...current, ...changes };
            fetchData(next);
            return next;
        });
    }, [fetchData]);

    // Debounced search so we do not hit the server on every keystroke.
    const [searchText, setSearchText] = useState(query.search ?? '');
    const searchBooted = useRef(false);

    useEffect(() => {
        if (!searchBooted.current) {
            searchBooted.current = true;
            return undefined;
        }

        const timer = window.setTimeout(() => {
            apply({ search: searchText.trim(), page: 1 });
        }, 400);

        return () => window.clearTimeout(timer);
    }, [searchText]); // eslint-disable-line react-hooks/exhaustive-deps

    const retryPayment = useCallback(async (row) => {
        try {
            const response = await fetch(row.action.retry_url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': payload?.csrf ?? '',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                body: '{}',
            });

            let data = {};
            try {
                data = await response.json();
            } catch {
                // Non-JSON error page; the generic message below covers it.
            }

            if (!response.ok) {
                throw new Error(data.message ?? 'Unable to retry this payment right now.');
            }

            showFlash('good', data.message ?? 'Payment collected.');
            fetchData(query);
            return true;
        } catch (error) {
            showFlash('bad', error.message);
            return false;
        }
    }, [payload?.csrf, fetchData, query, showFlash]);

    const exportUrl = useMemo(() => {
        if (!payload?.routes?.export) {
            return null;
        }

        const params = queryToParams({ ...query, page: 1 });
        const suffix = params.toString();

        return suffix ? `${payload.routes.export}?${suffix}` : payload.routes.export;
    }, [payload?.routes?.export, query]);

    if (!payload) {
        return (
            <div className="gcm">
                <div className="gcm-banner" data-tone="bad">
                    <TriangleAlert size={15} aria-hidden="true" />
                    This page could not load its data. Refresh to try again.
                </div>
            </div>
        );
    }

    return (
        <div className="gcm">
            <header className="gcm-page-head">
                <div>
                    <h1>GoCardless members</h1>
                    <p className="gcm-page-sub">
                        Review live Direct Debit mandate state, next billing dates, and members who need a manual follow-up.
                    </p>
                </div>
                <a className="gcm-button" href={payload.routes.back}>
                    <ArrowLeft size={14} aria-hidden="true" />
                    Back to payments
                </a>
            </header>

            {!payload.meta.storage_ready && (
                <div className="gcm-banner" data-tone="warn">
                    <TriangleAlert size={15} aria-hidden="true" />
                    <span>
                        <strong>GoCardless billing records are not available on this gym database yet.</strong>
                        {' '}Run the latest tenant billing migrations to load member billing profiles.
                    </span>
                </div>
            )}

            {flash && (
                <div className="gcm-banner" data-tone={flash.tone} role="status">
                    {flash.tone === 'good'
                        ? <CircleCheck size={15} aria-hidden="true" />
                        : <TriangleAlert size={15} aria-hidden="true" />}
                    {flash.message}
                </div>
            )}

            {payload.stats.length > 0 && <StatCards stats={payload.stats} />}

            <div className="gcm-panel">
                <Toolbar
                    tabs={payload.tabs}
                    query={query}
                    searchText={searchText}
                    onSearchText={setSearchText}
                    onApply={apply}
                    exportUrl={exportUrl}
                    onRefresh={() => {
                        fetchData(query);
                        showFlash('good', 'Refreshed. Mandate states re-sync with GoCardless on every load.');
                    }}
                />

                <MembersTable
                    rows={payload.rows}
                    query={query}
                    loading={loading}
                    onSort={(column) => apply({
                        sort: column,
                        dir: query.sort === column && query.dir === 'asc' ? 'desc' : 'asc',
                        page: 1,
                    })}
                    onRetry={retryPayment}
                />

                {payload.pagination.total > 0 && (
                    <div className="gcm-pager">
                        <span>
                            Showing {payload.pagination.from}–{payload.pagination.to} of {payload.pagination.total} members
                        </span>
                        <div className="gcm-pager-buttons">
                            <button
                                type="button"
                                className="gcm-button"
                                disabled={loading || payload.pagination.page <= 1}
                                onClick={() => apply({ page: query.page - 1 })}
                            >
                                Previous
                            </button>
                            <button
                                type="button"
                                className="gcm-button"
                                disabled={loading || payload.pagination.page >= payload.pagination.last_page}
                                onClick={() => apply({ page: query.page + 1 })}
                            >
                                Next
                            </button>
                        </div>
                    </div>
                )}
            </div>

            <SummaryFooter
                stats={payload.stats}
                tabs={payload.tabs}
                syncedAt={payload.meta.synced_at}
                onOpenTab={(key) => apply({ filter: key, page: 1 })}
            />
        </div>
    );
}
