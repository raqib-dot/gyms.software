import React, { useEffect, useMemo, useState } from 'react';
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
    Package,
    QrCode,
    Send,
    Trash2,
    Users,
    X,
} from 'lucide-react';
import { requestJson } from '../admin-gyms/services/adminGymsApi.js';
import '../../css/admin-package-edit.css';

const NON_POS_KIOSK_KEYS = [
    'kiosk_signin_register_enabled',
    'kiosk_signout_enabled',
    'kiosk_register_enabled',
];

// The platform prices in USD and lets Stripe adaptive pricing localise it at
// checkout. A package already saved in another currency still shows its own —
// currencyOptions below prepends it — but new ones are USD.
const CURRENCY_OPTIONS = ['USD'];

const FEATURE_CARDS = [
    {
        key: 'classes_enabled',
        label: 'Classes & scheduling',
        description: 'Gates both Classes and Trainers limits.',
        icon: CalendarDays,
        tone: 'blue',
    },
    {
        key: 'reports_enabled',
        label: 'Reports',
        description: 'Keep reports dashboards enabled for this package.',
        icon: BarChart3,
        tone: 'blue',
    },
    {
        key: 'reach_enabled',
        label: 'Reach',
        description: 'Enable Reach campaigns, templates, automations, and MailCast editing for gyms on this package.',
        icon: Send,
        tone: 'purple',
    },
    {
        key: 'website_enabled',
        label: 'Custom website',
        description: 'Enable the branded public website module for this package.',
        icon: Globe2,
        tone: 'orange',
    },
];

const TERMINAL_ROWS = [
    {
        featureKey: 'kiosk_signin_register_enabled',
        label: 'Sign-in / Register Terminal',
        description: 'Primary authentication terminal with member registration entry point.',
        icon: LogIn,
        usesSharedLimit: true,
    },
    {
        featureKey: 'kiosk_signout_enabled',
        label: 'Sign-out Terminal',
        description: 'Member check-out terminal.',
        icon: LogOut,
        usesSharedLimit: true,
    },
    {
        featureKey: 'kiosk_register_enabled',
        label: 'Registration Terminal',
        description: 'Dedicated self-service member registration terminal.',
        icon: ClipboardList,
        usesSharedLimit: true,
    },
    {
        featureKey: 'kiosk_pos_enabled',
        label: 'POS Terminal',
        description: 'Staff cashier terminal.',
        icon: CreditCard,
        usesSharedLimit: false,
    },
];

const asString = (value) => (value === null || value === undefined ? '' : String(value));
const fieldErrors = (errors, name) => (Array.isArray(errors?.[name]) ? errors[name] : []);

const readPayload = () => {
    const payloadNode = document.getElementById('admin-package-edit-props');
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
        currency: asString(form.currency || 'GBP'),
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

const sortForCompare = (value) => {
    if (Array.isArray(value)) {
        return value.map(sortForCompare);
    }

    if (value && typeof value === 'object') {
        return Object.keys(value).sort().reduce((sorted, key) => ({
            ...sorted,
            [key]: sortForCompare(value[key]),
        }), {});
    }

    return value;
};

const serialiseForCompare = (value) => JSON.stringify(sortForCompare(value));

const showToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `ape-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.remove(), 4200);
};

function formatMoney(amount, currency) {
    const value = Number(amount);

    try {
        return new Intl.NumberFormat('en-GB', {
            style: 'currency',
            currency: currency || 'GBP',
        }).format(Number.isFinite(value) ? value : 0);
    } catch {
        return `${currency || 'GBP'} ${Number.isFinite(value) ? value.toFixed(2) : '0.00'}`;
    }
}

function formatLimit(value) {
    const parsed = intOrNull(value);
    if (parsed === null || parsed <= 0) {
        return 'Unlimited';
    }

    return new Intl.NumberFormat('en-GB').format(parsed);
}

function IconTile({ icon: Icon, tone = 'blue' }) {
    return (
        <span className={`ape-icon-tile tone-${tone}`}>
            <Icon size={17} aria-hidden="true" />
        </span>
    );
}

function SectionCard({ title, description, icon, tone, action, children, className = '' }) {
    return (
        <section className={`ape-panel ${className}`}>
            <header className="ape-panel-head">
                <div className="ape-panel-title">
                    {icon ? <IconTile icon={icon} tone={tone} /> : null}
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

    return <small className="ape-error" role="alert">{messages[0]}</small>;
}

function FormField({ errors, label, name, required = false, helper, children, className = '' }) {
    const hasError = fieldErrors(errors, name).length > 0;

    return (
        <label className={`ape-field ${hasError ? 'has-error' : ''} ${className}`}>
            <span className="ape-field-label">
                {label}
                {required ? <b aria-hidden="true"> *</b> : null}
            </span>
            {children}
            <FieldError errors={errors} name={name} />
            {helper ? <small className="ape-helper">{helper}</small> : null}
        </label>
    );
}

function Switch({ checked, disabled = false, label, onChange }) {
    return (
        <span className="ape-switch-wrap">
            <input
                type="checkbox"
                className="ape-switch-input"
                role="switch"
                checked={checked}
                disabled={disabled}
                aria-label={label}
                onChange={(event) => onChange?.(event.target.checked)}
            />
            <span className="ape-switch" aria-hidden="true" />
        </span>
    );
}

function Badge({ tone = 'neutral', icon: Icon, children }) {
    return (
        <span className={`ape-badge is-${tone}`}>
            {Icon ? <Icon size={12} aria-hidden="true" /> : null}
            {children}
        </span>
    );
}

function InfoHint({ text }) {
    return (
        <span className="ape-info-hint" tabIndex={0} aria-label={text} title={text}>
            <Info size={14} aria-hidden="true" />
        </span>
    );
}

function PageHeader({ meta, routes }) {
    return (
        <header className="ape-page-head">
            <div>
                <nav className="ape-breadcrumb" aria-label="Breadcrumb">
                    <span>Billing</span>
                    <ChevronRight size={13} aria-hidden="true" />
                    <a href={routes?.index || '/admin/packages'}>Gym Packages</a>
                    <ChevronRight size={13} aria-hidden="true" />
                    <span aria-current="page" className="is-current">Edit Package</span>
                </nav>
                <h1>{meta?.title || 'Edit Package'}</h1>
                <p>{meta?.subtitle || 'Update package details, features and limits.'}</p>
            </div>
            <a className="ape-button" href={routes?.index || '/admin/packages'}>
                <ArrowLeft size={15} aria-hidden="true" />
                <span>Back to Packages</span>
            </a>
        </header>
    );
}

function PackageInformationCard({ formState, setField, errors }) {
    const currencyOptions = CURRENCY_OPTIONS.includes(formState.currency)
        ? CURRENCY_OPTIONS
        : [formState.currency, ...CURRENCY_OPTIONS];

    return (
        <SectionCard
            title="Package Information"
            description="Basic details about this subscription package."
            icon={Package}
        >
            <div className="ape-form-grid is-two">
                <FormField errors={errors} label="Code" name="code" required helper="Stable identifier used in URLs/checkout.">
                    <input
                        name="code"
                        value={formState.code}
                        onChange={(event) => setField('code', event.target.value)}
                        placeholder="starter"
                        required
                        aria-invalid={fieldErrors(errors, 'code').length > 0 || undefined}
                    />
                </FormField>
                <FormField errors={errors} label="Name" name="name" required>
                    <input
                        name="name"
                        value={formState.name}
                        onChange={(event) => setField('name', event.target.value)}
                        placeholder="Starter"
                        required
                        aria-invalid={fieldErrors(errors, 'name').length > 0 || undefined}
                    />
                </FormField>
            </div>

            <FormField errors={errors} label="Description" name="description" className="ape-field-block">
                <textarea
                    name="description"
                    rows="3"
                    value={formState.description}
                    onChange={(event) => setField('description', event.target.value)}
                />
            </FormField>

            <div className="ape-form-grid is-four">
                <FormField errors={errors} label="Order" name="display_order">
                    <input
                        type="number"
                        name="display_order"
                        min="0"
                        max="1000"
                        value={formState.display_order}
                        onChange={(event) => setField('display_order', event.target.value)}
                    />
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
                <FormField errors={errors} label="Price" name="price" required>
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
                </FormField>
                <FormField errors={errors} label="Billing Period" name="billing_period" required>
                    <select
                        name="billing_period"
                        value={formState.billing_period}
                        onChange={(event) => setField('billing_period', event.target.value)}
                    >
                        <option value="monthly">Monthly</option>
                        <option value="yearly">Yearly</option>
                    </select>
                </FormField>
            </div>

            <FormField
                errors={errors}
                label="Stripe Price ID"
                name="stripe_price_id"
                className="ape-field-block"
                helper="Stripe Price ID from your Stripe Dashboard. Required for online subscriptions."
            >
                <input
                    name="stripe_price_id"
                    value={formState.stripe_price_id}
                    onChange={(event) => setField('stripe_price_id', event.target.value)}
                    placeholder="price_1234567890"
                />
            </FormField>

            {formState.billing_period !== 'yearly' ? (
                <div className="ape-form-grid is-two">
                    <FormField
                        errors={errors}
                        label={`Annual price (${formState.currency || 'base'})`}
                        name="annual_price"
                        helper="Charged once per year. Leave blank to sell this package monthly only."
                    >
                        <input
                            type="number"
                            name="annual_price"
                            step="0.01"
                            min="0"
                            value={formState.annual_price}
                            onChange={(event) => setField('annual_price', event.target.value)}
                            aria-invalid={fieldErrors(errors, 'annual_price').length > 0 || undefined}
                        />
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

            <div className="ape-visibility-grid">
                <div className={`ape-toggle-panel ${formState.is_active ? 'is-on' : ''}`}>
                    <div>
                        <strong>Active</strong>
                        <small>Visible and selectable for new subscriptions.</small>
                    </div>
                    <Switch
                        checked={formState.is_active}
                        label="Active (visible/selectable)"
                        onChange={(checked) => setField('is_active', checked)}
                    />
                </div>
                <div className={`ape-toggle-panel ${formState.is_public ? 'is-on' : ''}`}>
                    <div>
                        <strong>Public</strong>
                        <small>Shown on the Billing/Plans page.</small>
                    </div>
                    <Switch
                        checked={formState.is_public}
                        label="Public (show on Billing/Plans page)"
                        onChange={(checked) => setField('is_public', checked)}
                    />
                </div>
            </div>
        </SectionCard>
    );
}

function FeaturesAccessCard({ formState, setFeature }) {
    return (
        <SectionCard
            title="Features & Access"
            description="Enable or disable key features included in this package."
            icon={Check}
        >
            <div className="ape-feature-grid">
                {FEATURE_CARDS.map(({ key, label, description, icon: Icon, tone }) => {
                    const enabled = Boolean(formState.features[key]);

                    return (
                        <div className={`ape-feature-card ${enabled ? 'is-on' : ''}`} key={key}>
                            <IconTile icon={Icon} tone={tone} />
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
        </SectionCard>
    );
}

function AccessMethodCard({ icon: Icon, label, description, included, disabled = false, disabledReason, onToggle }) {
    const control = (
        <input
            type="checkbox"
            className="ape-access-input"
            checked={included}
            disabled={disabled}
            aria-label={label}
            onChange={(event) => onToggle?.(event.target.checked)}
        />
    );

    return (
        <label
            className={`ape-access-card ${included ? 'is-on' : ''} ${disabled ? 'is-locked' : ''}`}
            title={disabled ? disabledReason : undefined}
        >
            {control}
            <span className={`ape-access-check ${included ? 'is-on' : ''}`} aria-hidden="true">
                <Check size={12} />
            </span>
            <span className="ape-access-icon" aria-hidden="true">
                <Icon size={19} />
            </span>
            <strong>{label}</strong>
            <small>{description}</small>
        </label>
    );
}

function AccessMethodsCard({ formState, setFeature }) {
    const pinIncluded = anyNonPosKioskEnabled(formState.features);

    return (
        <SectionCard
            title="Included Access Methods"
            description="PIN follows kiosk terminal access. Other access methods are package inclusions."
            icon={KeyRound}
        >
            <div className="ape-access-grid">
                <AccessMethodCard
                    icon={KeyRound}
                    label="PIN"
                    description={pinIncluded
                        ? 'Included automatically with kiosk access.'
                        : 'Included when kiosk access is enabled.'}
                    included={pinIncluded}
                    disabled
                    disabledReason="PIN follows kiosk terminal access and cannot be toggled directly. Enable a kiosk terminal app to include it."
                />
                <AccessMethodCard
                    icon={QrCode}
                    label="QR Code"
                    description="Allow QR code access for this package."
                    included={Boolean(formState.features.kiosk_qr_code)}
                    onToggle={(checked) => setFeature('kiosk_qr_code', checked)}
                />
                <AccessMethodCard
                    icon={Fingerprint}
                    label="Fingerprint"
                    description="Allow fingerprint access for enabled kiosk terminals."
                    included={Boolean(formState.features.fingerprint)}
                    onToggle={(checked) => setFeature('fingerprint', checked)}
                />
                <AccessMethodCard
                    icon={Nfc}
                    label="RFID"
                    description="Allow RFID card access for this package."
                    included={Boolean(formState.features.kiosk_rfid)}
                    onToggle={(checked) => setFeature('kiosk_rfid', checked)}
                />
            </div>
        </SectionCard>
    );
}

function SchedulingCapacityCard({ formState, setFeature, setLimit, clampLimit, errors }) {
    const enabled = Boolean(formState.features.classes_enabled);

    return (
        <SectionCard
            title="Classes & Scheduling Capacity"
            description="This feature controls both Classes and Trainers limits together."
            icon={CalendarDays}
            action={(
                <span className="ape-head-toggle">
                    <Badge tone={enabled ? 'green' : 'neutral'}>{enabled ? 'Enabled' : 'Disabled'}</Badge>
                    <Switch
                        checked={enabled}
                        label="Classes & scheduling"
                        onChange={(checked) => setFeature('classes_enabled', checked)}
                    />
                </span>
            )}
        >
            <div className={`ape-form-grid is-two ${enabled ? '' : 'is-muted'}`}>
                <FormField
                    errors={errors}
                    label="Classes"
                    name="limits.max_classes"
                    helper={enabled ? 'When enabled, this must be 1 or greater.' : 'Enable Classes & scheduling to edit this limit.'}
                >
                    <input
                        type="number"
                        min={enabled ? 1 : 0}
                        value={formState.limits.max_classes}
                        disabled={!enabled}
                        onChange={(event) => setLimit('max_classes', event.target.value)}
                        onBlur={() => clampLimit('max_classes', enabled ? 1 : 0)}
                        aria-invalid={fieldErrors(errors, 'limits.max_classes').length > 0 || undefined}
                    />
                </FormField>
                <FormField
                    errors={errors}
                    label="Trainers"
                    name="limits.max_trainers"
                    helper={enabled ? 'When enabled, this must be 1 or greater.' : 'Enable Classes & scheduling to edit this limit.'}
                >
                    <input
                        type="number"
                        min={enabled ? 1 : 0}
                        value={formState.limits.max_trainers}
                        disabled={!enabled}
                        onChange={(event) => setLimit('max_trainers', event.target.value)}
                        onBlur={() => clampLimit('max_trainers', enabled ? 1 : 0)}
                        aria-invalid={fieldErrors(errors, 'limits.max_trainers').length > 0 || undefined}
                    />
                </FormField>
            </div>
        </SectionCard>
    );
}

function SharedKioskLimitCard({ formState, setLimit, clampLimit, errors }) {
    const kioskEnabled = anyNonPosKioskEnabled(formState.features);

    return (
        <section className="ape-panel ape-shared-limit">
            <div>
                <h2>
                    Shared Kiosk Plan Limit
                    <InfoHint text="Additional kiosk add-ons increase this total. Non-POS terminal apps all draw from this one allowance." />
                </h2>
                <p>
                    One included non-POS kiosk allowance shared by Sign-in/Register, Sign-out,
                    Registration, and Classes terminals.
                </p>
            </div>
            <FormField errors={errors} label="Shared kiosk plan limit" name="limits.kiosk_licenses" className="ape-shared-limit-field">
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
        </section>
    );
}

function TerminalAppsCard({ formState, setFeature, setLimit, clampLimit, errors }) {
    const posEnabled = Boolean(formState.features.kiosk_pos_enabled);

    return (
        <SectionCard
            title="Terminal Apps & Access"
            description="Choose which terminal apps the package can use and how access is counted."
            icon={CreditCard}
        >
            <div className="ape-terminal-list">
                {TERMINAL_ROWS.map(({ featureKey, label, description, icon: Icon, usesSharedLimit }) => {
                    const enabled = Boolean(formState.features[featureKey]);

                    return (
                        <div className="ape-terminal-row" key={featureKey}>
                            <div className="ape-terminal-main">
                                <IconTile icon={Icon} tone={usesSharedLimit ? 'blue' : 'purple'} />
                                <div>
                                    <strong>{label}</strong>
                                    <small>{description}</small>
                                </div>
                                <div className="ape-terminal-side">
                                    {usesSharedLimit ? (
                                        <Badge tone="blue">Uses shared kiosk plan</Badge>
                                    ) : (
                                        <Badge tone="neutral">License count</Badge>
                                    )}
                                    <InfoHint
                                        text={usesSharedLimit
                                            ? 'This terminal app uses the shared kiosk plan limit. No separate license count is needed.'
                                            : 'POS terminals are licensed separately and do not use the shared kiosk plan limit.'}
                                    />
                                    <Switch
                                        checked={enabled}
                                        label={label}
                                        onChange={(checked) => setFeature(featureKey, checked)}
                                    />
                                </div>
                            </div>
                            {!usesSharedLimit ? (
                                <div className={`ape-terminal-license ${posEnabled ? '' : 'is-muted'}`}>
                                    <FormField
                                        errors={errors}
                                        label="License Count"
                                        name="limits.kiosk_pos_licenses"
                                        helper={posEnabled
                                            ? 'When enabled, this must be 1 or greater.'
                                            : 'Enable the POS Terminal to set its license count.'}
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
                                </div>
                            ) : null}
                        </div>
                    );
                })}
            </div>
        </SectionCard>
    );
}

function PlanLimitsCard({ formState, setLimit, errors }) {
    return (
        <SectionCard
            title="Plan Limits"
            description="Leave blank for unlimited. Classes & Trainers are configured above under capacity."
            icon={Users}
        >
            <div className="ape-form-grid is-two">
                <FormField errors={errors} label="Max Members" name="limits.max_members">
                    <input
                        type="number"
                        min="1"
                        value={formState.limits.max_members}
                        onChange={(event) => setLimit('max_members', event.target.value)}
                        aria-invalid={fieldErrors(errors, 'limits.max_members').length > 0 || undefined}
                    />
                </FormField>
                <FormField
                    errors={errors}
                    label="Monthly email send limit"
                    name="limits.monthly_email_limit"
                    helper="Counts every outbound recipient for the gym, including Reach, replies, OTP, and transactional mail."
                >
                    <input
                        type="number"
                        min="1"
                        value={formState.limits.monthly_email_limit}
                        onChange={(event) => setLimit('monthly_email_limit', event.target.value)}
                        aria-invalid={fieldErrors(errors, 'limits.monthly_email_limit').length > 0 || undefined}
                    />
                </FormField>
                <FormField errors={errors} label="Max Gyms Network" name="limits.max_gyms">
                    <input
                        type="number"
                        min="1"
                        value={formState.limits.max_gyms}
                        onChange={(event) => setLimit('max_gyms', event.target.value)}
                        aria-invalid={fieldErrors(errors, 'limits.max_gyms').length > 0 || undefined}
                    />
                </FormField>
            </div>
        </SectionCard>
    );
}

function PackageSummaryCard({ formState, assignedGyms }) {
    const pinIncluded = anyNonPosKioskEnabled(formState.features);
    const accessMethods = [
        { label: 'PIN', icon: KeyRound, included: pinIncluded },
        { label: 'QR Code', icon: QrCode, included: Boolean(formState.features.kiosk_qr_code) },
        { label: 'Fingerprint', icon: Fingerprint, included: Boolean(formState.features.fingerprint) },
        { label: 'RFID', icon: Nfc, included: Boolean(formState.features.kiosk_rfid) },
    ].filter((method) => method.included);

    const summaryRows = [
        { label: 'Order', icon: Hash, value: formState.display_order || '0' },
        { label: 'Billing Period', icon: CalendarDays, value: formState.billing_period === 'yearly' ? 'Yearly' : 'Monthly' },
        { label: 'Currency', icon: Coins, value: formState.currency },
        ...(formState.stripe_price_id.trim() !== ''
            ? [{ label: 'Stripe Price ID', icon: CreditCard, value: formState.stripe_price_id }]
            : []),
    ];

    const limitRows = [
        { label: 'Max Members', icon: Users, value: formatLimit(formState.limits.max_members) },
        { label: 'Monthly Emails', icon: Mail, value: formatLimit(formState.limits.monthly_email_limit) },
        { label: 'Max Gyms Network', icon: Building2, value: formatLimit(formState.limits.max_gyms) },
    ];

    return (
        <section className="ape-panel ape-summary" aria-label="Package summary">
            <h2 className="ape-summary-title">Package Summary</h2>
            <div className="ape-summary-body">
                <div className="ape-summary-hero">
                    {formState.code.trim() !== '' ? (
                        <span className="ape-code-pill">{formState.code}</span>
                    ) : null}
                    <strong>{formState.name.trim() || 'Untitled package'}</strong>
                    {formState.description.trim() !== '' ? <p>{formState.description}</p> : null}
                    <em className="ape-summary-price">{formatMoney(formState.price, formState.currency)}</em>
                    <small>per {formState.billing_period === 'yearly' ? 'year' : 'month'}</small>
                    <div className="ape-summary-badges">
                        <Badge tone={formState.is_active ? 'green' : 'orange'} icon={formState.is_active ? Check : undefined}>
                            {formState.is_active ? 'Active' : 'Draft'}
                        </Badge>
                        <Badge tone={formState.is_public ? 'green' : 'purple'} icon={Eye}>
                            {formState.is_public ? 'Public' : 'Private'}
                        </Badge>
                    </div>
                </div>

                <dl className="ape-summary-rows">
                    {summaryRows.map(({ label, icon: Icon, value }) => (
                        <div className="ape-summary-row" key={label}>
                            <dt>
                                <Icon size={13} aria-hidden="true" />
                                {label}
                            </dt>
                            <dd>{value}</dd>
                        </div>
                    ))}
                </dl>

                <h3>Included Limits</h3>
                <dl className="ape-summary-rows">
                    {limitRows.map(({ label, icon: Icon, value }) => (
                        <div className="ape-summary-row" key={label}>
                            <dt>
                                <Icon size={13} aria-hidden="true" />
                                {label}
                            </dt>
                            <dd>{value}</dd>
                        </div>
                    ))}
                </dl>

                <h3>Access Methods</h3>
                {accessMethods.length > 0 ? (
                    <div className="ape-summary-access">
                        {accessMethods.map(({ label, icon: Icon }) => (
                            <span key={label}>
                                <Icon size={13} aria-hidden="true" />
                                {label}
                            </span>
                        ))}
                    </div>
                ) : (
                    <p className="ape-summary-empty">No access methods included.</p>
                )}
            </div>

            <div className="ape-summary-notice">
                <Info size={15} aria-hidden="true" />
                <p>
                    Saved changes apply to gyms already subscribed to this package.
                    {assignedGyms > 0 ? ` ${assignedGyms} ${assignedGyms === 1 ? 'gym currently uses' : 'gyms currently use'} it.` : ''}
                </p>
            </div>
        </section>
    );
}

function FormActions({ isDirty, isSaving, isDeleting, onDelete, onCancel }) {
    return (
        <section className="ape-actions">
            <button type="button" className="ape-delete-button" onClick={onDelete} disabled={isSaving || isDeleting}>
                <Trash2 size={15} aria-hidden="true" />
                <span>Delete Package</span>
            </button>
            <div className="ape-actions-right">
                <button type="button" className="ape-button" onClick={onCancel} disabled={isSaving || isDeleting}>
                    Cancel
                </button>
                <button type="submit" className="ape-button ape-button-primary" disabled={!isDirty || isSaving || isDeleting}>
                    <Check size={15} aria-hidden="true" />
                    <span>{isSaving ? 'Saving...' : 'Save Changes'}</span>
                </button>
            </div>
        </section>
    );
}

function ConfirmDialog({ type, packageName, packageCode, assignedGyms, loading, onCancel, onConfirm }) {
    useEffect(() => {
        if (!type) {
            return undefined;
        }

        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                onCancel();
            }
        };

        document.addEventListener('keydown', onKeyDown);
        return () => document.removeEventListener('keydown', onKeyDown);
    }, [type, onCancel]);

    if (!type) {
        return null;
    }

    const isDelete = type === 'delete';

    return (
        <div className="ape-dialog-backdrop" role="presentation">
            <section className="ape-dialog" role="dialog" aria-modal="true" aria-labelledby="ape-dialog-title">
                <header>
                    <h2 id="ape-dialog-title">{isDelete ? 'Delete Package' : 'Discard Changes'}</h2>
                    <button type="button" aria-label="Close dialog" onClick={onCancel}>
                        <X size={17} aria-hidden="true" />
                    </button>
                </header>
                {isDelete ? (
                    <p>
                        This permanently deletes the <strong>{packageName}</strong> ({packageCode}) package.
                        A package cannot be deleted while any gym is on it.
                        {assignedGyms > 0
                            ? ` ${assignedGyms} ${assignedGyms === 1 ? 'gym is' : 'gyms are'} on it now.`
                            : ''}
                    </p>
                ) : (
                    <p>You have unsaved changes. Discard them and leave this page?</p>
                )}
                <footer>
                    <button type="button" className="ape-button" onClick={onCancel} disabled={loading}>Cancel</button>
                    <button
                        type="button"
                        className={isDelete ? 'ape-delete-button is-solid' : 'ape-button ape-button-primary'}
                        onClick={onConfirm}
                        disabled={loading}
                    >
                        {loading ? 'Working...' : (isDelete ? 'Delete Package' : 'Discard Changes')}
                    </button>
                </footer>
            </section>
        </div>
    );
}

function AdminPackageEditPage({ payload = {} }) {
    const routes = payload.routes || {};
    const pkg = payload.package || {};
    const [formState, setFormState] = useState(() => buildFormState(payload.form));
    const [initialState, setInitialState] = useState(() => buildFormState(payload.form));
    const [errors, setErrors] = useState({});
    const [isSaving, setIsSaving] = useState(false);
    const [isDeleting, setIsDeleting] = useState(false);
    const [confirmType, setConfirmType] = useState(null);
    const isDirty = useMemo(
        () => serialiseForCompare(formState) !== serialiseForCompare(initialState),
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
            if (!isDirty) {
                return;
            }

            event.preventDefault();
            event.returnValue = '';
        };

        window.addEventListener('beforeunload', onBeforeUnload);
        return () => window.removeEventListener('beforeunload', onBeforeUnload);
    }, [isDirty]);

    const handleSubmit = async (event) => {
        event.preventDefault();
        if (isSaving || isDeleting) {
            return;
        }

        const validationErrors = validatePackageForm(formState);
        if (Object.keys(validationErrors).length > 0) {
            setErrors(validationErrors);
            showToast('Check the highlighted fields and try again.', 'error');
            return;
        }

        setIsSaving(true);
        try {
            const response = await requestJson(routes.update, {
                method: 'PUT',
                data: toBackendPayload(formState),
            });
            const nextState = response?.payload?.form ? buildFormState(response.payload.form) : formState;
            setFormState(nextState);
            setInitialState(nextState);
            setErrors({});
            showToast(response?.message || 'Package updated successfully.');
        } catch (error) {
            setErrors(error?.errors || {});
            showToast(error?.message || 'Package could not be saved.', 'error');
        } finally {
            setIsSaving(false);
        }
    };

    const cancelEdit = () => {
        if (isDirty) {
            setConfirmType('discard');
            return;
        }

        window.location.assign(routes.index || '/admin/packages');
    };

    const confirmDiscard = () => {
        setFormState(initialState);
        setConfirmType(null);
        window.location.assign(routes.index || '/admin/packages');
    };

    const confirmDelete = async () => {
        setIsDeleting(true);
        try {
            const response = await requestJson(routes.destroy, { method: 'DELETE' });
            showToast(response?.message || 'Package deleted successfully.');
            window.location.assign(response?.redirectUrl || routes.index || '/admin/packages');
        } catch (error) {
            showToast(error?.message || 'Package could not be deleted.', 'error');
            setIsDeleting(false);
            setConfirmType(null);
        }
    };

    return (
        <div className="admin-package-edit-react">
            <PageHeader meta={payload.meta} routes={routes} />
            <form className="ape-layout" onSubmit={handleSubmit} noValidate>
                <div className="ape-area-top">
                    <PackageInformationCard formState={formState} setField={setField} errors={errors} />
                </div>
                <div className="ape-area-rest">
                    <FeaturesAccessCard formState={formState} setFeature={setFeature} />
                    <AccessMethodsCard formState={formState} setFeature={setFeature} />
                    <SchedulingCapacityCard
                        formState={formState}
                        setFeature={setFeature}
                        setLimit={setLimit}
                        clampLimit={clampLimit}
                        errors={errors}
                    />
                    <SharedKioskLimitCard formState={formState} setLimit={setLimit} clampLimit={clampLimit} errors={errors} />
                    <TerminalAppsCard
                        formState={formState}
                        setFeature={setFeature}
                        setLimit={setLimit}
                        clampLimit={clampLimit}
                        errors={errors}
                    />
                    <PlanLimitsCard formState={formState} setLimit={setLimit} errors={errors} />
                    <FormActions
                        isDirty={isDirty}
                        isSaving={isSaving}
                        isDeleting={isDeleting}
                        onDelete={() => setConfirmType('delete')}
                        onCancel={cancelEdit}
                    />
                </div>
                <aside className="ape-area-side">
                    <PackageSummaryCard formState={formState} assignedGyms={Number(pkg.assignedGyms || 0)} />
                </aside>
            </form>
            <ConfirmDialog
                type={confirmType}
                packageName={pkg.name || formState.name}
                packageCode={pkg.code || formState.code}
                assignedGyms={Number(pkg.assignedGyms || 0)}
                loading={isDeleting}
                onCancel={() => setConfirmType(null)}
                onConfirm={confirmType === 'delete' ? confirmDelete : confirmDiscard}
            />
        </div>
    );
}

export const mountAdminPackageEdit = (mountNode = document.getElementById('admin-package-edit-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<AdminPackageEditPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminPackageEdit());
} else {
    mountAdminPackageEdit();
}
