import { t } from '../marketing-i18n/translate.js';
import React, { useEffect, useMemo, useState } from 'react';
import { AlertCircle, ArrowRight, CheckCircle2, Loader2, Lock } from 'lucide-react';
import Turnstile from './Turnstile';

const EMPTY_FORM = {
    first_name: '',
    last_name: '',
    email: '',
    topic: '',
    message: '',
};

const csrfToken = (payload) =>
    payload.csrf || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

/** Message is the only optional field on the form. */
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

    if (form.topic === '') {
        errors.topic = 'Pick the subject that best matches what you need.';
    }

    return errors;
};

export default function ContactForm({ payload, presetTopic = '', presetNonce = 0 }) {
    const [form, setForm] = useState(EMPTY_FORM);
    const [errors, setErrors] = useState({});
    const [formError, setFormError] = useState('');
    const [status, setStatus] = useState('idle');
    const [reference, setReference] = useState('');
    const [sentTo, setSentTo] = useState('');
    const [turnstileToken, setTurnstileToken] = useState('');
    const [turnstileResets, setTurnstileResets] = useState(0);

    const maxLength = Number(payload.messageMaxLength) || 1000;
    const turnstile = payload.turnstile || {};
    const topics = useMemo(() => payload.topics || [], [payload.topics]);
    const isSending = status === 'sending';

    // Picking an enquiry type beside the form, or a routing card below it,
    // fills the Subject select in so nobody answers the same question twice.
    useEffect(() => {
        if (presetNonce === 0 || presetTopic === '') {
            return;
        }

        setForm((current) => ({ ...current, topic: presetTopic }));
        setErrors((current) => {
            if (!current.topic) {
                return current;
            }

            const next = { ...current };
            delete next.topic;
            return next;
        });
    }, [presetTopic, presetNonce]);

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
        body.append('submission_token', payload.submitToken || '');

        if (turnstile.enabled) {
            body.append('cf-turnstile-response', turnstileToken);
        }

        try {
            const response = await fetch(payload.submitUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': csrfToken(payload),
                },
                body,
            });

            const data = await response.json().catch(() => ({}));

            if (response.ok) {
                setSentTo(form.email.trim());
                setReference(data.reference || '');
                setStatus('sent');
                return;
            }

            if (response.status === 422) {
                setErrors(
                    Object.fromEntries(
                        Object.entries(data.errors || {}).map(([field, messages]) => [field, messages[0]]),
                    ),
                );
                setFormError(data.errors?.['cf-turnstile-response']?.[0]
                    || data.errors?.submission_token?.[0]
                    || (Object.keys(data.errors || {}).length === 0
                        ? 'Something went wrong sending your message. Please try again.' : ''));
            } else if (response.status === 419) {
                setFormError('Your session has expired. Refresh the page and try again.');
            } else if (response.status === 429) {
                setFormError('Too many messages. Please wait a few minutes and try again.');
            } else if (response.status >= 500) {
                setFormError('Something went wrong sending your message. Please try again.');
            } else {
                setFormError(data.message || 'Something went wrong sending your message. Please try again.');
            }
        } catch {
            setFormError('We could not reach the server. Check your connection and try again.');
        } finally {
            setStatus((current) => (current === 'sending' ? 'idle' : current));
            setTurnstileToken('');
            setTurnstileResets((count) => count + 1);
        }
    };

    if (status === 'sent') {
        const [referencePrefix, referenceSuffix] = t('Your reference is :reference. We have emailed you a copy.').split(':reference');
        return (
            <section className="cp-card cp-form-card cp-form-card-done" aria-live="polite">
                <span className="cp-done-icon" aria-hidden="true">
                    <CheckCircle2 size={26} />
                </span>
                <h2 className="cp-card-title">{t("Message sent.")}</h2>
                <p className="cp-card-lede">
                    {t('We have it. Someone from our team will reply to :email — usually within one business day.', { email: sentTo })}
                </p>
                {reference !== '' && (
                    <p className="cp-done-reference">
                        {referencePrefix}<strong>{reference}</strong>{referenceSuffix}
                    </p>
                )}
                <button type="button" className="cp-submit" onClick={() => window.location.reload()}> {t("Send another message")} <ArrowRight size={16} aria-hidden="true" />
                </button>
            </section>
        );
    }

    return (
        <section className="cp-card cp-form-card">
            <span className="mk-eyebrow">{t("Send a message")}</span>
            <h2 className="cp-card-title">{t("Get in touch")}</h2>
            <p className="cp-card-lede">{t("Fill in the form and we’ll get back to you as soon as possible.")}</p>

            <form className="cp-form" onSubmit={handleSubmit} noValidate>
                <div className="cp-field-row">
                    <Field
                        id="cp_first_name"
                        label="First name"
                        error={errors.first_name}
                        value={form.first_name}
                        onChange={setField('first_name')}
                        autoComplete="given-name"
                        placeholder={t("Your first name")}
                        maxLength={60}
                    />
                    <Field
                        id="cp_last_name"
                        label="Last name"
                        error={errors.last_name}
                        value={form.last_name}
                        onChange={setField('last_name')}
                        autoComplete="family-name"
                        placeholder={t("Your last name")}
                        maxLength={60}
                    />
                </div>

                <div className="cp-field-row">
                    <Field
                        id="cp_email"
                        label="Email address"
                        type="email"
                        error={errors.email}
                        value={form.email}
                        onChange={setField('email')}
                        autoComplete="email"
                        placeholder="your@email.com"
                        maxLength={255}
                    />

                    <div className="cp-field">
                        <label className="cp-label" htmlFor="cp_topic"> {t("Subject")} </label>
                        <div className="cp-select-wrap">
                            <select
                                id="cp_topic"
                                className={`cp-input cp-select${errors.topic ? ' has-error' : ''}`}
                                value={form.topic}
                                onChange={setField('topic')}
                                aria-invalid={errors.topic ? 'true' : undefined}
                                aria-describedby={errors.topic ? 'cp_topic_error' : undefined}
                            >
                                <option value="">{t("Select a topic")}</option>
                                {topics.map((topic) => (
                                    <option key={topic.value} value={topic.value}>
                                        {t(topic.label)}
                                    </option>
                                ))}
                            </select>
                        </div>
                        {errors.topic && (
                            <p className="cp-error" id="cp_topic_error">
                                {t(errors.topic)}
                            </p>
                        )}
                    </div>
                </div>

                <div className="cp-field">
                    <label className="cp-label" htmlFor="cp_message"> {t("Message")} </label>
                    <textarea
                        id="cp_message"
                        className={`cp-input cp-textarea${errors.message ? ' has-error' : ''}`}
                        rows={5}
                        maxLength={maxLength}
                        value={form.message}
                        onChange={setField('message')}
                        placeholder={t("Tell us how we can help...")}
                        aria-invalid={errors.message ? 'true' : undefined}
                    />
                    <div className="cp-counter-row">
                        {errors.message ? <p className="cp-error">{t(errors.message)}</p> : <span />}
                        <span className="cp-counter">
                            {form.message.length}/{maxLength}
                        </span>
                    </div>
                </div>

                {turnstile.enabled && (
                    <Turnstile
                        sitekey={turnstile.sitekey}
                        onToken={setTurnstileToken}
                        onExpire={() => setTurnstileToken('')}
                        resetSignal={turnstileResets}
                    />
                )}

                {formError !== '' && (
                    <p className="cp-form-error" role="alert">
                        <AlertCircle size={16} aria-hidden="true" />
                        {t(formError)}
                    </p>
                )}

                <div className="cp-form-foot">
                    <button type="submit" className="cp-submit" disabled={isSending}>
                        {isSending ? (
                            <>
                                <Loader2 size={16} className="cp-spin" aria-hidden="true" /> {t("Sending")} </>
                        ) : (
                            <> {t("Send message")} <ArrowRight size={16} aria-hidden="true" />
                            </>
                        )}
                    </button>

                    <p className="cp-privacy">
                        <Lock size={13} aria-hidden="true" /> {t("We only use your details to reply.")} </p>
                </div>
            </form>
        </section>
    );
}

function Field({ id, label, error, ...inputProps }) {
    return (
        <div className="cp-field">
            <label className="cp-label" htmlFor={id}>
                {t(label)}
            </label>
            <input
                id={id}
                className={`cp-input${error ? ' has-error' : ''}`}
                aria-invalid={error ? 'true' : undefined}
                aria-describedby={error ? `${id}_error` : undefined}
                {...inputProps}
            />
            {error && (
                <p className="cp-error" id={`${id}_error`}>
                    {t(error)}
                </p>
            )}
        </div>
    );
}
