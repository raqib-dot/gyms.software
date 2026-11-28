import React, { useCallback, useEffect, useRef, useState } from 'react';
import { AlertCircle, CheckCircle2, LifeBuoy, Plus, RefreshCw } from 'lucide-react';
import Kpis from './components/Kpis';
import FiltersBar from './components/FiltersBar';
import TicketsTable from './components/TicketsTable';
import ReplyModal from './components/ReplyModal';

const EMPTY_FILTERS = { search: '', status: '', priority: '', category: '', from: '', to: '' };

const filterParams = (filters, page = 1) => {
    const params = {};
    Object.entries(filters).forEach(([key, value]) => {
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
 * The gym-owner support tickets page (/support-tickets). The payload arrives
 * with the blade view; every filter or page change fetches a fresh one from
 * /support-tickets/data so the table always shows live tickets.
 */
export default function SupportTicketsApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [filters, setFilters] = useState(initialPayload?.filters ?? EMPTY_FILTERS);
    const [loading, setLoading] = useState(false);
    const [replyTicket, setReplyTicket] = useState(null);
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
                throw new Error('The tickets could not be loaded.');
            }

            const next = await response.json();

            if (id === requestRef.current) {
                setPayload(next);
                const search = query.toString();
                window.history.replaceState(null, '', `${window.location.pathname}${search ? `?${search}` : ''}`);
            }
        } catch (error) {
            if (id === requestRef.current) {
                showToast(error.message || 'The tickets could not be loaded.', 'error');
            }
        } finally {
            if (id === requestRef.current) {
                setLoading(false);
            }
        }
    }, [payload?.routes?.data, showToast]);

    if (!payload) {
        return (
            <div className="reports-overview support-center">
                <section className="ro-card">
                    <h1 className="ro-card-title">Support Center</h1>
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

    const clearFilters = () => applyFilters(EMPTY_FILTERS);

    const goToPage = (page) => load(filterParams(filters, page));

    const hasActiveFilters = Object.values(filters).some((value) => value !== '' && value != null);

    return (
        <div className="reports-overview support-center">
            <header className="ro-head st-head">
                <span className="ro-head-icon" aria-hidden="true">
                    <LifeBuoy size={19} />
                </span>
                <div>
                    <h1>{payload.meta.title}</h1>
                    <p className="ro-page-sub">{payload.meta.subtitle}</p>
                </div>
                <div className="st-head-actions">
                    <button
                        type="button"
                        className="ro-icon-button"
                        title="Refresh the tickets"
                        aria-label="Refresh the tickets"
                        onClick={() => load(filterParams(filters, payload.pagination.current_page))}
                    >
                        <RefreshCw size={14} className={loading ? 'animate-spin' : undefined} />
                    </button>
                    <a className="ro-button is-primary" href={payload.routes.create}>
                        <Plus size={14} />
                        New Ticket
                    </a>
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

                <TicketsTable
                    tickets={payload.tickets}
                    pagination={payload.pagination}
                    hasActiveFilters={hasActiveFilters}
                    createUrl={payload.routes.create}
                    onClearFilters={clearFilters}
                    onReply={(ticket) => setReplyTicket(ticket)}
                    onPage={goToPage}
                />
            </div>

            <ReplyModal
                ticket={replyTicket}
                csrf={payload.csrf}
                onClose={() => setReplyTicket(null)}
                onSent={(message) => {
                    setReplyTicket(null);
                    showToast(message);
                    load(filterParams(filters, payload.pagination.current_page));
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
