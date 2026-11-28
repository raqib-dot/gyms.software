import React from 'react';
import { User } from 'lucide-react';
import { CheckRow, SectionCard, SelectField, TextField, TextareaField } from '../../members-create/components/fields';

export default function PersonalSection({ form, errors, onChange, security, dobMax }) {
    return (
        <SectionCard id="me-section-personal" icon={User} title="1. Personal Information">
            <div className="mc-grid-3">
                <TextField
                    name="first_name"
                    label="First Name"
                    required
                    value={form.first_name}
                    error={errors.first_name}
                    onChange={onChange}
                />
                <TextField
                    name="last_name"
                    label="Last Name"
                    required
                    value={form.last_name}
                    error={errors.last_name}
                    onChange={onChange}
                />
                <TextField
                    name="email"
                    label="Email Address"
                    type="email"
                    required
                    value={form.email}
                    error={errors.email}
                    onChange={onChange}
                />
            </div>

            <div className="mc-grid-3">
                <TextField
                    name="phone"
                    label="Phone Number"
                    type="tel"
                    value={form.phone}
                    error={errors.phone}
                    onChange={onChange}
                />
                <TextField
                    name="date_of_birth"
                    label="Date of Birth"
                    type="date"
                    max={dobMax}
                    value={form.date_of_birth}
                    error={errors.date_of_birth}
                    onChange={onChange}
                />
                <div className="me-gender-student">
                    <SelectField
                        name="gender"
                        label="Gender"
                        value={form.gender}
                        error={errors.gender}
                        onChange={onChange}
                    >
                        <option value="">—</option>
                        <option value="Male">Male</option>
                        <option value="Female">Female</option>
                    </SelectField>
                    <CheckRow
                        name="is_student"
                        label="Student"
                        sub="Used for Reach targeting & student reporting"
                        checked={form.is_student}
                        onChange={onChange}
                    />
                </div>
            </div>

            <div className="mc-grid-2 mc-consent-grid">
                <div className="me-consent-box">
                    <CheckRow
                        name="transactional_consent"
                        label="Send essential member emails"
                        required
                        sub="Required for membership, booking, billing, access, and support."
                        checked={form.transactional_consent}
                        error={errors.transactional_consent}
                        onChange={onChange}
                    />
                    <CheckRow
                        name="marketing_consent"
                        label="Marketing email consent"
                        sub="Optional offers, class updates, and gym announcements."
                        checked={form.marketing_consent}
                        onChange={onChange}
                    />
                </div>
                <div className="me-consent-box">
                    <CheckRow
                        name="sms_consent_given"
                        label="SMS consent granted"
                        sub="Use this when the member has agreed to receive SMS from the gym. Changing the phone number resets verification."
                        checked={form.sms_consent_given}
                        onChange={onChange}
                    />
                </div>
            </div>

            <div className="me-chip-strip">
                <div className="me-chip-cell">
                    <p className="me-chip-head">
                        Verified Phone
                        <span className={`mc-badge ${security.phoneVerified ? 'is-green' : 'is-gray'}`}>{security.phoneVerified ? 'Yes' : 'No'}</span>
                    </p>
                    <p className="me-chip-sub">{form.phone || 'No phone number on file'}</p>
                </div>
                <div className="me-chip-cell">
                    <p className="me-chip-head">
                        Consent
                        {security.smsOptedOut ? (
                            <span className="mc-badge is-red">Opted out</span>
                        ) : (
                            <span className={`mc-badge ${security.smsConsent ? 'is-green' : 'is-gray'}`}>{security.smsConsent ? 'Granted' : 'Not granted'}</span>
                        )}
                    </p>
                    <p className="me-chip-sub">
                        {security.smsOptedOut
                            ? 'Member opted out of SMS. Only tick SMS consent if they ask for texts again.'
                            : (security.smsConsent ? 'Member opted in for SMS' : 'Member has not opted in for SMS')}
                    </p>
                </div>
                <div className="me-chip-cell">
                    <p className="me-chip-head">
                        Opted Out
                        <span className={`mc-badge ${security.smsOptedOut ? 'is-red' : 'is-gray'}`}>{security.smsOptedOut ? 'Yes' : 'No'}</span>
                    </p>
                    <p className="me-chip-sub">{security.smsOptedOut ? 'SMS notifications blocked' : 'SMS notifications enabled'}</p>
                </div>
            </div>

            <TextareaField
                name="address"
                label="Address"
                rows={2}
                value={form.address}
                error={errors.address}
                onChange={onChange}
            />
        </SectionCard>
    );
}
