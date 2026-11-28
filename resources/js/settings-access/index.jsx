import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';

import EngineCard from './components/EngineCard.jsx';
import EventsCard from './components/EventsCard.jsx';
import PageHeader from './components/PageHeader.jsx';
import RelayCard from './components/RelayCard.jsx';
import RulesCard from './components/RulesCard.jsx';
import ServiceMonitorCard from './components/ServiceMonitorCard.jsx';
import SettingsTabs from '../settings-tabs/index.jsx';
import StatusTiles from './components/StatusTiles.jsx';
import { Spinner, showToast } from './components/ui.jsx';
import { readAccessHealth, saveAccessSettings, testAccessServices } from './services/accessApi.js';
import '../../css/settings-access.css';

/** How often the monitor re-reads itself while auto-refresh is on. */
const AUTO_REFRESH_MS = 30000;

const readPayload = () => {
    const node = document.getElementById('settings-access-props');
    if (!node?.textContent) {
        return {};
    }

    try {
        return JSON.parse(node.textContent);
    } catch (error) {
        console.error('Unable to parse the access settings payload.', error);
        return {};
    }
};

const cloneForm = (form) => JSON.parse(JSON.stringify(form ?? {}));

const flattenErrors = (errors = {}) => Object.fromEntries(
    Object.entries(errors).map(([field, messages]) => [field, Array.isArray(messages) ? messages[0] : messages])
);

function AccessSettingsPage({ payload }) {
    const [saved, setSaved] = useState(() => cloneForm(payload.form));
    const [form, setForm] = useState(() => cloneForm(payload.form));
    const [engine, setEngine] = useState(() => payload.engine ?? {});
    const [relay, setRelay] = useState(() => payload.relay ?? {});
    const [facts, setFacts] = useState(() => payload.rules ?? {});
    const [tiles, setTiles] = useState(() => payload.tiles ?? []);
    const [monitor, setMonitor] = useState(() => payload.monitor ?? {});
    const [events, setEvents] = useState(() => payload.events ?? []);
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);
    const [testing, setTesting] = useState(false);
    const [refreshing, setRefreshing] = useState(false);
    const [autoRefresh, setAutoRefresh] = useState(false);
    const [typeFilter, setTypeFilter] = useState('all');

    const canEdit = Boolean(payload.canEdit);
    const routes = payload.routes ?? {};
    const disabled = !canEdit || saving;
    const busy = useRef(false);

    const dirty = useMemo(() => JSON.stringify(form) !== JSON.stringify(saved), [form, saved]);

    // A half-finished edit is easy to lose to a stray click on the sidebar.
    useEffect(() => {
        if (!dirty) {
            return undefined;
        }

        const warn = (event) => {
            event.preventDefault();
            event.returnValue = '';
        };

        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, [dirty]);

    const applyLive = useCallback((next) => {
        if (!next) {
            return;
        }

        if (next.tiles) {
            setTiles(next.tiles);
        }
        if (next.monitor) {
            setMonitor(next.monitor);
        }
        if (next.events) {
            setEvents(next.events);
        }
    }, []);

    const applyPayload = useCallback((next) => {
        if (!next) {
            return;
        }

        setSaved(cloneForm(next.form));
        setForm(cloneForm(next.form));
        setEngine(next.engine ?? {});
        setRelay(next.relay ?? {});
        setFacts(next.rules ?? {});
        setErrors({});
        applyLive(next);
    }, [applyLive]);

    const refresh = useCallback(async ({ probe = false, quiet = false } = {}) => {
        if (busy.current) {
            return;
        }

        busy.current = true;
        if (!quiet) {
            setRefreshing(true);
        }

        try {
            applyLive(await readAccessHealth(routes.health, { probe }));
        } catch (error) {
            if (!quiet) {
                showToast(error.message, 'error');
            }
        } finally {
            busy.current = false;
            setRefreshing(false);
        }
    }, [applyLive, routes.health]);

    useEffect(() => {
        if (!autoRefresh) {
            return undefined;
        }

        const timer = window.setInterval(() => {
            void refresh({ quiet: true });
        }, AUTO_REFRESH_MS);

        return () => window.clearInterval(timer);
    }, [autoRefresh, refresh]);

    const setRelayField = useCallback((field, value) => {
        setForm((previous) => ({ ...previous, relay: { ...previous.relay, [field]: value } }));
    }, []);

    const setRuleField = useCallback((field, value) => {
        setForm((previous) => ({ ...previous, rules: { ...previous.rules, [field]: value } }));
    }, []);

    const save = useCallback(async () => {
        if (!canEdit) {
            return;
        }

        setSaving(true);
        setErrors({});

        try {
            const response = await saveAccessSettings(routes.update, form);
            applyPayload(response?.settings);
            showToast(response?.message || 'Settings saved.');
        } catch (error) {
            setErrors(flattenErrors(error.errors));
            showToast(error.message, 'error');
        } finally {
            setSaving(false);
        }
    }, [applyPayload, canEdit, form, routes.update]);

    const test = useCallback(async () => {
        setTesting(true);

        try {
            const response = await testAccessServices(routes.test);
            applyLive(response);
            const failed = (response?.results ?? []).filter((result) => !result.ok);
            showToast(response?.message || 'Services checked.', failed.length ? 'error' : 'success');
        } catch (error) {
            showToast(error.message, 'error');
        } finally {
            setTesting(false);
        }
    }, [applyLive, routes.test]);

    return (
        <div className="settings-access-react">
            <PageHeader
                routes={routes}
                canEdit={canEdit}
                saving={saving}
                testing={testing}
                dirty={dirty}
                onSave={save}
                onTest={test}
            />

            <SettingsTabs tabs={payload.tabs ?? []} />

            {canEdit ? null : (
                <p className="ga-hint">You can see these settings but not change them. Ask your gym owner for access.</p>
            )}

            <StatusTiles tiles={tiles} />

            <ServiceMonitorCard
                monitor={monitor}
                typeFilter={typeFilter}
                onTypeFilter={setTypeFilter}
                onRefresh={() => refresh({ probe: true })}
                refreshing={refreshing}
                autoRefresh={autoRefresh}
                onAutoRefresh={setAutoRefresh}
                onTest={test}
                testing={testing}
            />

            <div className="ga-columns">
                <EngineCard
                    engine={engine}
                    integrationsUrl={routes.integrations}
                    onTest={test}
                    testing={testing}
                />

                <RelayCard
                    relay={relay}
                    form={form.relay ?? {}}
                    errors={errors}
                    disabled={disabled}
                    onChange={setRelayField}
                />

                <RulesCard
                    facts={facts}
                    form={form.rules ?? {}}
                    errors={errors}
                    disabled={disabled}
                    onChange={setRuleField}
                />
            </div>

            <EventsCard events={events} monitoringUrl={routes.monitoring} />

            {canEdit && dirty ? (
                <div className="ga-savebar">
                    <p>You have unsaved changes.</p>
                    <div className="ga-head-actions">
                        <button
                            type="button"
                            className="ga-btn"
                            disabled={saving}
                            onClick={() => {
                                setForm(cloneForm(saved));
                                setErrors({});
                            }}
                        >
                            Discard
                        </button>
                        <button type="button" className="ga-btn ga-btn-primary" onClick={save} disabled={saving}>
                            {saving ? <Spinner /> : null}
                            Save changes
                        </button>
                    </div>
                </div>
            ) : null}
        </div>
    );
}

export const mountAccessSettings = (mountNode = document.getElementById('settings-access-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    const payload = readPayload();
    if (!payload.form) {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<AccessSettingsPage payload={payload} />);
};
