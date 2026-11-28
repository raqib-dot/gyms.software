import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { ArrowLeft } from 'lucide-react';

import SettingsTabs from '../settings-tabs/index.jsx';
import StatCards from './components/StatCards.jsx';
import NotificationsTable from './components/NotificationsTable.jsx';
import DetailsPanel from './components/DetailsPanel.jsx';
import { showToast } from './components/ui.jsx';
import { saveNotificationSettings } from './services/notificationSettingsApi.js';
import '../../css/settings-notifications.css';

const PAGE_SIZE = 8;

const readPayload = () => {
    const node = document.getElementById('settings-notifications-props');
    if (!node?.textContent) {
        return {};
    }

    try {
        return JSON.parse(node.textContent);
    } catch (error) {
        console.error('Unable to parse the notification settings payload.', error);
        return {};
    }
};

const clone = (value) => JSON.parse(JSON.stringify(value ?? null));

const flattenErrors = (errors = {}) => Object.fromEntries(
    Object.entries(errors).map(([field, messages]) => [field, Array.isArray(messages) ? messages[0] : messages])
);

// What the update endpoint accepts for one notification — everything editable,
// nothing derived.
const editableFields = (entry) => ({
    name: entry.name,
    description: entry.description,
    category: entry.category,
    enabled: entry.enabled,
    channels: { ...entry.channels },
    send_to: entry.send_to,
    roles: [...entry.roles],
    options: { ...entry.options },
});

function NotificationSettingsPage({ payload }) {
    const [entries, setEntries] = useState(() => clone(payload.notifications) ?? []);
    const [selectedKey, setSelectedKey] = useState(() => payload.notifications?.[0]?.key ?? null);
    const [draft, setDraft] = useState(() => (payload.notifications?.[0] ? editableFields(payload.notifications[0]) : null));
    const [errors, setErrors] = useState({});
    const [search, setSearch] = useState('');
    const [status, setStatus] = useState('all');
    const [category, setCategory] = useState('all');
    const [page, setPage] = useState(1);
    const [expandedKeys, setExpandedKeys] = useState(() => new Set());
    const [saving, setSaving] = useState(false);

    const canEdit = Boolean(payload.canEdit);
    const routes = payload.routes ?? {};
    const categories = payload.categories ?? [];
    const staffRoles = payload.staffRoles ?? [];

    const roleLabels = useMemo(
        () => Object.fromEntries(staffRoles.map((role) => [role.key, role.label])),
        [staffRoles]
    );

    const selectedEntry = useMemo(
        () => entries.find((entry) => entry.key === selectedKey) ?? null,
        [entries, selectedKey]
    );

    const panelDirty = useMemo(
        () => Boolean(selectedEntry && draft) && JSON.stringify(editableFields(selectedEntry)) !== JSON.stringify(draft),
        [selectedEntry, draft]
    );

    useEffect(() => {
        if (!panelDirty) {
            return undefined;
        }

        const warn = (event) => {
            event.preventDefault();
            event.returnValue = '';
        };

        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, [panelDirty]);

    const filtered = useMemo(() => {
        const term = search.trim().toLowerCase();

        return entries.filter((entry) => {
            if (category !== 'all' && entry.category !== category) {
                return false;
            }
            if (status === 'active' && !entry.enabled) {
                return false;
            }
            if (status === 'inactive' && entry.enabled) {
                return false;
            }
            if (term !== '' && !`${entry.name} ${entry.description}`.toLowerCase().includes(term)) {
                return false;
            }
            return true;
        });
    }, [entries, category, status, search]);

    const pageCount = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
    const currentPage = Math.min(page, pageCount);
    const pageEntries = filtered.slice((currentPage - 1) * PAGE_SIZE, currentPage * PAGE_SIZE);
    const pageStart = filtered.length === 0 ? 0 : (currentPage - 1) * PAGE_SIZE + 1;
    const pageEnd = Math.min(currentPage * PAGE_SIZE, filtered.length);

    const allExpanded = pageEntries.length > 0 && pageEntries.every((entry) => expandedKeys.has(entry.key));

    const applyPayload = useCallback((settings) => {
        if (!settings?.notifications) {
            return;
        }

        setEntries(clone(settings.notifications));
    }, []);

    // One shared save path: channel toggles from the table save just that
    // field, the details panel saves the whole draft. Optimistic table updates
    // are reconciled with whatever the server sends back.
    const persist = useCallback(async (updates, { revert } = {}) => {
        setSaving(true);
        setErrors({});

        try {
            const response = await saveNotificationSettings(routes.update, updates);
            applyPayload(response?.settings);
            showToast(response?.message || 'Notification settings saved.');
            return response?.settings ?? null;
        } catch (error) {
            if (revert) {
                revert();
            }
            setErrors(flattenErrors(error.errors));
            showToast(error.message, 'error');
            return null;
        } finally {
            setSaving(false);
        }
    }, [applyPayload, routes.update]);

    const patchEntry = useCallback((key, patch) => {
        setEntries((previous) => previous.map((entry) => (
            entry.key === key ? { ...entry, ...patch, channels: { ...entry.channels, ...(patch.channels ?? {}) } } : entry
        )));
    }, []);

    const toggleChannel = useCallback((key, channel, value) => {
        if (!canEdit) {
            return;
        }

        const before = entries.find((entry) => entry.key === key);
        patchEntry(key, { channels: { [channel]: value } });

        if (selectedKey === key) {
            setDraft((previous) => (previous ? { ...previous, channels: { ...previous.channels, [channel]: value } } : previous));
        }

        void persist(
            { [key]: { channels: { [channel]: value } } },
            { revert: () => before && patchEntry(key, { channels: { [channel]: before.channels[channel] } }) }
        );
    }, [canEdit, entries, patchEntry, persist, selectedKey]);

    const toggleEnabled = useCallback((key, value) => {
        if (!canEdit) {
            return;
        }

        const before = entries.find((entry) => entry.key === key);
        patchEntry(key, { enabled: value });

        if (selectedKey === key) {
            setDraft((previous) => (previous ? { ...previous, enabled: value } : previous));
        }

        void persist(
            { [key]: { enabled: value } },
            { revert: () => before && patchEntry(key, { enabled: before.enabled }) }
        );
    }, [canEdit, entries, patchEntry, persist, selectedKey]);

    const select = useCallback((key) => {
        setSelectedKey(key);
        setErrors({});
        const entry = entries.find((candidate) => candidate.key === key);
        setDraft(entry ? editableFields(entry) : null);
    }, [entries]);

    const savePanel = useCallback(async () => {
        if (!draft || !selectedKey) {
            return;
        }

        const settings = await persist({ [selectedKey]: draft });
        const entry = settings?.notifications?.find((candidate) => candidate.key === selectedKey);

        if (entry) {
            // Re-seed the draft from the canonical entry the server returned.
            setDraft(editableFields(entry));
        }
    }, [draft, persist, selectedKey]);

    const toggleExpanded = useCallback((key) => {
        setExpandedKeys((previous) => {
            const next = new Set(previous);
            if (next.has(key)) {
                next.delete(key);
            } else {
                next.add(key);
            }
            return next;
        });
    }, []);

    const toggleExpandAll = useCallback(() => {
        setExpandedKeys((previous) => {
            const pageKeys = pageEntries.map((entry) => entry.key);
            const next = new Set(previous);
            const everyOpen = pageKeys.every((key) => next.has(key));
            pageKeys.forEach((key) => (everyOpen ? next.delete(key) : next.add(key)));
            return next;
        });
    }, [pageEntries]);

    return (
        <div className="settings-notifications-react">
            <header className="nf-head">
                <div>
                    <h1>Gym Owner Notifications</h1>
                    <p>Configure platform notifications that are sent to gym staff via email, SMS or in-app web notifications.</p>
                </div>
                <a className="nf-btn" href={routes.overview}>
                    <ArrowLeft size={14} aria-hidden="true" />
                    Back to Settings
                </a>
            </header>

            <SettingsTabs tabs={payload.tabs ?? []} />

            <StatCards entries={entries} />

            <nav className="nf-category-tabs" aria-label="Notification categories">
                <button
                    type="button"
                    className={category === 'all' ? 'is-current' : undefined}
                    onClick={() => { setCategory('all'); setPage(1); }}
                >
                    All Notifications
                </button>
                {categories.map((item) => (
                    <button
                        key={item.key}
                        type="button"
                        className={category === item.key ? 'is-current' : undefined}
                        onClick={() => { setCategory(item.key); setPage(1); }}
                    >
                        {item.label}
                    </button>
                ))}
            </nav>

            <div className="nf-columns">
                <NotificationsTable
                    entries={pageEntries}
                    totalCount={filtered.length}
                    page={currentPage}
                    pageCount={pageCount}
                    pageStart={pageStart}
                    pageEnd={pageEnd}
                    search={search}
                    status={status}
                    canEdit={canEdit}
                    selectedKey={selectedKey}
                    expandedKeys={expandedKeys}
                    allExpanded={allExpanded}
                    roleLabels={roleLabels}
                    onSearch={(value) => { setSearch(value); setPage(1); }}
                    onStatus={(value) => { setStatus(value); setPage(1); }}
                    onPage={setPage}
                    onToggleChannel={toggleChannel}
                    onToggleEnabled={toggleEnabled}
                    onSelect={select}
                    onToggleExpanded={toggleExpanded}
                    onToggleExpandAll={toggleExpandAll}
                />

                <DetailsPanel
                    draft={draft}
                    entry={selectedEntry}
                    categories={categories}
                    staffRoles={staffRoles}
                    canEdit={canEdit}
                    dirty={panelDirty}
                    saving={saving}
                    errors={errors}
                    onField={(field, value) => setDraft((previous) => ({ ...previous, [field]: value }))}
                    onChannel={(channel, value) => setDraft((previous) => ({
                        ...previous,
                        channels: { ...previous.channels, [channel]: value },
                    }))}
                    onSendTo={(value) => setDraft((previous) => ({ ...previous, send_to: value }))}
                    onRole={(role, checked) => setDraft((previous) => ({
                        ...previous,
                        roles: checked
                            ? [...previous.roles, role]
                            : previous.roles.filter((candidate) => candidate !== role),
                    }))}
                    onOption={(option, value) => setDraft((previous) => ({
                        ...previous,
                        options: { ...previous.options, [option]: value },
                    }))}
                    onSave={savePanel}
                />
            </div>
        </div>
    );
}

export const mountNotificationSettings = (mountNode = document.getElementById('settings-notifications-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    const payload = readPayload();
    if (!Array.isArray(payload.notifications)) {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<NotificationSettingsPage payload={payload} />);
};
