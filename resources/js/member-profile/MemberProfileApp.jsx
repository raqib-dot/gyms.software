import React, { useCallback, useEffect, useRef, useState } from 'react';
import Sidebar from '../member-dashboard/components/Sidebar';
import Topbar from '../member-dashboard/components/Topbar';
import Icon from '../member-dashboard/icons';

function PanelTitle({ icon, children }) {
    return (
        <h2 className="mpd-card-title">
            <span className="mpd-card-title-icon"><Icon name={icon} size={16} /></span>
            {children}
        </h2>
    );
}

function Field({ id, label, error, children }) {
    return (
        <div className={`mpp-field${error ? ' has-error' : ''}`}>
            <label htmlFor={id}>{label}</label>
            {children}
            {error && <span className="mpp-field-error">{error}</span>}
        </div>
    );
}

function firstErrors(errors) {
    const map = {};
    Object.entries(errors ?? {}).forEach(([key, messages]) => {
        map[key] = Array.isArray(messages) ? messages[0] : String(messages);
    });
    return map;
}

function OverviewPanel({ payload, api, busy }) {
    const { overview, t } = payload;
    const fileRef = useRef(null);
    const [uploading, setUploading] = useState(false);
    const [photoError, setPhotoError] = useState(null);

    const uploadPhoto = async (event) => {
        const file = event.target.files?.[0];
        event.target.value = '';
        if (!file || !overview.photo.endpoint) {
            return;
        }

        // A normal phone photo is often over the limit. Say so straight away
        // instead of uploading megabytes only to be refused.
        const maxKb = Number(overview.photo.max_kb) || 0;
        if (maxKb > 0 && file.size > maxKb * 1024) {
            setPhotoError(overview.photo.too_large ?? t.something_went_wrong);

            return;
        }

        const form = new FormData();
        form.append('photo', file);
        setPhotoError(null);
        setUploading(true);
        const result = await api(overview.photo.endpoint, 'POST', form);
        setUploading(false);

        // api() leaves a refused field for the form to show, and this panel
        // used to show nothing, so the upload failed in silence.
        if (!result.ok) {
            const errors = firstErrors(result.data?.errors);
            const message = errors.photo ?? Object.values(errors)[0] ?? null;
            if (message) {
                setPhotoError(message);
            } else if (result.status === 413) {
                setPhotoError(overview.photo.too_large ?? t.something_went_wrong);
            }
        }
    };

    return (
        <section className="mpd-card" data-testid="member-profile-overview">
            <div className="mpd-card-head">
                <PanelTitle icon="user">{overview.title}</PanelTitle>
            </div>

            <div className="mpp-identity">
                <div className="mpp-avatar">
                    {overview.photo_url
                        ? <img src={overview.photo_url} alt="" />
                        : <span>{payload.member.initials}</span>}
                </div>
                <div className="mpp-identity-copy">
                    <strong>{overview.name}</strong>
                    <span className={`mpd-pill ${overview.status.ok ? 'is-active' : 'is-inactive'}`}>{overview.status.label}</span>
                </div>
            </div>

            <div className="mpp-overview-rows">
                {overview.rows.map((row) => (
                    <div className="mpp-overview-row" key={row.key}>
                        <span className="mpp-row-icon"><Icon name={row.icon} size={16} /></span>
                        <span className="mpp-row-label">{row.label}</span>
                        <strong className="mpp-row-value">{row.value}</strong>
                    </div>
                ))}
            </div>

            <div className="mpp-actions">
                {overview.photo.endpoint && (
                    <>
                        <input ref={fileRef} type="file" accept="image/jpeg,image/png,image/webp" onChange={uploadPhoto} hidden />
                        <button
                            type="button"
                            className="mpp-btn"
                            onClick={() => fileRef.current?.click()}
                            disabled={uploading || busy}
                            data-testid="member-profile-change-photo"
                        >
                            <Icon name="camera" size={16} />
                            {uploading ? t.uploading : overview.photo.button}
                        </button>
                    </>
                )}
                {overview.card_href && (
                    <a className="mpp-btn" href={overview.card_href}>
                        <Icon name="card" size={16} />
                        {overview.card_label}
                    </a>
                )}
            </div>
            {photoError && (
                <p className="mpp-field-error" role="alert" data-testid="member-profile-photo-error">{photoError}</p>
            )}
            <p className="mpd-muted mpp-hint">{overview.photo.hint}</p>
        </section>
    );
}

function DetailsPanel({ payload, api, busy }) {
    const { details, t } = payload;
    // Every save on this page sends back the whole profile. Copying it into
    // this form each time wiped out edits the member had typed here but not
    // saved yet, whenever another panel saved. The form now only takes the
    // server's values after its own save.
    const [fields, setFields] = useState(details.fields);
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);

    const set = (key) => (event) => setFields((value) => ({ ...value, [key]: event.target.value }));

    const save = async (event) => {
        event.preventDefault();
        setSaving(true);
        const result = await api(details.endpoint, 'PUT', {
            ...fields,
            gender: fields.gender || null,
            date_of_birth: fields.date_of_birth || null,
        });
        setSaving(false);
        setErrors(result.ok ? {} : firstErrors(result.data?.errors));
        if (result.ok && result.data?.payload?.details?.fields) {
            setFields(result.data.payload.details.fields);
        }
    };

    return (
        <section className="mpd-card" data-testid="member-profile-details">
            <div className="mpd-card-head">
                <PanelTitle icon="pencil">{details.title}</PanelTitle>
            </div>

            <form className="mpp-form" onSubmit={save} data-testid="member-profile-details-form">
                <div className="mpp-form-grid">
                    <Field id="mpp-first-name" label={t.first_name} error={errors.first_name}>
                        <input id="mpp-first-name" type="text" value={fields.first_name ?? ''} onChange={set('first_name')} required />
                    </Field>
                    <Field id="mpp-last-name" label={t.last_name} error={errors.last_name}>
                        <input id="mpp-last-name" type="text" value={fields.last_name ?? ''} onChange={set('last_name')} required />
                    </Field>
                    <Field id="mpp-dob" label={t.date_of_birth} error={errors.date_of_birth}>
                        <input id="mpp-dob" type="date" value={fields.date_of_birth ?? ''} onChange={set('date_of_birth')} />
                    </Field>
                    <Field id="mpp-gender" label={t.gender} error={errors.gender}>
                        <select id="mpp-gender" value={fields.gender ?? ''} onChange={set('gender')}>
                            {details.gender_options.map((option) => (
                                <option key={option.value} value={option.value}>{option.label}</option>
                            ))}
                        </select>
                    </Field>
                    <Field id="mpp-address-1" label={t.address_line_1} error={errors.address_line_1}>
                        <input id="mpp-address-1" type="text" value={fields.address_line_1 ?? ''} onChange={set('address_line_1')} />
                    </Field>
                    <Field id="mpp-address-2" label={t.address_line_2} error={errors.address_line_2}>
                        <input id="mpp-address-2" type="text" value={fields.address_line_2 ?? ''} onChange={set('address_line_2')} />
                    </Field>
                    <Field id="mpp-city" label={t.city} error={errors.city}>
                        <input id="mpp-city" type="text" value={fields.city ?? ''} onChange={set('city')} />
                    </Field>
                    <Field id="mpp-county" label={t.county} error={errors.county}>
                        <input id="mpp-county" type="text" value={fields.county ?? ''} onChange={set('county')} />
                    </Field>
                    <Field id="mpp-postcode" label={t.postcode} error={errors.postcode}>
                        <input id="mpp-postcode" type="text" value={fields.postcode ?? ''} onChange={set('postcode')} />
                    </Field>
                    <Field id="mpp-country" label={t.country} error={errors.country}>
                        <input id="mpp-country" type="text" value={fields.country ?? ''} onChange={set('country')} />
                    </Field>
                </div>

                <div className="mpp-form-actions">
                    <button type="submit" className="mpp-btn is-primary" disabled={saving || busy} data-testid="member-profile-details-save">
                        {saving ? t.saving : t.save_changes}
                    </button>
                </div>
            </form>
        </section>
    );
}

function MembershipPanel({ payload }) {
    const { membership } = payload;

    return (
        <section className="mpd-card" data-testid="member-profile-membership">
            <div className="mpd-card-head">
                <PanelTitle icon="badgeCheck">{membership.title}</PanelTitle>
            </div>

            <div className={`mpp-plan${membership.active ? '' : ' is-inactive'}`}>
                <span className="mpp-plan-icon"><Icon name="dumbbell" size={20} /></span>
                <div className="mpp-plan-copy">
                    <strong>{membership.plan_name}</strong>
                    {membership.price_line && <span>{membership.price_line}</span>}
                </div>
            </div>

            <div className="mpp-overview-rows">
                {membership.rows.map((row) => (
                    <div className="mpp-overview-row" key={row.key}>
                        <span className="mpp-row-icon"><Icon name={row.icon} size={16} /></span>
                        <span className="mpp-row-label">{row.label}</span>
                        {row.pill
                            ? <span className={`mpd-pill ${row.ok ? 'is-active' : 'is-inactive'}`}>{row.value}</span>
                            : <strong className="mpp-row-value">{row.value}</strong>}
                    </div>
                ))}
            </div>

            {membership.card_href && (
                <a className="mpd-card-link mpp-panel-link" href={membership.card_href}>
                    {membership.card_label}
                    <Icon name="chevronRight" size={14} />
                </a>
            )}
        </section>
    );
}

function ContactPanel({ payload, api, busy }) {
    const { contact, t } = payload;
    // Takes the server's values only after its own save, like DetailsPanel,
    // so another panel saving does not wipe unsaved edits here.
    const [fields, setFields] = useState(contact.fields);
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);

    const set = (key) => (event) => setFields((value) => ({ ...value, [key]: event.target.value }));

    const save = async (event) => {
        event.preventDefault();
        setSaving(true);
        const result = await api(contact.endpoint, 'PUT', fields);
        setSaving(false);
        setErrors(result.ok ? {} : firstErrors(result.data?.errors));
        if (result.ok && result.data?.payload?.contact?.fields) {
            setFields(result.data.payload.contact.fields);
        }
    };

    return (
        <section className="mpd-card" data-testid="member-profile-contact">
            <div className="mpd-card-head">
                <PanelTitle icon="phone">{contact.title}</PanelTitle>
            </div>

            <form className="mpp-form" onSubmit={save} data-testid="member-profile-contact-form">
                <Field id="mpp-email" label={contact.email_label}>
                    <input id="mpp-email" type="email" value={contact.email} disabled />
                </Field>
                <p className="mpd-muted mpp-hint">{contact.email_note}</p>

                <Field id="mpp-phone" label={t.phone_number} error={errors.phone}>
                    <input id="mpp-phone" type="tel" value={fields.phone ?? ''} onChange={set('phone')} />
                </Field>

                <div className="mpp-form-grid">
                    <Field id="mpp-emergency-name" label={t.emergency_contact} error={errors.emergency_contact_name}>
                        <input id="mpp-emergency-name" type="text" value={fields.emergency_contact_name ?? ''} onChange={set('emergency_contact_name')} />
                    </Field>
                    <Field id="mpp-emergency-relationship" label={t.relationship} error={errors.emergency_contact_relationship}>
                        <input id="mpp-emergency-relationship" type="text" value={fields.emergency_contact_relationship ?? ''} onChange={set('emergency_contact_relationship')} />
                    </Field>
                </div>
                <Field id="mpp-emergency-phone" label={t.emergency_phone} error={errors.emergency_contact_phone}>
                    <input id="mpp-emergency-phone" type="tel" value={fields.emergency_contact_phone ?? ''} onChange={set('emergency_contact_phone')} />
                </Field>

                <div className="mpp-form-actions">
                    <button type="submit" className="mpp-btn is-primary" disabled={saving || busy} data-testid="member-profile-contact-save">
                        {saving ? t.saving : t.update_contact}
                    </button>
                </div>
            </form>
        </section>
    );
}

function PasswordModal({ payload, onClose, api }) {
    const { security, t } = payload;
    const [fields, setFields] = useState({ password: '', password_confirmation: '' });
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        const onKey = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };
        document.addEventListener('keydown', onKey);

        return () => document.removeEventListener('keydown', onKey);
    }, [onClose]);

    const set = (key) => (event) => setFields((value) => ({ ...value, [key]: event.target.value }));

    const save = async (event) => {
        event.preventDefault();
        setSaving(true);
        const result = await api(security.password.endpoint, 'PUT', fields);
        setSaving(false);

        if (result.ok) {
            onClose();
        } else {
            setErrors(firstErrors(result.data?.errors ?? { password: result.data?.message }));
        }
    };

    return (
        <div
            className="mpd-modal-backdrop"
            data-testid="member-profile-password-modal"
            onClick={(event) => {
                if (event.target === event.currentTarget) {
                    onClose();
                }
            }}
        >
            <div className="mpd-modal" role="dialog" aria-modal="true" aria-labelledby="mpp-password-title">
                <div className="mpd-modal-head">
                    <strong id="mpp-password-title">{security.password.button}</strong>
                    <button type="button" className="mpd-modal-close" onClick={onClose}>{t.close}</button>
                </div>

                <form className="mpp-form" onSubmit={save}>
                    {security.password.required && (
                        <p className="mpd-muted mpp-hint" data-testid="member-profile-password-required-notice">
                            {security.password.notice}
                        </p>
                    )}
                    <Field id="mpp-new-password" label={t.new_password} error={errors.password}>
                        <input id="mpp-new-password" type="password" autoComplete="new-password" autoFocus value={fields.password} onChange={set('password')} required />
                    </Field>
                    <Field id="mpp-confirm-password" label={t.confirm_new_password}>
                        <input id="mpp-confirm-password" type="password" autoComplete="new-password" value={fields.password_confirmation} onChange={set('password_confirmation')} required />
                    </Field>

                    <div className="mpp-form-actions">
                        <button type="button" className="mpp-btn" onClick={onClose}>{t.cancel}</button>
                        <button type="submit" className="mpp-btn is-primary" disabled={saving} data-testid="member-profile-password-save">
                            {saving ? t.saving : t.update_password}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}

function SecurityPanel({ payload, onChangePassword }) {
    const { security, t } = payload;
    const [pinRevealed, setPinRevealed] = useState(false);
    const pin = security.pin;

    return (
        <section className="mpd-card" data-testid="member-profile-security">
            <div className="mpd-card-head">
                <PanelTitle icon="lock">{security.title}</PanelTitle>
            </div>

            <div className="mpp-security-rows">
                <div className="mpp-security-row">
                    <div className="mpp-security-copy">
                        <span>{security.password.label}</span>
                        <strong>••••••••</strong>
                    </div>
                    <button type="button" className="mpp-btn" onClick={onChangePassword} data-testid="member-profile-change-password">
                        {security.password.button}
                    </button>
                </div>

                <div className="mpp-security-row">
                    <div className="mpp-security-copy">
                        <span>{pin.label}</span>
                        {pin.is_set
                            ? <strong data-testid="member-profile-pin">{pinRevealed && pin.can_reveal ? pin.value : '•••••'}</strong>
                            : <strong className="is-muted">{t.pin_not_set}</strong>}
                    </div>
                    {pin.is_set && pin.can_reveal && (
                        <button type="button" className="mpp-btn" onClick={() => setPinRevealed((value) => !value)} data-testid="member-profile-pin-toggle">
                            <Icon name={pinRevealed ? 'eyeOff' : 'eye'} size={15} />
                            {pinRevealed ? t.hide_pin : t.show_pin}
                        </button>
                    )}
                </div>

                <div className="mpp-security-row">
                    <div className="mpp-security-copy">
                        <span>{security.two_factor.label}</span>
                        <span className={`mpd-pill ${security.two_factor.enabled ? 'is-active' : 'is-inactive'}`}>
                            {security.two_factor.status_label}
                        </span>
                    </div>
                </div>

                <div className="mpp-security-row">
                    <div className="mpp-security-copy">
                        <span>{security.last_login.label}</span>
                        <strong>{security.last_login.value}</strong>
                    </div>
                </div>
            </div>

            <p className="mpd-muted mpp-hint">{pin.help}</p>
        </section>
    );
}

function ActivityPanel({ payload }) {
    const { activity } = payload;

    return (
        <section className="mpd-card" data-testid="member-profile-activity">
            <div className="mpd-card-head">
                <PanelTitle icon="clock">{activity.title}</PanelTitle>
                {activity.view_all_href && activity.items.length > 0 && (
                    <a className="mpd-card-link" href={activity.view_all_href}>
                        {activity.view_all_label}
                        <Icon name="chevronRight" size={14} />
                    </a>
                )}
            </div>

            {activity.items.length === 0 ? (
                <div className="mpd-empty">{activity.empty}</div>
            ) : (
                <div className="mpp-activity">
                    {activity.items.map((item) => (
                        <div className="mpp-activity-row" key={item.key}>
                            <span className={`mpp-activity-icon${item.ok ? '' : ' is-muted'}`}><Icon name={item.icon} size={15} /></span>
                            <div className="mpp-activity-copy">
                                <strong>{item.title}</strong>
                                <span>{item.when}</span>
                            </div>
                        </div>
                    ))}
                </div>
            )}
        </section>
    );
}

function PreferencesPanel({ payload, api, busy }) {
    const { preferences } = payload;
    const [saving, setSaving] = useState(false);

    const currentState = () => ({
        email_notifications: preferences.toggles.find((toggle) => toggle.key === 'email_notifications')?.on ?? true,
        sms_alerts: preferences.toggles.find((toggle) => toggle.key === 'sms_alerts')?.on ?? false,
        marketing_updates: preferences.toggles.find((toggle) => toggle.key === 'marketing_updates')?.on ?? false,
        preferred_language: preferences.language?.current ?? null,
    });

    const send = async (changes) => {
        setSaving(true);
        await api(preferences.endpoint, 'PUT', { ...currentState(), ...changes });
        setSaving(false);
    };

    return (
        <section className="mpd-card" data-testid="member-profile-preferences">
            <div className="mpd-card-head">
                <PanelTitle icon="bell">{preferences.title}</PanelTitle>
            </div>

            <div className="mpp-toggles">
                {preferences.toggles.map((toggle) => (
                    <div className="mpp-toggle-row" key={toggle.key}>
                        <div className="mpp-toggle-copy">
                            <strong>{toggle.title}</strong>
                            <span>{toggle.copy}</span>
                        </div>
                        <button
                            type="button"
                            role="switch"
                            aria-checked={toggle.on}
                            aria-label={toggle.title}
                            className={`mpp-switch${toggle.on ? ' is-on' : ''}`}
                            disabled={saving || busy}
                            onClick={() => send({ [toggle.key]: !toggle.on })}
                            data-testid={`member-profile-toggle-${toggle.key}`}
                        >
                            <span className="mpp-switch-knob" />
                        </button>
                    </div>
                ))}
            </div>

            {preferences.language && (
                <div className="mpp-language-pref">
                    <label htmlFor="mpp-language">{preferences.language.label}</label>
                    <select
                        id="mpp-language"
                        value={preferences.language.current}
                        disabled={saving || busy}
                        onChange={(event) => send({ preferred_language: event.target.value })}
                        data-testid="member-profile-language"
                    >
                        {preferences.language.options.map((option) => (
                            <option key={option.value} value={option.value}>{option.label}</option>
                        ))}
                    </select>
                </div>
            )}
        </section>
    );
}

function HelpPanel({ payload }) {
    const { help } = payload;

    return (
        <section className="mpd-card" data-testid="member-profile-help">
            <div className="mpd-card-head">
                <PanelTitle icon="headset">{help.title}</PanelTitle>
            </div>
            <p className="mpd-muted">{help.copy}</p>
            <div className="mpp-actions">
                {help.rows.map((row) => (
                    <a className="mpp-btn" href={row.href} key={row.key}>
                        {row.label}
                        <Icon name="chevronRight" size={14} />
                    </a>
                ))}
            </div>
        </section>
    );
}

function HeroArt() {
    return (
        <div className="mpd-hero-art">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.1" strokeLinecap="round" aria-hidden="true">
                <circle cx="12" cy="8" r="3.5" />
                <path d="M5 20.5c.8-3.5 3.5-5.5 7-5.5s6.2 2 7 5.5" />
            </svg>
        </div>
    );
}

export default function MemberProfileApp({ payload: initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [menuOpen, setMenuOpen] = useState(false);
    // Opens straight away when the member signed in with a temporary
    // password and has to set their own before using the portal.
    const [passwordOpen, setPasswordOpen] = useState(
        Boolean(initialPayload?.security?.password?.required)
    );
    const [toast, setToast] = useState(null);
    const [busy, setBusy] = useState(false);
    const logoutFormRef = useRef(null);
    const toastTimer = useRef(null);

    const closeMenu = useCallback(() => setMenuOpen(false), []);
    const logout = useCallback(() => logoutFormRef.current?.submit(), []);

    const showToast = useCallback((message, ok) => {
        if (!message) {
            return;
        }
        window.clearTimeout(toastTimer.current);
        setToast({ message, ok });
        toastTimer.current = window.setTimeout(() => setToast(null), 4000);
    }, []);

    const api = useCallback(async (url, method, body) => {
        setBusy(true);
        try {
            const isForm = body instanceof FormData;
            const response = await fetch(url, {
                method: isForm ? 'POST' : method,
                headers: {
                    'X-CSRF-TOKEN': payload.csrf,
                    'X-Requested-With': 'XMLHttpRequest',
                    Accept: 'application/json',
                    ...(isForm ? {} : { 'Content-Type': 'application/json' }),
                },
                body: isForm ? body : JSON.stringify(body ?? {}),
            });

            const data = await response.json().catch(() => null);

            if (response.ok) {
                if (data?.payload) {
                    setPayload(data.payload);
                }
                showToast(data?.message, true);
            } else if (response.status !== 422) {
                showToast(data?.message ?? payload.t.something_went_wrong, false);
            } else if (!data?.errors) {
                showToast(data?.message ?? payload.t.something_went_wrong, false);
            }

            return { ok: response.ok, status: response.status, data };
        } catch (error) {
            console.error('Member profile request failed.', error);
            showToast(payload.t.something_went_wrong, false);
            return { ok: false, status: 0, data: null };
        } finally {
            setBusy(false);
        }
    }, [payload.csrf, payload.t.something_went_wrong, showToast]);

    useEffect(() => {
        if (menuOpen || passwordOpen) {
            document.body.setAttribute('data-mpd-lock', 'true');
        } else {
            document.body.removeAttribute('data-mpd-lock');
        }
    }, [menuOpen, passwordOpen]);

    useEffect(() => {
        const onResize = () => {
            if (window.matchMedia('(min-width: 921px)').matches) {
                setMenuOpen(false);
            }
        };
        window.addEventListener('resize', onResize);

        return () => window.removeEventListener('resize', onResize);
    }, []);

    useEffect(() => () => window.clearTimeout(toastTimer.current), []);

    if (!payload) {
        return null;
    }

    const { hero, footer, routes, t } = payload;

    return (
        <div className="mpd-app">
            <Sidebar payload={payload} open={menuOpen} onClose={closeMenu} onLogout={logout} />
            {menuOpen && <button type="button" className="mpd-scrim" onClick={closeMenu} aria-label={t.close_menu} />}

            <div className="mpd-main">
                <Topbar payload={payload} onOpenMenu={() => setMenuOpen(true)} onLogout={logout} />

                <main className="mpd-content">
                    <section className="mpd-hero">
                        <HeroArt />
                        <p className="mpd-hero-greeting mpp-eyebrow">{hero.eyebrow}</p>
                        <h1>{hero.title}</h1>
                        <p>{hero.copy}</p>
                    </section>

                    <div className="mpp-grid">
                        <div className="mpp-column">
                            <OverviewPanel payload={payload} api={api} busy={busy} />
                            <ContactPanel payload={payload} api={api} busy={busy} />
                        </div>
                        <div className="mpp-column">
                            <DetailsPanel payload={payload} api={api} busy={busy} />
                            <SecurityPanel payload={payload} onChangePassword={() => setPasswordOpen(true)} />
                        </div>
                        <div className="mpp-column">
                            <MembershipPanel payload={payload} />
                            <ActivityPanel payload={payload} />
                            <PreferencesPanel payload={payload} api={api} busy={busy} />
                            <HelpPanel payload={payload} />
                        </div>
                    </div>

                    <footer className="mpd-footer">
                        <span>{footer.line}</span>
                        <span className="mpd-footer-brand">
                            {t.powered_by}
                            {footer.platform_logo_url
                                ? <img src={footer.platform_logo_url} alt="gyms.software" />
                                : 'gyms.software'}
                        </span>
                    </footer>
                </main>
            </div>

            {passwordOpen && <PasswordModal payload={payload} api={api} onClose={() => setPasswordOpen(false)} />}

            {toast && (
                <div className={`mpp-toast${toast.ok ? '' : ' is-error'}`} role="status" data-testid="member-profile-toast">
                    <Icon name={toast.ok ? 'check' : 'close'} size={15} strokeWidth={2.4} />
                    {toast.message}
                </div>
            )}

            <form ref={logoutFormRef} method="POST" action={routes.logout} style={{ display: 'none' }}>
                <input type="hidden" name="_token" value={payload.csrf} />
            </form>
        </div>
    );
}
