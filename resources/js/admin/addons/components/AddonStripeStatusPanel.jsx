import React from 'react';
import { CheckCircle2, RefreshCw, XCircle } from 'lucide-react';

function StatusLine({ ok, children }) {
    return (
        <li>
            {ok ? <CheckCircle2 size={15} aria-hidden="true" /> : <XCircle size={15} aria-hidden="true" />}
            <span>{children}</span>
        </li>
    );
}

export default function AddonStripeStatusPanel({ stripeStatus, addons, features }) {
    const configuredRows = addons.filter((addon) => addon.stripe_price_id.trim() !== '' && addon.amount_pence > 0).length;
    const missingRows = addons.length - configuredRows;

    return (
        <section className="adm-addons-side-panel">
            <header>
                <h2>Stripe Status</h2>
                <button
                    type="button"
                    disabled={!features?.canSyncStripe}
                    title={features?.canSyncStripe ? 'Sync Stripe' : 'Stripe sync endpoint not available yet.'}
                >
                    <RefreshCw size={13} aria-hidden="true" />
                    Sync
                </button>
            </header>
            <ul className="adm-addons-status-list">
                <StatusLine ok={Boolean(stripeStatus?.billingEnabled)}>Billing enabled</StatusLine>
                <StatusLine ok={Boolean(stripeStatus?.publishableKeyConfigured)}>Publishable key configured</StatusLine>
                <StatusLine ok={Boolean(stripeStatus?.secretKeyConfigured)}>Secret key configured</StatusLine>
                <StatusLine ok={missingRows === 0}>{configuredRows} of {addons.length} add-ons configured</StatusLine>
            </ul>
            <p className="adm-addons-panel-note">
                {stripeStatus?.connected ? 'Stripe is connected for platform billing.' : 'Complete Stripe billing settings before checkout can use these add-ons.'}
            </p>
        </section>
    );
}
