import { t } from '../marketing-i18n/translate';
import React, { useId } from 'react';
import { BarChart3, Calendar, CreditCard, Dumbbell, HeartPulse, LayoutDashboard, Send, Settings, Users } from 'lucide-react';

const railIcons = [LayoutDashboard, Users, HeartPulse, Calendar, Dumbbell, CreditCard, Send, Settings];

const metrics = [
    { label: 'Total members', value: '1,842', delta: '+9%' },
    { label: 'New bookings', value: '436', delta: '+6%' },
    { label: 'Active classes', value: '38', delta: '+5%' },
];

const topSolutions = [
    ['Gym', '42%'],
    ['PT Studio', '18%'],
    ['Fitness Studio', '12%'],
    ['Other', '28%'],
];

function RevenueChart() {
    const gradientId = useId();
    const line = 'M0 72 L30 64 L60 52 L92 60 L124 44 L160 50 L196 32 L232 38 L268 22 L300 18 L320 10';

    return <svg viewBox="0 0 320 90" className="sp-dash-chart" role="img" aria-label={t("Revenue trending upwards")}>
        <defs>
            <linearGradient id={gradientId} x1="0" x2="0" y1="0" y2="1">
                <stop offset="0%" stopColor="#006bff" stopOpacity=".28" />
                <stop offset="100%" stopColor="#006bff" stopOpacity="0" />
            </linearGradient>
        </defs>
        <path d={`${line} L320 90 L0 90 Z`} fill={`url(#${gradientId})`} />
        <path d={line} fill="none" stroke="#006bff" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round" />
    </svg>;
}

// Lightweight dashboard illustration shared by the hero and the demo section.
// `compact` drops the side column so it fits the narrower demo card.
export default function DashboardMockup({ compact = false }) {
    return <div className={`sp-dash${compact ? ' sp-dash-compact' : ''}`} aria-hidden="true">
        <aside className="sp-dash-rail">
            <span className="sp-dash-logo"><Dumbbell size={14} strokeWidth={2.4} /></span>
            {railIcons.map((RailIcon, index) => <span key={index} className={index === 0 ? 'is-active' : ''}><RailIcon size={13} /></span>)}
        </aside>
        <div className="sp-dash-main">
            <header className="sp-dash-head">
                <strong>{t("Dashboard")}</strong>
                <span>{t("Good morning")}</span>
            </header>
            <div className="sp-dash-metrics">
                {metrics.map(metric => <div key={metric.label} className="sp-dash-metric">
                    <span className="sp-dash-metric-label">{t(metric.label)}</span>
                    <span className="sp-dash-metric-value">{t(metric.value)}</span>
                    <span className="sp-dash-metric-delta">{t(metric.delta)}</span>
                    <span className="sp-dash-metric-bar"><i /></span>
                </div>)}
            </div>
            <div className="sp-dash-body">
                <div className="sp-dash-revenue">
                    <div className="sp-dash-revenue-head">
                        <span className="sp-dash-metric-label">{t("Revenue")}</span>
                        <span className="sp-dash-metric-delta">+12%</span>
                    </div>
                    <strong className="sp-dash-revenue-value">£68,420</strong>
                    <RevenueChart />
                </div>
                {t(compact ? null : <div className="sp-dash-side">
                    <span className="sp-dash-metric-label">{t("Top solutions")}</span>
                    <ul>
                        {topSolutions.map(([name, share]) => <li key={name}><span>{t(name)}</span><strong>{t(share)}</strong></li>)}
                    </ul>
                    <span className="sp-dash-growing"><i />{t("Growing ")}<small>{t("12% this month")}</small></span>
                </div>)}
            </div>
        </div>
    </div>;
}

export function CommunityFloat() {
    return <div className="sp-hero-float" aria-hidden="true">
        <span className="sp-hero-float-icon"><BarChart3 size={18} /></span>
        <p><strong>{t("More members.")}</strong>{t("Happier communities.")}<br />{t("A stronger business.")}</p>
    </div>;
}
