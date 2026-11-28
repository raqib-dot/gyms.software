import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import Icon from '../../member-dashboard/icons';
import { AccountPanel } from './bits';
import { clearDraft, draftKey, readDraft, writeDraft } from '../draftStorage';

function SectionHead({ number, title, tag, copy }) {
    return (
        <div className="mps-section-head">
            <span className="mps-section-number" aria-hidden="true">{number}</span>
            <div>
                <h2>
                    {title}
                    {tag && <em>{tag}</em>}
                </h2>
                {copy && <p>{copy}</p>}
            </div>
        </div>
    );
}

function FileChip({ file, onRemove, t }) {
    const sizeLabel = file.size < 1024 * 1024
        ? `${Math.max(1, Math.round(file.size / 1024))} KB`
        : `${(file.size / (1024 * 1024)).toFixed(1)} MB`;

    return (
        <div className="mps-file" data-testid="member-support-file">
            <span className="mps-file-icon" aria-hidden="true"><Icon name="file" size={17} /></span>
            <div className="mps-file-copy">
                <strong>{file.name}</strong>
                <span>{sizeLabel}</span>
            </div>
            <button type="button" onClick={onRemove} aria-label={t.remove_file}>
                <Icon name="close" size={15} />
            </button>
        </div>
    );
}

export default function CreatePage({ payload, onToast }) {
    const { hero, strip, form, topics, account, next_steps: nextSteps, help, actions, t } = payload;

    const [subject, setSubject] = useState('');
    const [priority, setPriority] = useState(form.default_priority);
    const [category, setCategory] = useState(form.default_category);
    const [message, setMessage] = useState('');
    const [notify, setNotify] = useState(form.notify_default);
    const [files, setFiles] = useState([]);
    const [dragOver, setDragOver] = useState(false);
    const [errors, setErrors] = useState({});
    const [submitting, setSubmitting] = useState(false);
    const fileInputRef = useRef(null);
    const restoredRef = useRef(false);
    // Set as the tap lands, before React re-renders the disabled button, so
    // a quick second tap cannot send the case twice.
    const sendingRef = useRef(false);
    const storageKey = draftKey(account);

    useEffect(() => {
        if (restoredRef.current) {
            return;
        }
        restoredRef.current = true;

        const draft = readDraft(storageKey);
        if (!draft) {
            return;
        }
        if (draft.subject) setSubject(String(draft.subject));
        if (draft.priority) setPriority(String(draft.priority));
        if (draft.category) setCategory(String(draft.category));
        if (draft.message) setMessage(String(draft.message));
        if (typeof draft.notify === 'boolean') setNotify(draft.notify);
        if (draft.subject || draft.message) {
            onToast({ kind: 'success', text: t.draft_restored });
        }
    }, [onToast, t, storageKey]);

    const saveDraft = useCallback(() => {
        const saved = writeDraft(storageKey, {
            subject, priority, category, message, notify,
        });
        onToast(saved
            ? { kind: 'success', text: t.draft_saved }
            : { kind: 'error', text: t.error_generic });
    }, [storageKey, subject, priority, category, message, notify, onToast, t]);

    const addFiles = useCallback((incoming) => {
        const maxBytes = form.max_file_mb * 1024 * 1024;
        const accepted = [];

        Array.from(incoming).forEach((file) => {
            if (file.size > maxBytes) {
                onToast({ kind: 'error', text: t.file_too_large.replace(':name', file.name).replace(':max', String(form.max_file_mb)) });

                return;
            }
            accepted.push(file);
        });

        if (accepted.length > 0) {
            setFiles((current) => [...current, ...accepted]);
        }
    }, [form.max_file_mb, onToast, t]);

    const onDrop = useCallback((event) => {
        event.preventDefault();
        setDragOver(false);
        if (event.dataTransfer?.files?.length) {
            addFiles(event.dataTransfer.files);
        }
    }, [addFiles]);

    const applyTopic = useCallback((topic) => {
        setCategory(topic.category);
        setSubject((current) => (current.trim() === '' ? topic.subject : current));
    }, []);

    const validate = useCallback(() => {
        const next = {};
        if (subject.trim() === '') {
            next.subject = t.subject_required;
        }
        if (message.trim() === '') {
            next.message = t.message_required;
        }
        setErrors(next);

        return Object.keys(next).length === 0;
    }, [subject, message, t]);

    const submit = useCallback(async (event) => {
        event.preventDefault();
        if (sendingRef.current || !validate()) {
            return;
        }

        sendingRef.current = true;
        setSubmitting(true);
        // Set once the case is created. The button must not come back while
        // the case page loads, or a second tap opens a duplicate case.
        let leaving = false;
        try {
            const body = new FormData();
            body.append('subject', subject.trim());
            body.append('priority', priority);
            body.append('category', category);
            body.append('message', message.trim());
            body.append('notify_via_email', notify ? '1' : '0');
            files.forEach((file) => body.append('attachments[]', file));

            const response = await fetch(actions.store, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'X-CSRF-TOKEN': payload.csrf,
                    'X-Requested-With': 'XMLHttpRequest',
                    Accept: 'application/json',
                },
                body,
            });

            const data = await response.json().catch(() => null);

            if (!response.ok) {
                const fieldErrors = {};
                Object.entries(data?.errors ?? {}).forEach(([key, messages]) => {
                    fieldErrors[key.startsWith('attachments') ? 'attachments' : key] = messages[0];
                });
                setErrors(fieldErrors);
                onToast({ kind: 'error', text: data?.message ?? t.error_generic });

                return;
            }

            clearDraft(storageKey);

            // The case exists now. Keep the button disabled while the page
            // moves on; if there is nowhere to go, fall back to the list
            // rather than leaving a filled form that invites a resend.
            leaving = true;
            const target = data?.redirect || actions.index;
            if (target) {
                window.location.assign(target);
            } else {
                window.location.reload();
            }
        } catch {
            onToast({ kind: 'error', text: t.error_generic });
        } finally {
            if (!leaving) {
                sendingRef.current = false;
                setSubmitting(false);
            }
        }
    }, [validate, subject, priority, category, message, notify, files, actions.store, actions.index, payload.csrf, onToast, t, storageKey]);

    const hints = useMemo(() => [
        t.hint_what_happened,
        t.hint_when,
        t.hint_expected,
        t.hint_errors,
    ], [t]);

    return (
        <div className="mps-stack">
            <section className="mps-hero">
                <div className="mps-hero-copy">
                    <h1>{hero.title}</h1>
                    <p>{hero.copy}</p>
                </div>
                <span className="mps-hero-art" aria-hidden="true"><Icon name="headset" size={54} strokeWidth={1.4} /></span>
            </section>

            <div className="mps-layout">
                <form className="mpd-card mps-form-card" onSubmit={submit} noValidate>
                    <h2 className="mps-form-title">{t.open_case_title ?? ''}</h2>

                    {(strip.avg_reply_label || strip.hours_label) && (
                        <div className="mps-strip" data-testid="member-support-strip">
                            {strip.avg_reply_label && (
                                <span>
                                    <Icon name="zap" size={16} />
                                    {t.avg_reply_time}: <strong>{strip.avg_reply_label}</strong>
                                </span>
                            )}
                            {strip.hours_label && (
                                <span>
                                    <Icon name="clock" size={16} />
                                    {t.gym_hours}: <strong>{strip.hours_label}</strong>
                                </span>
                            )}
                        </div>
                    )}

                    <section className="mps-section">
                        <SectionHead number={1} title={t.section_issue} />
                        <div className="mps-grid">
                            <label className="mps-field">
                                <span className="mps-label">{t.subject} <em>*</em></span>
                                <input
                                    type="text"
                                    value={subject}
                                    maxLength={form.subject_max}
                                    placeholder={t.subject_placeholder}
                                    onChange={(event) => setSubject(event.target.value)}
                                    data-testid="member-support-subject"
                                    required
                                />
                                {errors.subject && <span className="mps-error">{errors.subject}</span>}
                            </label>

                            <label className="mps-field">
                                <span className="mps-label">{t.priority}</span>
                                <select
                                    value={priority}
                                    onChange={(event) => setPriority(event.target.value)}
                                    data-testid="member-support-priority"
                                >
                                    {form.priorities.map((option) => (
                                        <option key={option.value} value={option.value}>{option.label}</option>
                                    ))}
                                </select>
                            </label>

                            <label className="mps-field">
                                <span className="mps-label">{t.category} <em>*</em></span>
                                <select
                                    value={category}
                                    onChange={(event) => setCategory(event.target.value)}
                                    data-testid="member-support-category"
                                >
                                    {form.categories.map((option) => (
                                        <option key={option.value} value={option.value}>{option.label}</option>
                                    ))}
                                </select>
                                {errors.category && <span className="mps-error">{errors.category}</span>}
                            </label>
                        </div>
                    </section>

                    <section className="mps-section">
                        <SectionHead number={2} title={t.section_describe} copy={t.section_describe_copy} />
                        <label className="mps-field">
                            <span className="sr-only">{t.section_describe}</span>
                            <textarea
                                value={message}
                                rows={6}
                                maxLength={form.message_max}
                                placeholder={t.message_placeholder}
                                onChange={(event) => setMessage(event.target.value)}
                                data-testid="member-support-message"
                                required
                            />
                            {errors.message && <span className="mps-error">{errors.message}</span>}
                        </label>
                        <div className="mps-hints" aria-hidden="true">
                            {hints.map((hint) => (
                                <span className="mps-hint" key={hint}>
                                    <Icon name="check" size={13} />
                                    {hint}
                                </span>
                            ))}
                        </div>
                    </section>

                    <section className="mps-section">
                        <SectionHead
                            number={3}
                            title={t.section_attachments}
                            tag={t.section_attachments_optional}
                            copy={t.section_attachments_copy}
                        />
                        <button
                            type="button"
                            className={`mps-dropzone${dragOver ? ' is-over' : ''}`}
                            onClick={() => fileInputRef.current?.click()}
                            onDragOver={(event) => { event.preventDefault(); setDragOver(true); }}
                            onDragLeave={() => setDragOver(false)}
                            onDrop={onDrop}
                            data-testid="member-support-dropzone"
                        >
                            <span className="mps-dropzone-icon" aria-hidden="true"><Icon name="upload" size={22} /></span>
                            <strong>{t.drop_files}</strong>
                            <span>{t.drop_files_types.replace(':max', String(form.max_file_mb))}</span>
                        </button>
                        <input
                            ref={fileInputRef}
                            type="file"
                            multiple
                            className="sr-only"
                            tabIndex={-1}
                            onChange={(event) => {
                                addFiles(event.target.files ?? []);
                                event.target.value = '';
                            }}
                        />
                        {errors.attachments && <span className="mps-error">{errors.attachments}</span>}
                        {files.length > 0 && (
                            <div className="mps-files">
                                {files.map((file, index) => (
                                    <FileChip
                                        key={`${file.name}-${index}`}
                                        file={file}
                                        t={t}
                                        onRemove={() => setFiles((current) => current.filter((_, i) => i !== index))}
                                    />
                                ))}
                            </div>
                        )}
                    </section>

                    <section className="mps-section">
                        <SectionHead number={4} title={t.section_contact} copy={t.section_contact_copy} />
                        <div className="mps-prefs">
                            <label className="mps-pref">
                                <input
                                    type="checkbox"
                                    checked={notify}
                                    onChange={(event) => setNotify(event.target.checked)}
                                    data-testid="member-support-notify"
                                />
                                <span className="mps-pref-copy">
                                    <strong>{t.email_me_updates}</strong>
                                    <span>{t.email_me_updates_copy}</span>
                                </span>
                            </label>
                            <div className="mps-pref is-static">
                                <span className="mps-pref-check" aria-hidden="true"><Icon name="check" size={14} /></span>
                                <span className="mps-pref-copy">
                                    <strong>{t.inapp_updates} <em>{t.always_on}</em></strong>
                                    <span>{t.inapp_updates_copy}</span>
                                </span>
                            </div>
                        </div>
                    </section>

                    <div className="mps-form-foot">
                        <button type="button" className="mps-btn" onClick={saveDraft} data-testid="member-support-save-draft">
                            <Icon name="download" size={16} />
                            {t.save_draft}
                        </button>
                        <div className="mps-form-foot-right">
                            <a className="mps-btn" href={actions.index}>{t.cancel}</a>
                            <button type="submit" className="mps-btn is-primary" disabled={submitting} data-testid="member-support-submit">
                                <Icon name="send" size={16} />
                                {submitting ? t.submitting : t.submit_case}
                            </button>
                        </div>
                    </div>
                </form>

                <aside className="mps-rail">
                    <AccountPanel account={account} t={t} />

                    <section className="mpd-card mps-panel">
                        <h2 className="mps-panel-title"><Icon name="bulb" size={17} /> {t.before_title}</h2>
                        <ul className="mps-tips">
                            <li><Icon name="pencil" size={15} /> {t.tip_details}</li>
                            <li><Icon name="camera" size={15} /> {t.tip_screenshots}</li>
                            <li><Icon name="calendar" size={15} /> {t.tip_dates}</li>
                        </ul>
                    </section>

                    <section className="mpd-card mps-panel">
                        <h2 className="mps-panel-title">{t.topics_title}</h2>
                        <div className="mps-topics">
                            {topics.map((topic) => (
                                <button
                                    key={topic.label}
                                    type="button"
                                    className="mps-topic"
                                    onClick={() => applyTopic(topic)}
                                    data-testid="member-support-topic"
                                >
                                    {topic.label}
                                </button>
                            ))}
                        </div>
                    </section>

                    <section className="mpd-card mps-panel">
                        <h2 className="mps-panel-title">{t.next_title}</h2>
                        <ol className="mps-steps">
                            {nextSteps.map((step, index) => (
                                <li key={step.title} className={index === 0 ? 'is-first' : ''}>
                                    <span className="mps-step-marker" aria-hidden="true">
                                        {index === 0 ? <Icon name="check" size={13} /> : null}
                                    </span>
                                    <div>
                                        <strong>{step.title}</strong>
                                        <span>{step.copy}</span>
                                    </div>
                                </li>
                            ))}
                        </ol>
                    </section>

                    {help && (
                        <section className="mpd-card mps-panel mps-help">
                            <div className="mps-help-head">
                                <span className="mps-help-icon" aria-hidden="true"><Icon name="headset" size={20} /></span>
                                <div>
                                    <strong>{t.help_title}</strong>
                                    <span>{t.help_copy}</span>
                                </div>
                            </div>
                            <div className="mps-help-actions">
                                {help.phone && (
                                    <a className="mps-btn" href={`tel:${help.phone.replace(/\s+/g, '')}`}>
                                        <Icon name="phone" size={15} />
                                        {t.call_gym}
                                    </a>
                                )}
                                {help.email && (
                                    <a className="mps-btn is-primary" href={`mailto:${help.email}`}>
                                        <Icon name="mail" size={15} />
                                        {t.email_gym}
                                    </a>
                                )}
                            </div>
                        </section>
                    )}
                </aside>
            </div>
        </div>
    );
}
