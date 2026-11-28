import React from 'react';
import Avatar from './Avatar';
import { formatNumber } from '../formatters';

export default function RepeatVisitors({ visitors }) {
    const list = visitors ?? [];

    return (
        <div className="act-card act-widget">
            <div className="act-widget-head">
                <h2 className="act-widget-title">Repeat Visitors (Last 7 Days)</h2>
            </div>
            {list.length === 0 ? (
                <p className="act-widget-empty">No repeat visitors in the last 7 days.</p>
            ) : (
                <ol className="act-visitor-list">
                    {list.map((visitor, index) => (
                        <li key={visitor.id} className="act-visitor">
                            <span className="act-visitor-rank">{index + 1}</span>
                            <Avatar photoUrl={visitor.photo_url} initials={visitor.initials} size={28} alt="" />
                            {visitor.profile_url ? (
                                <a className="act-visitor-name" href={visitor.profile_url}>{visitor.name}</a>
                            ) : (
                                <span className="act-visitor-name">{visitor.name}</span>
                            )}
                            <span className="act-visitor-count">
                                {formatNumber(visitor.visits)} {visitor.visits === 1 ? 'visit' : 'visits'}
                            </span>
                        </li>
                    ))}
                </ol>
            )}
        </div>
    );
}
