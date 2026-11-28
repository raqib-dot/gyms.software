import React from 'react';
import { CalendarDays, ChevronRight, TrendingUp, Users } from 'lucide-react';

const ICONS = {
    growth: { icon: TrendingUp, tone: 'blue' },
    calendar: { icon: CalendarDays, tone: 'purple' },
    members: { icon: Users, tone: 'teal' },
};

export default function InsightCards({ insights }) {
    if (insights.length === 0) {
        return null;
    }

    return (
        <div className="aur-insight-grid">
            {insights.map((insight) => {
                const { icon: Icon, tone } = ICONS[insight.icon] ?? ICONS.growth;
                const Wrapper = insight.href ? 'a' : 'div';

                return (
                    <Wrapper
                        key={insight.key}
                        className="aur-card aur-insight"
                        {...(insight.href ? { href: insight.href } : {})}
                    >
                        <span className={`aur-insight-icon tone-${tone}`}>
                            <Icon size={19} aria-hidden="true" />
                        </span>

                        <span className="aur-insight-body">
                            <strong>{insight.title}</strong>
                            <em className={`tone-${insight.tone}`}>{insight.detail}</em>
                        </span>

                        {insight.href && <ChevronRight size={16} aria-hidden="true" className="aur-insight-chevron" />}
                    </Wrapper>
                );
            })}
        </div>
    );
}
