import React, { useCallback, useEffect, useRef, useState } from 'react';
import { AlertCircle, CheckCircle2, MessageCircle, RefreshCw } from 'lucide-react';
import Kpis from './components/Kpis';
import FiltersBar from './components/FiltersBar';
import CasesTable from './components/CasesTable';
import ReplyModal from './components/ReplyModal';

const EMPTY_FILTERS = {
    search: '',
    status: '',
    priority: '',
    category: '',
    staff: '',
    from: '',
    to: '',
    unread: '',
    needs_reply: '',
    per_page: 10,
};

const filterParams = (filters, page = 1) => {
    const params = {};
    Object.entries(filters).forEach(([key, value]) => {
        if (key === 'per_page') {
            if (Number(value) !== EMPTY_FILTERS.per_page) {
                params.per_page = value;
            }
            return;
        }
        if (value !== '' && value != null) {
            params[key] = value;
        }
    });
    if (page > 1) {
        params.page = page;
    }

    return params;
};

/**
 * The gym-staff member support inbox (/gym/support/members). The payload
 * arrives with the blade view; every filter or page change fetches a fresh
 * one from /gym/support/members/data so the list always shows live cases.
 */
export default function MemberSupportApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [filters, setFilters] = useState({ ...EMPTY_FILTERS, ...(initialPayload?.filters ?? {}) });
    const [loading, setLoading] = useState(false);
    const [replyCase, setReplyCase] = useState(null);
    const [selected, setSelected] = useState([]);
    const [acting, setActing] = useState(false);
    const [toast, setToast] = useState(null);
    const requestRef = useRef(0);
    const toastTimer = useRef(null);
    const searchTimer = useRef(null);

    useEffect(() => () => {
        clearTimeout(toastTimer.current);
        clearTimeout(searchTimer.current);
    }, []);

    const showToast = useCallback((message, tone = 'ok') => {
        clearTimeout(toastTimer.current);
        setToast({ message, tone });
        toastTimer.current = setTimeout(() => setToast(null), 4500);
    }, []);

    const load = useCallback(async (params) => {
        const query = new URLSearchParams(params);
        const id = ++requestRef.current;
        setLoading(true);

        try {
            const response = await fetch(`${payload.routes.data}?${query.toString()}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error('The cases could not be loaded.');
            }

            const next = await response.json();

            if (id === requestRef.current) {
                setPayload(next);
                setSelected([]);
                const search = query.toString();
                window.history.replaceState(null, '', `${window.location.pathname}${search ? `?${search}` : ''}`);
            }
        } catch (error) {
            if (id === requestRef.current) {
                showToast(error.message || 'The cases could not be loaded.', 'error');
            }
        } finally {
            if (id === requestRef.current) {
                setLoading(false);
            }
        }
    }, [payload?.routes?.data, showToast]);

    if (!payload) {
        return (
            <div className="reports-overview support-center member-support">
                <section className="ro-card">
                    <h1 className="ro-card-title">Member Support</h1>
                    <p className="ro-card-sub">The page data failed to load. Refresh to try again.</p>
                </section>
            </div>
        );
    }

    const applyFilters = (next, { debounceSearch = false } = {}) => {
        setFilters(next);
        clearTimeout(searchTimer.current);

        if (debounceSearch) {
            searchTimer.current = setTimeout(() => load(filterParams(next)), 400);
        } else {
            load(filterParams(next));
        }
    };

    const clearFilters = () => applyFilters({ ...EMPTY_FILTERS, per_page: filters.per_page });

    const goToPage = (page) => load(filterParams(filters, page));

    const setPerPage = (perPage) => applyFilters({ ...filters, per_page: perPage });

    const refresh = () => load(filterParams(filters, payload.pagination.current_page));

    const hasActiveFilters = Object.entries(filters)
        .some(([key, value]) => key !== 'per_page' && value !== '' && value != null);

    const postAction = async (url) => {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': payload.csrf,
            },
            credentials: 'same-origin',
        });

        if (!response.ok) {
            const body = await response.json().catch(() => ({}));
            throw new Error(body.message || 'The case could not be updated.');
        }

        return response.json();
    };

    const runCaseAction = async (url, fallbackMessage) => {
        setActing(true);
        try {
            const body = await postAction(url);
            showToast(body.message || fallbackMessage);
        } catch (error) {
            showToast(error.message || 'The case could not be updated.', 'error');
        } finally {
            setActing(false);
            refresh();
        }
    };

    const resolveSelected = async () => {
        const targets = payload.cases.filter(
            (item) => selected.includes(item.id) && !item.is_closed,
        );

        if (targets.length === 0) {
            return;
        }

        setActing(true);
        try {
            const results = await Promise.allSettled(
                targets.map((item) => postAction(item.urls.close)),
            );
            const failed = results.filter((result) => result.status === 'rejected').length;

            if (failed === 0) {
                showToast(targets.length === 1
                    ? 'The case has been resolved.'
                    : `${targets.length} cases have been resolved.`);
            } else {
                showToast(`${failed} of ${targets.length} cases could not be resolved.`, 'error');
            }
        } finally {
            setActing(false);
            refresh();
        }
    };

    return (
        <div className="reports-overview support-center member-support">
            <header className="ro-head st-head">
                <span className="ro-head-icon" aria-hidden="true">
                    <MessageCircle size={19} />
                </span>
                <div>
                    <h1>{payload.meta.title}</h1>
                    <p className="ro-page-sub">{payload.meta.subtitle}</p>
                </div>
                <div className="st-head-actions">
                    <button
                        type="button"
                        className="ro-icon-button"
                        title="Refresh the cases"
                        aria-label="Refresh the cases"
                        onClick={refresh}
                    >
                        <RefreshCw size={14} className={loading ? 'animate-spin' : undefined} />
                    </button>
                </div>
            </header>

            <div className={`ro-body${loading ? ' is-loading' : ''}`} aria-busy={loading}>
                <Kpis stats={payload.stats} />

                <FiltersBar
                    filters={filters}
                    options={payload.filter_options}
                    hasActiveFilters={hasActiveFilters}
                    onChange={applyFilters}
                    onClear={clearFilters}
                />

                <CasesTable
                    cases={payload.cases}
                    pagination={payload.pagination}
                    perPageOptions={payload.filter_options.per_page}
                    hasActiveFilters={hasActiveFilters}
                    selected={selected}
                    acting={acting}
                    onSelect={setSelected}
                    onClearFilters={clearFilters}
                    onReply={(item) => setReplyCase(item)}
                    onResolve={(item) => runCaseAction(item.urls.close, 'The case has been resolved.')}
                    onReopen={(item) => runCaseAction(item.urls.reopen, 'The case has been reopened.')}
                    onResolveSelected={resolveSelected}
                    onPage={goToPage}
                    onPerPage={setPerPage}
                />
            </div>

            <ReplyModal
                supportCase={replyCase}
                csrf={payload.csrf}
                onClose={() => setReplyCase(null)}
                onSent={(message) => {
                    setReplyCase(null);
                    showToast(message);
                    refresh();
                }}
            />

            {toast && (
                <div className={`ro-toast${toast.tone === 'error' ? ' is-error' : ''}`} role="status">
                    {toast.tone === 'error'
                        ? <AlertCircle size={16} className="is-bad" />
                        : <CheckCircle2 size={16} className="is-ok" />}
                    {toast.message}
                </div>
            )}
        </div>
    );
}
