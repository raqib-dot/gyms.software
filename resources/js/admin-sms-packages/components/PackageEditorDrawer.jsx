import React, { useEffect, useMemo, useState } from 'react';
import { FieldError, Spinner, Switch } from '../../admin-system-settings/components/ui.jsx';
import { Drawer, formatNumber, formatRate } from './shared.jsx';

const blankForm = {
    name: '',
    credit: '',
    price: '',
    stripe_price_id: '',
    display_order: '0',
    is_active: false,
};

const toForm = (row) => (row ? {
    name: row.name ?? '',
    credit: (row.creditPence / 100).toFixed(2),
    price: (row.pricePence / 100).toFixed(2),
    stripe_price_id: row.stripePriceId ?? '',
    display_order: String(row.displayOrder ?? 0),
    is_active: Boolean(row.isActive),
} : blankForm);

const toPence = (value) => Math.round(Number(value) * 100);

export default function PackageEditorDrawer({ open, row, errors, saving, ukRatePence, onClose, onSubmit }) {
    const initial = useMemo(() => toForm(row), [row]);
    const [form, setForm] = useState(initial);

    useEffect(() => {
        if (open) setForm(toForm(row));
    }, [open, row]);

    const set = (key) => (event) => setForm((current) => ({ ...current, [key]: event.target.value }));
    const dirty = JSON.stringify(form) !== JSON.stringify(initial);

    const creditPence = toPence(form.credit);
    const pricePence = toPence(form.price);
    const estimatedSends = ukRatePence && creditPence > 0 ? Math.floor(creditPence / ukRatePence) : null;
    const margin = pricePence > 0 && creditPence > 0 ? (creditPence / pricePence) : null;

    const submit = (event) => {
        event.preventDefault();
        onSubmit({
            name: form.name.trim(),
            credit_amount_pence: creditPence,
            price_pence: pricePence,
            stripe_price_id: form.stripe_price_id.trim(),
            display_order: Number(form.display_order) || 0,
            is_active: form.is_active,
        }, row);
    };

    return (
        <Drawer
            open={open}
            labelId="spk-editor-title"
            title={row ? 'Edit package' : 'New top-up package'}
            subtitle={row
                ? 'Changes apply to future purchases. Credit gyms already bought is not affected.'
                : 'Set what a gym pays and how much SMS credit they get for it.'}
            onClose={() => onClose(dirty)}
            footer={(
                <>
                    <button type="button" className="sys-button" onClick={() => onClose(dirty)}>Cancel</button>
                    <button type="submit" form="spk-editor-form" className="sys-button sys-button-primary" disabled={saving}>
                        {saving ? <Spinner /> : null} {row ? 'Save package' : 'Create package'}
                    </button>
                </>
            )}
        >
            <form id="spk-editor-form" onSubmit={submit} className="spk-form">
                <div className="spk-field">
                    <label htmlFor="spk-name">Package name</label>
                    <input
                        id="spk-name"
                        type="text"
                        value={form.name}
                        required
                        maxLength={255}
                        onChange={set('name')}
                    />
                    <FieldError errors={errors} name="name" id="spk-name-error" />
                </div>

                <div className="spk-field-row">
                    <div className="spk-field">
                        <label htmlFor="spk-price">Price the gym pays (£)</label>
                        <input
                            id="spk-price"
                            type="number"
                            min="0.01"
                            step="0.01"
                            value={form.price}
                            required
                            onChange={set('price')}
                        />
                        <FieldError errors={errors} name="price_pence" id="spk-price-error" />
                    </div>

                    <div className="spk-field">
                        <label htmlFor="spk-credit">Credit they receive (£)</label>
                        <input
                            id="spk-credit"
                            type="number"
                            min="0.01"
                            step="0.01"
                            value={form.credit}
                            required
                            onChange={set('credit')}
                        />
                        <FieldError errors={errors} name="credit_amount_pence" id="spk-credit-error" />
                    </div>
                </div>

                {creditPence > 0 && pricePence > 0 ? (
                    <p className="spk-field-hint">
                        {margin >= 1
                            ? `Gyms get ${margin.toFixed(2)}× their money as credit.`
                            : `Gyms get ${margin.toFixed(2)}× their money as credit — you keep ${(100 - margin * 100).toFixed(0)}%.`}
                        {estimatedSends !== null
                            ? ` That is about ${formatNumber(estimatedSends)} UK sends at ${formatRate(ukRatePence)} per segment.`
                            : ''}
                    </p>
                ) : null}

                <div className="spk-field">
                    <label htmlFor="spk-stripe">Stripe price ID</label>
                    <input
                        id="spk-stripe"
                        type="text"
                        value={form.stripe_price_id}
                        placeholder="price_..."
                        onChange={set('stripe_price_id')}
                    />
                    <span className="spk-field-hint">
                        Checkout uses this price. A package cannot be activated without it.
                    </span>
                    <FieldError errors={errors} name="stripe_price_id" id="spk-stripe-error" />
                </div>

                <div className="spk-field">
                    <label htmlFor="spk-order">Display order</label>
                    <input
                        id="spk-order"
                        type="number"
                        min="0"
                        step="1"
                        value={form.display_order}
                        onChange={set('display_order')}
                    />
                    <span className="spk-field-hint">Lower numbers appear first when a gym picks a top-up.</span>
                    <FieldError errors={errors} name="display_order" id="spk-order-error" />
                </div>

                <div className="spk-switch-row">
                    <Switch
                        checked={form.is_active}
                        labelledBy="spk-active-label"
                        onChange={(checked) => setForm((current) => ({ ...current, is_active: checked }))}
                    />
                    <span>
                        <span id="spk-active-label" className="spk-switch-label">Available to buy</span>
                        <span className="spk-field-hint">
                            Inactive packages are kept, but gyms cannot see or buy them.
                        </span>
                    </span>
                </div>
            </form>
        </Drawer>
    );
}
