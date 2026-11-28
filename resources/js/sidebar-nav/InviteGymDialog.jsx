import React, { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { X } from 'lucide-react';

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

const EMPTY_FORM = { email: '', contact_name: '', gym_name: '', template_uuid: '' };

// Admin → Gyms → Invite Gym. Opened from that item in the sidebar's GYMS
// menu; the server sends the chosen Reach template with the signup link.
export default function InviteGymDialog({ action, onClose }) {
    const [options, setOptions] = useState(null);
    const [loadError, setLoadError] = useState('');
    const [form, setForm] = useState(EMPTY_FORM);
    const [errors, setErrors] = useState({});
    const [message, setMessage] = useState('');
    const [busy, setBusy] = useState(false);
    const [sentTo, setSentTo] = useState('');
    const emailRef = useRef(null);

    useEffect(() => {
        let cancelled = false;

        fetch(action.optionsUrl, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        })
            .then((response) => (response.ok ? response.json() : Promise.reject(response)))
            .then((data) => {
                if (cancelled) {
                    return;
                }
                setOptions(data);
                setForm((previous) => ({
                    ...previous,
                    template_uuid: previous.template_uuid || data.defaultTemplateUuid || data.templates?.[0]?.uuid || '',
                }));
            })
            .catch(() => {
                if (!cancelled) {
                    setLoadError('The email templates could not be loaded. Close this and try again.');
                }
            });

        return () => {
            cancelled = true;
        };
    }, [action.optionsUrl]);

    useEffect(() => {
        const onKeyDown = (event) => {
            if (event.key === 'Escape' && !busy) {
                onClose();
            }
        };

        document.addEventListener('keydown', onKeyDown);
        return () => document.removeEventListener('keydown', onKeyDown);
    }, [busy, onClose]);

    useEffect(() => {
        if (options && !sentTo) {
            emailRef.current?.focus();
        }
    }, [options, sentTo]);

    const update = (field) => (event) => {
        const { value } = event.target;
        setForm((previous) => ({ ...previous, [field]: value }));
        setErrors((previous) => ({ ...previous, [field]: undefined }));
    };

    const submit = async (event) => {
        event.preventDefault();
        setBusy(true);
        setMessage('');
        setErrors({});

        try {
            const response = await fetch(action.storeUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify(form),
            });
            const data = await response.json().catch(() => ({}));

            if (!response.ok) {
                const fieldErrors = Object.fromEntries(
                    Object.entries(data.errors ?? {}).map(([field, list]) => [field, Array.isArray(list) ? list[0] : list])
                );
                setErrors(fieldErrors);
                setMessage(Object.keys(fieldErrors).length > 0 ? '' : (data.message || 'The invitation was not sent. Try again.'));
                return;
            }

            setSentTo(data.invitation?.email || form.email);
        } catch {
            setMessage('The invitation was not sent. Check your connection and try again.');
        } finally {
            setBusy(false);
        }
    };

    const inviteAnother = () => {
        setForm((previous) => ({ ...EMPTY_FORM, template_uuid: previous.template_uuid }));
        setSentTo('');
        setMessage('');
    };

    const templates = options?.templates ?? [];
    const selected = templates.find((template) => template.uuid === form.template_uuid);

    return createPortal(
        <div className="asn-invite-layer">
            <div className="asn-invite-backdrop" onMouseDown={busy ? undefined : onClose} />
            <form className="asn-invite" role="dialog" aria-modal="true" aria-labelledby="asn-invite-title" onSubmit={submit} noValidate>
                <header className="asn-invite-head">
                    <div>
                        <h2 id="asn-invite-title">Invite a gym</h2>
                        <p>
                            They get an email with a link to sign up. The link works
                            for {options?.expiresInDays ?? 14} days, even while signups are closed.
                        </p>
                    </div>
                    <button type="button" className="asn-invite-close" aria-label="Close" onClick={onClose} disabled={busy}>
                        <X size={18} aria-hidden="true" />
                    </button>
                </header>

                {sentTo ? (
                    <>
                        <div className="asn-invite-body">
                            <p className="asn-invite-sent" role="status">Invitation sent to {sentTo}.</p>
                        </div>
                        <footer className="asn-invite-foot">
                            <button type="button" className="asn-invite-btn" onClick={inviteAnother}>Invite another</button>
                            <button type="button" className="asn-invite-btn is-primary" onClick={onClose}>Done</button>
                        </footer>
                    </>
                ) : (
                    <>
                        <div className="asn-invite-body">
                            {loadError ? <p className="asn-invite-error" role="alert">{loadError}</p> : null}
                            {!options && !loadError ? <p className="asn-invite-muted">Loading templates…</p> : null}

                            {options ? (
                                <>
                                    <Field label="Email" error={errors.email}>
                                        <input
                                            ref={emailRef}
                                            type="email"
                                            required
                                            maxLength={255}
                                            autoComplete="off"
                                            value={form.email}
                                            onChange={update('email')}
                                            placeholder="owner@theirgym.com"
                                        />
                                    </Field>
                                    <Field label="Contact name" optional error={errors.contact_name}>
                                        <input type="text" maxLength={120} value={form.contact_name} onChange={update('contact_name')} />
                                    </Field>
                                    <Field label="Gym name" optional error={errors.gym_name}>
                                        <input type="text" maxLength={150} value={form.gym_name} onChange={update('gym_name')} />
                                    </Field>
                                    <Field label="Email template" error={errors.template_uuid}>
                                        <select value={form.template_uuid} onChange={update('template_uuid')} required>
                                            {templates.length === 0 ? <option value="">No templates yet</option> : null}
                                            {templates.map((template) => (
                                                <option key={template.uuid} value={template.uuid}>{template.name}</option>
                                            ))}
                                        </select>
                                    </Field>
                                    <p className="asn-invite-muted">
                                        {selected?.subject ? <>Subject: {selected.subject}<br /></> : null}
                                        <a href={options.templatesUrl} target="_blank" rel="noopener">Edit templates</a>
                                    </p>
                                </>
                            ) : null}

                            {message ? <p className="asn-invite-error" role="alert">{message}</p> : null}
                        </div>
                        <footer className="asn-invite-foot">
                            <button type="button" className="asn-invite-btn" onClick={onClose} disabled={busy}>Cancel</button>
                            <button type="submit" className="asn-invite-btn is-primary" disabled={busy || !options || !form.email.trim() || !form.template_uuid}>
                                {busy ? 'Sending…' : 'Send invitation'}
                            </button>
                        </footer>
                    </>
                )}
            </form>
        </div>,
        document.body,
    );
}

function Field({ label, optional, error, children }) {
    return (
        <label className={`asn-invite-field${error ? ' has-error' : ''}`}>
            <span>
                {label}
                {optional ? <em> (optional)</em> : null}
            </span>
            {children}
            {error ? <small role="alert">{error}</small> : null}
        </label>
    );
}
