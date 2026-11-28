import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Download, Inbox, RefreshCw } from 'lucide-react';
import EnquiryDrawer from './EnquiryDrawer';
import { BulkBar, EnquiriesTable, ErrorState, FiltersBar, StatGrid, Toast } from './parts';

const EMPTY_FILTERS = {
    search: '',
    status: '',
    topic: '',
    priority: '',
    assignee: '',
    from: '',
    to: '',
    page: 1,
    perPage: 15,
};

/** Turns "/admin/enquiries/0/reply" into "/admin/enquiries/42/reply". */
export const withId = (template, id) => String(template || '').replace(/\/0(\/|$)/, `/${id}$1`);

const csrfFrom = (payload) =>
    payload?.csrf || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

const queryString = (filters) => {
    const params = new URLSearchParams();

    Object.entries(filters).forEach(([key, value]) => {
        if (value === '' || value === null || value === undefined) {
            return;
        }

        // Defaults stay out of the address bar.
        if (key === 'page' && Number(value) === 1) {
            return;
        }

        if (key === 'perPage' && Number(value) === EMPTY_FILTERS.perPage) {
            return;
        }

        params.set(key === 'perPage' ? 'per_page' : key, String(value));
    });

    return params.toString();
};

export default function EnquiriesApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [filters, setFilters] = useState({ ...EMPTY_FILTERS, ...(initialPayload?.filters || {}) });
    const [isLoading, setIsLoading] = useState(false);
    const [error, setError] = useState('');
    const [selected, setSelected] = useState(() => new Set());
    const [activeId, setActiveId] = useState('');
    const [detail, setDetail] = useState(null);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detailError, setDetailError] = useState('');
    const [toast, setToast] = useState(null);
    const requestRef = useRef(0);
    const detailRequestRef = useRef(0);
    const toastTimerRef = useRef(null);

    const urls = payload?.urls || {};
    const options = payload?.options || {};
    const enquiries = payload?.enquiries || [];

    const flash = useCallback((message, tone = 'good') => {
        if (toastTimerRef.current) {
            window.clearTimeout(toastTimerRef.current);
        }

        setToast({ message, tone });
        toastTimerRef.current = window.setTimeout(() => setToast(null), 4500);
    }, []);

    useEffect(
        () => () => {
            if (toastTimerRef.current) {
                window.clearTimeout(toastTimerRef.current);
            }
        },
        [],
    );

    const send = useCallback(
        async (url, method, body) => {
            const response = await fetch(url, {
                method,
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': csrfFrom(payload),
                },
                body: body === undefined ? undefined : JSON.stringify(body),
            });

            const data = await response.json().catch(() => ({}));

            if (!response.ok) {
                throw new Error(data.message || `Request failed (${response.status}).`);
            }

            return data;
        },
        [payload],
    );

    const load = useCallback(
        async (nextFilters) => {
            const ticket = ++requestRef.current;
            setIsLoading(true);
            setError('');

            const query = queryString(nextFilters);
            const url = query === '' ? urls.data : `${urls.data}?${query}`;

            try {
                const response = await fetch(url, {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });

                if (!response.ok) {
                    throw new Error(`Could not load enquiries (${response.status}).`);
                }

                const data = await response.json();

                if (ticket !== requestRef.current) {
                    return;
                }

                setPayload(data);
                setFilters({ ...EMPTY_FILTERS, ...(data.filters || {}) });

                const indexUrl = data.urls?.index || urls.index || window.location.pathname;
                window.history.replaceState({}, '', query === '' ? indexUrl : `${indexUrl}?${query}`);
            } catch (loadError) {
                if (ticket === requestRef.current) {
                    setError(loadError.message);
                }
            } finally {
                if (ticket === requestRef.current) {
                    setIsLoading(false);
                }
            }
        },
        [urls.data, urls.index],
    );

    const applyFilters = useCallback(
        (patch) => {
            const next = { ...filters, ...patch };

            if (!Object.prototype.hasOwnProperty.call(patch, 'page')) {
                next.page = 1;
            }

            setFilters(next);
            setSelected(new Set());
            void load(next);
        },
        [filters, load],
    );

    const refresh = useCallback(() => load(filters), [filters, load]);

    const openEnquiry = useCallback(
        async (id) => {
            // Clicking a second row before the first has answered must not let
            // the slower response paint over the row the admin actually wants.
            const ticket = ++detailRequestRef.current;

            setActiveId(id);
            setDetail(null);
            setDetailError('');
            setDetailLoading(true);

            try {
                const response = await fetch(withId(urls.detail, id), {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });

                if (!response.ok) {
                    throw new Error(`Could not open this enquiry (${response.status}).`);
                }

                const data = await response.json();

                if (ticket === detailRequestRef.current) {
                    setDetail(data);
                }
            } catch (openError) {
                if (ticket === detailRequestRef.current) {
                    setDetailError(openError.message);
                }
            } finally {
                if (ticket === detailRequestRef.current) {
                    setDetailLoading(false);
                }
            }
        },
        [urls.detail],
    );

    const closeDrawer = useCallback(() => {
        setActiveId('');
        setDetail(null);
        setDetailError('');
    }, []);

    const sendReply = useCallback(
        async (body, internal) => {
            const data = await send(withId(urls.reply, activeId), 'POST', { message: body, internal });

            if (data.payload) {
                setDetail(data.payload);
            }

            flash(data.message, data.emailed === false && !internal ? 'bad' : 'good');
            void load(filters);
        },
        [activeId, filters, flash, load, send, urls.reply],
    );

    const updateEnquiry = useCallback(
        async (patch) => {
            const data = await send(withId(urls.update, activeId), 'PATCH', patch);

            if (data.payload) {
                setDetail(data.payload);
            }

            flash(data.message);
            void load(filters);
        },
        [activeId, filters, flash, load, send, urls.update],
    );

    const bulkUpdate = useCallback(
        async (patch) => {
            const ids = [...selected].map((id) => Number(id));

            if (ids.length === 0) {
                return;
            }

            try {
                const data = await send(urls.bulk, 'POST', { ids, ...patch });
                flash(data.message);
                setSelected(new Set());
                void load(filters);
            } catch (bulkError) {
                flash(bulkError.message, 'bad');
            }
        },
        [filters, flash, load, selected, send, urls.bulk],
    );

    const toggleRow = useCallback((id) => {
        setSelected((current) => {
            const next = new Set(current);

            if (next.has(id)) {
                next.delete(id);
            } else {
                next.add(id);
            }

            return next;
        });
    }, []);

    const toggleAll = useCallback(() => {
        setSelected((current) =>
            current.size === enquiries.length ? new Set() : new Set(enquiries.map((row) => row.id)),
        );
    }, [enquiries]);

    const exportUrl = useMemo(() => {
        const query = queryString({ ...filters, page: 1 });

        return query === '' ? urls.export : `${urls.export}?${query}`;
    }, [filters, urls.export]);

    const hasFilters = useMemo(
        () =>
            ['search', 'status', 'topic', 'priority', 'assignee', 'from', 'to'].some(
                (key) => (filters[key] ?? '') !== '',
            ),
        [filters],
    );

    if (!payload) {
        return (
            <div className="admin-enquiries">
                <ErrorState message="The enquiries page could not read its data. Reload the page to try again." />
            </div>
        );
    }

    return (
        <div className="admin-enquiries" data-loading={isLoading ? 'true' : 'false'}>
            <header className="aeq-header">
                <div>
                    <h1>{payload.meta?.title || 'Enquiries'}</h1>
                    <p>{payload.meta?.subtitle}</p>
                </div>
                <div className="aeq-header-actions">
                    <a className="aeq-btn aeq-btn-ghost" href={urls.contactPage} target="_blank" rel="noreferrer">
                        <Inbox size={16} aria-hidden="true" />
                        View contact page
                    </a>
                    <a className="aeq-btn aeq-btn-ghost" href={exportUrl}>
                        <Download size={16} aria-hidden="true" />
                        Export CSV
                    </a>
                    <button type="button" className="aeq-btn aeq-btn-primary" onClick={refresh} disabled={isLoading}>
                        <RefreshCw size={16} aria-hidden="true" className={isLoading ? 'aeq-spin' : undefined} />
                        Refresh
                    </button>
                </div>
            </header>

            {error !== '' && <ErrorState message={error} onRetry={refresh} />}

            <StatGrid stats={payload.stats || []} />

            <FiltersBar
                filters={filters}
                options={options}
                hasFilters={hasFilters}
                onApply={applyFilters}
                onReset={() => applyFilters({ ...EMPTY_FILTERS, perPage: filters.perPage })}
            />

            <BulkBar
                count={selected.size}
                assignees={options.assignees || []}
                onClear={() => setSelected(new Set())}
                onStatus={(status) => bulkUpdate({ status })}
                onAssign={(assignedUserId) => bulkUpdate({ assigned_user_id: assignedUserId })}
            />

            <EnquiriesTable
                enquiries={enquiries}
                pagination={payload.pagination || {}}
                perPageOptions={options.perPage || [15, 25, 50, 100]}
                selected={selected}
                activeId={activeId}
                isLoading={isLoading}
                hasFilters={hasFilters}
                onToggleRow={toggleRow}
                onToggleAll={toggleAll}
                onOpen={openEnquiry}
                onPage={(page) => applyFilters({ page })}
                onPerPage={(perPage) => applyFilters({ perPage, page: 1 })}
                onResetFilters={() => applyFilters({ ...EMPTY_FILTERS, perPage: filters.perPage })}
            />

            <EnquiryDrawer
                open={activeId !== ''}
                detail={detail}
                loading={detailLoading}
                error={detailError}
                options={options}
                onClose={closeDrawer}
                onReply={sendReply}
                onUpdate={updateEnquiry}
            />

            <Toast toast={toast} onDismiss={() => setToast(null)} />
        </div>
    );
}
