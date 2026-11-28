// @ts-check
import React, { useState, useEffect } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { cartDiscountBase, discountNeedsOverride, lineDiscountBase } from './discountApproval.js';
import { formatMoney, formatMoneyShort } from '../util/money.js';

// One-tap discount presets — covers the realistic 90% of cashier
// discount actions (staff comp, senior, "fiver off because
// the shower was cold"). Custom values still available via the type +
// input controls below. Each preset is { label, type, value }.
const CART_DISCOUNT_PRESETS = [
    { label: '10%', type: 'percent', value: 10 },
    { label: '15%', type: 'percent', value: 15 },
    { label: '20%', type: 'percent', value: 20 },
    { label: '25% staff', type: 'percent', value: 25 },
    { label: 'Senior 10%', type: 'percent', value: 10 },
    { label: '5 off', type: 'amount', value: 5 },
    { label: '10 off', type: 'amount', value: 10 },
    { label: '20 off', type: 'amount', value: 20 },
];

// An amount preset reads in the gym's own currency ("€5 off"), so its label
// is made when it is shown rather than written in pounds here.
function presetLabel(preset) {
    return preset.type === 'amount' ? `${formatMoneyShort(preset.value)} off` : preset.label;
}

function describeDiscount(type, value) {
    if (type === 'percent') return `${Number(value || 0)}% discount`;
    if (type === 'amount')  return `${formatMoney(Number(value || 0))} off`;
    return 'discount';
}

export function CartDiscountModal() {
    const open = useStore((s) => s.ui.openModals.includes('cart-discount'));
    const discount = useStore(useShallow((s) => s.cart.discount));
    const lines = useStore((s) => s.cart.lines);
    const customerSummary = useStore((s) => s.cart.customerSummary);
    const closeModal = useStore((s) => s.ui.closeModal);
    const setOrderDiscount = useStore((s) => s.cart.setOrderDiscount);
    const requireOverride = useStore((s) => s.managerOverride?.requireOverride);
    const canDiscount = useStore((s) => s.bootstrap?.config?.permissions?.can_discount !== false);
    const toast = useStore((s) => s.ui.toast);

    const [type, setType] = useState(discount?.type || 'none');
    const [value, setValue] = useState(discount?.value || '');

    useEffect(() => {
        if (open) {
            setType(discount?.type || 'none');
            setValue(discount?.value || '');
        }
    }, [open, discount]);

    if (!open) return null;

    /**
     * Gate the apply on a manager PIN when over threshold. Returns
     * `true` if the cashier is clear to proceed, `false` if they
     * cancelled the override.
     */
    const ensureOverride = async (nextType, nextValue) => {
        const base = cartDiscountBase({ lines, customerSummary });
        if (!discountNeedsOverride(nextType, nextValue, 'cart', canDiscount, base)) return true;
        if (typeof requireOverride !== 'function') return true; // slice missing — fail open
        const result = await requireOverride({
            reason: `Cart ${describeDiscount(nextType, nextValue)} requires manager approval.`,
            context: { scope: 'cart-discount', type: nextType, value: nextValue },
        });
        if (!result?.ok) {
            toast?.('info', 'Discount cancelled — manager approval not given.', 2400);
            return false;
        }
        toast?.('success', `Authorised by ${result.approver?.name || 'manager'}.`, 2000);
        return true;
    };

    const save = async () => {
        if (!(await ensureOverride(type, value))) return;
        setOrderDiscount(type, type === 'none' ? '' : value);
        closeModal('cart-discount');
    };

    const clear = () => {
        setOrderDiscount('none', '');
        closeModal('cart-discount');
    };

    // One-tap preset → applies + closes modal. The most common cashier
    // action ("apply 10% off") collapses to a single tap with this
    // instead of pick type → type value → tap Apply. Manager-override
    // threshold applies here too — tapping "50% off" prompts the PIN
    // gate just like typing it manually.
    const applyPreset = async (preset) => {
        if (!(await ensureOverride(preset.type, preset.value))) return;
        setOrderDiscount(preset.type, preset.value);
        closeModal('cart-discount');
    };

    const matchesPreset = (preset) =>
        type === preset.type && Number(value) === Number(preset.value);

    return (
        <div className="pos-react-modal" role="dialog" aria-modal="true" aria-label="Order discount">
            <div className="pos-react-modal__backdrop" onClick={() => closeModal('cart-discount')} />
            <div className="pos-react-modal__panel">
                <header className="pos-react-modal__header">
                    <h2>Order discount</h2>
                    <button type="button" onClick={() => closeModal('cart-discount')} aria-label="Close">✕</button>
                </header>

                <div className="pos-react-discount__presets" role="group" aria-label="Quick discount presets">
                    <span className="pos-react-discount__presets-label">Quick presets</span>
                    <div className="pos-react-discount__presets-chips">
                        {CART_DISCOUNT_PRESETS.map((p) => (
                            <button
                                key={p.label}
                                type="button"
                                className={`pos-react-discount__preset ${matchesPreset(p) ? 'is-active' : ''}`}
                                onClick={() => applyPreset(p)}
                                title={`Apply ${presetLabel(p)} discount`}
                            >
                                {presetLabel(p)}
                            </button>
                        ))}
                    </div>
                </div>

                <div className="pos-react-discount__divider" aria-hidden="true">
                    <span>or custom</span>
                </div>

                <div className="pos-react-discount__types" role="radiogroup">
                    {[
                        { id: 'none', label: 'None' },
                        { id: 'percent', label: 'Percent (%)' },
                        { id: 'amount', label: 'Amount' },
                    ].map((t) => (
                        <button
                            key={t.id}
                            type="button"
                            role="radio"
                            aria-checked={type === t.id}
                            className={`pos-react-discount__type ${type === t.id ? 'is-active' : ''}`}
                            onClick={() => setType(t.id)}
                        >
                            {t.label}
                        </button>
                    ))}
                </div>
                {type !== 'none' && (
                    <label className="pos-react-field">
                        <span>{type === 'percent' ? 'Percent' : 'Amount'}</span>
                        <input
                            type="number"
                            min="0"
                            step={type === 'percent' ? '0.01' : '0.01'}
                            value={value}
                            onChange={(e) => setValue(e.target.value)}
                            autoFocus
                        />
                    </label>
                )}
                <div className="pos-react-modal__actions">
                    <button type="button" className="pos-react-btn" onClick={clear}>Clear</button>
                    <button type="button" className="pos-react-btn pos-react-btn--primary" onClick={save}>
                        Apply
                    </button>
                </div>
            </div>
        </div>
    );
}

export function LineDiscountModal() {
    const targetLineId = useStore((s) => s.ui.lineDiscountTarget);
    const lines = useStore(useShallow((s) => s.cart.lines));
    const customerSummary = useStore((s) => s.cart.customerSummary);
    const closeModal = useStore((s) => s.ui.closeLineDiscount);
    const applyLineDiscount = useStore((s) => s.cart.applyLineDiscount);
    const requireOverride = useStore((s) => s.managerOverride?.requireOverride);
    const canDiscount = useStore((s) => s.bootstrap?.config?.permissions?.can_discount !== false);
    const toast = useStore((s) => s.ui.toast);

    const line = lines.find((l) => l.localLineId === targetLineId);
    const [type, setType] = useState(line?.lineDiscount?.type || 'none');
    const [value, setValue] = useState(line?.lineDiscount?.value || '');

    useEffect(() => {
        if (line) {
            setType(line.lineDiscount?.type || 'none');
            setValue(line.lineDiscount?.value || '');
        }
    }, [targetLineId, line]);

    if (!targetLineId || !line) return null;

    const ensureOverride = async (nextType, nextValue) => {
        const base = lineDiscountBase(line, customerSummary);
        if (!discountNeedsOverride(nextType, nextValue, 'line', canDiscount, base)) return true;
        if (typeof requireOverride !== 'function') return true;
        const result = await requireOverride({
            reason: `${describeDiscount(nextType, nextValue)} on ${line.productName} needs manager approval.`,
            context: {
                scope: 'line-discount',
                line_id: targetLineId,
                product_name: line.productName,
                type: nextType,
                value: nextValue,
            },
        });
        if (!result?.ok) {
            toast?.('info', 'Discount cancelled — manager approval not given.', 2400);
            return false;
        }
        toast?.('success', `Authorised by ${result.approver?.name || 'manager'}.`, 2000);
        return true;
    };

    const save = async () => {
        if (!(await ensureOverride(type, value))) return;
        applyLineDiscount(targetLineId, type, type === 'none' ? '' : value);
        closeModal();
    };

    const clear = () => {
        applyLineDiscount(targetLineId, 'none', '');
        closeModal();
    };

    // Line-level presets — smaller / more common than cart-level
    // because line discounts usually mean "make this one item cheaper"
    // (free water with a day pass, comp a damaged item, etc).
    const linePresets = [
        { label: '10%', type: 'percent', value: 10 },
        { label: '25%', type: 'percent', value: 25 },
        { label: '50%', type: 'percent', value: 50 },
        { label: 'Free', type: 'percent', value: 100 },
        { label: '1 off', type: 'amount', value: 1 },
        { label: '2 off', type: 'amount', value: 2 },
    ];

    const applyPreset = async (preset) => {
        if (!(await ensureOverride(preset.type, preset.value))) return;
        applyLineDiscount(targetLineId, preset.type, preset.value);
        closeModal();
    };

    const matchesPreset = (preset) =>
        type === preset.type && Number(value) === Number(preset.value);

    return (
        <div className="pos-react-modal" role="dialog" aria-modal="true" aria-label={`Discount on ${line.productName}`}>
            <div className="pos-react-modal__backdrop" onClick={closeModal} />
            <div className="pos-react-modal__panel">
                <header className="pos-react-modal__header">
                    <h2>{line.productName}</h2>
                    <button type="button" onClick={closeModal} aria-label="Close">✕</button>
                </header>

                <div className="pos-react-discount__presets" role="group" aria-label="Quick line discount presets">
                    <span className="pos-react-discount__presets-label">Quick presets</span>
                    <div className="pos-react-discount__presets-chips">
                        {linePresets.map((p) => (
                            <button
                                key={p.label}
                                type="button"
                                className={`pos-react-discount__preset ${matchesPreset(p) ? 'is-active' : ''}`}
                                onClick={() => applyPreset(p)}
                            >
                                {presetLabel(p)}
                            </button>
                        ))}
                    </div>
                </div>

                <div className="pos-react-discount__divider" aria-hidden="true">
                    <span>or custom</span>
                </div>

                <div className="pos-react-discount__types" role="radiogroup">
                    {[
                        { id: 'none', label: 'None' },
                        { id: 'percent', label: 'Percent (%)' },
                        { id: 'amount', label: 'Amount' },
                    ].map((t) => (
                        <button
                            key={t.id}
                            type="button"
                            role="radio"
                            aria-checked={type === t.id}
                            className={`pos-react-discount__type ${type === t.id ? 'is-active' : ''}`}
                            onClick={() => setType(t.id)}
                        >
                            {t.label}
                        </button>
                    ))}
                </div>
                {type !== 'none' && (
                    <label className="pos-react-field">
                        <span>{type === 'percent' ? 'Percent' : 'Amount'}</span>
                        <input
                            type="number"
                            min="0"
                            step="0.01"
                            value={value}
                            onChange={(e) => setValue(e.target.value)}
                            autoFocus
                        />
                    </label>
                )}
                <div className="pos-react-modal__actions">
                    <button type="button" className="pos-react-btn" onClick={clear}>Clear</button>
                    <button type="button" className="pos-react-btn pos-react-btn--primary" onClick={save}>
                        Apply
                    </button>
                </div>
            </div>
        </div>
    );
}
