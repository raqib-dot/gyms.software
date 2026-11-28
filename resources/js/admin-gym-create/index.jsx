import React, { useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    ArrowLeft,
    ArrowRight,
    Building2,
    Check,
    ChevronDown,
    Eye,
    EyeOff,
    Info,
    MapPin,
    Package,
    Settings2,
    ShieldCheck,
    Sparkles,
    UserRound,
} from 'lucide-react';
import { AdminGymApiError, requestJson } from '../admin-gyms/services/adminGymsApi.js';
import '../../css/admin-gym-create.css';

const readPayload = () => {
    const payloadNode = document.getElementById('admin-gym-create-props');
    if (!payloadNode?.textContent) {
        return {};
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch {
        return {};
    }
};

const asArray = (value) => (Array.isArray(value) ? value : []);
const asString = (value) => (value === null || value === undefined ? '' : String(value));

const STEPS = [
    { id: 'details', label: 'Gym Details' },
    { id: 'location', label: 'Location' },
    { id: 'owner', label: 'Owner Account' },
    { id: 'package', label: 'Package & Features' },
    { id: 'review', label: 'Review & Create' },
];

const FIELD_STEP = {
    name: 'details',
    subdomain: 'details',
    custom_domain: 'details',
    email: 'details',
    phone: 'details',
    address_line_1: 'location',
    address_line_2: 'location',
    city: 'location',
    county: 'location',
    postcode: 'location',
    country: 'location',
    owner_name: 'owner',
    owner_email: 'owner',
    owner_password: 'owner',
    owner_password_confirmation: 'owner',
    transactional_consent: 'owner',
    marketing_consent: 'owner',
    gym_package_id: 'package',
    server_node_id: 'package',
    member_import_enabled: 'package',
};

const DIAL_CODES = [
    { value: '+44', label: 'UK +44' },
    { value: '+1', label: 'US +1' },
    { value: '+353', label: 'IE +353' },
];

const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
const SLUG_PATTERN = /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/;
const DOMAIN_PATTERN = /^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i;

const slugify = (value) => asString(value)
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 63);

const currencySymbol = (currency) => ({ GBP: '£', USD: '$', EUR: '€' }[asString(currency).toUpperCase()] || `${asString(currency).toUpperCase()} `);

const formatPrice = (pkg) => {
    const amount = Number(pkg?.price || 0);
    const rounded = Number.isInteger(amount) ? String(amount) : amount.toFixed(2);
    return `${currencySymbol(pkg?.currency)}${rounded}`;
};

const billingPeriodLabel = (pkg) => (asString(pkg?.billingPeriod) === 'yearly' ? 'Yearly' : 'Monthly');
const billingSuffix = (pkg) => (asString(pkg?.billingPeriod) === 'yearly' ? '/year' : '/month');

const memberLimitLabel = (pkg) => {
    if (!pkg) {
        return '';
    }

    return pkg.maxMembers ? `Up to ${Number(pkg.maxMembers).toLocaleString()} members` : 'Unlimited members';
};

const formatTrialEndDate = (value) => {
    if (!value) {
        return '';
    }

    const date = new Date(`${value}T00:00:00`);
    if (Number.isNaN(date.getTime())) {
        return '';
    }

    return new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }).format(date);
};

const showToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `agc-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.remove(), 5200);
};

const buildInitialForm = (payload) => {
    const packages = asArray(payload.packages);
    const defaultPackage = packages.find((pkg) => asString(pkg.code) === asString(payload.defaultPackageCode));

    return {
        name: '',
        subdomain: '',
        custom_domain: '',
        email: '',
        phone_code: '+44',
        phone: '',
        address_line_1: '',
        address_line_2: '',
        city: '',
        county: '',
        postcode: '',
        country: 'GB',
        owner_name: '',
        owner_email: '',
        owner_password: '',
        owner_password_confirmation: '',
        transactional_consent: true,
        marketing_consent: false,
        gym_package_id: defaultPackage ? String(defaultPackage.id) : '',
        server_node_id: '',
        member_import_enabled: false,
    };
};

function validateStep(stepId, form) {
    const errors = {};
    const add = (field, message) => {
        errors[field] = [...(errors[field] || []), message];
    };

    if (stepId === 'details') {
        if (!form.name.trim()) {
            add('name', 'Gym name is required.');
        }
        const subdomain = form.subdomain.trim().toLowerCase();
        if (subdomain && !SLUG_PATTERN.test(subdomain)) {
            add('subdomain', 'Use only letters, numbers and hyphens.');
        }
        const customDomain = form.custom_domain.trim().toLowerCase();
        if (customDomain && !DOMAIN_PATTERN.test(customDomain)) {
            add('custom_domain', 'Enter a valid domain, e.g. members.yourgym.com.');
        }
        if (form.email.trim() && !EMAIL_PATTERN.test(form.email.trim())) {
            add('email', 'Enter a valid email address.');
        }
    }

    if (stepId === 'owner') {
        if (!form.owner_name.trim()) {
            add('owner_name', 'Owner name is required.');
        }
        if (!form.owner_email.trim() || !EMAIL_PATTERN.test(form.owner_email.trim())) {
            add('owner_email', 'A valid owner email is required.');
        }
        if (form.owner_password.length < 8) {
            add('owner_password', 'Password must be at least 8 characters.');
        }
        if (form.owner_password !== form.owner_password_confirmation) {
            add('owner_password_confirmation', 'Passwords do not match.');
        }
        if (!form.transactional_consent) {
            add('transactional_consent', 'Essential owner emails are required to create the account.');
        }
    }

    return errors;
}

const combinedPhone = (form) => {
    const number = form.phone.trim();
    if (!number) {
        return '';
    }

    return number.startsWith('+') ? number : `${form.phone_code} ${number}`;
};

const toBackendPayload = (form) => ({
    name: form.name.trim(),
    subdomain: form.subdomain.trim().toLowerCase(),
    custom_domain: form.custom_domain.trim().toLowerCase(),
    email: form.email.trim(),
    phone: combinedPhone(form),
    address_line_1: form.address_line_1.trim(),
    address_line_2: form.address_line_2.trim(),
    city: form.city.trim(),
    county: form.county.trim(),
    postcode: form.postcode.trim(),
    country: form.country,
    owner_name: form.owner_name.trim(),
    owner_email: form.owner_email.trim(),
    owner_password: form.owner_password,
    transactional_consent: form.transactional_consent,
    marketing_consent: form.marketing_consent,
    gym_package_id: form.gym_package_id ? Number(form.gym_package_id) : null,
    server_node_id: form.server_node_id ? Number(form.server_node_id) : null,
    member_import_enabled: Boolean(form.member_import_enabled),
});

function FieldError({ errors, name }) {
    const messages = asArray(errors?.[name]);
    if (messages.length === 0) {
        return null;
    }

    return <small className="agc-error">{messages[0]}</small>;
}

function Field({ errors, label, name, required = false, hint, children, className = '', ...props }) {
    return (
        <label className={`agc-field ${className}`}>
            <span className="agc-field-label">
                {label}
                {required ? <b aria-hidden="true"> *</b> : null}
            </span>
            {children ?? <input name={name} {...props} />}
            {hint ? <small className="agc-hint">{hint}</small> : null}
            <FieldError errors={errors} name={name} />
        </label>
    );
}

function SelectField({ errors, label, name, options, required = false, hint, className = '', ...props }) {
    return (
        <Field errors={errors} label={label} name={name} required={required} hint={hint} className={className}>
            <select name={name} {...props}>
                {asArray(options).map((option) => (
                    <option value={option.value} key={option.value}>{option.label}</option>
                ))}
            </select>
        </Field>
    );
}

function ToggleRow({ checked, label, description, onChange }) {
    return (
        <label className="agc-toggle-row">
            <span>
                <strong>{label}</strong>
                {description ? <small>{description}</small> : null}
            </span>
            <input
                type="checkbox"
                checked={checked}
                onChange={(event) => onChange(event.target.checked)}
            />
            <span className="agc-switch" aria-hidden="true" />
        </label>
    );
}

function CardHeader({ icon: Icon, title, description }) {
    return (
        <header className="agc-card-head">
            <span className="agc-icon-tile"><Icon size={18} aria-hidden="true" /></span>
            <div>
                <h2>{title}</h2>
                {description ? <p>{description}</p> : null}
            </div>
        </header>
    );
}

function Stepper({ activeStep, maxVisitedIndex, stepsWithErrors, onSelect }) {
    const activeIndex = STEPS.findIndex((step) => step.id === activeStep);

    return (
        <nav className="agc-stepper" aria-label="Add gym steps">
            {STEPS.map((step, index) => {
                const isActive = step.id === activeStep;
                const isDone = index < activeIndex || (index !== activeIndex && index <= maxVisitedIndex && !stepsWithErrors.has(step.id) && index < STEPS.length - 1);
                const reachable = index <= maxVisitedIndex;
                let className = 'agc-step';
                if (isActive) {
                    className += ' is-active';
                } else if (isDone) {
                    className += ' is-done';
                }
                if (stepsWithErrors.has(step.id) && !isActive) {
                    className += ' has-error';
                }

                return (
                    <React.Fragment key={step.id}>
                        {index > 0 ? <span className="agc-step-line" aria-hidden="true" /> : null}
                        <button
                            type="button"
                            className={className}
                            disabled={!reachable}
                            onClick={() => reachable && onSelect(step.id)}
                            aria-current={isActive ? 'step' : undefined}
                        >
                            <span className="agc-step-dot">
                                {isDone ? <Check size={13} aria-hidden="true" /> : index + 1}
                            </span>
                            <span className="agc-step-label">{step.label}</span>
                        </button>
                    </React.Fragment>
                );
            })}
        </nav>
    );
}

function SummaryRow({ label, value }) {
    return (
        <div className="agc-summary-row">
            <span>{label}</span>
            <strong className={value ? '' : 'is-empty'}>{value || '—'}</strong>
        </div>
    );
}

function SummarySection({ title, rows }) {
    return (
        <section className="agc-summary-section">
            <h3>{title}</h3>
            {rows.map(([label, value]) => (
                <SummaryRow label={label} value={value} key={label} />
            ))}
        </section>
    );
}

const buildSummarySections = (form, payload, selectedPackage) => {
    const countryLabel = asArray(payload.countries).find((option) => option.value === form.country)?.label || form.country;
    const subdomain = form.subdomain.trim().toLowerCase() || slugify(form.name);
    const trialEnd = formatTrialEndDate(payload.trialEndsAt);

    return [
        {
            title: 'Gym Details',
            rows: [
                ['Name', form.name.trim()],
                ['Subdomain', subdomain ? `${subdomain}.${payload.subdomainBaseDomain}` : ''],
                ['Custom Domain', form.custom_domain.trim()],
                ['Email', form.email.trim()],
                ['Phone', combinedPhone(form)],
            ],
        },
        {
            title: 'Location',
            rows: [
                ['Address', [form.address_line_1.trim(), form.address_line_2.trim()].filter(Boolean).join(', ')],
                ['City', form.city.trim()],
                ['Postcode', form.postcode.trim()],
                ['Country', countryLabel],
            ],
        },
        {
            title: 'Owner',
            rows: [
                ['Name', form.owner_name.trim()],
                ['Email', form.owner_email.trim()],
            ],
        },
        {
            title: 'Package',
            rows: [
                ['Package', selectedPackage ? selectedPackage.name : (payload.hasDefaultPackage ? 'Default trial package' : 'None')],
                ['Billing', selectedPackage ? `${formatPrice(selectedPackage)} ${billingSuffix(selectedPackage)}` : ''],
                ['Trial ends', trialEnd],
            ],
        },
        {
            title: 'Features',
            rows: [
                ['Member Import / Export', form.member_import_enabled ? 'Enabled' : 'Off'],
                ['Classes', selectedPackage ? (selectedPackage.includesClasses ? 'In package' : 'Not in package') : ''],
                ['Shop / POS', selectedPackage ? (selectedPackage.includesPos ? 'In package' : 'Not in package') : ''],
                ['Member Limit', selectedPackage ? (selectedPackage.maxMembers ? Number(selectedPackage.maxMembers).toLocaleString() : 'Unlimited') : ''],
            ],
        },
    ];
};

function DetailsStep({ form, errors, payload, update }) {
    return (
        <section className="agc-card">
            <CardHeader icon={Building2} title="Gym Details" description="Basic information and configuration for the gym." />
            <div className="agc-grid">
                <Field
                    errors={errors}
                    label="Gym Name"
                    name="name"
                    required
                    placeholder="e.g. Peak Performance Gym"
                    value={form.name}
                    onChange={(event) => update('name', event.target.value)}
                />
                <Field
                    errors={errors}
                    label={(
                        <>
                            Gym Subdomain
                            <span className="agc-info" title="Leave blank to auto-generate from the gym name.">
                                <Info size={13} aria-hidden="true" />
                            </span>
                        </>
                    )}
                    name="subdomain"
                    hint="Leave blank to auto-generate from the gym name."
                >
                    <span className="agc-input-suffix-group">
                        <input
                            name="subdomain"
                            placeholder={slugify(form.name) || 'auto-generated'}
                            value={form.subdomain}
                            onChange={(event) => update('subdomain', event.target.value)}
                        />
                        <span className="agc-input-suffix">.{payload.subdomainBaseDomain}</span>
                    </span>
                </Field>
                <Field
                    errors={errors}
                    label={(
                        <>
                            Custom Domain <span className="agc-label-soft">(BYOD)</span>
                        </>
                    )}
                    name="custom_domain"
                    className="agc-span-2"
                    placeholder="members.yourgym.com"
                    hint="Optional. If set, this domain is provisioned for tenant login and DNS setup details are shown on the gym page."
                    value={form.custom_domain}
                    onChange={(event) => update('custom_domain', event.target.value)}
                />
                <Field
                    errors={errors}
                    label="Gym Email"
                    name="email"
                    type="email"
                    placeholder="hello@yourgym.com"
                    value={form.email}
                    onChange={(event) => update('email', event.target.value)}
                />
                <Field errors={errors} label="Phone Number" name="phone">
                    <span className="agc-phone-group">
                        <select
                            aria-label="Dial code"
                            value={form.phone_code}
                            onChange={(event) => update('phone_code', event.target.value)}
                        >
                            {DIAL_CODES.map((code) => (
                                <option value={code.value} key={code.value}>{code.label}</option>
                            ))}
                        </select>
                        <input
                            name="phone"
                            type="tel"
                            placeholder="7700 900000"
                            value={form.phone}
                            onChange={(event) => update('phone', event.target.value)}
                        />
                    </span>
                </Field>
            </div>
        </section>
    );
}

function LocationStep({ form, errors, payload, update }) {
    return (
        <section className="agc-card">
            <CardHeader icon={MapPin} title="Location" description="Physical address and contact details." />
            <div className="agc-grid">
                <Field
                    errors={errors}
                    label="Address Line 1"
                    name="address_line_1"
                    placeholder="123 Fitness Street"
                    value={form.address_line_1}
                    onChange={(event) => update('address_line_1', event.target.value)}
                />
                <Field
                    errors={errors}
                    label="Address Line 2"
                    name="address_line_2"
                    placeholder="Unit, floor, building (optional)"
                    value={form.address_line_2}
                    onChange={(event) => update('address_line_2', event.target.value)}
                />
                <Field
                    errors={errors}
                    label="City"
                    name="city"
                    placeholder="London"
                    value={form.city}
                    onChange={(event) => update('city', event.target.value)}
                />
                <Field
                    errors={errors}
                    label="County / State"
                    name="county"
                    placeholder="Greater London"
                    value={form.county}
                    onChange={(event) => update('county', event.target.value)}
                />
                <Field
                    errors={errors}
                    label="Postcode / ZIP"
                    name="postcode"
                    placeholder="SW1A 1AA"
                    value={form.postcode}
                    onChange={(event) => update('postcode', event.target.value)}
                />
                <SelectField
                    errors={errors}
                    label="Country"
                    name="country"
                    options={asArray(payload.countries)}
                    value={form.country}
                    onChange={(event) => update('country', event.target.value)}
                />
            </div>
        </section>
    );
}

function PasswordField({ errors, label, name, value, onChange, hint }) {
    const [visible, setVisible] = useState(false);

    return (
        <Field errors={errors} label={label} name={name} required hint={hint}>
            <span className="agc-input-suffix-group">
                <input
                    name={name}
                    type={visible ? 'text' : 'password'}
                    autoComplete="new-password"
                    value={value}
                    onChange={onChange}
                />
                <button
                    type="button"
                    className="agc-input-icon-button"
                    onClick={() => setVisible((current) => !current)}
                    aria-label={visible ? 'Hide password' : 'Show password'}
                >
                    {visible ? <EyeOff size={15} aria-hidden="true" /> : <Eye size={15} aria-hidden="true" />}
                </button>
            </span>
        </Field>
    );
}

function OwnerStep({ form, errors, update }) {
    return (
        <section className="agc-card">
            <CardHeader icon={UserRound} title="Owner Account" description="Create the gym owner's login credentials." />
            <div className="agc-grid">
                <Field
                    errors={errors}
                    label="Owner Name"
                    name="owner_name"
                    required
                    placeholder="Jane Smith"
                    value={form.owner_name}
                    onChange={(event) => update('owner_name', event.target.value)}
                />
                <Field
                    errors={errors}
                    label="Owner Email"
                    name="owner_email"
                    type="email"
                    required
                    placeholder="jane@yourgym.com"
                    value={form.owner_email}
                    onChange={(event) => update('owner_email', event.target.value)}
                />
                <PasswordField
                    errors={errors}
                    label="Password"
                    name="owner_password"
                    hint="Minimum 8 characters."
                    value={form.owner_password}
                    onChange={(event) => update('owner_password', event.target.value)}
                />
                <PasswordField
                    errors={errors}
                    label="Confirm Password"
                    name="owner_password_confirmation"
                    hint="Re-enter the password."
                    value={form.owner_password_confirmation}
                    onChange={(event) => update('owner_password_confirmation', event.target.value)}
                />
                <div className="agc-consent-box agc-span-2">
                    <h3>Email Preferences</h3>
                    <p>Select the types of emails the owner will receive.</p>
                    <div className="agc-consent-grid">
                        <label className="agc-check-row">
                            <input
                                type="checkbox"
                                checked={form.transactional_consent}
                                onChange={(event) => update('transactional_consent', event.target.checked)}
                            />
                            <span>
                                <strong>Essential owner emails *</strong>
                                <small>Required for account activation, billing, security, platform notices, and support emails.</small>
                                <FieldError errors={errors} name="transactional_consent" />
                            </span>
                        </label>
                        <label className="agc-check-row">
                            <input
                                type="checkbox"
                                checked={form.marketing_consent}
                                onChange={(event) => update('marketing_consent', event.target.checked)}
                            />
                            <span>
                                <strong>Marketing email consent</strong>
                                <small>Optional product updates, offers, and platform announcements.</small>
                            </span>
                        </label>
                    </div>
                </div>
            </div>
        </section>
    );
}

function PackageStep({ form, errors, payload, update, selectedPackage }) {
    const [advancedOpen, setAdvancedOpen] = useState(false);
    const packages = asArray(payload.packages);
    const serverNodes = asArray(payload.serverNodes);
    const trialEnd = formatTrialEndDate(payload.trialEndsAt);

    return (
        <>
            <section className="agc-card">
                <CardHeader icon={Package} title="Package Selection" description="Choose a subscription package and billing configuration." />
                <div className="agc-package-layout">
                    <div>
                        <span className="agc-field-label">Select Package</span>
                        {packages.length === 0 ? (
                            <p className="agc-empty-note">No active packages found. The gym will be created without a package assigned.</p>
                        ) : (
                            <div className="agc-package-grid" role="radiogroup" aria-label="Select package">
                                {packages.map((pkg) => {
                                    const selected = String(pkg.id) === form.gym_package_id;
                                    return (
                                        <button
                                            type="button"
                                            role="radio"
                                            aria-checked={selected}
                                            key={pkg.id}
                                            className={selected ? 'agc-package-card is-selected' : 'agc-package-card'}
                                            onClick={() => update('gym_package_id', selected ? '' : String(pkg.id))}
                                        >
                                            {selected ? <span className="agc-package-check"><Check size={12} aria-hidden="true" /></span> : null}
                                            <strong>{pkg.name}</strong>
                                            {pkg.description ? <small>{pkg.description}</small> : null}
                                            {!pkg.isPublic ? <span className="agc-package-badge">Not public</span> : null}
                                            <span className="agc-package-price">
                                                {formatPrice(pkg)}
                                                <em>{billingSuffix(pkg)}</em>
                                            </span>
                                            <small>{memberLimitLabel(pkg)}</small>
                                        </button>
                                    );
                                })}
                            </div>
                        )}
                        <FieldError errors={errors} name="gym_package_id" />
                        <a className="agc-panel-link" href={payload.routes?.packages || '#'}>
                            View full package comparison <ArrowRight size={13} aria-hidden="true" />
                        </a>
                    </div>
                    <aside className="agc-billing-panel">
                        <h3>Billing</h3>
                        <SummaryRow label="Billing cycle" value={selectedPackage ? billingPeriodLabel(selectedPackage) : ''} />
                        <SummaryRow label="Price" value={selectedPackage ? `${formatPrice(selectedPackage)} ${billingSuffix(selectedPackage)}` : ''} />
                        <SummaryRow label="Trial ends" value={trialEnd} />
                        <p>
                            New gyms start on a one-month trial.
                            {!form.gym_package_id && payload.hasDefaultPackage ? ' Leave the package unselected to assign the default trial package.' : ''}
                            {!form.gym_package_id && !payload.hasDefaultPackage ? ' No package selected — the gym will be created without one.' : ''}
                        </p>
                    </aside>
                </div>
                <div className="agc-note-strip">
                    <Sparkles size={14} aria-hidden="true" />
                    <span>You can change the package or billing settings later from the gym settings.</span>
                </div>
            </section>

            <section className="agc-card">
                <CardHeader icon={Settings2} title="Features & Capabilities" description="Enable features and configure capabilities for this gym." />
                <div className="agc-toggle-list">
                    <ToggleRow
                        checked={form.member_import_enabled}
                        label="Enable member import / export"
                        description="Shows Import and Export buttons on the gym's Members page and allows access to CSV import/export routes."
                        onChange={(checked) => update('member_import_enabled', checked)}
                    />
                    {/* Class and PT booking switches were removed: nothing obeyed them. */}
                    <div className="agc-static-row">
                        <span>
                            <strong>Classes</strong>
                            <small>Set by the selected package and its add-ons.</small>
                        </span>
                        <strong>{selectedPackage ? (selectedPackage.includesClasses ? 'Included' : 'Not included') : '-'}</strong>
                    </div>
                    <div className="agc-static-row">
                        <span>
                            <strong>Default Member Limit</strong>
                            <small>Set by the selected package.</small>
                        </span>
                        <strong>{selectedPackage ? (selectedPackage.maxMembers ? Number(selectedPackage.maxMembers).toLocaleString() : 'Unlimited') : '—'}</strong>
                    </div>
                    <div className="agc-static-row">
                        <span>
                            <strong>Shop / POS</strong>
                            <small>Set by the selected package and its add-ons.</small>
                        </span>
                        <strong>{selectedPackage ? (selectedPackage.includesPos ? 'Included' : 'Not included') : '—'}</strong>
                    </div>
                </div>

                {payload.isAdminNode && serverNodes.length > 0 ? (
                    <div className="agc-advanced">
                        <button
                            type="button"
                            className={advancedOpen ? 'agc-advanced-toggle is-open' : 'agc-advanced-toggle'}
                            onClick={() => setAdvancedOpen((current) => !current)}
                            aria-expanded={advancedOpen}
                        >
                            <span>Advanced Settings (optional)</span>
                            <ChevronDown size={15} aria-hidden="true" />
                        </button>
                        {advancedOpen ? (
                            <div className="agc-advanced-body">
                                <SelectField
                                    errors={errors}
                                    label="Server Node"
                                    name="server_node_id"
                                    hint="Leave as Auto to assign from default nodes. Choose a specific node to override."
                                    options={[
                                        { value: '', label: 'Auto (default node pool)' },
                                        ...serverNodes.map((node) => ({
                                            value: String(node.id),
                                            label: `${node.name} (${node.region || 'Region not set'}) — ${node.currentTenantCount}/${node.maxTenants ?? '∞'} tenants`,
                                        })),
                                    ]}
                                    value={form.server_node_id}
                                    onChange={(event) => update('server_node_id', event.target.value)}
                                />
                            </div>
                        ) : null}
                    </div>
                ) : null}
            </section>
        </>
    );
}

function ReviewStep({ summarySections, onJump }) {
    const sectionStep = {
        'Gym Details': 'details',
        Location: 'location',
        Owner: 'owner',
        Package: 'package',
        Features: 'package',
    };

    return (
        <section className="agc-card">
            <CardHeader icon={ShieldCheck} title="Review & Create" description="Check the details below, then create the gym." />
            <div className="agc-review-grid">
                {summarySections.map((section) => (
                    <section className="agc-review-section" key={section.title}>
                        <header>
                            <h3>{section.title}</h3>
                            <button type="button" onClick={() => onJump(sectionStep[section.title] || 'details')}>Edit</button>
                        </header>
                        {section.rows.map(([label, value]) => (
                            <SummaryRow label={label} value={value} key={label} />
                        ))}
                    </section>
                ))}
            </div>
        </section>
    );
}

function AdminGymCreateApp({ payload }) {
    const [form, setForm] = useState(() => buildInitialForm(payload));
    const [errors, setErrors] = useState({});
    const [activeStep, setActiveStep] = useState('details');
    const [maxVisitedIndex, setMaxVisitedIndex] = useState(0);
    const [saving, setSaving] = useState(false);

    const selectedPackage = useMemo(
        () => asArray(payload.packages).find((pkg) => String(pkg.id) === form.gym_package_id) || null,
        [payload.packages, form.gym_package_id],
    );
    const summarySections = useMemo(
        () => buildSummarySections(form, payload, selectedPackage),
        [form, payload, selectedPackage],
    );

    const activeIndex = STEPS.findIndex((step) => step.id === activeStep);

    const stepsWithErrors = useMemo(() => {
        const stepIds = new Set();
        Object.keys(errors).forEach((field) => {
            if (asArray(errors[field]).length > 0 && FIELD_STEP[field]) {
                stepIds.add(FIELD_STEP[field]);
            }
        });
        return stepIds;
    }, [errors]);

    const update = (field, value) => {
        setForm((current) => ({ ...current, [field]: value }));
        setErrors((current) => {
            if (!current[field]) {
                return current;
            }
            const next = { ...current };
            delete next[field];
            return next;
        });
    };

    const goTo = (stepId) => {
        const index = STEPS.findIndex((step) => step.id === stepId);
        setActiveStep(stepId);
        setMaxVisitedIndex((current) => Math.max(current, index));
        window.scrollTo({ top: 0, behavior: 'smooth' });
    };

    const goNext = () => {
        const stepErrors = validateStep(activeStep, form);
        if (Object.keys(stepErrors).length > 0) {
            setErrors((current) => ({ ...current, ...stepErrors }));
            return;
        }

        const nextStep = STEPS[activeIndex + 1];
        if (nextStep) {
            goTo(nextStep.id);
        }
    };

    const jumpToFirstErrorStep = (errorBag) => {
        const firstStep = STEPS.find((step) => Object.keys(errorBag).some((field) => FIELD_STEP[field] === step.id));
        if (firstStep) {
            goTo(firstStep.id);
        }
    };

    const submit = async () => {
        const clientErrors = STEPS.reduce((bag, step) => ({ ...bag, ...validateStep(step.id, form) }), {});
        if (Object.keys(clientErrors).length > 0) {
            setErrors(clientErrors);
            jumpToFirstErrorStep(clientErrors);
            showToast('Fix the highlighted fields before creating the gym.', 'error');
            return;
        }

        setSaving(true);
        try {
            const response = await requestJson(payload.routes?.store, {
                method: 'POST',
                data: toBackendPayload(form),
            });

            if (response?.warning) {
                showToast(response.warning, 'warning');
            }

            window.location.assign(response?.redirectUrl || payload.routes?.index || '/admin/gyms');
        } catch (error) {
            setSaving(false);
            if (error instanceof AdminGymApiError && error.status === 422) {
                setErrors(error.errors || {});
                jumpToFirstErrorStep(error.errors || {});
                showToast(error.message || 'Validation failed.', 'error');
                return;
            }

            showToast(error?.message || 'Creating the gym failed.', 'error');
        }
    };

    const nextStep = STEPS[activeIndex + 1];
    const isReview = activeStep === 'review';

    return (
        <div className="admin-gym-create-react">
            <header className="agc-page-head">
                <div>
                    <h1>Add New Gym</h1>
                    <p>Create a new gym and its owner account. All fields marked <b>*</b> are required.</p>
                </div>
                <a className="agc-button" href={payload.routes?.index || '/admin/gyms'}>
                    <ArrowLeft size={15} aria-hidden="true" />
                    <span>Back to Gyms</span>
                </a>
            </header>

            <div className="agc-layout">
                <div className="agc-main">
                    <Stepper
                        activeStep={activeStep}
                        maxVisitedIndex={maxVisitedIndex}
                        stepsWithErrors={stepsWithErrors}
                        onSelect={goTo}
                    />

                    {activeStep === 'details' ? <DetailsStep form={form} errors={errors} payload={payload} update={update} /> : null}
                    {activeStep === 'location' ? <LocationStep form={form} errors={errors} payload={payload} update={update} /> : null}
                    {activeStep === 'owner' ? <OwnerStep form={form} errors={errors} update={update} /> : null}
                    {activeStep === 'package' ? (
                        <PackageStep
                            form={form}
                            errors={errors}
                            payload={payload}
                            update={update}
                            selectedPackage={selectedPackage}
                        />
                    ) : null}
                    {isReview ? <ReviewStep summarySections={summarySections} onJump={goTo} /> : null}

                    <footer className="agc-footer">
                        <a className="agc-button" href={payload.routes?.index || '/admin/gyms'}>Cancel</a>
                        <div className="agc-footer-right">
                            {activeIndex > 0 ? (
                                <button type="button" className="agc-button" onClick={() => goTo(STEPS[activeIndex - 1].id)}>
                                    <ArrowLeft size={15} aria-hidden="true" />
                                    <span>Back</span>
                                </button>
                            ) : null}
                            {isReview ? (
                                <button type="button" className="agc-button agc-button-primary" disabled={saving} onClick={submit}>
                                    {saving ? 'Creating gym…' : 'Create Gym'}
                                </button>
                            ) : (
                                <button type="button" className="agc-button agc-button-primary" onClick={goNext}>
                                    <span>Next: {nextStep?.label}</span>
                                    <ArrowRight size={15} aria-hidden="true" />
                                </button>
                            )}
                        </div>
                    </footer>
                </div>

                <aside className="agc-sidebar">
                    <div className="agc-summary-card">
                        <h2>Gym Summary</h2>
                        <p>Review your selections.</p>
                        {summarySections.map((section) => (
                            <SummarySection title={section.title} rows={section.rows} key={section.title} />
                        ))}
                    </div>
                    <div className="agc-owner-note">
                        <ShieldCheck size={15} aria-hidden="true" />
                        <span>The owner signs in with the email and password you set here once the gym is created.</span>
                    </div>
                </aside>
            </div>
        </div>
    );
}

export function mountAdminGymCreate(mountNode) {
    const payload = readPayload();
    createRoot(mountNode).render(<AdminGymCreateApp payload={payload} />);
}
