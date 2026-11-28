import React from 'react';
import { CircleCheck, CircleX, Clock3, Link2, Plus, RotateCcw, StickyNote, Undo2 } from 'lucide-react';
import { SectionCard } from './bits';

const EVENT_ICONS = {
    created: Plus,
    scheduled: Clock3,
    membership: Link2,
    succeeded: CircleCheck,
    failed: CircleX,
    retry: RotateCcw,
    cancelled: CircleX,
    note: StickyNote,
    refund: Undo2,
    refunded: Undo2,
};

const EVENT_TONES = {
    created: 'good',
    scheduled: 'info',
    membership: 'good',
    succeeded: 'good',
    failed: 'bad',
    retry: 'warn',
    cancelled: 'muted',
    note: 'good',
    refund: 'muted',
    refunded: 'muted',
};

export default function TimelineCard({ timeline }) {
    return (
        <SectionCard number={6} title="Activity Timeline">
            <div className="ps-timeline">
                {timeline.map((event, index) => {
                    const Icon = EVENT_ICONS[event.key] ?? CircleCheck;
                    const tone = event.tone ?? EVENT_TONES[event.key] ?? 'good';
                    const [day, time] = splitStamp(event.when);

                    return (
                        <div className="ps-event" key={`${event.key}-${index}`}>
                            <div className="ps-event-when">
                                {day}
                                {time && <br />}
                                {time}
                            </div>
                            <span className="ps-event-dot" data-tone={tone === 'link' || tone === 'note' ? 'good' : tone}>
                                <Icon size={13} aria-hidden="true" />
                            </span>
                            <div style={{ minWidth: 0 }}>
                                <p className="ps-event-title">{event.title}</p>
                                {event.detail && <p className="ps-event-detail">{event.detail}</p>}
                            </div>
                        </div>
                    );
                })}
            </div>
        </SectionCard>
    );
}

const splitStamp = (when) => {
    if (!when) {
        return ['—', null];
    }

    const comma = when.indexOf(',');
    if (comma === -1) {
        return [when, null];
    }

    return [when.slice(0, comma), when.slice(comma + 1).trim()];
};
