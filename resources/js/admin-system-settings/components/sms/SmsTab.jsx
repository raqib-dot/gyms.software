import React, { useRef, useState } from 'react';
import { AlertTriangle, Eraser, FileX2, PowerOff, RotateCcw } from 'lucide-react';
import ConfirmationModal from '../ConfirmationModal.jsx';
import { Badge, Spinner, showToast } from '../ui.jsx';
import {
    ComplianceCard,
    GatewayConfigurationCard,
    MessagingSettingsCard,
    SmsNotificationsCard,
    SmsOverviewCard,
    SmsTemplatesCard,
} from './SmsCards.jsx';
import { RecentSmsActivityCard, SmsHealthCard, SmsUsageCard } from './SmsRail.jsx';
import {
    clearSmsLogs,
    deleteSmsTemplates,
    fetchSmsOverview,
    fetchSmsTemplateDetail,
    resetSmsSettings,
    saveSmsSection,
    setSmsOutboundDisabled,
    testSmsConnection,
} from '../../services/smsApi.js';

const GATEWAY_FIELDS = ['provider', 'account_sid', 'auth_token', 'webhook_base_url'];
const MESSAGING_FIELDS = ['platform_sender', 'platform_messaging_service_sid', 'unicode_enabled'];
const COMPLIANCE_FIELDS = ['opt_out_keywords', 'opt_in_keyword', 'quiet_hours_enabled', 'quiet_hours_from', 'quiet_hours_to'];

const SECTION_FIELDS = {
    gateway: GATEWAY_FIELDS,
    messaging: MESSAGING_FIELDS,
    compliance: COMPLIANCE_FIELDS,
    notifications: ['notifications'],
};

const ALL_FORM_FIELDS = Object.values(SECTION_FIELDS).flat();

const buildFormState = (smsTab) => {
    const gateway = smsTab.gateway || {};
    const messaging = smsTab.messaging || {};
    const compliance = smsTab.compliance || {};
    const notifications = {};
    (smsTab.notifications || []).forEach((category) => {
        notifications[category.key] = Boolean(category.enabled);
    });

    return {
        provider: String(gateway.provider || 'twilio'),
        account_sid: String(gateway.account_sid || ''),
        auth_token: '',
        webhook_base_url: String(gateway.webhook_base_url || ''),
        platform_sender: String(messaging.platform_sender || ''),
        platform_messaging_service_sid: String(messaging.platform_messaging_service_sid || ''),
        unicode_enabled: Boolean(messaging.unicode_enabled),
        opt_out_keywords: String(compliance.opt_out_keywords || 'STOP'),
        opt_in_keyword: String(compliance.opt_in_keyword || 'START'),
        quiet_hours_enabled: Boolean(compliance.quiet_hours_enabled),
        quiet_hours_from: String(compliance.quiet_hours_from || '21:00'),
        quiet_hours_to: String(compliance.quiet_hours_to || '08:00'),
        notifications,
    };
};

export default function SmsTab({ sms }) {
    const routes = sms.routes || {};
    const managed = sms.managed || {};

    const [state, setState] = useState(() => ({
        overview: sms.overview || {},
        gateway: sms.gateway || { providers: [] },
        messaging: sms.messaging || {},
        compliance: sms.compliance || {},
        templates: Array.isArray(sms.templates) ? sms.templates : [],
        notifications: Array.isArray(sms.notifications) ? sms.notifications : [],
        outboundDisabled: Boolean(sms.outboundDisabled),
        health: sms.health || null,
        activity: Array.isArray(sms.activity) ? sms.activity : [],
        usage: sms.usage || {},
    }));

    const [form, setForm] = useState(() => buildFormState(sms));
    const formRef = useRef(form);

    const [errors, setErrors] = useState({});
    const [savingSection, setSavingSection] = useState(null);
    const [pending, setPending] = useState({});
    const [modal, setModal] = useState(null);
    const [confirmText, setConfirmText] = useState('');
    const [templateDetail, setTemplateDetail] = useState(null);
    const [windowDays, setWindowDays] = useState(() => Number(sms.overview?.windowDays || 30));

    // Refresh the read-only state from the server, rebuilding form values
    // except the fields in `preserveFields` — so saving one card never
    // wipes edits the user has typed but not yet saved in another card.
    const applyFresh = (fresh, { preserveFields = [] } = {}) => {
        if (!fresh) {
            return;
        }

        setState((current) => ({
            ...current,
            overview: fresh.overview || current.overview,
            gateway: fresh.gateway || current.gateway,
            messaging: fresh.messaging || current.messaging,
            compliance: fresh.compliance || current.compliance,
            templates: Array.isArray(fresh.templates) ? fresh.templates : current.templates,
            notifications: Array.isArray(fresh.notifications) ? fresh.notifications : current.notifications,
            outboundDisabled: fresh.outboundDisabled !== undefined ? Boolean(fresh.outboundDisabled) : current.outboundDisabled,
            health: fresh.health || current.health,
            activity: Array.isArray(fresh.activity) ? fresh.activity : current.activity,
            usage: fresh.usage || current.usage,
        }));

        const next = buildFormState({ ...sms, ...fresh });
        preserveFields.forEach((field) => {
            next[field] = formRef.current[field];
        });
        formRef.current = next;
        setForm(next);

        if (fresh.overview?.windowDays) {
            setWindowDays(Number(fresh.overview.windowDays));
        }
    };

    const setPendingFlag = (key, value) => setPending((current) => ({ ...current, [key]: value }));

    const setField = (name, value) => {
        const next = { ...formRef.current, [name]: value };
        formRef.current = next;
        setForm(next);
        setErrors((current) => {
            if (!current[name]) {
                return current;
            }
            const copy = { ...current };
            delete copy[name];
            return copy;
        });
    };

    const setNotificationToggle = (key, value) => {
        const next = {
            ...formRef.current,
            notifications: { ...formRef.current.notifications, [key]: value },
        };
        formRef.current = next;
        setForm(next);
    };

    const sectionPayload = (section, snapshot) => {
        if (section === 'gateway') {
            const payload = Object.fromEntries(GATEWAY_FIELDS.map((field) => [field, snapshot[field]]));
            delete payload.provider;
            if (String(payload.auth_token || '').trim() === '') {
                delete payload.auth_token;
            }
            return payload;
        }

        if (section === 'messaging') {
            return Object.fromEntries(MESSAGING_FIELDS.map((field) => [field, snapshot[field]]));
        }

        if (section === 'compliance') {
            return Object.fromEntries(COMPLIANCE_FIELDS.map((field) => [field, snapshot[field]]));
        }

        return { ...snapshot.notifications };
    };

    const saveSection = async (section) => {
        const data = sectionPayload(section, formRef.current);
        setSavingSection(section);
        try {
            const response = await saveSmsSection(routes.update, section, data);
            applyFresh(response?.smsTab, {
                preserveFields: ALL_FORM_FIELDS.filter((field) => !SECTION_FIELDS[section].includes(field)),
            });
            setErrors({});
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

    const runAction = async (key, action, { close = true, preserveForm = true } = {}) => {
        setPendingFlag(key, true);
        try {
            const response = await action();
            applyFresh(response?.smsTab, { preserveFields: preserveForm ? ALL_FORM_FIELDS : [] });
            showToast(response?.message || 'Done.');
            if (close) {
                setModal(null);
                setConfirmText('');
            }
            return response;
        } catch (error) {
            showToast(error?.message || 'The action failed.', 'error');
            return null;
        } finally {
            setPendingFlag(key, false);
        }
    };

    const handleTestConnection = async () => {
        setPendingFlag('testConnection', true);
        try {
            const response = await testSmsConnection(routes.testConnection);
            applyFresh(response?.smsTab);
            showToast(response?.message || 'Connection test finished.');
        } catch (error) {
            // A failed test responds 422 but still carries the fresh payload
            // with the stored result, so the gateway card can show it.
            applyFresh(error?.payload?.smsTab);
            showToast(error?.message || 'Connection test failed.', 'error');
        } finally {
            setPendingFlag('testConnection', false);
        }
    };

    const handleWindowChange = async (days) => {
        setWindowDays(days);
        setPendingFlag('overview', true);
        try {
            const response = await fetchSmsOverview(routes.overview, days);
            if (response?.overview) {
                setState((current) => ({ ...current, overview: response.overview }));
            }
        } catch (error) {
            showToast(error?.message || 'The metrics could not be loaded.', 'error');
        } finally {
            setPendingFlag('overview', false);
        }
    };

    const openTemplate = async (uuid) => {
        setModal({ type: 'template' });
        setTemplateDetail(null);
        try {
            const response = await fetchSmsTemplateDetail(routes.templateDetail, uuid);
            setTemplateDetail(response?.template || null);
        } catch (error) {
            showToast(error?.message || 'The template could not be loaded.', 'error');
            setModal(null);
        }
    };

    const closeModal = () => {
        setModal(null);
        setConfirmText('');
    };

    const outboundDisabled = state.outboundDisabled;

    return (
        <>
            <div className="sys-layout is-email">
                <div className="sys-main-column">
                    <SmsOverviewCard
                        overview={state.overview}
                        windows={sms.overviewWindows}
                        windowDays={windowDays}
                        loadingWindow={Boolean(pending.overview)}
                        onWindowChange={handleWindowChange}
                        smsPackagesUrl={routes.smsPackages}
                    />

                    <div className="sys-eml-grid">
                        <GatewayConfigurationCard
                            form={form}
                            gateway={state.gateway}
                            errors={errors}
                            saving={savingSection === 'gateway'}
                            testing={Boolean(pending.testConnection)}
                            setField={setField}
                            onSave={() => saveSection('gateway')}
                            onTest={handleTestConnection}
                            managed={managed}
                        />
                        <MessagingSettingsCard
                            form={form}
                            gateway={state.gateway}
                            errors={errors}
                            saving={savingSection === 'messaging'}
                            setField={setField}
                            onSave={() => saveSection('messaging')}
                            managed={managed}
                        />
                        <ComplianceCard
                            form={form}
                            compliance={state.compliance}
                            errors={errors}
                            saving={savingSection === 'compliance'}
                            setField={setField}
                            onSave={() => saveSection('compliance')}
                            managed={managed}
                        />
                    </div>

                    <div className="sys-eml-lower-grid">
                        <SmsTemplatesCard
                            templates={state.templates}
                            automationsUrl={routes.automations}
                            onPreview={openTemplate}
                            managed={managed}
                        />
                        <SmsNotificationsCard
                            form={form}
                            notifications={state.notifications}
                            saving={savingSection === 'notifications'}
                            setToggle={setNotificationToggle}
                            onSave={() => saveSection('notifications')}
                            managed={managed}
                        />
                    </div>
                </div>

                <aside className="sys-side-column" aria-label="SMS status">
                    <SmsHealthCard health={state.health} onViewReport={() => setModal({ type: 'health-report' })} />
                    <RecentSmsActivityCard activity={state.activity} viewAllUrl={routes.eventsIndex} />
                    <SmsUsageCard usage={state.usage} smsPackagesUrl={routes.smsPackages} />
                </aside>
            </div>

            <section className="sys-panel sys-sec-dangerzone sys-eml-dangerzone" aria-labelledby="sys-sms-danger-title">
                <header className="sys-panel-head">
                    <div className="sys-panel-title sys-danger-title">
                        <AlertTriangle size={16} aria-hidden="true" />
                        <h2 id="sys-sms-danger-title">Danger Zone</h2>
                    </div>
                </header>
                <p className="sys-danger-copy">
                    These actions can affect SMS delivery and should be used with caution.
                </p>

                <div className="sys-sec-danger-grid sys-eml-danger-grid">
                    <div className="sys-sec-danger-panel">
                        <span className="sys-sec-danger-icon"><Eraser size={15} aria-hidden="true" /></span>
                        <strong>Clear SMS Logs</strong>
                        <p>Permanently delete every SMS log entry.</p>
                        <button
                            type="button"
                            className="sys-button-danger is-solid sys-sec-small-button"
                            onClick={() => setModal({ type: 'clear-logs' })}
                            disabled={pending.clearLogs}
                        >
                            {pending.clearLogs ? <Spinner size={13} /> : null}
                            Clear Logs
                        </button>
                    </div>

                    <div className="sys-sec-danger-panel">
                        <span className="sys-sec-danger-icon"><RotateCcw size={15} aria-hidden="true" /></span>
                        <strong>Reset SMS Settings</strong>
                        <p>Go back to the values in the server configuration.</p>
                        <button
                            type="button"
                            className="sys-button-danger is-solid sys-sec-small-button"
                            onClick={() => setModal({ type: 'reset' })}
                            disabled={pending.reset}
                        >
                            {pending.reset ? <Spinner size={13} /> : null}
                            Reset
                        </button>
                    </div>

                    <div className="sys-sec-danger-panel">
                        <span className="sys-sec-danger-icon"><PowerOff size={15} aria-hidden="true" /></span>
                        <strong>{outboundDisabled ? 'Enable SMS Service' : 'Disable SMS Service'}</strong>
                        <p>
                            {outboundDisabled
                                ? 'Outgoing SMS is currently switched off.'
                                : 'Temporarily stop all outgoing SMS.'}
                        </p>
                        <button
                            type="button"
                            className={outboundDisabled ? 'sys-button sys-sec-small-button' : 'sys-button-danger is-solid sys-sec-small-button'}
                            onClick={() => setModal({ type: outboundDisabled ? 'enable-service' : 'disable-service' })}
                            disabled={pending.outbound}
                        >
                            {pending.outbound ? <Spinner size={13} /> : null}
                            {outboundDisabled ? 'Enable' : 'Disable'}
                        </button>
                    </div>

                    <div className="sys-sec-danger-panel">
                        <span className="sys-sec-danger-icon"><FileX2 size={15} aria-hidden="true" /></span>
                        <strong>Delete All Templates</strong>
                        <p>Permanently delete all Reach SMS templates.</p>
                        <button
                            type="button"
                            className="sys-button-danger is-solid sys-sec-small-button"
                            onClick={() => setModal({ type: 'delete-templates' })}
                            disabled={pending.deleteTemplates}
                        >
                            {pending.deleteTemplates ? <Spinner size={13} /> : null}
                            Delete
                        </button>
                    </div>
                </div>
            </section>

            <ConfirmationModal
                open={modal?.type === 'template'}
                title={templateDetail ? templateDetail.name : 'Template'}
                confirmLabel="Close"
                onCancel={closeModal}
                onConfirm={closeModal}
            >
                {templateDetail ? (
                    <div className="sys-eml-template-detail">
                        <dl className="sys-eml-template-meta">
                            <div><dt>Type</dt><dd>Marketing (Reach)</dd></div>
                            <div>
                                <dt>Length</dt>
                                <dd>
                                    {Number(templateDetail.characters).toLocaleString()} characters &middot;{' '}
                                    {templateDetail.segments} {templateDetail.segments === 1 ? 'segment' : 'segments'}
                                </dd>
                            </div>
                            {templateDetail.createdBy ? (
                                <div><dt>Created by</dt><dd>{templateDetail.createdBy}</dd></div>
                            ) : null}
                            <div>
                                <dt>Last updated</dt>
                                <dd>{templateDetail.updatedAt ? new Date(templateDetail.updatedAt).toLocaleString() : '—'}</dd>
                            </div>
                        </dl>
                        <p className="sys-helper">
                            Read-only view. To change it, open Reach Automations.
                        </p>
                        <textarea
                            className="sys-sec-textarea sys-sms-template-body"
                            value={templateDetail.body}
                            rows={6}
                            readOnly
                            spellCheck="false"
                        />
                    </div>
                ) : (
                    <div className="sys-dialog-loading"><Spinner size={18} /></div>
                )}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'health-report'}
                title="SMS Health Report"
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
                open={modal?.type === 'clear-logs'}
                title="Clear SMS Logs"
                confirmLabel="Delete All Logs"
                tone="danger"
                loading={Boolean(pending.clearLogs)}
                confirmDisabled={confirmText.trim().toUpperCase() !== 'CLEAR'}
                onCancel={closeModal}
                onConfirm={() => runAction('clearLogs', () => clearSmsLogs(routes.clearLogs, confirmText.trim()))}
            >
                <p>
                    Every entry in the SMS log is permanently deleted — including the messages behind
                    the metrics on this page. Credit balances and the credit ledger are not affected.
                </p>
                <label className="sys-field sys-sec-modal-field">
                    <span className="sys-field-label">Type CLEAR to confirm</span>
                    <input
                        type="text"
                        value={confirmText}
                        placeholder="CLEAR"
                        autoComplete="off"
                        onChange={(event) => setConfirmText(event.target.value)}
                    />
                </label>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'reset'}
                title="Reset SMS Settings"
                confirmLabel="Reset Settings"
                tone="danger"
                loading={Boolean(pending.reset)}
                confirmDisabled={confirmText.trim().toUpperCase() !== 'RESET'}
                onCancel={closeModal}
                onConfirm={() => runAction('reset', () => resetSmsSettings(routes.reset, confirmText.trim()), { preserveForm: false })}
            >
                <p>
                    Every SMS setting saved on this page is removed — Twilio credentials, sender,
                    keywords, quiet hours and notification switches. The values from the server
                    configuration apply again. The same Twilio credentials are used by the Platform
                    Integrations page, so that page is affected too.
                </p>
                <label className="sys-field sys-sec-modal-field">
                    <span className="sys-field-label">Type RESET to confirm</span>
                    <input
                        type="text"
                        value={confirmText}
                        placeholder="RESET"
                        autoComplete="off"
                        onChange={(event) => setConfirmText(event.target.value)}
                    />
                </label>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'disable-service'}
                title="Disable SMS Service"
                confirmLabel="Disable All SMS"
                tone="danger"
                loading={Boolean(pending.outbound)}
                confirmDisabled={confirmText.trim().toUpperCase() !== 'DISABLE'}
                onCancel={closeModal}
                onConfirm={() => runAction('outbound', () => setSmsOutboundDisabled(routes.outbound, true, confirmText.trim()))}
            >
                <p>
                    Every outgoing SMS is blocked while the service is disabled — including phone
                    verification codes and member messages. Nothing is queued for later; blocked
                    messages are not sent when you enable the service again.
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
                open={modal?.type === 'enable-service'}
                title="Enable SMS Service"
                confirmLabel="Enable SMS"
                loading={Boolean(pending.outbound)}
                onCancel={closeModal}
                onConfirm={() => runAction('outbound', () => setSmsOutboundDisabled(routes.outbound, false, ''))}
            >
                <p>Outgoing SMS starts sending again immediately.</p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'delete-templates'}
                title="Delete All Templates"
                confirmLabel="Delete All Templates"
                tone="danger"
                loading={Boolean(pending.deleteTemplates)}
                confirmDisabled={confirmText.trim().toUpperCase() !== 'DELETE'}
                onCancel={closeModal}
                onConfirm={() => runAction('deleteTemplates', () => deleteSmsTemplates(routes.deleteTemplates, confirmText.trim()))}
            >
                <p>
                    Every Reach SMS template is deleted. Automations that use one lose their SMS
                    message until a new template is chosen.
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
