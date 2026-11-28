import React, { useCallback, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';

import ActivityTab from './components/ActivityTab';
import ClassesToday from './components/ClassesToday';
import InvitationsTab from './components/InvitationsTab';
import MetricRow from './components/MetricRow';
import RolesTab from './components/RolesTab';
import StaffDetail from './components/StaffDetail';
import StaffTable from './components/StaffTable';
import { showStaffToast, useDirectory } from './hooks/useDirectory';
import { submitAction } from './services/staffApi';
import '../../css/staff.css';

const readPayload = () => {
    const node = document.getElementById('staff-props');
    if (!node?.textContent) {
        return {};
    }

    try {
        return JSON.parse(node.textContent);
    } catch (error) {
        console.error('Unable to parse the staff payload.', error);
        return {};
    }
};

/**
 * Every action goes back to the same endpoints the old forms posted to, and
 * every one of them changes several figures on this page at once — headcount,
 * pending invites, the 2FA share. Rather than patch each of those by hand, the
 * page reloads so what is on screen is what is in the database.
 */
const reloadAfter = (message) => {
    try {
        window.sessionStorage.setItem('staff-flash', message);
    } catch {
        // A browser that refuses storage just loses the confirmation message.
    }

    window.location.reload();
};

const takeFlash = () => {
    try {
        const message = window.sessionStorage.getItem('staff-flash');
        window.sessionStorage.removeItem('staff-flash');

        return message;
    } catch {
        return null;
    }
};

const TAB_KEYS = ['directory', 'roles', 'invitations', 'activity'];

/** Links elsewhere in settings can open a specific tab, e.g. ?tab=activity. */
const requestedTab = () => {
    try {
        const requested = new URLSearchParams(window.location.search).get('tab');

        return TAB_KEYS.includes(requested) ? requested : 'directory';
    } catch {
        return 'directory';
    }
};

function StaffPage({ payload }) {
    const staff = payload.staff ?? [];
    const directory = useDirectory(staff);
    const [tab, setTab] = useState(requestedTab);
    const [selectedId, setSelectedId] = useState(null);
    const [busy, setBusy] = useState(false);

    const selected = useMemo(
        () => staff.find((person) => person.id === selectedId) ?? null,
        [staff, selectedId],
    );

    const run = useCallback(async (url, options, success) => {
        setBusy(true);

        try {
            const result = await submitAction(url, options);
            reloadAfter(result.message || success);

            return true;
        } catch (error) {
            showStaffToast(error.message, 'error');
            setBusy(false);

            return false;
        }
    }, []);

    const saveRole = useCallback((person, role) => run(
        person.urls.update,
        { method: 'PUT', body: { role } },
        'Staff role updated.',
    ), [run]);

    const removeStaff = useCallback((person) => {
        if (!window.confirm(`Remove ${person.name} from this gym? They lose access straight away.`)) {
            return Promise.resolve(false);
        }

        return run(person.urls.remove, { method: 'DELETE' }, 'Staff member removed.');
    }, [run]);

    const sendInvite = useCallback((form) => run(
        payload.routes.invite,
        { method: 'POST', body: form },
        'Invitation sent.',
    ), [run, payload.routes.invite]);

    const resendInvite = useCallback((invitation) => {
        if (!window.confirm(`Send ${invitation.email} a new invitation link? The old one stops working.`)) {
            return Promise.resolve(false);
        }

        return run(invitation.urls.resend, { method: 'POST' }, 'Invitation resent.');
    }, [run]);

    const cancelInvite = useCallback((invitation) => {
        if (!window.confirm(`Cancel the invitation for ${invitation.email}?`)) {
            return Promise.resolve(false);
        }

        return run(invitation.urls.cancel, { method: 'DELETE' }, 'Invitation cancelled.');
    }, [run]);

    const openInvites = useCallback(() => setTab('invitations'), []);

    const tabs = [
        { key: 'directory', label: 'Directory', count: staff.length },
        { key: 'roles', label: 'Roles', count: null },
        { key: 'invitations', label: 'Invitations', count: payload.invitations.length || null },
        { key: 'activity', label: 'Activity', count: null },
    ];

    return (
        <div className="staff-react" data-busy={busy ? 'true' : 'false'}>
            <header className="stf-page-head">
                <div>
                    <h1>{payload.meta.title}</h1>
                    <p>{payload.meta.subtitle}</p>
                </div>
                <div className="stf-page-actions">
                    <a className="stf-button stf-button-secondary" href={payload.routes.settings}>Settings</a>
                    <button type="button" className="stf-button stf-button-primary" onClick={openInvites}>
                        Invite staff
                    </button>
                </div>
            </header>

            <MetricRow metrics={payload.metrics} onSelect={setTab} />

            <nav className="stf-tabs" aria-label="Staff sections">
                {tabs.map((entry) => (
                    <button
                        key={entry.key}
                        type="button"
                        className="stf-tab"
                        data-active={tab === entry.key ? 'true' : 'false'}
                        onClick={() => setTab(entry.key)}
                    >
                        {entry.label}
                        {entry.count ? <span className="stf-tab-count">{entry.count}</span> : null}
                    </button>
                ))}
            </nav>

            {tab === 'directory' && (
                <>
                    <div className="stf-directory" data-detail={selected ? 'open' : 'closed'}>
                        <StaffTable
                            directory={directory}
                            classesEnabled={payload.classesToday !== null}
                            selectedId={selectedId}
                            onOpen={(person) => setSelectedId(person.id)}
                            onChangeRole={(person) => setSelectedId(person.id)}
                            onRemove={removeStaff}
                            onInvite={openInvites}
                        />
                        {selected && (
                            <StaffDetail
                                person={selected}
                                roleOptions={payload.roleOptions}
                                classesEnabled={payload.classesToday !== null}
                                busy={busy}
                                onClose={() => setSelectedId(null)}
                                onSaveRole={saveRole}
                                onRemove={removeStaff}
                                onShowRoles={() => setTab('roles')}
                            />
                        )}
                    </div>
                    <ClassesToday classes={payload.classesToday} scheduleUrl={payload.routes.classes} />
                </>
            )}

            {tab === 'roles' && <RolesTab matrix={payload.roleMatrix} />}

            {tab === 'invitations' && (
                <InvitationsTab
                    invitations={payload.invitations}
                    inviteEmails={payload.inviteEmails}
                    roleOptions={payload.roleOptions}
                    seats={payload.seats}
                    busy={busy}
                    onInvite={sendInvite}
                    onResend={resendInvite}
                    onCancel={cancelInvite}
                />
            )}

            {tab === 'activity' && (
                <ActivityTab
                    initial={payload.activity}
                    url={payload.routes.activity}
                    windowDays={payload.meta.activity_window_days}
                />
            )}
        </div>
    );
}

export function mountStaff(node) {
    const payload = readPayload();

    if (!payload.meta) {
        return;
    }

    const flash = takeFlash();
    if (flash) {
        showStaffToast(flash);
    }

    createRoot(node).render(<StaffPage payload={payload} />);
}
