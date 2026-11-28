import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Plus } from 'lucide-react';
import '../../css/admin-system-settings.css';
import '../../css/admin-sms-packages.css';
import ConfirmationModal from '../admin-system-settings/components/ConfirmationModal.jsx';
import { showToast } from '../admin-system-settings/components/ui.jsx';
import OverviewMetrics from './components/OverviewMetrics.jsx';
import PackagesWorkspace from './components/PackagesWorkspace.jsx';
import PackageEditorDrawer from './components/PackageEditorDrawer.jsx';
import BottomCards from './components/BottomCards.jsx';
import { formatPence } from './components/shared.jsx';
import {
    changePackageStatus,
    createPackage,
    deletePackage,
    fetchList,
    fetchState,
    updatePackage,
} from './services/smsPackagesApi.js';

const readPayload = () => {
    try {
        const node = document.getElementById('admin-sms-packages-props');
        return node ? JSON.parse(node.textContent || '{}') : {};
    } catch {
        return {};
    }
};

function SmsPackagesPage({ payload }) {
    const routes = payload.routes || {};

    const [metrics, setMetrics] = useState(payload.metrics || null);
    const [list, setList] = useState(payload.list || null);
    const [listLoading, setListLoading] = useState(false);

    const [editorOpen, setEditorOpen] = useState(false);
    const [editorRow, setEditorRow] = useState(null);
    const [editorErrors, setEditorErrors] = useState({});
    const [saving, setSaving] = useState(false);

    const [modal, setModal] = useState(null);
    const [confirmText, setConfirmText] = useState('');
    const [modalBusy, setModalBusy] = useState(false);

    const queryRef = useRef(payload.list?.filters || {});
    const listAbortRef = useRef(null);
    const searchDebounceRef = useRef(null);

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
                sort: queryRef.current.sort,
                direction: queryRef.current.direction,
                page: queryRef.current.page,
                per_page: queryRef.current.perPage,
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
            setMetrics(fresh.metrics);
        } catch {
            // A failed metric refresh leaves the previous figures on screen.
        }
    }, [routes.state]);

    const refreshAll = useCallback(() => {
        void refreshList({});
        void refreshState();
    }, [refreshList, refreshState]);

    const handleQueryChange = useCallback((partial, options = {}) => {
        if (options.debounce) {
            queryRef.current = { ...queryRef.current, ...partial };
            setList((current) => (current ? { ...current, filters: { ...current.filters, ...partial } } : current));
            window.clearTimeout(searchDebounceRef.current);
            searchDebounceRef.current = window.setTimeout(() => {
                void refreshList({});
            }, 300);
            return;
        }
        void refreshList(partial);
    }, [refreshList]);

    useEffect(() => () => {
        listAbortRef.current?.abort();
        window.clearTimeout(searchDebounceRef.current);
    }, []);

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

    const handleRowAction = (action, row = null) => {
        switch (action) {
            case 'create':
                openEditor(null);
                break;
            case 'edit':
                openEditor(row);
                break;
            case 'activate':
            case 'deactivate':
                setModal({ kind: 'status', row, action });
                break;
            case 'delete':
                setConfirmText('');
                setModal({ kind: 'delete', row });
                break;
            default:
                break;
        }
    };

    const runModalAction = async () => {
        if (!modal) return;

        if (modal.kind === 'discard') {
            setEditorOpen(false);
            setEditorRow(null);
            setEditorErrors({});
            setModal(null);
            return;
        }

        setModalBusy(true);
        try {
            if (modal.kind === 'status') {
                const response = await changePackageStatus(routes.status, modal.row.id, modal.action);
                showToast(response?.message || 'Status updated.');
            } else if (modal.kind === 'delete') {
                const response = await deletePackage(routes.destroy, modal.row.id, { confirm_name: confirmText });
                showToast(response?.message || 'Package deleted.');
            }
            setModal(null);
            setConfirmText('');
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
                    title: modal.action === 'activate' ? 'Activate package' : 'Deactivate package',
                    tone: modal.action === 'activate' ? 'primary' : 'danger',
                    confirmLabel: modal.action === 'activate' ? 'Activate' : 'Deactivate',
                    body: modal.action === 'activate'
                        ? `Gyms will be able to buy "${modal.row.name}" for ${formatPence(modal.row.pricePence)}.`
                        : `"${modal.row.name}" disappears from the gym top-up screen. Credit gyms already bought stays on their balance.`,
                };
            case 'delete':
                return {
                    title: 'Delete package',
                    tone: 'danger',
                    confirmLabel: 'Delete package',
                    confirmDisabled: confirmText !== modal.row.name,
                    body: null,
                };
            case 'discard':
                return {
                    title: 'Discard unsaved changes?',
                    tone: 'danger',
                    confirmLabel: 'Discard changes',
                    body: 'The package editor has unsaved changes. Discard them?',
                };
            default:
                return null;
        }
    }, [modal, confirmText]);

    return (
        <div className="admin-system-settings-react admin-sms-packages-react">
            <div className="spk-head sys-page-head">
                <div>
                    <h1>{payload.meta?.title || 'SMS Packages'}</h1>
                    <p>{payload.meta?.subtitle || ''}</p>
                </div>
                <button type="button" className="sys-button sys-button-primary" onClick={() => openEditor(null)}>
                    <Plus size={14} aria-hidden="true" /> New Package
                </button>
            </div>

            <OverviewMetrics metrics={metrics} />

            <PackagesWorkspace
                list={list}
                loading={listLoading}
                onQueryChange={handleQueryChange}
                onRowAction={handleRowAction}
                exportHref={routes.export}
            />

            <BottomCards routes={routes} />

            <PackageEditorDrawer
                open={editorOpen}
                row={editorRow}
                errors={editorErrors}
                saving={saving}
                ukRatePence={list?.ukRatePence ?? metrics?.ukRatePence ?? null}
                onClose={closeEditor}
                onSubmit={submitEditor}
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
                    }}
                    onConfirm={runModalAction}
                >
                    {modalConfig.body ? <p>{modalConfig.body}</p> : null}
                    {modal?.kind === 'delete' ? (
                        <div className="spk-field">
                            <p>
                                Deleting "{modal.row.name}" cannot be undone. Past purchases stay on the
                                credit ledger. Type the package name to confirm.
                            </p>
                            <label htmlFor="spk-delete-confirm">Package name</label>
                            <input
                                id="spk-delete-confirm"
                                type="text"
                                value={confirmText}
                                data-autofocus
                                onChange={(event) => setConfirmText(event.target.value)}
                            />
                        </div>
                    ) : null}
                </ConfirmationModal>
            ) : null}
        </div>
    );
}

export const mountAdminSmsPackages = (mountNode = document.getElementById('admin-sms-packages-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }
    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<SmsPackagesPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminSmsPackages());
} else {
    mountAdminSmsPackages();
}
