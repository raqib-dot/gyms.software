import React from 'react';
import { Copy, Pencil, RotateCcw, Trash2 } from 'lucide-react';
import { AddonIcon } from './AddonIcons';
import AddonCategoryBadge from './AddonCategoryBadge';
import AddonPriceInput from './AddonPriceInput';
import AddonStatusBadge from './AddonStatusBadge';
import { validateAddonWarning } from '../lib/addonPayload';

export default function AddonRow({
    addon,
    dirty,
    selected,
    onSelect,
    onStripeChange,
    onAnnualStripeChange,
    onAmountChange,
    onAnnualAmountChange,
    onCopy,
    onReset,
    onDelete,
    deleting,
}) {
    const warning = validateAddonWarning(addon);
    const deleteTitle = addon.is_system
        ? 'Built-in add-ons cannot be deleted'
        : `Delete ${addon.name}`;

    return (
        <tr className={`${dirty ? 'is-dirty' : ''} ${selected ? 'is-selected' : ''} ${addon.is_active ? '' : 'is-inactive'}`}>
            <td className="adm-addons-name-col">
                <button type="button" className="adm-addons-row-select" onClick={() => onSelect(addon.key)}>
                    <span className={`adm-addons-row-icon tone-${addon.tone || 'blue'}`}>
                        <AddonIcon icon={addon.icon} />
                    </span>
                    <span>
                        <strong>
                            {addon.name}
                            {addon.is_active ? null : <em className="adm-addons-off-flag">Off</em>}
                        </strong>
                        <small>{addon.description}</small>
                    </span>
                </button>
            </td>
            <td><AddonCategoryBadge addon={addon} /></td>
            <td>
                <div className="adm-addons-billing-cell">
                    <strong>{addon.billing_type}</strong>
                    <small>{addon.billing_interval}</small>
                </div>
            </td>
            <td>
                <label className={`adm-addons-price-id ${addon.errors?.stripe_price_id ? 'has-error' : ''} ${warning ? 'has-warning' : ''}`}>
                    <input
                        value={addon.stripe_price_id}
                        onChange={(event) => onStripeChange(addon.key, event.target.value)}
                        placeholder="price_... (monthly)"
                        aria-label={`${addon.name} monthly Stripe Price ID`}
                    />
                    <button
                        type="button"
                        aria-label={`Copy ${addon.name} Stripe Price ID`}
                        disabled={!addon.stripe_price_id}
                        onClick={() => onCopy(addon)}
                    >
                        <Copy size={13} aria-hidden="true" />
                    </button>
                </label>
                <label className={`adm-addons-price-id ${addon.errors?.annual_stripe_price_id ? 'has-error' : ''}`}>
                    <input
                        value={addon.annual_stripe_price_id || ''}
                        onChange={(event) => onAnnualStripeChange(addon.key, event.target.value)}
                        placeholder="price_... (yearly)"
                        aria-label={`${addon.name} yearly Stripe Price ID`}
                    />
                </label>
                {addon.errors?.stripe_price_id ? <p className="adm-addons-field-error">{addon.errors.stripe_price_id}</p> : null}
                {addon.errors?.annual_stripe_price_id ? <p className="adm-addons-field-error">{addon.errors.annual_stripe_price_id}</p> : null}
                {warning ? <p className="adm-addons-field-warning">{warning}</p> : null}
            </td>
            <td>
                <AddonPriceInput addon={addon} onAmountChange={onAmountChange} onAnnualAmountChange={onAnnualAmountChange} />
            </td>
            <td>
                {addon.usage_count === null ? (
                    <span className="adm-addons-muted">Not tracked</span>
                ) : (
                    <strong className="adm-addons-used">{addon.usage_count} gyms</strong>
                )}
            </td>
            <td><AddonStatusBadge addon={addon} warning={warning} /></td>
            <td>
                <div className="adm-addons-row-actions">
                    <button
                        type="button"
                        className="adm-addons-icon-action"
                        disabled={!dirty}
                        title={dirty ? `Reset ${addon.name}` : 'No row changes to reset'}
                        aria-label={`Reset ${addon.name}`}
                        onClick={() => onReset(addon.key)}
                    >
                        <RotateCcw size={15} aria-hidden="true" />
                    </button>
                    {addon.editUrl ? (
                        <a
                            className="adm-addons-icon-action"
                            href={addon.editUrl}
                            title={`Edit ${addon.name}`}
                            aria-label={`Edit ${addon.name}`}
                        >
                            <Pencil size={15} aria-hidden="true" />
                        </a>
                    ) : null}
                    <button
                        type="button"
                        className="adm-addons-icon-action is-danger"
                        disabled={addon.is_system || !addon.deleteUrl || deleting}
                        title={deleteTitle}
                        aria-label={deleteTitle}
                        onClick={() => onDelete(addon)}
                    >
                        <Trash2 size={15} aria-hidden="true" />
                    </button>
                </div>
            </td>
        </tr>
    );
}
