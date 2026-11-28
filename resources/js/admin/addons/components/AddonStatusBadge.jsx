import React from 'react';

export default function AddonStatusBadge({ addon, warning }) {
    const configured = Boolean(String(addon.stripe_price_id || '').trim()) && Number(addon.amount_pence || 0) > 0 && !warning;

    return (
        <span
            className={`adm-addons-status-badge ${configured ? 'is-configured' : 'is-incomplete'}`}
            title={warning || (configured ? 'Ready for checkout' : 'Missing Stripe Price ID or positive amount')}
        >
            {configured ? 'Configured' : 'Needs setup'}
        </span>
    );
}
