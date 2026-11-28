import React, { useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    ArrowLeft,
    BarChart3,
    Building2,
    CalendarDays,
    Check,
    ChevronRight,
    ClipboardList,
    Coins,
    CreditCard,
    Eye,
    Fingerprint,
    Globe2,
    Hash,
    Info,
    KeyRound,
    LogIn,
    LogOut,
    Mail,
    Nfc,
    QrCode,
    Send,
    TrendingUp,
    Users,
    X,
} from 'lucide-react';
import { requestJson } from '../admin-gyms/services/adminGymsApi.js';
import '../../css/admin-package-create.css';

const NON_POS_KIOSK_KEYS = [
    'kiosk_signin_register_enabled',
    'kiosk_signout_enabled',
    'kiosk_register_enabled',
];

// The platform prices in USD and lets Stripe adaptive pricing localise it at
// checkout. A package already saved in another currency still shows its own —
// currencyOptions below prepends it — but new ones are USD.
const CURRENCY_OPTIONS = ['USD'];

const CURRENCY_SYMBOLS = {
    GBP: '£',
    USD: '$',
    EUR: '€',
    AUD: 'A$',
    CAD: 'C$',
    NZD: 'NZ$',
};

const FEATURE_ENTITLEMENTS = [
    {
        key: 'classes_enabled',
        label: 'Classes & scheduling',
        description: 'Class timetable and bookings. Gates the Classes and Trainers limits.',
        icon: CalendarDays,
        tone: 'blue',
    },
    {
        key: 'reports_enabled',
        label: 'Reports',
        description: 'Reports dashboards for gym staff.',
        icon: BarChart3,
        tone: 'blue',
    },
    {
        key: 'reach_enabled',
        label: 'Reach',
        description: 'Campaigns, templates, automations and MailCast editing.',
        icon: Send,
        tone: 'purple',
    },
    {
        key: 'website_enabled',
        label: 'Custom website',
        description: 'Branded public website module.',
        icon: Globe2,
        tone: 'orange',
    },
    {
        key: 'kiosk_signin_register_enabled',
        label: 'Sign-in / Register terminal',
        description: 'Draws from the shared kiosk licence pool.',
        icon: LogIn,
        tone: 'blue',
    },
    {
        key: 'kiosk_signout_enabled',
        label: 'Sign-out terminal',
        description: 'Draws from the shared kiosk licence pool.',
        icon: LogOut,
        tone: 'blue',
    },
    {
        key: 'kiosk_register_enabled',
        label: 'Registration terminal',
        description: 'Draws from the shared kiosk licence pool.',
        icon: ClipboardList,
        tone: 'blue',
    },
    {
        key: 'kiosk_pos_enabled',
        label: 'POS terminal',
        description: 'Licensed separately from the shared kiosk pool.',
        icon: CreditCard,
        tone: 'purple',
    },
];

const ACCESS_ROWS = [
    {
        key: 'kiosk_qr_code',
        label: 'QR code check-in',
        description: 'Members check in by scanning a QR code at a kiosk.',
        icon: QrCode,
    },
    {
        key: 'fingerprint',
        label: 'Fingerprint check-in',
        description: 'Fingerprint readers on enabled kiosk terminals.',
        icon: Fingerprint,
    },
    {
        key: 'kiosk_rfid',
        label: 'RFID cards',
        description: 'Members check in with an RFID card or fob.',
        icon: Nfc,
    },
];

const FEATURE_LABELS = {
    classes_enabled: 'Classes & scheduling',
    reports_enabled: 'Reports',
    reach_enabled: 'Reach',
    website_enabled: 'Custom website',
    kiosk_qr_code: 'QR code check-in',
    fingerprint: 'Fingerprint check-in',
    kiosk_rfid: 'RFID cards',
    kiosk_signin_register_enabled: 'Sign-in / Register terminal',
    kiosk_signout_enabled: 'Sign-out terminal',
    kiosk_register_enabled: 'Registration terminal',
    kiosk_pos_enabled: 'POS terminal',
};

const asString = (value) => (value === null || value === undefined ? '' : String(value));
const fieldErrors = (errors, name) => (Array.isArray(errors?.[name]) ? errors[name] : []);

const readPayload = () => {
    const payloadNode = document.getElementById('admin-package-create-props');
    if (!payloadNode?.textContent) {
        return {};
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch {
        return {};
    }
};

const buildFormState = (form = {}) => {
    const features = form.features || {};
    const limits = form.limits || {};

    return {
        code: asString(form.code),
        name: asString(form.name),
        description: asString(form.description),
        display_order: asString(form.display_order ?? 0),
        currency: asString(form.currency || 'USD'),
        price: asString(form.price ?? '0.00'),
        billing_period: asString(form.billing_period || 'monthly'),
        stripe_price_id: asString(form.stripe_price_id),
        annual_price: asString(form.annual_price ?? ''),
        annual_stripe_price_id: asString(form.annual_stripe_price_id ?? ''),
        is_active: Boolean(form.is_active),
        is_public: Boolean(form.is_public),
        features: {
            classes_enabled: Boolean(features.classes_enabled),
            reports_enabled: Boolean(features.reports_enabled),
            reach_enabled: Boolean(features.reach_enabled),
            website_enabled: Boolean(features.website_enabled),
            kiosk_qr_code: Boolean(features.kiosk_qr_code),
            fingerprint: Boolean(features.fingerprint),
            kiosk_rfid: Boolean(features.kiosk_rfid),
            kiosk_signin_register_enabled: Boolean(features.kiosk_signin_register_enabled),
            kiosk_signout_enabled: Boolean(features.kiosk_signout_enabled),
            kiosk_register_enabled: Boolean(features.kiosk_register_enabled),
            kiosk_pos_enabled: Boolean(features.kiosk_pos_enabled),
        },
        limits: {
            max_classes: asString(limits.max_classes ?? 0),
            max_trainers: asString(limits.max_trainers ?? 0),
            kiosk_licenses: asString(limits.kiosk_licenses ?? 0),
            kiosk_pos_licenses: asString(limits.kiosk_pos_licenses ?? 0),
            max_members: asString(limits.max_members ?? ''),
            monthly_email_limit: asString(limits.monthly_email_limit ?? ''),
            max_gyms: asString(limits.max_gyms ?? ''),
        },
    };
};

const intOrNull = (value) => {
    const raw = asString(value).trim();
    if (raw === '') {
        return null;
    }

    const parsed = Number(raw);
    return Number.isFinite(parsed) ? Math.trunc(parsed) : null;
};

const clampMin = (value, min) => {
    const parsed = intOrNull(value);
    return String(parsed === null || parsed < min ? min : parsed);
};

const anyNonPosKioskEnabled = (features) => NON_POS_KIOSK_KEYS.some((key) => features[key]);

const toBackendPayload = (formState) => ({
    code: formState.code.trim(),
    name: formState.name.trim(),
    description: formState.description,
    display_order: intOrNull(formState.display_order) ?? 0,
    is_active: Boolean(formState.is_active),
    is_public: Boolean(formState.is_public),
    currency: formState.currency.trim().toUpperCase(),
    price: formState.price.trim() === '' ? '' : Number(formState.price),
    billing_period: formState.billing_period,
    stripe_price_id: formState.stripe_price_id.trim(),
    annual_price: formState.annual_price.trim() === '' ? '' : Number(formState.annual_price),
    annual_stripe_price_id: formState.annual_stripe_price_id.trim(),
    features: {
        classes_enabled: Boolean(formState.features.classes_enabled),
        reports_enabled: Boolean(formState.features.reports_enabled),
        reach_enabled: Boolean(formState.features.reach_enabled),
        website_enabled: Boolean(formState.features.website_enabled),
        kiosk_qr_code: Boolean(formState.features.kiosk_qr_code),
        fingerprint: Boolean(formState.features.fingerprint),
        kiosk_rfid: Boolean(formState.features.kiosk_rfid),
        kiosk_signin_register_enabled: Boolean(formState.features.kiosk_signin_register_enabled),
        kiosk_signout_enabled: Boolean(formState.features.kiosk_signout_enabled),
        kiosk_register_enabled: Boolean(formState.features.kiosk_register_enabled),
        kiosk_pos_enabled: Boolean(formState.features.kiosk_pos_enabled),
    },
    limits: {
        max_classes: intOrNull(formState.limits.max_classes) ?? 0,
        max_trainers: intOrNull(formState.limits.max_trainers) ?? 0,
        kiosk_licenses: intOrNull(formState.limits.kiosk_licenses) ?? 0,
        kiosk_pos_licenses: intOrNull(formState.limits.kiosk_pos_licenses) ?? 0,
        max_members: intOrNull(formState.limits.max_members),
        monthly_email_limit: intOrNull(formState.limits.monthly_email_limit),
        max_gyms: intOrNull(formState.limits.max_gyms),
    },
});

function validatePackageForm(formState) {
    const errors = {};
    const add = (field, message) => {
        errors[field] = [...(errors[field] || []), message];
    };

    if (!formState.code.trim()) {
        add('code', 'Package code is required.');
    }
    if (!formState.name.trim()) {
        add('name', 'Package name is required.');
    }
    if (formState.currency.trim().length !== 3) {
        add('currency', 'Currency must be a 3-letter code.');
    }
    if (formState.price.trim() === '' || !Number.isFinite(Number(formState.price)) || Number(formState.price) < 0) {
        add('price', 'Enter a price of 0 or more.');
    }
    const annualPrice = formState.annual_price.trim();
    if (annualPrice !== '' && (!Number.isFinite(Number(annualPrice)) || Number(annualPrice) < 0)) {
        add('annual_price', 'Enter an annual price of 0 or more.');
    }

    return errors;
}

const showToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `apc-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.remove(), 4200);
};

function formatMoney(amount, currency, fractionDigits = 2) {
    const value = Number(amount);

    try {
        return new Intl.NumberFormat('en-US', {
            style: 'currency',
            currency: currency || 'USD',
            minimumFractionDigits: fractionDigits,
            maximumFractionDigits: fractionDigits,
        }).format(Number.isFinite(value) ? value : 0);
    } catch {
        return `${currency || 'USD'} ${Number.isFinite(value) ? value.toFixed(fractionDigits) : '0.00'}`;
    }
}

function formatLimit(value) {
    const parsed = intOrNull(value);
    if (parsed === null || parsed <= 0) {
        return 'Unlimited';
    }

    return new Intl.NumberFormat('en-GB').format(parsed);
}

const monthlyPrice = (formState) => {
    const price = Number(formState.price);
    if (!Number.isFinite(price) || price <= 0) {
        return 0;
    }

    return formState.billing_period === 'yearly' ? price / 12 : price;
};

function IconTile({ icon: Icon, tone = 'blue' }) {
    return (
        <span className={`apc-icon-tile tone-${tone}`}>
            <Icon size={17} aria-hidden="true" />
        </span>
    );
}

function SectionCard({ number, title, description, action, children, className = '' }) {
    return (
        <section className={`apc-panel ${className}`}>
            <header className="apc-panel-head">
                <div className="apc-panel-title">
                    <span className="apc-step" aria-hidden="true">{number}</span>
                    <div>
                        <h2>{title}</h2>
                        {description ? <p>{description}</p> : null}
                    </div>
                </div>
                {action}
            </header>
            {children}
        </section>
    );
}

function FieldError({ errors, name }) {
    const messages = fieldErrors(errors, name);
    if (messages.length === 0) {
        return null;
    }

    return <small className="apc-error" role="alert">{messages[0]}</small>;
}

function FormField({ errors, label, name, required = false, helper, children, className = '' }) {
    const hasError = fieldErrors(errors, name).length > 0;

    return (
        <label className={`apc-field ${hasError ? 'has-error' : ''} ${className}`}>
            <span className="apc-field-label">
                {label}
                {required ? <b aria-hidden="true"> *</b> : null}
            </span>
            {children}
            <FieldError errors={errors} name={name} />
            {helper ? <small className="apc-helper">{helper}</small> : null}
        </label>
    );
}

function Segmented({ label, value, options, onChange }) {
    return (
        <div className="apc-segmented" role="radiogroup" aria-label={label}>
            {options.map((option) => (
                <button
                    type="button"
                    key={option.value}
                    role="radio"
                    aria-checked={value === option.value}
                    className={`apc-segment ${value === option.value ? 'is-on' : ''}`}
                    onClick={() => onChange(option.value)}
                >
                    {option.icon ? <option.icon size={14} aria-hidden="true" /> : null}
                    {option.label}
                </button>
            ))}
        </div>
    );
}

function Switch({ checked, disabled = false, label, onChange }) {
    return (
        <span className="apc-switch-wrap">
            <input
                type="checkbox"
                className="apc-switch-input"
                role="switch"
                checked={checked}
                disabled={disabled}
                aria-label={label}
                onChange={(event) => onChange?.(event.target.checked)}
            />
            <span className="apc-switch" aria-hidden="true" />
        </span>
    );
}

function Badge({ tone = 'neutral', icon: Icon, children }) {
    return (
        <span className={`apc-badge is-${tone}`}>
            {Icon ? <Icon size={12} aria-hidden="true" /> : null}
            {children}
        </span>
    );
}

function InfoNote({ children }) {
    return (
        <div className="apc-info-note">
            <Info size={15} aria-hidden="true" />
            <p>{children}</p>
        </div>
    );
}

function PageHeader({ meta, routes, isSaving, savingMode, onSaveDraft, onCreate }) {
    return (
        <header className="apc-page-head">
            <div>
                <nav className="apc-breadcrumb" aria-label="Breadcrumb">
                    <span>Billing</span>
                    <ChevronRight size={13} aria-hidden="true" />
                    <a href={routes?.index || '/admin/packages'}>Gym Packages</a>
                    <ChevronRight size={13} aria-hidden="true" />
                    <span aria-current="page" className="is-current">Create Package</span>
                </nav>
                <h1>{meta?.title || 'Create Gym Package'}</h1>
                <p>{meta?.subtitle || 'Set pricing, limits, features and availability for a new gym subscription package.'}</p>
            </div>
            <div className="apc-head-actions">
                <a className="apc-button" href={routes?.index || '/admin/packages'}>
                    <ArrowLeft size={15} aria-hidden="true" />
                    <span>Back to Packages</span>
                </a>
                <button type="button" className="apc-button" onClick={onSaveDraft} disabled={isSaving}>
                    {isSaving && savingMode === 'draft' ? 'Saving...' : 'Save as Draft'}
                </button>
                <button type="button" className="apc-button apc-button-primary" onClick={onCreate} disabled={isSaving}>
                    <Check size={15} aria-hidden="true" />
                    <span>{isSaving && savingMode === 'create' ? 'Creating...' : 'Create Package'}</span>
                </button>
            </div>
        </header>
    );
}

function PackageBasicsCard({ formState, setField, errors }) {
    return (
        <SectionCard
            number="1"
            title="Package Basics"
            description="Name, code and status for this package."
        >
            <div className="apc-form-grid is-two">
                <FormField errors={errors} label="Package Name" name="name" required>
                    <input
                        name="name"
                        value={formState.name}
                        onChange={(event) => setField('name', event.target.value)}
                        placeholder="Growth"
                        required
                        aria-invalid={fieldErrors(errors, 'name').length > 0 || undefined}
                    />
                </FormField>
                <FormField
                    errors={errors}
                    label="Internal Code / SKU"
                    name="code"
                    required
                    helper="Stable identifier used in URLs and checkout. Lowercase, no spaces."
                >
                    <input
                        name="code"
                        value={formState.code}
                        onChange={(event) => setField('code', event.target.value)}
                        placeholder="growth"
                        required
                        aria-invalid={fieldErrors(errors, 'code').length > 0 || undefined}
                    />
                </FormField>
            </div>

            <div className="apc-form-grid is-split">
                <FormField errors={errors} label="Description" name="description">
                    <textarea
                        name="description"
                        rows="3"
                        value={formState.description}
                        onChange={(event) => setField('description', event.target.value)}
                        placeholder="Who is this package for?"
                    />
                </FormField>
                <FormField errors={errors} label="Package Status" name="is_active" helper="Draft packages cannot be selected for new subscriptions.">
                    <Segmented
                        label="Package status"
                        value={formState.is_active ? 'active' : 'draft'}
                        options={[
                            { value: 'draft', label: 'Draft' },
                            { value: 'active', label: 'Active' },
                        ]}
                        onChange={(value) => setField('is_active', value === 'active')}
                    />
                </FormField>
            </div>
        </SectionCard>
    );
}

function PricingBillingCard({ formState, setField, errors }) {
    const currencyOptions = CURRENCY_OPTIONS.includes(formState.currency)
        ? CURRENCY_OPTIONS
        : [formState.currency, ...CURRENCY_OPTIONS];

    return (
        <SectionCard
            number="2"
            title="Pricing & Billing"
            description="What gyms pay for this package and how often."
        >
            <FormField errors={errors} label="Billing Cycle" name="billing_period" required className="apc-field-block">
                <Segmented
                    label="Billing cycle"
                    value={formState.billing_period}
                    options={[
                        { value: 'monthly', label: 'Monthly', icon: CalendarDays },
                        { value: 'yearly', label: 'Yearly', icon: CalendarDays },
                    ]}
                    onChange={(value) => setField('billing_period', value)}
                />
            </FormField>

            <div className="apc-form-grid is-two">
                <FormField
                    errors={errors}
                    label={`Price (per ${formState.billing_period === 'yearly' ? 'year' : 'month'}, ex. tax)`}
                    name="price"
                    required
                >
                    <span className="apc-input-prefix">
                        <em>{CURRENCY_SYMBOLS[formState.currency] || formState.currency}</em>
                        <input
                            type="number"
                            name="price"
                            step="0.01"
                            min="0"
                            value={formState.price}
                            onChange={(event) => setField('price', event.target.value)}
                            required
                            aria-invalid={fieldErrors(errors, 'price').length > 0 || undefined}
                        />
                    </span>
                </FormField>
                <FormField errors={errors} label="Currency" name="currency" required>
                    <select
                        name="currency"
                        value={formState.currency}
                        onChange={(event) => setField('currency', event.target.value)}
                        required
                    >
                        {currencyOptions.map((code) => (
                            <option value={code} key={code}>{code}</option>
                        ))}
                    </select>
                </FormField>
            </div>

            <FormField
                errors={errors}
                label="Stripe Price ID"
                name="stripe_price_id"
                className="apc-field-block"
                helper="From your Stripe Dashboard. Required before gyms can subscribe online."
            >
                <input
                    name="stripe_price_id"
                    value={formState.stripe_price_id}
                    onChange={(event) => setField('stripe_price_id', event.target.value)}
                    placeholder="price_1234567890"
                />
            </FormField>

            {formState.billing_period !== 'yearly' ? (
                <div className="apc-form-grid is-two">
                    <FormField
                        errors={errors}
                        label={`Annual price (${formState.currency || 'base'})`}
                        name="annual_price"
                        helper="Charged once per year. Leave blank to sell this package monthly only."
                    >
                        <span className="apc-input-prefix">
                            <em>{CURRENCY_SYMBOLS[formState.currency] || formState.currency}</em>
                            <input
                                type="number"
                                name="annual_price"
                                step="0.01"
                                min="0"
                                value={formState.annual_price}
                                onChange={(event) => setField('annual_price', event.target.value)}
                                aria-invalid={fieldErrors(errors, 'annual_price').length > 0 || undefined}
                            />
                        </span>
                    </FormField>
                    <FormField
                        errors={errors}
                        label="Annual Stripe Price ID"
                        name="annual_stripe_price_id"
                        helper="A yearly recurring Stripe price. Required before gyms can subscribe annually."
                    >
                        <input
                            name="annual_stripe_price_id"
                            value={formState.annual_stripe_price_id}
                            onChange={(event) => setField('annual_stripe_price_id', event.target.value)}
                            placeholder="price_1234567890"
                        />
                    </FormField>
                </div>
            ) : null}
        </SectionCard>
    );
}

function LimitsCapacityCard({ formState, setLimit, clampLimit, errors }) {
    const classesEnabled = Boolean(formState.features.classes_enabled);
    const posEnabled = Boolean(formState.features.kiosk_pos_enabled);
    const kioskEnabled = anyNonPosKioskEnabled(formState.features);

    return (
        <SectionCard
            number="3"
            title="Limits & Capacity"
            description="Leave a limit blank for unlimited."
        >
            <div className="apc-form-grid is-three">
                <FormField errors={errors} label="Max Members" name="limits.max_members">
                    <input
                        type="number"
                        min="1"
                        value={formState.limits.max_members}
                        onChange={(event) => setLimit('max_members', event.target.value)}
                        placeholder="Unlimited"
                        aria-invalid={fieldErrors(errors, 'limits.max_members').length > 0 || undefined}
                    />
                </FormField>
                <FormField errors={errors} label="Max Gyms in Network" name="limits.max_gyms">
                    <input
                        type="number"
                        min="1"
                        value={formState.limits.max_gyms}
                        onChange={(event) => setLimit('max_gyms', event.target.value)}
                        placeholder="Unlimited"
                        aria-invalid={fieldErrors(errors, 'limits.max_gyms').length > 0 || undefined}
                    />
                </FormField>
                <FormField
                    errors={errors}
                    label="Monthly Email Limit"
                    name="limits.monthly_email_limit"
                    helper="Counts every outbound recipient, including Reach, replies, OTP and transactional mail."
                >
                    <input
                        type="number"
                        min="1"
                        value={formState.limits.monthly_email_limit}
                        onChange={(event) => setLimit('monthly_email_limit', event.target.value)}
                        placeholder="Unlimited"
                        aria-invalid={fieldErrors(errors, 'limits.monthly_email_limit').length > 0 || undefined}
                    />
                </FormField>
            </div>

            <div className={`apc-form-grid is-three ${classesEnabled ? '' : 'is-muted'}`}>
                <FormField
                    errors={errors}
                    label="Max Classes"
                    name="limits.max_classes"
                    helper={classesEnabled ? 'Must be 1 or greater while classes are included.' : 'Include Classes & scheduling to set this.'}
                >
                    <input
                        type="number"
                        min={classesEnabled ? 1 : 0}
                        value={formState.limits.max_classes}
                        disabled={!classesEnabled}
                        onChange={(event) => setLimit('max_classes', event.target.value)}
                        onBlur={() => clampLimit('max_classes', classesEnabled ? 1 : 0)}
                        aria-invalid={fieldErrors(errors, 'limits.max_classes').length > 0 || undefined}
                    />
                </FormField>
                <FormField
                    errors={errors}
                    label="Max Trainers"
                    name="limits.max_trainers"
                    helper={classesEnabled ? 'Must be 1 or greater while classes are included.' : 'Include Classes & scheduling to set this.'}
                >
                    <input
                        type="number"
                        min={classesEnabled ? 1 : 0}
                        value={formState.limits.max_trainers}
                        disabled={!classesEnabled}
                        onChange={(event) => setLimit('max_trainers', event.target.value)}
                        onBlur={() => clampLimit('max_trainers', classesEnabled ? 1 : 0)}
                        aria-invalid={fieldErrors(errors, 'limits.max_trainers').length > 0 || undefined}
                    />
                </FormField>
                <span aria-hidden="true" />
            </div>

            <div className="apc-form-grid is-three">
                <FormField
                    errors={errors}
                    label="Shared Kiosk Licences"
                    name="limits.kiosk_licenses"
                    helper="One pool shared by the Sign-in/Register, Sign-out and Registration terminals."
                >
                    <input
                        type="number"
                        step="1"
                        min={kioskEnabled ? 1 : 0}
                        value={formState.limits.kiosk_licenses}
                        onChange={(event) => setLimit('kiosk_licenses', event.target.value)}
                        onBlur={() => clampLimit('kiosk_licenses', kioskEnabled ? 1 : 0)}
                        aria-invalid={fieldErrors(errors, 'limits.kiosk_licenses').length > 0 || undefined}
                    />
                </FormField>
                <FormField
                    errors={errors}
                    label="POS Terminal Licences"
                    name="limits.kiosk_pos_licenses"
                    helper={posEnabled ? 'Must be 1 or greater while the POS terminal is included.' : 'Include the POS terminal to set this.'}
                    className={posEnabled ? '' : 'is-muted'}
                >
                    <input
                        type="number"
                        step="1"
                        min={posEnabled ? 1 : 0}
                        value={formState.limits.kiosk_pos_licenses}
                        disabled={!posEnabled}
                        onChange={(event) => setLimit('kiosk_pos_licenses', event.target.value)}
                        onBlur={() => clampLimit('kiosk_pos_licenses', posEnabled ? 1 : 0)}
                        aria-invalid={fieldErrors(errors, 'limits.kiosk_pos_licenses').length > 0 || undefined}
                    />
                </FormField>
                <span aria-hidden="true" />
            </div>
        </SectionCard>
    );
}

function EntitlementSelect({ included, label, onChange }) {
    return (
        <select
            className={`apc-entitlement-select ${included ? 'is-included' : 'is-excluded'}`}
            value={included ? 'included' : 'excluded'}
            aria-label={`${label} entitlement`}
            onChange={(event) => onChange(event.target.value === 'included')}
        >
            <option value="included">Included</option>
            <option value="excluded">Not included</option>
        </select>
    );
}

function FeatureEntitlementsCard({ formState, setFeature }) {
    return (
        <SectionCard
            number="4"
            title="Feature Entitlements"
            description="Choose which product areas this package includes."
            action={(
                <span className="apc-legend" aria-hidden="true">
                    <i className="apc-legend-dot is-included" /> Included
                    <i className="apc-legend-dot is-excluded" /> Not included
                </span>
            )}
        >
            <div className="apc-entitlement-grid">
                {FEATURE_ENTITLEMENTS.map(({ key, label, description, icon: Icon, tone }) => {
                    const included = Boolean(formState.features[key]);

                    return (
                        <div className={`apc-entitlement ${included ? 'is-on' : ''}`} key={key}>
                            <IconTile icon={Icon} tone={tone} />
                            <div className="apc-entitlement-copy">
                                <strong>{label}</strong>
                                <small>{description}</small>
                            </div>
                            <EntitlementSelect
                                included={included}
                                label={label}
                                onChange={(checked) => setFeature(key, checked)}
                            />
                        </div>
                    );
                })}
            </div>
        </SectionCard>
    );
}

function HardwareAccessCard({ formState, setFeature }) {
    const pinIncluded = anyNonPosKioskEnabled(formState.features);

    return (
        <SectionCard
            number="5"
            title="Hardware & Access"
            description="Access methods members can use at kiosks and doors."
        >
            <div className="apc-access-list">
                <div className={`apc-access-row is-locked ${pinIncluded ? 'is-on' : ''}`}>
                    <IconTile icon={KeyRound} tone={pinIncluded ? 'blue' : 'neutral'} />
                    <div>
                        <strong>PIN access</strong>
                        <small>
                            {pinIncluded
                                ? 'Included because a kiosk terminal is enabled.'
                                : 'Included automatically when a kiosk terminal is enabled.'}
                        </small>
                    </div>
                    <Badge tone={pinIncluded ? 'blue' : 'neutral'}>{pinIncluded ? 'Included' : 'Follows kiosks'}</Badge>
                </div>
                {ACCESS_ROWS.map(({ key, label, description, icon: Icon }) => {
                    const enabled = Boolean(formState.features[key]);

                    return (
                        <div className={`apc-access-row ${enabled ? 'is-on' : ''}`} key={key}>
                            <IconTile icon={Icon} tone={enabled ? 'blue' : 'neutral'} />
                            <div>
                                <strong>{label}</strong>
                                <small>{description}</small>
                            </div>
                            <Switch
                                checked={enabled}
                                label={label}
                                onChange={(checked) => setFeature(key, checked)}
                            />
                        </div>
                    );
                })}
            </div>
            <InfoNote>
                Hardware such as fingerprint readers and RFID scanners needs compatible devices at the gym.
                These toggles control what the package allows, not what is installed.
            </InfoNote>
        </SectionCard>
    );
}

function AvailabilityCard({ formState, setField, errors }) {
    return (
        <SectionCard
            number="6"
            title="Availability & Visibility"
            description="Where this package appears once it is active."
        >
            <div className="apc-form-grid is-split">
                <FormField
                    errors={errors}
                    label="Visibility"
                    name="is_public"
                    helper={formState.is_public
                        ? 'Shown on the public Billing/Plans page.'
                        : 'Hidden from the Plans page. Admins can still assign it to gyms.'}
                >
                    <Segmented
                        label="Visibility"
                        value={formState.is_public ? 'public' : 'internal'}
                        options={[
                            { value: 'public', label: 'Public', icon: Eye },
                            { value: 'internal', label: 'Internal' },
                        ]}
                        onChange={(value) => setField('is_public', value === 'public')}
                    />
                </FormField>
                <FormField
                    errors={errors}
                    label="Display Order"
                    name="display_order"
                    helper="Lower numbers appear first on the packages list and Plans page."
                >
                    <input
                        type="number"
                        name="display_order"
                        min="0"
                        max="1000"
                        value={formState.display_order}
                        onChange={(event) => setField('display_order', event.target.value)}
                    />
                </FormField>
            </div>
        </SectionCard>
    );
}

function RailCard({ letter, title, action, children, className = '' }) {
    return (
        <section className={`apc-panel apc-rail-card ${className}`}>
            <header className="apc-rail-head">
                <div className="apc-rail-title">
                    <span className="apc-rail-letter" aria-hidden="true">{letter}</span>
                    <h2>{title}</h2>
                </div>
                {action}
            </header>
            {children}
        </section>
    );
}

function PackageSummaryCard({ formState }) {
    const summaryRows = [
        { label: 'Billing Cycle', icon: CalendarDays, value: formState.billing_period === 'yearly' ? 'Yearly' : 'Monthly' },
        { label: 'Currency', icon: Coins, value: formState.currency },
        { label: 'Display Order', icon: Hash, value: formState.display_order || '0' },
        ...(formState.stripe_price_id.trim() !== ''
            ? [{ label: 'Stripe Price ID', icon: CreditCard, value: formState.stripe_price_id }]
            : []),
    ];

    const limitRows = [
        { label: 'Max Members', icon: Users, value: formatLimit(formState.limits.max_members) },
        { label: 'Monthly Emails', icon: Mail, value: formatLimit(formState.limits.monthly_email_limit) },
        { label: 'Max Gyms in Network', icon: Building2, value: formatLimit(formState.limits.max_gyms) },
    ];

    return (
        <RailCard letter="A" title="Package Summary">
            <div className="apc-summary-hero">
                <strong>{formState.name.trim() || 'Untitled package'}</strong>
                {formState.code.trim() !== '' ? <span className="apc-code-pill">{formState.code}</span> : null}
                <em className="apc-summary-price">{formatMoney(formState.price, formState.currency)}</em>
                <small>per {formState.billing_period === 'yearly' ? 'year' : 'month'}</small>
                <div className="apc-summary-badges">
                    <Badge tone={formState.is_active ? 'green' : 'orange'} icon={formState.is_active ? Check : undefined}>
                        {formState.is_active ? 'Active' : 'Draft'}
                    </Badge>
                    <Badge tone={formState.is_public ? 'green' : 'purple'} icon={Eye}>
                        {formState.is_public ? 'Public' : 'Internal'}
                    </Badge>
                </div>
            </div>

            <dl className="apc-summary-rows">
                {summaryRows.map(({ label, icon: Icon, value }) => (
                    <div className="apc-summary-row" key={label}>
                        <dt>
                            <Icon size={13} aria-hidden="true" />
                            {label}
                        </dt>
                        <dd>{value}</dd>
                    </div>
                ))}
            </dl>

            <h3>Included Limits</h3>
            <dl className="apc-summary-rows">
                {limitRows.map(({ label, icon: Icon, value }) => (
                    <div className="apc-summary-row" key={label}>
                        <dt>
                            <Icon size={13} aria-hidden="true" />
                            {label}
                        </dt>
                        <dd>{value}</dd>
                    </div>
                ))}
            </dl>
        </RailCard>
    );
}

function FeaturesSnapshotCard({ formState }) {
    const allKeys = Object.keys(FEATURE_LABELS);
    const enabled = allKeys.filter((key) => formState.features[key]);
    const pinIncluded = anyNonPosKioskEnabled(formState.features);
    const visible = enabled.slice(0, 6);
    const remaining = enabled.length - visible.length;

    return (
        <RailCard
            letter="B"
            title="Included Features"
            action={<span className="apc-rail-count">{enabled.length} of {allKeys.length} included</span>}
        >
            {enabled.length > 0 ? (
                <ul className="apc-snapshot-list">
                    {visible.map((key) => (
                        <li key={key}>
                            <Check size={13} aria-hidden="true" />
                            {FEATURE_LABELS[key]}
                        </li>
                    ))}
                    {pinIncluded ? (
                        <li>
                            <Check size={13} aria-hidden="true" />
                            PIN access (with kiosk terminals)
                        </li>
                    ) : null}
                    {remaining > 0 ? <li className="apc-snapshot-more">and {remaining} more</li> : null}
                </ul>
            ) : (
                <p className="apc-rail-empty">No features included yet.</p>
            )}
        </RailCard>
    );
}

function RevenueEstimatorCard({ formState, stats, estimatorGyms, setEstimatorGyms }) {
    const gyms = Math.max(0, intOrNull(estimatorGyms) ?? 0);
    const perGymMonthly = monthlyPrice(formState);
    const mrr = perGymMonthly * gyms;
    const billableGyms = Number(stats?.billableGyms ?? 0);

    return (
        <RailCard letter="C" title="Revenue Estimator" className="apc-estimator">
            <label className="apc-field">
                <span className="apc-field-label">Gyms on this package</span>
                <input
                    type="number"
                    min="0"
                    value={estimatorGyms}
                    onChange={(event) => setEstimatorGyms(event.target.value)}
                />
                <small className="apc-helper">
                    The platform has {new Intl.NumberFormat('en-GB').format(billableGyms)} {billableGyms === 1 ? 'gym' : 'gyms'} with an active billing status today.
                </small>
            </label>

            <div className="apc-estimator-grid">
                <div className="apc-estimator-stat">
                    <strong>{formatMoney(mrr, formState.currency, mrr >= 1000 ? 0 : 2)}</strong>
                    <small>Est. monthly revenue</small>
                </div>
                <div className="apc-estimator-stat">
                    <strong>{formatMoney(mrr * 12, formState.currency, 0)}</strong>
                    <small>Est. yearly revenue</small>
                </div>
                <div className="apc-estimator-stat">
                    <strong>{formatMoney(perGymMonthly, formState.currency)}</strong>
                    <small>Per gym / month</small>
                </div>
            </div>

            <p className="apc-estimator-note">
                <TrendingUp size={13} aria-hidden="true" />
                Price multiplied by the gym count above. Yearly pricing is divided by 12 for the monthly figure.
            </p>
        </RailCard>
    );
}

function PackagePreviewCard({ formState }) {
    const previewFeatures = Object.keys(FEATURE_LABELS)
        .filter((key) => formState.features[key])
        .slice(0, 5);

    return (
        <RailCard letter="D" title="Package Preview">
            <div className="apc-preview-card">
                <strong>{formState.name.trim() || 'Untitled package'}</strong>
                <em>{formatMoney(formState.price, formState.currency)}</em>
                <small>billed {formState.billing_period === 'yearly' ? 'yearly' : 'monthly'}</small>
                {formState.description.trim() !== '' ? <p>{formState.description}</p> : null}
                <ul>
                    {intOrNull(formState.limits.max_members) !== null ? (
                        <li>
                            <Check size={12} aria-hidden="true" />
                            Up to {formatLimit(formState.limits.max_members)} members
                        </li>
                    ) : (
                        <li>
                            <Check size={12} aria-hidden="true" />
                            Unlimited members
                        </li>
                    )}
                    {previewFeatures.map((key) => (
                        <li key={key}>
                            <Check size={12} aria-hidden="true" />
                            {FEATURE_LABELS[key]}
                        </li>
                    ))}
                </ul>
                <span className="apc-preview-cta" aria-hidden="true">Choose {formState.name.trim() || 'this package'}</span>
            </div>
            {!formState.is_public ? (
                <p className="apc-rail-empty">Internal packages do not appear on the Plans page.</p>
            ) : null}
        </RailCard>
    );
}

function CompletionChecklistCard({ formState }) {
    const items = [
        {
            label: 'Name and code',
            done: formState.name.trim() !== '' && formState.code.trim() !== '',
        },
        {
            label: 'Pricing',
            done: formState.price.trim() !== ''
                && Number.isFinite(Number(formState.price))
                && Number(formState.price) >= 0,
        },
        {
            label: 'At least one feature included',
            done: Object.keys(FEATURE_LABELS).some((key) => formState.features[key]),
        },
        {
            label: 'Description',
            done: formState.description.trim() !== '',
            optional: true,
        },
        {
            label: 'Stripe Price ID',
            done: formState.stripe_price_id.trim() !== '',
            optional: true,
            hint: 'Needed before gyms can subscribe online.',
        },
    ];

    const doneCount = items.filter((item) => item.done).length;
    const percent = Math.round((doneCount / items.length) * 100);

    return (
        <RailCard
            letter="E"
            title="Completion Checklist"
            action={<span className="apc-rail-count">{percent}%</span>}
        >
            <div className="apc-progress" role="progressbar" aria-valuenow={percent} aria-valuemin={0} aria-valuemax={100}>
                <span style={{ width: `${percent}%` }} />
            </div>
            <ul className="apc-checklist">
                {items.map(({ label, done, optional, hint }) => (
                    <li className={done ? 'is-done' : ''} key={label}>
                        <span className="apc-checklist-mark" aria-hidden="true">
                            {done ? <Check size={12} /> : null}
                        </span>
                        <span className="apc-checklist-label">
                            {label}
                            {optional ? <small> (optional)</small> : null}
                        </span>
                        {!done && hint ? <small className="apc-checklist-hint">{hint}</small> : null}
                    </li>
                ))}
            </ul>
        </RailCard>
    );
}

function FormActions({ isSaving, savingMode, onCancel, onSaveDraft }) {
    return (
        <section className="apc-actions">
            <button type="button" className="apc-button" onClick={onCancel} disabled={isSaving}>
                Cancel
            </button>
            <div className="apc-actions-right">
                <button type="button" className="apc-button" onClick={onSaveDraft} disabled={isSaving}>
                    {isSaving && savingMode === 'draft' ? 'Saving...' : 'Save as Draft'}
                </button>
                <button type="submit" className="apc-button apc-button-primary" disabled={isSaving}>
                    <Check size={15} aria-hidden="true" />
                    <span>{isSaving && savingMode === 'create' ? 'Creating...' : 'Create Package'}</span>
                </button>
            </div>
        </section>
    );
}

function ConfirmDiscardDialog({ open, loading, onCancel, onConfirm }) {
    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                onCancel();
            }
        };

        document.addEventListener('keydown', onKeyDown);
        return () => document.removeEventListener('keydown', onKeyDown);
    }, [open, onCancel]);

    if (!open) {
        return null;
    }

    return (
        <div className="apc-dialog-backdrop" role="presentation">
            <section className="apc-dialog" role="dialog" aria-modal="true" aria-labelledby="apc-dialog-title">
                <header>
                    <h2 id="apc-dialog-title">Discard Package</h2>
                    <button type="button" aria-label="Close dialog" onClick={onCancel}>
                        <X size={17} aria-hidden="true" />
                    </button>
                </header>
                <p>This package has not been created yet. Leave this page and discard what you entered?</p>
                <footer>
                    <button type="button" className="apc-button" onClick={onCancel} disabled={loading}>Keep Editing</button>
                    <button type="button" className="apc-button apc-button-primary" onClick={onConfirm} disabled={loading}>
                        Discard
                    </button>
                </footer>
            </section>
        </div>
    );
}

function AdminPackageCreatePage({ payload = {} }) {
    const routes = payload.routes || {};
    const stats = payload.stats || {};
    const [formState, setFormState] = useState(() => buildFormState(payload.form));
    const [initialState] = useState(() => buildFormState(payload.form));
    const [errors, setErrors] = useState({});
    const [savingMode, setSavingMode] = useState(null);
    const [showDiscard, setShowDiscard] = useState(false);
    const [estimatorGyms, setEstimatorGyms] = useState(() => {
        const billable = Number(payload.stats?.billableGyms ?? 0);
        return String(billable > 0 ? billable : 10);
    });
    const allowLeaveRef = useRef(false);
    const isSaving = savingMode !== null;
    const isDirty = useMemo(
        () => JSON.stringify(formState) !== JSON.stringify(initialState),
        [formState, initialState],
    );

    const clearFieldError = (name) => {
        setErrors((current) => {
            if (!current[name]) {
                return current;
            }

            const next = { ...current };
            delete next[name];
            return next;
        });
    };

    const setField = (name, value) => {
        setFormState((current) => ({ ...current, [name]: value }));
        clearFieldError(name);
    };

    const setLimit = (key, value) => {
        setFormState((current) => ({
            ...current,
            limits: { ...current.limits, [key]: value },
        }));
        clearFieldError(`limits.${key}`);
    };

    const clampLimit = (key, min) => {
        setFormState((current) => ({
            ...current,
            limits: { ...current.limits, [key]: clampMin(current.limits[key], min) },
        }));
    };

    const setFeature = (key, enabled) => {
        setFormState((current) => {
            const features = { ...current.features, [key]: enabled };
            const limits = { ...current.limits };

            if (key === 'classes_enabled') {
                limits.max_classes = enabled ? clampMin(limits.max_classes, 1) : '0';
                limits.max_trainers = enabled ? clampMin(limits.max_trainers, 1) : '0';
            }

            if (key === 'kiosk_pos_enabled') {
                limits.kiosk_pos_licenses = enabled ? clampMin(limits.kiosk_pos_licenses, 1) : '0';
            }

            if (NON_POS_KIOSK_KEYS.includes(key) && anyNonPosKioskEnabled(features)) {
                limits.kiosk_licenses = clampMin(limits.kiosk_licenses, 1);
            }

            return { ...current, features, limits };
        });
        clearFieldError(`features.${key}`);
    };

    useEffect(() => {
        const onBeforeUnload = (event) => {
            if (!isDirty || allowLeaveRef.current) {
                return;
            }

            event.preventDefault();
            event.returnValue = '';
        };

        window.addEventListener('beforeunload', onBeforeUnload);
        return () => window.removeEventListener('beforeunload', onBeforeUnload);
    }, [isDirty]);

    const submitPackage = async (mode) => {
        if (isSaving) {
            return;
        }

        const nextState = mode === 'draft' ? { ...formState, is_active: false } : formState;
        if (mode === 'draft') {
            setFormState(nextState);
        }

        const validationErrors = validatePackageForm(nextState);
        if (Object.keys(validationErrors).length > 0) {
            setErrors(validationErrors);
            showToast('Check the highlighted fields and try again.', 'error');
            return;
        }

        setSavingMode(mode);
        try {
            const response = await requestJson(routes.store, {
                method: 'POST',
                data: toBackendPayload(nextState),
            });
            setErrors({});
            allowLeaveRef.current = true;
            showToast(response?.message || 'Package created successfully.');
            window.location.assign(response?.redirectUrl || routes.index || '/admin/packages');
        } catch (error) {
            setErrors(error?.errors || {});
            showToast(error?.message || 'Package could not be created.', 'error');
            setSavingMode(null);
        }
    };

    const handleSubmit = (event) => {
        event.preventDefault();
        void submitPackage('create');
    };

    const cancelCreate = () => {
        if (isDirty) {
            setShowDiscard(true);
            return;
        }

        window.location.assign(routes.index || '/admin/packages');
    };

    const confirmDiscard = () => {
        allowLeaveRef.current = true;
        setShowDiscard(false);
        window.location.assign(routes.index || '/admin/packages');
    };

    return (
        <div className="admin-package-create-react">
            <PageHeader
                meta={payload.meta}
                routes={routes}
                isSaving={isSaving}
                savingMode={savingMode}
                onSaveDraft={() => void submitPackage('draft')}
                onCreate={() => void submitPackage('create')}
            />
            <form className="apc-layout" onSubmit={handleSubmit} noValidate>
                <div className="apc-area-main">
                    <PackageBasicsCard formState={formState} setField={setField} errors={errors} />
                    <PricingBillingCard formState={formState} setField={setField} errors={errors} />
                    <LimitsCapacityCard
                        formState={formState}
                        setLimit={setLimit}
                        clampLimit={clampLimit}
                        errors={errors}
                    />
                    <FeatureEntitlementsCard formState={formState} setFeature={setFeature} />
                    <HardwareAccessCard formState={formState} setFeature={setFeature} />
                    <AvailabilityCard formState={formState} setField={setField} errors={errors} />
                    <FormActions
                        isSaving={isSaving}
                        savingMode={savingMode}
                        onCancel={cancelCreate}
                        onSaveDraft={() => void submitPackage('draft')}
                    />
                </div>
                <aside className="apc-area-side">
                    <PackageSummaryCard formState={formState} />
                    <FeaturesSnapshotCard formState={formState} />
                    <RevenueEstimatorCard
                        formState={formState}
                        stats={stats}
                        estimatorGyms={estimatorGyms}
                        setEstimatorGyms={setEstimatorGyms}
                    />
                    <PackagePreviewCard formState={formState} />
                    <CompletionChecklistCard formState={formState} />
                </aside>
            </form>
            <ConfirmDiscardDialog
                open={showDiscard}
                loading={isSaving}
                onCancel={() => setShowDiscard(false)}
                onConfirm={confirmDiscard}
            />
        </div>
    );
}

export const mountAdminPackageCreate = (mountNode = document.getElementById('admin-package-create-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<AdminPackageCreatePage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminPackageCreate());
} else {
    mountAdminPackageCreate();
}
