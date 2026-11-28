import React, { useEffect, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    ArrowLeft,
    ArrowRight,
    BadgeCheck,
    CalendarDays,
    Check,
    Copy,
    CreditCard,
    ExternalLink,
    Eye,
    EyeOff,
    Fingerprint,
    Globe2,
    Link2,
    LockKeyhole,
    Mail,
    MapPin,
    Phone,
    Settings,
    ShieldCheck,
    Trash2,
    UserRound,
    X,
} from 'lucide-react';
import { deleteGym, updateGym } from '../admin-gyms/services/adminGymsApi.js';
import { describeSaveResult } from './saveResult.js';
import '../../css/admin-gym-edit.css';

const tabs = [
    ['basic', 'Basic Information', UserRound],
    ['domain', 'Domains & Login URL', Globe2],
    ['address', 'Address', MapPin],
    ['linked', 'Linked Gyms', Link2],
    ['settings', 'Settings', Settings],
    ['billing', 'Subscription & Billing', CreditCard],
];

const asArray = (value) => (Array.isArray(value) ? value : []);
const asString = (value) => (value === null || value === undefined ? '' : String(value));

const DNS_TYPE_TONES = {
    CNAME: 'blue',
    MX: 'green',
    TXT: 'amber',
};

const MAILCOW_STATUS_META = {
    provisioned: { label: 'Provisioned', tone: 'green' },
    not_provisioned: { label: 'Not provisioned', tone: 'amber' },
    skipped: { label: 'Not provisioned', tone: 'amber' },
    failed: { label: 'Last run failed', tone: 'red' },
};

const readPayload = () => {
    const payloadNode = document.getElementById('admin-gym-edit-props');
    if (!payloadNode?.textContent) {
        return {};
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch {
        return {};
    }
};

const normalizedHost = (value) => asString(value).trim().replace(/^https?:\/\//i, '').replace(/\/.*$/, '');
const fieldErrors = (errors, name) => asArray(errors?.[name]);

const optionLabel = (options, value, fallback = '') => {
    const match = asArray(options).find((option) => String(option.value) === String(value));
    return match?.label ?? fallback;
};

const packageOptions = (packages, emptyLabel) => [
    { value: '', label: emptyLabel },
    ...asArray(packages).map((pkg) => ({
        value: String(pkg.id),
        label: pkg.code ? `${pkg.name} (${pkg.code})` : pkg.name,
    })),
];

const formatDisplayDate = (value, fallback = 'Not scheduled') => {
    if (!value) {
        return fallback;
    }

    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return String(value);
    }

    return new Intl.DateTimeFormat('en', {
        month: 'short',
        day: '2-digit',
        year: 'numeric',
    }).format(date);
};

const bool = (value) => value === true || value === '1' || value === 1;

const currentLinkedIds = (linkedGyms) => (
    asArray(linkedGyms)
        .filter((gym) => gym.checked || gym.isCurrent)
        .map((gym) => String(gym.id))
);

const buildInitialFormState = (payload) => {
    const gym = payload.gym || {};
    const domain = payload.domain || {};
    const settings = payload.settings || {};
    const billing = payload.billing || {};
    const services = payload.services || {};

    return {
        name: asString(gym.name),
        slug: asString(gym.slug),
        email: asString(gym.email),
        support_email: asString(gym.supportEmail),
        phone: asString(gym.phone),
        website: asString(gym.website),
        description: asString(gym.description),
        is_active: bool(gym.isActive) ? '1' : '0',
        domain_mode: asString(domain.mode || (domain.customDomain ? 'custom_domain' : 'subdomain')),
        subdomain: asString(domain.subdomain),
        custom_domain: asString(domain.customDomain),
        cloudflare_tunnel_active: bool(services.cloudflareTunnelActive),
        biometric_enabled: bool(services.biometricEnabled),
        ip_allowlist_enabled: bool(services.ipAllowlistEnabled),
        sso_saml_enabled: bool(services.ssoSamlEnabled),
        address_line_1: asString(gym.addressLine1),
        address_line_2: asString(gym.addressLine2),
        city: asString(gym.city),
        county: asString(gym.county),
        postcode: asString(gym.postcode),
        country: asString(gym.country || 'GB'),
        tenant_database: asString(gym.tenantDatabase),
        linked_gym_ids: currentLinkedIds(payload.linkedGyms),
        share_dataset: bool(billing.shareDataset),
        timezone: asString(settings.timezone || 'Europe/London'),
        currency: asString(settings.currency || 'GBP'),
        reach_enabled: bool(settings.reachEnabled),
        member_import_enabled: bool(settings.memberImportEnabled),
        gym_package_id: asString(billing.gymPackageId),
        gym_network_package_id: asString(billing.networkPackageId),
        subscription_status: asString(billing.subscriptionStatus || 'active'),
        trial_ends_at: asString(billing.trialEndsAt),
    };
};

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

const toBackendPayload = (formState) => ({
    subdomain: normalizedHost(formState.subdomain).toLowerCase(),
    custom_domain: formState.domain_mode === 'custom_domain' ? normalizedHost(formState.custom_domain).toLowerCase() : '',
    name: formState.name.trim(),
    email: formState.email.trim(),
    support_email: formState.support_email.trim(),
    phone: formState.phone.trim(),
    website: formState.website.trim(),
    description: formState.description,
    address_line_1: formState.address_line_1.trim(),
    address_line_2: formState.address_line_2.trim(),
    city: formState.city.trim(),
    county: formState.county.trim(),
    postcode: formState.postcode.trim(),
    country: formState.country,
    timezone: formState.timezone,
    currency: formState.currency,
    subscription_status: formState.subscription_status,
    trial_ends_at: formState.trial_ends_at || null,
    is_active: formState.is_active === '1',
    tenant_database: formState.tenant_database.trim(),
    gym_package_id: formState.gym_package_id || null,
    gym_network_package_id: formState.gym_network_package_id || null,
    linked_gym_ids: formState.linked_gym_ids.map((id) => Number(id)),
    share_dataset: Boolean(formState.share_dataset),
    member_import_enabled: Boolean(formState.member_import_enabled),
});

function validateGymForm(formState, savedState = {}) {
    const errors = {};
    const add = (field, message) => {
        errors[field] = [...(errors[field] || []), message];
    };
    const emailPattern = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
    const slugPattern = /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/;
    const domainPattern = /^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i;

    if (!formState.name.trim()) {
        add('name', 'Gym name is required.');
    }
    // AdminGymController::update leaves email, subdomain and address optional:
    // a gym that signed up but has not finished onboarding has none of them.
    // Check only what was typed, or such a gym could never be saved here.
    if (formState.email.trim() && !emailPattern.test(formState.email.trim())) {
        add('email', 'Enter a valid owner email.');
    }
    if (formState.support_email.trim() && !emailPattern.test(formState.support_email.trim())) {
        add('support_email', 'Enter a valid support email.');
    }
    if (formState.website.trim()) {
        try {
            new URL(formState.website.trim());
        } catch {
            add('website', 'Enter a valid website URL.');
        }
    }
    // The slug is read-only and is not sent, so it is not checked.
    // A gym with no subdomain yet may stay without one. A saved subdomain must
    // not be emptied: the server would delete its hostname, and the gym's
    // login, member portal and kiosks (and any custom domain pointed at it)
    // would stop loading.
    if (!formState.subdomain.trim()) {
        if (asString(savedState.subdomain).trim()) {
            add('subdomain', "Enter the gym subdomain. This gym's web address uses it.");
        }
    } else if (!slugPattern.test(normalizedHost(formState.subdomain).toLowerCase())) {
        add('subdomain', 'Enter a valid gym subdomain.');
    }
    if (formState.domain_mode === 'custom_domain' && !domainPattern.test(normalizedHost(formState.custom_domain))) {
        add('custom_domain', 'Enter a valid custom domain.');
    }
    if (!formState.country) {
        add('country', 'Country is required.');
    }
    if (!formState.timezone) {
        add('timezone', 'Timezone is required.');
    }
    if (!formState.currency) {
        add('currency', 'Currency is required.');
    }
    if (formState.subscription_status === 'active' && !formState.gym_package_id) {
        add('gym_package_id', 'Package assignment is required for active subscriptions.');
    }

    return errors;
}

const showToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `age-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.remove(), 4200);
};

function IconTile({ icon: Icon }) {
    return (
        <span className="age-icon-tile">
            <Icon size={18} aria-hidden="true" />
        </span>
    );
}

function AdminCard({ id, title, icon: Icon, action, children, className = '' }) {
    return (
        <section className={`age-panel ${className}`} id={id}>
            <header className="age-panel-head">
                <div>
                    <IconTile icon={Icon} />
                    <h2>{title}</h2>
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

    return <small className="age-error">{messages[0]}</small>;
}

function FormField({ errors, label, name, required = false, children, className = '', ...props }) {
    return (
        <label className={`age-field ${className}`}>
            <span>
                {label}
                {required ? <b aria-hidden="true"> *</b> : null}
            </span>
            {children ?? <input name={name} {...props} />}
            <FieldError errors={errors} name={name} />
        </label>
    );
}

function SelectInput({ errors, label, name, options, required = false, className = '', ...props }) {
    return (
        <label className={`age-field ${className}`}>
            <span>
                {label}
                {required ? <b aria-hidden="true"> *</b> : null}
            </span>
            <select name={name} {...props}>
                {asArray(options).map((option) => (
                    <option value={option.value} key={option.value}>{option.label}</option>
                ))}
            </select>
            <FieldError errors={errors} name={name} />
        </label>
    );
}

function StatusPill({ tone = 'blue', children }) {
    return <span className={`age-badge is-${tone}`}>{children}</span>;
}

function ToggleRow({ checked, disabled = false, label, description, name, onChange }) {
    return (
        <label className={disabled ? 'age-toggle-row is-disabled' : 'age-toggle-row'}>
            <span>
                <strong>{label}</strong>
                {description ? <small>{description}</small> : null}
            </span>
            <input
                type="checkbox"
                name={name}
                value="1"
                checked={checked}
                disabled={disabled}
                onChange={(event) => onChange?.(event.target.checked)}
            />
            <span className="age-switch" aria-hidden="true" />
        </label>
    );
}

function TabBar() {
    return (
        <nav className="age-tabs" aria-label="Edit gym sections">
            {tabs.map(([id, label, Icon]) => (
                <a href={`#${id}`} key={id}>
                    <Icon size={16} aria-hidden="true" />
                    <span>{label}</span>
                </a>
            ))}
        </nav>
    );
}

function PageHeader({ gym, routes }) {
    return (
        <header className="age-page-head">
            <div>
                <h1>Edit Gym</h1>
                <p>{gym?.name || 'Gym details'}</p>
            </div>
            <div className="age-page-actions">
                <a className="age-button" href={routes?.show || '#'}>
                    <ExternalLink size={15} aria-hidden="true" />
                    <span>View Gym</span>
                </a>
                <a className="age-button" href={routes?.index || '/admin/gyms'}>
                    <ArrowLeft size={15} aria-hidden="true" />
                    <span>Back to Gyms</span>
                </a>
            </div>
        </header>
    );
}

function BasicInformationPanel({ formState, setField, errors, gym }) {
    return (
        <AdminCard id="basic" title="Basic Information" icon={UserRound} className="age-col-4">
            <div className="age-form-grid is-two">
                <FormField errors={errors} label="Gym Name" name="name" required>
                    <input name="name" value={formState.name} onChange={(event) => setField('name', event.target.value)} required />
                </FormField>
                <FormField errors={errors} label="Gym Slug" name="slug">
                    <input value={formState.slug} disabled readOnly />
                </FormField>
                <FormField errors={errors} label="Owner Email" name="email">
                    <div className="age-input-with-icon">
                        <Mail size={16} aria-hidden="true" />
                        <input name="email" type="email" value={formState.email} onChange={(event) => setField('email', event.target.value)} />
                    </div>
                </FormField>
                <FormField errors={errors} label="Support Email" name="support_email">
                    <div className="age-input-with-icon">
                        <Mail size={16} aria-hidden="true" />
                        <input name="support_email" type="email" value={formState.support_email} onChange={(event) => setField('support_email', event.target.value)} />
                    </div>
                </FormField>
                <FormField errors={errors} label="Phone Number" name="phone">
                    <div className="age-input-with-icon">
                        <Phone size={16} aria-hidden="true" />
                        <input name="phone" value={formState.phone} onChange={(event) => setField('phone', event.target.value)} />
                    </div>
                </FormField>
                <FormField errors={errors} label="Website" name="website">
                    <input name="website" type="url" value={formState.website} onChange={(event) => setField('website', event.target.value)} />
                </FormField>
                <FormField errors={errors} label="Description" name="description" className="age-span-2">
                    <textarea name="description" rows="4" maxLength="500" value={formState.description} onChange={(event) => setField('description', event.target.value)} />
                </FormField>
                <SelectInput
                    errors={errors}
                    label="Status"
                    name="is_active"
                    value={formState.is_active}
                    onChange={(event) => setField('is_active', event.target.value)}
                    options={[
                        { value: '1', label: 'Active' },
                        { value: '0', label: 'Inactive' },
                    ]}
                />
                <FormField label="Created">
                    <input value={gym?.created || ''} disabled readOnly />
                </FormField>
            </div>
        </AdminCard>
    );
}

function DnsRecordValue({ label, value, copyable = true }) {
    const copyValue = () => {
        if (!navigator.clipboard) {
            return;
        }

        void navigator.clipboard.writeText(String(value));
        showToast(`${label} copied.`);
    };

    return (
        <div className="age-dns-value">
            <span>{label}</span>
            <code>{value}</code>
            {copyable ? (
                <button type="button" onClick={copyValue} aria-label={`Copy ${label.toLowerCase()}`}>
                    <Copy size={14} aria-hidden="true" />
                </button>
            ) : null}
        </div>
    );
}

function DnsRecordList({ records }) {
    return (
        <ul className="age-dns-list">
            {records.map((record, index) => {
                const type = asString(record.type).toUpperCase() || 'TXT';

                return (
                    <li className="age-dns-record" key={`${type}-${record.name}-${index}`}>
                        <StatusPill tone={DNS_TYPE_TONES[type] || 'blue'}>{type}</StatusPill>
                        <DnsRecordValue label="Name" value={record.name} />
                        <DnsRecordValue label="Value" value={record.value} />
                        {record.priority === undefined || record.priority === null
                            ? null
                            : <DnsRecordValue label="Priority" value={String(record.priority)} copyable={false} />}
                    </li>
                );
            })}
        </ul>
    );
}

function ReplyInboxSection({ mailcow, domain, dkimPending }) {
    const status = asString(mailcow.status) || 'not_provisioned';
    const meta = MAILCOW_STATUS_META[status] || MAILCOW_STATUS_META.not_provisioned;
    const replyMailbox = asString(mailcow.reply_mailbox) || `reply@${domain}`;
    const message = asString(mailcow.message);
    const updatedAt = mailcow.updated_at ? formatDisplayDate(mailcow.updated_at, '') : '';

    return (
        <div className="age-dns-provision">
            <div className="age-dns-provision-status">
                <StatusPill tone={meta.tone}>{meta.label}</StatusPill>
                {updatedAt ? <span>Last run {updatedAt}</span> : null}
            </div>
            {message ? <small>{message}</small> : null}
            <label className="age-field">
                <span>Reply address</span>
                <input
                    name="mailcow_reply_address"
                    form="admin-gym-mailcow-form"
                    defaultValue={replyMailbox}
                    placeholder={`reply@${domain}`}
                />
            </label>
            <button type="submit" form="admin-gym-mailcow-form" className="age-button age-button-primary">
                <Mail size={16} aria-hidden="true" />
                <span>{status === 'provisioned' ? 'Provision again' : 'Provision reply inbox'}</span>
            </button>
            <small>
                This creates the mailbox and catch-all on the mail server
                {dkimPending ? ', then fills in the DKIM record above.' : '.'}
            </small>
        </div>
    );
}

function DomainDnsRecords({ setup, formState, baseDomain, integrationsUrl }) {
    const customDomain = normalizedHost(formState.custom_domain).toLowerCase();
    const subdomain = normalizedHost(formState.subdomain).toLowerCase();
    const savedDomain = asString(setup.domain).toLowerCase();
    const isSaved = customDomain !== '' && customDomain === savedDomain;
    const cnameTarget = isSaved && setup.cnameTarget
        ? setup.cnameTarget
        : (subdomain !== '' && baseDomain ? `${subdomain}.${baseDomain}` : '');

    const apexDomain = customDomain.replace(/^www\./, '');
    const cnameRecords = cnameTarget
        ? [apexDomain, `www.${apexDomain}`].map((name) => ({ type: 'CNAME', name, value: cnameTarget }))
        : [];
    // Cloudflare's ownership check records come from the saved hostname only.
    const ownershipRecords = isSaved
        ? asArray(setup.dnsRecords).filter((record) => asString(record.type).toUpperCase() !== 'CNAME')
        : [];
    const routingRecords = [...cnameRecords, ...ownershipRecords];
    const mailcow = isSaved ? (setup.mailcow || {}) : null;
    const emailRecords = asArray(mailcow?.dns_records);
    const hasDkim = emailRecords.some((record) => asString(record.name).startsWith('dkim.'));

    if (formState.domain_mode !== 'custom_domain') {
        return null;
    }

    if (customDomain === '') {
        return (
            <div className="age-dns-block" id="domain-dns">
                <h3>DNS records to add</h3>
                <p>Enter the custom domain above to see the records it needs.</p>
            </div>
        );
    }

    return (
        <div className="age-dns-block" id="domain-dns">
            <h3>DNS records to add</h3>
            <p>Add these at whoever hosts DNS for {customDomain}.</p>

            <h4>Website and login</h4>
            {routingRecords.length > 0 ? (
                <>
                    <DnsRecordList records={routingRecords} />
                    <small>If your DNS host will not take a CNAME at the root of the domain, use its ALIAS or ANAME type with the same value.</small>
                </>
            ) : (
                <p className="age-dns-empty">Set the gym subdomain first — the custom domain points at it.</p>
            )}

            {isSaved ? null : (
                <small>Save the gym to register {customDomain} with Cloudflare. Any ownership record Cloudflare asks for is listed here after saving.</small>
            )}

            {mailcow ? (
                <>
                    <h4>Reply email</h4>
                    {emailRecords.length > 0 ? (
                        <>
                            <DnsRecordList records={emailRecords} />
                            {hasDkim ? null : <small>The DKIM record appears here once the reply inbox is provisioned.</small>}
                        </>
                    ) : (
                        <p className="age-dns-empty">
                            Set the inbound mail host under{' '}
                            <a href={integrationsUrl || '#'}>Settings &gt; Integrations</a>
                            {' '}to get the records for reply email.
                        </p>
                    )}
                    <ReplyInboxSection
                        mailcow={mailcow}
                        domain={customDomain}
                        dkimPending={emailRecords.length > 0 && !hasDkim}
                    />
                </>
            ) : null}
        </div>
    );
}

function DomainPanel({ domain, errors, formState, setField, routes, setup = {} }) {
    const baseDomain = domain?.baseDomain || 'gyms.software';
    const hasSubdomain = formState.subdomain.trim() !== '';
    const platformPreview = hasSubdomain ? `${normalizedHost(formState.subdomain)}.${baseDomain}` : 'Not configured yet';
    const activeLoginUrl = formState.domain_mode === 'custom_domain'
        ? (formState.custom_domain.trim() ? `https://${normalizedHost(formState.custom_domain)}` : 'Awaiting custom domain')
        : (hasSubdomain ? `https://${platformPreview}/login` : 'Not configured yet');
    const dnsVerified = setup.hostnameStatus === 'active' || setup.hostnameStatus === 'verified' || Boolean(setup.enabled);
    const sslActive = setup.sslStatus === 'active' || setup.sslStatus === 'valid' || Boolean(setup.enabled);

    const copyLoginUrl = () => {
        if (!navigator.clipboard || !activeLoginUrl.startsWith('http')) {
            return;
        }

        void navigator.clipboard.writeText(activeLoginUrl);
        showToast('Login URL copied.');
    };

    return (
        <AdminCard id="domain" title="Public Login URL / Domain Setup" icon={Globe2} className="age-col-4">
            {domain?.hostnameConflictMessage ? (
                <div className="age-alert">{domain.hostnameConflictMessage}</div>
            ) : null}

            <div className="age-segmented" role="radiogroup" aria-label="Public login mode">
                <label>
                    <input
                        type="radio"
                        checked={formState.domain_mode === 'subdomain'}
                        onChange={() => setField('domain_mode', 'subdomain')}
                    />
                    <span>Gym Subdomain</span>
                </label>
                <label>
                    <input
                        type="radio"
                        checked={formState.domain_mode === 'custom_domain'}
                        onChange={() => setField('domain_mode', 'custom_domain')}
                    />
                    <span>Custom Domain</span>
                </label>
            </div>

            <FormField errors={errors} label="Gym Subdomain" name="subdomain">
                <div className="age-input-group">
                    <input
                        id="subdomain"
                        name="subdomain"
                        value={formState.subdomain}
                        onChange={(event) => setField('subdomain', event.target.value)}
                        placeholder="premiumfitness"
                    />
                    <span>.{baseDomain}</span>
                </div>
            </FormField>

            <FormField errors={errors} label="Custom Domain / BYOD" name="custom_domain">
                <input
                    id="custom_domain"
                    name="custom_domain"
                    value={formState.custom_domain}
                    disabled={formState.domain_mode !== 'custom_domain'}
                    onChange={(event) => setField('custom_domain', event.target.value)}
                    placeholder="premiumfitness.one"
                />
            </FormField>

            <DomainDnsRecords
                setup={setup}
                formState={formState}
                baseDomain={baseDomain}
                integrationsUrl={routes?.integrations}
            />

            <div className="age-domain-status">
                <span>DNS Verification</span>
                <StatusPill tone={dnsVerified ? 'green' : 'amber'}>{dnsVerified ? 'Verified' : 'Pending'}</StatusPill>
                <small>{setup.lookupError || (dnsVerified ? 'DNS records are configured.' : 'DNS verification is pending.')}</small>
            </div>

            <div className="age-domain-status">
                <span>SSL / HTTPS</span>
                <StatusPill tone={sslActive ? 'green' : 'amber'}>{sslActive ? 'Active' : 'Pending'}</StatusPill>
                <small>{sslActive ? 'SSL certificate is valid.' : 'SSL certificate is pending verification.'}</small>
            </div>

            <div className="age-login-preview">
                <span>Active Login URL (Preview)</span>
                <strong>{activeLoginUrl}</strong>
                <button type="button" onClick={copyLoginUrl} aria-label="Copy active login URL">
                    <Copy size={16} aria-hidden="true" />
                </button>
            </div>

            <a className="age-panel-link" href={routes?.show ? `${routes.show}#domain` : '#'} aria-disabled={!routes?.show}>
                Manage Domains &amp; SSL
                <ArrowRight size={14} aria-hidden="true" />
            </a>
        </AdminCard>
    );
}

function ServiceSwitch({ icon: Icon, label, description, active, form, disabled = false }) {
    return (
        <div className={disabled ? 'age-service-row is-disabled' : 'age-service-row'}>
            <Icon size={17} aria-hidden="true" />
            <div>
                <strong>{label}</strong>
                <small>{description}</small>
            </div>
            <button
                type={form && !disabled ? 'submit' : 'button'}
                form={form}
                className={active ? 'age-switch-button is-on' : 'age-switch-button'}
                disabled={disabled}
                aria-pressed={active}
                aria-label={label}
            >
                <span />
            </button>
        </div>
    );
}

function TunnelDetailTile({ label, value, secret = false }) {
    const [shown, setShown] = useState(!secret);
    const [copied, setCopied] = useState(false);

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(value);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 1800);
        } catch {
            showToast('Copy failed. Select the text and copy it by hand.', 'error');
        }
    };

    const masked = '•'.repeat(Math.min(24, Math.max(8, value.length)));

    return (
        <div className="age-tunnel-tile">
            <div className="age-tunnel-tile-body">
                <span className="age-tunnel-tile-label">{label}</span>
                <code className="age-tunnel-tile-value">{shown ? value : masked}</code>
            </div>
            {secret ? (
                <button
                    type="button"
                    className="age-tunnel-tile-button"
                    onClick={() => setShown((previous) => !previous)}
                    aria-label={shown ? `Hide ${label}` : `Show ${label}`}
                >
                    {shown ? <EyeOff size={14} aria-hidden="true" /> : <Eye size={14} aria-hidden="true" />}
                </button>
            ) : null}
            <button type="button" className="age-tunnel-tile-button" onClick={copy} aria-label={`Copy ${label}`}>
                {copied ? <Check size={14} aria-hidden="true" /> : <Copy size={14} aria-hidden="true" />}
            </button>
        </div>
    );
}

function TunnelDetailsPanel({ tunnel, engineApiKey, routes, onRegenerateKey }) {
    const value = (key) => String(tunnel?.[key] ?? '').trim();
    const items = [
        ['Hostname', value('hostname')],
        ['Tunnel ID', value('tunnel_id')],
        ['Local service URL', value('service_url')],
    ].filter(([, detail]) => detail !== '');
    const token = value('tunnel_token');
    const apiKey = String(engineApiKey ?? '').trim();
    const commands = [
        ['Service install', value('install_command')],
        ['Docker command', value('docker_command')],
    ].filter(([, detail]) => detail !== '');
    const canGenerateKey = Boolean(routes?.regenerateBiometricEngineKey);

    if (items.length === 0 && token === '' && apiKey === '' && commands.length === 0) {
        return null;
    }

    // A first key is harmless to create. Replacing one breaks the kiosk until
    // it is updated, so that path goes through the DESTROY dialog instead.
    const requestNewKey = () => {
        if (apiKey === '') {
            document.getElementById('admin-gym-biometric-engine-key-form')?.submit();
            return;
        }
        onRegenerateKey?.();
    };

    return (
        <div className="age-tunnel-panel">
            <div className="age-tunnel-panel-head">
                <strong>Cloudflared tunnel</strong>
                <small>Install cloudflared on the gym PC with the command below. The kiosk service deployer needs the tunnel token and the engine API key.</small>
            </div>
            <div className="age-tunnel-tiles">
                {items.map(([label, detail]) => (
                    <TunnelDetailTile key={label} label={label} value={detail} />
                ))}
                {token !== '' ? <TunnelDetailTile label="Tunnel token" value={token} secret /> : null}
                {apiKey !== '' ? <TunnelDetailTile label="Engine API key" value={apiKey} secret /> : null}
                {commands.map(([label, detail]) => (
                    <TunnelDetailTile key={label} label={label} value={detail} />
                ))}
            </div>
            {canGenerateKey ? (
                <div className="age-tunnel-panel-actions">
                    <button type="button" className="age-button" onClick={requestNewKey}>
                        {apiKey === '' ? 'Generate engine API key' : 'Generate new engine API key'}
                    </button>
                </div>
            ) : null}
            <small className="age-tunnel-panel-note">Switching Cloudflare Tunnel off deletes this tunnel in Cloudflare and clears these details.</small>
        </div>
    );
}

function AccessServicesPanel({ services, routes, formState, onRegenerateEngineKey }) {
    const cloudflareActive = Boolean(formState.cloudflare_tunnel_active);
    const biometricActive = Boolean(formState.biometric_enabled);
    const ipAllowlistActive = Boolean(formState.ip_allowlist_enabled);
    const ssoActive = Boolean(formState.sso_saml_enabled);
    const tunnelForm = cloudflareActive ? 'admin-gym-delete-biometric-tunnel-form' : 'admin-gym-create-biometric-tunnel-form';
    const statusConnected = cloudflareActive || biometricActive || ipAllowlistActive || ssoActive;

    return (
        <AdminCard id="services" title="Access Services" icon={ShieldCheck} className="age-col-4">
            <div className="age-service-list">
                <ServiceSwitch
                    icon={ShieldCheck}
                    label="Cloudflare Tunnel"
                    description={cloudflareActive ? 'Secure tunnel is active and routing traffic.' : 'Secure tunnel is not active.'}
                    active={cloudflareActive}
                    form={tunnelForm}
                />
                <ServiceSwitch
                    icon={Fingerprint}
                    label="Biometric / Face ID"
                    description={biometricActive ? 'Face recognition login is enabled for members.' : 'Face recognition login is disabled for members.'}
                    active={biometricActive}
                    form={tunnelForm}
                />
                <ServiceSwitch
                    icon={LockKeyhole}
                    label="IP Allowlist"
                    description={ipAllowlistActive ? 'Access is restricted to specific IP ranges.' : 'No IP allowlist is configured.'}
                    active={ipAllowlistActive}
                    disabled
                />
                <ServiceSwitch
                    icon={BadgeCheck}
                    label="SSO / SAML"
                    description={ssoActive ? 'Enterprise single sign-on is enabled.' : 'Enterprise single sign-on is disabled.'}
                    active={ssoActive}
                    disabled
                />
            </div>
            {cloudflareActive ? (
                <TunnelDetailsPanel
                    tunnel={services?.biometricTunnel}
                    engineApiKey={services?.biometricEngineApiKey}
                    routes={routes}
                    onRegenerateKey={onRegenerateEngineKey}
                />
            ) : null}
            <div className="age-access-footer">
                <span>Access Service Status</span>
                <StatusPill tone={statusConnected ? 'green' : 'amber'}>
                    {statusConnected ? 'Connected' : 'Not connected'}
                </StatusPill>
                <a className="age-panel-link" href={routes?.show ? `${routes.show}#access` : '#'} aria-disabled={!routes?.show}>
                    Configure access services
                    <ArrowRight size={14} aria-hidden="true" />
                </a>
            </div>
        </AdminCard>
    );
}

function AddressPanel({ formState, setField, options, errors }) {
    return (
        <AdminCard id="address" title="Address" icon={MapPin} className="age-col-4">
            <div className="age-form-grid is-two">
                <FormField errors={errors} label="Address Line 1" name="address_line_1" className="age-span-2">
                    <input name="address_line_1" value={formState.address_line_1} onChange={(event) => setField('address_line_1', event.target.value)} />
                </FormField>
                <FormField errors={errors} label="Address Line 2" name="address_line_2" className="age-span-2">
                    <input name="address_line_2" value={formState.address_line_2} onChange={(event) => setField('address_line_2', event.target.value)} />
                </FormField>
                <FormField errors={errors} label="City" name="city">
                    <input name="city" value={formState.city} onChange={(event) => setField('city', event.target.value)} />
                </FormField>
                <FormField errors={errors} label="State / County" name="county">
                    <input name="county" value={formState.county} onChange={(event) => setField('county', event.target.value)} />
                </FormField>
                <FormField errors={errors} label="Postcode" name="postcode">
                    <input name="postcode" value={formState.postcode} onChange={(event) => setField('postcode', event.target.value)} />
                </FormField>
                <SelectInput
                    errors={errors}
                    label="Country"
                    name="country"
                    value={formState.country}
                    onChange={(event) => setField('country', event.target.value)}
                    options={options?.countries}
                    required
                />
                <FormField errors={errors} label="Database / Schema" name="tenant_database" className="age-span-2">
                    <input name="tenant_database" value={formState.tenant_database} onChange={(event) => setField('tenant_database', event.target.value)} />
                </FormField>
            </div>
        </AdminCard>
    );
}

function LinkedGymsPanel({ linkedGyms, formState, setField, baseDomain }) {
    const selectedIds = formState.linked_gym_ids;
    const toggleGym = (gymId, checked) => {
        const id = String(gymId);
        if (checked) {
            setField('linked_gym_ids', selectedIds.includes(id) ? selectedIds : [...selectedIds, id]);
            return;
        }

        setField('linked_gym_ids', selectedIds.filter((value) => value !== id));
    };

    return (
        <AdminCard
            id="linked"
            title="Linked Gyms"
            icon={Link2}
            className="age-col-4"
            action={(
                <ToggleRow
                    checked={formState.share_dataset}
                    label="Share Database"
                    name="share_dataset"
                    onChange={(checked) => setField('share_dataset', checked)}
                />
            )}
        >
            <p className="age-panel-copy">
                {formState.share_dataset
                    ? 'This gym shares data with the selected linked gyms.'
                    : 'Select gyms that can be linked for unified management.'}
            </p>
            {asArray(linkedGyms).length === 0 ? (
                <p className="age-empty-copy">No gyms are available to link.</p>
            ) : (
                <div className="age-linked-list">
                    {asArray(linkedGyms).map((gym) => (
                        <label className="age-linked-row" key={gym.id}>
                            <input
                                type="checkbox"
                                name="linked_gym_ids[]"
                                value={gym.id}
                                checked={selectedIds.includes(String(gym.id))}
                                disabled={gym.isCurrent}
                                onChange={(event) => toggleGym(gym.id, event.target.checked)}
                            />
                            <span>
                                <strong>{gym.name}</strong>
                                <small>{gym.subdomain ? `${gym.subdomain}.${baseDomain || 'gyms.software'}` : (gym.tenantDatabase || 'No hostname configured')}</small>
                            </span>
                            <ArrowRight size={16} aria-hidden="true" />
                        </label>
                    ))}
                </div>
            )}
        </AdminCard>
    );
}

function SettingsPanel({ formState, setField, options, errors }) {
    const toggleGroups = [
        {
            title: 'Platform Settings',
            rows: [
                ['reach_enabled', undefined, 'Reach Access', 'Access is controlled by the assigned package.', true],
                ['member_import_enabled', 'member_import_enabled', 'Member Import / Export', 'Allow import and export of members.', false],
            ],
        },
        // The "Member & Booking Rules" switches were removed: they were saved
        // but nothing obeyed them, so a gym switched off here kept taking
        // sign-ups and payments.
    ];

    return (
        <AdminCard id="settings" title="Settings" icon={Settings} className="age-col-4">
            <div className="age-form-grid is-two">
                <SelectInput
                    errors={errors}
                    label="Timezone"
                    name="timezone"
                    value={formState.timezone}
                    onChange={(event) => setField('timezone', event.target.value)}
                    options={options?.timezones}
                    required
                />
                <SelectInput
                    errors={errors}
                    label="Currency"
                    name="currency"
                    value={formState.currency}
                    onChange={(event) => setField('currency', event.target.value)}
                    options={options?.currencies}
                    required
                />
            </div>
            <SelectInput
                errors={errors}
                label="Activation Rules"
                name="activation_rule_display"
                value="standard_email_verification"
                disabled
                options={[{ value: 'standard_email_verification', label: 'Standard (Email verification)' }]}
                className="age-settings-activation"
            />
            {toggleGroups.map((group) => (
                <div className="age-settings-section" key={group.title}>
                    <h3>{group.title}</h3>
                    <div className="age-settings-toggles">
                        {group.rows.map(([key, name, label, description, disabled = false]) => (
                            <ToggleRow
                                checked={Boolean(formState[key])}
                                label={label}
                                description={description}
                                name={name}
                                disabled={disabled}
                                onChange={(checked) => setField(key, checked)}
                                key={key}
                            />
                        ))}
                    </div>
                </div>
            ))}
        </AdminCard>
    );
}

function BillingPanel({ formState, setField, billing, options, errors, routes, onSkipBilling, onStopSkipBilling }) {
    const subscriptionLabel = optionLabel(options?.subscriptionStatuses, formState.subscription_status, 'Active');
    const billingSkippedAt = asString(billing?.billingSkippedAt);

    return (
        <AdminCard id="billing" title="Subscription & Billing" icon={CreditCard} className="age-col-12">
            <div className="age-billing-grid">
                <SelectInput
                    errors={errors}
                    label="Package Assignment"
                    name="gym_package_id"
                    value={formState.gym_package_id}
                    onChange={(event) => setField('gym_package_id', event.target.value)}
                    options={packageOptions(options?.packages, 'No package')}
                />
                <SelectInput
                    errors={errors}
                    label="Package Override"
                    name="gym_network_package_id"
                    value={formState.gym_network_package_id}
                    onChange={(event) => setField('gym_network_package_id', event.target.value)}
                    options={packageOptions(options?.packages, 'No override')}
                />
                <SelectInput
                    errors={errors}
                    label="Subscription State"
                    name="subscription_status"
                    value={formState.subscription_status}
                    onChange={(event) => setField('subscription_status', event.target.value)}
                    options={options?.subscriptionStatuses}
                />
                <FormField errors={errors} label="Trial Ends At" name="trial_ends_at">
                    <input
                        type="datetime-local"
                        name="trial_ends_at"
                        value={formState.trial_ends_at}
                        onChange={(event) => setField('trial_ends_at', event.target.value)}
                    />
                </FormField>
            </div>
            <div className="age-skip-billing-action">
                <a className={routes?.package ? 'age-button' : 'age-button is-disabled'} href={routes?.package || '#'} aria-disabled={!routes?.package}>
                    <CreditCard size={15} aria-hidden="true" />
                    <span>Manage Subscription &amp; Billing</span>
                </a>
                {billingSkippedAt ? (
                    <button type="button" className="age-button" onClick={onStopSkipBilling}>
                        <CalendarDays size={15} aria-hidden="true" />
                        <span>Stop Skip Billing</span>
                    </button>
                ) : (
                    <button type="button" className="age-button" onClick={onSkipBilling}>
                        <CalendarDays size={15} aria-hidden="true" />
                        <span>Skip Billing</span>
                    </button>
                )}
                <small className="age-skip-billing-hint">
                    {billingSkippedAt
                        ? `Billing was skipped on ${formatDisplayDate(billingSkippedAt)}. The gym is charged nothing and stays out of platform revenue until Stripe bills it. Stopping makes the subscription inactive again; the gym stays live.`
                        : 'Marks checkout as complete and puts the gym live without a subscription. The gym is charged nothing and stays out of platform revenue until Stripe bills it.'}
                </small>
            </div>
            <p className="age-panel-copy">Current subscription state: {subscriptionLabel}</p>
        </AdminCard>
    );
}

function DangerZone({ isDirty, isSaving, onCancel, onDelete }) {
    return (
        <section className="age-danger-zone age-col-12">
            <div className="age-danger-copy">
                <strong>Danger Zone</strong>
                <span>Irreversible and destructive actions.</span>
                <button type="button" className="age-delete-button" onClick={onDelete}>
                    <Trash2 size={16} aria-hidden="true" />
                    <span>Delete Gym</span>
                </button>
            </div>
            <div className="age-danger-actions">
                <button type="button" className="age-button" onClick={onCancel}>Cancel</button>
                <button type="submit" className="age-button age-button-primary" disabled={!isDirty || isSaving}>
                    <Check size={16} aria-hidden="true" />
                    <span>{isSaving ? 'Saving...' : 'Save Changes'}</span>
                </button>
            </div>
        </section>
    );
}

function ConfirmDialog({ type, gymName, confirmText, setConfirmText, loading, onCancel, onConfirm }) {
    useEffect(() => {
        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                onCancel();
            }
        };

        document.addEventListener('keydown', onKeyDown);
        return () => document.removeEventListener('keydown', onKeyDown);
    }, [onCancel]);

    if (!type) {
        return null;
    }

    const isDelete = type === 'delete';
    const isSkipBilling = type === 'skip-billing';
    const isStopSkipBilling = type === 'stop-skip-billing';
    const isRegenerateKey = type === 'regenerate-engine-key';
    const canConfirm = isDelete ? confirmText === gymName
        : (isRegenerateKey ? confirmText.trim() === 'DESTROY' : true);
    const title = isDelete ? 'Delete Gym'
        : (isSkipBilling ? 'Skip Billing'
            : (isStopSkipBilling ? 'Stop Skip Billing'
                : (isRegenerateKey ? 'Destroy the current engine API key?' : 'Discard Changes')));
    const confirmLabel = isRegenerateKey ? 'Destroy key and generate a new one' : title;

    return (
        <div className="age-dialog-backdrop" role="presentation">
            <section className="age-dialog" role="dialog" aria-modal="true" aria-labelledby="age-dialog-title">
                <header>
                    <h2 id="age-dialog-title">{title}</h2>
                    <button type="button" aria-label="Close dialog" onClick={onCancel}>
                        <X size={18} aria-hidden="true" />
                    </button>
                </header>
                {isDelete ? (
                    <>
                        <p>This deletes the gym and all its data, and cancels its subscription in Stripe. It cannot be undone. If members still pay by Direct Debit or card, cancel their memberships first.</p>
                        <label className="age-field">
                            <span>Type {gymName} to confirm</span>
                            <input value={confirmText} onChange={(event) => setConfirmText(event.target.value)} autoFocus />
                        </label>
                    </>
                ) : isRegenerateKey ? (
                    <>
                        <p>This breaks the kiosk service. The gym PC keeps the old key, so fingerprint check-ins stop working until you put the new key into the kiosk service and restart it.</p>
                        <label className="age-field">
                            <span>Type DESTROY to continue</span>
                            <input value={confirmText} onChange={(event) => setConfirmText(event.target.value)} autoFocus />
                        </label>
                    </>
                ) : isSkipBilling ? (
                    <p>The owner skips checkout and the gym goes live without a subscription. The gym is charged nothing and stays out of platform revenue until Stripe bills it. Continue?</p>
                ) : isStopSkipBilling ? (
                    <p>The subscription becomes inactive again. The gym stays live and the owner keeps access. Continue?</p>
                ) : (
                    <p>You have unsaved changes. Discard them and leave this page?</p>
                )}
                <footer>
                    <button type="button" className="age-button" onClick={onCancel} disabled={loading}>Cancel</button>
                    <button
                        type="button"
                        className={isDelete || isRegenerateKey ? 'age-delete-button' : 'age-button age-button-primary'}
                        onClick={onConfirm}
                        disabled={!canConfirm || loading}
                    >
                        {loading ? 'Working...' : confirmLabel}
                    </button>
                </footer>
            </section>
        </div>
    );
}

function SecondaryForms({ csrf, routes }) {
    return (
        <>
            <form id="admin-gym-create-biometric-tunnel-form" action={routes?.createBiometricTunnel || '#'} method="POST" hidden>
                <input type="hidden" name="_token" value={csrf || ''} />
            </form>
            <form id="admin-gym-delete-biometric-tunnel-form" action={routes?.deleteBiometricTunnel || '#'} method="POST" hidden>
                <input type="hidden" name="_token" value={csrf || ''} />
                <input type="hidden" name="_method" value="DELETE" />
            </form>
            <form id="admin-gym-biometric-engine-key-form" action={routes?.regenerateBiometricEngineKey || '#'} method="POST" hidden>
                <input type="hidden" name="_token" value={csrf || ''} />
                <input type="hidden" name="confirmation" defaultValue="" />
            </form>
            <form id="admin-gym-mailcow-form" action={routes?.provisionMailcowReply || '#'} method="POST" hidden>
                <input type="hidden" name="_token" value={csrf || ''} />
            </form>
            <form id="admin-gym-skip-billing-form" action={routes?.skipBilling || '#'} method="POST" hidden>
                <input type="hidden" name="_token" value={csrf || ''} />
            </form>
            <form id="admin-gym-stop-skip-billing-form" action={routes?.stopSkipBilling || '#'} method="POST" hidden>
                <input type="hidden" name="_token" value={csrf || ''} />
                <input type="hidden" name="_method" value="DELETE" />
            </form>
        </>
    );
}

function AdminGymEditPage({ payload = {} }) {
    const domain = payload.domain || {};
    const gym = payload.gym || {};
    const routes = payload.routes || {};
    const [formState, setFormState] = useState(() => buildInitialFormState(payload));
    const [initialState, setInitialState] = useState(() => buildInitialFormState(payload));
    const [customDomainSetup, setCustomDomainSetup] = useState(() => domain.customDomainSetup || {});
    const [errors, setErrors] = useState(payload.errors || {});
    const [isSaving, setIsSaving] = useState(false);
    const [isDeleting, setIsDeleting] = useState(false);
    const [confirmType, setConfirmType] = useState(null);
    const [confirmText, setConfirmText] = useState('');
    const [statusMessage, setStatusMessage] = useState('');
    const [statusTone, setStatusTone] = useState('');
    const isDirty = useMemo(
        () => serialiseForCompare(formState) !== serialiseForCompare(initialState),
        [formState, initialState],
    );

    const setField = (name, value) => {
        setFormState((current) => ({ ...current, [name]: value }));
        setErrors((current) => ({ ...current, [name]: [] }));
        setStatusMessage('');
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
        const validationErrors = validateGymForm(formState, initialState);
        if (Object.keys(validationErrors).length > 0) {
            setErrors(validationErrors);
            showToast('Check the highlighted fields and try again.', 'error');
            return;
        }

        setIsSaving(true);
        setStatusMessage('');
        try {
            const response = await updateGym(routes.update, toBackendPayload(formState));
            if (response?.customDomainSetup) {
                setCustomDomainSetup(response.customDomainSetup);
            }
            setInitialState(formState);
            setErrors({});
            // A 200 can still carry warnings (node sync or Cloudflare failed);
            // describeSaveResult turns them into what the admin is shown.
            const result = describeSaveResult(response);
            setStatusTone(result.tone);
            setStatusMessage(result.message);
            if (result.tone === 'warning') {
                showToast(result.message, 'warning');
            } else {
                showToast(result.message);
            }
        } catch (error) {
            setErrors(error?.errors || {});
            const message = error?.message || 'Gym could not be saved.';
            setStatusTone('');
            setStatusMessage(message);
            showToast(message, 'error');
        } finally {
            setIsSaving(false);
        }
    };

    const cancelEdit = () => {
        if (isDirty) {
            setConfirmType('discard');
            return;
        }

        window.location.assign(routes.show || routes.index || '/admin/gyms');
    };

    const confirmDiscard = () => {
        setFormState(initialState);
        setConfirmType(null);
        setConfirmText('');
        window.location.assign(routes.show || routes.index || '/admin/gyms');
    };

    // Skipping puts the gym live, so a stray click must not do it silently:
    // the confirm dialog stands between the button and the post.
    const confirmSkipBilling = () => {
        document.getElementById('admin-gym-skip-billing-form')?.submit();
    };

    const confirmStopSkipBilling = () => {
        document.getElementById('admin-gym-stop-skip-billing-form')?.submit();
    };

    // The typed word travels with the post; the server refuses to replace an
    // existing key without it, so a stray submit cannot rotate the key.
    const confirmRegenerateEngineKey = () => {
        const form = document.getElementById('admin-gym-biometric-engine-key-form');
        if (!form) {
            return;
        }
        const confirmation = form.querySelector('input[name="confirmation"]');
        if (confirmation) {
            confirmation.value = confirmText;
        }
        form.submit();
    };

    const confirmDelete = async () => {
        setIsDeleting(true);
        try {
            const response = await deleteGym(routes.destroy);
            showToast(response?.message || 'Gym deleted successfully.');
            window.location.assign(response?.redirectUrl || routes.index || '/admin/gyms');
        } catch (error) {
            const message = error?.message || 'Gym could not be deleted.';
            setStatusMessage(message);
            showToast(message, 'error');
            setIsDeleting(false);
            setConfirmType(null);
            setConfirmText('');
        }
    };

    return (
        <div className="admin-gym-edit-react">
            <PageHeader gym={gym} routes={routes} />
            {statusMessage ? <div className={`age-status-message${statusTone ? ` is-${statusTone}` : ''}`} role="status">{statusMessage}</div> : null}
            <form onSubmit={handleSubmit} className="age-edit-form" noValidate>
                <TabBar />
                <div className="age-content-grid">
                    <BasicInformationPanel formState={formState} setField={setField} errors={errors} gym={gym} />
                    <DomainPanel domain={domain} errors={errors} formState={formState} setField={setField} routes={routes} setup={customDomainSetup} />
                    <AccessServicesPanel
                        services={payload.services}
                        routes={routes}
                        formState={formState}
                        onRegenerateEngineKey={() => {
                            setConfirmText('');
                            setConfirmType('regenerate-engine-key');
                        }}
                    />
                    <AddressPanel formState={formState} setField={setField} options={payload.options} errors={errors} />
                    <LinkedGymsPanel
                        linkedGyms={payload.linkedGyms}
                        formState={formState}
                        setField={setField}
                        baseDomain={domain.baseDomain}
                    />
                    <SettingsPanel formState={formState} setField={setField} options={payload.options} errors={errors} />
                    <BillingPanel
                        formState={formState}
                        setField={setField}
                        billing={payload.billing}
                        options={payload.options}
                        errors={errors}
                        routes={routes}
                        onSkipBilling={() => setConfirmType('skip-billing')}
                        onStopSkipBilling={() => setConfirmType('stop-skip-billing')}
                    />
                    <DangerZone
                        isDirty={isDirty}
                        isSaving={isSaving}
                        onCancel={cancelEdit}
                        onDelete={() => {
                            setConfirmText('');
                            setConfirmType('delete');
                        }}
                    />
                </div>
            </form>
            <SecondaryForms csrf={payload.csrf} routes={routes} />
            <ConfirmDialog
                type={confirmType}
                gymName={gym?.name || formState.name}
                confirmText={confirmText}
                setConfirmText={setConfirmText}
                loading={isDeleting}
                onCancel={() => {
                    setConfirmType(null);
                    setConfirmText('');
                    setIsDeleting(false);
                }}
                onConfirm={{
                    'delete': confirmDelete,
                    'skip-billing': confirmSkipBilling,
                    'stop-skip-billing': confirmStopSkipBilling,
                    'regenerate-engine-key': confirmRegenerateEngineKey,
                }[confirmType] || confirmDiscard}
            />
        </div>
    );
}

export const mountAdminGymEdit = (mountNode = document.getElementById('admin-gym-edit-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<AdminGymEditPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminGymEdit());
} else {
    mountAdminGymEdit();
}
