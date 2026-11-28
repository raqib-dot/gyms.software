import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Plus } from 'lucide-react';
import '../../css/admin-system-settings.css';
import '../../css/admin-email-packages.css';
import ConfirmationModal from '../admin-system-settings/components/ConfirmationModal.jsx';
import { showToast } from '../admin-system-settings/components/ui.jsx';
import OverviewMetrics from './components/OverviewMetrics.jsx';
import PackagesWorkspace from './components/PackagesWorkspace.jsx';
import { TopPackagesCard, UsageOverviewCard } from './components/RailCards.jsx';
import {
    PackageFeaturesCard,
    ProvidersCard,
    QuickActionsCard,
    RecentActivityCard,
} from './components/BottomCards.jsx';
import PackageEditorDrawer from './components/PackageEditorDrawer.jsx';
import AssignmentsDrawer from './components/AssignmentsDrawer.jsx';
import { formatNumber } from './components/shared.jsx';
import {
    assignGym,
    cancelAssignment,
    changePackageStatus,
    createPackage,
    deletePackage,
    duplicatePackage,
    fetchAssignments,
    fetchChart,
    fetchList,
    fetchState,
    makePackageDefault,
    searchGyms,
    sendTestEmail,
    updatePackage,
} from './services/emailPackagesApi.js';

const DENSITY_STORAGE_KEY = 'epk-table-density';

const readPayload = () => {
    try {
        const node = document.getElementById('admin-email-packages-props');
        return node ? JSON.parse(node.textContent || '{}') : {};
    } catch {
        return {};
    }
};

function EmailPackagesPage({ payload }) {
    const routes = payload.routes || {};

    const [state, setState] = useState({
        metrics: payload.metrics,
        topPackages: payload.topPackages,
        providers: payload.providers,
        activity: payload.activity,
    });
    const [list, setList] = useState(payload.list || null);
    const [listLoading, setListLoading] = useState(false);
    const [chart, setChart] = useState(payload.chart || null);
    const [chartLoading, setChartLoading] = useState(false);

    const [selectedId, setSelectedId] = useState(null);
    const [density, setDensity] = useState(() => {
        try {
            return window.localStorage.getItem(DENSITY_STORAGE_KEY) === 'compact' ? 'compact' : 'comfortable';
        } catch {
            return 'comfortable';
        }
    });

    const [editorOpen, setEditorOpen] = useState(false);
    const [editorRow, setEditorRow] = useState(null);
    const [editorErrors, setEditorErrors] = useState({});
    const [saving, setSaving] = useState(false);

    const [assignmentsOpen, setAssignmentsOpen] = useState(false);
    const [assignmentsRow, setAssignmentsRow] = useState(null);
    const [assignments, setAssignments] = useState(null);
    const [assignmentsLoading, setAssignmentsLoading] = useState(false);
    const [busyId, setBusyId] = useState(null);

    const [modal, setModal] = useState(null);
    const [confirmText, setConfirmText] = useState('');
    const [modalBusy, setModalBusy] = useState(false);
    const [duplicateChoice, setDuplicateChoice] = useState('');

    const queryRef = useRef(payload.list?.filters || {});
    const listAbortRef = useRef(null);
    const searchDebounceRef = useRef(null);

    const selected = useMemo(
        () => (list?.rows || []).find((row) => row.id === selectedId) || null,
        [list, selectedId],
    );

    const refreshList = useCallback(async (partial = {}) => {
        queryRef.current = { ...queryRef.current, ...partial };
        listAbortRef.current?.abort();
        const controller = new AbortController();
        listAbortRef.current = controller;
        setListLoading(true);
        try {
            const response = await fetchList(routes.data, {
                status: queryRef.current.status,
                search: queryRef.current.search,
                quota: queryRef.current.quota,
                billing: queryRef.current.billing,
                assigned: queryRef.current.assigned,
                sort: queryRef.current.sort,
                direction: queryRef.current.direction,
                page: queryRef.current.page,
                per_page: queryRef.current.per_page ?? queryRef.current.perPage,
            }, controller.signal);
            setList(response.list);
        } catch (error) {
            if (!controller.signal.aborted) {
                showToast(error?.message || 'Could not load packages.', 'error');
            }
        } finally {
            if (listAbortRef.current === controller) {
                setListLoading(false);
            }
        }
    }, [routes.data]);

    const refreshState = useCallback(async () => {
        try {
            const fresh = await fetchState(routes.state);
            setState(fresh);
        } catch {
            // Metric refresh failures stay silent; the page keeps prior data.
        }
    }, [routes.state]);

    const refreshAll = useCallback(() => {
        void refreshList({});
        void refreshState();
    }, [refreshList, refreshState]);

    const handleQueryChange = useCallback((partial, options = {}) => {
        if (options.debounce) {
            queryRef.current = { ...queryRef.current, ...partial };
            window.clearTimeout(searchDebounceRef.current);
            searchDebounceRef.current = window.setTimeout(() => {
                void refreshList({});
            }, 300);
            return;
        }
        void refreshList(partial);
    }, [refreshList]);

    const handleRangeChange = useCallback(async (range) => {
        setChartLoading(true);
        try {
            const response = await fetchChart(routes.chart, range);
            setChart(response.chart);
        } catch (error) {
            showToast(error?.message || 'Could not load the usage chart.', 'error');
        } finally {
            setChartLoading(false);
        }
    }, [routes.chart]);

    useEffect(() => () => {
        listAbortRef.current?.abort();
        window.clearTimeout(searchDebounceRef.current);
    }, []);

    // ---------------------------------------------------------------
    // Editor
    // ---------------------------------------------------------------

    const openEditor = (row = null) => {
        setEditorRow(row);
        setEditorErrors({});
        setEditorOpen(true);
    };

    const closeEditor = (dirty) => {
        if (dirty) {
            setModal({ kind: 'discard' });
            return;
        }
        setEditorOpen(false);
        setEditorRow(null);
        setEditorErrors({});
    };

    const submitEditor = async (form, row) => {
        // High-impact edits on a package with assigned gyms get an explicit
        // confirmation before anything is sent to the backend.
        if (row && row.assignedGyms > 0) {
            const priceChanged = Number(form.price) !== Number(row.price);
            const newLimit = form.quota_type === 'unlimited' ? null : Number(form.monthly_email_limit);
            const oldLimit = row.unlimited ? null : Number(row.monthlyEmailLimit);
            const quotaReduced = newLimit !== null && (oldLimit === null || newLimit < oldLimit);
            if (priceChanged || quotaReduced) {
                setModal({ kind: 'impact', form, row, priceChanged, quotaReduced });
                return;
            }
        }
        await persistEditor(form, row);
    };

    const persistEditor = async (form, row) => {
        setSaving(true);
        setEditorErrors({});
        try {
            const response = row
                ? await updatePackage(routes.update, row.id, form)
                : await createPackage(routes.store, form);
            showToast(response?.message || 'Package saved.');
            setEditorOpen(false);
            setEditorRow(null);
            refreshAll();
        } catch (error) {
            setEditorErrors(error?.errors || {});
            showToast(error?.message || 'The package could not be saved.', 'error');
        } finally {
            setSaving(false);
        }
    };

    // ---------------------------------------------------------------
    // Assignments
    // ---------------------------------------------------------------

    const openAssignments = async (row) => {
        setAssignmentsRow(row);
        setAssignmentsOpen(true);
        setAssignments(null);
        setAssignmentsLoading(true);
        try {
            const response = await fetchAssignments(routes.assignments, row.id);
            setAssignments(response.assignments);
        } catch (error) {
            showToast(error?.message || 'Could not load assignments.', 'error');
            setAssignments([]);
        } finally {
            setAssignmentsLoading(false);
        }
    };

    const handleAssign = async (gym) => {
        setBusyId(`gym-${gym.id}`);
        try {
            const response = await assignGym(routes.assign, assignmentsRow.id, gym.id);
            showToast(response?.message || 'Package assigned.');
            await openAssignments(assignmentsRow);
            refreshAll();
        } catch (error) {
            showToast(error?.message || 'The package could not be assigned.', 'error');
        } finally {
            setBusyId(null);
        }
    };

    const handleCancelAssignment = (assignment) => {
        setModal({ kind: 'cancel-assignment', assignment });
    };

    // ---------------------------------------------------------------
    // Row actions
    // ---------------------------------------------------------------

    const STATUS_ACTION_COPY = {
        activate: (row) => `Activate "${row.name}"? It becomes assignable to gyms.`,
        deactivate: (row) => `Deactivate "${row.name}"?${row.assignedGyms > 0 ? ` ${formatNumber(row.assignedGyms)} assigned gym(s) fall back to their SaaS-package email limit.` : ''}`,
        archive: (row) => `Archive "${row.name}"?${row.assignedGyms > 0 ? ` ${formatNumber(row.assignedGyms)} assigned gym(s) fall back to their SaaS-package email limit.` : ''} Archived packages keep their history and can be reactivated.`,
        legacy: (row) => `Mark "${row.name}" as legacy? Existing gyms keep their allowance, but the package cannot be newly assigned.`,
    };

    const handleRowAction = (action, row = null) => {
        switch (action) {
            case 'create':
                openEditor(null);
                break;
            case 'edit':
                openEditor(row);
                break;
            case 'duplicate':
                setModal({ kind: 'duplicate', row });
                break;
            case 'assignments':
                void openAssignments(row);
                break;
            case 'delete':
                setConfirmText('');
                setModal({ kind: 'delete', row });
                break;
            case 'default':
                setModal({ kind: 'default', row });
                break;
            case 'activate':
            case 'deactivate':
            case 'archive':
            case 'legacy':
                setModal({ kind: 'status', row, action });
                break;
            default:
                break;
        }
    };

    // ---------------------------------------------------------------
    // Modal confirm handlers
    // ---------------------------------------------------------------

    const runModalAction = async () => {
        if (!modal) return;
        setModalBusy(true);
        try {
            if (modal.kind === 'status') {
                const response = await changePackageStatus(routes.status, modal.row.id, modal.action);
                showToast(response?.message || 'Status updated.');
            } else if (modal.kind === 'default') {
                const response = await makePackageDefault(routes.default, modal.row.id);
                showToast(response?.message || 'Default updated.');
            } else if (modal.kind === 'delete') {
                const response = await deletePackage(routes.destroy, modal.row.id, { confirm_name: confirmText });
                showToast(response?.message || 'Draft deleted.');
                if (selectedId === modal.row.id) setSelectedId(null);
            } else if (modal.kind === 'duplicate') {
                const targetId = modal.row ? modal.row.id : Number(duplicateChoice);
                if (!targetId) {
                    showToast('Choose a package to duplicate.', 'error');
                    return;
                }
                const response = await duplicatePackage(routes.duplicate, targetId);
                showToast(response?.message || 'Package duplicated.');
            } else if (modal.kind === 'test-email') {
                const response = await sendTestEmail(routes.testEmail);
                showToast(response?.message || 'Test email sent.');
            } else if (modal.kind === 'cancel-assignment') {
                const response = await cancelAssignment(routes.cancelAssignment, modal.assignment.id);
                showToast(response?.message || 'Assignment cancelled.');
                if (assignmentsRow) await openAssignments(assignmentsRow);
            } else if (modal.kind === 'impact') {
                setModal(null);
                await persistEditor(modal.form, modal.row);
                setModalBusy(false);
                return;
            } else if (modal.kind === 'discard') {
                setEditorOpen(false);
                setEditorRow(null);
                setEditorErrors({});
                setModal(null);
                setModalBusy(false);
                return;
            }
            setModal(null);
            setConfirmText('');
            setDuplicateChoice('');
            refreshAll();
        } catch (error) {
            showToast(error?.message || 'The action failed.', 'error');
        } finally {
            setModalBusy(false);
        }
    };

    const modalConfig = useMemo(() => {
        if (!modal) return null;
        switch (modal.kind) {
            case 'status':
                return {
                    title: `${modal.action === 'activate' ? 'Activate' : modal.action === 'deactivate' ? 'Deactivate' : modal.action === 'archive' ? 'Archive' : 'Mark as legacy'} package`,
                    tone: modal.action === 'activate' ? 'primary' : 'danger',
                    confirmLabel: 'Confirm',
                    body: STATUS_ACTION_COPY[modal.action]?.(modal.row),
                };
            case 'default':
                return {
                    title: 'Set default package',
                    tone: 'primary',
                    confirmLabel: 'Set Default',
                    body: `Make "${modal.row.name}" the default pre-selected package for new assignments? Any current default is replaced.`,
                };
            case 'delete':
                return {
                    title: 'Delete draft package',
                    tone: 'danger',
                    confirmLabel: 'Delete Draft',
                    confirmDisabled: confirmText !== modal.row.name,
                    body: null,
                };
            case 'duplicate':
                return {
                    title: 'Duplicate package',
                    tone: 'primary',
                    confirmLabel: 'Duplicate',
                    confirmDisabled: !modal.row && !duplicateChoice,
                    body: modal.row
                        ? `Create a draft copy of "${modal.row.name}"? Gym assignments and usage history are not copied.`
                        : null,
                };
            case 'test-email':
                return {
                    title: 'Send test email',
                    tone: 'primary',
                    confirmLabel: 'Send Test',
                    body: `A single clearly-labelled test email is sent to your own address (${payload.currentUserEmail || 'your admin email'}) through the active platform mailer. No gym quota is used.`,
                };
            case 'cancel-assignment':
                return {
                    title: 'Cancel assignment',
                    tone: 'danger',
                    confirmLabel: 'Cancel Assignment',
                    body: `Remove this package from ${modal.assignment.gymName}? The gym immediately falls back to the email limit on its SaaS package.`,
                };
            case 'impact':
                return {
                    title: 'Confirm high-impact change',
                    tone: 'danger',
                    confirmLabel: 'Apply Change',
                    body: `"${modal.row.name}" is assigned to ${formatNumber(modal.row.assignedGyms)} gym(s). `
                        + [
                            modal.priceChanged ? 'The price change applies to how this package is offered from now on; it does not rewrite past billing records.' : null,
                            modal.quotaReduced ? 'Reducing the allowance takes effect immediately for assigned gyms — sends beyond the new limit will be blocked this month.' : null,
                        ].filter(Boolean).join(' '),
                };
            case 'discard':
                return {
                    title: 'Discard unsaved changes?',
                    tone: 'danger',
                    confirmLabel: 'Discard Changes',
                    body: 'The package editor has unsaved changes. Discard them?',
                };
            default:
                return null;
        }
    }, [modal, confirmText, duplicateChoice, payload.currentUserEmail]);

    const duplicateCandidates = list?.rows || [];

    return (
        <div className={`admin-system-settings-react admin-email-packages-react ${density === 'compact' ? 'is-compact' : ''}`}>
            <div className="epk-head sys-page-head">
                <div>
                    <h1>{payload.meta?.title || 'Email Packages'}</h1>
                    <p>{payload.meta?.subtitle || ''}</p>
                </div>
                <button type="button" className="sys-button sys-button-primary" onClick={() => openEditor(null)}>
                    <Plus size={14} aria-hidden="true" /> Create Package
                </button>
            </div>

            <OverviewMetrics metrics={state.metrics} />

            <div className="epk-layout">
                <div className="epk-main">
                    <PackagesWorkspace
                        list={list}
                        loading={listLoading}
                        selectedId={selectedId}
                        density={density}
                        onDensityToggle={() => {
                            const next = density === 'compact' ? 'comfortable' : 'compact';
                            setDensity(next);
                            try {
                                window.localStorage.setItem(DENSITY_STORAGE_KEY, next);
                            } catch {
                                // Preference persistence is best-effort only.
                            }
                        }}
                        onQueryChange={handleQueryChange}
                        onSelect={(row) => setSelectedId((current) => (current === row.id ? null : row.id))}
                        onRowAction={handleRowAction}
                        onExportHref={routes.export}
                    />
                </div>
                <div className="epk-rail">
                    <UsageOverviewCard chart={chart} loading={chartLoading} onRangeChange={handleRangeChange} />
                    <TopPackagesCard topPackages={state.topPackages} emailHistoryHref={routes.emailHistory} />
                </div>
            </div>

            <div className="epk-bottom">
                <ProvidersCard providers={state.providers} emailSettingsHref={routes.emailSettings} />
                <PackageFeaturesCard selected={selected} onEdit={(row) => openEditor(row)} />
                <RecentActivityCard activity={state.activity} viewAllHref={payload.routes?.activityIndex || '/super-admin/activity'} />
                <QuickActionsCard
                    onCreate={() => openEditor(null)}
                    onTestEmail={() => setModal({ kind: 'test-email' })}
                    onDuplicatePicker={() => {
                        setDuplicateChoice('');
                        setModal({ kind: 'duplicate', row: null });
                    }}
                    exportHref={routes.export}
                    emailHistoryHref={routes.emailHistory}
                />
            </div>

            <PackageEditorDrawer
                open={editorOpen}
                row={editorRow}
                errors={editorErrors}
                saving={saving}
                onClose={closeEditor}
                onSubmit={submitEditor}
            />

            <AssignmentsDrawer
                open={assignmentsOpen}
                row={assignmentsRow}
                assignments={assignments}
                loading={assignmentsLoading}
                busyId={busyId}
                onClose={() => {
                    setAssignmentsOpen(false);
                    setAssignmentsRow(null);
                }}
                onSearchGyms={async (term) => {
                    const response = await searchGyms(routes.gymSearch, term);
                    return response.gyms || [];
                }}
                onAssign={handleAssign}
                onCancelAssignment={handleCancelAssignment}
            />

            {modalConfig ? (
                <ConfirmationModal
                    open
                    title={modalConfig.title}
                    tone={modalConfig.tone}
                    confirmLabel={modalConfig.confirmLabel}
                    confirmDisabled={modalConfig.confirmDisabled || false}
                    loading={modalBusy}
                    onCancel={() => {
                        setModal(null);
                        setConfirmText('');
                        setDuplicateChoice('');
                    }}
                    onConfirm={runModalAction}
                >
                    {modalConfig.body ? <p>{modalConfig.body}</p> : null}
                    {modal?.kind === 'delete' ? (
                        <div className="epk-field">
                            <p>
                                Deleting the draft "{modal.row.name}" cannot be undone. Type the package
                                name to confirm.
                            </p>
                            <label htmlFor="epk-delete-confirm">Package name</label>
                            <input
                                id="epk-delete-confirm"
                                type="text"
                                value={confirmText}
                                data-autofocus
                                onChange={(event) => setConfirmText(event.target.value)}
                            />
                        </div>
                    ) : null}
                    {modal?.kind === 'duplicate' && !modal.row ? (
                        <div className="epk-field">
                            <label htmlFor="epk-duplicate-choice">Package to duplicate</label>
                            <select
                                id="epk-duplicate-choice"
                                value={duplicateChoice}
                                data-autofocus
                                onChange={(event) => setDuplicateChoice(event.target.value)}
                            >
                                <option value="">Choose a package…</option>
                                {duplicateCandidates.map((row) => (
                                    <option key={row.id} value={row.id}>{row.name}</option>
                                ))}
                            </select>
                            <span className="epk-field-hint">
                                The copy is saved as a draft without assignments or usage history.
                            </span>
                        </div>
                    ) : null}
                </ConfirmationModal>
            ) : null}
        </div>
    );
}

export const mountAdminEmailPackages = (mountNode = document.getElementById('admin-email-packages-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }
    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<EmailPackagesPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminEmailPackages());
} else {
    mountAdminEmailPackages();
}
