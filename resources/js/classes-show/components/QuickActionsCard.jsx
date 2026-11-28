import React from 'react';
import { CalendarDays, ChevronRight, Link2, Plus } from 'lucide-react';

export default function QuickActionsCard({ urls, onShareBookingLink }) {
    return (
        <section className="csd-card">
            <div className="csd-card-head">
                <h2>Quick Actions</h2>
            </div>
            <div className="csd-card-body">
                <div className="csd-quick-actions">
                    <a className="csd-quick-action" data-variant="soft" href={urls.timetable}>
                        <CalendarDays size={16} aria-hidden="true" />
                        View Timetable
                        <ChevronRight size={15} className="csd-quick-chevron" aria-hidden="true" />
                    </a>
                    <a className="csd-quick-action" data-variant="solid" href={urls.scheduleCreate}>
                        <Plus size={16} aria-hidden="true" />
                        Schedule a Session
                        <ChevronRight size={15} className="csd-quick-chevron" aria-hidden="true" />
                    </a>
                    <button type="button" className="csd-quick-action" onClick={onShareBookingLink}>
                        <Link2 size={16} aria-hidden="true" />
                        Share Booking Link
                        <ChevronRight size={15} className="csd-quick-chevron" aria-hidden="true" />
                    </button>
                </div>
            </div>
        </section>
    );
}
