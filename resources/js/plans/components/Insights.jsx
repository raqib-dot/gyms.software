import React, { useState } from 'react';
import { History, Trophy } from 'lucide-react';

export function TopPlan({ top }) {
    return (
        <section className="pln-panel pln-top">
            <header className="pln-panel-head">
                <h2><Trophy size={15} aria-hidden="true" /> Biggest plan</h2>
            </header>

            {top ? (
                <div className="pln-top-body">
                    <span className="pln-top-name">{top.name}</span>
                    <span className="pln-top-members">{top.members_label}</span>
                    <dl className="pln-top-figures">
                        <div>
                            <dt>Monthly income</dt>
                            <dd>{top.income}</dd>
                        </div>
                        <div>
                            <dt>Share of income</dt>
                            <dd>{top.share}%</dd>
                        </div>
                        <div>
                            <dt>Still here after 90 days</dt>
                            <dd>{top.retention ? `${top.retention.value}%` : '—'}</dd>
                        </div>
                    </dl>
                    <a className="pln-button" href={top.url}>See these members</a>
                </div>
            ) : (
                <p className="pln-panel-empty">No one is on a plan yet.</p>
            )}
        </section>
    );
}

export function ChangeFeed({ changes = [] }) {
    return (
        <section className="pln-panel pln-changes">
            <header className="pln-panel-head">
                <h2><History size={15} aria-hidden="true" /> Recent edits</h2>
            </header>

            {changes.length === 0 ? (
                <p className="pln-panel-empty">Nothing edited yet. Changes to a plan are recorded here with who made them.</p>
            ) : (
                <ul className="pln-change-list">
                    {changes.map((change) => (
                        <li key={change.id}>
                            <span className="pln-avatar" aria-hidden="true">{change.initials}</span>
                            <div className="pln-change-body">
                                <span className="pln-change-plan">{change.plan_name}</span>
                                <span className="pln-change-what">{change.headline}</span>
                                {change.lines.length > 1 && (
                                    <ul className="pln-change-lines">
                                        {change.lines.slice(0, 4).map((line) => <li key={line}>{line}</li>)}
                                    </ul>
                                )}
                            </div>
                            <span className="pln-change-when">
                                <span>{change.actor}</span>
                                <time dateTime={change.when_iso ?? undefined}>{change.when}</time>
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

export function Breakdown({ breakdown }) {
    const [mode, setMode] = useState('members');
    const bars = breakdown?.bars ?? [];
    const sorted = [...bars].sort((a, b) => b[mode].value - a[mode].value);

    return (
        <section className="pln-panel pln-breakdown">
            <header className="pln-panel-head">
                <h2>Split by plan</h2>
                <div className="pln-segmented" role="group" aria-label="Break plans down by">
                    <button type="button" data-active={mode === 'members'} onClick={() => setMode('members')}>
                        Members
                    </button>
                    <button type="button" data-active={mode === 'income'} onClick={() => setMode('income')}>
                        Income
                    </button>
                </div>
            </header>

            {sorted.length === 0 ? (
                <p className="pln-panel-empty">Create a plan to see the split.</p>
            ) : (
                <ul className="pln-bar-list">
                    {sorted.map((bar) => (
                        <li key={bar.id}>
                            <span className="pln-bar-name">
                                <span className="pln-bar-dot" style={{ background: bar.color }} aria-hidden="true" />
                                {bar.name}
                            </span>
                            <span className="pln-bar-track">
                                <span
                                    className="pln-bar-fill"
                                    style={{ width: `${bar[mode].percent}%`, background: bar.color }}
                                />
                            </span>
                            <span className="pln-bar-value">
                                {bar[mode].label}
                                <span className="pln-bar-percent">{bar[mode].percent}%</span>
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
