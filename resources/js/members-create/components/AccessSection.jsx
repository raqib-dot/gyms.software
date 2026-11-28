import React from 'react';
import { Info, KeyRound } from 'lucide-react';
import { SectionCard, ToggleTile } from './fields';

export default function AccessSection({ innerRef, form, onChange }) {
    return (
        <SectionCard
            id="mc-section-access"
            innerRef={innerRef}
            icon={KeyRound}
            title="Access Credentials"
            sub="PIN code for kiosk check-in."
        >
            {form.pin_enabled ? (
                <div className="mc-banner">
                    <Info size={15} aria-hidden="true" />
                    <p>A unique 5-digit PIN will be auto-generated and shown after creating the member.</p>
                </div>
            ) : (
                <div className="mc-banner is-muted">
                    <Info size={15} aria-hidden="true" />
                    <p>No PIN will be generated. You can add one later with “Reset PIN” on the member's profile.</p>
                </div>
            )}

            <div className="mc-toggle-grid">
                <ToggleTile
                    name="pin_enabled"
                    label="Enable PIN check-in"
                    sub="Allow member to check in using PIN at the kiosk."
                    checked={form.pin_enabled}
                    onChange={onChange}
                />
                <ToggleTile
                    name="enroll_fingerprint"
                    label="Enroll fingerprint later"
                    sub="Open fingerprint enrollment right after the member is created."
                    checked={form.enroll_fingerprint}
                    onChange={onChange}
                />
                <ToggleTile
                    name="photo_required"
                    label="Capture sign-up photo required"
                    sub="Require a photo before the member can be created."
                    checked={form.photo_required}
                    onChange={onChange}
                />
            </div>
        </SectionCard>
    );
}
