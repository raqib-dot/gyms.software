import React from 'react';
import { Hash, MapPin, ReceiptText, UserRound } from 'lucide-react';
import { CopyButton, Field, SectionCard } from './bits';

export default function DetailsCard({ details }) {
    return (
        <SectionCard number={4} title="Payment Metadata">
            <div className="ps-field-grid" style={{ gridTemplateColumns: 'minmax(0, 1fr)' }}>
                <Field label="Recorded by">
                    <UserRound size={13} aria-hidden="true" />
                    {details.recorded_by}
                </Field>

                <Field label="Location">
                    <MapPin size={13} aria-hidden="true" />
                    {details.location}
                </Field>

                <Field label="Transaction" muted={!details.transaction_number}>
                    <Hash size={13} aria-hidden="true" />
                    {details.transaction_number ?? '—'}
                </Field>

                <Field label="Receipt number">
                    <ReceiptText size={13} aria-hidden="true" />
                    <span className="ps-mono">{details.receipt_number}</span>
                    <CopyButton text={details.receipt_number} label="Copy receipt number" />
                </Field>
            </div>
        </SectionCard>
    );
}
