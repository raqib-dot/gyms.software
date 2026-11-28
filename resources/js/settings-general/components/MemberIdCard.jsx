import React from 'react';
import { ShieldCheck } from 'lucide-react';
import { Card, Field, TextInput, Toggle } from './ui.jsx';

export default function MemberIdCard({ memberIds, errors, disabled, onChange }) {
    const next = Math.max(1, Number.parseInt(memberIds.next_number, 10) || 1);
    const prefix = memberIds.prefix ?? '';
    const example = `${prefix}${next}, ${prefix}${next + 1}, ${prefix}${next + 2}`;

    return (
        <Card
            id="gs-member-ids"
            title="Member IDs"
            description="The number each new member is given."
        >
            <div className="gs-member-ids">
                <div className="gs-member-ids-head">
                    <span className="gs-shield" aria-hidden="true"><ShieldCheck size={19} /></span>
                    <div style={{ flex: 1, minWidth: 0 }}>
                        <h3>Number members in order</h3>
                        <p>New members get the next number in your own sequence. Leave this off and each one gets a random ID.</p>
                    </div>
                    <Toggle
                        checked={Boolean(memberIds.auto_generate)}
                        disabled={disabled}
                        label="Number members in order"
                        onChange={(value) => onChange('auto_generate', value)}
                    />
                </div>

                <div className="gs-member-ids-fields">
                    <Field label="Prefix (optional)" htmlFor="gs-member-prefix" error={errors['member_ids.prefix']}>
                        <TextInput
                            id="gs-member-prefix"
                            value={prefix}
                            maxLength={12}
                            placeholder="IPF"
                            disabled={disabled || !memberIds.auto_generate}
                            error={errors['member_ids.prefix']}
                            onChange={(value) => onChange('prefix', value.toUpperCase())}
                        />
                    </Field>

                    <Field label="Next number" htmlFor="gs-member-next" error={errors['member_ids.next_number']}>
                        <TextInput
                            id="gs-member-next"
                            type="number"
                            min="1"
                            value={memberIds.next_number}
                            disabled={disabled || !memberIds.auto_generate}
                            error={errors['member_ids.next_number']}
                            onChange={(value) => onChange('next_number', value)}
                        />
                    </Field>

                    {memberIds.auto_generate ? (
                        <p className="gs-example">Next three members: {example}</p>
                    ) : null}
                </div>
            </div>
        </Card>
    );
}
