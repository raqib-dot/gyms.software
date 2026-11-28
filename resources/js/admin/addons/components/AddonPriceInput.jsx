import React from 'react';
import { formatPence } from '../lib/addonPayload';

export default function AddonPriceInput({ addon, onAmountChange, onAnnualAmountChange }) {
    return (
        <div>
            <label className={`adm-addons-price-input ${addon.errors?.amount_pence ? 'has-error' : ''}`}>
                <input
                    type="text"
                    inputMode="decimal"
                    value={addon.amount_gbp_input}
                    onChange={(event) => onAmountChange(addon.key, event.target.value)}
                    aria-label={`${addon.name} monthly amount`}
                />
                <span>{formatPence(addon.amount_pence)} {addon.unitLabel}</span>
                <small>Monthly, saved as minor units for Stripe billing.</small>
                {Array.isArray(addon.other_prices) && addon.other_prices.length > 0 ? (
                    <small data-other-prices>
                        Also {addon.other_prices.map((other) => other.label).join(' · ')}
                        {addon.editUrl ? <> — <a href={addon.editUrl}>edit</a></> : null}
                    </small>
                ) : null}
                {addon.errors?.amount_pence ? <em>{addon.errors.amount_pence}</em> : null}
            </label>
            <label className={`adm-addons-price-input ${addon.errors?.annual_amount_pence ? 'has-error' : ''}`}>
                <input
                    type="text"
                    inputMode="decimal"
                    value={addon.annual_amount_input ?? ''}
                    onChange={(event) => onAnnualAmountChange(addon.key, event.target.value)}
                    placeholder="—"
                    aria-label={`${addon.name} yearly amount`}
                />
                <span>
                    {addon.annual_amount_pence === null || addon.annual_amount_pence === undefined
                        ? 'No yearly price'
                        : `${formatPence(addon.annual_amount_pence)} /year`}
                </span>
                <small>Yearly total, billed annually. Leave blank for monthly-only.</small>
                {addon.errors?.annual_amount_pence ? <em>{addon.errors.annual_amount_pence}</em> : null}
            </label>
        </div>
    );
}
