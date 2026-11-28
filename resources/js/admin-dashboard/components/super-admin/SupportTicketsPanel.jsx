import React from 'react';
import { AlertCircle, ArrowRight, CheckCircle2, Clock3, LifeBuoy } from 'lucide-react';
import { EmptyState, Panel, Skeleton } from './Panel';
import { formatNumber } from './formatters';

const counters = [
    ['open', 'Open', 'red', AlertCircle],
    ['inProgress', 'In Progress', 'orange', Clock3],
    ['resolvedToday', 'Resolved Today', 'green', CheckCircle2],
];

export default function SupportTicketsPanel({ data, loading }) {
    const hasTickets = counters.some(([key]) => Number(data?.[key]?.count ?? 0) > 0);

    return (
        <Panel title="Support Tickets" action={<a className="ad-text-link" href="/super-admin/support/tickets">View all</a>}>
            {loading && !data ? (
                <Skeleton rows={3} />
            ) : (
                <>
                    <div className="ad-ticket-grid">
                        {counters.map(([key, label, tone, Icon]) => (
                            <a className={`ad-ticket tone-${tone}`} href={data?.[key]?.route} key={key}>
                                <span>
                                    <i><Icon size={13} aria-hidden="true" /></i>
                                    {label}
                                </span>
                                <strong>{formatNumber(data?.[key]?.count)}</strong>
                            </a>
                        ))}
                    </div>
                    {!hasTickets && (
                        <EmptyState
                            icon={LifeBuoy}
                            title="No matching support tickets"
                            body="Open, in-progress, and resolved tickets will appear here once customers contact support."
                            action={<a className="ad-empty-action" href="/super-admin/support/tickets">View all support tickets <ArrowRight size={15} aria-hidden="true" /></a>}
                        />
                    )}
                </>
            )}
        </Panel>
    );
}
