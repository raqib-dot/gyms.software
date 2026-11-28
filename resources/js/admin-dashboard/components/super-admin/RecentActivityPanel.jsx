import React from 'react';
import {
    AlertTriangle,
    Building2,
    Clock3,
    CreditCard,
    LifeBuoy,
    Megaphone,
    Users,
    Zap,
} from 'lucide-react';
import { EmptyState, LowDataInsight, Panel, Skeleton } from './Panel';
import { timeAgo, titleize } from './formatters';

const icons = {
    gym_created: Building2,
    plan_upgraded: Zap,
    payment_received: CreditCard,
    payment_failed: CreditCard,
    support_ticket_opened: LifeBuoy,
    gym_suspended: AlertTriangle,
    member_milestone: Users,
    announcement_sent: Megaphone,
    infrastructure_warning: AlertTriangle,
};

export default function RecentActivityPanel({ activities = [], loading }) {
    return (
        <Panel title="Recent Activity" id="activity" action={<a className="ad-text-link" href="/super-admin/activity">View all</a>}>
            {loading && activities.length === 0 ? (
                <Skeleton rows={5} />
            ) : activities.length === 0 ? (
                <EmptyState
                    icon={Clock3}
                    title="No recent platform activity"
                    body="Gym registrations, payments, tickets, and announcements will appear here."
                />
            ) : (
                <>
                    <div className="ad-activity-list">
                        {activities.map((item) => {
                            const Icon = icons[item.type] ?? Building2;
                            const content = (
                                <>
                                    <span className={`ad-activity-icon tone-${item.type}`}>
                                        <Icon size={15} aria-hidden="true" />
                                    </span>
                                    <div>
                                        <span className="ad-activity-badge">{titleize(item.type)}</span>
                                        <strong>{item.title}</strong>
                                        <p>{item.description}</p>
                                    </div>
                                    <time dateTime={item.createdAt}>{timeAgo(item.createdAt)}</time>
                                </>
                            );

                            return item.route ? (
                                <a className="ad-activity-row" href={item.route} key={item.id}>
                                    {content}
                                </a>
                            ) : (
                                <div className="ad-activity-row" key={item.id}>
                                    {content}
                                </div>
                            );
                        })}
                    </div>
                    {activities.length < 3 && (
                        <LowDataInsight className="ad-activity-note">
                            More activity will appear here as gyms, payments, tickets, and announcements are created.
                        </LowDataInsight>
                    )}
                </>
            )}
        </Panel>
    );
}
