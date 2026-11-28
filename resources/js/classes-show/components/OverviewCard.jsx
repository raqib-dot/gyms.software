import React from 'react';
import {
    CalendarCheck,
    Circle,
    Clock,
    FileText,
    MapPin,
    Tag,
    ToggleRight,
    Users,
    UsersRound,
} from 'lucide-react';
import { Badge, IconTile } from './bits';

function OverviewItem({ icon, tone, label, children, soft = false }) {
    return (
        <div className="csd-overview-item">
            <IconTile icon={icon} tone={tone} />
            <div style={{ minWidth: 0 }}>
                <dt>{label}</dt>
                <dd data-soft={soft ? 'true' : undefined}>{children}</dd>
            </div>
        </div>
    );
}

export default function OverviewCard({ details }) {
    return (
        <section className="csd-card">
            <div className="csd-card-head">
                <h2>Class Overview</h2>
            </div>
            <div className="csd-card-body">
                <dl className="csd-overview-grid" style={{ margin: 0 }}>
                    <OverviewItem icon={Tag} tone="purple" label="Category">
                        {details.categoryLabel ?? '—'}
                    </OverviewItem>
                    <OverviewItem icon={Clock} tone="blue" label="Duration">
                        {details.durationLabel}
                    </OverviewItem>
                    {details.description && (
                        <OverviewItem icon={FileText} tone="amber" label="Description" soft>
                            {details.description}
                        </OverviewItem>
                    )}
                    <OverviewItem icon={Users} tone="green" label="Capacity">
                        {details.capacity ?? '—'}
                    </OverviewItem>
                    <OverviewItem icon={ToggleRight} tone={details.isActive ? 'green' : 'gray'} label="Status">
                        <Badge tone={details.isActive ? 'green' : 'gray'} dot>
                            {details.isActive ? 'Active' : 'Inactive'}
                        </Badge>
                    </OverviewItem>
                </dl>

                <dl className="csd-overview-facts" style={{ marginBottom: 0 }}>
                    <OverviewItem icon={CalendarCheck} tone="blue" label="Booking required">
                        {details.requiresBooking ? 'Yes' : 'No'}
                    </OverviewItem>
                    <OverviewItem icon={UsersRound} tone="amber" label="Waitlist enabled">
                        {details.allowsWaitlist ? 'Yes' : 'No'}
                    </OverviewItem>
                    <OverviewItem icon={Circle} tone="red" label="Class color">
                        <span className="csd-color-dot" style={{ background: details.color }} aria-hidden="true" />
                        {details.color}
                    </OverviewItem>
                    <OverviewItem icon={MapPin} tone="green" label="Assigned studio">
                        {details.studio || '—'}
                    </OverviewItem>
                </dl>
            </div>
        </section>
    );
}
