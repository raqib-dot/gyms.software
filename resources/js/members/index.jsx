import React, { useCallback, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Download, Plus, Upload } from 'lucide-react';

import BulkDialog from './components/BulkDialog';
import FilterBar from './components/FilterBar';
import MetricGrid from './components/MetricGrid';
import MembersGrid from './components/MembersGrid';
import MembersTable, { EmptyState } from './components/MembersTable';
import PaginationFooter from './components/PaginationFooter';
import TableToolbar from './components/TableToolbar';
import { countActiveFilters, showMembersToast, useMembers } from './hooks/useMembers';
import { postCheckIn } from './services/membersApi';
import '../../css/members.css';

const VIEW_KEY = 'gym-software-members-view';

const readPayload = () => {
    const node = document.getElementById('members-props');
    if (!node?.textContent) {
        return {};
    }

    try {
        return JSON.parse(node.textContent);
    } catch (error) {
        console.error('Unable to parse the members payload.', error);
        return {};
    }
};

const readStoredView = () => {
    try {
        return window.localStorage.getItem(VIEW_KEY) === 'grid' ? 'grid' : 'table';
    } catch {
        return 'table';
    }
};

function PageHeader({ meta, routes, permissions }) {
    return (
        <header className="mbr-page-head">
            <div>
                <h1>{meta?.title ?? 'All members'}</h1>
                <p>{meta?.subtitle ?? 'Manage profiles, memberships and access'}</p>
            </div>
            <div className="mbr-page-actions">
                {permissions.import && (
                    <a className="mbr-button mbr-button-secondary" href={routes.import}>
                        <Upload size={15} aria-hidden="true" />
                        Import
                    </a>
                )}
                {permissions.export && (
                    <a className="mbr-button mbr-button-secondary" href={routes.export}>
                        <Download size={15} aria-hidden="true" />
                        Export
                    </a>
                )}
                {permissions.create && (
                    <a className="mbr-button mbr-button-primary" href={routes.create}>
                        <Plus size={16} aria-hidden="true" />
                        Add member
                    </a>
                )}
            </div>
        </header>
    );
}

function MembersPage({ payload }) {
    const members = useMembers(payload);
    const [view, setView] = useState(readStoredView);
    const [dialog, setDialog] = useState(null);
    const [pendingDelete, setPendingDelete] = useState(null);

    const options = payload.filterOptions ?? {};
    const permissions = payload.permissions ?? {};
    const selectedCount = members.selectedIds.size;
    const hasFilters = countActiveFilters(members.filters) > 0;

    const changeView = useCallback((next) => {
        setView(next);
        try {
            window.localStorage.setItem(VIEW_KEY, next);
        } catch {
            // A browser that refuses storage just loses the preference.
        }
    }, []);

    const checkIn = useCallback(async (member) => {
        try {
            const result = await postCheckIn(member.urls.check_in);
            showMembersToast(result.message || `${member.name} checked in.`);
            members.retry();
        } catch (error) {
            showMembersToast(error.message, 'error');
        }
    }, [members]);

    const submitDialog = useCallback(async (extra) => {
        const ids = pendingDelete ? [pendingDelete.id] : null;

        try {
            await members.runBulkAction(dialog, extra, ids);
            setDialog(null);
            setPendingDelete(null);
        } catch {
            // The hook has already surfaced the reason; the dialog stays open so
            // the message can be corrected and resent.
        }
    }, [dialog, members, pendingDelete]);

    const closeDialog = () => {
        setDialog(null);
        setPendingDelete(null);
    };

    const listProps = {
        members: members.members,
        selectedIds: members.selectedIds,
        onToggle: members.toggleMember,
        onCheckIn: checkIn,
        onDelete: (member) => {
            setPendingDelete(member);
            setDialog('delete');
        },
    };

    return (
        <div className="members-react" data-loading={members.isLoading ? 'true' : 'false'}>
            <PageHeader meta={payload.meta} routes={payload.routes ?? {}} permissions={permissions} />

            <MetricGrid metrics={members.metrics} />

            <FilterBar
                filters={members.filters}
                options={options}
                total={members.pagination.total}
                view={view}
                onView={changeView}
                onChange={members.updateFilters}
                onClear={members.clearFilters}
            />

            {members.error && (
                <div className="mbr-panel mbr-error" role="alert">
                    <p>{members.error.message}</p>
                    <button type="button" className="mbr-button mbr-button-secondary" onClick={members.retry}>
                        Try again
                    </button>
                </div>
            )}

            <section className="mbr-panel mbr-results">
                <TableToolbar
                    pageCount={members.members.length}
                    selectedCount={selectedCount}
                    permissions={permissions}
                    busyAction={members.busyAction}
                    sort={members.filters.sort}
                    sortOptions={options.sorts ?? []}
                    onToggleAll={members.toggleAll}
                    onSort={members.setSort}
                    onEmail={() => setDialog('email')}
                    onMessage={() => setDialog('sms')}
                    onChangePlan={() => setDialog('change_plan')}
                    onExportSelected={() => members.exportMembers(true)}
                    onDelete={() => setDialog('delete')}
                />

                {members.members.length === 0 ? (
                    <EmptyState
                        filtered={hasFilters}
                        createUrl={payload.routes?.create}
                        onClear={members.clearFilters}
                    />
                ) : view === 'grid' ? (
                    <MembersGrid {...listProps} />
                ) : (
                    <MembersTable {...listProps} />
                )}

                {members.pagination.total > 0 && (
                    <PaginationFooter
                        pagination={members.pagination}
                        rowsPerPage={options.rowsPerPage ?? [20, 50, 100]}
                        onPage={members.goToPage}
                        onPerPage={members.setPerPage}
                    />
                )}
            </section>

            <BulkDialog
                action={dialog}
                count={pendingDelete ? 1 : selectedCount}
                plans={options.plans}
                busy={Boolean(members.busyAction)}
                onClose={closeDialog}
                onSubmit={submitDialog}
            />
        </div>
    );
}

export const mountMembers = (mountNode = document.getElementById('members-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<MembersPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountMembers());
} else {
    mountMembers();
}
