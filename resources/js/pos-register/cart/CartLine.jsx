// @ts-check
import React, { memo, useEffect, useMemo, useRef, useState } from 'react';
import { useStore } from '../hooks/useStore.js';
import { formatMoney, grossFromNetMinor, taxFromGrossMinor, taxOnNetMinor, toMajor } from '../util/money.js';
import { VOID_REASON_LABELS, lineMoneyMinor } from '../store/slices/cart.slice.js';

// Void-reason chip order — most-used first so the cashier finds
// what they need without scanning. "Just remove" is last as the
// escape hatch when none of the labelled options fit.
const VOID_REASON_CHIPS = [
    { code: 'wrong_item', emoji: '↪' },
    { code: 'customer_changed', emoji: '🤷' },
    { code: 'out_of_stock', emoji: '🚫' },
    { code: 'wrong_size', emoji: '📏' },
    { code: 'comp', emoji: '🎁' },
    { code: 'mistake', emoji: '🙃' },
    { code: 'no_reason', emoji: '✕' },
];

// One-tap note phrases — the cashier taps a chip instead of typing the
// same few notes over and over. Most-used first.
//
// These are the FALLBACK defaults only. The live list is set by the gym
// on the POS & receipt settings page and arrives via
// bootstrap.config.lineNotePresets; this array is used solely when that
// attribute is absent (offline boot / very stale cache).
const LINE_NOTE_CHIPS = [
    { label: 'No ice', emoji: '🧊' },
    { label: 'Extra scoop', emoji: '🥄' },
    { label: 'To take away', emoji: '🥤' },
    { label: 'Gift', emoji: '🎁' },
    { label: 'Staff purchase', emoji: '🏷' },
    { label: 'Size exchange', emoji: '🔁' },
    { label: 'To collect', emoji: '📦' },
];

/**
 * Append a chip phrase to an existing note. Uses " · " as a separator
 * so multiple chips read cleanly on the receipt. De-dupes so tapping
 * the same chip twice doesn't append twice.
 */
function appendNoteChip(currentNote, phrase) {
    const trimmed = String(currentNote || '').trim();
    if (!trimmed) return phrase;
    // Already present (case-insensitive) — no-op so the cashier can
    // tap to toggle ON without accidentally creating "No ice · No ice".
    const lower = trimmed.toLowerCase();
    if (lower === phrase.toLowerCase()) return trimmed;
    if (lower.split(' · ').some((p) => p.trim().toLowerCase() === phrase.toLowerCase())) {
        return trimmed;
    }
    const joined = `${trimmed} · ${phrase}`;
    return joined.length > 200 ? joined.slice(0, 200) : joined;
}

/**
 * Memoized so only the line whose data (qty/discount/note) actually
 * changes re-renders. Adjusting quantity on line A doesn't touch line B's
 * DOM. The row's money is folded into a `useMemo` so identical renders are
 * cheap.
 *
 * The Zustand action references are stable; wrapping in memo is safe.
 */
function CartLine({ line }) {
    const adjust = useStore((s) => s.cart.adjustQuantity);
    const remove = useStore((s) => s.cart.removeLine);
    const closeVoidPicker = useStore((s) => s.cart.closeVoidPicker);
    const voidPickerOpen = useStore((s) => s.cart.voidPickerLineId === line.localLineId);
    const openLineDiscount = useStore((s) => s.ui.openLineDiscount);
    const setLineSerial = useStore((s) => s.cart.setLineSerial);
    const setLineNote = useStore((s) => s.cart.setLineNote);

    const requiresSerial = !!line.requiresSerial;
    const taxRate = Number(line.taxRatePercent) || 0;
    // Tax-inclusive display ("incl. prices, no tax line"): when the register
    // runs inclusive mode, show GROSS unit + line prices and drop the VAT
    // badge. This is presentation only — the sale is rung up and the tax
    // recorded exactly the same way in both modes.
    const showTax = useStore((s) => s.bootstrap?.config?.showTax !== false);
    // Pulled as primitives so attaching a member re-renders the row once,
    // without handing every line a fresh object on every store update.
    const memberActive = useStore((s) => !!s.cart.customerSummary?.member_pricing?.active);
    const planDiscountPercent = useStore(
        (s) => Number(s.cart.customerSummary?.member_pricing?.plan_discount_percentage) || 0
    );

    // The row's money comes from the same function the cart total does, so the
    // figure on the line and the figure on the Pay button cannot disagree.
    // `unitPrice` is the line's NATIVE price — the shelf price when the tax is
    // already inside it — so nothing here multiplies the VAT back on; doing
    // that read 20% high against a correct Total.
    const { displayUnit, displayLineTotal } = useMemo(() => {
        const memberPricing = memberActive
            ? { active: true, planDiscountPercent }
            : null;
        const money = lineMoneyMinor(line, memberPricing);
        const afterDiscounts = money.afterLineMinor;
        const lineTax = money.includesTax
            ? taxFromGrossMinor(afterDiscounts, money.taxRate)
            : taxOnNetMinor(afterDiscounts, money.taxRate);

        // Show-tax mode lists the line in its own money and puts the tax in
        // the totals block underneath. Inclusive mode shows what the customer
        // pays for the line, so the rows add up to the Total on screen.
        if (showTax) {
            return {
                displayUnit: toMajor(money.chargedUnitMinor),
                displayLineTotal: toMajor(afterDiscounts),
            };
        }
        return {
            displayUnit: toMajor(money.includesTax
                ? money.chargedUnitMinor
                : grossFromNetMinor(money.chargedUnitMinor, money.taxRate)),
            displayLineTotal: toMajor(money.includesTax
                ? afterDiscounts
                : afterDiscounts + lineTax),
        };
    }, [line, showTax, memberActive, planDiscountPercent]);
    const lastAddedLineId = useStore((s) => s.cart.lastAddedLineId);
    const isJustAdded = lastAddedLineId === line.localLineId;

    // Scroll a freshly-added line into view when it lands outside the
    // visible cart window — on a long bill the cashier shouldn't have
    // to hunt for the item they just tapped. Only nudges when the line
    // is actually off-screen, so it never yanks the list when the new
    // item is already visible.
    const lineRef = useRef(null);
    useEffect(() => {
        if (!isJustAdded) return;
        const el = lineRef.current;
        if (!el || typeof el.getBoundingClientRect !== 'function') return;
        const list = el.closest('.pos-react-cart__lines');
        if (!list) return;
        const lineBox = el.getBoundingClientRect();
        const listBox = list.getBoundingClientRect();
        const outOfView = lineBox.bottom > listBox.bottom || lineBox.top < listBox.top;
        if (outOfView) {
            try {
                el.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            } catch (_e) {
                el.scrollIntoView();
            }
        }
    }, [isJustAdded]);

    return (
        <li ref={lineRef} className={`pos-react-cart__line ${isJustAdded ? 'is-just-added' : ''}`} role="listitem">
            <div className="pos-react-cart__line-main">
                <div className="pos-react-cart__line-name">
                    {line.productName}
                </div>
                <div className="pos-react-cart__line-meta">
                    {line.sku && <span className="pos-react-cart__line-sku">{line.sku}</span>}
                    {showTax && taxRate > 0 && <span className="pos-react-cart__line-tax">VAT {taxRate}%</span>}
                    <span className="pos-react-cart__line-unit">@ {formatMoney(displayUnit)}</span>
                </div>
                {line.lineDiscount && (
                    <div className="pos-react-cart__line-discount">
                        − {line.lineDiscount.type === 'percent' ? `${line.lineDiscount.value}%` : formatMoney(line.lineDiscount.value)}
                    </div>
                )}
                {requiresSerial && (
                    <textarea
                        className="pos-react-cart__line-serial"
                        placeholder={`Serial / IMEI ×${line.quantity}`}
                        value={line.serialNumbersText ?? ''}
                        onChange={(e) => setLineSerial?.(line.localLineId, e.target.value)}
                        rows={Math.min(3, Math.max(1, line.quantity))}
                        aria-label={`Serial numbers for ${line.productName}`}
                    />
                )}
                {(line.note != null) && (
                    <CartLineNoteSection
                        lineId={line.localLineId}
                        productName={line.productName}
                        note={line.note ?? ''}
                        onChange={setLineNote}
                    />
                )}
                {/* Void-reason picker — pops inline when the cashier
                    taps ✕ on an established line (>10s old). Pre-fresh
                    lines short-circuit straight to removal because they
                    were almost certainly accidental. */}
                {voidPickerOpen && (
                    <div
                        className="pos-react-cart__line-void-picker"
                        role="group"
                        aria-label={`Choose a void reason for ${line.productName}`}
                    >
                        <span className="pos-react-cart__line-void-picker-label">
                            Why are you voiding {line.productName}?
                        </span>
                        <div className="pos-react-cart__line-void-picker-chips">
                            {VOID_REASON_CHIPS.map((c) => (
                                <button
                                    key={c.code}
                                    type="button"
                                    className={`pos-react-cart__line-void-chip ${c.code === 'no_reason' ? 'is-skip' : ''}`}
                                    onClick={() => remove(line.localLineId, c.code)}
                                    title={VOID_REASON_LABELS[c.code]}
                                >
                                    <span aria-hidden="true">{c.emoji}</span>
                                    <span>{VOID_REASON_LABELS[c.code]}</span>
                                </button>
                            ))}
                            <button
                                type="button"
                                className="pos-react-cart__line-void-chip pos-react-cart__line-void-chip--cancel"
                                onClick={() => closeVoidPicker?.()}
                                title="Cancel — keep the item in the cart"
                            >
                                ↶ Keep it
                            </button>
                        </div>
                    </div>
                )}
            </div>
            <div className="pos-react-cart__line-qty" role="group" aria-label={`Quantity for ${line.productName}`}>
                <button type="button" aria-label="Decrease quantity" onClick={() => adjust(line.localLineId, -1)}>−</button>
                <CartLineQtyValue value={line.quantity} />
                <button type="button" aria-label="Increase quantity" onClick={() => adjust(line.localLineId, +1)}>+</button>
            </div>
            <div className="pos-react-cart__line-price" aria-label={`Line total ${formatMoney(displayLineTotal)}`}>
                {formatMoney(displayLineTotal)}
            </div>
            <div className="pos-react-cart__line-actions">
                <button
                    type="button"
                    className="pos-react-cart__line-disc-btn"
                    aria-label={`Discount ${line.productName}`}
                    onClick={() => openLineDiscount(line.localLineId)}
                    title="Apply line discount"
                >
                    %
                </button>
                <button
                    type="button"
                    className={`pos-react-cart__line-remove ${voidPickerOpen ? 'is-cancel' : ''}`}
                    aria-label={voidPickerOpen
                        ? `Cancel removing ${line.productName}`
                        : `Remove ${line.productName}`}
                    onClick={() => {
                        // While picker is open the ✕ doubles as a "close
                        // the picker" shortcut so it never feels stuck.
                        if (voidPickerOpen) closeVoidPicker?.();
                        else remove(line.localLineId);
                    }}
                >
                    ✕
                </button>
            </div>
        </li>
    );
}

/**
 * Quantity readout that briefly "bumps" (scale pulse) whenever the
 * value changes — a small tactile confirmation that the +/- tap
 * registered, complementing the cart-total count-up. Isolated into
 * its own component so only this span re-renders on a qty change, not
 * the whole line. Respects prefers-reduced-motion via the CSS.
 */
function CartLineQtyValue({ value }) {
    const [bumped, setBumped] = useState(false);
    const prevRef = useRef(value);
    useEffect(() => {
        if (prevRef.current === value) return undefined;
        prevRef.current = value;
        setBumped(true);
        const t = setTimeout(() => setBumped(false), 280);
        return () => clearTimeout(t);
    }, [value]);
    return (
        <span aria-live="polite" className={bumped ? 'is-bumped' : ''}>
            {value}
        </span>
    );
}

/**
 * Collapsed-by-default note section for a cart line. Behaviour:
 *
 *   • Empty + not editing → tiny "+ Note" pill (one tap to expand).
 *   • Existing note + not editing → the note displayed inline as a
 *     subtle italic line with a small ✏ pencil to enter edit mode.
 *   • Editing → input + chip strip + a "Done" button. Click-outside
 *     also collapses.
 *
 * Keeping the chip strip out of the resting state was the user-
 * requested fix: a row of chips per line ate the cart panel's
 * vertical space and made the cart feel cluttered even for sales
 * with no notes at all.
 */
function CartLineNoteSection({ lineId, productName, note, onChange }) {
    const [editing, setEditing] = React.useState(false);
    const wrapRef = React.useRef(null);
    const inputRef = React.useRef(null);

    // Gym-customised quick-note chips (POS & receipt settings). An explicit
    // [] means the gym cleared the strip — respect it and show no chips.
    // null/undefined (attribute absent) falls back to the baked-in set.
    const configuredChips = useStore((s) => s.bootstrap.config?.lineNotePresets);
    const noteChips = Array.isArray(configuredChips) ? configuredChips : LINE_NOTE_CHIPS;

    const hasNote = String(note || '').trim().length > 0;

    // Auto-focus the input on entering edit mode so the cashier can
    // start typing immediately (or skip straight to the chips).
    React.useEffect(() => {
        if (editing) {
            // Defer so the input is in the DOM before focus.
            requestAnimationFrame(() => inputRef.current?.focus());
        }
    }, [editing]);

    // Click-outside closes the editor — empty notes collapse all the way
    // back to the "+ Note" pill, populated notes back to the read view.
    React.useEffect(() => {
        if (!editing) return undefined;
        const onDocClick = (e) => {
            if (!wrapRef.current) return;
            if (wrapRef.current.contains(e.target)) return;
            setEditing(false);
        };
        document.addEventListener('mousedown', onDocClick);
        return () => document.removeEventListener('mousedown', onDocClick);
    }, [editing]);

    if (!editing) {
        // Resting state — no chip strip, just a tiny affordance.
        if (!hasNote) {
            return (
                <button
                    type="button"
                    className="pos-react-cart__line-note-add"
                    onClick={() => setEditing(true)}
                    aria-label={`Add a note to ${productName}`}
                    title="Add a note to this item"
                >
                    + Note
                </button>
            );
        }
        return (
            <div className="pos-react-cart__line-note-read" role="group">
                <span className="pos-react-cart__line-note-read-icon" aria-hidden="true">📝</span>
                <span className="pos-react-cart__line-note-read-text" title={note}>
                    {note}
                </span>
                <button
                    type="button"
                    className="pos-react-cart__line-note-edit-btn"
                    onClick={() => setEditing(true)}
                    aria-label={`Edit note for ${productName}`}
                    title="Edit note"
                >
                    ✏
                </button>
            </div>
        );
    }

    // Editing state — input + chip strip visible.
    return (
        <div className="pos-react-cart__line-note-wrap is-editing" ref={wrapRef}>
            <div className="pos-react-cart__line-note-row">
                <input
                    ref={inputRef}
                    type="text"
                    className="pos-react-cart__line-note"
                    placeholder="No ice · Gift · …"
                    value={note}
                    onChange={(e) => onChange?.(lineId, e.target.value.slice(0, 200))}
                    maxLength={200}
                    aria-label={`Note for ${productName}`}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter' || e.key === 'Escape') {
                            e.preventDefault();
                            setEditing(false);
                        }
                    }}
                />
                <button
                    type="button"
                    className="pos-react-cart__line-note-done"
                    onClick={() => setEditing(false)}
                    aria-label="Done editing note"
                    title="Done — collapse the note editor (Enter)"
                >
                    Done
                </button>
            </div>
            {/* Quick-chip strip — visible only in edit mode. One tap
                appends a common phrase to the note. De-duped so a
                double tap doesn't double-insert. Set by the gym on the
                POS & receipt settings page; empty list → no strip. */}
            {noteChips.length > 0 && (
                <div
                    className="pos-react-cart__line-note-chips"
                    role="group"
                    aria-label="Quick note phrases"
                >
                    {noteChips.map((chip) => {
                        const noteLower = String(note || '').toLowerCase();
                        const isActive = noteLower
                            .split(' · ')
                            .some((p) => p.trim().toLowerCase() === chip.label.toLowerCase());
                        return (
                            <button
                                key={chip.label}
                                type="button"
                                className={`pos-react-cart__line-note-chip ${isActive ? 'is-active' : ''}`}
                                onClick={() => onChange?.(
                                    lineId,
                                    appendNoteChip(note, chip.label),
                                )}
                                title={`Append "${chip.label}" to the note`}
                            >
                                {chip.emoji ? <span aria-hidden="true">{chip.emoji}</span> : null}
                                <span>{chip.label}</span>
                            </button>
                        );
                    })}
                </div>
            )}
        </div>
    );
}

export default memo(CartLine);
