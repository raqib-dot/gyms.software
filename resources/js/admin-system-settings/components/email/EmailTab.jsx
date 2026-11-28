import React, { useRef, useState } from 'react';
import { AlertTriangle, Eraser, FileX2, PowerOff, RotateCcw } from 'lucide-react';
import ConfirmationModal from '../ConfirmationModal.jsx';
import { Badge, Spinner, showToast } from '../ui.jsx';
import {
    EmailAuthenticationCard,
    EmailNotificationsCard,
    EmailServiceOverviewCard,
    EmailTemplatesCard,
    ProviderSettingsCard,
    SmtpConfigurationCard,
} from './EmailCards.jsx';
import { EmailHealthCard, EmailQueueSummaryCard, RecentEmailActivityCard } from './EmailRail.jsx';
import {
    checkEmailAuthentication,
    clearEmailLogs,
    fetchTemplateDetail,
    resetEmailSettings,
    saveEmailSection,
    setOutboundDisabled,
    testSmtpConnection,
} from '../../services/emailApi.js';

const PROVIDER_FIELDS = ['platform_mailer', 'from_name', 'from_email', 'reply_to_email', 'return_path_enabled', 'return_path_email'];
const SMTP_FIELDS = ['host', 'port', 'encryption', 'username', 'password', 'timeout', 'ehlo_domain'];

const SECTION_FIELDS = {
    provider: PROVIDER_FIELDS,
    smtp: SMTP_FIELDS,
    authentication: ['dkim_selector'],
    notifications: ['notifications'],
};

const ALL_FORM_FIELDS = Object.values(SECTION_FIELDS).flat();

const buildFormState = (emailTab) => {
    const provider = emailTab.provider || {};
    const smtp = emailTab.smtp || {};
    const notifications = {};
    (emailTab.notifications || []).forEach((category) => {
        notifications[category.key] = Boolean(category.enabled);
    });

    return {
        platform_mailer: String(provider.platform_mailer || 'log'),
        from_name: String(provider.from_name || ''),
        from_email: String(provider.from_email || ''),
        reply_to_email: String(provider.reply_to_email || ''),
        return_path_enabled: Boolean(provider.return_path_enabled),
        return_path_email: String(provider.return_path_email || ''),
        host: String(smtp.host || ''),
        port: String(smtp.port || 587),
        encryption: String(smtp.encryption || 'smtp'),
        username: String(smtp.username || ''),
        password: '',
        timeout: String(smtp.timeout || 60),
        ehlo_domain: String(smtp.ehlo_domain || ''),
        dkim_selector: String(emailTab.authentication?.dkim_selector || 'dkim'),
        notifications,
    };
};

export default function EmailTab({ email }) {
    const routes = email.routes || {};
    const managed = email.managed || {};

    const [state, setState] = useState(() => ({
        overview: email.overview || {},
        provider: email.provider || { choices: [] },
        smtp: email.smtp || {},
        authentication: email.authentication || {},
        templates: Array.isArray(email.templates) ? email.templates : [],
        notifications: Array.isArray(email.notifications) ? email.notifications : [],
        outboundDisabled: Boolean(email.outboundDisabled),
        health: email.health || null,
        activity: Array.isArray(email.activity) ? email.activity : [],
        queue: email.queue || {},
    }));

    const [form, setForm] = useState(() => buildFormState(email));
    const formRef = useRef(form);

    const [errors, setErrors] = useState({});
    const [savingSection, setSavingSection] = useState(null);
    const [pending, setPending] = useState({});
    const [modal, setModal] = useState(null);
    const [confirmText, setConfirmText] = useState('');
    const [templateDetail, setTemplateDetail] = useState(null);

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
            provider: fresh.provider || current.provider,
            smtp: fresh.smtp || current.smtp,
            authentication: fresh.authentication || current.authentication,
            templates: Array.isArray(fresh.templates) ? fresh.templates : current.templates,
            notifications: Array.isArray(fresh.notifications) ? fresh.notifications : current.notifications,
            outboundDisabled: fresh.outboundDisabled !== undefined ? Boolean(fresh.outboundDisabled) : current.outboundDisabled,
            health: fresh.health || current.health,
            activity: Array.isArray(fresh.activity) ? fresh.activity : current.activity,
            queue: fresh.queue || current.queue,
        }));

        const next = buildFormState({ ...email, ...fresh });
        preserveFields.forEach((field) => {
            next[field] = formRef.current[field];
        });
        formRef.current = next;
        setForm(next);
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
        if (section === 'provider') {
            return Object.fromEntries(PROVIDER_FIELDS.map((field) => [field, snapshot[field]]));
        }

        if (section === 'smtp') {
            const payload = Object.fromEntries(SMTP_FIELDS.map((field) => [field, snapshot[field]]));
            if (String(payload.password || '').trim() === '') {
                delete payload.password;
            }
            return payload;
        }

        if (section === 'authentication') {
            return { dkim_selector: snapshot.dkim_selector };
        }

        return { ...snapshot.notifications };
    };

    const saveSection = async (section, snapshot = null) => {
        const data = sectionPayload(section, snapshot || formRef.current);
        setSavingSection(section);
        try {
            const response = await saveEmailSection(routes.update, section, data);
            applyFresh(response?.emailTab, {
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
            applyFresh(response?.emailTab, { preserveFields: preserveForm ? ALL_FORM_FIELDS : [] });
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
        // The backend tests the *saved* settings, so persist the SMTP form
        // first while the editable Mailcow mailer is active — otherwise the
        // test runs against stale values.
        if (formRef.current.platform_mailer === 'mailcow') {
            const saved = await saveSection('smtp');
            if (!saved) {
                return;
            }
        }

        setPendingFlag('testSmtp', true);
        try {
            const response = await testSmtpConnection(routes.testSmtp);
            applyFresh(response?.emailTab, { preserveFields: ALL_FORM_FIELDS });
            showToast(response?.message || 'Connection test finished.');
        } catch (error) {
            // A failed test responds 422 but still carries the fresh payload
            // with the stored result, so the SMTP card can show it.
            applyFresh(error?.payload?.emailTab, { preserveFields: ALL_FORM_FIELDS });
            showToast(error?.message || 'Connection test failed.', 'error');
        } finally {
            setPendingFlag('testSmtp', false);
        }
    };

    const handleMethodChange = (mailer) => {
        if (!mailer || mailer === formRef.current.platform_mailer) {
            return;
        }

        const next = { ...formRef.current, platform_mailer: mailer };
        formRef.current = next;
        setForm(next);
        void saveSection('provider', next);
    };

    const openTemplate = async (key) => {
        setModal({ type: 'template' });
        setTemplateDetail(null);
        try {
            const response = await fetchTemplateDetail(routes.templateDetail, key);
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
                    <EmailServiceOverviewCard overview={state.overview} mailHistoryUrl={routes.mailHistory} />

                    <div className="sys-eml-grid">
                        <ProviderSettingsCard
                            form={form}
                            provider={state.provider}
                            errors={errors}
                            saving={savingSection === 'provider'}
                            testing={Boolean(pending.testSmtp)}
                            setField={setField}
                            onSave={() => saveSection('provider')}
                            onTest={handleTestConnection}
                        />
                        <SmtpConfigurationCard
                            form={form}
                            smtp={state.smtp}
                            provider={state.provider}
                            errors={errors}
                            saving={savingSection === 'smtp'}
                            setField={setField}
                            onSave={() => saveSection('smtp')}
                            onMethodChange={handleMethodChange}
                            managed={managed}
                        />
                        <EmailAuthenticationCard
                            authentication={state.authentication}
                            form={form}
                            errors={errors}
                            checking={Boolean(pending.checkAuth)}
                            savingSelector={savingSection === 'authentication'}
                            setField={setField}
                            onSaveSelector={() => saveSection('authentication')}
                            onCheck={() => runAction('checkAuth', () => checkEmailAuthentication(routes.checkAuthentication), { close: false })}
                            managed={managed}
                        />
                    </div>

                    <div className="sys-eml-lower-grid">
                        <EmailTemplatesCard templates={state.templates} onPreview={openTemplate} />
                        <EmailNotificationsCard
                            form={form}
                            notifications={state.notifications}
                            saving={savingSection === 'notifications'}
                            setToggle={setNotificationToggle}
                            onSave={() => saveSection('notifications')}
                            managed={managed}
                        />
                    </div>
                </div>

                <aside className="sys-side-column" aria-label="Email status">
                    <EmailHealthCard health={state.health} onViewReport={() => setModal({ type: 'health-report' })} />
                    <RecentEmailActivityCard activity={state.activity} viewAllUrl={routes.mailHistory} />
                    <EmailQueueSummaryCard queue={state.queue} viewQueueUrl={routes.mailQueue} />
                </aside>
            </div>

            <section className="sys-panel sys-sec-dangerzone sys-eml-dangerzone" aria-labelledby="sys-eml-danger-title">
                <header className="sys-panel-head">
                    <div className="sys-panel-title sys-danger-title">
                        <AlertTriangle size={16} aria-hidden="true" />
                        <h2 id="sys-eml-danger-title">Danger Zone</h2>
                    </div>
                </header>
                <p className="sys-danger-copy">
                    These actions can affect your email delivery and should be used with caution.
                </p>

                <div className="sys-sec-danger-grid sys-eml-danger-grid">
                    <div className="sys-sec-danger-panel">
                        <span className="sys-sec-danger-icon"><Eraser size={15} aria-hidden="true" /></span>
                        <strong>Clear Email Logs</strong>
                        <p>Permanently delete every email log entry.</p>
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
                        <strong>Reset Email Settings</strong>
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
                        <strong>{outboundDisabled ? 'Enable Email Service' : 'Disable Email Service'}</strong>
                        <p>
                            {outboundDisabled
                                ? 'Outgoing email is currently switched off.'
                                : 'Temporarily stop all outgoing emails.'}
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
                        <p>Templates ship with the application code.</p>
                        <button type="button" className="sys-button sys-sec-small-button" onClick={() => setModal({ type: 'templates-info' })}>
                            How templates work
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
                        <p>{templateDetail.description}</p>
                        <dl className="sys-eml-template-meta">
                            <div><dt>Type</dt><dd>{templateDetail.type}</dd></div>
                            <div><dt>Sent by</dt><dd><code>{templateDetail.class}</code></dd></div>
                            <div><dt>File</dt><dd><code>{templateDetail.file || 'Missing'}</code></dd></div>
                            <div>
                                <dt>Last updated</dt>
                                <dd>{templateDetail.updatedAt ? new Date(templateDetail.updatedAt).toLocaleString() : '—'}</dd>
                            </div>
                        </dl>
                        {templateDetail.source ? (
                            <>
                                <p className="sys-helper">
                                    Read-only view of the Blade source. To change it, edit the file and deploy.
                                </p>
                                <textarea
                                    className="sys-sec-textarea is-mono sys-eml-template-source"
                                    value={templateDetail.source}
                                    rows={14}
                                    readOnly
                                    spellCheck="false"
                                />
                            </>
                        ) : (
                            <p>The template file is missing from this deployment.</p>
                        )}
                    </div>
                ) : (
                    <div className="sys-dialog-loading"><Spinner size={18} /></div>
                )}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'health-report'}
                title="Email Health Report"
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
                title="Clear Email Logs"
                confirmLabel="Delete All Logs"
                tone="danger"
                loading={Boolean(pending.clearLogs)}
                confirmDisabled={confirmText.trim().toUpperCase() !== 'CLEAR'}
                onCancel={closeModal}
                onConfirm={() => runAction('clearLogs', () => clearEmailLogs(routes.clearLogs, confirmText.trim()))}
            >
                <p>
                    Every entry in the email log is permanently deleted — including the last 30 days
                    used for the delivery metrics on this page. The emails themselves are not affected.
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
                title="Reset Email Settings"
                confirmLabel="Reset Settings"
                tone="danger"
                loading={Boolean(pending.reset)}
                confirmDisabled={confirmText.trim().toUpperCase() !== 'RESET'}
                onCancel={closeModal}
                onConfirm={() => runAction('reset', () => resetEmailSettings(routes.reset, confirmText.trim()), { preserveForm: false })}
            >
                <p>
                    Every email setting saved on this page is removed — provider, SMTP connection,
                    reply-to and bounce addresses, notification switches. The values from the server
                    configuration apply again. Saved SMTP passwords are deleted too.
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
                title="Disable Email Service"
                confirmLabel="Disable All Email"
                tone="danger"
                loading={Boolean(pending.outbound)}
                confirmDisabled={confirmText.trim().toUpperCase() !== 'DISABLE'}
                onCancel={closeModal}
                onConfirm={() => runAction('outbound', () => setOutboundDisabled(routes.outbound, true, confirmText.trim()))}
            >
                <p>
                    Every outgoing email is skipped while the service is disabled — including password
                    resets, sign-in codes and receipts. Nothing is queued for later; skipped emails are
                    not sent when you enable the service again.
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
                title="Enable Email Service"
                confirmLabel="Enable Email"
                loading={Boolean(pending.outbound)}
                onCancel={closeModal}
                onConfirm={() => runAction('outbound', () => setOutboundDisabled(routes.outbound, false, ''))}
            >
                <p>Outgoing email starts sending again immediately.</p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'templates-info'}
                title="Delete All Templates"
                confirmLabel="Close"
                onCancel={closeModal}
                onConfirm={closeModal}
            >
                <p>{managed.delete_templates?.reason}</p>
            </ConfirmationModal>
        </>
    );
}
