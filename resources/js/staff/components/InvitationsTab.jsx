import React, { useState } from 'react';
import { MailPlus } from 'lucide-react';

import { EmptyBlock } from './StaffBits';

const BLANK = { first_name: '', last_name: '', email: '', role: '' };

function InviteForm({ roleOptions, seats, busy, onSubmit }) {
    const [form, setForm] = useState(() => ({ ...BLANK, role: roleOptions[0]?.value ?? '' }));

    const update = (key) => (event) => setForm((current) => ({ ...current, [key]: event.target.value }));

    const submit = async (event) => {
        event.preventDefault();
        const sent = await onSubmit(form);

        if (sent) {
            setForm({ ...BLANK, role: roleOptions[0]?.value ?? '' });
        }
    };

    return (
        <form className="stf-panel stf-invite-form" onSubmit={submit}>
            <header className="stf-panel-head">
                <div>
                    <h2>Invite staff</h2>
                    <p>They get an email with a link that expires. Their account is created when they accept.</p>
                </div>
            </header>

            <div className="stf-form-grid">
                <label>
                    <span>First name</span>
                    <input type="text" value={form.first_name} onChange={update('first_name')} required maxLength={100} />
                </label>
                <label>
                    <span>Last name</span>
                    <input type="text" value={form.last_name} onChange={update('last_name')} required maxLength={100} />
                </label>
                <label>
                    <span>Email</span>
                    <input type="email" value={form.email} onChange={update('email')} required />
                </label>
                <label>
                    <span>Role</span>
                    <select value={form.role} onChange={update('role')} required>
                        {roleOptions.map((option) => (
                            <option key={option.value} value={option.value}>{option.label}</option>
                        ))}
                    </select>
                </label>
            </div>

            {seats && (
                <p className="stf-note">
                    {seats.remaining > 0
                        ? `${seats.used} of ${seats.max} ${seats.role.toLowerCase()} accounts used on your plan.`
                        : `All ${seats.max} ${seats.role.toLowerCase()} accounts on your plan are in use. Upgrade to add more.`}
                </p>
            )}

            <button type="submit" className="stf-button stf-button-primary" disabled={busy}>
                {busy ? 'Sending…' : 'Send invitation'}
            </button>
        </form>
    );
}

export default function InvitationsTab({ invitations, inviteEmails, roleOptions, seats, busy, onInvite, onResend, onCancel }) {
    return (
        <div className="stf-invite-layout">
            <InviteForm roleOptions={roleOptions} seats={seats} busy={busy} onSubmit={onInvite} />

            <section className="stf-panel">
                <header className="stf-panel-head">
                    <div>
                        <h2>Waiting to be accepted</h2>
                        <p>Resending sends a new link. The old one stops working.</p>
                    </div>
                </header>

                {invitations.length === 0
                    ? <EmptyBlock icon={MailPlus} title="No invitations outstanding" body="Invitations you send appear here until they are accepted or cancelled." />
                    : (
                        <ul className="stf-invite-list">
                            {invitations.map((invitation) => (
                                <li key={invitation.id}>
                                    <div className="stf-stack">
                                        <span className="stf-strong">
                                            {invitation.name}
                                            <span className="stf-tag" data-tone={invitation.expired ? 'red' : 'amber'}>
                                                {invitation.expired ? 'Expired' : 'Pending'}
                                            </span>
                                        </span>
                                        <span className="stf-quiet">{invitation.email} · {invitation.role.label}</span>
                                        <span className="stf-quiet">
                                            {[invitation.sent_label, invitation.expires_label].filter(Boolean).join(' · ')}
                                        </span>
                                    </div>
                                    <div className="stf-invite-actions">
                                        <button
                                            type="button"
                                            className="stf-button stf-button-secondary"
                                            disabled={busy}
                                            onClick={() => onResend(invitation)}
                                        >
                                            Resend
                                        </button>
                                        <button
                                            type="button"
                                            className="stf-button stf-button-danger-quiet"
                                            disabled={busy}
                                            onClick={() => onCancel(invitation)}
                                        >
                                            Cancel
                                        </button>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
            </section>

            <section className="stf-panel">
                <header className="stf-panel-head">
                    <div>
                        <h2>Invitation emails</h2>
                        <p>Whether each invitation email reached its recipient.</p>
                    </div>
                </header>

                {inviteEmails.length === 0
                    ? <EmptyBlock title="No invitation emails yet" />
                    : (
                        <ul className="stf-email-list">
                            {inviteEmails.map((log) => (
                                <li key={log.id}>
                                    <div className="stf-stack">
                                        <span className="stf-strong">{log.name}</span>
                                        <span className="stf-quiet">{log.email}</span>
                                        {log.error && <span className="stf-error-text">{log.error}</span>}
                                    </div>
                                    <div className="stf-email-meta">
                                        <span className="stf-tag" data-tone={log.status === 'failed' || log.status === 'bounced' ? 'red' : 'green'}>
                                            {log.status_label}
                                        </span>
                                        <span className="stf-quiet">{log.at_label}</span>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
            </section>
        </div>
    );
}
