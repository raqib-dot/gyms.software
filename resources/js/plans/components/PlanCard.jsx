import React, { useEffect, useRef, useState } from 'react';
import {
    ArrowDown,
    ArrowUp,
    Check,
    ChevronDown,
    Copy,
    Globe,
    Pencil,
    Power,
    Shield,
    Star,
    Users,
    Zap,
} from 'lucide-react';

import { Donut, Sparkline } from './Charts';

const PERKS_SHOWN = 5;

const planIcon = (plan) => {
    if (plan.is_featured) {
        return Star;
    }

    return plan.form.has_24_7_access ? Zap : Shield;
};

function PerkList({ perks }) {
    const [expanded, setExpanded] = useState(false);

    if (perks.length === 0) {
        return (
            <div className="pln-perks">
                <h3>Included</h3>
                <p className="pln-perks-empty">Nothing switched on yet — edit the plan to add class access, 24/7 entry or a shop discount.</p>
            </div>
        );
    }

    const shown = expanded ? perks : perks.slice(0, PERKS_SHOWN);
    const hidden = perks.length - shown.length;

    return (
        <div className="pln-perks">
            <h3>Included</h3>
            <ul>
                {shown.map((perk) => (
                    <li key={perk}>
                        <Check size={13} aria-hidden="true" />
                        {perk}
                    </li>
                ))}
            </ul>
            {(hidden > 0 || expanded) && (
                <button type="button" className="pln-link-button" onClick={() => setExpanded(!expanded)}>
                    {expanded ? 'Show fewer' : `Show ${hidden} more`}
                </button>
            )}
        </div>
    );
}

function Performance({ plan }) {
    const { trend, retention, share } = plan.performance;
    const change = trend.change;

    return (
        <div className="pln-performance">
            <div className="pln-perf-cell">
                <span className="pln-perf-label">Members, 6 months</span>
                <div className="pln-perf-body">
                    <span className="pln-perf-value">
                        {change > 0 ? `+${change}` : change}
                    </span>
                    <Sparkline points={trend.points} color="var(--pln-blue)" />
                </div>
            </div>

            <div className="pln-perf-cell">
                <span className="pln-perf-label">Still here after 90 days</span>
                <div className="pln-perf-body">
                    <span className="pln-perf-value">{retention ? `${retention.value}%` : '—'}</span>
                    <span className="pln-perf-note">
                        {retention ? `of ${retention.sample} who joined` : 'No one is 90 days in yet'}
                    </span>
                </div>
            </div>

            <div className="pln-perf-cell">
                <span className="pln-perf-label">Share of income</span>
                <div className="pln-perf-body">
                    <span className="pln-perf-value">{share.value}%</span>
                    <Donut value={share.value} color="var(--pln-blue)" />
                </div>
            </div>
        </div>
    );
}

/**
 * Floats over the foot of the card rather than sitting in the flow, so
 * opening it never changes the card's height or shifts its neighbours.
 */
function Drawer({ plan, canManage, busy, onMove }) {
    const { members, capacity } = plan;

    return (
        <div className="pln-drawer" role="region" aria-label={`Details for ${plan.name}`}>
            <dl className="pln-drawer-counts">
                <div><dt>Active</dt><dd>{members.active}</dd></div>
                <div><dt>Paused</dt><dd>{members.paused}</dd></div>
                <div><dt>Awaiting start</dt><dd>{members.pending}</dd></div>
                <div><dt>Left this plan</dt><dd>{members.cancelled}</dd></div>
            </dl>

            {capacity && (
                <div className="pln-capacity">
                    <div className="pln-capacity-head">
                        <span>Places taken</span>
                        <span>{capacity.used} of {capacity.max}</span>
                    </div>
                    <div className="pln-capacity-bar">
                        <span style={{ width: `${capacity.percent}%` }} />
                    </div>
                </div>
            )}

            <div className="pln-drawer-foot">
                <span className="pln-chip" data-tone={plan.is_visible ? 'on' : 'off'}>
                    <Globe size={12} aria-hidden="true" />
                    {plan.is_visible ? 'Shown on your website' : 'Hidden from your website'}
                </span>

                {canManage && (
                    <div className="pln-order" role="group" aria-label={`Move ${plan.name}`}>
                        <button
                            type="button"
                            disabled={!plan.can_move_up || busy}
                            onClick={() => onMove(plan, 'up')}
                            title="Move up"
                        >
                            <ArrowUp size={13} aria-hidden="true" />
                            <span className="pln-sr-only">Move {plan.name} up</span>
                        </button>
                        <button
                            type="button"
                            disabled={!plan.can_move_down || busy}
                            onClick={() => onMove(plan, 'down')}
                            title="Move down"
                        >
                            <ArrowDown size={13} aria-hidden="true" />
                            <span className="pln-sr-only">Move {plan.name} down</span>
                        </button>
                    </div>
                )}
            </div>
        </div>
    );
}

export default function PlanCard({ plan, canManage, busy, onEdit, onDuplicate, onToggle, onMove }) {
    const [open, setOpen] = useState(false);
    const cardRef = useRef(null);

    // The drawer floats over the card, so Escape and a click anywhere outside
    // the card put it away — the chevron alone would be hidden underneath it.
    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const onKey = (event) => {
            if (event.key === 'Escape') {
                setOpen(false);
            }
        };
        const onClick = (event) => {
            if (cardRef.current && !cardRef.current.contains(event.target)) {
                setOpen(false);
            }
        };

        document.addEventListener('keydown', onKey);
        document.addEventListener('mousedown', onClick);

        return () => {
            document.removeEventListener('keydown', onKey);
            document.removeEventListener('mousedown', onClick);
        };
    }, [open]);

    const Icon = planIcon(plan);
    const symbol = plan.price.formatted.replace(/[\d.,\s]/g, '');
    const amount = plan.price.formatted.replace(/^[^\d]+/, '');

    return (
        <article ref={cardRef} className="pln-card" data-featured={plan.is_featured} data-status={plan.status.key}>
            {plan.is_featured && <span className="pln-ribbon">Featured</span>}

            <span className="pln-status" data-status={plan.status.key}>{plan.status.label}</span>

            {/* One row, so a plan that is both gendered and unsellable shows the
                two pills side by side instead of on top of each other. */}
            <div className="pln-card-flags">
                {plan.sale?.blocked && (
                    <span className="pln-sale-blocked" title={plan.sale.reason} data-testid="plan-sale-blocked">
                        {plan.sale.label}
                    </span>
                )}
                {plan.audience && plan.audience.key !== 'anyone' && (
                    <span className="pln-audience" data-audience={plan.audience.key} data-testid="plan-audience">
                        {plan.audience.label}
                    </span>
                )}
            </div>

            <header className="pln-card-head">
                <span className="pln-card-icon" aria-hidden="true"><Icon size={18} /></span>
                <div className="pln-card-title">
                    <h2>{plan.name}</h2>
                    {plan.description && <p>{plan.description}</p>}
                </div>
                <div className="pln-price">
                    <span className="pln-price-symbol">{symbol}</span>
                    <span className="pln-price-amount">{amount}</span>
                    <span className="pln-price-cadence">/ {plan.price.cadence}</span>
                </div>
            </header>

            <div className="pln-stat-row">
                {plan.stats.map((stat) => (
                    <div className="pln-stat" key={stat.key}>
                        <span className="pln-stat-value">{stat.value}</span>
                        <span className="pln-stat-label">{stat.label}</span>
                    </div>
                ))}
            </div>

            <div className="pln-card-detail">
                <dl className="pln-terms">
                    {plan.terms.map((term) => (
                        <div key={term.label}>
                            <dt>{term.label}</dt>
                            <dd>{term.value}</dd>
                        </div>
                    ))}
                </dl>

                <PerkList perks={plan.perks} />
            </div>

            <Performance plan={plan} />

            <footer className="pln-card-actions">
                {canManage && (
                    <button type="button" className="pln-button" onClick={() => onEdit(plan)}>
                        <Pencil size={13} aria-hidden="true" />
                        Edit
                    </button>
                )}
                {canManage && (
                    <button type="button" className="pln-button" disabled={busy} onClick={() => onDuplicate(plan)}>
                        <Copy size={13} aria-hidden="true" />
                        Copy
                    </button>
                )}
                <a className="pln-button" href={plan.urls.members}>
                    <Users size={13} aria-hidden="true" />
                    Members
                </a>
                {canManage && (
                    <button
                        type="button"
                        className="pln-button pln-button-quiet"
                        disabled={busy}
                        onClick={() => onToggle(plan)}
                    >
                        <Power size={13} aria-hidden="true" />
                        {plan.status.key === 'active' ? 'Deactivate' : 'Activate'}
                    </button>
                )}
            </footer>

            {open && <Drawer plan={plan} canManage={canManage} busy={busy} onMove={onMove} />}

            <button
                type="button"
                className="pln-card-expand"
                aria-expanded={open}
                onClick={() => setOpen(!open)}
            >
                <ChevronDown size={16} aria-hidden="true" data-open={open} />
                <span className="pln-sr-only">{open ? 'Hide' : 'Show'} details for {plan.name}</span>
            </button>
        </article>
    );
}
