import React from 'react';
import { HeartPulse } from 'lucide-react';
import { SectionCard, SelectField, TextField } from '../../members-create/components/fields';

const RELATIONSHIPS = ['Spouse', 'Partner', 'Parent', 'Sibling', 'Child', 'Friend', 'Guardian', 'Other'];

export default function EmergencySection({ form, errors, onChange }) {
    const current = form.emergency_contact_relationship;
    const options = RELATIONSHIPS.includes(current) || current === ''
        ? RELATIONSHIPS
        : [current, ...RELATIONSHIPS];

    return (
        <SectionCard id="me-section-emergency" icon={HeartPulse} title="3. Emergency Contact">
            <div className="mc-grid-3">
                <TextField
                    name="emergency_contact_name"
                    label="Contact Name"
                    value={form.emergency_contact_name}
                    error={errors.emergency_contact_name}
                    onChange={onChange}
                />
                <TextField
                    name="emergency_contact_phone"
                    label="Contact Phone"
                    type="tel"
                    value={form.emergency_contact_phone}
                    error={errors.emergency_contact_phone}
                    onChange={onChange}
                />
                <SelectField
                    name="emergency_contact_relationship"
                    label="Relationship"
                    value={current}
                    error={errors.emergency_contact_relationship}
                    onChange={onChange}
                >
                    <option value="">—</option>
                    {options.map((relationship) => (
                        <option key={relationship} value={relationship}>{relationship}</option>
                    ))}
                </SelectField>
            </div>
        </SectionCard>
    );
}
