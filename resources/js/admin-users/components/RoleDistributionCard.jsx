import React from 'react';

const roleColors = {
    owner: '#f59e0b',
    admin: '#22c55e',
    staff: '#1677ff',
    member: '#8b5cf6',
};

export default function RoleDistributionCard({ total, items }) {
    let cursor = 0;
    const stops = (items || []).map((item) => {
        const start = cursor;
        const end = cursor + Number(item.percentage || item.percent || 0);
        cursor = end;
        const color = roleColors[item.tone] || roleColors.staff;

        return `${color} ${start}% ${end}%`;
    });

    return (
        <section className="aus-panel aus-role-panel">
            <header>
                <h2>Role Distribution</h2>
                <button type="button" className="aus-mini-select" disabled>
                    <span>All Time</span>
                </button>
            </header>
            {(items || []).length === 0 ? (
                <div className="aus-card-empty">No role distribution available.</div>
            ) : (
                <div className="aus-role-content">
                    <div className="aus-donut-wrap">
                        <div
                            className="aus-donut"
                            style={{ '--aus-donut': stops.length > 0 ? stops.join(', ') : '#1677ff 0% 100%' }}
                            aria-hidden="true"
                        />
                        <div className="aus-donut-center">
                            <strong>{Number(total || 0).toLocaleString()}</strong>
                            <span>Total</span>
                        </div>
                    </div>
                    <ul className="aus-role-list">
                        {(items || []).map((item) => (
                            <li key={item.role || item.label}>
                                <span style={{ '--role-dot': roleColors[item.tone] || roleColors.staff }} />
                                <em>{item.label}</em>
                                <strong>{Number(item.count || 0).toLocaleString()} ({item.percentLabel || `${Number(item.percentage || 0).toFixed(1)}%`})</strong>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </section>
    );
}
