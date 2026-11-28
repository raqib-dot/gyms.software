import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';

import BillingPreferencesCard from './components/BillingPreferencesCard.jsx';
import DirectDebitCard from './components/DirectDebitCard.jsx';
import PageHeader from './components/PageHeader.jsx';
import PaymentMethodsCard from './components/PaymentMethodsCard.jsx';
import PaymentSummaryCard from './components/PaymentSummaryCard.jsx';
import ProviderCards from './components/ProviderCards.jsx';
import ProviderEventsCard from './components/ProviderEventsCard.jsx';
import RecentActivityCard from './components/RecentActivityCard.jsx';
import SettingsTabs from '../settings-tabs/index.jsx';
import TaxInvoicingCard from './components/TaxInvoicingCard.jsx';
import { Spinner, showToast } from './components/ui.jsx';
import { fetchSummary, saveBillingSettings, testProviders } from './services/billingSettingsApi.js';
import '../../css/settings-billing.css';

const readPayload = () => {
    const node = document.getElementById('settings-billing-props');
    if (!node?.textContent) {
        return {};
    }

    try {
        return JSON.parse(node.textContent);
    } catch (error) {
        console.error('Unable to parse the billing settings payload.', error);
        return {};
    }
};

const cloneForm = (form) => JSON.parse(JSON.stringify(form ?? {}));

// Laravel returns errors keyed by dotted field path; the cards look them up by
// the same key, so only the first message per field is kept.
const flattenErrors = (errors = {}) => Object.fromEntries(
    Object.entries(errors).map(([field, messages]) => [field, Array.isArray(messages) ? messages[0] : messages])
);

function BillingPaymentsPage({ payload }) {
    const [saved, setSaved] = useState(() => cloneForm(payload.form));
    const [form, setForm] = useState(() => cloneForm(payload.form));
    const [providers, setProviders] = useState(() => payload.providers ?? []);
    const [summary, setSummary] = useState(() => payload.summary ?? null);
    const [activity, setActivity] = useState(() => payload.activity ?? []);
    const [events, setEvents] = useState(() => payload.events ?? []);
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);
    const [testing, setTesting] = useState(false);
    const [loadingSummary, setLoadingSummary] = useState(false);

    const canEdit = Boolean(payload.canEdit);
    const routes = payload.routes ?? {};
    const options = payload.options ?? {};
    const disabled = !canEdit || saving;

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

    const setGroupField = useCallback((group, field, value) => {
        setForm((previous) => ({
            ...previous,
            [group]: { ...previous[group], [field]: value },
        }));
    }, []);

    const toggleMethod = useCallback((method, on) => {
        setForm((previous) => {
            const accepted = new Set(previous.accepted_methods ?? []);
            if (on) {
                accepted.add(method);
            } else {
                accepted.delete(method);
            }

            const next = [...accepted];
            const billing = { ...previous.billing };

            // A method that is off cannot stay the default.
            if (billing.default_method && !next.includes(billing.default_method)) {
                billing.default_method = '';
            }

            return { ...previous, accepted_methods: next, billing };
        });
    }, []);

    const applyPayload = useCallback((next) => {
        if (!next) {
            return;
        }

        setSaved(cloneForm(next.form));
        setForm(cloneForm(next.form));
        setProviders(next.providers ?? []);
        setSummary(next.summary ?? null);
        setActivity(next.activity ?? []);
        setEvents(next.events ?? []);
        setErrors({});
    }, []);

    const save = useCallback(async () => {
        if (!canEdit) {
            return;
        }

        setSaving(true);
        setErrors({});

        try {
            const response = await saveBillingSettings(routes.update, { form, period: summary?.period });
            applyPayload(response?.settings);
            showToast(response?.message || 'Settings saved.');
        } catch (error) {
            setErrors(flattenErrors(error.errors));
            showToast(error.message, 'error');
        } finally {
            setSaving(false);
        }
    }, [applyPayload, canEdit, form, routes.update, summary?.period]);

    const loadSummary = useCallback(async (period, refresh = false) => {
        setLoadingSummary(true);

        try {
            const response = await fetchSummary(routes.summary, { period, refresh });
            if (response?.summary) {
                setSummary(response.summary);
            }
        } catch (error) {
            showToast(error.message, 'error');
        } finally {
            setLoadingSummary(false);
        }
    }, [routes.summary]);

    const runTest = useCallback(async () => {
        setTesting(true);

        try {
            const response = await testProviders(routes.test);
            const results = response?.results ?? [];

            showToast(response?.message || 'Test finished.', results.some((row) => !row.ok) ? 'error' : 'success');
            results.filter((row) => !row.ok).forEach((row) => showToast(`${row.label}: ${row.message}`, 'error'));
        } catch (error) {
            showToast(error.message, 'error');
        } finally {
            setTesting(false);
        }
    }, [routes.test]);

    return (
        <div className="settings-billing-react">
            <PageHeader
                routes={routes}
                canEdit={canEdit}
                saving={saving}
                testing={testing}
                dirty={dirty}
                onSave={save}
                onTest={runTest}
            />

            <SettingsTabs tabs={payload.tabs ?? []} />

            {canEdit ? null : (
                <p className="gb-hint gb-hint-block">
                    You can see these settings but not change them. Ask your gym owner for access.
                </p>
            )}

            <div className="gb-layout">
                <div className="gb-main">
                    <ProviderCards providers={providers} />

                    <PaymentMethodsCard
                        methodChoices={options.methodChoices ?? []}
                        accepted={form.accepted_methods ?? []}
                        countryCode={payload.gym?.countryCode}
                        error={errors.accepted_methods}
                        disabled={disabled}
                        integrationsUrl={routes.integrations}
                        generalUrl={routes.general}
                        onToggle={toggleMethod}
                    />

                    <div className="gb-settings-grid">
                        <BillingPreferencesCard
                            form={form}
                            options={options}
                            errors={errors}
                            disabled={disabled}
                            onChange={setGroupField}
                        />

                        <TaxInvoicingCard
                            form={form}
                            options={options}
                            errors={errors}
                            disabled={disabled}
                            onChange={setGroupField}
                            onCurrencyChange={(value) => setForm((previous) => ({ ...previous, currency: value }))}
                        />

                        <DirectDebitCard
                            form={form}
                            options={options}
                            errors={errors}
                            disabled={disabled}
                            onChange={setGroupField}
                        />
                    </div>

                    <ProviderEventsCard events={events} ledgerUrl={routes.ledger} />
                </div>

                <aside className="gb-rail">
                    <PaymentSummaryCard
                        summary={summary}
                        periods={options.periods ?? []}
                        loading={loadingSummary}
                        onPeriodChange={(period) => loadSummary(period, false)}
                        onRefresh={() => loadSummary(summary?.period, true)}
                    />

                    <RecentActivityCard activity={activity} ledgerUrl={routes.ledger} />
                </aside>
            </div>

            {canEdit && dirty ? (
                <div className="gb-savebar">
                    <p>You have unsaved changes.</p>
                    <div className="gb-head-actions">
                        <button
                            type="button"
                            className="gb-btn"
                            disabled={saving}
                            onClick={() => {
                                setForm(cloneForm(saved));
                                setErrors({});
                            }}
                        >
                            Discard
                        </button>
                        <button type="button" className="gb-btn gb-btn-primary" onClick={save} disabled={saving}>
                            {saving ? <Spinner /> : null}
                            Save changes
                        </button>
                    </div>
                </div>
            ) : null}
        </div>
    );
}

export const mountBillingPayments = (mountNode = document.getElementById('settings-billing-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    const payload = readPayload();
    if (!payload.form) {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<BillingPaymentsPage payload={payload} />);
};
