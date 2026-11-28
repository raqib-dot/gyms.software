import { ADDON_DEFINITIONS } from './addonDefinitions';

const asArray = (value) => (Array.isArray(value) ? value : []);

export const penceToGbpInput = (pence) => {
    const amount = Math.max(0, Number.parseInt(`${pence ?? 0}`, 10) || 0) / 100;

    return amount.toFixed(2);
};

export const gbpInputToPence = (value) => {
    const raw = String(value ?? '').replace(/[^\d.]/g, '');
    const [whole = '0', ...decimals] = raw.split('.');
    const normalized = decimals.length > 0 ? `${whole || '0'}.${decimals.join('')}` : whole;
    const parsed = Number.parseFloat(normalized);

    if (!Number.isFinite(parsed)) {
        return 0;
    }

    return Math.max(0, Math.round(parsed * 100));
};

export const formatPence = (pence) => new Intl.NumberFormat('en-GB', {
    style: 'currency',
    currency: 'GBP',
}).format(Math.max(0, Number.parseInt(`${pence ?? 0}`, 10) || 0) / 100);

const normalizeErrors = (errors = {}) => Object.entries(errors || {}).reduce((carry, [field, messages]) => {
    carry[field] = asArray(messages).join(' ');

    return carry;
}, {});

/**
 * The catalogue is server-owned, so the payload drives both the rows and their
 * order. ADDON_DEFINITIONS only fills gaps for the six shipped add-ons.
 */
export const normalizeServerAddons = (serverAddons = [], validationErrors = {}) => {
    const errors = normalizeErrors(validationErrors);

    return asArray(serverAddons).map((serverAddon) => {
        const key = serverAddon.key;
        const definition = ADDON_DEFINITIONS[key] || {};
        const amountPence = Math.max(0, Number.parseInt(`${serverAddon.amount_pence ?? serverAddon.unit_amount_pence ?? 0}`, 10) || 0);
        const annualAmountPence = serverAddon.annual_amount_pence === null || serverAddon.annual_amount_pence === undefined || serverAddon.annual_amount_pence === ''
            ? null
            : Math.max(0, Number.parseInt(`${serverAddon.annual_amount_pence}`, 10) || 0);
        const stripeField = serverAddon.stripe_field || `${key}_stripe_price_id`;
        const amountField = serverAddon.amount_field || `${key}_unit_amount_pence`;
        const annualStripeField = serverAddon.annual_stripe_field || `${key}_annual_stripe_price_id`;
        const annualAmountField = serverAddon.annual_amount_field || `${key}_annual_unit_amount_pence`;

        return {
            key,
            id: serverAddon.id ?? null,
            name: serverAddon.label || definition.name || key,
            description: serverAddon.description || definition.description || '',
            category: serverAddon.category || definition.category || 'General',
            tone: serverAddon.category_tone || definition.tone || 'blue',
            icon: serverAddon.icon || definition.icon || 'addon',
            unitLabel: serverAddon.suffix || serverAddon.price_suffix || definition.unitLabel || '/month',
            stripeField,
            amountField,
            annualStripeField,
            annualAmountField,
            stripe_price_id: serverAddon.stripe_price_id || '',
            annual_stripe_price_id: serverAddon.annual_stripe_price_id || '',
            amount_pence: amountPence,
            amount_gbp_input: penceToGbpInput(amountPence),
            amount_gbp_display: formatPence(amountPence),
            annual_amount_pence: annualAmountPence,
            annual_amount_input: annualAmountPence === null ? '' : penceToGbpInput(annualAmountPence),
            billing_type: 'Recurring',
            billing_interval: 'Monthly / Yearly',
            usage_count: serverAddon.usage_count ?? null,
            is_configured: Boolean(serverAddon.is_configured ?? (serverAddon.stripe_price_id && amountPence > 0)),
            is_active: serverAddon.is_active !== false,
            is_system: Boolean(serverAddon.is_system),
            grants_feature: serverAddon.grants_feature || '',
            other_prices: asArray(serverAddon.other_prices),
            editUrl: serverAddon.edit_url || null,
            deleteUrl: serverAddon.delete_url || null,
            errors: {
                stripe_price_id: errors[stripeField] || '',
                amount_pence: errors[amountField] || '',
                annual_stripe_price_id: errors[annualStripeField] || '',
                annual_amount_pence: errors[annualAmountField] || '',
            },
        };
    });
};

export const cloneAddons = (addons) => asArray(addons).map((addon) => ({ ...addon, errors: { ...(addon.errors || {}) } }));

export const rowSignature = (addon) => JSON.stringify({
    stripe_price_id: addon.stripe_price_id || '',
    annual_stripe_price_id: addon.annual_stripe_price_id || '',
    amount_pence: Math.max(0, Number.parseInt(`${addon.amount_pence ?? 0}`, 10) || 0),
    annual_amount_pence: addon.annual_amount_pence === null || addon.annual_amount_pence === undefined || addon.annual_amount_pence === ''
        ? null
        : Math.max(0, Number.parseInt(`${addon.annual_amount_pence}`, 10) || 0),
});

export const isAddonDirty = (addon, savedAddon) => rowSignature(addon) !== rowSignature(savedAddon);

export const getDirtyKeys = (addons, savedAddons) => {
    const savedByKey = new Map(asArray(savedAddons).map((addon) => [addon.key, addon]));

    return asArray(addons)
        .filter((addon) => isAddonDirty(addon, savedByKey.get(addon.key)))
        .map((addon) => addon.key);
};

export const buildAddonUpdatePayload = (addonsState) => asArray(addonsState).reduce((payload, addon) => {
    payload[addon.stripeField] = addon.stripe_price_id || '';
    payload[addon.amountField] = Math.max(0, Number.parseInt(`${addon.amount_pence ?? 0}`, 10) || 0);
    payload[addon.annualStripeField] = addon.annual_stripe_price_id || '';
    // Empty string clears the annual price ("no yearly billing for this add-on").
    payload[addon.annualAmountField] = addon.annual_amount_pence === null || addon.annual_amount_pence === undefined
        ? ''
        : Math.max(0, Number.parseInt(`${addon.annual_amount_pence}`, 10) || 0);

    return payload;
}, {});

export const mergeServerErrors = (addons, errors = {}) => {
    const normalizedErrors = normalizeErrors(errors);

    return asArray(addons).map((addon) => ({
        ...addon,
        errors: {
            stripe_price_id: normalizedErrors[addon.stripeField] || '',
            amount_pence: normalizedErrors[addon.amountField] || '',
            annual_stripe_price_id: normalizedErrors[addon.annualStripeField] || '',
            annual_amount_pence: normalizedErrors[addon.annualAmountField] || '',
        },
    }));
};

export const validateAddonWarning = (addon) => {
    const amount = Math.max(0, Number.parseInt(`${addon.amount_pence ?? 0}`, 10) || 0);
    const priceId = String(addon.stripe_price_id || '').trim();

    if (amount > 0 && priceId === '') {
        return 'Stripe Price ID is empty. The backend allows this, but checkout cannot use the add-on until a price_ ID is set.';
    }

    if (priceId !== '' && !priceId.startsWith('price_')) {
        return 'Stripe Price IDs usually start with price_.';
    }

    return '';
};
