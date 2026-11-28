// @ts-check
import React, { memo, useEffect, useMemo, useRef } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { selectCartTotals } from '../store/slices/cart.slice.js';
import { formatMoney, parseAmount, round2, breakdownChange, currencySymbol } from '../util/money.js';
import { hasLocalPrint } from '../util/nativeBridge.js';
import { createWedgeBuffer } from '../util/scanner.js';
import PaymentKeypad from './PaymentKeypad.jsx';
import StripeWebCheckoutPanel from './StripeWebCheckoutPanel.jsx';
import StripeTerminalPanel from './StripeTerminalPanel.jsx';

function TerminalPanelWithRetryKey() {
    const nonce = useStore((s) => s.checkout.terminalRetryNonce);
    return <StripeTerminalPanel key={nonce} />;
}

// "Add cash" accumulator chips — real UK notes + the two most-used coins, so a
// cashier can build a tender note-by-note (tap £20, tap £5 → £25.00) exactly as
// the customer hands it over. Largest first.
const DENOMINATIONS = [50, 20, 10, 5, 2, 1];

// Payment-method metadata keyed by code. The owner picks WHICH methods show
// and in WHAT ORDER (POS Settings → Registers → POS / Cashier); this just maps
// each code to its chip label/icon/hint. Card splits into web vs terminal
// sub-modes inside the Card panel.
const METHOD_META = {
    cash: { id: 'cash', label: 'Cash', icon: '💵', hint: 'Fast tender + change' },
    card: { id: 'card', label: 'Card', icon: '💳', hint: 'Stripe terminal or web' },
    bank_transfer: { id: 'bank_transfer', label: 'Bank', icon: '🏦', hint: 'Record transfer' },
    other: { id: 'other', label: 'Other', icon: '⋯', hint: 'Manual tender' },
};
// Fallback order when the register has no explicit ordering saved (legacy
// registers / clean installs): Cash + Card lead, Bank + Other follow.
const DEFAULT_METHOD_ORDER = ['cash', 'card', 'bank_transfer', 'other'];

/**
 * Resolve the ordered, enabled methods for the payment grid. An explicit array
 * (owner saved an order) is honoured verbatim — first entry is the default
 * tender; null falls back to the default order. Unknown codes are dropped.
 */
function orderedPaymentMethods(enabled) {
    const ids = Array.isArray(enabled) ? enabled : DEFAULT_METHOD_ORDER;
    return ids.map((id) => METHOD_META[id]).filter(Boolean);
}

/**
 * The Take-payment modal is mode-aware. Two payment methods need numeric entry
 * + change (cash / bank / other) — those get a landscape TWO-PANE layout
 * (tender controls + change hero on the left, amount display + keypad on the
 * right) so the modal stays short and horizontal on a counter tablet. Card
 * payments need no keypad at all and get a compact, focused single column.
 *
 * Subdivided so a keystroke on the keypad only re-renders the amount display +
 * the change hero. The method chips, presets, Stripe panels, and footer all
 * subscribe to disjoint slices and are React.memo'd, so they skip render
 * entirely when only the amount input changes.
 */
export default function CheckoutModal() {
    const open = useStore((s) => s.checkout.open);
    const completedSaleId = useStore((s) => s.checkout.completedSaleId);
    const completedReceipt = useStore(useShallow((s) => s.checkout.completedReceipt));

    if (!open) return null;

    if (completedReceipt) {
        return <CompletedReceiptPanel receipt={completedReceipt} />;
    }

    return <CheckoutBody key={completedSaleId || 'open'} />;
}

/**
 * Hardware keyboard / USB-numpad support for the tender layout. Many counters
 * wire a numeric keypad to the till; mapping it to the on-screen keypad lets a
 * cashier run a whole cash sale without touching the glass. Digits / dot /
 * Backspace edit the tender, Enter completes, Escape cancels. Ignored while a
 * text field (custom tip) owns focus so typing there isn't hijacked, and
 * only active in tender mode (card payments don't take digits).
 *
 * It also catches a WEDGE SCAN at the tender screen — a member QR held
 * under the reader — and routes it to customer.scanQr instead of the
 * keypad. See the capture block below for why that matters.
 */
function useCheckoutKeyboard(enabled) {
    const appendDigit = useStore((s) => s.checkout.appendDigit);
    const appendDot = useStore((s) => s.checkout.appendDot);
    const backspace = useStore((s) => s.checkout.backspace);
    const clearAmount = useStore((s) => s.checkout.clearAmount);
    const close = useStore((s) => s.checkout.close);
    const completeCashSale = useStore((s) => s.checkout.completeCashSale);
    const busy = useStore((s) => s.checkout.busy);
    const scanQr = useStore((s) => s.customer.scanQr);
    const toast = useStore((s) => s.ui.toast);

    // The buffer outlives the effect on purpose. This effect is keyed on `busy`
    // and the keypad actions, so a re-render mid-scan would otherwise drop a
    // half-typed token and send the fragment — which fails its signature check
    // and reads as "this member QR can't be read". It is built once and reaches
    // the current actions through a ref, so caching it cannot staple it to the
    // first render's closure either.
    const handleScanRef = useRef(null);
    handleScanRef.current = (token) => {
        Promise.resolve(scanQr(token)).then((res) => {
            // Nothing renders scanQrError on this path — the tender screen
            // has no scan panel — so the reason has to reach the cashier
            // some other way.
            if (res && res.ok === false) {
                toast('error', res.message || 'Could not read that QR.', 5000);
            }
        });
    };

    const scanBufferRef = useRef(null);
    if (!scanBufferRef.current) {
        scanBufferRef.current = createWedgeBuffer({
            // The tender keypad owns digits, dot and comma; everything else
            // printable is the opening character of a scan.
            isKeypadKey: (key) => (key >= '0' && key <= '9') || key === '.' || key === ',',
            onScan: (token) => handleScanRef.current(token),
        });
    }

    useEffect(() => {
        if (!enabled) return undefined;
        const scanBuffer = scanBufferRef.current;

        function onKeyDown(e) {
            // While a sale is committing, ignore the keyboard entirely — matches
            // the close button (disabled) + backdrop (no-op). Without this, Esc
            // would unmount the modal mid-flush, hiding the change/receipt screen
            // and orphaning a cart that's already been sold.
            if (busy) return;
            // Same for the manager PIN prompt. It binds its own window keydown
            // and swallows digits/Enter/Escape, but preventDefault() does not
            // stop a SIBLING window listener — so without this bail every PIN
            // digit also lands in the cash tender amount and Enter both submits
            // the PIN and completes the sale behind it.
            if (typeof document !== 'undefined' && document.querySelector('.pos-react-manager-override')) return;
            const t = e.target;
            const inField = t && (
                t.tagName === 'INPUT' || t.tagName === 'TEXTAREA'
                || t.tagName === 'SELECT' || t.isContentEditable
            );
            // Let a focused field handle its own keys (including Esc/Enter).
            if (inField) return;
            if (e.ctrlKey || e.metaKey || e.altKey) return;

            // A USB barcode reader is a keyboard, and at the tender screen
            // nothing holds focus — so a scanned member QR used to type
            // itself into the cash keypad and its trailing Enter called
            // completeCashSale(), ringing the sale at a garbage tender with no
            // member attached. The buffer takes the whole burst before the keypad
            // sees a character of it, and Enter finishes the scan, not the sale.
            if (scanBuffer.handleKey(e)) return;

            if (e.key >= '0' && e.key <= '9') {
                e.preventDefault();
                appendDigit(e.key);
            } else if (e.key === '.' || e.key === ',') {
                e.preventDefault();
                appendDot();
            } else if (e.key === 'Backspace') {
                e.preventDefault();
                backspace();
            } else if (e.key === 'Delete') {
                e.preventDefault();
                clearAmount();
            } else if (e.key === 'Enter') {
                e.preventDefault();
                completeCashSale();
            } else if (e.key === 'Escape') {
                e.preventDefault();
                close();
            }
        }
        window.addEventListener('keydown', onKeyDown);
        return () => {
            window.removeEventListener('keydown', onKeyDown);
            // Deliberately NOT reset here — see scanBufferRef above.
        };
    }, [enabled, busy, appendDigit, appendDot, backspace, clearAmount, close, completeCashSale, scanQr, toast]);
}

function CheckoutBody() {
    const method = useStore((s) => s.checkout.paymentMethod);
    const busy = useStore((s) => s.checkout.busy);
    const close = useStore((s) => s.checkout.close);
    // Live-aware: the Web/Terminal sub-mode toggle shows when a reader is
    // available to this register via the page bootstrap OR the live heartbeat
    // binding OR the shared-reader picker (a reader shared to this register
    // that isn't its home reader), not just the frozen page-load flag.
    const terminalAssigned = useStore((s) => !!(
        s.bootstrap?.config?.stripe?.terminal?.assigned
        || s.terminal?.assigned
        || (s.terminal?.availableTerminals || []).length > 0
    ));

    const isCash = method === 'cash' || !method;
    const isCard = method === 'card' || method === 'card_terminal';
    const isCardWeb = method === 'card';
    const isCardTerminal = method === 'card_terminal';
    const isBank = method === 'bank_transfer';
    const isOther = method === 'other';
    // Anything that takes a typed/handed amount + may give change shares the
    // two-pane keypad layout. Card never shows a keypad.
    const isTender = isCash || isBank || isOther;
    const mode = isTender ? 'tender' : 'card';

    useCheckoutKeyboard(isTender);

    return (
        <div className="pos-react-modal pos-react-checkout-modal" role="dialog" aria-modal="true" aria-label="Take payment">
            <div className="pos-react-modal__backdrop" onClick={busy ? undefined : close} />
            <div
                className={`pos-react-modal__panel pos-react-checkout pos-react-checkout--${mode}`}
                data-checkout-mode={mode}
            >
                <ModalHeader />
                <div className="pos-react-checkout__head">
                    <MethodSelector />
                    {isCard && terminalAssigned && <CardSubmodeStrip />}
                    <TipSelector />
                </div>

                {isTender ? (
                    <div className="pos-react-checkout__body">
                        <div className="pos-react-checkout__summary">
                            <ChangeHero />
                            <MiniTotals />
                            <CashPresets />
                            <SplitHelpers />
                            <SplitPaymentRow />
                        </div>
                        <div className="pos-react-checkout__entry">
                            <CashAmountDisplay />
                            <PaymentKeypad />
                        </div>
                    </div>
                ) : (
                    <div className="pos-react-checkout__card">
                        <CardTotalLine />
                        {isCardTerminal && <TerminalReaderPicker />}
                        {isCardWeb && <StripeWebCheckoutPanel />}
                        {isCardTerminal && <TerminalPanelWithRetryKey />}
                    </div>
                )}

                <CheckoutError />
                <FooterActions isTender={isTender} />
            </div>
        </div>
    );
}

const ModalHeader = memo(function ModalHeader() {
    const close = useStore((s) => s.checkout.close);
    const busy = useStore((s) => s.checkout.busy);
    const attached = useStore(useShallow((s) => s.cart.customerSummary));
    const openModal = useStore((s) => s.ui.openModal);
    return (
        <header className="pos-react-modal__header pos-react-checkout__header">
            <h2>Take payment</h2>
            <div className="pos-react-checkout__header-meta">
                {attached && (
                    <button
                        type="button"
                        className="pos-react-checkout__customer-chip"
                        onClick={() => openModal?.('customer')}
                        title="View attached customer"
                    >
                        <span aria-hidden="true">★</span>
                        <span className="pos-react-checkout__customer-chip-name">{attached.name}</span>
                    </button>
                )}
                <button type="button" onClick={close} aria-label="Close" disabled={busy}>✕</button>
            </div>
        </header>
    );
});

const CardSubmodeStrip = memo(function CardSubmodeStrip() {
    const method = useStore((s) => s.checkout.paymentMethod);
    const setPaymentMethod = useStore((s) => s.checkout.setPaymentMethod);
    return (
        <div className="pos-react-modal__submode" role="radiogroup" aria-label="Card capture method">
            <button
                type="button"
                role="radio"
                aria-checked={method === 'card_terminal'}
                className={`pos-react-modal__submode-chip ${method === 'card_terminal' ? 'is-active' : ''}`}
                onClick={() => setPaymentMethod('card_terminal')}
            >
                <span aria-hidden="true">▣</span> Stripe Terminal
            </button>
            <button
                type="button"
                role="radio"
                aria-checked={method === 'card'}
                className={`pos-react-modal__submode-chip ${method === 'card' ? 'is-active' : ''}`}
                onClick={() => setPaymentMethod('card')}
            >
                <span aria-hidden="true">🌐</span> Stripe Web
            </button>
        </div>
    );
});

/**
 * Inline Stripe Terminal reader picker — surfaces only when more than one
 * reader is available to this register. Lets the cashier route the sale to a
 * different physical reader without leaving checkout (previously a trip out to
 * the Terminal status modal). Selecting a reader restarts the terminal panel on
 * the new reader via the retry nonce. Disabled while a sale is in flight.
 */
const TerminalReaderPicker = memo(function TerminalReaderPicker() {
    const readers = useStore(useShallow((s) => s.terminal?.availableTerminals || []));
    const selected = useStore((s) => s.terminal?.selectedReaderId || 0);
    const selectTerminal = useStore((s) => s.terminal?.selectTerminal);
    const retryTerminal = useStore((s) => s.checkout.retryTerminal);
    const busy = useStore((s) => s.checkout.busy);

    if (!Array.isArray(readers) || readers.length < 2) return null;

    return (
        <div className="pos-react-checkout__readers" role="radiogroup" aria-label="Card reader">
            <span className="pos-react-checkout__readers-label">Card reader</span>
            <div className="pos-react-checkout__readers-chips">
                {readers.map((r) => {
                    const active = Number(r.id) === Number(selected);
                    // Stripe reports every Bluetooth reader as offline, because
                    // it has no connection of its own to be online on. Saying
                    // so here sends a cashier looking for a network fault on a
                    // reader that is working — only the till it is paired with
                    // knows whether it is switched on and in range.
                    const tone = r.busy ? 'busy' : (r.is_mobile ? 'paired' : (r.online ? 'online' : 'offline'));
                    return (
                        <button
                            key={r.id}
                            type="button"
                            role="radio"
                            aria-checked={active}
                            disabled={busy}
                            className={`pos-react-checkout__reader ${active ? 'is-active' : ''}`}
                            onClick={() => {
                                if (active) return;
                                selectTerminal?.(r.id);
                                retryTerminal?.();
                            }}
                            title={`${r.label || 'Reader'} — ${tone}${r.is_mobile ? ' · Bluetooth reader (used on its paired till)' : ''}`}
                        >
                            <span className={`pos-react-checkout__reader-dot is-${tone}`} aria-hidden="true" />
                            <span className="pos-react-checkout__reader-label">{r.label || 'Reader'}</span>
                            {r.is_mobile && <span className="pos-react-checkout__reader-state">BT</span>}
                            {r.busy && <span className="pos-react-checkout__reader-state">busy</span>}
                            {!r.busy && !r.online && !r.is_mobile && <span className="pos-react-checkout__reader-state">offline</span>}
                        </button>
                    );
                })}
            </div>
        </div>
    );
});

/**
 * Each chip subscribes only to whether it's currently active. Pressing a
 * keypad digit doesn't re-render any chip — only the amount display.
 */
const MethodSelector = memo(function MethodSelector() {
    // Per-register allowlist + order set by the owner in POS Settings →
    // Registers → POS / Cashier tab. null = no override so every method renders
    // in the default order. Array = render exactly these, in this order, with
    // the FIRST one as the default tender (it's pre-selected on open).
    const enabled = useStore((s) => s.bootstrap?.config?.enabledPaymentMethods);
    const methods = orderedPaymentMethods(enabled);
    const hasOrder = Array.isArray(enabled);

    if (methods.length === 0) {
        return (
            <div className="pos-react-method-selector" role="tablist">
                <div className="pos-react-modal__error" role="alert">
                    No payment methods are enabled for this register. Ask the owner to enable at
                    least one in POS Settings → Registers.
                </div>
            </div>
        );
    }

    // Visual emphasis: in the default layout keep Cash + Card as the two big
    // pills. When the owner has saved an explicit order, only the FIRST method
    // (the default tender) gets the big-pill treatment.
    const primaryCount = hasOrder ? 1 : 2;

    return (
        <div className="pos-react-method-selector" role="tablist">
            <div className="pos-react-method-selector__strip">
                {methods.map((m, i) => (
                    <MethodChip
                        key={m.id}
                        id={m.id}
                        label={m.label}
                        icon={m.icon}
                        hint={m.hint}
                        primary={i < primaryCount}
                        isDefault={i === 0}
                    />
                ))}
            </div>
        </div>
    );
});

const MethodChip = memo(function MethodChip({ id, label, icon, hint, primary, isDefault }) {
    // For the "Card" pill, also flag active when the cashier has the sub-mode
    // set (so toggling between Web/Terminal doesn't deselect the parent chip).
    const isActive = useStore((s) => {
        const m = s.checkout.paymentMethod;
        if (id === 'card') return m === 'card' || m === 'card_terminal';
        return m === id;
    });
    const setPaymentMethod = useStore((s) => s.checkout.setPaymentMethod);
    return (
        <button
            type="button"
            role="tab"
            aria-selected={isActive}
            className={`pos-react-method-selector__chip ${isActive ? 'is-active' : ''} ${primary ? 'is-primary' : ''} ${isDefault ? 'is-default' : ''}`}
            onClick={() => setPaymentMethod(id === 'card' ? 'card_terminal' : id)}
            title={isDefault ? `${hint} · default tender` : hint}
        >
            {isDefault && <span className="pos-react-method-selector__default">Default</span>}
            <span className="pos-react-method-selector__icon" aria-hidden="true">{icon}</span>
            <span className="pos-react-method-selector__body">
                <span className="pos-react-method-selector__label">{label}</span>
                {hint && <span className="pos-react-method-selector__hint">{hint}</span>}
            </span>
        </button>
    );
});

/**
 * TipSelector — preset percentages + Custom + No tip. Pressing a preset updates
 * the tipAmount in the slice, which the change hero + totals read and which the
 * payment-amount input pre-fills.
 */
const TipSelector = memo(function TipSelector() {
    const tipMode = useStore((s) => s.checkout.tipMode);
    const tipPercent = useStore((s) => s.checkout.tipPercent);
    const tipAmount = useStore((s) => s.checkout.tipAmount);
    const setTipPercent = useStore((s) => s.checkout.setTipPercent);
    const setTipCustom = useStore((s) => s.checkout.setTipCustom);
    const clearTip = useStore((s) => s.checkout.clearTip);
    // Set while the card reader holds an amount ('reader') and once the card
    // has paid it ('charged'). The reader cannot be told a new amount, so the
    // tip stays as it is until the cashier cancels the reader.
    const tipLock = useStore((s) => s.checkout.terminalTipLock);
    const locked = !!tipLock;

    const PRESETS = [10, 12, 15, 20];
    const [showCustom, setShowCustom] = React.useState(false);
    const [draft, setDraft] = React.useState('');

    const handleCustom = (e) => {
        e?.preventDefault?.();
        const value = parseFloat(draft);
        if (!isFinite(value) || value < 0) return;
        setTipCustom(value);
        setShowCustom(false);
        setDraft('');
    };

    return (
        <div className="pos-react-tip-selector" role="group" aria-label="Tip">
            <span className="pos-react-tip-selector__label">Tip</span>
            <div className="pos-react-tip-selector__chips">
                <button
                    type="button"
                    className={`pos-react-tip-selector__chip ${tipMode === 'none' ? 'is-active' : ''}`}
                    onClick={() => clearTip()}
                    aria-pressed={tipMode === 'none'}
                    disabled={locked}
                >
                    No tip
                </button>
                {PRESETS.map((pct) => (
                    <button
                        key={pct}
                        type="button"
                        className={`pos-react-tip-selector__chip ${tipMode === 'percent' && tipPercent === pct ? 'is-active' : ''}`}
                        onClick={() => setTipPercent(pct)}
                        aria-pressed={tipMode === 'percent' && tipPercent === pct}
                        disabled={locked}
                    >
                        {pct}%
                    </button>
                ))}
                {(!showCustom || locked) ? (
                    <button
                        type="button"
                        className={`pos-react-tip-selector__chip ${tipMode === 'custom' ? 'is-active' : ''}`}
                        onClick={() => { setShowCustom(true); setDraft(tipAmount > 0 ? String(tipAmount) : ''); }}
                        aria-pressed={tipMode === 'custom'}
                        disabled={locked}
                    >
                        {tipMode === 'custom' && tipAmount > 0 ? `Custom · ${formatMoney(tipAmount)}` : 'Custom'}
                    </button>
                ) : (
                    <form onSubmit={handleCustom} className="pos-react-tip-selector__custom">
                        <span>{currencySymbol()}</span>
                        <input
                            type="number"
                            step="0.01"
                            min="0"
                            value={draft}
                            onChange={(e) => setDraft(e.target.value)}
                            autoFocus
                            placeholder="0.00"
                        />
                        <button type="submit">OK</button>
                        <button type="button" onClick={() => { setShowCustom(false); setDraft(''); }}>✕</button>
                    </form>
                )}
                {locked && (
                    <span className="pos-react-tip-selector__hint">
                        {tipLock === 'charged'
                            ? 'The card has been charged, so the tip cannot change.'
                            : 'Cancel the reader to change the tip.'}
                    </span>
                )}
            </div>
        </div>
    );
});

/**
 * Change-due hero — the single most-glanced number on a cash sale. Big and
 * colour-coded so the cashier reads it from arm's length: green change to give
 * back (with a note/coin breakdown), amber when the customer is still short,
 * neutral when exact, accent when splitting. Re-renders on each keystroke;
 * everything else around it does not.
 */
const ChangeHero = memo(function ChangeHero() {
    const total = useStore((s) => selectCartTotals(s).total);
    const tipAmount = useStore((s) => s.checkout.tipAmount || 0);
    const amount = useStore((s) => s.checkout.paymentAmount);
    const splitOn = useStore((s) => s.checkout.splitPayment);
    const second = useStore((s) => s.checkout.secondPaymentAmount);

    const grand = round2((Number(total) || 0) + (Number(tipAmount) || 0));
    const first = parseAmount(amount);
    const tendered = round2(first + (splitOn ? parseAmount(second) : 0));
    const change = round2(tendered - grand);
    const breakdown = useMemo(() => (change > 0.0049 ? breakdownChange(change) : []), [change]);

    let state = 'exact';
    if (splitOn) state = 'split';
    else if (change > 0.0049) state = 'change';
    else if (change < -0.0049) state = 'short';

    const config = {
        change: { label: 'Change to give', value: formatMoney(change) },
        short: { label: 'Still owed', value: formatMoney(round2(grand - tendered)) },
        exact: { label: 'Exact — ready', value: formatMoney(grand) },
        split: { label: 'Split payment', value: formatMoney(grand) },
    }[state];

    return (
        // Not a live region: the amount display below is the single
        // per-keystroke announcer. This hero is a derived visual cue, so a
        // second simultaneous aria-live would double up every announcement.
        <div className={`pos-react-checkout__hero is-${state}`}>
            <span className="pos-react-checkout__hero-label">{config.label}</span>
            <strong className="pos-react-checkout__hero-value">{config.value}</strong>
            {state === 'change' && breakdown.length > 0 && (
                <div className="pos-react-checkout__hero-breakdown" aria-hidden="true">
                    {breakdown.map((b) => (
                        <span key={b.label} className="pos-react-checkout__hero-coin">
                            {b.count}<span aria-hidden="true">×</span>{b.label}
                        </span>
                    ))}
                </div>
            )}
            {state === 'split' && (
                <div className="pos-react-checkout__hero-breakdown">
                    <span className="pos-react-checkout__hero-coin">{formatMoney(first)} + {formatMoney(parseAmount(second))}</span>
                </div>
            )}
        </div>
    );
});

/**
 * Compact reference totals beneath the hero: the bill total, tip (when set),
 * and what's been tendered. The hero owns the "change" story; this is the
 * supporting detail.
 */
const MiniTotals = memo(function MiniTotals() {
    const total = useStore((s) => selectCartTotals(s).total);
    const tipAmount = useStore((s) => s.checkout.tipAmount || 0);
    const amount = useStore((s) => s.checkout.paymentAmount);
    const splitOn = useStore((s) => s.checkout.splitPayment);
    const second = useStore((s) => s.checkout.secondPaymentAmount);
    // Match the hero: in split mode both legs together make up the tender.
    const tendered = round2(parseAmount(amount) + (splitOn ? parseAmount(second) : 0));
    return (
        <div className="pos-react-checkout__totals">
            <div>
                <span>Total due</span>
                <strong>{formatMoney(total)}</strong>
            </div>
            {tipAmount > 0 && (
                <div>
                    <span>Tip</span>
                    <strong>+{formatMoney(tipAmount)}</strong>
                </div>
            )}
            <div>
                <span>Tendered</span>
                <strong>{formatMoney(tendered)}</strong>
            </div>
        </div>
    );
});

/**
 * Card-mode total banner — replaces the keypad's amount display. Shows exactly
 * what the customer's card will be charged (incl. tip) plus a "present card"
 * hint so the cashier knows there's nothing to type here.
 */
const CardTotalLine = memo(function CardTotalLine() {
    const total = useStore((s) => selectCartTotals(s).total);
    const tipAmount = useStore((s) => s.checkout.tipAmount || 0);
    const grand = round2((Number(total) || 0) + (Number(tipAmount) || 0));
    return (
        <div className="pos-react-checkout__card-total">
            <span className="pos-react-checkout__card-total-label">Charge to card</span>
            <strong className="pos-react-checkout__card-total-value">{formatMoney(grand)}</strong>
            {tipAmount > 0 && (
                <span className="pos-react-checkout__card-total-tip">incl. {formatMoney(tipAmount)} tip</span>
            )}
            <span className="pos-react-checkout__card-total-hint">Insert, tap or swipe the card to charge</span>
        </div>
    );
});

const CashAmountDisplay = memo(function CashAmountDisplay() {
    const amount = useStore((s) => s.checkout.paymentAmount);
    const touched = useStore((s) => s.checkout.tenderTouched);
    return (
        <div className="pos-react-checkout__amount-wrap">
            <span className="pos-react-checkout__amount-cap">
                {touched ? 'Tendered' : 'Suggested — tap a key or note to change'}
            </span>
            <div
                className={`pos-react-modal__amount ${touched ? '' : 'is-suggested'}`}
                aria-live="polite"
                aria-atomic="true"
                aria-label={`${touched ? 'Tendered' : 'Suggested amount'}: ${currencySymbol()}${amount || '0.00'}`}
                data-testid="pos-checkout-amount"
            >
                {amount || '0.00'}
            </div>
        </div>
    );
});

/**
 * Quick-tender controls, split into two intents the cashier reads instantly:
 *   • "Tender exact / round up" — SET the tendered amount (Exact, smart
 *     round-ups to the nearest 5p / £1 / £5) for the common over-tender.
 *   • "Add cash" — ACCUMULATE notes/coins (tap £20, tap £5 → £25) for
 *     counting cash as it's handed over.
 */
const CashPresets = memo(function CashPresets() {
    const total = useStore((s) => selectCartTotals(s).total);
    const tipAmount = useStore((s) => s.checkout.tipAmount || 0);
    const setPreset = useStore((s) => s.checkout.setPreset);
    const addToTender = useStore((s) => s.checkout.addToTender);

    const grand = round2((Number(total) || 0) + (Number(tipAmount) || 0));
    // Round-up suggestions, smallest useful first: next 5p (cash-friendly
    // change), next whole £, next £5. Skip any that equal the grand or each
    // other; cap at 3 so the row stays one or two lines.
    const roundUpSteps = useMemo(() => {
        const steps = [];
        const pushUnique = (val) => {
            const v = round2(val);
            if (v <= grand + 0.001) return;
            if (steps.some((s) => Math.abs(s.value - v) < 0.005)) return;
            steps.push({ value: v });
        };
        const pence = Math.round(grand * 100);
        pushUnique((Math.ceil(pence / 5) * 5) / 100); // nearest 5p up
        const wholePound = Math.ceil(grand);
        if (Math.abs(wholePound - grand) > 0.005) pushUnique(wholePound);
        pushUnique(Math.ceil(grand / 5) * 5); // next £5
        return steps.slice(0, 3);
    }, [grand]);

    return (
        <div className="pos-react-tender__quick">
            <div className="pos-react-tender__quick-group">
                <span className="pos-react-tender__quick-label">Tender exact / round up</span>
                <div className="pos-react-modal__presets">
                    <button
                        type="button"
                        className="pos-react-modal__preset--exact"
                        onClick={() => setPreset(grand)}
                        title="Tender exactly the total"
                    >
                        Exact
                    </button>
                    {roundUpSteps.map((s) => (
                        <button
                            key={s.value}
                            type="button"
                            className="pos-react-modal__preset--smart"
                            onClick={() => setPreset(s.value)}
                            title={`Round up to ${formatMoney(s.value)} — change ${formatMoney(s.value - grand)}`}
                        >
                            ↑ {formatMoney(s.value)}
                        </button>
                    ))}
                </div>
            </div>
            <div className="pos-react-tender__quick-group">
                <span className="pos-react-tender__quick-label">Add cash</span>
                <div className="pos-react-modal__denoms">
                    {DENOMINATIONS.map((d) => (
                        <button
                            key={d}
                            type="button"
                            onClick={() => addToTender(d)}
                            title={`Add ${formatMoney(d)} to the tender`}
                        >
                            +{formatMoney(d)}
                        </button>
                    ))}
                </div>
            </div>
        </div>
    );
});

/**
 * Even-split presets — when two or more people are paying for one sale,
 * pre-fill the tender with total/N so the cashier doesn't do the division.
 * Pairs with the "Split with another method" row below.
 */
const SplitHelpers = memo(function SplitHelpers() {
    const total = useStore((s) => selectCartTotals(s).total);
    const setPreset = useStore((s) => s.checkout.setPreset);

    const evenSplits = useMemo(
        () => [2, 3, 4].map((n) => ({ n, share: round2(total / n) })),
        [total],
    );

    if (total <= 0) return null;

    return (
        <div className="pos-react-modal__split-helpers">
            <div>
                <span className="pos-react-modal__split-helpers-label">Split evenly</span>
                <div className="pos-react-modal__split-helpers-row">
                    {evenSplits.map((split) => (
                        <button
                            key={split.n}
                            type="button"
                            onClick={() => setPreset(split.share)}
                            title={`Split ${formatMoney(total)} between ${split.n} people`}
                        >
                            ÷{split.n} = {formatMoney(split.share)}
                        </button>
                    ))}
                </div>
            </div>
        </div>
    );
});

const SPLIT_METHODS = [
    { id: 'cash', label: 'Cash' },
    { id: 'card', label: 'Card' },
    { id: 'bank_transfer', label: 'Bank' },
    { id: 'other', label: 'Other' },
];

const SplitPaymentRow = memo(function SplitPaymentRow() {
    const splitOn = useStore((s) => s.checkout.splitPayment);
    const toggleSplit = useStore((s) => s.checkout.toggleSplit);
    const firstMethod = useStore((s) => s.checkout.paymentMethod);
    const firstAmount = useStore((s) => s.checkout.paymentAmount);
    const secondMethod = useStore((s) => s.checkout.secondPaymentMethod);
    const secondAmount = useStore((s) => s.checkout.secondPaymentAmount);
    const setSecondMethod = useStore((s) => s.checkout.setSecondMethod);
    // Same per-register allowlist + order as the primary picker.
    const enabled = useStore((s) => s.bootstrap?.config?.enabledPaymentMethods);
    const splitMethods = Array.isArray(enabled)
        ? enabled.map((id) => SPLIT_METHODS.find((m) => m.id === id)).filter(Boolean)
        : SPLIT_METHODS;

    const firstLabel = (firstMethod || 'cash').replace(/_/g, ' ');

    return (
        <div className={`pos-react-modal__split ${splitOn ? 'is-on' : ''}`}>
            <button
                type="button"
                className="pos-react-modal__split-toggle"
                onClick={toggleSplit}
                aria-pressed={splitOn}
                disabled={splitMethods.length < 2}
                title={splitMethods.length < 2
                    ? 'Split requires at least two enabled payment methods'
                    : 'Split between two payment methods'}
            >
                <span className="pos-react-modal__split-toggle-dot" aria-hidden="true" />
                {splitOn ? 'Split payment on' : 'Split with another method'}
            </button>
            {splitOn && (
                <div className="pos-react-modal__split-body">
                    <div className="pos-react-modal__split-leg">
                        <span>{firstLabel}</span>
                        <strong>{formatMoney(parseAmount(firstAmount))}</strong>
                    </div>
                    <div className="pos-react-modal__split-methods" role="radiogroup" aria-label="Second payment method">
                        {splitMethods.map((m) => (
                            <button
                                key={m.id}
                                type="button"
                                role="radio"
                                aria-checked={secondMethod === m.id}
                                className={`pos-react-modal__split-method ${secondMethod === m.id ? 'is-active' : ''}`}
                                onClick={() => setSecondMethod(m.id)}
                            >
                                {m.label}
                            </button>
                        ))}
                    </div>
                    <div className="pos-react-modal__split-amount" aria-live="polite">
                        <span>{secondMethod.replace(/_/g, ' ')} covers</span>
                        <strong>{formatMoney(parseAmount(secondAmount))}</strong>
                    </div>
                </div>
            )}
        </div>
    );
});

const CheckoutError = memo(function CheckoutError() {
    const error = useStore((s) => s.checkout.error);
    if (!error) return null;
    return <div className="pos-react-modal__error" role="alert">{error}</div>;
});

const FooterActions = memo(function FooterActions({ isTender }) {
    const busy = useStore((s) => s.checkout.busy);
    const close = useStore((s) => s.checkout.close);
    const completeCashSale = useStore((s) => s.checkout.completeCashSale);
    const total = useStore((s) => selectCartTotals(s).total);
    const tipAmount = useStore((s) => s.checkout.tipAmount || 0);
    const amount = useStore((s) => s.checkout.paymentAmount);
    const splitOn = useStore((s) => s.checkout.splitPayment);
    const second = useStore((s) => s.checkout.secondPaymentAmount);

    const grand = round2((Number(total) || 0) + (Number(tipAmount) || 0));
    const tendered = round2(parseAmount(amount) + (splitOn ? parseAmount(second) : 0));
    const change = round2(tendered - grand);
    const covered = tendered >= grand - 0.0049;

    const giving = isTender && !busy && !splitOn && change > 0.0049;

    let buttonLabel;
    if (busy) buttonLabel = 'Processing…';
    else if (splitOn) buttonLabel = `Complete · split ${formatMoney(grand)}`;
    else if (change > 0.0049) buttonLabel = `Complete · give ${formatMoney(change)} change`;
    else if (change < -0.0049) buttonLabel = `Add ${formatMoney(round2(grand - tendered))} more`;
    else buttonLabel = 'Complete sale';

    return (
        <div className="pos-react-modal__actions pos-react-checkout__actions">
            <button type="button" className="pos-react-btn" onClick={close} disabled={busy}>
                Cancel
            </button>
            {isTender && (
                <button
                    type="button"
                    className={`pos-react-btn pos-react-btn--primary pos-react-checkout__complete ${giving ? 'is-giving' : ''}`}
                    onClick={() => completeCashSale()}
                    disabled={busy || !covered}
                >
                    {buttonLabel}
                </button>
            )}
        </div>
    );
});

function CompletedReceiptPanel({ receipt }) {
    const finalizeSale = useStore((s) => s.checkout.finalizeSale);
    const printCompletedReceipt = useStore((s) => s.checkout.printCompletedReceipt);
    const isLocal = String(receipt.saleId || '').startsWith('local-');
    // Canonical receipt route is /pos/sales/{sale}/receipt (named route
    // pos.receipt) — the printable browser view served by
    // OwnerPosController::receipt.
    const receiptUrl = (!isLocal && receipt.saleId)
        ? `/pos/sales/${receipt.saleId}/receipt`
        : null;
    // Read off the receipt: the cart is emptied as soon as the sale is
    // recorded, so the customer is no longer on it when this screen shows.
    const customerSummary = receipt.customer || null;

    // The customer-facing order number: the register-allocated sequence
    // ("2-047") when present, the server sale id otherwise. The local-<uuid>
    // sync key is never shown — offline sales surface their allocated
    // number plus a "syncs on reconnect" note instead.
    const orderNumber = receipt.orderNumber
        || (!isLocal && receipt.saleId ? receipt.saleId : null);

    return (
        <div className="pos-react-modal" role="dialog" aria-modal="true" aria-label="Sale complete">
            <div className="pos-react-modal__backdrop" />
            <div className="pos-react-modal__panel pos-react-receipt">
                <div className="pos-react-receipt__icon" aria-hidden="true">
                    <span>✓</span>
                </div>
                <h2 className="pos-react-receipt__heading">Sale complete</h2>
                <p className="pos-react-receipt__sub">
                    {orderNumber
                        ? <>Sale <strong>#{orderNumber}</strong>{isLocal && ' · syncs when back online'}</>
                        : 'Sale queued offline — will sync on reconnect'}
                </p>
                <div className="pos-react-receipt__totals">
                    <div>
                        <span>Total</span>
                        <strong>{formatMoney(receipt.total)}</strong>
                    </div>
                    {receipt.tendered != null && (
                        <div>
                            <span>Tendered</span>
                            <strong>{formatMoney(receipt.tendered)}</strong>
                        </div>
                    )}
                    {receipt.change > 0 && (
                        <div className="pos-react-receipt__change">
                            <span>Change</span>
                            <strong>{formatMoney(receipt.change)}</strong>
                        </div>
                    )}
                    <div className="pos-react-receipt__method">
                        <span>Paid with</span>
                        <strong>{(receipt.method || 'cash').replace(/_/g, ' ')}</strong>
                    </div>
                </div>

                {receipt.change > 0 && (() => {
                    const coins = breakdownChange(receipt.change);
                    if (!coins.length) return null;
                    return (
                        <div className="pos-react-receipt__breakdown" aria-label="Change breakdown">
                            {coins.map((b) => (
                                <span key={b.label} className="pos-react-checkout__hero-coin">
                                    {b.count}<span aria-hidden="true">×</span>{b.label}
                                </span>
                            ))}
                        </div>
                    );
                })()}

                <div className="pos-react-receipt__actions">
                    {/* Local-first: a native till composes + prints from the
                        completedReceipt snapshot (works offline, incl. still-
                        syncing local-<uuid> sales); the web POS keeps needing a
                        synced server id for the classic queued reprint. */}
                    {((!isLocal && receipt.saleId) || (hasLocalPrint() && Array.isArray(receipt.items) && receipt.totalsSnapshot)) && (
                        <button
                            type="button"
                            className="pos-react-btn"
                            onClick={() => printCompletedReceipt?.()}
                            title="Print a receipt copy on the till's receipt printer"
                        >
                            🖨 Print
                        </button>
                    )}
                    {receiptUrl && (
                        <a
                            href={receiptUrl}
                            target="_blank"
                            rel="noopener"
                            className="pos-react-btn"
                        >
                            ↗ View receipt
                        </a>
                    )}
                    {customerSummary?.email && (
                        <a
                            href={`mailto:${customerSummary.email}?subject=Receipt%20%23${encodeURIComponent(orderNumber || receipt.saleId)}`}
                            className="pos-react-btn"
                        >
                            ✉ Email
                        </a>
                    )}
                    {customerSummary?.phone && (
                        <a
                            href={`sms:${customerSummary.phone}?body=Your%20receipt%3A%20%23${encodeURIComponent(orderNumber || receipt.saleId)}`}
                            className="pos-react-btn"
                        >
                            💬 SMS
                        </a>
                    )}
                </div>
                <div className="pos-react-receipt__primary">
                    <button type="button" className="pos-react-btn pos-react-btn--primary" onClick={finalizeSale}>
                        New sale
                    </button>
                </div>
            </div>
        </div>
    );
}
