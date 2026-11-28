import React from 'react';
import { UserRound } from 'lucide-react';
import { CheckRow, SectionCard, SelectField, TextField, TextareaField } from './fields';

export default function PersonalSection({ innerRef, form, errors, onChange, dobMax }) {
    return (
        <SectionCard
            id="mc-section-personal"
            innerRef={innerRef}
            icon={UserRound}
            title="Personal Information"
            sub="Enter the member's basic information"
        >
            <div className="mc-grid-2">
                <TextField
                    name="first_name"
                    label="First Name"
                    required
                    placeholder="e.g. John"
                    value={form.first_name}
                    error={errors.first_name}
                    onChange={onChange}
                    autoComplete="given-name"
                />
                <TextField
                    name="last_name"
                    label="Last Name"
                    required
                    placeholder="e.g. Doe"
                    value={form.last_name}
                    error={errors.last_name}
                    onChange={onChange}
                    autoComplete="family-name"
                />
            </div>

            <TextField
                name="email"
                label="Email Address"
                type="email"
                required
                placeholder="e.g. john.doe@email.com"
                value={form.email}
                error={errors.email}
                onChange={onChange}
                autoComplete="email"
            />

            <div className="mc-grid-2">
                <TextField
                    name="phone"
                    label="Phone Number"
                    type="tel"
                    placeholder="e.g. +1 555 123 4567"
                    value={form.phone}
                    error={errors.phone}
                    onChange={onChange}
                    autoComplete="tel"
                />
                <TextField
                    name="date_of_birth"
                    label="Date of Birth"
                    type="date"
                    required
                    max={dobMax}
                    value={form.date_of_birth}
                    error={errors.date_of_birth}
                    onChange={onChange}
                />
            </div>

            <div className="mc-grid-2">
                <SelectField
                    name="gender"
                    label="Gender"
                    value={form.gender}
                    error={errors.gender}
                    onChange={onChange}
                >
                    <option value="">Select gender</option>
                    <option value="Male">Male</option>
                    <option value="Female">Female</option>
                </SelectField>

                <div className="mc-field mc-field-checkpad">
                    <CheckRow
                        name="is_student"
                        label="Student"
                        sub="Used for Reach targeting and student-plan reporting."
                        checked={form.is_student}
                        onChange={onChange}
                    />
                </div>
            </div>

            <div className="mc-grid-2 mc-consent-grid">
                <CheckRow
                    name="sms_consent_given"
                    label="SMS consent granted"
                    sub="Tick this only if the member has agreed to receive SMS from the gym."
                    checked={form.sms_consent_given}
                    onChange={onChange}
                />
                <CheckRow
                    name="transactional_consent"
                    label="Essential email consent"
                    required
                    sub="Required for membership notices, booking updates, receipts, password resets, and account support."
                    checked={form.transactional_consent}
                    error={errors.transactional_consent}
                    onChange={onChange}
                />
                <CheckRow
                    name="marketing_consent"
                    label="Marketing email consent"
                    sub="Optional offers, announcements, and gym updates."
                    checked={form.marketing_consent}
                    onChange={onChange}
                />
            </div>

            <TextareaField
                name="address"
                label="Address"
                rows={2}
                placeholder="e.g. 123 Fitness St, Health City, CA 90210, USA"
                value={form.address}
                error={errors.address}
                onChange={onChange}
            />
        </SectionCard>
    );
}
