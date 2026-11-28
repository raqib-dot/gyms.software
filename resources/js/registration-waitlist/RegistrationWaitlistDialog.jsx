import React, { useEffect, useRef, useState } from 'react';
import { t } from '../marketing-i18n/translate';
import Turnstile from '../contact-page/Turnstile';

const EMPTY_FORM = {
    first_name: '',
    last_name: '',
    email: '',
};

const TURNSTILE_SCRIPT = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';

/** The contact form's checks and wording, without the subject. */
const clientSideErrors = (form) => {
    const errors = {};

    if (form.first_name.trim().length < 2) {
        errors.first_name = 'Please tell us your first name.';
    }

    if (form.last_name.trim().length < 2) {
        errors.last_name = 'Please tell us your last name.';
    }

    if (!/^\S+@\S+\.\S+$/.test(form.email.trim())) {
        errors.email = 'That email address does not look right.';
    }

    return errors;
};

/**
 * Turnstile is only needed once someone opens the form, so its script is
 * added then rather than on every page visit. The CSP only runs scripts
 * carrying the page nonce, which the server put on the settings script.
 */
const loadTurnstileScript = () => {
    if (window.turnstile || document.querySelector(`script[src="${TURNSTILE_SCRIPT}"]`)) {
        return;
    }

    const script = document.createElement('script');
    script.src = TURNSTILE_SCRIPT;
    script.async = true;
    script.nonce = document.getElementById('registration-waitlist-props')?.nonce || '';
    document.head.appendChild(script);
};

const csrfToken = (waitlist) =>
    waitlist.csrf || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

// The stylesheet's rule: marketing pages are dark until the theme switch adds
// .gs-light, and every other page is light.
const turnstileTheme = () => (document.body.matches('[data-marketing="true"]:not(.gs-light)') ? 'dark' : 'light');

export default function RegistrationWaitlistDialog({ open, onClose, waitlist = {} }) {
    const dialogRef = useRef(null);
    const firstFieldRef = useRef(null);
    const doneHeadingRef = useRef(null);
    const pressStartedOnBackdrop = useRef(false);
    const [form, setForm] = useState(EMPTY_FORM);
    const [errors, setErrors] = useState({});
    const [formError, setFormError] = useState('');
    const [status, setStatus] = useState('idle');
    const [sentTo, setSentTo] = useState('');
    const [turnstileToken, setTurnstileToken] = useState('');
    const [turnstileResets, setTurnstileResets] = useState(0);

    const turnstile = waitlist.turnstile || {};
    const isSending = status === 'sending';
    const isSent = status === 'sent';

    // The page's open flag decides and the dialog follows it. showModal()
    // does the modal work: focus stays inside and the page behind cannot be
    // clicked.
    useEffect(() => {
        const dialog = dialogRef.current;

        if (!dialog) {
            return;
        }

        if (open && !dialog.open) {
            if (turnstile.enabled) {
                loadTurnstileScript();
            }

            dialog.showModal();
            (isSent ? doneHeadingRef : firstFieldRef).current?.focus();
        } else if (!open && dialog.open) {
            dialog.close();
        }
    }, [open, isSent, turnstile.enabled]);

    useEffect(() => {
        if (isSent) {
            doneHeadingRef.current?.focus();
        }
    }, [isSent]);

    // The close buttons, the backdrop and Escape all clear the open flag
    // straight away, so a quick reopen is never lost.
    const requestClose = () => {
        setTurnstileToken('');
        onClose();
    };

    // The close event arrives after the dialog has shut (Chrome waits for the
    // next frame). If the form has been opened again by then, it is stale.
    const handleClose = () => {
        if (!dialogRef.current?.open) {
            requestClose();
        }
    };

    // Only a press that starts and ends on the backdrop closes the form, so a
    // text selection dragged out of a field does not.
    const handlePointerDown = (event) => {
        pressStartedOnBackdrop.current = event.target === event.currentTarget;
    };

    const handleClick = (event) => {
        if (pressStartedOnBackdrop.current && event.target === event.currentTarget) {
            requestClose();
        }
    };

    const setField = (field) => (event) => {
        const { value } = event.target;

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

    const handleSubmit = async (event) => {
        event.preventDefault();

        if (isSending) {
            return;
        }

        const found = clientSideErrors(form);

        if (Object.keys(found).length > 0) {
            setErrors(found);
            setFormError('');
            return;
        }

        if (turnstile.enabled && turnstileToken === '') {
            setFormError('Please complete the security check before sending.');
            return;
        }

        setStatus('sending');
        setFormError('');

        const body = new FormData();
        Object.entries(form).forEach(([key, value]) => body.append(key, value));

        if (turnstile.enabled) {
            body.append('cf-turnstile-response', turnstileToken);
        }

        try {
            const response = await fetch(waitlist.submitUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': csrfToken(waitlist),
                },
                body,
            });

            const data = await response.json().catch(() => ({}));

            if (response.ok) {
                setSentTo(form.email.trim());
                setStatus('sent');
                return;
            }

            if (response.status === 422) {
                setErrors(
                    Object.fromEntries(
                        Object.entries(data.errors || {}).map(([field, messages]) => [field, messages[0]]),
                    ),
                );
                setFormError(data.errors?.['cf-turnstile-response']?.[0] || '');
            } else if (response.status === 419) {
                setFormError('This page has been open a while. Reload it and try again.');
            } else {
                setFormError(data.message || 'Something went wrong. Please try again.');
            }
        } catch {
            setFormError('We could not reach the server. Check your connection and try again.');
        } finally {
            setStatus((current) => (current === 'sending' ? 'idle' : current));
            setTurnstileToken('');
            setTurnstileResets((count) => count + 1);
        }
    };

    return (
        <dialog
            ref={dialogRef}
            className="rw-dialog"
            aria-labelledby="rw-title"
            onCancel={requestClose}
            onClose={handleClose}
            onPointerDown={handlePointerDown}
            onClick={handleClick}
        >
            <div className="rw-panel">
                <button type="button" className="rw-close" aria-label={t('Close')} onClick={requestClose}>
                    <CloseIcon />
                </button>

                {isSent ? (
                    <div className="rw-done">
                        <h2 id="rw-title" ref={doneHeadingRef} tabIndex={-1}>
                            {t('You’re on the list')}
                        </h2>
                        <p>{t('We’ll email :email when registration opens.', { email: sentTo })}</p>
                        <button type="button" className="rw-button" onClick={requestClose}>
                            {t('Close')}
                        </button>
                    </div>
                ) : (
                    <>
                        <h2 id="rw-title">{t('Get an email when registration opens')}</h2>

                        <form className="rw-form" onSubmit={handleSubmit} noValidate>
                            <div className="rw-row">
                                <Field
                                    id="rw-first-name"
                                    label="First name"
                                    inputRef={firstFieldRef}
                                    error={errors.first_name}
                                    value={form.first_name}
                                    onChange={setField('first_name')}
                                    autoComplete="given-name"
                                    maxLength={60}
                                />
                                <Field
                                    id="rw-last-name"
                                    label="Last name"
                                    error={errors.last_name}
                                    value={form.last_name}
                                    onChange={setField('last_name')}
                                    autoComplete="family-name"
                                    maxLength={60}
                                />
                            </div>

                            <Field
                                id="rw-email"
                                label="Email address"
                                type="email"
                                error={errors.email}
                                value={form.email}
                                onChange={setField('email')}
                                autoComplete="email"
                                maxLength={255}
                            />

                            {turnstile.enabled && open && (
                                <Turnstile
                                    sitekey={turnstile.sitekey}
                                    theme={turnstileTheme()}
                                    onToken={setTurnstileToken}
                                    onExpire={() => setTurnstileToken('')}
                                    resetSignal={turnstileResets}
                                />
                            )}

                            {formError !== '' && (
                                <p className="rw-alert" role="alert">
                                    {t(formError)}
                                </p>
                            )}

                            <button type="submit" className="rw-button" disabled={isSending}>
                                {t(isSending ? 'Sending' : 'Notify me')}
                            </button>

                            <p className="rw-note">{t('We only use your details to tell you when registration opens.')}</p>
                        </form>
                    </>
                )}
            </div>
        </dialog>
    );
}

function CloseIcon() {
    return (
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
            <path d="M6 6l12 12M18 6 6 18" />
        </svg>
    );
}

function Field({ id, label, error, inputRef, ...inputProps }) {
    return (
        <div className="rw-field">
            <label htmlFor={id}>{t(label)}</label>
            <input
                ref={inputRef}
                id={id}
                aria-invalid={error ? 'true' : undefined}
                aria-describedby={error ? `${id}-error` : undefined}
                {...inputProps}
            />
            {error && (
                <p className="rw-error" id={`${id}-error`}>
                    {t(error)}
                </p>
            )}
        </div>
    );
}
