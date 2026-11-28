import React, { useMemo, useState } from 'react';
import { ArrowLeft, Save } from 'lucide-react';
import { gbpInputToPence, penceToGbpInput } from '../lib/addonPayload';

const slugify = (value) => String(value || '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '');

// Prices in the other platform currencies arrive as rows
// [{currency, symbol, unit_amount_minor, stripe_price_id,
//   annual_unit_amount_minor, annual_stripe_price_id}] and are edited as
// a map keyed by currency.
const buildOtherPrices = (rows) => (Array.isArray(rows) ? rows : []).map((row) => ({
    currency: String(row?.currency || '').toUpperCase(),
    symbol: row?.symbol || '',
    amount_input: row?.unit_amount_minor === null || row?.unit_amount_minor === undefined || row?.unit_amount_minor === ''
        ? ''
        : penceToGbpInput(row.unit_amount_minor),
    stripe_price_id: row?.stripe_price_id || '',
    annual_amount_input: row?.annual_unit_amount_minor === null || row?.annual_unit_amount_minor === undefined || row?.annual_unit_amount_minor === ''
        ? ''
        : penceToGbpInput(row.annual_unit_amount_minor),
    annual_stripe_price_id: row?.annual_stripe_price_id || '',
})).filter((row) => row.currency !== '');

const firstError = (errors, field) => {
    const value = errors?.[field];

    return Array.isArray(value) ? value[0] : value || '';
};

function Field({ label, hint, error, children }) {
    return (
        <label className={`adm-addons-field ${error ? 'has-error' : ''}`}>
            <span>{label}</span>
            {children}
            {hint && !error ? <small>{hint}</small> : null}
            {error ? <p className="adm-addons-field-error">{error}</p> : null}
        </label>
    );
}

export default function AddonCreatePage({ payload = {} }) {
    const addon = payload.addon || {};
    const options = payload.options || {};
    const isEdit = Boolean(payload.meta?.isEdit);
    const canEditKey = payload.features?.canEditKey !== false;

    const [form, setForm] = useState(() => ({
        key: addon.key || '',
        label: addon.label || '',
        description: addon.description || '',
        stripe_price_id: addon.stripe_price_id || '',
        annual_stripe_price_id: addon.annual_stripe_price_id || '',
        amount_gbp: penceToGbpInput(addon.unit_amount_pence || 0),
        annual_amount_input: addon.annual_unit_amount_pence === null || addon.annual_unit_amount_pence === undefined || addon.annual_unit_amount_pence === ''
            ? ''
            : penceToGbpInput(addon.annual_unit_amount_pence),
        price_suffix: addon.price_suffix || '/month',
        category: addon.category || 'General',
        category_tone: addon.category_tone || 'blue',
        icon: addon.icon || 'addon',
        grants_feature: addon.grants_feature || '',
        quantity_mode: addon.quantity_mode || 'fixed',
        is_active: addon.is_active !== false,
        sort_order: addon.sort_order ?? 0,
        other_prices: buildOtherPrices(addon.prices),
    }));
    const [keyTouched, setKeyTouched] = useState(Boolean(addon.key));
    const [errors, setErrors] = useState(payload.validationErrors || {});
    const [saving, setSaving] = useState(false);
    const [banner, setBanner] = useState(null);

    const derivedKey = useMemo(
        () => (keyTouched ? form.key : slugify(form.label)),
        [form.key, form.label, keyTouched],
    );

    const setField = (name, value) => {
        setForm((current) => ({ ...current, [name]: value }));
        setErrors((current) => ({ ...current, [name]: '' }));
    };

    const setOtherPrice = (currency, field, value) => {
        setForm((current) => ({
            ...current,
            other_prices: current.other_prices.map((row) => (row.currency === currency ? { ...row, [field]: value } : row)),
        }));
        const errorField = {
            amount_input: 'unit_amount_minor',
            stripe_price_id: 'stripe_price_id',
            annual_amount_input: 'annual_unit_amount_minor',
            annual_stripe_price_id: 'annual_stripe_price_id',
        }[field] || field;
        setErrors((current) => ({ ...current, [`prices.${currency}.${errorField}`]: '' }));
    };

    const handleSubmit = async (event) => {
        event.preventDefault();
        if (saving) {
            return;
        }

        setSaving(true);
        setBanner(null);
        setErrors({});

        const body = new URLSearchParams();
        body.set('_token', payload.csrfToken || '');
        body.set('_method', payload.method || 'POST');
        body.set('key', derivedKey);
        body.set('label', form.label);
        body.set('description', form.description);
        body.set('stripe_price_id', form.stripe_price_id);
        body.set('annual_stripe_price_id', form.annual_stripe_price_id);
        body.set('unit_amount_pence', String(gbpInputToPence(form.amount_gbp)));
        if (String(form.annual_amount_input || '').trim() !== '') {
            body.set('annual_unit_amount_pence', String(gbpInputToPence(form.annual_amount_input)));
        }
        body.set('price_suffix', form.price_suffix);
        body.set('category', form.category);
        body.set('category_tone', form.category_tone);
        body.set('icon', form.icon);
        body.set('grants_feature', form.grants_feature);
        body.set('quantity_mode', form.quantity_mode);
        body.set('is_active', form.is_active ? '1' : '0');
        body.set('sort_order', String(form.sort_order ?? 0));
        form.other_prices.forEach((row) => {
            const amount = String(row.amount_input || '').trim();
            const stripePriceId = String(row.stripe_price_id || '').trim();
            const annualAmount = String(row.annual_amount_input || '').trim();
            const annualStripePriceId = String(row.annual_stripe_price_id || '').trim();
            if (amount === '' && stripePriceId === '' && annualAmount === '' && annualStripePriceId === '') {
                return;
            }
            body.set(`prices[${row.currency}][unit_amount_minor]`, amount === '' ? '' : String(gbpInputToPence(amount)));
            body.set(`prices[${row.currency}][stripe_price_id]`, stripePriceId);
            if (annualAmount !== '') {
                body.set(`prices[${row.currency}][annual_unit_amount_minor]`, String(gbpInputToPence(annualAmount)));
            }
            body.set(`prices[${row.currency}][annual_stripe_price_id]`, annualStripePriceId);
        });

        try {
            const response = await fetch(payload.routes?.submit || '/admin/addons', {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                    'X-CSRF-TOKEN': payload.csrfToken || '',
                },
                body,
            });
            const data = await response.json().catch(() => ({}));

            if (response.status === 422) {
                setErrors(data.errors || {});
                setBanner({ tone: 'error', message: data.message || 'Please check the highlighted fields.' });
                return;
            }

            if (!response.ok || data.success === false) {
                setBanner({ tone: 'error', message: data.message || 'Unable to save this add-on.' });
                return;
            }

            globalThis.location.assign(payload.routes?.index || '/admin/addons');
        } catch (error) {
            setBanner({ tone: 'error', message: error.message || 'Network error while saving the add-on.' });
        } finally {
            setSaving(false);
        }
    };

    return (
        <div className="admin-addons-react admin-addon-create-react">
            <header className="adm-addons-page-header">
                <div>
                    <div className="adm-addons-title-row">
                        <h1>{payload.meta?.title || 'Create Add-on'}</h1>
                    </div>
                    <p>{payload.meta?.subtitle}</p>
                </div>
                <a className="adm-addons-button" href={payload.routes?.index || '/admin/addons'}>
                    <ArrowLeft size={16} aria-hidden="true" />
                    <span>Back to Add-ons</span>
                </a>
            </header>

            <form className="adm-addons-create-shell" onSubmit={handleSubmit}>
                {banner ? (
                    <div className={`adm-addons-alert tone-${banner.tone}`} role="alert">{banner.message}</div>
                ) : null}

                <div className="adm-addons-create-grid">
                    <Field label="Name" error={firstError(errors, 'label')}>
                        <input
                            type="text"
                            value={form.label}
                            onChange={(event) => setField('label', event.target.value)}
                            placeholder="Custom Website"
                            required
                        />
                    </Field>

                    <Field
                        label="Key"
                        hint={canEditKey
                            ? 'Used in billing records and URLs. Lower case, underscores only.'
                            : (payload.features?.keyLockedReason || 'Built-in add-ons keep their original key.')}
                        error={firstError(errors, 'key')}
                    >
                        <input
                            type="text"
                            value={derivedKey}
                            onChange={(event) => {
                                setKeyTouched(true);
                                setField('key', slugify(event.target.value));
                            }}
                            placeholder="custom_website"
                            disabled={!canEditKey}
                            required
                        />
                    </Field>

                    <Field label="Description" error={firstError(errors, 'description')}>
                        <textarea
                            rows={2}
                            value={form.description}
                            onChange={(event) => setField('description', event.target.value)}
                            placeholder="What the gym gets for the money."
                        />
                    </Field>

                    <Field label="Stripe Price ID" hint="Gyms cannot buy the add-on until this is set." error={firstError(errors, 'stripe_price_id')}>
                        <input
                            type="text"
                            value={form.stripe_price_id}
                            onChange={(event) => setField('stripe_price_id', event.target.value)}
                            placeholder="price_... (monthly)"
                        />
                    </Field>

                    <Field label="Amount (GBP, monthly)" error={firstError(errors, 'unit_amount_pence')}>
                        <input
                            type="text"
                            inputMode="decimal"
                            value={form.amount_gbp}
                            onChange={(event) => setField('amount_gbp', event.target.value.replace(/[^\d.]/g, ''))}
                            placeholder="79.00"
                            required
                        />
                    </Field>

                    <Field label="Yearly Stripe Price ID" hint="Needed before gyms on yearly billing can carry this add-on." error={firstError(errors, 'annual_stripe_price_id')}>
                        <input
                            type="text"
                            value={form.annual_stripe_price_id}
                            onChange={(event) => setField('annual_stripe_price_id', event.target.value)}
                            placeholder="price_... (yearly)"
                        />
                    </Field>

                    <Field label="Amount (GBP, yearly)" hint="Total per year, billed annually. Leave blank for monthly-only." error={firstError(errors, 'annual_unit_amount_pence')}>
                        <input
                            type="text"
                            inputMode="decimal"
                            value={form.annual_amount_input}
                            onChange={(event) => setField('annual_amount_input', event.target.value.replace(/[^\d.]/g, ''))}
                            placeholder="790.00"
                        />
                    </Field>

                    {form.other_prices.map((row) => (
                        <React.Fragment key={row.currency}>
                            <Field
                                label={`${row.currency} Stripe Price ID`}
                                hint={`Gyms billed in ${row.currency} cannot buy the add-on until this is set.`}
                                error={firstError(errors, `prices.${row.currency}.stripe_price_id`)}
                            >
                                <input
                                    type="text"
                                    value={row.stripe_price_id}
                                    onChange={(event) => setOtherPrice(row.currency, 'stripe_price_id', event.target.value)}
                                    placeholder="price_... (monthly)"
                                    data-other-price-stripe={row.currency}
                                />
                            </Field>

                            <Field
                                label={`Amount (${row.currency}, monthly)`}
                                hint="Leave blank to show the base currency amount to gyms billed in this currency."
                                error={firstError(errors, `prices.${row.currency}.unit_amount_minor`)}
                            >
                                <input
                                    type="text"
                                    inputMode="decimal"
                                    value={row.amount_input}
                                    onChange={(event) => setOtherPrice(row.currency, 'amount_input', event.target.value.replace(/[^\d.]/g, ''))}
                                    placeholder="79.00"
                                    data-other-price-amount={row.currency}
                                />
                            </Field>

                            <Field
                                label={`${row.currency} yearly Stripe Price ID`}
                                hint={`Yearly price for gyms billed in ${row.currency} on annual billing.`}
                                error={firstError(errors, `prices.${row.currency}.annual_stripe_price_id`)}
                            >
                                <input
                                    type="text"
                                    value={row.annual_stripe_price_id}
                                    onChange={(event) => setOtherPrice(row.currency, 'annual_stripe_price_id', event.target.value)}
                                    placeholder="price_... (yearly)"
                                    data-other-price-annual-stripe={row.currency}
                                />
                            </Field>

                            <Field
                                label={`Amount (${row.currency}, yearly)`}
                                hint="Total per year, billed annually. Leave blank for monthly-only."
                                error={firstError(errors, `prices.${row.currency}.annual_unit_amount_minor`)}
                            >
                                <input
                                    type="text"
                                    inputMode="decimal"
                                    value={row.annual_amount_input}
                                    onChange={(event) => setOtherPrice(row.currency, 'annual_amount_input', event.target.value.replace(/[^\d.]/g, ''))}
                                    placeholder="790.00"
                                    data-other-price-annual-amount={row.currency}
                                />
                            </Field>
                        </React.Fragment>
                    ))}

                    <Field label="Price suffix" hint="Shown after the amount on billing pages." error={firstError(errors, 'price_suffix')}>
                        <input
                            type="text"
                            value={form.price_suffix}
                            onChange={(event) => setField('price_suffix', event.target.value)}
                            placeholder="/month"
                        />
                    </Field>

                    <Field label="Quantity" error={firstError(errors, 'quantity_mode')}>
                        <select value={form.quantity_mode} onChange={(event) => setField('quantity_mode', event.target.value)}>
                            {(options.quantityModes || []).map((mode) => (
                                <option value={mode.value} key={mode.value}>{mode.label}</option>
                            ))}
                        </select>
                    </Field>

                    <Field
                        label="Unlocks"
                        hint="Buying the add-on switches this feature on for the gym."
                        error={firstError(errors, 'grants_feature')}
                    >
                        <select value={form.grants_feature} onChange={(event) => setField('grants_feature', event.target.value)}>
                            {(options.grantableFeatures || []).map((feature) => (
                                <option value={feature.value} key={feature.value || 'none'}>{feature.label}</option>
                            ))}
                        </select>
                    </Field>

                    <Field label="Category" error={firstError(errors, 'category')}>
                        <input
                            type="text"
                            value={form.category}
                            onChange={(event) => setField('category', event.target.value)}
                            placeholder="Engagement"
                        />
                    </Field>

                    <Field label="Colour" error={firstError(errors, 'category_tone')}>
                        <select value={form.category_tone} onChange={(event) => setField('category_tone', event.target.value)}>
                            {(options.categoryTones || []).map((tone) => (
                                <option value={tone} key={tone}>{tone}</option>
                            ))}
                        </select>
                    </Field>

                    <Field label="Icon" error={firstError(errors, 'icon')}>
                        <select value={form.icon} onChange={(event) => setField('icon', event.target.value)}>
                            {(options.icons || []).map((icon) => (
                                <option value={icon} key={icon}>{icon}</option>
                            ))}
                        </select>
                    </Field>

                    <Field label="Sort order" hint="Lower numbers appear first." error={firstError(errors, 'sort_order')}>
                        <input
                            type="number"
                            min={0}
                            value={form.sort_order}
                            onChange={(event) => setField('sort_order', event.target.value)}
                        />
                    </Field>
                </div>

                <label className="adm-addons-create-toggle">
                    <input
                        type="checkbox"
                        checked={form.is_active}
                        onChange={(event) => setField('is_active', event.target.checked)}
                    />
                    <span>
                        <strong>Available to gyms</strong>
                        <small>Switch off to hide it from billing pages. Gyms already paying for it keep their access.</small>
                    </span>
                </label>

                <footer className="adm-addons-create-actions">
                    <a className="adm-addons-button" href={payload.routes?.index || '/admin/addons'}>Cancel</a>
                    <button type="submit" className="adm-addons-button is-primary" disabled={saving}>
                        <Save size={16} aria-hidden="true" />
                        {saving ? 'Saving...' : (isEdit ? 'Save changes' : 'Create add-on')}
                    </button>
                </footer>
            </form>
        </div>
    );
}
