import React, { useEffect, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';
import ApprovalAlertBanner from './components/ApprovalAlertBanner';
import ApprovalDecisionModal from './components/ApprovalDecisionModal';
import ApprovalDetailsDrawer from './components/ApprovalDetailsDrawer';
import ApprovalFilterBar from './components/ApprovalFilterBar';
import ApprovalQueueTable from './components/ApprovalQueueTable';
import ApprovalSidePanel from './components/ApprovalSidePanel';
import ApprovalSummaryCards from './components/ApprovalSummaryCards';
import { ApprovalErrorState } from './components/ApprovalStates';
import { showApprovalToast, useApprovalQueue } from './hooks/useApprovalQueue';
import '../../css/admin-awaiting-approval.css';

const THEME_KEY = 'gym-software-theme';
const LEGACY_THEME_KEY = 'theme';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-awaiting-approval-props');
    if (!payloadNode?.textContent) {
        return {};
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse awaiting approval payload.', error);
        return {};
    }
};

const storageGet = (key) => {
    try {
        return window.localStorage.getItem(key);
    } catch {
        return null;
    }
};

const getReactTheme = () => {
    const storedTheme = storageGet(THEME_KEY) ?? storageGet(LEGACY_THEME_KEY);
    const hasStoredTheme = storedTheme !== null && storedTheme !== 'system' && storedTheme !== '';

    if (storedTheme === 'dark' || (!hasStoredTheme && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
        return 'dark';
    }

    return 'light';
};

function useThemeState() {
    const [theme, setTheme] = useState(() => getReactTheme());

    useEffect(() => {
        const syncTheme = (event) => {
            setTheme(event?.detail?.theme === 'dark' ? 'dark' : getReactTheme());
        };
        const media = window.matchMedia('(prefers-color-scheme: dark)');
        const syncFromMedia = () => setTheme(getReactTheme());

        window.addEventListener('theme:changed', syncTheme);

        if (media.addEventListener) {
            media.addEventListener('change', syncFromMedia);
        } else {
            media.addListener(syncFromMedia);
        }

        return () => {
            window.removeEventListener('theme:changed', syncTheme);
            if (media.removeEventListener) {
                media.removeEventListener('change', syncFromMedia);
            } else {
                media.removeListener(syncFromMedia);
            }
        };
    }, []);

    return theme;
}

function PageHeader({ meta, pendingCount }) {
    return (
        <header className="aap-page-header">
            <div>
                <div className="aap-title-row">
                    <h1>{meta?.title || 'Awaiting Approval'}</h1>
                    <span>{`${pendingCount} pending`}</span>
                </div>
                <p>{meta?.subtitle || 'New signups are waiting for a system admin to review and approve.'}</p>
            </div>
        </header>
    );
}

function AdminAwaitingApprovalPage({ payload = {} }) {
    const theme = useThemeState();
    const approvals = useApprovalQueue(payload);
    const [decision, setDecision] = useState(null);

    const selectedApprovals = useMemo(() => (
        approvals.data.approvals.filter((approval) => approvals.selectedIds.has(approval.id))
    ), [approvals.data.approvals, approvals.selectedIds]);

    const selectedReadyCount = selectedApprovals.filter((approval) => (
        approval.status === 'ready_to_approve'
        && approval.risk_level === 'low'
        && approval.gym?.package_selected !== false
    )).length;

    const confirmDecision = async ({ reason, notes }) => {
        if (!decision) {
            return;
        }

        try {
            if (decision.type === 'reject') {
                await approvals.reject(decision.approval, reason, notes);
            } else {
                await approvals.approve(decision.approval, decision.mode || 'standard', notes);
            }
            setDecision(null);
        } catch (error) {
            showApprovalToast(error.message || 'Approval action failed.', 'error');
        }
    };

    const approveSelectedReady = () => {
        const safeIds = selectedApprovals
            .filter((approval) => approval.status === 'ready_to_approve' && approval.risk_level === 'low' && approval.gym?.package_selected !== false)
            .map((approval) => approval.id);

        void approvals.approveAllReady(safeIds);
    };

    const openApproval = (approval, mode = 'detail') => {
        void approvals.openApproval(approval, mode);
    };

    const approveFromDrawer = async (approval, mode, notes) => {
        try {
            await approvals.approve(approval, mode, notes);
        } catch (error) {
            showApprovalToast(error.message || 'Approval action failed.', 'error');
        }
    };

    return (
        <div className="admin-awaiting-approval-react" data-theme={theme} data-refetching={approvals.isRefetching ? 'true' : 'false'}>
            <PageHeader meta={approvals.data.meta} pendingCount={approvals.data.summary.total_pending} />

            {approvals.error ? <ApprovalErrorState error={approvals.error} onRetry={approvals.refresh} /> : null}

            <ApprovalSummaryCards summary={approvals.data.summary} loading={approvals.isLoading && approvals.data.approvals.length === 0} />

            <ApprovalAlertBanner
                manualCount={approvals.data.summary.manual_review}
                onReviewNow={approvals.setManualReviewFilter}
            />

            <div className="aap-layout-grid">
                <section className="aap-main-stack">
                    <ApprovalFilterBar
                        filters={approvals.filters}
                        options={approvals.data.filterOptions}
                        selectedCount={approvals.selectedIds.size}
                        selectedReadyCount={selectedReadyCount}
                        bulkLoading={Boolean(approvals.actionLoading['bulk:approve_ready'] || approvals.actionLoading['bulk:manual_review'])}
                        onChange={approvals.updateFilters}
                        onBulkApproveReady={approveSelectedReady}
                        onBulkManualReview={approvals.markSelectedManual}
                        onExportSelected={approvals.exportSelected}
                    />
                    <ApprovalQueueTable
                        approvals={approvals.data.approvals}
                        pagination={approvals.data.pagination}
                        filters={approvals.filters}
                        selectedIds={approvals.selectedIds}
                        loading={approvals.isLoading}
                        actionLoading={approvals.actionLoading}
                        onToggle={approvals.toggleApproval}
                        onToggleAll={approvals.toggleAllApprovals}
                        onOpen={openApproval}
                        onApproveDecision={setDecision}
                        onRejectDecision={setDecision}
                        onPage={approvals.goToPage}
                    />
                </section>

                <aside className="aap-side-column">
                    <ApprovalSidePanel
                        insights={approvals.data.insights}
                        historyUrl={approvals.data.routes.history}
                        readyCount={approvals.data.summary.ready_to_approve}
                        approvingReady={Boolean(approvals.actionLoading['bulk:approve_ready'])}
                        exporting={Boolean(approvals.actionLoading['export:pending'])}
                        onApproveReady={() => void approvals.approveAllReady()}
                        onExport={() => void approvals.exportPending()}
                    />
                </aside>
            </div>

            <ApprovalDetailsDrawer
                detail={approvals.activeDetail}
                loading={approvals.detailLoading}
                error={approvals.detailError}
                actionLoading={Boolean(approvals.activeDetail?.approval?.id && approvals.actionLoading[`${approvals.activeDetail.approval.id}:approve`])}
                onClose={approvals.closeApproval}
                onApprove={approveFromDrawer}
                onReject={(approval) => setDecision({ type: 'reject', approval })}
            />

            <ApprovalDecisionModal
                decision={decision}
                loading={Boolean(
                    decision?.approval?.id
                    && (approvals.actionLoading[`${decision.approval.id}:approve`] || approvals.actionLoading[`${decision.approval.id}:reject`])
                )}
                onClose={() => setDecision(null)}
                onConfirm={confirmDecision}
            />
        </div>
    );
}

export const mountAdminAwaitingApproval = (mountNode = document.getElementById('admin-awaiting-approval-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<AdminAwaitingApprovalPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminAwaitingApproval());
} else {
    mountAdminAwaitingApproval();
}
