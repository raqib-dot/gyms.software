import React, { useEffect, useState } from 'react';
import { CreditCard } from 'lucide-react';
import { Badge, SectionCard } from './bits';

/**
 * The member's card and what Stripe says about the automatic renewal. The
 * card on record comes with the page; the live details load from Stripe.
 */
export default function StripeCardCard({ stripeCard }) {
    const stored = stripeCard?.stored ?? null;
    const liveUrl = stripeCard?.liveUrl ?? null;
    const [live, setLive] = useState(null);
    const [loading, setLoading] = useState(Boolean(liveUrl));
    const [loadError, setLoadError] = useState('');

    useEffect(() => {
        if (!liveUrl) {
            return undefined;
        }

        let cancelled = false;
        fetch(liveUrl, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(async (response) => {
                const data = await response.json().catch(() => ({}));
                if (!response.ok) {
                    throw new Error(data.message || `Stripe details could not be loaded (HTTP ${response.status}).`);
                }
                return data;
            })
            .then((data) => !cancelled && setLive(data))
            .catch((error) => !cancelled && setLoadError(error.message))
            .finally(() => !cancelled && setLoading(false));

        return () => {
            cancelled = true;
        };
    }, [liveUrl]);

    if (!stored && !liveUrl) {
        return null;
    }

    const card = live?.card ?? null;
    const brand = card?.brand ?? stored?.brand ?? 'Card';
    const last4 = card?.last4 ?? stored?.last4 ?? null;
    const subscription = live?.subscription ?? null;
    const invoice = subscription?.latestInvoice ?? null;
    const error = loadError || live?.error || '';

    return (
        <SectionCard icon={CreditCard} title="Card & Stripe">
            <dl className="msd-billing-rows" data-testid="membership-stripe-card">
                <div className="msd-billing-row">
                    <dt>Card</dt>
                    <dd>
                        {last4 ? `${brand} •••• ${last4}` : '—'}
                        {stored?.sourceLabel && <small>({stored.sourceLabel})</small>}
                    </dd>
                </div>
                {card?.expiryLabel && (
                    <div className="msd-billing-row">
                        <dt>Expires</dt>
                        <dd>
                            {card.expired ? <Badge tone="red">Expired {card.expiryLabel}</Badge> : card.expiryLabel}
                        </dd>
                    </div>
                )}
                {(card?.fundingLabel || card?.walletLabel || card?.country) && (
                    <div className="msd-billing-row">
                        <dt>Type</dt>
                        <dd>{[card.fundingLabel, card.walletLabel, card.country].filter(Boolean).join(' · ')}</dd>
                    </div>
                )}
                {card?.holder && (
                    <div className="msd-billing-row">
                        <dt>Cardholder</dt>
                        <dd>{card.holder}</dd>
                    </div>
                )}
                {live && live.chargeable !== null && (
                    <div className="msd-billing-row">
                        <dt>Stripe can charge it</dt>
                        <dd>
                            <Badge tone={live.chargeable ? 'green' : 'amber'}>
                                {live.chargeable ? 'Yes, saved to the customer' : 'No, used once only'}
                            </Badge>
                        </dd>
                    </div>
                )}
                {subscription && (
                    <>
                        <div className="msd-billing-row">
                            <dt>Subscription</dt>
                            <dd>
                                <Badge tone={subscription.statusTone}>{subscription.statusLabel}</Badge>
                                {subscription.amountLabel && <small>({subscription.amountLabel})</small>}
                            </dd>
                        </div>
                        {subscription.renewsLabel && (
                            <div className="msd-billing-row">
                                <dt>{subscription.cancelAtPeriodEnd ? 'Ends' : 'Next charge'}</dt>
                                <dd>{subscription.cancelAtLabel ?? subscription.renewsLabel}</dd>
                            </div>
                        )}
                        {subscription.startedLabel && (
                            <div className="msd-billing-row">
                                <dt>Started</dt>
                                <dd>{subscription.startedLabel}</dd>
                            </div>
                        )}
                        {invoice && (
                            <div className="msd-billing-row">
                                <dt>Latest invoice</dt>
                                <dd>
                                    <Badge tone={invoice.statusTone}>{invoice.statusLabel}</Badge>
                                    <small>
                                        ({invoice.amountLabel}{invoice.dateLabel ? `, ${invoice.dateLabel}` : ''}
                                        {invoice.attempts > 1 ? `, ${invoice.attempts} attempts` : ''})
                                    </small>
                                    {invoice.nextAttemptLabel && <small>Next retry {invoice.nextAttemptLabel}</small>}
                                </dd>
                            </div>
                        )}
                    </>
                )}
            </dl>

            {loading && <p className="msd-page-sub" style={{ marginTop: 10 }}>Checking Stripe…</p>}
            {live?.notes?.map((note) => (
                <p key={note} className="msd-page-sub" style={{ marginTop: 10 }}>{note}</p>
            ))}
            {error && <p className="msd-form-error" style={{ marginTop: 10 }}>{error}</p>}
        </SectionCard>
    );
}
