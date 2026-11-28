import React from 'react';
import { Users } from 'lucide-react';

const FLAG_LABELS = {
    full: 'Full',
    nearly_full: 'Nearly full',
    cancelled: 'Cancelled',
};

export default function SessionBlock({ session, compact = false }) {
    return (
        <a
            className="sch-session"
            href={session.url}
            data-compact={compact ? 'true' : 'false'}
            data-cancelled={session.is_cancelled ? 'true' : 'false'}
            style={{ '--sch-session-color': session.color }}
        >
            <span className="sch-session-name">
                <span className="sch-session-dot" aria-hidden="true" />
                {session.name}
            </span>

            {!compact && (
                <span className="sch-session-trainer">
                    {session.trainer_short ?? 'No trainer'}
                    {session.is_substitute && ' (cover)'}
                </span>
            )}

            <span className="sch-session-time">
                {compact ? session.start_label : session.time_label}
            </span>

            <span className="sch-session-foot">
                <span className="sch-session-count">
                    <Users size={11} aria-hidden="true" />
                    {session.capacity > 0 ? `${session.booked}/${session.capacity}` : `${session.booked} booked`}
                </span>
                {session.flag && (
                    <span className="sch-session-flag" data-flag={session.flag}>
                        {FLAG_LABELS[session.flag]}
                    </span>
                )}
            </span>
        </a>
    );
}
