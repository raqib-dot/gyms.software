import React, { useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    Activity,
    ArrowLeft,
    BadgeCheck,
    Bell,
    Calendar,
    CalendarCheck,
    Camera,
    Check,
    CheckCircle2,
    ClipboardList,
    CreditCard,
    Download,
    Dumbbell,
    Eye,
    EyeOff,
    FileText,
    Fingerprint,
    Landmark,
    Lock,
    Mail,
    MapPin,
    MessageSquare,
    MoreHorizontal,
    Phone,
    Send,
    Shield,
    ShoppingBag,
    Smartphone,
    StickyNote,
    Trash2,
    Upload,
    UserRound,
    X,
} from 'lucide-react';
import { requestJson } from '../admin-gyms/services/adminGymsApi.js';
import '../../css/admin-user-edit.css';

const asArray = (value) => (Array.isArray(value) ? value : []);
const asString = (value) => (value === null || value === undefined ? '' : String(value));

const readPayload = () => {
    const payloadNode = document.getElementById('admin-user-edit-props');
    if (!payloadNode?.textContent) {
        return {};
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch {
        return {};
    }
};

const fieldErrors = (errors, name) => asArray(errors?.[name]);

const showToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `aue-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.remove(), 4200);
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

const buildInitialFormState = (payload) => {
    const form = payload.form || {};

    return {
        name: asString(form.name),
        first_name: asString(form.first_name),
        last_name: asString(form.last_name),
        email: asString(form.email),
        phone: asString(form.phone),
        date_of_birth: asString(form.date_of_birth),
        gender: asString(form.gender),
        role: asString(form.role),
        gym_id: asString(form.gym_id),
        trainer_id: asString(form.trainer_id),
        address_line_1: asString(form.address_line_1),
        address_line_2: asString(form.address_line_2),
        city: asString(form.city),
        postcode: asString(form.postcode),
        country: asString(form.country),
        emergency_contact_name: asString(form.emergency_contact_name),
        emergency_contact_phone: asString(form.emergency_contact_phone),
        emergency_contact_relationship: asString(form.emergency_contact_relationship),
        preferred_contact_method: asString(form.preferred_contact_method || 'email'),
        transactional_consent: Boolean(form.transactional_consent),
        marketing_consent: Boolean(form.marketing_consent),
        sms_consent: Boolean(form.sms_consent),
        push_consent: Boolean(form.push_consent),
        is_active: Boolean(form.is_active),
        email_verified: Boolean(form.email_verified),
        two_factor_enabled: Boolean(payload.security?.twoFactor),
        notes: asString(form.notes),
        password: '',
        membership_plan_id: asString(form.membership_plan_id),
        membership_status: asString(form.membership_status),
        membership_start_date: asString(form.membership_start_date),
        membership_renewal_date: asString(form.membership_renewal_date),
    };
};

const toBackendPayload = (formState, payload) => {
    const isSoftwareAdmin = formState.role === 'software_admin';
    const data = {
        name: formState.name.trim(),
        first_name: formState.first_name.trim() || null,
        last_name: formState.last_name.trim() || null,
        email: formState.email.trim(),
        phone: formState.phone.trim() || null,
        date_of_birth: formState.date_of_birth || null,
        gender: formState.gender || null,
        role: formState.role,
        gym_id: isSoftwareAdmin ? null : (formState.gym_id || null),
        trainer_id: formState.trainer_id || null,
        address_line_1: formState.address_line_1.trim() || null,
        address_line_2: formState.address_line_2.trim() || null,
        city: formState.city.trim() || null,
        postcode: formState.postcode.trim() || null,
        country: formState.country.trim() || null,
        emergency_contact_name: formState.emergency_contact_name.trim() || null,
        emergency_contact_phone: formState.emergency_contact_phone.trim() || null,
        emergency_contact_relationship: formState.emergency_contact_relationship.trim() || null,
        preferred_contact_method: formState.preferred_contact_method || 'email',
        marketing_consent: formState.marketing_consent,
        sms_consent: formState.sms_consent,
        push_consent: formState.push_consent,
        is_active: formState.is_active,
        two_factor_enabled: formState.two_factor_enabled,
        notes: formState.notes || null,
    };

    // "accepted" validation: only send the transactional flag when it is on.
    if (formState.transactional_consent) {
        data.transactional_consent = true;
    }

    if (formState.email_verified) {
        data.email_verified = true;
    }

    if (formState.password.trim() !== '') {
        data.password = formState.password;
    }

    if (payload.membership?.hasActive) {
        data.membership_plan_id = formState.membership_plan_id || null;
        data.membership_status = formState.membership_status || null;
        data.membership_start_date = formState.membership_start_date || null;
        // The renewal date is shown only. It follows the payment schedule.
    }

    return data;
};

function IconTile({ icon: Icon }) {
    return (
        <span className="aue-icon-tile">
            <Icon size={17} aria-hidden="true" />
        </span>
    );
}

function Card({ title, icon: Icon, action, children, className = '' }) {
    return (
        <section className={`aue-card ${className}`}>
            <header className="aue-card-head">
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

function Pill({ tone = 'blue', children }) {
    return <span className={`aue-pill is-${tone}`}>{children}</span>;
}

function FieldError({ errors, name }) {
    const messages = fieldErrors(errors, name);
    if (messages.length === 0) {
        return null;
    }

    return <small className="aue-error">{messages[0]}</small>;
}

function Field({ errors, label, name, required = false, hint, children, className = '', ...props }) {
    return (
        <label className={`aue-field ${className}`}>
            <span>
                {label}
                {required ? <b aria-hidden="true"> *</b> : null}
            </span>
            {children ?? <input name={name} {...props} />}
            {hint ? <small className="aue-hint">{hint}</small> : null}
            <FieldError errors={errors} name={name} />
        </label>
    );
}

function SelectField({ errors, label, name, options, required = false, hint, className = '', ...props }) {
    return (
        <label className={`aue-field ${className}`}>
            <span>
                {label}
                {required ? <b aria-hidden="true"> *</b> : null}
            </span>
            <select name={name} {...props}>
                {asArray(options).map((option) => (
                    <option value={option.value} key={option.value}>{option.label}</option>
                ))}
            </select>
            {hint ? <small className="aue-hint">{hint}</small> : null}
            <FieldError errors={errors} name={name} />
        </label>
    );
}

function ToggleRow({ icon: Icon, checked, disabled = false, label, description, badge, onChange }) {
    return (
        <div className={disabled ? 'aue-toggle-row is-disabled' : 'aue-toggle-row'}>
            {Icon ? (
                <span className="aue-toggle-icon">
                    <Icon size={15} aria-hidden="true" />
                </span>
            ) : null}
            <span className="aue-toggle-copy">
                <strong>{label}</strong>
                {description ? <small>{description}</small> : null}
            </span>
            {badge ?? (
                <label className="aue-switch-wrap">
                    <input
                        type="checkbox"
                        checked={checked}
                        disabled={disabled}
                        onChange={(event) => onChange?.(event.target.checked)}
                    />
                    <span className="aue-switch" aria-hidden="true" />
                    <em>{checked ? 'On' : 'Off'}</em>
                </label>
            )}
        </div>
    );
}

function MoreActionsMenu({ actions, onAction }) {
    const [open, setOpen] = useState(false);
    const menuRef = useRef(null);

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const onClickOutside = (event) => {
            if (menuRef.current && !menuRef.current.contains(event.target)) {
                setOpen(false);
            }
        };

        document.addEventListener('mousedown', onClickOutside);
        return () => document.removeEventListener('mousedown', onClickOutside);
    }, [open]);

    if (actions.length === 0) {
        return null;
    }

    return (
        <div className="aue-menu" ref={menuRef}>
            <button type="button" className="aue-button" onClick={() => setOpen((current) => !current)} aria-expanded={open}>
                <MoreHorizontal size={15} aria-hidden="true" />
                <span>More Actions</span>
            </button>
            {open ? (
                <div className="aue-menu-list" role="menu">
                    {actions.map((action) => (
                        <button
                            type="button"
                            role="menuitem"
                            key={action.key}
                            onClick={() => {
                                setOpen(false);
                                onAction(action);
                            }}
                        >
                            {action.label}
                        </button>
                    ))}
                </div>
            ) : null}
        </div>
    );
}

function PageHeader({ payload, isDirty, isSaving, onSave, onSendResetLink, moreActions, onMoreAction, sendingReset }) {
    const urls = payload.urls || {};

    return (
        <header className="aue-page-head">
            <div>
                <h1>Edit User</h1>
                <nav className="aue-breadcrumb" aria-label="Breadcrumb">
                    <a href={urls.index || '/admin/users'}>Users</a>
                    <span aria-hidden="true">/</span>
                    <span>Edit User</span>
                </nav>
            </div>
            <div className="aue-page-actions">
                <a className="aue-button" href={urls.show || urls.index || '/admin/users'}>
                    <ArrowLeft size={15} aria-hidden="true" />
                    <span>Back to User</span>
                </a>
                {urls.sendResetLink ? (
                    <button type="button" className="aue-button" onClick={onSendResetLink} disabled={sendingReset}>
                        <Send size={15} aria-hidden="true" />
                        <span>{sendingReset ? 'Sending...' : 'Send Reset Link'}</span>
                    </button>
                ) : null}
                <MoreActionsMenu actions={moreActions} onAction={onMoreAction} />
                <button type="button" className="aue-button aue-button-primary" onClick={onSave} disabled={!isDirty || isSaving}>
                    <Check size={15} aria-hidden="true" />
                    <span>{isSaving ? 'Saving...' : 'Save Changes'}</span>
                </button>
            </div>
        </header>
    );
}

function StatTile({ icon: Icon, value, label }) {
    return (
        <div className="aue-stat-tile">
            <span className="aue-stat-icon">
                <Icon size={16} aria-hidden="true" />
            </span>
            <strong>{value}</strong>
            <small>{label}</small>
        </div>
    );
}

function HeroCard({ payload, photoUrl, onPhotoSelected, uploadingPhoto }) {
    const user = payload.user || {};
    const stats = payload.stats || {};
    const fileRef = useRef(null);
    const canUpload = Boolean(payload.urls?.photo);

    return (
        <section className="aue-card aue-hero">
            <div className="aue-hero-identity">
                <div className="aue-avatar-wrap">
                    {photoUrl ? (
                        <img src={photoUrl} alt="" className="aue-avatar" />
                    ) : (
                        <span className="aue-avatar aue-avatar-initials">{user.initials || 'U'}</span>
                    )}
                    {canUpload ? (
                        <button
                            type="button"
                            className="aue-avatar-camera"
                            onClick={() => fileRef.current?.click()}
                            disabled={uploadingPhoto}
                            aria-label="Change profile photo"
                        >
                            <Camera size={14} aria-hidden="true" />
                        </button>
                    ) : null}
                    <input
                        type="file"
                        accept="image/png,image/jpeg"
                        ref={fileRef}
                        hidden
                        onChange={(event) => {
                            const file = event.target.files?.[0];
                            event.target.value = '';
                            if (file) {
                                onPhotoSelected(file);
                            }
                        }}
                    />
                </div>
                <div className="aue-hero-details">
                    <div className="aue-hero-name">
                        <h2>{user.name}</h2>
                        <Pill tone={user.status?.tone || 'green'}>{user.status?.label || 'Active'}</Pill>
                    </div>
                    <dl className="aue-hero-meta">
                        <div>
                            <dt>Display Name</dt>
                            <dd>{user.name}</dd>
                        </div>
                        <div>
                            <dt>Role</dt>
                            <dd><Pill tone="violet">{user.roleLabel}</Pill></dd>
                        </div>
                        <div>
                            <dt>{user.idLabel || 'Member ID'}</dt>
                            <dd>{user.memberId}</dd>
                        </div>
                        <div>
                            <dt>Assigned Gym</dt>
                            <dd>{user.gymName}</dd>
                        </div>
                        <div>
                            <dt>Email</dt>
                            <dd className="aue-hero-email">
                                {user.email || payload.form?.email}
                                {user.emailVerified ? <Pill tone="green">Verified</Pill> : <Pill tone="amber">Unverified</Pill>}
                            </dd>
                        </div>
                        <div>
                            <dt>Joined On</dt>
                            <dd>{user.joinedAt}{user.joinedAgo ? ` (${user.joinedAgo})` : ''}</dd>
                        </div>
                    </dl>
                </div>
            </div>
            <div className="aue-hero-stats">
                <StatTile icon={CheckCircle2} value={stats.checkIns ?? 0} label="Check-ins" />
                <StatTile icon={Calendar} value={stats.bookings ?? 0} label="Bookings" />
                <StatTile icon={ShoppingBag} value={stats.purchases ?? 0} label="Purchases" />
                <StatTile icon={Landmark} value={stats.totalSpent ?? '£0.00'} label="Total Spent" />
            </div>
        </section>
    );
}

function BasicInformationCard({ formState, setField, errors, options, payload, onPhotoSelected, uploadingPhoto }) {
    const fileRef = useRef(null);
    const canUpload = Boolean(payload.urls?.photo);

    const commsRows = [
        [Mail, 'transactional_consent', 'Essential account emails', 'Security, billing, membership, bookings'],
        [Send, 'marketing_consent', 'Marketing emails', 'Offers, product updates, announcements'],
        [MessageSquare, 'sms_consent', 'SMS updates', 'Receive important updates via SMS'],
        [Bell, 'push_consent', 'Push notifications', 'Receive push notifications in app'],
    ];

    return (
        <Card title="Basic Information" icon={UserRound}>
            <div className="aue-basic-grid">
                <div className="aue-form-grid is-two">
                    <Field errors={errors} label="Display Name" name="name" required className="aue-span-2">
                        <input name="name" value={formState.name} onChange={(event) => setField('name', event.target.value)} required />
                    </Field>
                    <Field errors={errors} label="First Name" name="first_name" required>
                        <input name="first_name" value={formState.first_name} onChange={(event) => setField('first_name', event.target.value)} />
                    </Field>
                    <Field errors={errors} label="Last Name" name="last_name" required>
                        <input name="last_name" value={formState.last_name} onChange={(event) => setField('last_name', event.target.value)} />
                    </Field>
                    <Field errors={errors} label="Email" name="email" required className="aue-span-2">
                        <div className="aue-input-inline">
                            <input name="email" type="email" value={formState.email} onChange={(event) => setField('email', event.target.value)} required />
                            {formState.email_verified ? <Pill tone="green">Verified</Pill> : null}
                        </div>
                    </Field>
                    <Field errors={errors} label="Phone" name="phone">
                        <div className="aue-input-with-icon">
                            <Phone size={15} aria-hidden="true" />
                            <input name="phone" value={formState.phone} onChange={(event) => setField('phone', event.target.value)} />
                        </div>
                    </Field>
                    <Field errors={errors} label="Date of Birth" name="date_of_birth">
                        <input name="date_of_birth" type="date" value={formState.date_of_birth} onChange={(event) => setField('date_of_birth', event.target.value)} />
                    </Field>
                    <SelectField
                        errors={errors}
                        label="Gender"
                        name="gender"
                        value={formState.gender}
                        onChange={(event) => setField('gender', event.target.value)}
                        options={options?.genders}
                    />
                </div>
                <div className="aue-photo-box">
                    <span className="aue-field-label">Profile Photo</span>
                    <button
                        type="button"
                        className="aue-photo-drop"
                        onClick={() => fileRef.current?.click()}
                        disabled={!canUpload || uploadingPhoto}
                    >
                        <Camera size={20} aria-hidden="true" />
                        <strong>{uploadingPhoto ? 'Uploading...' : 'Upload photo'}</strong>
                        <small>JPG, PNG up to 2MB</small>
                        <span className="aue-photo-cta">Choose File</span>
                    </button>
                    <input
                        type="file"
                        accept="image/png,image/jpeg"
                        ref={fileRef}
                        hidden
                        onChange={(event) => {
                            const file = event.target.files?.[0];
                            event.target.value = '';
                            if (file) {
                                onPhotoSelected(file);
                            }
                        }}
                    />
                </div>
            </div>
            <div className="aue-comms">
                <h3>Communication Preferences</h3>
                {commsRows.map(([Icon, key, label, description]) => (
                    <ToggleRow
                        key={key}
                        icon={Icon}
                        checked={Boolean(formState[key])}
                        label={label}
                        description={description}
                        onChange={(checked) => setField(key, checked)}
                    />
                ))}
            </div>
        </Card>
    );
}

function MembershipCard({ formState, setField, errors, options, payload }) {
    const membership = payload.membership || {};
    const isMember = formState.role === 'member';
    const isSoftwareAdmin = formState.role === 'software_admin';
    const trainers = [{ value: '', label: '— Select Trainer —' }, ...asArray(options?.trainers).map((trainer) => ({
        value: String(trainer.id),
        label: trainer.name,
    }))];
    const plans = [{ value: '', label: '— Select Package —' }, ...asArray(options?.plans).map((plan) => ({
        value: String(plan.id),
        label: plan.name,
    }))];

    return (
        <Card title="Membership & Gym Assignment" icon={Dumbbell}>
            <div className="aue-form-grid is-two">
                <SelectField
                    errors={errors}
                    label="Role"
                    name="role"
                    required
                    value={formState.role}
                    disabled={Boolean(payload.user?.isSelf)}
                    hint={payload.user?.isSelf ? 'You cannot change your own role.' : undefined}
                    onChange={(event) => {
                        const role = event.target.value;
                        setField('role', role);
                        if (role === 'software_admin') {
                            setField('gym_id', '');
                            setField('trainer_id', '');
                        }
                    }}
                    options={options?.roles}
                />
                <SelectField
                    errors={errors}
                    label="Assigned Gym"
                    name="gym_id"
                    required
                    value={formState.gym_id}
                    disabled={isSoftwareAdmin}
                    onChange={(event) => setField('gym_id', event.target.value)}
                    options={[
                        { value: '', label: 'No Gym (for Software Admin)' },
                        ...asArray(options?.gyms).map((gym) => ({ value: String(gym.id), label: gym.name })),
                    ]}
                    hint="The gym where this account primarily works out or works."
                />
                {isMember && membership.hasActive ? (
                    <>
                        <SelectField
                            errors={errors}
                            label="Package"
                            name="membership_plan_id"
                            value={formState.membership_plan_id}
                            onChange={(event) => setField('membership_plan_id', event.target.value)}
                            options={plans}
                        />
                        <SelectField
                            errors={errors}
                            label="Status"
                            name="membership_status"
                            value={formState.membership_status}
                            onChange={(event) => setField('membership_status', event.target.value)}
                            options={options?.membershipStatuses}
                            hint={formState.membership_status === 'cancelled'
                                ? 'Saving cancels the membership now and stops its Direct Debit or card payments.'
                                : 'To pause a membership, use the gym\'s membership page.'}
                        />
                        <Field label="Billing Cycle">
                            <input value={membership.billingCycle || 'Not set'} disabled readOnly />
                        </Field>
                        <Field errors={errors} label="Start Date" name="membership_start_date">
                            <input
                                type="date"
                                name="membership_start_date"
                                value={formState.membership_start_date}
                                onChange={(event) => setField('membership_start_date', event.target.value)}
                            />
                        </Field>
                        <Field label="Renewal Date" hint="Follows the payment schedule, so it cannot be changed here.">
                            <input
                                type="date"
                                value={formState.membership_renewal_date}
                                disabled
                                readOnly
                            />
                        </Field>
                    </>
                ) : null}
                {isMember && !membership.hasActive ? (
                    <div className="aue-empty-strip aue-span-2">
                        <ClipboardList size={15} aria-hidden="true" />
                        <span>No active membership. Memberships are managed from the member profile page.</span>
                    </div>
                ) : null}
                {isMember && formState.gym_id !== '' ? (
                    <SelectField
                        errors={errors}
                        label="Trainer (if any)"
                        name="trainer_id"
                        value={formState.trainer_id}
                        onChange={(event) => setField('trainer_id', event.target.value)}
                        options={trainers}
                    />
                ) : null}
            </div>
        </Card>
    );
}

function SecurityCard({ formState, setField, errors, payload, onResetPin, resettingPin, onSendResetLink, sendingReset, onClearFingerprint, clearingFingerprint }) {
    const security = payload.security || {};
    const [showPin, setShowPin] = useState(false);
    const [showPassword, setShowPassword] = useState(false);
    const hasTwoFactor = Boolean(security.twoFactor);

    return (
        <Card title="Security & Access" icon={Shield}>
            <div className="aue-form-grid is-two">
                <div className="aue-field">
                    <span className="aue-field-label">PIN Code</span>
                    <div className="aue-secret-row">
                        <input
                            value={security.pin ? (showPin ? security.pin : '••••') : 'No PIN set'}
                            disabled
                            readOnly
                        />
                        {security.pin ? (
                            <button type="button" className="aue-icon-button" onClick={() => setShowPin((current) => !current)} aria-label={showPin ? 'Hide PIN' : 'Show PIN'}>
                                {showPin ? <EyeOff size={15} aria-hidden="true" /> : <Eye size={15} aria-hidden="true" />}
                            </button>
                        ) : null}
                        {payload.urls?.resetPin ? (
                            <button type="button" className="aue-button is-compact" onClick={onResetPin} disabled={resettingPin}>
                                {resettingPin ? 'Resetting...' : 'Reset PIN'}
                            </button>
                        ) : null}
                    </div>
                </div>
                <div className="aue-field">
                    <span className="aue-field-label">Password</span>
                    <div className="aue-secret-row">
                        <input
                            type={showPassword ? 'text' : 'password'}
                            name="password"
                            value={formState.password}
                            placeholder="••••••••"
                            autoComplete="new-password"
                            onChange={(event) => setField('password', event.target.value)}
                        />
                        <button type="button" className="aue-icon-button" onClick={() => setShowPassword((current) => !current)} aria-label={showPassword ? 'Hide password' : 'Show password'}>
                            {showPassword ? <EyeOff size={15} aria-hidden="true" /> : <Eye size={15} aria-hidden="true" />}
                        </button>
                        {payload.urls?.sendResetLink ? (
                            <button type="button" className="aue-button is-compact" onClick={onSendResetLink} disabled={sendingReset}>
                                {sendingReset ? 'Sending...' : 'Reset Password'}
                            </button>
                        ) : null}
                    </div>
                    <small className="aue-hint">Type a new password to replace it, or send the user a reset link.</small>
                    <FieldError errors={errors} name="password" />
                </div>
            </div>
            <div className="aue-security-toggles">
                <ToggleRow
                    icon={Lock}
                    checked={formState.two_factor_enabled}
                    disabled={!hasTwoFactor}
                    label="Two-Factor Authentication"
                    description={hasTwoFactor
                        ? 'Enabled by the user. Switch off to revoke their enrolment.'
                        : 'Not enrolled. Users enable 2FA from their own account settings.'}
                    onChange={(checked) => setField('two_factor_enabled', checked)}
                />
                <ToggleRow
                    icon={Fingerprint}
                    label="Fingerprint / Biometric"
                    description={security.biometricEnrolled
                        ? `Enrolled for kiosk check-in${security.biometricEnrolledAt ? ` on ${security.biometricEnrolledAt}` : ''}`
                        : 'Not enrolled for kiosk check-in'}
                    badge={(
                        <span className="aue-toggle-end">
                            <Pill tone={security.biometricEnrolled ? 'green' : 'gray'}>
                                {security.biometricEnrolled ? 'Enrolled' : 'Not enrolled'}
                            </Pill>
                            {security.biometricEnrolled && payload.urls?.fingerprintDelete ? (
                                <button type="button" className="aue-button is-compact" onClick={onClearFingerprint} disabled={clearingFingerprint}>
                                    {clearingFingerprint ? 'Clearing...' : 'Clear'}
                                </button>
                            ) : null}
                        </span>
                    )}
                />
                <ToggleRow
                    icon={Smartphone}
                    label="Kiosk Check-in Eligible"
                    description="Members with a gym and an active PIN can check in via kiosk."
                    badge={(
                        <Pill tone={security.kioskEligible ? 'green' : 'gray'}>
                            {security.kioskEligible ? 'Eligible' : 'Not eligible'}
                        </Pill>
                    )}
                />
            </div>
            <dl className="aue-meta-row">
                <div>
                    <dt>Last Login</dt>
                    <dd>{security.lastLogin || 'Never'}</dd>
                </div>
                <div>
                    <dt>Failed Login Attempts (30d)</dt>
                    <dd>{security.failedLoginAttempts ?? 0}</dd>
                </div>
                {security.activeDevices !== null && security.activeDevices !== undefined ? (
                    <div>
                        <dt>Active Sessions</dt>
                        <dd>{security.activeDevices}</dd>
                    </div>
                ) : null}
            </dl>
        </Card>
    );
}

function ContactCard({ formState, setField, errors, options }) {
    return (
        <Card title="Contact & Address" icon={MapPin}>
            <div className="aue-form-grid is-two">
                <Field errors={errors} label="Address Line 1" name="address_line_1">
                    <input name="address_line_1" value={formState.address_line_1} onChange={(event) => setField('address_line_1', event.target.value)} />
                </Field>
                <Field errors={errors} label="Address Line 2" name="address_line_2">
                    <input name="address_line_2" value={formState.address_line_2} onChange={(event) => setField('address_line_2', event.target.value)} />
                </Field>
                <Field errors={errors} label="City" name="city">
                    <input name="city" value={formState.city} onChange={(event) => setField('city', event.target.value)} />
                </Field>
                <Field errors={errors} label="Postcode" name="postcode">
                    <input name="postcode" value={formState.postcode} onChange={(event) => setField('postcode', event.target.value)} />
                </Field>
                <Field errors={errors} label="Country" name="country" className="aue-span-2">
                    <input name="country" value={formState.country} onChange={(event) => setField('country', event.target.value)} />
                </Field>
            </div>
            <div className="aue-subsection">
                <h3>Emergency Contact</h3>
                <div className="aue-form-grid is-three">
                    <Field errors={errors} label="Contact Name" name="emergency_contact_name">
                        <input name="emergency_contact_name" value={formState.emergency_contact_name} onChange={(event) => setField('emergency_contact_name', event.target.value)} />
                    </Field>
                    <Field errors={errors} label="Phone" name="emergency_contact_phone">
                        <input name="emergency_contact_phone" value={formState.emergency_contact_phone} onChange={(event) => setField('emergency_contact_phone', event.target.value)} />
                    </Field>
                    <Field errors={errors} label="Relationship" name="emergency_contact_relationship">
                        <input name="emergency_contact_relationship" value={formState.emergency_contact_relationship} onChange={(event) => setField('emergency_contact_relationship', event.target.value)} />
                    </Field>
                </div>
            </div>
            <SelectField
                errors={errors}
                label="Preferred Contact Method"
                name="preferred_contact_method"
                value={formState.preferred_contact_method}
                onChange={(event) => setField('preferred_contact_method', event.target.value)}
                options={options?.contactMethods}
                className="aue-contact-method"
            />
        </Card>
    );
}

function AccountStatusCard({ formState, setField, payload }) {
    const user = payload.user || {};
    const audit = payload.audit || {};

    return (
        <Card title="Account Status" icon={BadgeCheck}>
            <div className="aue-security-toggles">
                <ToggleRow
                    checked={formState.is_active}
                    disabled={user.isSelf && formState.is_active}
                    label="Account is active"
                    description={user.isSelf
                        ? 'You cannot deactivate your own account.'
                        : 'An inactive account cannot log in or access the system.'}
                    onChange={(checked) => setField('is_active', checked)}
                />
                <ToggleRow
                    checked={formState.email_verified}
                    disabled={user.emailVerified}
                    label="Email is verified"
                    description={user.emailVerified
                        ? `Verified on ${user.emailVerifiedAt}`
                        : 'Switch on to mark this email address as verified.'}
                    onChange={(checked) => setField('email_verified', checked)}
                />
            </div>
            <dl className="aue-meta-row is-grid">
                <div>
                    <dt>Created On</dt>
                    <dd>{audit.createdOn || '—'}</dd>
                </div>
                <div>
                    <dt>Updated On</dt>
                    <dd>{audit.updatedOn || '—'}</dd>
                </div>
                {audit.lastEditedBy ? (
                    <div>
                        <dt>Last Edited By</dt>
                        <dd>{audit.lastEditedBy}</dd>
                    </div>
                ) : null}
                {audit.ipAddress ? (
                    <div>
                        <dt>IP Address</dt>
                        <dd>{audit.ipAddress}</dd>
                    </div>
                ) : null}
            </dl>
        </Card>
    );
}

function ActivityCard({ payload }) {
    const activity = payload.activity || {};
    const stats = payload.stats || {};
    const audit = payload.audit || {};
    const [tab, setTab] = useState('overview');

    const overviewRows = [
        activity.lastCheckIn ? {
            icon: CheckCircle2,
            label: 'Last Check-in',
            time: activity.lastCheckIn.time,
            detail: activity.lastCheckIn.detail,
            end: <Pill tone={activity.lastCheckIn.tone}>{activity.lastCheckIn.toneLabel}</Pill>,
        } : null,
        activity.upcomingBooking ? {
            icon: CalendarCheck,
            label: 'Upcoming Booking',
            time: activity.upcomingBooking.time,
            detail: activity.upcomingBooking.detail,
        } : null,
        activity.recentPurchase ? {
            icon: ShoppingBag,
            label: 'Recent Purchase',
            time: activity.recentPurchase.time,
            detail: activity.recentPurchase.detail,
            end: <strong className="aue-amount">{activity.recentPurchase.amount}</strong>,
        } : null,
    ].filter(Boolean);

    const listForTab = tab === 'bookings' ? asArray(activity.bookings) : asArray(activity.purchases);

    return (
        <Card
            title="Activity & Audit"
            icon={Activity}
            action={(
                <div className="aue-tabs" role="tablist">
                    {[['overview', 'Overview'], ['bookings', 'Bookings'], ['purchases', 'Purchases']].map(([id, label]) => (
                        <button
                            type="button"
                            role="tab"
                            key={id}
                            aria-selected={tab === id}
                            className={tab === id ? 'is-active' : ''}
                            onClick={() => setTab(id)}
                        >
                            {label}
                        </button>
                    ))}
                </div>
            )}
        >
            {tab === 'overview' ? (
                <>
                    {overviewRows.length === 0 ? (
                        <p className="aue-empty-copy">No activity recorded for this account yet.</p>
                    ) : (
                        <ul className="aue-activity-list">
                            {overviewRows.map((row) => (
                                <li key={row.label}>
                                    <span className="aue-activity-icon"><row.icon size={15} aria-hidden="true" /></span>
                                    <span className="aue-activity-copy">
                                        <strong>{row.label}</strong>
                                        <small>{row.time}{row.detail ? ` — ${row.detail}` : ''}</small>
                                    </span>
                                    {row.end ?? null}
                                </li>
                            ))}
                        </ul>
                    )}
                    <dl className="aue-meta-row is-grid">
                        <div>
                            <dt>Total Visits</dt>
                            <dd>{stats.checkIns ?? 0} check-ins</dd>
                        </div>
                        <div>
                            <dt>Total Bookings</dt>
                            <dd>{stats.bookings ?? 0} bookings</dd>
                        </div>
                        <div>
                            <dt>Total Spent</dt>
                            <dd>{stats.totalSpent ?? '£0.00'}</dd>
                        </div>
                        {audit.lastEditedOn ? (
                            <div>
                                <dt>Last Audit Entry</dt>
                                <dd>{audit.lastEditedOn}</dd>
                            </div>
                        ) : null}
                    </dl>
                </>
            ) : (
                listForTab.length === 0 ? (
                    <p className="aue-empty-copy">
                        {tab === 'bookings' ? 'No bookings recorded for this account.' : 'No purchases recorded for this account.'}
                    </p>
                ) : (
                    <ul className="aue-activity-list">
                        {listForTab.map((item) => (
                            <li key={item.id}>
                                <span className="aue-activity-icon">
                                    {tab === 'bookings'
                                        ? <CalendarCheck size={15} aria-hidden="true" />
                                        : <CreditCard size={15} aria-hidden="true" />}
                                </span>
                                <span className="aue-activity-copy">
                                    <strong>{item.title}</strong>
                                    <small>{item.time}{item.status ? ` — ${item.status}` : ''}</small>
                                </span>
                                {item.amount ? <strong className="aue-amount">{item.amount}</strong> : null}
                            </li>
                        ))}
                    </ul>
                )
            )}
        </Card>
    );
}

function AdminNotesCard({ formState, setField, errors }) {
    const max = 500;

    return (
        <Card title="Admin Notes" icon={StickyNote}>
            <textarea
                className="aue-notes"
                rows="4"
                maxLength={max}
                value={formState.notes}
                onChange={(event) => setField('notes', event.target.value)}
                placeholder="Notes about this account, visible to staff and admins only."
            />
            <div className="aue-notes-foot">
                <small>Only visible to staff and admins.</small>
                <small>{formState.notes.length} / {max}</small>
            </div>
            <FieldError errors={errors} name="notes" />
        </Card>
    );
}

function DocumentsCard({ documents, types, uploadUrl, csrf, onUploaded, onDelete }) {
    const fileRef = useRef(null);
    const [pendingFile, setPendingFile] = useState(null);
    const [pendingName, setPendingName] = useState('');
    const [pendingType, setPendingType] = useState('identity');
    const [uploading, setUploading] = useState(false);

    const resetPending = () => {
        setPendingFile(null);
        setPendingName('');
        setPendingType('identity');
    };

    const upload = async () => {
        if (!pendingFile || !uploadUrl) {
            return;
        }

        setUploading(true);
        try {
            const body = new FormData();
            body.append('document', pendingFile);
            body.append('type', pendingType);
            if (pendingName.trim() !== '') {
                body.append('name', pendingName.trim());
            }

            const response = await window.fetch(new URL(uploadUrl, window.location.origin).toString(), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': csrf || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
                },
                body,
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok || data?.success === false) {
                throw new Error(data?.message || Object.values(data?.errors || {}).flat()[0] || 'Document could not be uploaded.');
            }

            onUploaded(data.document);
            resetPending();
            showToast(data?.message || 'Document uploaded.');
        } catch (error) {
            showToast(error?.message || 'Document could not be uploaded.', 'error');
        } finally {
            setUploading(false);
        }
    };

    return (
        <Card
            title="Documents / Attachments"
            icon={FileText}
            action={uploadUrl ? (
                <button type="button" className="aue-button is-compact" onClick={() => fileRef.current?.click()} disabled={uploading || Boolean(pendingFile)}>
                    <Upload size={14} aria-hidden="true" />
                    <span>Upload Document</span>
                </button>
            ) : null}
        >
            <input
                type="file"
                accept=".pdf,.jpg,.jpeg,.png,.doc,.docx"
                ref={fileRef}
                hidden
                onChange={(event) => {
                    const file = event.target.files?.[0];
                    event.target.value = '';
                    if (!file) {
                        return;
                    }
                    if (file.size > 10 * 1024 * 1024) {
                        showToast('Documents must be 10MB or smaller.', 'error');
                        return;
                    }
                    setPendingFile(file);
                    setPendingName(file.name.replace(/\.[^.]+$/, ''));
                }}
            />
            {pendingFile ? (
                <div className="aue-doc-pending">
                    <div className="aue-form-grid is-two">
                        <Field label="Document Name">
                            <input value={pendingName} onChange={(event) => setPendingName(event.target.value)} maxLength={255} />
                        </Field>
                        <SelectField
                            label="Type"
                            name="document_type"
                            value={pendingType}
                            onChange={(event) => setPendingType(event.target.value)}
                            options={types}
                        />
                    </div>
                    <div className="aue-doc-pending-actions">
                        <small>{pendingFile.name}</small>
                        <div>
                            <button type="button" className="aue-button is-compact" onClick={resetPending} disabled={uploading}>Cancel</button>
                            <button type="button" className="aue-button aue-button-primary is-compact" onClick={() => void upload()} disabled={uploading}>
                                {uploading ? 'Uploading...' : 'Upload'}
                            </button>
                        </div>
                    </div>
                </div>
            ) : null}
            {documents.length === 0 && !pendingFile ? (
                <p className="aue-empty-copy">No documents on file. Upload ID proof, waivers, or medical certificates.</p>
            ) : null}
            {documents.length > 0 ? (
                <div className="aue-doc-table" role="table" aria-label="Documents">
                    <div className="aue-doc-row is-head" role="row">
                        <span role="columnheader">Document Name</span>
                        <span role="columnheader">Type</span>
                        <span role="columnheader">Uploaded On</span>
                        <span role="columnheader" className="aue-doc-actions">Actions</span>
                    </div>
                    {documents.map((document) => (
                        <div className="aue-doc-row" role="row" key={document.id}>
                            <span role="cell" className="aue-doc-name">
                                <FileText size={14} aria-hidden="true" />
                                <span>{document.name}</span>
                            </span>
                            <span role="cell">{document.typeLabel}</span>
                            <span role="cell">{document.uploadedOn}{document.size ? ` · ${document.size}` : ''}</span>
                            <span role="cell" className="aue-doc-actions">
                                <a className="aue-icon-button is-small" href={document.downloadUrl} aria-label={`Download ${document.name}`}>
                                    <Download size={14} aria-hidden="true" />
                                </a>
                                {document.deleteUrl ? (
                                    <button type="button" className="aue-icon-button is-small is-danger" onClick={() => onDelete(document)} aria-label={`Delete ${document.name}`}>
                                        <Trash2 size={14} aria-hidden="true" />
                                    </button>
                                ) : null}
                            </span>
                        </div>
                    ))}
                </div>
            ) : null}
        </Card>
    );
}

function FooterBar({ payload, isDirty, isSaving, onCancel, onDelete, onSave, onSaveAndView }) {
    return (
        <div className="aue-footer">
            {payload.user?.canDelete ? (
                <button type="button" className="aue-delete-button" onClick={onDelete}>
                    <Trash2 size={15} aria-hidden="true" />
                    <span>Delete User</span>
                </button>
            ) : <span />}
            <div className="aue-footer-actions">
                <button type="button" className="aue-button" onClick={onCancel}>Cancel</button>
                <button type="button" className="aue-button" onClick={onSave} disabled={!isDirty || isSaving}>
                    <Check size={15} aria-hidden="true" />
                    <span>{isSaving ? 'Saving...' : 'Save Changes'}</span>
                </button>
                <button type="button" className="aue-button aue-button-primary" onClick={onSaveAndView} disabled={isSaving}>
                    <Eye size={15} aria-hidden="true" />
                    <span>Save &amp; View User</span>
                </button>
            </div>
        </div>
    );
}

function ConfirmDialog({ dialog, loading, onCancel, onConfirm }) {
    useEffect(() => {
        if (!dialog) {
            return undefined;
        }

        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                onCancel();
            }
        };

        document.addEventListener('keydown', onKeyDown);
        return () => document.removeEventListener('keydown', onKeyDown);
    }, [dialog, onCancel]);

    if (!dialog) {
        return null;
    }

    return (
        <div className="aue-dialog-backdrop" role="presentation">
            <section className="aue-dialog" role="dialog" aria-modal="true" aria-labelledby="aue-dialog-title">
                <header>
                    <h2 id="aue-dialog-title">{dialog.title}</h2>
                    <button type="button" aria-label="Close dialog" onClick={onCancel}>
                        <X size={18} aria-hidden="true" />
                    </button>
                </header>
                <p>{dialog.message}</p>
                <footer>
                    <button type="button" className="aue-button" onClick={onCancel} disabled={loading}>Cancel</button>
                    <button
                        type="button"
                        className={dialog.tone === 'danger' ? 'aue-delete-button' : 'aue-button aue-button-primary'}
                        onClick={onConfirm}
                        disabled={loading}
                    >
                        {loading ? 'Working...' : dialog.confirmLabel}
                    </button>
                </footer>
            </section>
        </div>
    );
}

function RemoteNotice({ payload }) {
    const user = payload.user || {};
    if (!user.isRemote && !user.trashed) {
        return null;
    }

    return (
        <div className="aue-alert" role="status">
            <Shield size={15} aria-hidden="true" />
            <span>
                {user.isRemote
                    ? 'This account is hosted on another node. Fields are read-only — manage it from the gym page.'
                    : 'This account is deleted. Restore it before making changes.'}
            </span>
        </div>
    );
}

function AdminUserEditPage({ payload = {} }) {
    const urls = payload.urls || {};
    const options = payload.options || {};
    const canEdit = payload.user?.canEdit !== false;

    const [formState, setFormState] = useState(() => buildInitialFormState(payload));
    const [initialState, setInitialState] = useState(() => buildInitialFormState(payload));
    const [errors, setErrors] = useState({});
    const [isSaving, setIsSaving] = useState(false);
    const [sendingReset, setSendingReset] = useState(false);
    const [resettingPin, setResettingPin] = useState(false);
    const [clearingFingerprint, setClearingFingerprint] = useState(false);
    const [uploadingPhoto, setUploadingPhoto] = useState(false);
    const [photoUrl, setPhotoUrl] = useState(payload.user?.photoUrl || null);
    const [documents, setDocuments] = useState(() => asArray(payload.documents?.items));
    const [dialog, setDialog] = useState(null);
    const [dialogLoading, setDialogLoading] = useState(false);

    const isDirty = useMemo(
        () => serialiseForCompare(formState) !== serialiseForCompare(initialState),
        [formState, initialState],
    );

    const setField = (name, value) => {
        setFormState((current) => ({ ...current, [name]: value }));
        setErrors((current) => ({ ...current, [name]: [] }));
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

    const save = async ({ redirectAfter = false } = {}) => {
        if (!canEdit || !urls.update) {
            showToast('This account cannot be edited from this node.', 'error');
            return false;
        }

        setIsSaving(true);
        try {
            const response = await requestJson(urls.update, {
                method: 'PUT',
                data: toBackendPayload(formState, payload),
            });
            setInitialState({ ...formState, password: '' });
            setFormState((current) => ({ ...current, password: '' }));
            setErrors({});
            showToast(response?.message || 'User updated successfully.');
            if (redirectAfter) {
                window.location.assign(response?.redirectUrl || urls.show || urls.index);
            }
            return true;
        } catch (error) {
            setErrors(error?.errors || {});
            showToast(error?.message || 'User could not be saved.', 'error');
            return false;
        } finally {
            setIsSaving(false);
        }
    };

    const sendResetLink = async () => {
        if (!urls.sendResetLink) {
            return;
        }

        setSendingReset(true);
        try {
            const response = await requestJson(urls.sendResetLink, { method: 'POST' });
            showToast(response?.message || 'Password reset link sent.');
        } catch (error) {
            showToast(error?.message || 'Reset link could not be sent.', 'error');
        } finally {
            setSendingReset(false);
        }
    };

    const resetPin = () => {
        setDialog({
            key: 'reset-pin',
            title: 'Reset PIN',
            message: 'Generate a new PIN for this member? The old PIN stops working immediately.',
            confirmLabel: 'Reset PIN',
            action: async () => {
                setResettingPin(true);
                try {
                    const response = await requestJson(urls.resetPin, { method: 'POST' });
                    showToast(response?.pin ? `New PIN generated: ${response.pin}` : (response?.message || 'PIN reset.'));
                    window.setTimeout(() => window.location.reload(), 1200);
                } catch (error) {
                    showToast(error?.message || 'PIN could not be reset.', 'error');
                } finally {
                    setResettingPin(false);
                }
            },
        });
    };

    const clearFingerprint = () => {
        setDialog({
            key: 'clear-fingerprint',
            title: 'Clear Fingerprint Enrollment',
            message: 'Clear fingerprint enrollment for this user? They will no longer be able to check in with biometrics.',
            confirmLabel: 'Clear Enrollment',
            tone: 'danger',
            action: async () => {
                setClearingFingerprint(true);
                try {
                    await requestJson(urls.fingerprintDelete, { method: 'DELETE' });
                    showToast('Fingerprint enrollment cleared.');
                    window.setTimeout(() => window.location.reload(), 900);
                } catch (error) {
                    showToast(error?.message || 'Enrollment could not be cleared.', 'error');
                } finally {
                    setClearingFingerprint(false);
                }
            },
        });
    };

    const uploadPhoto = async (file) => {
        if (!urls.photo) {
            return;
        }

        if (file.size > 2 * 1024 * 1024) {
            showToast('Photo must be 2MB or smaller.', 'error');
            return;
        }

        setUploadingPhoto(true);
        try {
            const body = new FormData();
            body.append('photo', file);
            const response = await window.fetch(new URL(urls.photo, window.location.origin).toString(), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': payload.csrf || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
                },
                body,
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok || data?.success === false) {
                throw new Error(data?.message || Object.values(data?.errors || {}).flat()[0] || 'Photo could not be uploaded.');
            }
            if (data?.photoUrl) {
                setPhotoUrl(data.photoUrl);
            }
            showToast(data?.message || 'Profile photo updated.');
        } catch (error) {
            showToast(error?.message || 'Photo could not be uploaded.', 'error');
        } finally {
            setUploadingPhoto(false);
        }
    };

    const deleteDocument = (document) => {
        setDialog({
            key: `delete-document-${document.id}`,
            title: 'Delete Document',
            message: `Delete "${document.name}"? The file is removed permanently.`,
            confirmLabel: 'Delete Document',
            tone: 'danger',
            action: async () => {
                try {
                    await requestJson(document.deleteUrl, { method: 'DELETE' });
                    setDocuments((current) => current.filter((item) => item.id !== document.id));
                    showToast('Document deleted.');
                } catch (error) {
                    showToast(error?.message || 'Document could not be deleted.', 'error');
                }
            },
        });
    };

    const deleteUser = () => {
        setDialog({
            key: 'delete',
            title: 'Delete User',
            message: 'Delete this user? Their memberships end and their payments stop. The account can be restored later, but its memberships cannot.',
            confirmLabel: 'Delete User',
            tone: 'danger',
            action: async () => {
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = urls.destroy;
                form.innerHTML = `
                    <input type="hidden" name="_token" value="${payload.csrf || ''}">
                    <input type="hidden" name="_method" value="DELETE">
                `;
                document.body.appendChild(form);
                form.submit();
            },
        });
    };

    const moreActions = [
        urls.sendWelcome ? { key: 'send-welcome', label: 'Send Welcome Email', url: urls.sendWelcome, method: 'POST', confirmMessage: 'Email this member a new temporary password and PIN? Their current password and PIN stop working.' } : null,
        urls.accountAction && !payload.user?.emailVerified ? { key: 'verify-email', label: 'Mark Email Verified', url: urls.accountAction, method: 'POST', data: { action: 'verify_email' }, reload: true } : null,
        urls.accountAction && payload.form?.is_active && !payload.user?.isSelf ? { key: 'deactivate', label: 'Deactivate Account', url: urls.accountAction, method: 'POST', data: { action: 'deactivate' }, reload: true, confirmMessage: 'Deactivate this account? The user cannot log in until it is activated again.' } : null,
        urls.accountAction && !payload.form?.is_active ? { key: 'activate', label: 'Activate Account', url: urls.accountAction, method: 'POST', data: { action: 'activate' }, reload: true } : null,
        urls.gymView ? { key: 'view-gym', label: 'View Gym Details', href: urls.gymView } : null,
    ].filter(Boolean);

    const runMoreAction = (action) => {
        if (action.href) {
            window.location.assign(action.href);
            return;
        }

        const perform = async () => {
            try {
                const response = await requestJson(action.url, { method: action.method || 'POST', data: action.data });
                showToast(response?.pin ? `${response.message || 'Done.'} PIN: ${response.pin}` : (response?.message || 'Done.'));
                if (action.reload) {
                    window.setTimeout(() => window.location.reload(), 900);
                }
            } catch (error) {
                showToast(error?.message || 'Action failed.', 'error');
            }
        };

        if (action.confirmMessage) {
            setDialog({
                key: action.key,
                title: action.label,
                message: action.confirmMessage,
                confirmLabel: action.label,
                action: perform,
            });
            return;
        }

        void perform();
    };

    const cancelEdit = () => {
        if (!isDirty) {
            window.location.assign(urls.show || urls.index || '/admin/users');
            return;
        }

        setDialog({
            key: 'discard',
            title: 'Discard Changes',
            message: 'You have unsaved changes. Discard them and leave this page?',
            confirmLabel: 'Discard Changes',
            action: () => {
                window.location.assign(urls.show || urls.index || '/admin/users');
            },
        });
    };

    const confirmDialog = async () => {
        if (!dialog?.action) {
            setDialog(null);
            return;
        }

        setDialogLoading(true);
        try {
            await dialog.action();
        } finally {
            setDialogLoading(false);
            setDialog(null);
        }
    };

    return (
        <div className={canEdit ? 'admin-user-edit-react' : 'admin-user-edit-react is-readonly'}>
            <PageHeader
                payload={payload}
                isDirty={isDirty}
                isSaving={isSaving}
                onSave={() => void save()}
                onSendResetLink={() => void sendResetLink()}
                sendingReset={sendingReset}
                moreActions={moreActions}
                onMoreAction={runMoreAction}
            />
            <RemoteNotice payload={payload} />
            <HeroCard
                payload={payload}
                photoUrl={photoUrl}
                onPhotoSelected={(file) => void uploadPhoto(file)}
                uploadingPhoto={uploadingPhoto}
            />
            <div className="aue-grid">
                <div className="aue-col">
                    <BasicInformationCard
                        formState={formState}
                        setField={setField}
                        errors={errors}
                        options={options}
                        payload={payload}
                        onPhotoSelected={(file) => void uploadPhoto(file)}
                        uploadingPhoto={uploadingPhoto}
                    />
                    <SecurityCard
                        formState={formState}
                        setField={setField}
                        errors={errors}
                        payload={payload}
                        onResetPin={resetPin}
                        resettingPin={resettingPin}
                        onSendResetLink={() => void sendResetLink()}
                        sendingReset={sendingReset}
                        onClearFingerprint={clearFingerprint}
                        clearingFingerprint={clearingFingerprint}
                    />
                    <AccountStatusCard formState={formState} setField={setField} payload={payload} />
                    <AdminNotesCard formState={formState} setField={setField} errors={errors} />
                </div>
                <div className="aue-col">
                    <MembershipCard
                        formState={formState}
                        setField={setField}
                        errors={errors}
                        options={options}
                        payload={payload}
                    />
                    <ContactCard formState={formState} setField={setField} errors={errors} options={options} />
                    <ActivityCard payload={payload} />
                    <DocumentsCard
                        documents={documents}
                        types={asArray(payload.documents?.types)}
                        uploadUrl={payload.documents?.uploadUrl}
                        csrf={payload.csrf}
                        onUploaded={(document) => {
                            if (document) {
                                setDocuments((current) => [document, ...current]);
                            }
                        }}
                        onDelete={deleteDocument}
                    />
                </div>
            </div>
            <FooterBar
                payload={payload}
                isDirty={isDirty}
                isSaving={isSaving}
                onCancel={cancelEdit}
                onDelete={deleteUser}
                onSave={() => void save()}
                onSaveAndView={() => void (isDirty ? save({ redirectAfter: true }) : window.location.assign(urls.show || urls.index))}
            />
            <ConfirmDialog
                dialog={dialog}
                loading={dialogLoading}
                onCancel={() => {
                    setDialog(null);
                    setDialogLoading(false);
                }}
                onConfirm={() => void confirmDialog()}
            />
        </div>
    );
}

export const mountAdminUserEdit = (mountNode = document.getElementById('admin-user-edit-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<AdminUserEditPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminUserEdit());
} else {
    mountAdminUserEdit();
}
