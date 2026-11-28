import React, { useRef, useState } from 'react';
import { AlertTriangle, Eraser, PowerOff, RotateCcw } from 'lucide-react';
import ConfirmationModal from '../ConfirmationModal.jsx';
import { Badge, Spinner, showToast } from '../ui.jsx';
import {
    BillingNotificationsCard,
    BillingOverviewCard,
    BillingProviderCard,
    InvoiceSettingsCard,
    PlansCard,
    TaxAndPayoutsCard,
} from './BillingCards.jsx';
import { BillingHealthCard, RecentBillingActivityCard, RevenueSummaryCard } from './BillingRail.jsx';
import {
    clearBillingFailures,
    fetchBillingOverview,
    resetBillingSettings,
    saveBillingSection,
    setBillingServiceDisabled,
    testBillingConnection,
} from '../../services/billingApi.js';

const PROVIDER_FIELDS = ['provider', 'publishable_key', 'secret_key', 'webhook_secret'];
const INVOICE_FIELDS = ['company_name', 'billing_email', 'website'];

const SECTION_FIELDS = {
    provider: PROVIDER_FIELDS,
    invoice: INVOICE_FIELDS,
};

const ALL_FORM_FIELDS = Object.values(SECTION_FIELDS).flat();

const buildFormState = (billingTab) => {
    const provider = billingTab.provider || {};
    const invoice = billingTab.invoice || {};

    return {
        provider: String(provider.provider || 'stripe'),
        publishable_key: String(provider.publishable_key || ''),
        secret_key: '',
        webhook_secret: '',
        company_name: String(invoice.company_name || ''),
        billing_email: String(invoice.billing_email || ''),
        website: String(invoice.website || ''),
    };
};

export default function BillingTab({ billing }) {
    const routes = billing.routes || {};
    const managed = billing.managed || {};

    const [state, setState] = useState(() => ({
        overview: billing.overview || {},
        provider: billing.provider || { providers: [] },
        invoice: billing.invoice || {},
        plans: Array.isArray(billing.plans) ? billing.plans : [],
        addons: Array.isArray(billing.addons) ? billing.addons : [],
        health: billing.health || null,
        activity: Array.isArray(billing.activity) ? billing.activity : [],
        revenue: billing.revenue || {},
    }));

    const [form, setForm] = useState(() => buildFormState(billing));
    const formRef = useRef(form);

    const [errors, setErrors] = useState({});
    const [savingSection, setSavingSection] = useState(null);
    const [pending, setPending] = useState({});
    const [modal, setModal] = useState(null);
    const [confirmText, setConfirmText] = useState('');
    const [windowDays, setWindowDays] = useState(() => Number(billing.overview?.windowDays || 30));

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
            invoice: fresh.invoice || current.invoice,
            plans: Array.isArray(fresh.plans) ? fresh.plans : current.plans,
            addons: Array.isArray(fresh.addons) ? fresh.addons : current.addons,
            health: fresh.health || current.health,
            activity: Array.isArray(fresh.activity) ? fresh.activity : current.activity,
            revenue: fresh.revenue || current.revenue,
        }));

        const next = buildFormState({ ...billing, ...fresh });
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

    const sectionPayload = (section, snapshot) => {
        if (section === 'provider') {
            const payload = Object.fromEntries(PROVIDER_FIELDS.map((field) => [field, snapshot[field]]));
            delete payload.provider;
            if (String(payload.secret_key || '').trim() === '') {
                delete payload.secret_key;
            }
            if (String(payload.webhook_secret || '').trim() === '') {
                delete payload.webhook_secret;
            }
            return payload;
        }

        return Object.fromEntries(INVOICE_FIELDS.map((field) => [field, snapshot[field]]));
    };

    const saveSection = async (section) => {
        const data = sectionPayload(section, formRef.current);
        setSavingSection(section);
        try {
            const response = await saveBillingSection(routes.update, section, data);
            applyFresh(response?.billingTab, {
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
            applyFresh(response?.billingTab, { preserveFields: preserveForm ? ALL_FORM_FIELDS : [] });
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
            const response = await testBillingConnection(routes.testConnection);
            applyFresh(response?.billingTab);
            showToast(response?.message || 'Connection test finished.');
        } catch (error) {
            // A failed test responds 422 but still carries the fresh payload
            // with the stored result, so the provider card can show it.
            applyFresh(error?.payload?.billingTab);
            showToast(error?.message || 'Connection test failed.', 'error');
        } finally {
            setPendingFlag('testConnection', false);
        }
    };

    const handleWindowChange = async (days) => {
        setWindowDays(days);
        setPendingFlag('overview', true);
        try {
            const response = await fetchBillingOverview(routes.overview, days);
            if (response?.overview) {
                setState((current) => ({ ...current, overview: response.overview }));
            }
        } catch (error) {
            showToast(error?.message || 'The metrics could not be loaded.', 'error');
        } finally {
            setPendingFlag('overview', false);
        }
    };

    const closeModal = () => {
        setModal(null);
        setConfirmText('');
    };

    const billingDisabled = !state.provider.billing_enabled;

    return (
        <>
            <div className="sys-layout is-email">
                <div className="sys-main-column">
                    <BillingOverviewCard
                        overview={state.overview}
                        windows={billing.overviewWindows}
                        windowDays={windowDays}
                        loadingWindow={Boolean(pending.overview)}
                        onWindowChange={handleWindowChange}
                        billingPagesUrl={routes.billingPages}
                        stripePartnerUrl={routes.stripePartner}
                    />

                    <div className="sys-eml-grid">
                        <BillingProviderCard
                            form={form}
                            provider={state.provider}
                            errors={errors}
                            saving={savingSection === 'provider'}
                            testing={Boolean(pending.testConnection)}
                            setField={setField}
                            onSave={() => saveSection('provider')}
                            onTest={handleTestConnection}
                            managed={managed}
                        />
                        <InvoiceSettingsCard
                            form={form}
                            errors={errors}
                            saving={savingSection === 'invoice'}
                            setField={setField}
                            onSave={() => saveSection('invoice')}
                            managed={managed}
                        />
                        <TaxAndPayoutsCard managed={managed} />
                    </div>

                    <div className="sys-eml-lower-grid">
                        <PlansCard
                            plans={state.plans}
                            addons={state.addons}
                            packagesUrl={routes.packages}
                            addonsUrl={routes.addons}
                            managed={managed}
                        />
                        <BillingNotificationsCard managed={managed} />
                    </div>
                </div>

                <aside className="sys-side-column" aria-label="Billing status">
                    <BillingHealthCard health={state.health} onViewReport={() => setModal({ type: 'health-report' })} />
                    <RecentBillingActivityCard activity={state.activity} viewAllUrl={routes.eventsIndex} />
                    <RevenueSummaryCard revenue={state.revenue} paymentsUrl={routes.payments} />
                </aside>
            </div>

            <section className="sys-panel sys-sec-dangerzone sys-eml-dangerzone" aria-labelledby="sys-bil-danger-title">
                <header className="sys-panel-head">
                    <div className="sys-panel-title sys-danger-title">
                        <AlertTriangle size={16} aria-hidden="true" />
                        <h2 id="sys-bil-danger-title">Danger Zone</h2>
                    </div>
                </header>
                <p className="sys-danger-copy">
                    These actions can affect platform billing and should be used with caution.
                </p>

                <div className="sys-sec-danger-grid sys-eml-danger-grid">
                    <div className="sys-sec-danger-panel">
                        <span className="sys-sec-danger-icon"><Eraser size={15} aria-hidden="true" /></span>
                        <strong>Clear Payment Failures</strong>
                        <p>Permanently delete the payment failure log.</p>
                        <button
                            type="button"
                            className="sys-button-danger is-solid sys-sec-small-button"
                            onClick={() => setModal({ type: 'clear-failures' })}
                            disabled={pending.clearFailures}
                        >
                            {pending.clearFailures ? <Spinner size={13} /> : null}
                            Clear Log
                        </button>
                    </div>

                    <div className="sys-sec-danger-panel">
                        <span className="sys-sec-danger-icon"><RotateCcw size={15} aria-hidden="true" /></span>
                        <strong>Reset Billing Settings</strong>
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
                        <strong>{billingDisabled ? 'Enable Billing Service' : 'Disable Billing Service'}</strong>
                        <p>
                            {billingDisabled
                                ? 'Platform billing is currently switched off.'
                                : 'Stop new subscriptions and plan changes.'}
                        </p>
                        <button
                            type="button"
                            className={billingDisabled ? 'sys-button sys-sec-small-button' : 'sys-button-danger is-solid sys-sec-small-button'}
                            onClick={() => setModal({ type: billingDisabled ? 'enable-service' : 'disable-service' })}
                            disabled={pending.service}
                        >
                            {pending.service ? <Spinner size={13} /> : null}
                            {billingDisabled ? 'Enable' : 'Disable'}
                        </button>
                    </div>
                </div>
            </section>

            <ConfirmationModal
                open={modal?.type === 'health-report'}
                title="Billing Health Report"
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
                open={modal?.type === 'clear-failures'}
                title="Clear Payment Failures"
                confirmLabel="Delete Failure Log"
                tone="danger"
                loading={Boolean(pending.clearFailures)}
                confirmDisabled={confirmText.trim().toUpperCase() !== 'CLEAR'}
                onCancel={closeModal}
                onConfirm={() => runAction('clearFailures', () => clearBillingFailures(routes.clearFailures, confirmText.trim()))}
            >
                <p>
                    Every recorded payment failure is permanently deleted — including the entries behind
                    the Failed Payments metric on this page. Nothing changes in Stripe; this only clears
                    the platform's own log.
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
                title="Reset Billing Settings"
                confirmLabel="Reset Settings"
                tone="danger"
                loading={Boolean(pending.reset)}
                confirmDisabled={confirmText.trim().toUpperCase() !== 'RESET'}
                onCancel={closeModal}
                onConfirm={() => runAction('reset', () => resetBillingSettings(routes.reset, confirmText.trim()), { preserveForm: false })}
            >
                <p>
                    Every billing setting saved on this page is removed — Stripe keys, the webhook signing
                    secret and the invoice details. The values from the server configuration apply again.
                    The same Stripe keys are used by the Admin Billing page, so that page is affected too.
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
                title="Disable Billing Service"
                confirmLabel="Disable Platform Billing"
                tone="danger"
                loading={Boolean(pending.service)}
                confirmDisabled={confirmText.trim().toUpperCase() !== 'DISABLE'}
                onCancel={closeModal}
                onConfirm={() => runAction('service', () => setBillingServiceDisabled(routes.service, true, confirmText.trim()))}
            >
                <p>
                    Gym owners cannot start a subscription, change package or open the Stripe billing
                    portal while platform billing is disabled. Existing Stripe subscriptions keep renewing —
                    disabling this does not pause or cancel them.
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
                title="Enable Billing Service"
                confirmLabel="Enable Billing"
                loading={Boolean(pending.service)}
                onCancel={closeModal}
                onConfirm={() => runAction('service', () => setBillingServiceDisabled(routes.service, false, ''))}
            >
                <p>Gym owners can start and change subscriptions again immediately.</p>
            </ConfirmationModal>
        </>
    );
}
