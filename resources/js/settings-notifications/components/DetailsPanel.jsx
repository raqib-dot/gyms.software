import React, { useState } from 'react';
import { Eye, Mail, MessageSquare, Monitor, X } from 'lucide-react';
import { Spinner } from './ui.jsx';

const CHANNEL_META = [
    { key: 'email', icon: Mail, label: 'Email', note: 'Send via email' },
    { key: 'sms', icon: MessageSquare, label: 'SMS', note: 'Send via SMS' },
    { key: 'web', icon: Monitor, label: 'Web Notification', note: 'Show in web application' },
];

function PreviewDialog({ entry, onClose }) {
    return (
        <div className="nf-dialog-backdrop" role="presentation" onClick={onClose}>
            <div
                className="nf-dialog"
                role="dialog"
                aria-modal="true"
                aria-label={`Preview of ${entry.name}`}
                onClick={(event) => event.stopPropagation()}
            >
                <header>
                    <h3>Preview</h3>
                    <button type="button" className="nf-icon-btn" aria-label="Close preview" onClick={onClose}>
                        <X size={16} aria-hidden="true" />
                    </button>
                </header>
                <p className="nf-dialog-hint">Example of what your staff receive. Real notifications use the member and amount involved.</p>
                <div className="nf-preview-card">
                    <p className="nf-preview-kicker"><Monitor size={13} aria-hidden="true" /> Web notification</p>
                    <p className="nf-preview-title">{entry.sample?.title ?? entry.name}</p>
                    <p className="nf-preview-body">{entry.sample?.message ?? entry.description}</p>
                </div>
                <div className="nf-preview-card">
                    <p className="nf-preview-kicker"><Mail size={13} aria-hidden="true" /> Email</p>
                    <p className="nf-preview-title">Subject: {entry.sample?.title ?? entry.name}</p>
                    <p className="nf-preview-body">{entry.sample?.message ?? entry.description}</p>
                </div>
            </div>
        </div>
    );
}

export default function DetailsPanel({
    draft,
    entry,
    categories,
    staffRoles,
    canEdit,
    dirty,
    saving,
    errors,
    onField,
    onChannel,
    onSendTo,
    onRole,
    onOption,
    onSave,
}) {
    const [previewing, setPreviewing] = useState(false);

    if (!draft) {
        return (
            <aside className="nf-card nf-panel">
                <p className="nf-panel-empty">Pick a notification from the table to configure it.</p>
            </aside>
        );
    }

    const disabled = !canEdit || saving;

    return (
        <aside className="nf-card nf-panel" aria-label="Notification details">
            <header className="nf-panel-head">
                <div>
                    <h2>Notification Details</h2>
                    <p>Configure the selected notification.</p>
                </div>
                <button type="button" className="nf-btn" onClick={() => setPreviewing(true)}>
                    <Eye size={14} aria-hidden="true" />
                    Preview
                </button>
            </header>

            <div className="nf-field">
                <label htmlFor="nf-name">Notification Name</label>
                <input
                    id="nf-name"
                    className="nf-input"
                    type="text"
                    value={draft.name}
                    disabled={disabled}
                    aria-invalid={errors.name ? 'true' : undefined}
                    onChange={(event) => onField('name', event.target.value)}
                />
                {errors.name ? <p className="nf-error">{errors.name}</p> : null}
            </div>

            <div className="nf-field">
                <label htmlFor="nf-category">Category</label>
                <select
                    id="nf-category"
                    className="nf-select"
                    value={draft.category}
                    disabled={disabled}
                    onChange={(event) => onField('category', event.target.value)}
                >
                    {categories.map((category) => (
                        <option key={category.key} value={category.key}>{category.label}</option>
                    ))}
                </select>
            </div>

            <div className="nf-field">
                <label htmlFor="nf-description">Description</label>
                <textarea
                    id="nf-description"
                    className="nf-input nf-textarea"
                    rows={3}
                    value={draft.description}
                    disabled={disabled}
                    aria-invalid={errors.description ? 'true' : undefined}
                    onChange={(event) => onField('description', event.target.value)}
                />
                {errors.description ? <p className="nf-error">{errors.description}</p> : null}
            </div>

            <fieldset className="nf-field nf-fieldset">
                <legend>Delivery Channels</legend>
                {CHANNEL_META.map(({ key, icon: Icon, label, note }) => (
                    <label key={key} className="nf-check-row">
                        <input
                            type="checkbox"
                            checked={draft.channels[key]}
                            disabled={disabled}
                            onChange={(event) => onChannel(key, event.target.checked)}
                        />
                        <span className="nf-check-icon"><Icon size={15} aria-hidden="true" /></span>
                        <span className="nf-check-text">
                            <span>{label}</span>
                            <small>{note}</small>
                        </span>
                    </label>
                ))}
            </fieldset>

            <fieldset className="nf-field nf-fieldset">
                <legend>Send To (Staff)</legend>
                <div className="nf-radio-row">
                    <label>
                        <input
                            type="radio"
                            name="nf-send-to"
                            checked={draft.send_to === 'all'}
                            disabled={disabled}
                            onChange={() => onSendTo('all')}
                        />
                        <span>All Staff</span>
                    </label>
                    <label>
                        <input
                            type="radio"
                            name="nf-send-to"
                            checked={draft.send_to === 'roles'}
                            disabled={disabled}
                            onChange={() => onSendTo('roles')}
                        />
                        <span>Specific Staff Roles</span>
                    </label>
                </div>
                {draft.send_to === 'roles' ? (
                    <div className="nf-role-list">
                        {staffRoles.map((role) => (
                            <label key={role.key} className="nf-check-row">
                                <input
                                    type="checkbox"
                                    checked={draft.roles.includes(role.key)}
                                    disabled={disabled}
                                    onChange={(event) => onRole(role.key, event.target.checked)}
                                />
                                <span className="nf-check-text"><span>{role.label}</span></span>
                            </label>
                        ))}
                        {errors.roles ? <p className="nf-error">{errors.roles}</p> : null}
                    </div>
                ) : null}
            </fieldset>

            <fieldset className="nf-field nf-fieldset">
                <legend>Additional Options</legend>
                <label className="nf-check-row">
                    <input
                        type="checkbox"
                        checked={draft.options.include_member_details}
                        disabled={disabled}
                        onChange={(event) => onOption('include_member_details', event.target.checked)}
                    />
                    <span className="nf-check-text"><span>Include member details</span></span>
                </label>
                <label className="nf-check-row">
                    <input
                        type="checkbox"
                        checked={draft.options.include_support_contact}
                        disabled={disabled}
                        onChange={(event) => onOption('include_support_contact', event.target.checked)}
                    />
                    <span className="nf-check-text"><span>Include platform support contact</span></span>
                </label>
            </fieldset>

            {canEdit ? (
                <button
                    type="button"
                    className="nf-btn nf-btn-primary nf-save"
                    disabled={saving || !dirty}
                    onClick={onSave}
                >
                    {saving ? <Spinner /> : null}
                    Save Changes
                </button>
            ) : (
                <p className="nf-hint">You can see these settings but not change them. Ask your gym owner for access.</p>
            )}

            {previewing ? <PreviewDialog entry={{ ...entry, ...draft }} onClose={() => setPreviewing(false)} /> : null}
        </aside>
    );
}
