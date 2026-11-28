import React from 'react';
import { Activity, CreditCard, LogIn, Pencil } from 'lucide-react';

const GLYPHS = {
    check_in: { icon: LogIn, tone: 'is-blue' },
    login: { icon: LogIn, tone: 'is-blue' },
    payment: { icon: CreditCard, tone: 'is-green' },
    renewed: { icon: CreditCard, tone: 'is-green' },
    updated: { icon: Pencil, tone: 'is-red' },
};

export default function RailActivity({ activity, viewAllUrl }) {
    return (
        <section className="mc-card">
            <h2 className="me-rail-title">Recent Activity</h2>
            {activity.length === 0 && <p className="mc-hint">No activity recorded yet.</p>}
            <div className="me-act-list">
                {activity.map((item) => {
                    const glyph = GLYPHS[item.type] ?? { icon: Activity, tone: 'is-gray' };
                    const Icon = glyph.icon;

                    return (
                        <div key={item.id} className="me-act-item">
                            <span className={`me-act-glyph ${glyph.tone}`} aria-hidden="true">
                                <Icon size={13} />
                            </span>
                            <div>
                                <p className="me-act-title">{item.title}</p>
                                <p className="me-act-time">{item.time}</p>
                            </div>
                        </div>
                    );
                })}
            </div>
            <a className="mc-btn mc-btn-ghost me-act-viewall" href={viewAllUrl}>View All Activity</a>
        </section>
    );
}
