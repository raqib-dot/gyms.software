import React from 'react';
import { ShieldAlert, ShieldX, UserCog } from 'lucide-react';
import { formatNumber } from '../formatters';

export default function AccessExceptions({ exceptions, onFilterStatus }) {
    const tiles = [
        {
            key: 'denied',
            label: 'Denied Access',
            icon: ShieldX,
            tone: 'red',
            value: exceptions?.denied ?? 0,
            filter: 'denied',
        },
        {
            key: 'overrides',
            label: 'Manual Overrides',
            icon: UserCog,
            tone: 'amber',
            value: exceptions?.overrides ?? 0,
            filter: 'override',
        },
        {
            key: 'policy',
            label: 'Policy Denials',
            icon: ShieldAlert,
            tone: 'purple',
            value: exceptions?.policy ?? 0,
            filter: null,
        },
    ];

    return (
        <div className="act-card act-widget">
            <div className="act-widget-head">
                <h2 className="act-widget-title">Access Exceptions (Last 7 Days)</h2>
            </div>
            <div className="act-exception-grid">
                {tiles.map(({ key, label, icon: Icon, tone, value, filter }) => {
                    const body = (
                        <>
                            <span className={`act-exception-icon is-${tone}`}>
                                <Icon size={15} aria-hidden="true" />
                            </span>
                            <span className="act-exception-label">{label}</span>
                            <span className="act-exception-value">{formatNumber(value)}</span>
                        </>
                    );

                    if (!filter) {
                        return <div key={key} className="act-exception">{body}</div>;
                    }

                    return (
                        <button
                            key={key}
                            type="button"
                            className="act-exception is-clickable"
                            title="Show these check-ins in the table"
                            onClick={() => onFilterStatus(filter)}
                        >
                            {body}
                        </button>
                    );
                })}
            </div>
        </div>
    );
}
