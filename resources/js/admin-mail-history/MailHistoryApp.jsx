import React, { useCallback, useMemo, useRef, useState } from 'react';
import HeaderBar from './components/HeaderBar';
import StatCards from './components/StatCards';
import FiltersPanel from './components/FiltersPanel';
import LogsTable from './components/LogsTable';

const FILTER_FIELDS = [
    'search', 'status', 'email_type', 'source_type', 'gym_id',
    'recipient_email', 'sender_email', 'date_from', 'date_to', 'per_page',
];

const DEFAULT_FILTERS = {
    search: '',
    status: '',
    email_type: '',
    source_type: '',
    gym_id: '',
    recipient_email: '',
    sender_email: '',
    date_from: '',
    date_to: '',
    per_page: '50',
};

const buildQuery = (filters, sort, page) => {
    const params = new URLSearchParams();

    FILTER_FIELDS.forEach((field) => {
        const value = String(filters[field] ?? '').trim();
        if (value !== '' && !(field === 'per_page' && value === '50')) {
            params.set(field, value);
        }
    });

    if (sort.key !== 'when' || sort.dir !== 'desc') {
        params.set('sort', sort.key);
        params.set('dir', sort.dir);
    }

    if (page > 1) {
        params.set('page', String(page));
    }

    return params.toString();
};

export default function MailHistoryApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [form, setForm] = useState(() => ({ ...DEFAULT_FILTERS, ...(initialPayload?.filters ?? {}) }));
    const [sort, setSort] = useState(() => initialPayload?.sort ?? { key: 'when', dir: 'desc' });
    const [filtersOpen, setFiltersOpen] = useState(true);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);
    const [notice, setNotice] = useState(null);
    const abortRef = useRef(null);

    const urls = payload?.urls ?? initialPayload?.urls ?? {};

    // Count of filters that differ from their defaults (per_page excluded).
    const activeFilterCount = useMemo(() => {
        const applied = payload?.filters ?? {};
        return FILTER_FIELDS
            .filter((field) => field !== 'per_page')
            .filter((field) => String(applied[field] ?? '').trim() !== '')
            .length;
    }, [payload?.filters]);

    const fetchData = useCallback(async (filters, sortState, page) => {
        if (!urls.data) {
            return;
        }
        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;
        setLoading(true);
        setError(null);

        const query = buildQuery(filters, sortState, page);

        try {
            const response = await fetch(`${urls.data}${query ? `?${query}` : ''}`, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            setPayload(await response.json());
            window.history.replaceState(null, '', `${urls.index}${query ? `?${query}` : ''}`);
        } catch (fetchError) {
            if (fetchError.name !== 'AbortError') {
                console.error('Email history refresh failed.', fetchError);
                setError('Could not load email history. Showing the last loaded data.');
            }
        } finally {
            if (abortRef.current === controller) {
                setLoading(false);
            }
        }
    }, [urls.data, urls.index]);

    const applyFilters = useCallback((nextForm) => {
        fetchData(nextForm, sort, 1);
    }, [fetchData, sort]);

    const resetFilters = useCallback(() => {
        setForm(DEFAULT_FILTERS);
        setSort({ key: 'when', dir: 'desc' });
        fetchData(DEFAULT_FILTERS, { key: 'when', dir: 'desc' }, 1);
    }, [fetchData]);

    const changeSort = useCallback((key) => {
        const next = sort.key === key
            ? { key, dir: sort.dir === 'desc' ? 'asc' : 'desc' }
            : { key, dir: 'desc' };
        setSort(next);
        fetchData(form, next, 1);
    }, [sort, form, fetchData]);

    const changePage = useCallback((page) => {
        fetchData(form, sort, page);
    }, [form, sort, fetchData]);

    const refresh = useCallback(() => {
        fetchData(form, sort, payload?.pagination?.page ?? 1);
    }, [fetchData, form, sort, payload?.pagination?.page]);

    const exportCsv = useCallback(() => {
        if (!urls.export) {
            return;
        }
        const query = buildQuery(form, sort, 1);
        window.location.assign(`${urls.export}${query ? `?${query}` : ''}`);
    }, [urls.export, form, sort]);

    const resend = useCallback(async (row) => {
        if (!row.resendUrl || !window.confirm(`Resend "${row.subject || 'this email'}" to ${row.recipientEmail}?`)) {
            return;
        }

        let result = { success: false, message: 'Resend failed.' };
        try {
            const response = await fetch(row.resendUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': payload?.csrf ?? '',
                },
                body: JSON.stringify({}),
            });
            result = await response.json().catch(() => ({ success: false, message: `Resend failed (HTTP ${response.status}).` }));
        } catch (resendError) {
            console.error('Email resend failed.', resendError);
        }

        setNotice({ tone: result.success ? 'success' : 'error', message: result.message });
        refresh();
    }, [payload?.csrf, refresh]);

    if (!payload) {
        return (
            <div className="admin-mail-history">
                <section className="amh-card amh-panel">
                    <h2>Email History</h2>
                    <p className="amh-subtle">The page data could not be loaded. Refresh the page to try again.</p>
                </section>
            </div>
        );
    }

    return (
        <div className={`admin-mail-history${loading ? ' is-loading' : ''}`}>
            <HeaderBar
                activeFilterCount={activeFilterCount}
                filtersOpen={filtersOpen}
                onToggleFilters={() => setFiltersOpen((open) => !open)}
                loading={loading}
                onRefresh={refresh}
                onExport={exportCsv}
            />

            {error ? (
                <div className="amh-card amh-panel" role="status" style={{ borderColor: 'rgba(220,38,38,0.4)' }}>
                    <p className="amh-subtle" style={{ color: 'var(--amh-rose)' }}>{error}</p>
                </div>
            ) : null}

            {notice ? (
                <div
                    className="amh-card amh-panel"
                    role="status"
                    style={{ borderColor: notice.tone === 'success' ? 'rgba(22,163,74,0.4)' : 'rgba(220,38,38,0.4)' }}
                >
                    <p className="amh-subtle" style={{ color: notice.tone === 'success' ? 'var(--amh-green)' : 'var(--amh-rose)' }}>
                        {notice.message}
                        {' '}
                        <button type="button" className="amh-link-btn" onClick={() => setNotice(null)}>Dismiss</button>
                    </p>
                </div>
            ) : null}

            <StatCards stats={payload.stats} />

            {filtersOpen ? (
                <FiltersPanel
                    form={form}
                    onChange={setForm}
                    options={payload.options ?? {}}
                    windowStart={payload.windowStart}
                    applying={loading}
                    onApply={applyFilters}
                    onReset={resetFilters}
                />
            ) : null}

            <LogsTable
                logs={payload.logs ?? []}
                pagination={payload.pagination ?? { page: 1, lastPage: 1, total: 0, from: 0, to: 0 }}
                sort={sort}
                onSort={changeSort}
                onPage={changePage}
                onResend={resend}
            />
        </div>
    );
}
