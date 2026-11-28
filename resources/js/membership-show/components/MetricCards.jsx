import React from 'react';
import { BadgeCheck, Calendar, Clock, CreditCard, RefreshCw, Wallet } from 'lucide-react';
import { Badge } from './bits';

const STATUS_ICON_TONES = { green: 'green', amber: 'amber', red: 'red', gray: 'gray', blue: 'blue' };

function Metric({ icon: Icon, tone, label, value, sub, valueTone }) {
    return (
        <div className="msd-metric">
            <div className="msd-metric-top">
                <span className="msd-metric-icon" data-tone={tone} aria-hidden="true">
                    <Icon size={16} />
                </span>
                <p className="msd-metric-label">{label}</p>
            </div>
            <p className="msd-metric-value" data-tone={valueTone}>{value}</p>
            <p className="msd-metric-sub">{sub}</p>
        </div>
    );
}

export default function MetricCards({ membership }) {
    const daysLeft = membership.daysLeft;
    const overdue = Number.isInteger(daysLeft) && daysLeft < 0;

    return (
        <div className="msd-metrics">
            <div className="msd-metric">
                <div className="msd-metric-top">
                    <span className="msd-metric-icon" data-tone={STATUS_ICON_TONES[membership.statusTone] ?? 'blue'} aria-hidden="true">
                        <BadgeCheck size={16} />
                    </span>
                    <p className="msd-metric-label">Status</p>
                </div>
                <p className="msd-metric-value">
                    <Badge tone={membership.statusTone}>{membership.statusLabel}</Badge>
                </p>
                <p className="msd-metric-sub">{membership.statusNote}</p>
            </div>

            <Metric
                icon={Calendar}
                tone="blue"
                label="Start Date"
                value={membership.startDateLabel ?? '—'}
                sub="Member since"
            />

            <Metric
                icon={RefreshCw}
                tone="purple"
                label={membership.renewalHeading}
                value={membership.renewalDateLabel ?? '—'}
                sub={membership.autoRenew ? 'Next renewal' : 'Final day'}
            />

            <Metric
                icon={Clock}
                tone={overdue ? 'red' : 'blue'}
                label="Days Left"
                value={
                    daysLeft === null || daysLeft === undefined
                        ? '—'
                        : overdue
                            ? `Overdue (${Math.abs(daysLeft)}d)`
                            : String(daysLeft)
                }
                valueTone={overdue ? 'red' : undefined}
                sub={overdue ? 'Payment overdue' : 'Until renewal'}
            />

            <Metric
                icon={Wallet}
                tone="amber"
                label={`${membership.cycleLabel} Price`}
                value={membership.priceLabel}
                sub={membership.billedLabel}
            />

            <Metric
                icon={CreditCard}
                tone="green"
                label="Payment Method"
                value={membership.paymentMethodLabel}
                sub={membership.autoRenew ? 'Auto-renew enabled' : 'Auto-renew off'}
            />
        </div>
    );
}
