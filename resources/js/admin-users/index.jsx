import React, { useEffect, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Plus } from 'lucide-react';
import BulkActionsMenu from './components/BulkActionsMenu';
import ConfirmUserActionModal from './components/ConfirmUserActionModal';
import RecentUserActivityCard from './components/RecentUserActivityCard';
import RoleDistributionCard from './components/RoleDistributionCard';
import UserFormModal from './components/UserFormModal';
import UsersFilterBar from './components/UsersFilterBar';
import UsersMetricGrid from './components/UsersMetricGrid';
import UsersTable from './components/UsersTable';
import { UsersErrorState } from './components/UsersStates';
import { showAdminUsersToast, useAdminUsers } from './hooks/useAdminUsers';
import '../../css/admin-users.css';

const THEME_KEY = 'gym-software-theme';
const LEGACY_THEME_KEY = 'theme';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-users-props');
    if (!payloadNode?.textContent) {
        return {};
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse admin users payload.', error);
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

function PageHeader({ meta, onCreate }) {
    return (
        <header className="aus-page-header">
            <div>
                <h1>{meta?.title || 'All Users'}</h1>
                <p>{meta?.subtitle || 'Manage control-plane users, gym owners, staff accounts, and soft-deleted records.'}</p>
            </div>
            <button type="button" className="aus-button aus-button-primary" onClick={onCreate}>
                <Plus size={17} aria-hidden="true" />
                <span>Add New User</span>
            </button>
        </header>
    );
}

function AdminUsersPage({ payload = {} }) {
    const theme = useThemeState();
    const users = useAdminUsers(payload);
    const [confirmAction, setConfirmAction] = useState(null);
    const [bulkOpen, setBulkOpen] = useState(false);

    const filtered = useMemo(() => ({
        search: '',
        role: '',
        gym_id: '',
        status: '',
        page: 1,
        sort: 'recently_active',
        direction: 'desc',
        include_trashed: 1,
    }), []);

    const selectedIds = useMemo(() => [...users.selectedIds], [users.selectedIds]);
    const selectedLoading = Boolean(Object.keys(users.actionLoading).find((key) => key.startsWith('bulk:')));
    // The dialog follows the hook's active user. A successful save clears it,
    // which closes the dialog; a separate flag here used to stay set and left
    // a blank "Edit User" form that created a new account.
    const formMode = users.activeUser?.mode ?? null;
    const activeFormUser = formMode === 'edit' ? users.activeUser?.user : null;

    const openCreate = () => {
        users.setActiveUser({ mode: 'create', user: null });
    };

    const openEdit = (user) => {
        void users.loadUser(user, 'edit');
    };

    const handleConfirm = async () => {
        if (!confirmAction) {
            return;
        }

        try {
            if (confirmAction.type === 'soft_delete') {
                await users.softDeleteUser(confirmAction.user);
            } else if (confirmAction.type === 'restore') {
                await users.restoreUser(confirmAction.user);
            } else {
                await users.bulkAction({ action: confirmAction.type, ids: [confirmAction.user.id] });
            }
            setConfirmAction(null);
        } catch (error) {
            showAdminUsersToast(error.message || 'User action failed.', 'error');
        }
    };

    const handleBulkAction = (action, payloadOverride = {}) => {
        setBulkOpen(false);
        if (['soft_delete', 'suspend', 'change_role'].includes(action)) {
            const message = action === 'change_role'
                ? 'Changing roles may alter dashboard access. Continue?'
                : 'This action changes access for selected users. Continue?';
            if (!window.confirm(message)) {
                return;
            }
        }

        void users.bulkAction({ action, ids: selectedIds, ...payloadOverride }).catch((error) => {
            showAdminUsersToast(error.message || 'Bulk action failed.', 'error');
        });
    };

    const exportSelected = () => {
        setBulkOpen(false);
        void users.exportUsers({ ids: selectedIds }).catch((error) => {
            showAdminUsersToast(error.message || 'Export failed.', 'error');
        });
    };

    return (
        <div className="admin-users-react" data-theme={theme} data-refetching={users.isRefetching ? 'true' : 'false'}>
            <PageHeader meta={users.data.meta} onCreate={openCreate} />
            <UsersErrorState error={users.error} onRetry={users.refresh} />

            <UsersMetricGrid metrics={users.data.metrics} loading={users.isLoading && users.data.users.length === 0} />

            <UsersFilterBar
                filters={users.filters}
                options={users.data.filterOptions}
                selectedCount={users.selectedIds.size}
                exporting={Boolean(users.actionLoading.export)}
                onChange={users.updateFilters}
                onExport={() => void users.exportUsers().catch((error) => showAdminUsersToast(error.message || 'Export failed.', 'error'))}
                onBulkOpen={() => setBulkOpen(true)}
            />

            <UsersTable
                users={users.data.users}
                filters={users.filters}
                pagination={users.data.pagination}
                rowsPerPage={users.data.filterOptions.rowsPerPage}
                selectedIds={users.selectedIds}
                loading={users.isLoading}
                onToggle={users.toggleUser}
                onToggleAll={users.toggleAllUsers}
                onEdit={openEdit}
                onConfirm={(type, user) => setConfirmAction({ type, user })}
                onCreate={openCreate}
                onClearFilters={() => users.updateFilters(filtered)}
                onPage={users.goToPage}
                onPerPage={users.setRowsPerPage}
            />

            <div className="aus-bottom-grid">
                <RoleDistributionCard
                    total={users.data.metrics.total_users}
                    items={users.data.roleDistribution}
                />
                <RecentUserActivityCard
                    items={users.data.recentActivity}
                    activityUrl={users.data.routes.activity || '/super-admin/activity'}
                />
            </div>

            <UserFormModal
                mode={formMode}
                user={activeFormUser}
                gyms={users.data.filterOptions.gyms}
                loading={users.isUserLoading}
                error={users.userError}
                saving={Boolean(users.actionLoading.create || users.actionLoading[`${activeFormUser?.id}:update`])}
                onClose={users.closeUser}
                onCreate={users.createUser}
                onUpdate={users.updateUser}
            />

            <ConfirmUserActionModal
                action={confirmAction}
                loading={Boolean(confirmAction?.user?.id && (
                    users.actionLoading[`${confirmAction.user.id}:delete`]
                    || users.actionLoading[`${confirmAction.user.id}:restore`]
                    || users.actionLoading[`bulk:${confirmAction.type}`]
                ))}
                onClose={() => setConfirmAction(null)}
                onConfirm={handleConfirm}
            />

            <BulkActionsMenu
                open={bulkOpen}
                selectedCount={users.selectedIds.size}
                loading={selectedLoading}
                onClose={() => setBulkOpen(false)}
                onAction={handleBulkAction}
                onExportSelected={exportSelected}
            />
        </div>
    );
}

export const mountAdminUsers = (mountNode = document.getElementById('admin-users-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<AdminUsersPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminUsers());
} else {
    mountAdminUsers();
}
