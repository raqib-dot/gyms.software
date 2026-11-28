import React from 'react';
import { Activity, AlertTriangle, BarChart3, Building2, CircleDollarSign, Server, Users } from 'lucide-react';

const tiles = {
    gyms: { icon: Building2, tone: 'blue' },
    revenue: { icon: CircleDollarSign, tone: 'green' },
    users: { icon: Users, tone: 'purple' },
    servers: { icon: Server, tone: 'teal' },
    errors: { icon: AlertTriangle, tone: 'rose' },
    activity: { icon: Activity, tone: 'amber' },
};

const toneStyles = {
    blue: { background: 'var(--asr-blue-soft)', color: 'var(--asr-chart-gyms)' },
    green: { background: 'var(--asr-green-soft)', color: 'var(--asr-chart-users)' },
    purple: { background: 'var(--asr-purple-soft)', color: 'var(--asr-purple)' },
    teal: { background: 'var(--asr-teal-soft)', color: 'var(--asr-teal)' },
    rose: { background: 'var(--asr-rose-soft)', color: 'var(--asr-chart-revenue)' },
    amber: { background: 'var(--asr-amber-soft)', color: 'var(--asr-chart-memberships)' },
};

export default function QuickAccess({ items }) {
    return (
        <section className="asr-card" aria-label="Quick access">
            <div className="asr-card-head">
                <div>
                    <h2 className="asr-card-title">Quick Access</h2>
                    <p className="asr-card-sub">Go straight to a detailed report</p>
                </div>
            </div>
            <div className="asr-quick-grid">
                {items.map((item) => {
                    const { icon: Icon, tone } = tiles[item.key] ?? { icon: BarChart3, tone: 'blue' };
                    return (
                        <a key={item.key} className="asr-quick-tile" href={item.href}>
                            <span className="asr-quick-icon" style={toneStyles[tone]}>
                                <Icon size={19} aria-hidden="true" />
                            </span>
                            <p>
                                <span className="asr-quick-label">{item.label}</span>
                                <br />
                                <span className="asr-quick-desc">{item.description}</span>
                            </p>
                        </a>
                    );
                })}
            </div>
        </section>
    );
}
