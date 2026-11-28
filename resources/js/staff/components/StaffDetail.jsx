import React, { useEffect, useState } from 'react';
import { Mail, Phone, X } from 'lucide-react';

import { Avatar, RolePill, StatusPill } from './StaffBits';

function Field({ label, children }) {
    return (
        <div className="stf-field">
            <span className="stf-field-label">{label}</span>
            <div className="stf-field-value">{children}</div>
        </div>
    );
}

function Section({ title, children }) {
    return (
        <section className="stf-detail-section">
            <h3>{title}</h3>
            {children}
        </section>
    );
}

export default function StaffDetail({ person, roleOptions, classesEnabled, busy, onClose, onSaveRole, onRemove, onShowRoles }) {
    const [role, setRole] = useState(person.role.key);

    useEffect(() => setRole(person.role.key), [person.id, person.role.key]);

    const roleChanged = role !== person.role.key;

    return (
        <aside className="stf-detail" aria-label={`${person.name} details`}>
            <header className="stf-detail-head">
                <Avatar person={person} size="lg" />
                <div className="stf-stack">
                    <h2>{person.name}</h2>
                    <div className="stf-detail-pills">
                        <RolePill role={person.role} />
                        <StatusPill status={person.status} />
                    </div>
                </div>
                <button type="button" className="stf-icon-button" aria-label="Close details" onClick={onClose}>
                    <X size={16} aria-hidden="true" />
                </button>
            </header>

            <div className="stf-detail-body">
                <Section title="Contact">
                    <div className="stf-detail-contact">
                        <a href={`mailto:${person.email}`}>
                            <Mail size={14} aria-hidden="true" />
                            {person.email}
                        </a>
                        {person.phone
                            ? (
                                <a href={`tel:${person.phone}`}>
                                    <Phone size={14} aria-hidden="true" />
                                    {person.phone}
                                </a>
                            )
                            : <span className="stf-quiet">No phone number saved</span>}
                    </div>
                    <Field label="Joined">{person.joined.label}</Field>
                </Section>

                {classesEnabled && (
                    <Section title="Classes today">
                        {person.today.count === 0
                            ? <p className="stf-quiet">Nothing on the schedule today.</p>
                            : (
                                <ul className="stf-session-list">
                                    {person.today.sessions.map((session) => (
                                        <li key={session.id}>
                                            <span className="stf-strong">{session.time_label}</span>
                                            <span>{session.name}</span>
                                            <span className="stf-quiet">
                                                {session.capacity > 0
                                                    ? `${session.booked}/${session.capacity} booked`
                                                    : `${session.booked} booked`}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                    </Section>
                )}

                <Section title="Can open">
                    <div className="stf-chip-row">
                        {person.access.areas.length === 0
                            ? <span className="stf-quiet">Dashboard only</span>
                            : person.access.areas.map((area) => (
                                <span className="stf-chip" key={area}>{area}</span>
                            ))}
                    </div>
                    <button type="button" className="stf-link" onClick={onShowRoles}>
                        Compare what each role opens
                    </button>
                </Section>

                <Section title="Security">
                    <Field label="Two-factor">
                        {person.security.two_factor ? 'On' : 'Off'}
                    </Field>
                    <Field label="Last signed in">
                        {person.last_active.label}
                        {person.last_login_ip && <span className="stf-quiet"> from {person.last_login_ip}</span>}
                    </Field>
                    {person.security.must_change_password && (
                        <p className="stf-note">Must set a new password at next sign-in.</p>
                    )}
                </Section>

                {person.emergency_contact && (
                    <Section title="Emergency contact">
                        <Field label={person.emergency_contact.relationship || 'Contact'}>
                            {person.emergency_contact.name}
                            {person.emergency_contact.phone && (
                                <span className="stf-quiet"> · {person.emergency_contact.phone}</span>
                            )}
                        </Field>
                    </Section>
                )}

                {person.specializations.length > 0 && (
                    <Section title="Specialisms">
                        <div className="stf-chip-row">
                            {person.specializations.map((item) => (
                                <span className="stf-chip" key={item}>{item}</span>
                            ))}
                        </div>
                    </Section>
                )}

                {person.can_manage
                    ? (
                        <Section title="Manage">
                            <div className="stf-role-form">
                                <select
                                    className="stf-select"
                                    value={role}
                                    aria-label={`Role for ${person.name}`}
                                    disabled={busy}
                                    onChange={(event) => setRole(event.target.value)}
                                >
                                    {roleOptions.map((option) => (
                                        <option key={option.value} value={option.value}>{option.label}</option>
                                    ))}
                                </select>
                                <button
                                    type="button"
                                    className="stf-button stf-button-primary"
                                    disabled={busy || !roleChanged}
                                    onClick={() => onSaveRole(person, role)}
                                >
                                    Save role
                                </button>
                            </div>
                            <button
                                type="button"
                                className="stf-button stf-button-danger-quiet"
                                disabled={busy}
                                onClick={() => onRemove(person)}
                            >
                                Remove from gym
                            </button>
                        </Section>
                    )
                    : (
                        <p className="stf-note">
                            {person.is_self
                                ? 'You cannot change your own role or remove yourself.'
                                : 'The gym owner account cannot be changed from here.'}
                        </p>
                    )}
            </div>
        </aside>
    );
}
