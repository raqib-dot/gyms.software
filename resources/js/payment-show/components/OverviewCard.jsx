import React from 'react';
import { Banknote, Calendar, Clock3, CreditCard, Landmark, Wallet } from 'lucide-react';
import { Chip, CopyButton, Field, SectionCard } from './bits';

const METHOD_ICONS = {
    cash: Banknote,
    card: CreditCard,
    direct_debit: Landmark,
    bank_transfer: Landmark,
};

/** GoCardless's own status for the collection, and for each refund on it. */
function GoCardlessStatus({ gocardless }) {
    return (
        <div className="ps-gocardless">
            <p className="ps-gocardless-title">At GoCardless</p>
            <div className="ps-field-grid">
                <Field label="GoCardless status">
                    <Chip tone={gocardless.status.tone}>{gocardless.status.label}</Chip>
                </Field>

                <Field label="Last update" muted={!gocardless.status_at}>
                    {gocardless.status_at ?? '—'}
                </Field>

                {gocardless.payout_id && (
                    <Field label="Payout">
                        <span className="ps-mono">{gocardless.payout_id}</span>
                        <CopyButton text={gocardless.payout_id} label="Copy payout ID" />
                    </Field>
                )}

                {gocardless.instalment_schedule_id && (
                    <Field label="Instalment plan">
                        <span className="ps-mono">{gocardless.instalment_schedule_id}</span>
                    </Field>
                )}
            </div>

            {gocardless.success_plus_retry && (
                <p className="ps-gocardless-note">
                    This collection failed, and GoCardless Success+ will try it again on the day the member is most likely to pay.
                </p>
            )}

            {gocardless.refunds.length > 0 && (
                <div className="ps-entries ps-gocardless-refunds">
                    {gocardless.refunds.map((refund) => (
                        <div className="ps-entry" key={refund.id}>
                            <span className="ps-mono">{refund.id}</span>
                            {refund.amount && <span className="ps-entry-amount">{refund.amount}</span>}
                            <Chip tone={refund.status.tone}>{refund.status.label}</Chip>
                            <span className="ps-entry-when">{refund.when ?? ''}</span>
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}

export default function OverviewCard({ overview }) {
    const MethodIcon = METHOD_ICONS[overview.method?.key] ?? Wallet;
    const methodExtra = [overview.method?.brand, overview.method?.last_four ? `•••• ${overview.method.last_four}` : null]
        .filter(Boolean)
        .join(' ');

    return (
        <SectionCard number={1} title="Payment Overview">
            <div className="ps-field-grid">
                <Field label="Provider payment ID" muted={!overview.provider_payment_id}>
                    {overview.provider_payment_id ? (
                        <>
                            <span className="ps-mono">{overview.provider_payment_id}</span>
                            <CopyButton text={overview.provider_payment_id} label="Copy provider payment ID" />
                        </>
                    ) : '—'}
                </Field>

                <Field label="Created">
                    <Calendar size={13} aria-hidden="true" />
                    {overview.created ?? '—'}
                </Field>

                <Field label="Provider mandate ID" muted={!overview.provider_mandate_id}>
                    {overview.provider_mandate_id ? (
                        <>
                            <span className="ps-mono">{overview.provider_mandate_id}</span>
                            <CopyButton text={overview.provider_mandate_id} label="Copy provider mandate ID" />
                        </>
                    ) : '—'}
                </Field>

                <Field label="Processed" muted={!overview.processed}>
                    <Clock3 size={13} aria-hidden="true" />
                    {overview.processed ?? (overview.scheduled ? `Due ${overview.scheduled}` : 'Not yet processed')}
                </Field>

                <Field label="Payment method">
                    <MethodIcon size={13} aria-hidden="true" />
                    {overview.method?.label}
                    {methodExtra && <span style={{ fontWeight: 500 }}>{methodExtra}</span>}
                </Field>

                <Field label="Currency">{overview.currency}</Field>

                <Field label="Source">{overview.source}</Field>

                <div>
                    <p className="ps-field-label">Status chips</p>
                    <div className="ps-chip-row">
                        {(overview.chips ?? []).map((chip) => (
                            <Chip key={chip.label} tone={chip.tone}>{chip.label}</Chip>
                        ))}
                    </div>
                </div>
            </div>

            {overview.gocardless && <GoCardlessStatus gocardless={overview.gocardless} />}

            {overview.failure && (
                <div className="ps-failure">
                    <strong>Failure reason:</strong> {overview.failure.reason}
                    {overview.failure.code && <> (code {overview.failure.code})</>}
                    {overview.failure.next_retry && <> — next retry {overview.failure.next_retry}</>}
                </div>
            )}
        </SectionCard>
    );
}
