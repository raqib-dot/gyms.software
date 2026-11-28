import React, { useState } from 'react';
import { Check, Dumbbell, NotebookPen, ReceiptText, Star } from 'lucide-react';
import { Badge, SectionCard, postJson, reloadWithToast } from './bits';

export function PlanFeaturesCard({ features }) {
    if (features.length === 0) {
        return null;
    }

    return (
        <SectionCard icon={Star} iconTone="purple" title="Plan Features">
            <div style={{ position: 'relative' }}>
                <ul className="msd-features">
                    {features.map((feature, index) => (
                        <li key={index} data-enabled={feature.enabled ? 'true' : 'false'}>
                            <span className="msd-feature-check" aria-hidden="true">
                                <Check size={12} />
                            </span>
                            {feature.label}
                        </li>
                    ))}
                </ul>
                <span className="msd-features-art" aria-hidden="true">
                    <Dumbbell size={34} />
                </span>
            </div>
        </SectionCard>
    );
}

export function BillingSnapshotCard({ payload, notify }) {
    const { billing, membership, permissions, urls } = payload;
    const [autoRenew, setAutoRenew] = useState(membership.autoRenew);
    const [renewalSource, setRenewalSource] = useState(membership.renewalSourceLabel ?? null);
    const [saving, setSaving] = useState(false);

    const toggleAutoRenew = async () => {
        const next = !autoRenew;
        setSaving(true);
        try {
            const data = await postJson(urls.autoRenew, { auto_renew: next });
            setAutoRenew(Boolean(data.autoRenew));
            setRenewalSource(data.renewalSourceLabel ?? null);
            // The toggle moves the end and next billing dates, can withdraw a
            // cancellation and can leave the member needing a card, so the
            // whole page is reloaded, as the Actions card does.
            reloadWithToast(data.message ?? 'Auto-renew updated.');
        } catch (error) {
            notify(error.message, 'red');
            setSaving(false);
        }
    };

    return (
        <SectionCard icon={ReceiptText} title="Billing Snapshot">
            <dl className="msd-billing-rows">
                <div className="msd-billing-row">
                    <dt>Next Payment Due</dt>
                    <dd>
                        {billing.nextDueLabel ?? '—'}
                        {billing.nextDueRelative && <small>({billing.nextDueRelative})</small>}
                    </dd>
                </div>
                <div className="msd-billing-row">
                    <dt>Amount Due</dt>
                    <dd>{billing.amountDueLabel}</dd>
                </div>
                <div className="msd-billing-row">
                    <dt>Billing Cycle</dt>
                    <dd>{billing.cycleLabel}</dd>
                </div>
                <div className="msd-billing-row">
                    <dt>Payment Method</dt>
                    <dd>{billing.methodLabel}</dd>
                </div>
                {membership.pastDue && (
                    <div className="msd-billing-row" data-testid="membership-past-due">
                        <dt>Last payment</dt>
                        <dd>
                            <Badge tone="red">Failed{membership.pastDue.sinceLabel ? ` on ${membership.pastDue.sinceLabel}` : ''}</Badge>
                            {membership.pastDue.reason && <small>({membership.pastDue.reason})</small>}
                        </dd>
                    </div>
                )}
                {membership.isContract && (
                    <div className="msd-billing-row">
                        <dt>Contract</dt>
                        <dd>
                            {membership.contractEndsLabel ? `Until ${membership.contractEndsLabel}` : 'Fixed term'}
                            {membership.contractThen && <small>({membership.contractThen})</small>}
                        </dd>
                    </div>
                )}
                <div className="msd-billing-row">
                    <dt>Renewal</dt>
                    <dd style={{ display: 'flex', alignItems: 'center', gap: 10, flexWrap: 'wrap' }}>
                        <Badge tone={autoRenew ? 'green' : 'gray'}>{autoRenew ? 'Automatic' : 'Pay at the gym'}</Badge>
                        {permissions.canToggleAutoRenew && (
                            <button
                                type="button"
                                className="msd-toggle"
                                role="switch"
                                aria-checked={autoRenew ? 'true' : 'false'}
                                aria-label="Toggle automatic renewal"
                                disabled={saving}
                                onClick={toggleAutoRenew}
                            />
                        )}
                        {!permissions.canToggleAutoRenew && permissions.renewalLockedReason && (
                            <small>{permissions.renewalLockedReason}</small>
                        )}
                        {membership.needsPaymentMethod && autoRenew && (
                            <small>No card or Direct Debit on file yet.</small>
                        )}
                        {renewalSource && <small data-testid="membership-renewal-source">{renewalSource}</small>}
                    </dd>
                </div>
            </dl>
        </SectionCard>
    );
}

export function NotesCard({ payload, notify }) {
    const { membership, urls } = payload;
    const [notes, setNotes] = useState(membership.notes);
    const [savedNotes, setSavedNotes] = useState(membership.notes);
    const [updatedLabel, setUpdatedLabel] = useState(membership.notesUpdatedLabel);
    const [saving, setSaving] = useState(false);

    const dirty = notes !== savedNotes;

    const save = async () => {
        setSaving(true);
        try {
            const data = await postJson(urls.notes, { notes: notes.trim() === '' ? null : notes });
            setSavedNotes(data.notes ?? '');
            setNotes(data.notes ?? '');
            setUpdatedLabel(data.updatedLabel ?? updatedLabel);
            notify(data.message ?? 'Notes saved.', 'green');
        } catch (error) {
            notify(error.message, 'red');
        } finally {
            setSaving(false);
        }
    };

    return (
        <SectionCard icon={NotebookPen} iconTone="amber" title="Notes">
            <div className="msd-notes">
                <textarea
                    value={notes}
                    placeholder="Add internal notes about this membership…"
                    onChange={(event) => setNotes(event.target.value)}
                    maxLength={1000}
                />
                <div className="msd-notes-meta">
                    <span>{updatedLabel ? `Last updated: ${updatedLabel}` : ''}</span>
                    {dirty && (
                        <button type="button" className="msd-button" data-variant="primary" disabled={saving} onClick={save}>
                            {saving ? 'Saving…' : 'Save Notes'}
                        </button>
                    )}
                </div>
            </div>
        </SectionCard>
    );
}
