// @ts-check
import React, { useEffect, useState } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { relativeTime } from '../util/time.js';
import { hasPrinterCheck, hasPrinterScan } from '../util/nativeBridge.js';

/**
 * A printer the search found, waiting to be named and added. The name starts
 * as its make and model when it gave them, and the cashier can change it to
 * where the printer sits before adding it.
 *
 * One still on the network it left the factory on cannot be used from here,
 * so its row offers to move it onto this network first.
 */
function FoundPrinterRow({ found, busy, onAdd, adopt, onAdopt }) {
    const [name, setName] = useState(found.name);

    if (found.foreign) {
        const moving = adopt.state === 'running' && adopt.host === found.host;
        return (
            <li className="pos-react-printer-add pos-react-printer-add--foreign">
                <div className="pos-react-printer-row__id" style={{ alignSelf: 'center' }}>
                    <strong>Printer on another network</strong>
                    <span className="pos-react-printer-row__addr">{found.address}</span>
                    <span style={{ display: 'block', fontSize: '0.8rem', color: 'var(--pos-react-muted)' }}>
                        Still on its factory address. Move it onto this network and the till can print to it.
                    </span>
                </div>
                <button
                    type="button"
                    className="pos-react-btn pos-react-btn--primary"
                    onClick={() => onAdopt(found.host)}
                    disabled={busy || adopt.state === 'running'}
                >
                    {moving ? 'Moving… about a minute' : 'Move to this network'}
                </button>
            </li>
        );
    }

    return (
        <li className="pos-react-printer-add">
            <input
                type="text"
                className="pos-react-input"
                value={name}
                onChange={(e) => setName(e.target.value)}
                maxLength={80}
                aria-label={`Name for the printer at ${found.address}`}
            />
            <span className="pos-react-printer-row__addr" style={{ alignSelf: 'center' }}>{found.address}</span>
            <button
                type="button"
                className="pos-react-btn pos-react-btn--primary"
                onClick={() => onAdd(found.address, name)}
                disabled={busy || !name.trim()}
            >
                Add & use
            </button>
        </li>
    );
}

/**
 * DeviceHubModal — peripheral health + printer management. Opens from the
 * topbar overflow ("🔌 Device hub"). Lists the SHARED printer registry,
 * lets the cashier pick which printer this till uses, find one on the network
 * (native till) or add one by IP, test it, and fire the cash drawer through
 * it. The customer display and the Stripe Terminal status are shown alongside.
 */
export default function DeviceHubModal() {
    const open = useStore((s) => s.deviceHub.open);
    const printers = useStore(useShallow((s) => s.deviceHub.printers));
    const selectedPrinterId = useStore((s) => s.deviceHub.selectedPrinterId);
    const receiptPrinter = useStore(useShallow((s) => s.deviceHub.receiptPrinter));
    const customerDisplay = useStore(useShallow((s) => s.deviceHub.customerDisplay));
    const register = useStore(useShallow((s) => s.deviceHub.register));
    const loading = useStore((s) => s.deviceHub.loading);
    const refreshing = useStore((s) => s.deviceHub.refreshing);
    const busy = useStore((s) => s.deviceHub.busy);
    const error = useStore((s) => s.deviceHub.error);
    const lastPolled = useStore((s) => s.deviceHub.lastPolledAt);

    const terminal = useStore(useShallow((s) => ({
        assigned: s.terminal?.assigned,
        online: s.terminal?.online,
        status: s.terminal?.status,
        label: s.terminal?.label,
        lastPolledAt: s.terminal?.lastPolledAt,
    })));
    const refreshTerminal = useStore((s) => s.terminal?.refreshStatus);

    const closeModal = useStore((s) => s.deviceHub.closeModal);
    const refresh = useStore((s) => s.deviceHub.refresh);
    const openCashDrawer = useStore((s) => s.deviceHub.openCashDrawer);
    const openCustomerDisplay = useStore((s) => s.deviceHub.openCustomerDisplay);
    const selectPrinter = useStore((s) => s.deviceHub.selectPrinter);
    const registerPrinter = useStore((s) => s.deviceHub.registerPrinter);
    const testPrinter = useStore((s) => s.deviceHub.testPrinter);
    const scan = useStore(useShallow((s) => s.deviceHub.scan));
    const adopt = useStore(useShallow((s) => s.deviceHub.adopt));
    const reachability = useStore(useShallow((s) => s.deviceHub.reachability));
    const scanForPrinters = useStore((s) => s.deviceHub.scanForPrinters);
    const addFoundPrinter = useStore((s) => s.deviceHub.addFoundPrinter);
    const adoptFoundPrinter = useStore((s) => s.deviceHub.adoptFoundPrinter);
    const checkPrinters = useStore((s) => s.deviceHub.checkPrinters);
    const removePrinter = useStore((s) => s.deviceHub.removePrinter);
    const closeScan = useStore((s) => s.deviceHub.closeScan);

    const [showAdd, setShowAdd] = useState(false);
    const [addName, setAddName] = useState('');
    const [addAddress, setAddAddress] = useState('');

    useEffect(() => {
        if (!open) return undefined;
        const intervalId = setInterval(refresh, 20000);
        return () => clearInterval(intervalId);
    }, [open, refresh]);

    if (!open) return null;

    const canScan = hasPrinterScan();
    const canCheck = hasPrinterCheck();
    const scanning = scan.state === 'running';

    const confirmRemove = (p) => {
        const ok = typeof window !== 'undefined' && typeof window.confirm === 'function'
            ? window.confirm(`Remove "${p.name}" from the till? Any till printing to it will stop.`)
            : true;
        if (ok) removePrinter(p.id);
    };

    const submitAdd = async () => {
        const ok = await registerPrinter({ name: addName, address: addAddress, purpose: 'receipt', connection_type: 'network' });
        if (ok) {
            setAddName('');
            setAddAddress('');
            setShowAdd(false);
        }
    };

    return (
        <div className="pos-react-modal" role="dialog" aria-modal="true" aria-label="Device hub">
            <div className="pos-react-modal__backdrop" onClick={closeModal} />
            <div className="pos-react-modal__panel pos-react-modal__panel--wide">
                <header className="pos-react-modal__header">
                    <h2>Device hub</h2>
                    <div style={{ display: 'flex', gap: '0.5rem', alignItems: 'center' }}>
                        {refreshing && <span className="pos-react-modal__refresh-hint" aria-live="polite">Updating…</span>}
                        <button type="button" onClick={() => { refresh(); checkPrinters(); }} className="pos-react-btn" title="Refresh">↻</button>
                        <button type="button" onClick={closeModal} aria-label="Close" className="pos-react-modal__close">✕</button>
                    </div>
                </header>

                {error && (
                    <div className="pos-react-banner pos-react-banner--error" role="alert">
                        {error}
                    </div>
                )}

                <section className="pos-react-device-grid" aria-label="Devices">
                    {/* Register card — identity anchor */}
                    <article className="pos-react-device-card pos-react-device-card--register">
                        <header>
                            <strong>{register?.name || 'This register'}</strong>
                            <span className="pos-react-device-card__pill">Active</span>
                        </header>
                        <p>Register #{register?.id}</p>
                        {lastPolled > 0 && (
                            <footer>Last refreshed {relativeTime(new Date(lastPolled))}</footer>
                        )}
                    </article>

                    {/* Terminal — live status mirrors topbar pill */}
                    <article className={`pos-react-device-card pos-react-device-card--terminal pos-react-device-card--${terminal.status || 'unknown'}`}>
                        <header>
                            <strong>{terminal.label || 'Stripe Terminal'}</strong>
                            <span className={`pos-react-device-card__pill pos-react-device-card__pill--${terminal.status || 'unknown'}`}>
                                {terminal.assigned ? (terminal.status || 'unknown') : 'unassigned'}
                            </span>
                        </header>
                        <p>{terminal.assigned ? 'Reader paired' : 'No terminal paired to this register'}</p>
                        <footer>
                            <button
                                type="button"
                                className="pos-react-btn"
                                onClick={() => refreshTerminal?.()}
                                disabled={!terminal.assigned}
                            >
                                ↻ Refresh status
                            </button>
                        </footer>
                    </article>

                    {/* Customer display */}
                    <article className={`pos-react-device-card pos-react-device-card--display ${customerDisplay?.enabled ? 'is-enabled' : 'is-disabled'}`}>
                        <header>
                            <strong>Customer display</strong>
                            <span className={`pos-react-device-card__pill pos-react-device-card__pill--${customerDisplay?.enabled ? 'online' : 'offline'}`}>
                                {customerDisplay?.enabled ? 'Enabled' : 'Disabled'}
                            </span>
                        </header>
                        <p>{customerDisplay?.enabled ? 'Shows the sale on a customer-facing screen as you ring it up.' : 'Customer display not switched on in POS settings.'}</p>
                        <footer>
                            <button
                                type="button"
                                className="pos-react-btn"
                                onClick={() => openCustomerDisplay()}
                                disabled={!customerDisplay?.enabled}
                            >
                                Open in window
                            </button>
                        </footer>
                    </article>

                    {/* Cash drawer — fires through this till's receipt printer */}
                    <article className="pos-react-device-card pos-react-device-card--drawer">
                        <header>
                            <strong>Cash drawer</strong>
                        </header>
                        <p>{receiptPrinter ? `Fires through ${receiptPrinter.name}.` : 'Select a receipt printer first — the drawer fires through it.'}</p>
                        <footer>
                            <button type="button" className="pos-react-btn" onClick={() => openCashDrawer()} disabled={!receiptPrinter}>
                                💰 Open drawer
                            </button>
                        </footer>
                    </article>
                </section>

                <section className="pos-react-device-printers" aria-label="Printers">
                    <header className="pos-react-device-printers__head">
                        <h3>Printers</h3>
                        <div style={{ display: 'flex', gap: '0.5rem', alignItems: 'center' }}>
                            <span className="pos-react-device-printers__assigned">
                                {receiptPrinter ? `Printing to: ${receiptPrinter.name}` : 'No printer selected'}
                            </span>
                            {canScan && (
                                <button type="button" className="pos-react-btn" onClick={() => scanForPrinters()} disabled={scanning}>
                                    {scanning ? 'Looking…' : 'Find printers'}
                                </button>
                            )}
                            <button type="button" className="pos-react-btn" onClick={() => setShowAdd((v) => !v)}>
                                {showAdd ? 'Cancel' : '+ Add printer'}
                            </button>
                        </div>
                    </header>

                    {scanning && (
                        <div className="pos-react-empty" aria-live="polite">
                            Looking for printers on this network, and on the networks new printers arrive on. This takes about thirty seconds.
                        </div>
                    )}

                    {scan.error && (
                        <div className="pos-react-banner pos-react-banner--error" role="alert">
                            {scan.error}
                        </div>
                    )}

                    {adopt.error && (
                        <div className="pos-react-banner pos-react-banner--error" role="alert">
                            {adopt.error}
                        </div>
                    )}

                    {scan.state === 'done' && scan.printers.length === 0 && (
                        <div className="pos-react-empty" aria-live="polite">
                            <strong>No new printers found.</strong>
                            <p>
                                {scan.factorySubnets.length > 0
                                    ? 'Check the printer is switched on and plugged into the same network as this tablet. Printers still on their factory address were looked for too. You can also add one by its IP address.'
                                    : 'Check the printer is switched on and on the same network as this tablet. You can also add it by its IP address.'}
                            </p>
                            <button type="button" className="pos-react-btn" onClick={() => closeScan()}>OK</button>
                        </div>
                    )}

                    {scan.state === 'done' && scan.printers.length > 0 && (
                        <ul className="pos-react-device-printers__list" aria-label="Printers found on this network">
                            {scan.printers.map((found) => (
                                <FoundPrinterRow
                                    key={found.address}
                                    found={found}
                                    busy={busy}
                                    onAdd={addFoundPrinter}
                                    adopt={adopt}
                                    onAdopt={adoptFoundPrinter}
                                />
                            ))}
                        </ul>
                    )}

                    {showAdd && (
                        <div className="pos-react-printer-add">
                            <input
                                type="text"
                                className="pos-react-input"
                                placeholder="Printer name (e.g. Front counter)"
                                value={addName}
                                onChange={(e) => setAddName(e.target.value)}
                                aria-label="Printer name"
                            />
                            <input
                                type="text"
                                className="pos-react-input"
                                placeholder="IP address (e.g. 192.168.0.50)"
                                value={addAddress}
                                onChange={(e) => setAddAddress(e.target.value)}
                                aria-label="Printer IP address"
                                inputMode="decimal"
                            />
                            <button type="button" className="pos-react-btn pos-react-btn--primary" onClick={submitAdd} disabled={busy || !addName.trim()}>
                                {busy ? 'Adding…' : 'Add & use'}
                            </button>
                        </div>
                    )}

                    {loading && printers.length === 0 ? (
                        <div className="pos-react-empty">Probing printers…</div>
                    ) : printers.length === 0 ? (
                        <div className="pos-react-empty">
                            <strong>No printers yet.</strong>
                            <p>
                                {canScan
                                    ? 'Press Find printers to look for one on this network, or add it by its IP address. Once added, any till can use it.'
                                    : 'Add one by its IP address above. Once added, any till can use it.'}
                            </p>
                        </div>
                    ) : (
                        <ul className="pos-react-device-printers__list">
                            {printers.map((p) => {
                                const isSelected = (selectedPrinterId != null && p.id === selectedPrinterId) || p.selected;
                                return (
                                    <li key={p.id} className={`pos-react-printer-row pos-react-printer-row--${p.active ? 'active' : 'inactive'} ${isSelected ? 'is-selected' : ''} ${(p.recent_failures || 0) > 0 ? 'has-errors' : ''}`}>
                                        <div className="pos-react-printer-row__id">
                                            <strong>{p.name}</strong>
                                            {(p.address) && <span className="pos-react-printer-row__addr">{p.address}</span>}
                                            <span className="pos-react-printer-row__role">{p.purpose}</span>
                                        </div>
                                        <div className="pos-react-printer-row__status">
                                            {canCheck && reachability[p.address] === true && (
                                                <span className="pos-react-printer-row__pill pos-react-printer-row__pill--on">Online</span>
                                            )}
                                            {canCheck && reachability[p.address] === false && (
                                                <span className="pos-react-printer-row__pill pos-react-printer-row__pill--off">Offline</span>
                                            )}
                                            {isSelected && <span className="pos-react-printer-row__pill pos-react-printer-row__pill--selected">✓ In use here</span>}
                                            {(p.recent_failures || 0) > 0 && (
                                                <span className="pos-react-printer-row__failures">
                                                    {p.recent_failures} fail{p.recent_failures === 1 ? '' : 's'} · 2h
                                                </span>
                                            )}
                                            {p.last_seen_at && (
                                                <span className="pos-react-printer-row__age" title={p.last_seen_at}>
                                                    Seen {relativeTime(p.last_seen_at)}
                                                </span>
                                            )}
                                        </div>
                                        <div className="pos-react-printer-row__actions">
                                            {!isSelected && (
                                                <button type="button" className="pos-react-btn" disabled={busy} onClick={() => selectPrinter(p.id)}>
                                                    Use here
                                                </button>
                                            )}
                                            <button type="button" className="pos-react-btn" onClick={() => testPrinter(p.id)}>
                                                Test
                                            </button>
                                            <button type="button" className="pos-react-btn" disabled={busy} onClick={() => confirmRemove(p)}>
                                                Remove
                                            </button>
                                        </div>
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </section>
            </div>
        </div>
    );
}
