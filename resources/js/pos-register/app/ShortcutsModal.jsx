// @ts-check
import React from 'react';
import { useStore } from '../hooks/useStore.js';

/**
 * Keyboard shortcuts cheatsheet. Opens via "?" or via the topbar
 * overflow menu. Renders a clean 2-column grid of key combos so the
 * cashier can learn the bindings at a glance.
 */
const SHORTCUTS = [
    { keys: ['?'], label: 'Show this cheatsheet' },
    { keys: ['/'], label: 'Focus the product search' },
    { keys: ['0', '–', '9'], label: 'Bulk-add — next tile tap uses this as the quantity' },
    { keys: ['F1', '–', 'F8'], label: 'Quick keys — add bound product to cart' },
    { keys: ['F2'], label: 'Open the customer modal' },
    { keys: ['F4'], label: 'Open the Order Hub' },
    { keys: ['F5'], label: 'Refresh the Order Hub list' },
    { keys: ['F9'], label: 'Open checkout — cash' },
    { keys: ['F10'], label: 'Open checkout — card' },
    { keys: ['Ctrl', 'H'], label: 'Hold the current order' },
    { keys: ['Ctrl', 'L'], label: 'Open print queue' },
    { keys: ['Ctrl', 'M'], label: 'Open stock alerts' },
    { keys: ['Ctrl', 'E'], label: 'Open recent transactions' },
    { keys: ['Ctrl', 'B'], label: 'Open cash drawer ledger' },
    { keys: ['Ctrl', 'Y'], label: 'Open shift activity' },
    { keys: ['Esc'], label: 'Close the topmost modal' },
];

export default function ShortcutsModal() {
    const open = useStore((s) => s.ui.openModals.includes('shortcuts'));
    const close = useStore((s) => s.ui.closeModal);
    if (!open) return null;
    return (
        <div className="pos-react-modal" role="dialog" aria-modal="true" aria-label="Keyboard shortcuts">
            <div className="pos-react-modal__backdrop" onClick={() => close('shortcuts')} />
            <div className="pos-react-modal__panel pos-react-modal__panel--narrow">
                <header className="pos-react-modal__header">
                    <h2>Keyboard shortcuts</h2>
                    <button type="button" onClick={() => close('shortcuts')} aria-label="Close" className="pos-react-modal__close">✕</button>
                </header>
                <ul className="pos-react-shortcuts">
                    {SHORTCUTS.map((s, i) => (
                        <li key={i}>
                            <div className="pos-react-shortcuts__keys">
                                {s.keys.map((k, j) => (
                                    <kbd key={j}>{k}</kbd>
                                ))}
                            </div>
                            <span className="pos-react-shortcuts__label">{s.label}</span>
                        </li>
                    ))}
                </ul>
            </div>
        </div>
    );
}
