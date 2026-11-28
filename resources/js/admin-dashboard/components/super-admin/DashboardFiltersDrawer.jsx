import React, { useEffect, useMemo, useRef, useState } from 'react';
import { X } from 'lucide-react';

const emptyOption = (label) => <option value="">{label}</option>;

export default function DashboardFiltersDrawer({
    isOpen,
    filters,
    filterOptions = {},
    nodes = [],
    onApply,
    onReset,
    onClose,
}) {
    const [draft, setDraft] = useState(filters);
    const drawerRef = useRef(null);
    const firstFieldRef = useRef(null);

    useEffect(() => {
        if (isOpen) {
            setDraft(filters);
            window.setTimeout(() => firstFieldRef.current?.focus(), 0);
        }
    }, [filters, isOpen]);

    useEffect(() => {
        if (!isOpen) {
            return undefined;
        }

        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                onClose();
                return;
            }

            if (event.key !== 'Tab') {
                return;
            }

            const focusable = drawerRef.current?.querySelectorAll('button, input, select, a[href], textarea') ?? [];
            if (focusable.length === 0) {
                return;
            }

            const first = focusable[0];
            const last = focusable[focusable.length - 1];

            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        };

        document.addEventListener('keydown', onKeyDown);

        return () => document.removeEventListener('keydown', onKeyDown);
    }, [isOpen, onClose]);

    const nodeOptions = useMemo(() => (
        nodes.length > 0 ? nodes : [{ id: null, name: 'Global (All Gyms)' }]
    ), [nodes]);

    if (!isOpen) {
        return null;
    }

    const update = (key, value) => setDraft((current) => ({
        ...current,
        [key]: value === '' ? null : value,
    }));

    return (
        <div className="ad-drawer-backdrop" role="presentation">
            <aside className="ad-filter-drawer" role="dialog" aria-modal="true" aria-label="Dashboard filters" ref={drawerRef}>
                <header>
                    <div>
                        <h2>Filters</h2>
                        <p>Refine the platform-wide dashboard data.</p>
                    </div>
                    <button type="button" className="ad-icon-button" onClick={onClose} aria-label="Close filters">
                        <X size={18} aria-hidden="true" />
                    </button>
                </header>

                <div className="ad-filter-grid">
                    <label>
                        <span>From date</span>
                        <input ref={firstFieldRef} type="date" value={draft.from ?? ''} onChange={(event) => update('from', event.target.value)} />
                    </label>
                    <label>
                        <span>To date</span>
                        <input type="date" value={draft.to ?? ''} onChange={(event) => update('to', event.target.value)} />
                    </label>
                    <label>
                        <span>Admin node</span>
                        <select value={draft.node_id ?? ''} onChange={(event) => update('node_id', event.target.value)}>
                            {nodeOptions.map((node) => (
                                <option value={node.id ?? ''} key={node.id ?? 'global'}>{node.name}</option>
                            ))}
                        </select>
                    </label>
                    <label>
                        <span>Gym</span>
                        <select value={draft.gym_id ?? ''} onChange={(event) => update('gym_id', event.target.value)}>
                            {emptyOption('All gyms')}
                            {(filterOptions.gyms ?? []).map((gym) => (
                                <option value={gym.value} key={gym.value}>{gym.label}</option>
                            ))}
                        </select>
                    </label>
                    <label>
                        <span>Country</span>
                        <select value={draft.country ?? ''} onChange={(event) => update('country', event.target.value)}>
                            {emptyOption('All countries')}
                            {(filterOptions.countries ?? []).map((country) => (
                                <option value={country} key={country}>{country}</option>
                            ))}
                        </select>
                    </label>
                    <label>
                        <span>Plan/package</span>
                        <select value={draft.plan ?? ''} onChange={(event) => update('plan', event.target.value)}>
                            {emptyOption('All plans')}
                            {(filterOptions.plans ?? []).map((plan) => (
                                <option value={plan.value} key={plan.value}>{plan.label}</option>
                            ))}
                        </select>
                    </label>
                    <label>
                        <span>Gym status</span>
                        <select value={draft.status ?? ''} onChange={(event) => update('status', event.target.value)}>
                            {emptyOption('Any status')}
                            {(filterOptions.gymStatuses ?? []).map((status) => (
                                <option value={status.value} key={status.value}>{status.label}</option>
                            ))}
                        </select>
                    </label>
                    <label>
                        <span>Payment status</span>
                        <select value={draft.payment_status ?? ''} onChange={(event) => update('payment_status', event.target.value)}>
                            {emptyOption('Any payment status')}
                            {(filterOptions.paymentStatuses ?? []).map((status) => (
                                <option value={status.value} key={status.value}>{status.label}</option>
                            ))}
                        </select>
                    </label>
                    <label>
                        <span>Support ticket status</span>
                        <select value={draft.support_status ?? ''} onChange={(event) => update('support_status', event.target.value)}>
                            {emptyOption('Any support status')}
                            {(filterOptions.supportStatuses ?? []).map((status) => (
                                <option value={status.value} key={status.value}>{status.label}</option>
                            ))}
                        </select>
                    </label>
                </div>

                <footer>
                    <button type="button" className="ad-shell-button" onClick={onReset}>Reset filters</button>
                    <button
                        type="button"
                        className="ad-primary-button"
                        onClick={() => {
                            onApply(draft);
                            onClose();
                        }}
                    >
                        Apply filters
                    </button>
                </footer>
            </aside>
        </div>
    );
}
