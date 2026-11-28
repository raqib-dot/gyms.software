import React, { useCallback, useEffect, useRef, useState } from 'react';
import HeaderBar from './components/HeaderBar';
import StatCards from './components/StatCards';
import QueueHealth from './components/QueueHealth';
import FiltersBar from './components/FiltersBar';
import JobsTable from './components/JobsTable';
import PendingLogsCard from './components/PendingLogsCard';
import FailedJobsCard from './components/FailedJobsCard';

const FILTER_FIELDS = ['search', 'queue', 'state', 'per_page', 'date_from', 'date_to'];

const DEFAULT_FILTERS = {
    search: '',
    queue: '',
    state: '',
    per_page: '25',
    date_from: '',
    date_to: '',
};

const buildQuery = (filters, page) => {
    const params = new URLSearchParams();

    FILTER_FIELDS.forEach((field) => {
        const value = String(filters[field] ?? '').trim();
        if (value !== '' && !(field === 'per_page' && value === '25')) {
            params.set(field, value);
        }
    });

    if (page > 1) {
        params.set('page', String(page));
    }

    return params.toString();
};

export default function MailQueueApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [form, setForm] = useState(() => ({ ...DEFAULT_FILTERS, ...(initialPayload?.filters ?? {}) }));
    const [loading, setLoading] = useState(false);
    const [runningWorker, setRunningWorker] = useState(false);
    const [toast, setToast] = useState(null);
    const abortRef = useRef(null);
    const toastTimerRef = useRef(null);

    const urls = payload?.urls ?? initialPayload?.urls ?? {};
    const csrf = payload?.csrf ?? initialPayload?.csrf ?? '';

    const showToast = useCallback((tone, message) => {
        window.clearTimeout(toastTimerRef.current);
        setToast({ tone, message });
        toastTimerRef.current = window.setTimeout(() => setToast(null), 6000);
    }, []);

    useEffect(() => () => window.clearTimeout(toastTimerRef.current), []);

    const fetchData = useCallback(async (filters, page) => {
        if (!urls.data) {
            return;
        }
        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;
        setLoading(true);

        const query = buildQuery(filters, page);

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
                console.error('Mail queue refresh failed.', fetchError);
                showToast('error', 'Could not refresh the mail queue. Showing the last loaded data.');
            }
        } finally {
            if (abortRef.current === controller) {
                setLoading(false);
            }
        }
    }, [urls.data, urls.index, showToast]);

    const postJson = useCallback(async (url, method = 'POST') => {
        const response = await fetch(url, {
            method,
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrf,
            },
            body: JSON.stringify({}),
        });

        let data = null;
        try {
            data = await response.json();
        } catch {
            // Non-JSON error body; fall through with status only.
        }

        return { ok: response.ok, data };
    }, [csrf]);

    const applyFilters = useCallback((nextForm) => {
        fetchData(nextForm, 1);
    }, [fetchData]);

    const resetFilters = useCallback(() => {
        setForm(DEFAULT_FILTERS);
        fetchData(DEFAULT_FILTERS, 1);
    }, [fetchData]);

    const changePage = useCallback((page) => {
        fetchData(form, page);
    }, [form, fetchData]);

    const refresh = useCallback(() => {
        fetchData(form, payload?.jobsPagination?.page ?? 1);
    }, [fetchData, form, payload?.jobsPagination?.page]);

    const runWorker = useCallback(async () => {
        if (!urls.runWorker || runningWorker) {
            return;
        }
        setRunningWorker(true);
        try {
            const { ok, data } = await postJson(urls.runWorker);
            if (data?.payload) {
                setPayload(data.payload);
            }
            showToast(ok ? 'success' : 'error', data?.message ?? (ok ? 'Worker pass finished.' : 'Running the queue worker failed.'));
        } catch (error) {
            console.error('Queue worker run failed.', error);
            showToast('error', 'Running the queue worker failed.');
        } finally {
            setRunningWorker(false);
        }
    }, [urls.runWorker, runningWorker, postJson, showToast]);

    const jobAction = useCallback(async (job, action) => {
        if (!urls.releaseJobBase) {
            return;
        }
        if (action === 'delete' && !window.confirm(`Delete queued job #${job.id} (${job.name})? The email will not be sent.`)) {
            return;
        }

        const url = action === 'delete'
            ? `${urls.releaseJobBase}${job.id}`
            : `${urls.releaseJobBase}${job.id}/release`;

        try {
            const { ok, data } = await postJson(url, action === 'delete' ? 'DELETE' : 'POST');
            if (data?.payload) {
                setPayload(data.payload);
            }
            showToast(ok ? 'success' : 'error', data?.message ?? (ok ? 'Done.' : 'The job action failed.'));
        } catch (error) {
            console.error('Mail queue job action failed.', error);
            showToast('error', 'The job action failed.');
        }
    }, [urls.releaseJobBase, postJson, showToast]);

    if (!payload) {
        return (
            <div className="admin-mail-queue">
                <section className="amq-card amq-panel">
                    <h2>Mail Queue</h2>
                    <p className="amq-subtle">The page data could not be loaded. Refresh the page to try again.</p>
                </section>
            </div>
        );
    }

    return (
        <div className={`admin-mail-queue${loading ? ' is-loading' : ''}`}>
            <HeaderBar
                urls={urls}
                loading={loading}
                runningWorker={runningWorker}
                onRefresh={refresh}
                onRunWorker={runWorker}
            />

            {toast ? (
                <div className={`amq-toast is-${toast.tone}`} role="status">{toast.message}</div>
            ) : null}

            <StatCards stats={payload.stats} health={payload.health} />

            <div className="amq-body">
                <QueueHealth health={payload.health} workerSettingsUrl={urls.workerSettings} />

                <div className="amq-main">
                    <FiltersBar
                        form={form}
                        onChange={setForm}
                        options={payload.options ?? {}}
                        applying={loading}
                        onApply={applyFilters}
                        onReset={resetFilters}
                    />

                    <JobsTable
                        jobs={payload.jobs ?? []}
                        pagination={payload.jobsPagination ?? { page: 1, lastPage: 1, total: 0, from: 0, to: 0 }}
                        onPage={changePage}
                        onJobAction={jobAction}
                    />
                </div>
            </div>

            <div className="amq-bottom">
                <PendingLogsCard pendingLogs={payload.pendingLogs} viewAllUrl={urls.pendingLogs} />
                <FailedJobsCard failedJobs={payload.failedJobs} viewAllUrl={urls.failedLogs} />
            </div>
        </div>
    );
}
