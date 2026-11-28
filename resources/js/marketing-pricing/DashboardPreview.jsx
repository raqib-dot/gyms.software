import React from 'react';
import Icon from './PricingIcon';

// Illustrative product preview. It is decorative, not an interactive dashboard.
export default function DashboardPreview() {
    return <div className="mp-dashboard" aria-hidden="true">
        <aside className="mp-dash-sidebar">
            <div className="mp-dash-brand">↯<small>gyms.software</small></div>
            {[['grid', 'Dashboard'], ['users', 'Members'], ['check', 'Check-ins'], ['calendar', 'Classes'], ['card', 'Payments'], ['chart', 'Reports'], ['users', 'Marketing'], ['building', 'Settings']].map(([icon, label], index) => <div className={index === 0 ? 'active' : ''} key={label}><Icon name={icon} /><span>{label}</span></div>)}
            <span className="mp-dash-version">GYMS SOFTWARE</span>
        </aside>
        <div className="mp-dash-main">
            <div className="mp-dash-top"><Icon name="search" /><span className="mp-dash-search" /><span className="mp-dash-account"><b>IP</b><span>Iron Paradise Fitness<small>Manchester</small></span><span>›</span></span></div>
            <div className="mp-dash-content">
                <div className="mp-dash-welcome"><strong>Welcome John</strong><span>Overview</span></div>
                <div className="mp-dash-stats">{[['Members', '2,420'], ['Check-ins', '1,204'], ['Active plans', '92%'], ['Revenue', '£12,430']].map(([label, value]) => <div key={label}><span>{label}</span><strong>{value}</strong></div>)}</div>
                <div className="mp-dash-bottom">
                    <div className="mp-dash-chart"><strong>Member growth</strong><div className="mp-chart-inner"><div className="mp-chart-axis"><span>500</span><span>350</span><span>150</span><span>0</span></div><svg viewBox="0 0 260 115" preserveAspectRatio="none"><defs><linearGradient id="mp-chart-fill" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stopColor="#006bff" stopOpacity=".2" /><stop offset="1" stopColor="#006bff" stopOpacity="0" /></linearGradient></defs><path d="M0 104H260M0 72H260M0 40H260M0 8H260" stroke="#eef2f8" strokeWidth=".7" /><path d="M0 94 30 94C42 88 42 82 58 82S84 75 96 62L120 62C134 62 136 44 151 47S168 54 184 43L200 29 228 26 260 18V115H0Z" fill="url(#mp-chart-fill)" /><path d="M0 94 30 94C42 88 42 82 58 82S84 75 96 62L120 62C134 62 136 44 151 47S168 54 184 43L200 29 228 26 260 18" fill="none" stroke="#1675ff" strokeWidth="1.8" /></svg></div><div className="mp-chart-months">{['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug'].map(month => <span key={month}>{month}</span>)}</div></div>
                    <div className="mp-dash-activity"><strong>Recent activity</strong>{[['users', 'New member signup', '2 minutes ago'], ['card', 'Payment received', '10 minutes ago'], ['calendar', 'Class booking', '1 hour ago'], ['check', 'Check-in', '2 hours ago']].map(([icon, label, time]) => <div key={label}><Icon name={icon} /><span>{label}<small>{time}</small></span></div>)}</div>
                </div>
            </div>
        </div>
    </div>;
}
