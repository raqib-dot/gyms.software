// @ts-check
import React, { useCallback, useEffect, useState } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { cardReaderStatus, forgetCardReader, hasCardReaderBridge } from '../../card-reader/native.js';

/**
 * Card terminal picker — opens from the topbar terminal chip and the overflow
 * "Terminal status" menu item. Lists every Stripe Terminal reader this register
 * may send to (its home reader plus any shared with it), with each reader's
 * live online / offline / busy-on-another-register state, and lets the cashier
 * pick which reader the next card sale goes to. A reader busy on another
 * register can be taken over (which clears that register's prompt first).
 *
 * Renders a "Not configured" empty state when no reader is available so the
 * cashier knows it's intentional rather than thinking the chip is broken.
 */
export default function TerminalStatusModal() {
    const open = useStore((s) => s.terminal?.modalOpen);
    const close = useStore((s) => s.terminal?.closeModal);
    const refreshAvailable = useStore((s) => s.terminal?.refreshAvailable);
    const selectTerminal = useStore((s) => s.terminal?.selectTerminal);
    const takeOver = useStore((s) => s.terminal?.takeOver);
    const loading = useStore((s) => s.terminal?.availableLoading);
    const takeOverInFlight = useStore((s) => s.terminal?.takeOverInFlight);
    const selectedReaderId = useStore((s) => s.terminal?.selectedReaderId);
    const assigned = useStore((s) => s.terminal?.assigned);
    const terminals = useStore(useShallow((s) => s.terminal?.availableTerminals || []));

    // The handheld this tablet is holding over Bluetooth. Nothing on the
    // server knows about it — a reader talks to one tablet at a time and this
    // is the only place that can say which — so it is read from the app.
    const [handheld, setHandheld] = useState(null);
    const [releasing, setReleasing] = useState('');

    const readHandheld = useCallback(() => {
        if (!hasCardReaderBridge()) {
            setHandheld(null);
            return;
        }
        const s = cardReaderStatus();
        setHandheld(s && (s.connected || s.connecting) ? s : null);
    }, []);

    // Poll the list while the picker is open so busy/online flips show up
    // quickly. Cheap (local reader status, no Stripe round-trip per reader).
    useEffect(() => {
        if (!open) return undefined;
        refreshAvailable?.();
        readHandheld();
        const id = setInterval(() => { refreshAvailable?.(); readHandheld(); }, 4000);
        return () => clearInterval(id);
    }, [open, refreshAvailable, readHandheld]);

    const release = useCallback(() => {
        const answer = forgetCardReader();
        setReleasing(answer.ok
            ? 'Let go. Another terminal can pick it up now — reload this till to take it back.'
            : (answer.message || 'The reader would not let go.'));
        readHandheld();
    }, [readHandheld]);

    if (!open) return null;

    const hasTerminals = terminals.length > 0;

    return (
        <div className="pos-react-modal" role="dialog" aria-modal="true" aria-label="Card terminals">
            <div className="pos-react-modal__backdrop" onClick={close} />
            <div className="pos-react-modal__panel">
                <header className="pos-react-modal__header">
                    <h2>Card terminals</h2>
                    <div style={{ display: 'flex', gap: '0.5rem', alignItems: 'center' }}>
                        <button
                            type="button"
                            onClick={() => refreshAvailable?.()}
                            className="pos-react-btn"
                            disabled={loading}
                            title="Refresh"
                        >
                            {loading ? '…' : '↻'}
                        </button>
                        <button type="button" onClick={close} aria-label="Close" className="pos-react-modal__close">✕</button>
                    </div>
                </header>

                {!hasTerminals ? (
                    <div className="pos-react-empty">
                        <strong>{assigned ? 'No card terminals available right now.' : 'No card terminal paired with this register.'}</strong>
                        <p>Pair or share a Stripe Terminal reader from POS settings → Payment terminals to take card payments.</p>
                    </div>
                ) : (
                    <>
                        <p className="pos-react-terminal-picker__hint">
                            Choose which reader this register sends card payments to. A reader in use on another register can be taken over.
                        </p>
                        <ul className="pos-react-terminal-picker">
                            {terminals.map((t) => {
                                const id = Number(t.id);
                                const busyOther = !!(t.busy && !t.busy.is_self);
                                const tone = busyOther ? 'busy' : (t.online ? 'ok' : 'error');
                                const isSelected = id === Number(selectedReaderId);
                                const statusText = busyOther
                                    ? `In use · ${t.busy.by_label}`
                                    : (t.online ? (t.status || 'online') : (t.status || 'offline'));
                                const tag = t.is_home ? 'home' : (t.is_shared ? 'shared' : '');
                                return (
                                    <li key={id} className={`pos-react-terminal-picker__row${isSelected ? ' is-selected' : ''}`}>
                                        <button
                                            type="button"
                                            className="pos-react-terminal-picker__select"
                                            onClick={() => selectTerminal?.(id)}
                                            aria-pressed={isSelected}
                                        >
                                            <span className={`pos-react-terminal-picker__dot pos-react-terminal-picker__dot--${tone}`} aria-hidden="true" />
                                            <span className="pos-react-terminal-picker__name">
                                                <strong>{t.label || 'Reader'}</strong>
                                                <small>{statusText}{tag ? ` · ${tag}` : ''}</small>
                                            </span>
                                            {isSelected && <span className="pos-react-terminal-picker__check" aria-hidden="true">✓</span>}
                                        </button>
                                        {busyOther && (
                                            <button
                                                type="button"
                                                className="pos-react-btn pos-react-btn--danger pos-react-terminal-picker__takeover"
                                                onClick={() => takeOver?.(id)}
                                                disabled={takeOverInFlight}
                                            >
                                                {takeOverInFlight ? '…' : 'Take over'}
                                            </button>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    </>
                )}

                {handheld && (
                    <div className="pos-react-terminal-picker__handheld">
                        <div>
                            <strong>
                                {handheld.reader_label || handheld.serial_number || 'Handheld reader'}
                                {' '}
                                {handheld.connected ? 'is paired with this till' : 'is pairing with this till'}
                            </strong>
                            <small>
                                {handheld.update_in_progress
                                    ? `Updating the reader — ${handheld.update_progress}% done. Keep it switched on and nearby.`
                                    : 'A Bluetooth reader works with one terminal at a time. Let it go to use it somewhere else.'}
                            </small>
                        </div>
                        <button
                            type="button"
                            className="pos-react-btn pos-react-btn--danger"
                            onClick={release}
                            disabled={handheld.update_in_progress}
                            title={handheld.update_in_progress
                                ? 'Wait for the reader to finish updating itself.'
                                : 'Let this reader go'}
                        >
                            Disconnect
                        </button>
                    </div>
                )}

                {releasing !== '' && (
                    <p className="pos-react-terminal-picker__hint">{releasing}</p>
                )}
            </div>
        </div>
    );
}
