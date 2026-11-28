import React from 'react';
import { HeartPulse } from 'lucide-react';
import { SectionCard, TextField } from './fields';

export default function EmergencySection({ form, errors, onChange }) {
    return (
        <SectionCard
            id="mc-section-emergency"
            icon={HeartPulse}
            title="Emergency Contact"
            sub="Person to contact in case of emergency"
        >
            <div className="mc-grid-3">
                <TextField
                    name="emergency_contact_name"
                    label="Contact Name"
                    placeholder="e.g. Jane Doe"
                    value={form.emergency_contact_name}
                    error={errors.emergency_contact_name}
                    onChange={onChange}
                />
                <TextField
                    name="emergency_contact_phone"
                    label="Contact Phone"
                    type="tel"
                    placeholder="e.g. +1 555 987 6543"
                    value={form.emergency_contact_phone}
                    error={errors.emergency_contact_phone}
                    onChange={onChange}
                />
                <TextField
                    name="emergency_contact_relationship"
                    label="Relationship"
                    optionalTag="optional"
                    placeholder="e.g. Spouse"
                    value={form.emergency_contact_relationship}
                    error={errors.emergency_contact_relationship}
                    onChange={onChange}
                />
            </div>
        </SectionCard>
    );
}
