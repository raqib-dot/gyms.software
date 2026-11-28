import React, { useState } from 'react';
import { Copy } from 'lucide-react';
import ConfirmationModal from '../ConfirmationModal.jsx';
import { Badge, Spinner, showToast } from '../ui.jsx';
import MaintenanceOverview from './MaintenanceOverview.jsx';
import {
    AccessSafetyCard,
    MaintenanceControlsCard,
    NotificationsCard,
    OperationsRecoveryCard,
    PublicSignupsCard,
    SchedulingCard,
    VisitorExperienceCard,
} from './MaintenanceCards.jsx';
import {
    MaintenanceHealthCard,
    RecentMaintenanceEventsCard,
    UpcomingMaintenanceCard,
} from './MaintenanceRail.jsx';
import {
    MaintenanceChecklist,
    MaintenanceDangerZone,
    MaintenanceQuickActions,
} from './MaintenanceActions.jsx';
import { clearSystemCache, runHealthCheck, setMaintenanceMode } from '../../services/systemSettingsApi.js';
import { setReadOnlyMode } from '../../services/securityApi.js';
import {
    createMaintenanceBackup,
    forceEnterMaintenance,
    revokeBypassToken,
    rotateBypassToken,
    runMaintenancePreflight,
    saveMaintenanceSection,
    sendTestNotice,
    setQueuePaused,
} from '../../services/maintenanceApi.js';

const asString = (value) => (value === null || value === undefined ? '' : String(value));

const buildFormState = (settings = {}) => ({
    retry_after_seconds: asString(settings.retry_after_seconds),
    allow_ips: Boolean(settings.allow_ips),
    allowed_ips: asString(settings.allowed_ips),
    require_confirm_phrase: Boolean(settings.require_confirm_phrase),
    auto_logout_users: Boolean(settings.auto_logout_users),

    signups_enabled: settings.signups_enabled === undefined ? true : Boolean(settings.signups_enabled),
    signups_closed_message: asString(settings.signups_closed_message),

    schedule_enabled: Boolean(settings.schedule_enabled),
    schedule_start_date: asString(settings.schedule_start_date),
    schedule_start_time: asString(settings.schedule_start_time),
    schedule_end_date: asString(settings.schedule_end_date),
    schedule_end_time: asString(settings.schedule_end_time),
    schedule_timezone: asString(settings.schedule_timezone) || 'UTC',
    schedule_recurrence: asString(settings.schedule_recurrence) || 'one_time',
    schedule_auto_disable: Boolean(settings.schedule_auto_disable),
    schedule_note: asString(settings.schedule_note),

    page_title: asString(settings.page_title),
    page_headline: asString(settings.page_headline),
    page_message: asString(settings.page_message),
    page_support_email: asString(settings.page_support_email),
    page_status_url: asString(settings.page_status_url),
    page_show_eta: Boolean(settings.page_show_eta),
    page_show_branding: Boolean(settings.page_show_branding),

    ops_backup_before: Boolean(settings.ops_backup_before),
    ops_drain_queue: Boolean(settings.ops_drain_queue),
    ops_pause_queue: Boolean(settings.ops_pause_queue),
    ops_run_migrations: Boolean(settings.ops_run_migrations),
    ops_clear_app_cache: Boolean(settings.ops_clear_app_cache),
    ops_clear_config_cache: Boolean(settings.ops_clear_config_cache),
    ops_health_check_after: Boolean(settings.ops_health_check_after),

    notify_email_admins: Boolean(settings.notify_email_admins),
    notify_email_gym_owners: Boolean(settings.notify_email_gym_owners),
    notify_lead_minutes: asString(settings.notify_lead_minutes),
    notify_subject: asString(settings.notify_subject),
    notify_message: asString(settings.notify_message),
});

const buildOpsState = (settings = {}) => ({
    maintenance: Boolean(settings.maintenance),
    read_only: Boolean(settings.read_only),
    bypass_token_set: Boolean(settings.bypass_token_set),
    queue_paused: Boolean(settings.queue_paused),
});

const isValidIpOrCidr = (candidate) => {
    const [ip, prefix, extra] = candidate.split('/');
    if (extra !== undefined) {
        return false;
    }

    const v4 = /^(25[0-5]|2[0-4]\d|1?\d?\d)(\.(25[0-5]|2[0-4]\d|1?\d?\d)){3}$/.test(ip);
    const v6 = /^[0-9a-fA-F:]+$/.test(ip) && ip.includes(':');
    if (!v4 && !v6) {
        return false;
    }

    if (prefix === undefined) {
        return true;
    }

    if (!/^\d{1,3}$/.test(prefix)) {
        return false;
    }

    const bits = Number(prefix);
    return v4 ? bits >= 0 && bits <= 32 : bits >= 0 && bits <= 128;
};

const intInRange = (raw, min, max) => {
    const value = Number(raw);
    return Number.isInteger(value) && value >= min && value <= max;
};

const validateSection = (section, form) => {
    const errors = {};

    if (section === 'controls' && !intInRange(form.retry_after_seconds, 30, 86400)) {
        errors.retry_after_seconds = ['Retry-After must be between 30 and 86400 seconds.'];
    }

    if (section === 'signups' && form.signups_closed_message.trim() === '') {
        errors.signups_closed_message = ['Tell visitors what to expect while signups are closed.'];
    }

    if (section === 'schedule' && form.schedule_enabled) {
        [
            ['schedule_start_date', 'Start date is required.'],
            ['schedule_start_time', 'Start time is required.'],
            ['schedule_end_date', 'End date is required.'],
            ['schedule_end_time', 'End time is required.'],
        ].forEach(([name, message]) => {
            if (form[name].trim() === '') {
                errors[name] = [message];
            }
        });

        if (Object.keys(errors).length === 0) {
            const start = new Date(`${form.schedule_start_date}T${form.schedule_start_time}`);
            const end = new Date(`${form.schedule_end_date}T${form.schedule_end_time}`);
            if (end <= start) {
                errors.schedule_end_time = ['The end must be after the start.'];
            }
        }
    }

    if (section === 'visitor') {
        if (form.page_title.trim() === '') {
            errors.page_title = ['A page title is required.'];
        }
        if (form.page_headline.trim() === '') {
            errors.page_headline = ['A headline is required.'];
        }
        if (form.page_message.trim() === '') {
            errors.page_message = ['A message is required.'];
        }
        const email = form.page_support_email.trim();
        if (email !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
            errors.page_support_email = ['Enter a valid email address.'];
        }
        const url = form.page_status_url.trim();
        if (url !== '' && !url.startsWith('https://')) {
            errors.page_status_url = ['The status page URL must start with https://'];
        }
    }

    if (section === 'notifications') {
        if (!intInRange(form.notify_lead_minutes, 0, 10080)) {
            errors.notify_lead_minutes = ['Lead time must be between 0 and 10080 minutes.'];
        }
        if (form.notify_subject.trim() === '') {
            errors.notify_subject = ['A subject is required.'];
        }
        if (form.notify_message.trim() === '') {
            errors.notify_message = ['A message is required.'];
        }
    }

    if (section === 'access') {
        const seen = new Set();
        const lines = form.allowed_ips.split(/\r\n|\r|\n/);
        for (let i = 0; i < lines.length; i += 1) {
            const line = lines[i].trim();
            if (line === '') {
                continue;
            }

            if (!isValidIpOrCidr(line)) {
                errors.allowed_ips = [`Line ${i + 1} is not a valid IP address or CIDR range.`];
                break;
            }

            if (seen.has(line)) {
                errors.allowed_ips = [`Duplicate entry: ${line}`];
                break;
            }

            seen.add(line);
        }
    }

    return errors;
};

const sectionPayload = (section, form) => {
    switch (section) {
        case 'controls':
            return {
                retry_after_seconds: Number(form.retry_after_seconds),
                allow_ips: form.allow_ips,
            };
        case 'signups':
            return {
                signups_enabled: form.signups_enabled,
                signups_closed_message: form.signups_closed_message.trim(),
            };
        case 'schedule':
            return {
                schedule_enabled: form.schedule_enabled,
                schedule_start_date: form.schedule_start_date,
                schedule_start_time: form.schedule_start_time,
                schedule_end_date: form.schedule_end_date,
                schedule_end_time: form.schedule_end_time,
                schedule_timezone: form.schedule_timezone,
                schedule_recurrence: form.schedule_recurrence,
                schedule_auto_disable: form.schedule_auto_disable,
                schedule_note: form.schedule_note,
            };
        case 'visitor':
            return {
                page_title: form.page_title.trim(),
                page_headline: form.page_headline.trim(),
                page_message: form.page_message.trim(),
                page_support_email: form.page_support_email.trim(),
                page_status_url: form.page_status_url.trim(),
                page_show_eta: form.page_show_eta,
                page_show_branding: form.page_show_branding,
            };
        case 'operations':
            return {
                ops_backup_before: form.ops_backup_before,
                ops_drain_queue: form.ops_drain_queue,
                ops_pause_queue: form.ops_pause_queue,
                ops_run_migrations: form.ops_run_migrations,
                ops_clear_app_cache: form.ops_clear_app_cache,
                ops_clear_config_cache: form.ops_clear_config_cache,
                ops_health_check_after: form.ops_health_check_after,
            };
        case 'notifications':
            return {
                notify_email_admins: form.notify_email_admins,
                notify_email_gym_owners: form.notify_email_gym_owners,
                notify_lead_minutes: Number(form.notify_lead_minutes),
                notify_subject: form.notify_subject.trim(),
                notify_message: form.notify_message.trim(),
            };
        case 'access':
        default:
            return {
                allowed_ips: form.allowed_ips,
                require_confirm_phrase: form.require_confirm_phrase,
                auto_logout_users: form.auto_logout_users,
            };
    }
};

export default function MaintenanceTab({ maintenance }) {
    const routes = maintenance.routes || {};
    const managed = maintenance.managed || {};
    const timezones = Array.isArray(maintenance.timezones) ? maintenance.timezones : ['UTC'];
    const confirmPhrase = maintenance.confirmPhrase || 'MAINTENANCE';

    const [form, setForm] = useState(() => buildFormState(maintenance.settings));
    const [ops, setOps] = useState(() => buildOpsState(maintenance.settings));
    const [overview, setOverview] = useState(() => maintenance.overview || {});
    const [checklist, setChecklist] = useState(() => (Array.isArray(maintenance.checklist) ? maintenance.checklist : []));
    const [events, setEvents] = useState(() => (Array.isArray(maintenance.events) ? maintenance.events : []));
    const [health, setHealth] = useState(() => maintenance.health || null);

    const [errors, setErrors] = useState({});
    const [savingSection, setSavingSection] = useState(null);
    const [pending, setPending] = useState({});
    const [modal, setModal] = useState(null);
    const [forcePhrase, setForcePhrase] = useState('');
    const [revealedToken, setRevealedToken] = useState('');

    const setField = (name, value) => {
        setForm((current) => ({ ...current, [name]: value }));
        setErrors((current) => {
            if (!current[name]) {
                return current;
            }

            const next = { ...current };
            delete next[name];
            return next;
        });
    };

    const setPendingFlag = (key, value) => setPending((current) => ({ ...current, [key]: value }));

    const applyFresh = (fresh) => {
        if (!fresh) {
            return;
        }

        if (fresh.settings) {
            setOps(buildOpsState(fresh.settings));
        }
        if (fresh.overview) {
            setOverview(fresh.overview);
        }
        if (Array.isArray(fresh.checklist)) {
            setChecklist(fresh.checklist);
        }
        if (Array.isArray(fresh.events)) {
            setEvents(fresh.events);
        }
    };

    const saveSection = async (section, formOverride = null) => {
        const snapshot = formOverride || form;
        const validationErrors = validateSection(section, snapshot);
        if (Object.keys(validationErrors).length > 0) {
            setErrors((current) => ({ ...current, ...validationErrors }));
            showToast('Check the highlighted fields and try again.', 'error');
            return false;
        }

        setSavingSection(section);
        try {
            const response = await saveMaintenanceSection(routes.update, section, sectionPayload(section, snapshot));
            applyFresh(response?.maintenanceTab);
            showToast(response?.message || 'Saved.');
            return true;
        } catch (error) {
            setErrors((current) => ({ ...current, ...(error?.errors || {}) }));
            showToast(error?.message || 'The settings could not be saved.', 'error');
            return false;
        } finally {
            setSavingSection(null);
        }
    };

    // Preparation-step and safety toggles save immediately; revert on failure.
    const autoSaveToggle = (section) => async (name, value) => {
        const next = { ...form, [name]: value };
        setForm(next);
        const saved = await saveSection(section, next);
        if (!saved) {
            setForm((current) => ({ ...current, [name]: !value }));
        }
    };

    const runAction = async (key, action, { onSuccess = null } = {}) => {
        setPendingFlag(key, true);
        try {
            const response = await action();
            applyFresh(response?.maintenanceTab);
            if (onSuccess) {
                onSuccess(response);
            } else {
                showToast(response?.message || 'Done.');
            }
            return response;
        } catch (error) {
            showToast(error?.message || 'The action failed.', 'error');
            return null;
        } finally {
            setPendingFlag(key, false);
        }
    };

    const confirmMaintenanceToggle = async () => {
        const nextEnabled = modal?.type === 'maintenance-on';
        const response = await runAction('maintenance', () => setMaintenanceMode(routes.toggle, nextEnabled));
        if (response) {
            setOps((current) => ({ ...current, maintenance: Boolean(response?.maintenance?.enabled) }));
            setModal(null);
        }
    };

    const confirmReadOnlyToggle = async () => {
        const nextEnabled = modal?.type === 'read-only-on';
        const response = await runAction('readOnly', () => setReadOnlyMode(routes.readOnly, nextEnabled));
        if (response) {
            setOps((current) => ({ ...current, read_only: nextEnabled }));
            setModal(null);
        }
    };

    const confirmForceEnter = async () => {
        const response = await runAction('forceEnter', () => forceEnterMaintenance(routes.forceEnter, forcePhrase));
        if (response) {
            setForcePhrase('');
            setModal(null);
        }
    };

    const confirmRotateToken = async () => {
        const response = await runAction('rotateToken', () => rotateBypassToken(routes.rotateBypassToken));
        if (response?.token) {
            setRevealedToken(response.token);
            setModal({ type: 'token-reveal' });
        } else if (response) {
            setModal(null);
        }
    };

    const runPreflight = () => runAction('preflight', () => runMaintenancePreflight(routes.preflight), {
        onSuccess: (response) => {
            if (response?.health) {
                setHealth(response.health);
            }
            showToast(response?.message || 'Preflight finished.');
        },
    });

    const runQuickHealthCheck = () => runAction('healthCheck', () => runHealthCheck(routes.healthCheck), {
        onSuccess: (response) => {
            const checks = Object.values(response?.checks || {});
            const failed = checks.filter((check) => check?.status === 'failed').length;
            showToast(
                failed === 0
                    ? `Health check finished — all ${checks.length} checks healthy.`
                    : `Health check finished — ${failed} of ${checks.length} checks failed.`,
                failed === 0 ? 'success' : 'error',
            );
        },
    });

    const scrollToSchedule = () => {
        document.getElementById('sys-mnt-schedule-title')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    const forcePhraseRequired = form.require_confirm_phrase;

    return (
        <>
            <div className="sys-layout is-maintenance">
                <div className="sys-main-column">
                    <MaintenanceOverview overview={overview} />

                    <div className="sys-mnt-grid">
                        <div className="sys-mnt-grid-column">
                            <MaintenanceControlsCard
                                form={form}
                                ops={ops}
                                pending={{
                                    maintenance: Boolean(pending.maintenance),
                                    readOnly: Boolean(pending.readOnly),
                                    rotateToken: Boolean(pending.rotateToken),
                                }}
                                errors={errors}
                                managed={managed}
                                routes={routes}
                                setField={setField}
                                onMaintenanceToggle={(next) => setModal({ type: next ? 'maintenance-on' : 'maintenance-off' })}
                                onReadOnlyToggle={(next) => setModal({ type: next ? 'read-only-on' : 'read-only-off' })}
                                onRotateToken={() => setModal({ type: 'token-rotate' })}
                                onSaveControls={() => saveSection('controls')}
                                saving={savingSection === 'controls'}
                            />
                            <PublicSignupsCard
                                form={form}
                                errors={errors}
                                setField={setField}
                                onSave={() => saveSection('signups')}
                                saving={savingSection === 'signups'}
                            />
                            <OperationsRecoveryCard
                                form={form}
                                managed={managed}
                                pending={{
                                    preflight: Boolean(pending.preflight),
                                    backup: Boolean(pending.backup),
                                }}
                                setOpsField={autoSaveToggle('operations')}
                                onPreflight={runPreflight}
                                onBackup={() => runAction('backup', () => createMaintenanceBackup(routes.backup))}
                            />
                        </div>

                        <div className="sys-mnt-grid-column">
                            <SchedulingCard
                                form={form}
                                errors={errors}
                                timezones={timezones}
                                setField={setField}
                                onSave={() => saveSection('schedule')}
                                saving={savingSection === 'schedule'}
                            />
                            <NotificationsCard
                                form={form}
                                errors={errors}
                                managed={managed}
                                pending={{ testNotice: Boolean(pending.testNotice) }}
                                setField={setField}
                                onSave={() => saveSection('notifications')}
                                onSendTest={() => runAction('testNotice', () => sendTestNotice(routes.testNotice))}
                                saving={savingSection === 'notifications'}
                            />
                        </div>

                        <div className="sys-mnt-grid-column">
                            <VisitorExperienceCard
                                form={form}
                                errors={errors}
                                routes={routes}
                                setField={setField}
                                onSave={() => saveSection('visitor')}
                                saving={savingSection === 'visitor'}
                            />
                            <AccessSafetyCard
                                form={form}
                                errors={errors}
                                managed={managed}
                                overview={overview}
                                routes={routes}
                                setField={setField}
                                setSafetyField={autoSaveToggle('access')}
                                onSaveAccess={() => saveSection('access')}
                                saving={savingSection === 'access'}
                            />
                        </div>
                    </div>

                    <MaintenanceQuickActions
                        pending={{
                            healthCheck: Boolean(pending.healthCheck),
                            clearCache: Boolean(pending.clearCache),
                            queuePause: Boolean(pending.queuePause),
                        }}
                        queuePaused={ops.queue_paused}
                        onHealthCheck={runQuickHealthCheck}
                        onClearCache={() => runAction('clearCache', () => clearSystemCache(routes.clearCache))}
                        onPauseQueue={() => setModal({ type: 'queue-pause' })}
                        onResumeServices={() => runAction('queuePause', () => setQueuePaused(routes.queuePause, false))}
                    />

                    <MaintenanceChecklist checklist={checklist} />

                    <MaintenanceDangerZone
                        ops={ops}
                        pending={{
                            forceEnter: Boolean(pending.forceEnter),
                            revokeToken: Boolean(pending.revokeToken),
                        }}
                        onForceEnter={() => setModal({ type: 'force-enter' })}
                        onRollbackInfo={() => setModal({ type: 'rollback-info' })}
                        onRevokeTokens={() => setModal({ type: 'token-revoke' })}
                    />
                </div>

                <aside className="sys-side-column" aria-label="Maintenance status">
                    <MaintenanceHealthCard health={health} onViewReport={() => setModal({ type: 'report' })} />
                    <UpcomingMaintenanceCard schedule={overview.schedule} onEdit={scrollToSchedule} />
                    <RecentMaintenanceEventsCard events={events} viewAllUrl={routes.eventsIndex} />
                </aside>
            </div>

            <ConfirmationModal
                open={modal?.type === 'maintenance-on' || modal?.type === 'maintenance-off'}
                title={modal?.type === 'maintenance-on' ? 'Enable Maintenance Mode' : 'Disable Maintenance Mode'}
                confirmLabel={modal?.type === 'maintenance-on' ? 'Enable Maintenance Mode' : 'Disable Maintenance Mode'}
                tone={modal?.type === 'maintenance-on' ? 'danger' : 'primary'}
                loading={Boolean(pending.maintenance)}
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
                    <p>The public platform will become available again for all visitors, gym owners, and staff.</p>
                )}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'read-only-on' || modal?.type === 'read-only-off'}
                title={modal?.type === 'read-only-on' ? 'Enable Read-Only Mode' : 'Disable Read-Only Mode'}
                confirmLabel={modal?.type === 'read-only-on' ? 'Enable Read-Only Mode' : 'Disable Read-Only Mode'}
                tone={modal?.type === 'read-only-on' ? 'danger' : 'primary'}
                loading={Boolean(pending.readOnly)}
                onCancel={() => setModal(null)}
                onConfirm={confirmReadOnlyToggle}
            >
                {modal?.type === 'read-only-on' ? (
                    <p>
                        Users who are not software admins can keep browsing, but the server will refuse
                        every change they try to make until this is turned off.
                    </p>
                ) : (
                    <p>Users will be able to make changes again.</p>
                )}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'force-enter'}
                title="Force Enter Maintenance"
                confirmLabel="Enter Maintenance Now"
                tone="danger"
                loading={Boolean(pending.forceEnter)}
                confirmDisabled={forcePhraseRequired && forcePhrase.trim().toUpperCase() !== confirmPhrase}
                onCancel={() => { setModal(null); setForcePhrase(''); }}
                onConfirm={confirmForceEnter}
            >
                <p>
                    The site goes into maintenance mode immediately, without waiting for the schedule.
                    Visitors see the maintenance page until you turn it off.
                </p>
                {forcePhraseRequired ? (
                    <label className="sys-field sys-sec-modal-field">
                        <span className="sys-field-label">Type {confirmPhrase} to confirm</span>
                        <input
                            type="text"
                            value={forcePhrase}
                            placeholder={confirmPhrase}
                            autoComplete="off"
                            onChange={(event) => setForcePhrase(event.target.value)}
                        />
                    </label>
                ) : null}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'queue-pause'}
                title="Pause Queue Workers"
                confirmLabel="Pause Queue"
                tone="danger"
                loading={Boolean(pending.queuePause)}
                onCancel={() => setModal(null)}
                onConfirm={async () => {
                    const response = await runAction('queuePause', () => setQueuePaused(routes.queuePause, true));
                    if (response) {
                        setModal(null);
                    }
                }}
            >
                <p>
                    Queued jobs — emails, launches, background processing — wait until you resume the
                    workers. Nothing is lost; the jobs stay in the queue.
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'token-rotate'}
                title={ops.bypass_token_set ? 'Rotate Bypass Token' : 'Generate Bypass Token'}
                confirmLabel={ops.bypass_token_set ? 'Rotate Token' : 'Generate Token'}
                tone={ops.bypass_token_set ? 'danger' : 'primary'}
                loading={Boolean(pending.rotateToken)}
                onCancel={() => setModal(null)}
                onConfirm={confirmRotateToken}
            >
                <p>
                    {ops.bypass_token_set
                        ? 'The current token stops working immediately and a new one is generated. Anyone using the old token loses access.'
                        : 'A token will be generated. Anyone who opens the site with ?maintenance_token=<token> can browse during maintenance.'}
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'token-reveal'}
                title="New Bypass Token"
                confirmLabel="Done"
                onCancel={() => { setModal(null); setRevealedToken(''); }}
                onConfirm={() => { setModal(null); setRevealedToken(''); }}
            >
                <p>Copy the token now — it is stored encrypted and will not be shown again.</p>
                <div className="sys-sec-secret-reveal">
                    <code>{revealedToken}</code>
                    <button
                        type="button"
                        className="sys-button sys-sec-small-button"
                        onClick={() => {
                            navigator.clipboard?.writeText(revealedToken)
                                .then(() => showToast('Token copied to clipboard.'))
                                .catch(() => showToast('Copy failed — select and copy it manually.', 'error'));
                        }}
                    >
                        <Copy size={13} aria-hidden="true" />
                        Copy
                    </button>
                </div>
                <p>
                    Share it as a link: <code>{'<any page URL>'}?maintenance_token={'<token>'}</code>
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'token-revoke'}
                title="Revoke Bypass Tokens"
                confirmLabel="Revoke"
                tone="danger"
                loading={Boolean(pending.revokeToken)}
                onCancel={() => setModal(null)}
                onConfirm={async () => {
                    const response = await runAction('revokeToken', () => revokeBypassToken(routes.revokeBypassToken));
                    if (response) {
                        setModal(null);
                    }
                }}
            >
                <p>
                    The bypass token stops working immediately. During maintenance, only software admins
                    and allowed IPs will be able to reach the site.
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'rollback-info'}
                title="Emergency Rollback"
                confirmLabel="Close"
                onCancel={() => setModal(null)}
                onConfirm={() => setModal(null)}
            >
                <p>
                    Rollback restores the cluster registry — settings, server nodes and gym assignments —
                    from the newest backup file. Because it replaces live cluster metadata, it must be run
                    from the server console, not from the browser:
                </p>
                <p><code>php artisan cluster:restore-registry</code></p>
                <p>
                    {overview.lastBackupAt
                        ? 'The newest backup was created '+new Date(overview.lastBackupAt).toLocaleString()+'.'
                        : 'There is no backup file yet — create one from Operations & Recovery first.'}
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'report'}
                title="Preflight Report"
                confirmLabel="Close"
                onCancel={() => setModal(null)}
                onConfirm={() => setModal(null)}
            >
                {health ? (
                    <ul className="sys-sec-report-list">
                        {(health.checks || []).map((check) => (
                            <li key={check.key} className={`is-${check.status}`}>
                                <Badge tone={check.status === 'pass' ? 'green' : (check.status === 'fail' ? 'red' : 'amber')}>
                                    {check.status === 'pass' ? 'Pass' : (check.status === 'fail' ? 'Failed' : 'Advice')}
                                </Badge>
                                <div>
                                    <strong>{check.label}</strong>
                                    <span>{check.detail}</span>
                                </div>
                            </li>
                        ))}
                    </ul>
                ) : (
                    <p>No preflight has been run yet.</p>
                )}
            </ConfirmationModal>
        </>
    );
}
