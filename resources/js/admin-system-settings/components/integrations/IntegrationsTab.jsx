import React, { useMemo, useRef, useState } from 'react';
import { AlertTriangle, Eraser, KeyRound, PowerOff, Trash2 } from 'lucide-react';
import ConfirmationModal from '../ConfirmationModal.jsx';
import { Badge, Spinner, showToast } from '../ui.jsx';
import IntegrationsOverview from './IntegrationsOverview.jsx';
import IntegrationsTable from './IntegrationsTable.jsx';
import IntegrationDrawer from './IntegrationDrawer.jsx';
import { ApiKeysCard, IntegrationCategoriesCard, WebhookOverviewCard } from './IntegrationsCards.jsx';
import { IntegrationHealthCard, RecentIntegrationActivityCard } from './IntegrationsRail.jsx';
import { IntegrationIcon, StatusBadge } from './integrationsShared.jsx';
import {
    clearIntegrationCache,
    disableAllIntegrations,
    resetAllIntegrations,
    revokeAllIntegrationTokens,
    saveIntegration,
    testIntegration,
    toggleIntegration,
} from '../../services/integrationsApi.js';

export default function IntegrationsTab({ integrationsTab }) {
    const routes = integrationsTab.routes || {};

    const [state, setState] = useState(() => ({
        integrations: Array.isArray(integrationsTab.integrations) ? integrationsTab.integrations : [],
        categories: Array.isArray(integrationsTab.categories) ? integrationsTab.categories : [],
        overview: integrationsTab.overview || {},
        webhooks: integrationsTab.webhooks || { endpoints: [] },
        apiKeys: Array.isArray(integrationsTab.apiKeys) ? integrationsTab.apiKeys : [],
        health: integrationsTab.health || null,
        activity: Array.isArray(integrationsTab.activity) ? integrationsTab.activity : [],
        managed: integrationsTab.managed || {},
    }));

    const [pending, setPending] = useState({});
    const [errors, setErrors] = useState({});
    const [categoryFilter, setCategoryFilter] = useState('all');
    const [drawerKey, setDrawerKey] = useState(null);
    const [drawerSection, setDrawerSection] = useState('credentials');
    const [modal, setModal] = useState(null);
    const [confirmText, setConfirmText] = useState('');

    // The drawer's identity key forces a clean remount after saves that
    // change the field schema (e.g. a secret becoming "set").
    const drawerInstance = useRef(0);

    const applyFresh = (fresh) => {
        if (!fresh) {
            return;
        }
        setState((current) => ({
            ...current,
            integrations: Array.isArray(fresh.integrations) ? fresh.integrations : current.integrations,
            categories: Array.isArray(fresh.categories) ? fresh.categories : current.categories,
            overview: fresh.overview || current.overview,
            webhooks: fresh.webhooks || current.webhooks,
            apiKeys: Array.isArray(fresh.apiKeys) ? fresh.apiKeys : current.apiKeys,
            health: fresh.health || current.health,
            activity: Array.isArray(fresh.activity) ? fresh.activity : current.activity,
            managed: fresh.managed || current.managed,
        }));
    };

    const setPendingFlag = (key, value) => setPending((current) => ({ ...current, [key]: value }));

    const drawerIntegration = useMemo(
        () => state.integrations.find((row) => row.key === drawerKey) || null,
        [state.integrations, drawerKey],
    );

    const openDrawer = (key, section = 'credentials') => {
        drawerInstance.current += 1;
        setErrors({});
        setDrawerSection(section);
        setDrawerKey(key);
    };

    const closeDrawer = () => {
        setDrawerKey(null);
        setErrors({});
    };

    const handleSave = async (key, form) => {
        setPendingFlag(`save:${key}`, true);
        try {
            const response = await saveIntegration(routes.save, key, form);
            applyFresh(response?.integrationsTab);
            setErrors({});
            drawerInstance.current += 1;
            showToast(response?.message || 'Integration settings saved.');
            if (response?.warning) {
                showToast(response.warning, 'error');
            }
        } catch (error) {
            setErrors(error?.errors || {});
            applyFresh(error?.payload?.integrationsTab);
            showToast(error?.message || 'The integration settings could not be saved.', 'error');
        } finally {
            setPendingFlag(`save:${key}`, false);
        }
    };

    const handleTest = async (key) => {
        setPendingFlag(`test:${key}`, true);
        try {
            const response = await testIntegration(routes.test, key);
            applyFresh(response?.integrationsTab);
            showToast(response?.message || 'Connection test finished.');
        } catch (error) {
            // A failed test responds 422 but still carries the fresh
            // payload with the stored result.
            applyFresh(error?.payload?.integrationsTab);
            showToast(error?.message || 'Connection test failed.', 'error');
        } finally {
            setPendingFlag(`test:${key}`, false);
        }
    };

    const handleToggle = async (key, enabled) => {
        setPendingFlag(`toggle:${key}`, true);
        try {
            const response = await toggleIntegration(routes.toggle, key, enabled);
            applyFresh(response?.integrationsTab);
            showToast(response?.message || 'Integration updated.');
        } catch (error) {
            showToast(error?.message || 'The integration could not be updated.', 'error');
        } finally {
            setPendingFlag(`toggle:${key}`, false);
        }
    };

    const runDanger = async (key, action) => {
        setPendingFlag(key, true);
        try {
            const response = await action();
            applyFresh(response?.integrationsTab);
            showToast(response?.message || 'Done.');
            setModal(null);
            setConfirmText('');
        } catch (error) {
            showToast(error?.message || 'The action failed.', 'error');
        } finally {
            setPendingFlag(key, false);
        }
    };

    const closeModal = () => {
        setModal(null);
        setConfirmText('');
    };

    const notConfigured = state.integrations.filter((row) => !row.configured);

    return (
        <>
            <div className="sys-main-column sys-int-column">
                <IntegrationsOverview overview={state.overview} />

                <div className="sys-layout is-email sys-int-layout">
                    <div className="sys-main-column">
                        <IntegrationsTable
                            integrations={state.integrations}
                            categories={state.categories}
                            categoryFilter={categoryFilter}
                            onCategoryFilter={setCategoryFilter}
                            pending={pending}
                            legacyUrl={routes.legacyPage}
                            onConfigure={(key) => openDrawer(key)}
                            onTest={handleTest}
                            onToggle={handleToggle}
                            onLogs={(key) => openDrawer(key, 'logs')}
                            onAdd={() => setModal({ type: 'add' })}
                        />

                        <div className="sys-int-lower-grid">
                            <IntegrationCategoriesCard
                                categories={state.categories}
                                activeFilter={categoryFilter}
                                onFilter={setCategoryFilter}
                            />
                            <WebhookOverviewCard webhooks={state.webhooks} />
                            <ApiKeysCard
                                apiKeys={state.apiKeys}
                                managed={state.managed}
                                onRotate={(integrationKey) => openDrawer(integrationKey)}
                            />
                        </div>
                    </div>

                    <aside className="sys-side-column" aria-label="Integration status">
                        <IntegrationHealthCard
                            health={state.health}
                            onViewReport={() => setModal({ type: 'health-report' })}
                        />
                        <RecentIntegrationActivityCard
                            activity={state.activity}
                            integrations={state.integrations}
                            viewAllUrl={routes.eventsIndex}
                        />
                    </aside>
                </div>

                <section className="sys-panel sys-sec-dangerzone sys-eml-dangerzone" aria-labelledby="sys-int-danger-title">
                    <header className="sys-panel-head">
                        <div className="sys-panel-title sys-danger-title">
                            <AlertTriangle size={16} aria-hidden="true" />
                            <h2 id="sys-int-danger-title">Danger Zone</h2>
                        </div>
                    </header>
                    <p className="sys-danger-copy">
                        These actions affect every integration and system connectivity. Each one is recorded in the audit log.
                    </p>

                    <div className="sys-sec-danger-grid sys-int-danger-grid">
                        <div className="sys-sec-danger-panel">
                            <span className="sys-sec-danger-icon"><PowerOff size={15} aria-hidden="true" /></span>
                            <strong>Disable All Integrations</strong>
                            <p>Switch off every integration that has an on/off switch. Credentials are kept.</p>
                            <button
                                type="button"
                                className="sys-button-danger is-solid sys-sec-small-button"
                                onClick={() => setModal({ type: 'disable-all' })}
                                disabled={pending.disableAll}
                            >
                                {pending.disableAll ? <Spinner size={13} /> : null}
                                Disable All
                            </button>
                        </div>

                        <div className="sys-sec-danger-panel">
                            <span className="sys-sec-danger-icon"><Eraser size={15} aria-hidden="true" /></span>
                            <strong>Clear Integration Cache</strong>
                            <p>Clear cached settings and configuration so saved values are re-read.</p>
                            <button
                                type="button"
                                className="sys-button-danger is-solid sys-sec-small-button"
                                onClick={() => setModal({ type: 'clear-cache' })}
                                disabled={pending.clearCache}
                            >
                                {pending.clearCache ? <Spinner size={13} /> : null}
                                Clear Cache
                            </button>
                        </div>

                        <div className="sys-sec-danger-panel">
                            <span className="sys-sec-danger-icon"><KeyRound size={15} aria-hidden="true" /></span>
                            <strong>Revoke All Tokens</strong>
                            <p>Permanently delete every stored integration secret and API token.</p>
                            <button
                                type="button"
                                className="sys-button-danger is-solid sys-sec-small-button"
                                onClick={() => setModal({ type: 'revoke-tokens' })}
                                disabled={pending.revokeTokens}
                            >
                                {pending.revokeTokens ? <Spinner size={13} /> : null}
                                Revoke All
                            </button>
                        </div>

                        <div className="sys-sec-danger-panel">
                            <span className="sys-sec-danger-icon"><Trash2 size={15} aria-hidden="true" /></span>
                            <strong>Delete All Integrations</strong>
                            <p>Remove every saved integration setting. Server configuration values apply again.</p>
                            <button
                                type="button"
                                className="sys-button-danger is-solid sys-sec-small-button"
                                onClick={() => setModal({ type: 'reset-all' })}
                                disabled={pending.resetAll}
                            >
                                {pending.resetAll ? <Spinner size={13} /> : null}
                                Delete All
                            </button>
                        </div>
                    </div>
                </section>
            </div>

            {drawerIntegration ? (
                <IntegrationDrawer
                    key={`${drawerIntegration.key}-${drawerInstance.current}-${drawerSection}`}
                    integration={drawerIntegration}
                    initialSection={drawerSection}
                    webhooks={state.webhooks}
                    routes={routes}
                    pending={pending}
                    errors={errors}
                    onClose={closeDrawer}
                    onSave={handleSave}
                    onTest={handleTest}
                    onToggle={handleToggle}
                />
            ) : null}

            <ConfirmationModal
                open={modal?.type === 'add'}
                title="Add Integration"
                confirmLabel="Close"
                onCancel={closeModal}
                onConfirm={closeModal}
            >
                {notConfigured.length === 0 ? (
                    <p>
                        Every integration in the platform catalogue is already configured. New integration types are
                        added with a platform update.
                    </p>
                ) : (
                    <>
                        <p>These integrations are available but not configured yet. Pick one to connect it:</p>
                        <ul className="sys-int-catalog">
                            {notConfigured.map((row) => (
                                <li key={row.key}>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            closeModal();
                                            openDrawer(row.key);
                                        }}
                                    >
                                        <IntegrationIcon icon={row.icon} accent={row.accent} />
                                        <span>
                                            <strong>{row.name}</strong>
                                            <small>{row.description}</small>
                                        </span>
                                        <StatusBadge status={row.status} />
                                    </button>
                                </li>
                            ))}
                        </ul>
                    </>
                )}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'health-report'}
                title="Integration Health Report"
                confirmLabel="Close"
                onCancel={closeModal}
                onConfirm={closeModal}
            >
                {state.health?.checks?.length ? (
                    <ul className="sys-eml-report-list">
                        {state.health.checks.map((check) => (
                            <li key={check.key} className={`is-${check.status}`}>
                                <div className="sys-eml-report-head">
                                    <strong>{check.label}</strong>
                                    <Badge tone={check.status === 'pass' ? 'green' : (check.status === 'warn' ? 'amber' : (check.status === 'fail' ? 'red' : 'neutral'))}>
                                        {check.status === 'pass' ? 'Pass' : (check.status === 'warn' ? 'Check' : (check.status === 'fail' ? 'Fail' : 'Not run'))}
                                    </Badge>
                                </div>
                                <p>{check.detail}</p>
                            </li>
                        ))}
                    </ul>
                ) : (
                    <p>No checks have run yet.</p>
                )}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'disable-all'}
                title="Disable All Integrations"
                confirmLabel="Disable All Integrations"
                tone="danger"
                loading={Boolean(pending.disableAll)}
                confirmDisabled={confirmText.trim().toUpperCase() !== 'DISABLE'}
                onCancel={closeModal}
                onConfirm={() => runDanger('disableAll', () => disableAllIntegrations(routes.disableAll, confirmText.trim()))}
            >
                <p>
                    Platform billing, Mailcast, Turnstile, Cloudflare SaaS and Mailcow provisioning are switched
                    off. Twilio, outbound email and launch automation have no switch and stay active while their
                    credentials are configured. Saved credentials are kept.
                </p>
                <label className="sys-field sys-sec-modal-field">
                    <span className="sys-field-label">Type DISABLE to confirm</span>
                    <input
                        type="text"
                        value={confirmText}
                        placeholder="DISABLE"
                        autoComplete="off"
                        onChange={(event) => setConfirmText(event.target.value)}
                    />
                </label>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'clear-cache'}
                title="Clear Integration Cache"
                confirmLabel="Clear Cache"
                loading={Boolean(pending.clearCache)}
                onCancel={closeModal}
                onConfirm={() => runDanger('clearCache', () => clearIntegrationCache(routes.clearCache))}
            >
                <p>
                    Cached settings, configuration and compiled views are cleared so every integration re-reads
                    its saved values. No credentials or settings are changed.
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'revoke-tokens'}
                title="Revoke All Tokens"
                confirmLabel="Revoke All Tokens"
                tone="danger"
                loading={Boolean(pending.revokeTokens)}
                confirmDisabled={confirmText.trim().toUpperCase() !== 'REVOKE'}
                onCancel={closeModal}
                onConfirm={() => runDanger('revokeTokens', () => revokeAllIntegrationTokens(routes.revokeTokens, confirmText.trim()))}
            >
                <p>
                    Every stored secret is permanently deleted — Stripe keys, the Twilio auth token, Cloudflare,
                    NodePanel, Vultr and GitHub tokens, SMTP and Mailcow credentials. Each integration stops
                    working until new credentials are entered. This cannot be undone.
                </p>
                <label className="sys-field sys-sec-modal-field">
                    <span className="sys-field-label">Type REVOKE to confirm</span>
                    <input
                        type="text"
                        value={confirmText}
                        placeholder="REVOKE"
                        autoComplete="off"
                        onChange={(event) => setConfirmText(event.target.value)}
                    />
                </label>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'reset-all'}
                title="Delete All Integrations"
                confirmLabel="Delete All Integration Settings"
                tone="danger"
                loading={Boolean(pending.resetAll)}
                confirmDisabled={confirmText.trim().toUpperCase() !== 'DELETE'}
                onCancel={closeModal}
                onConfirm={() => runDanger('resetAll', () => resetAllIntegrations(routes.reset, confirmText.trim()))}
            >
                <p>
                    Every integration setting saved on this page is removed — credentials, toggles and connection
                    test history. The values from the server configuration apply again. The legacy Platform
                    Integrations page uses the same settings, so it is affected too. This cannot be undone.
                </p>
                <label className="sys-field sys-sec-modal-field">
                    <span className="sys-field-label">Type DELETE to confirm</span>
                    <input
                        type="text"
                        value={confirmText}
                        placeholder="DELETE"
                        autoComplete="off"
                        onChange={(event) => setConfirmText(event.target.value)}
                    />
                </label>
            </ConfirmationModal>
        </>
    );
}
