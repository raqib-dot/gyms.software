import React, { useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import '../../css/admin-system-settings.css';
import SettingsPageHeader from './components/SettingsPageHeader.jsx';
import SettingsTabs from './components/SettingsTabs.jsx';
import GeneralSettingsCard from './components/GeneralSettingsCard.jsx';
import RuntimeBehaviorCard from './components/RuntimeBehaviorCard.jsx';
import QuickActionsCard from './components/QuickActionsCard.jsx';
import DangerZoneCard from './components/DangerZoneCard.jsx';
import SystemOverviewCard from './components/SystemOverviewCard.jsx';
import HealthStatusCard, { HEALTH_CHECKS } from './components/HealthStatusCard.jsx';
import RecentSystemEventsCard from './components/RecentSystemEventsCard.jsx';
import ConfirmationModal from './components/ConfirmationModal.jsx';
import QueueStatusModal from './components/QueueStatusModal.jsx';
import { PlaceholderTab, placeholderTabContent } from './components/SecondaryTabs.jsx';
import SecurityTab from './components/security/SecurityTab.jsx';
import MaintenanceTab from './components/maintenance/MaintenanceTab.jsx';
import LocalizationTab from './components/localization/LocalizationTab.jsx';
import EmailTab from './components/email/EmailTab.jsx';
import SmsTab from './components/sms/SmsTab.jsx';
import BillingTab from './components/billing/BillingTab.jsx';
import IntegrationsTab from './components/integrations/IntegrationsTab.jsx';
import AdvancedTab from './components/advanced/AdvancedTab.jsx';
import { showToast } from './components/ui.jsx';
import {
    clearSystemCache,
    fetchSystemEvents,
    purgeSoftDeletedRows,
    runHealthCheck,
    runMigrations,
    saveSystemSettings,
    setMaintenanceMode,
} from './services/systemSettingsApi.js';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-system-settings-props');
    if (!payloadNode?.textContent) {
        return {};
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch {
        return {};
    }
};

const asString = (value) => (value === null || value === undefined ? '' : String(value));

const buildFormState = (settings = {}) => ({
    app_name: asString(settings.app_name),
    app_url: asString(settings.app_url),
    debug_mode: Boolean(settings.debug_mode),
    localization_ip_country_enabled: Boolean(settings.localization_ip_country_enabled),
    localization_accept_language_enabled: Boolean(settings.localization_accept_language_enabled),
    localization_country_locale_map_json: asString(settings.localization_country_locale_map_json || '{}'),
});

const serialiseForCompare = (value) => JSON.stringify(value, Object.keys(value).sort());

const validateSettingsForm = (formState) => {
    const errors = {};

    if (!formState.app_name.trim()) {
        errors.app_name = ['Application name is required.'];
    }

    const rawMap = formState.localization_country_locale_map_json.trim();
    if (rawMap !== '') {
        let parsed;
        try {
            parsed = JSON.parse(rawMap);
        } catch {
            errors.localization_country_locale_map_json = ['Country to locale map must be valid JSON.'];
            return errors;
        }

        if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
            errors.localization_country_locale_map_json = ['Country to locale map must be a JSON object.'];
            return errors;
        }

        for (const [countryCode, locale] of Object.entries(parsed)) {
            if (!/^[A-Za-z]{2}$/.test(countryCode)) {
                errors.localization_country_locale_map_json = [
                    `Invalid country code "${countryCode}". Use 2-letter country codes like ES, BR, DE.`,
                ];
                return errors;
            }

            if (typeof locale !== 'string' || locale.trim() === '') {
                errors.localization_country_locale_map_json = [
                    `Country "${countryCode}" must map to a locale string.`,
                ];
                return errors;
            }
        }
    }

    return errors;
};

const initialHealthState = () => ({
    checks: Object.fromEntries(HEALTH_CHECKS.map(({ key }) => [key, { status: 'unknown', message: '' }])),
    checkedAt: null,
    error: '',
});

const checkingHealthState = () => ({
    checks: Object.fromEntries(HEALTH_CHECKS.map(({ key }) => [key, { status: 'checking', message: '' }])),
    checkedAt: null,
    error: '',
});

function SystemSettingsPage({ payload = {} }) {
    const routes = payload.routes || {};
    const activeTab = payload.activeTab || 'general';
    const isProduction = Boolean(payload.isProduction);
    const debugInitiallyEnabled = Boolean(payload.settings?.debug_mode);

    const [formState, setFormState] = useState(() => buildFormState(payload.settings));
    const [initialState, setInitialState] = useState(() => buildFormState(payload.settings));
    const [errors, setErrors] = useState({});
    const [isSaving, setIsSaving] = useState(false);

    const [maintenance, setMaintenance] = useState(() => ({ enabled: Boolean(payload.maintenance?.enabled) }));
    const [maintenancePending, setMaintenancePending] = useState(false);

    const [overview, setOverview] = useState(() => payload.overview || {});
    const [events, setEvents] = useState(() => (Array.isArray(payload.events) ? payload.events : []));

    const [health, setHealth] = useState(initialHealthState);
    const [healthRunning, setHealthRunning] = useState(false);

    const [actionLoading, setActionLoading] = useState({ cache: false, migrations: false, queue: false });
    const [queueModalOpen, setQueueModalOpen] = useState(false);

    const [purgeText, setPurgeText] = useState('');
    const [purging, setPurging] = useState(false);

    const [modal, setModal] = useState(null);
    const healthRanOnce = useRef(false);

    const isDirty = useMemo(
        () => serialiseForCompare(formState) !== serialiseForCompare(initialState),
        [formState, initialState],
    );

    const setField = (name, value) => {
        setFormState((current) => ({ ...current, [name]: value }));
        setErrors((current) => {
            if (!current[name]) {
                return current;
            }

            const next = { ...current };
            delete next[name];
            return next;
        });
    };

    useEffect(() => {
        const onBeforeUnload = (event) => {
            if (!isDirty) {
                return;
            }

            event.preventDefault();
            event.returnValue = '';
        };

        window.addEventListener('beforeunload', onBeforeUnload);
        return () => window.removeEventListener('beforeunload', onBeforeUnload);
    }, [isDirty]);

    const applyEvents = (nextEvents) => {
        if (Array.isArray(nextEvents)) {
            setEvents(nextEvents);
        }
    };

    const executeHealthCheck = async () => {
        if (healthRunning) {
            return;
        }

        setHealthRunning(true);
        setHealth(checkingHealthState());

        try {
            const response = await runHealthCheck(routes.healthCheck);
            setHealth({
                checks: { ...initialHealthState().checks, ...(response?.checks || {}) },
                checkedAt: response?.checkedAt || new Date().toISOString(),
                error: '',
            });

            const failed = Object.values(response?.checks || {}).filter((check) => check?.status === 'failed');
            if (failed.length > 0) {
                showToast(`Health check finished — ${failed.length} check(s) failed.`, 'error');
            }
        } catch (error) {
            setHealth({
                checks: Object.fromEntries(HEALTH_CHECKS.map(({ key }) => [
                    key,
                    { status: 'unknown', message: '' },
                ])),
                checkedAt: null,
                error: error?.message || 'Health check request failed.',
            });
            showToast(error?.message || 'Health check request failed.', 'error');
        } finally {
            setHealthRunning(false);
        }
    };

    useEffect(() => {
        if (healthRanOnce.current || !routes.healthCheck || activeTab === 'security') {
            return;
        }

        healthRanOnce.current = true;
        void executeHealthCheck();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const handleSave = async (event) => {
        event.preventDefault();
        if (isSaving) {
            return;
        }

        const validationErrors = validateSettingsForm(formState);
        if (Object.keys(validationErrors).length > 0) {
            setErrors(validationErrors);
            showToast('Check the highlighted fields and try again.', 'error');
            return;
        }

        setIsSaving(true);
        try {
            const response = await saveSystemSettings(routes.updateSystem, {
                app_name: formState.app_name.trim(),
                debug_mode: formState.debug_mode,
                localization_ip_country_enabled: formState.localization_ip_country_enabled,
                localization_accept_language_enabled: formState.localization_accept_language_enabled,
                localization_country_locale_map_json: formState.localization_country_locale_map_json,
            });

            const nextState = response?.settings ? buildFormState(response.settings) : formState;
            setFormState(nextState);
            setInitialState(nextState);
            setErrors({});
            if (response?.overview) {
                setOverview(response.overview);
            }
            applyEvents(response?.events);
            showToast(response?.message || 'Settings saved.');
        } catch (error) {
            setErrors(error?.errors || {});
            showToast(error?.message || 'Settings could not be saved.', 'error');
        } finally {
            setIsSaving(false);
        }
    };

    const requestMaintenanceToggle = (nextEnabled) => {
        setModal({ type: nextEnabled ? 'maintenance-on' : 'maintenance-off' });
    };

    const confirmMaintenanceToggle = async () => {
        const nextEnabled = modal?.type === 'maintenance-on';
        setMaintenancePending(true);

        try {
            const response = await setMaintenanceMode(routes.maintenance, nextEnabled);
            setMaintenance({ enabled: Boolean(response?.maintenance?.enabled) });
            applyEvents(response?.events);
            showToast(response?.message || 'Maintenance mode updated.');
            setModal(null);
        } catch (error) {
            showToast(error?.message || 'Maintenance mode could not be updated.', 'error');
        } finally {
            setMaintenancePending(false);
        }
    };

    const handleClearCache = async () => {
        if (actionLoading.cache) {
            return;
        }

        setActionLoading((current) => ({ ...current, cache: true }));
        try {
            const response = await clearSystemCache(routes.clearCache);
            applyEvents(response?.events);
            showToast(response?.message || 'Caches cleared.');
        } catch (error) {
            showToast(error?.message || 'Caches could not be cleared.', 'error');
        } finally {
            setActionLoading((current) => ({ ...current, cache: false }));
        }
    };

    const confirmRunMigrations = async () => {
        setActionLoading((current) => ({ ...current, migrations: true }));
        setModal(null);

        try {
            const response = await runMigrations(routes.runMigrations);
            applyEvents(response?.events);
            showToast(response?.message || 'Migrations finished.');
        } catch (error) {
            showToast(error?.message || 'Migrations failed.', 'error');
        } finally {
            setActionLoading((current) => ({ ...current, migrations: false }));
        }
    };

    const confirmPurge = async () => {
        setPurging(true);

        try {
            const response = await purgeSoftDeletedRows(routes.purgeSoftDeletes, purgeText.trim());
            setPurgeText('');
            setModal(null);
            showToast(response?.message || 'Soft-delete purge complete.');

            try {
                const eventsResponse = await fetchSystemEvents(routes.events);
                applyEvents(eventsResponse?.events);
            } catch {
                // The purge succeeded; a failed events refresh should not surface as an error.
            }
        } catch (error) {
            showToast(error?.message || 'Soft-delete purge failed.', 'error');
        } finally {
            setPurging(false);
        }
    };

    const renderGeneralTab = () => (
        <div className="sys-main-column">
            <form className="sys-form-column" onSubmit={handleSave} noValidate>
                <GeneralSettingsCard
                    formState={formState}
                    setField={setField}
                    errors={errors}
                    isDirty={isDirty}
                    isSaving={isSaving}
                    integrationsUrl={routes.integrations}
                />
                <RuntimeBehaviorCard
                    formState={formState}
                    setField={setField}
                    errors={errors}
                    isProduction={isProduction}
                    debugInitiallyEnabled={debugInitiallyEnabled}
                    maintenanceEnabled={maintenance.enabled}
                    maintenancePending={maintenancePending}
                    onMaintenanceToggle={requestMaintenanceToggle}
                />
            </form>
            <QuickActionsCard
                actionLoading={actionLoading}
                onClearCache={handleClearCache}
                onRunMigrations={() => setModal({ type: 'migrations' })}
                onQueueStatus={() => setQueueModalOpen(true)}
            />
            <DangerZoneCard
                purgeText={purgeText}
                setPurgeText={setPurgeText}
                purging={purging}
                onPurge={() => setModal({ type: 'purge' })}
            />
        </div>
    );

    const renderSecondaryTab = () => {
        const content = placeholderTabContent(activeTab, routes);
        return (
            <div className="sys-main-column">
                <PlaceholderTab title={content.title} text={content.text} links={content.links} />
            </div>
        );
    };

    if (activeTab === 'security' && payload.security) {
        return (
            <div className="admin-system-settings-react">
                <SettingsPageHeader
                    integrationsUrl={routes.integrations}
                    subtitle="Configure system-wide security controls and access policies"
                />
                <SettingsTabs activeTab={activeTab} routes={routes} />
                <SecurityTab security={payload.security} />
            </div>
        );
    }

    if (activeTab === 'maintenance' && payload.maintenanceTab) {
        return (
            <div className="admin-system-settings-react">
                <SettingsPageHeader
                    integrationsUrl={routes.integrations}
                    subtitle="Configure maintenance operations, downtime controls and recovery tools"
                />
                <SettingsTabs activeTab={activeTab} routes={routes} />
                <MaintenanceTab maintenance={payload.maintenanceTab} />
            </div>
        );
    }

    if (activeTab === 'email' && payload.emailTab) {
        return (
            <div className="admin-system-settings-react">
                <SettingsPageHeader
                    integrationsUrl={routes.integrations}
                    subtitle="Configure email services, templates, notifications and delivery preferences"
                />
                <SettingsTabs activeTab={activeTab} routes={routes} />
                <EmailTab email={payload.emailTab} />
            </div>
        );
    }

    if (activeTab === 'sms' && payload.smsTab) {
        return (
            <div className="admin-system-settings-react">
                <SettingsPageHeader
                    integrationsUrl={routes.integrations}
                    subtitle="Configure SMS gateway, templates, notifications and messaging preferences"
                />
                <SettingsTabs activeTab={activeTab} routes={routes} />
                <SmsTab sms={payload.smsTab} />
            </div>
        );
    }

    if (activeTab === 'billing' && payload.billingTab) {
        return (
            <div className="admin-system-settings-react">
                <SettingsPageHeader
                    integrationsUrl={routes.integrations}
                    subtitle="Configure billing providers, invoices, subscriptions, taxes and payment preferences"
                />
                <SettingsTabs activeTab={activeTab} routes={routes} />
                <BillingTab billing={payload.billingTab} />
            </div>
        );
    }

    if (activeTab === 'integrations' && payload.integrationsTab) {
        return (
            <div className="admin-system-settings-react">
                <SettingsPageHeader
                    integrationsUrl={routes.integrations}
                    subtitle="Manage external services, APIs and third-party integrations"
                />
                <SettingsTabs activeTab={activeTab} routes={routes} />
                <IntegrationsTab integrationsTab={payload.integrationsTab} />
            </div>
        );
    }

    if (activeTab === 'advanced' && payload.advancedTab) {
        return (
            <div className="admin-system-settings-react">
                <SettingsPageHeader
                    integrationsUrl={routes.integrations}
                    subtitle="Configure advanced platform controls, performance, automation and developer options"
                />
                <SettingsTabs activeTab={activeTab} routes={routes} />
                <AdvancedTab advancedTab={payload.advancedTab} />
            </div>
        );
    }

    if (activeTab === 'localization' && payload.localizationTab) {
        return (
            <div className="admin-system-settings-react">
                <SettingsPageHeader
                    integrationsUrl={routes.integrations}
                    subtitle="Configure language, regional formats, timezones and translation settings"
                />
                <SettingsTabs activeTab={activeTab} routes={routes} />
                <LocalizationTab localization={payload.localizationTab} />
            </div>
        );
    }

    return (
        <div className="admin-system-settings-react">
            <SettingsPageHeader integrationsUrl={routes.integrations} />
            <SettingsTabs activeTab={activeTab} routes={routes} />

            <div className="sys-layout">
                {activeTab === 'general' ? renderGeneralTab() : renderSecondaryTab()}

                <aside className="sys-side-column" aria-label="System status">
                    <SystemOverviewCard overview={overview} />
                    <HealthStatusCard health={health} running={healthRunning} onRun={executeHealthCheck} />
                    <RecentSystemEventsCard events={events} viewAllUrl={routes.eventsIndex} />
                </aside>
            </div>

            <ConfirmationModal
                open={modal?.type === 'maintenance-on' || modal?.type === 'maintenance-off'}
                title={modal?.type === 'maintenance-on' ? 'Enable Maintenance Mode' : 'Disable Maintenance Mode'}
                confirmLabel={modal?.type === 'maintenance-on' ? 'Enable Maintenance Mode' : 'Disable Maintenance Mode'}
                tone={modal?.type === 'maintenance-on' ? 'danger' : 'primary'}
                loading={maintenancePending}
                onCancel={() => setModal(null)}
                onConfirm={confirmMaintenanceToggle}
            >
                {modal?.type === 'maintenance-on' ? (
                    <p>
                        Public access will be temporarily unavailable — visitors, gym owners, and staff will see
                        the maintenance page. Software administrators, sign-in pages, kiosks, and payment
                        webhooks keep working. You can turn this off again at any time.
                    </p>
                ) : (
                    <p>
                        The public platform will become available again for all visitors, gym owners, and staff.
                    </p>
                )}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'migrations'}
                title="Run Migrations"
                confirmLabel="Run Migrations"
                loading={actionLoading.migrations}
                onCancel={() => setModal(null)}
                onConfirm={confirmRunMigrations}
            >
                <p>
                    This runs every outstanding database migration on this {payload.environment || 'current'}{' '}
                    environment straight away. Make sure a backup exists before running migrations in production.
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'purge'}
                title="Purge Soft-Deleted Rows"
                confirmLabel="Permanently delete rows"
                tone="danger"
                loading={purging}
                onCancel={() => setModal(null)}
                onConfirm={confirmPurge}
            >
                <p>
                    This permanently deletes <strong>every soft-deleted row</strong> in every table with a{' '}
                    <code>deleted_at</code> column, across the entire database. The rows cannot be recovered.
                </p>
            </ConfirmationModal>

            <QueueStatusModal
                open={queueModalOpen}
                url={routes.queueStatus}
                links={{ syncQueue: routes.syncQueue, mailQueue: routes.mailQueue }}
                onClose={() => setQueueModalOpen(false)}
            />
        </div>
    );
}

export const mountAdminSystemSettings = (mountNode = document.getElementById('admin-system-settings-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<SystemSettingsPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminSystemSettings());
} else {
    mountAdminSystemSettings();
}
