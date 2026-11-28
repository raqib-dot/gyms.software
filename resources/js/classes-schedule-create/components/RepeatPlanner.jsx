import React from 'react';
import { ChevronDown } from 'lucide-react';
import { DAY_CODES, DAY_LABELS, MAX_SESSIONS } from '../lib';
import { FieldError } from './fields';

export default function RepeatPlanner({ form, onChange, errors, sessionCount }) {
    const toggleDay = (code) => {
        onChange('repeat_days', (current) => (
            current.includes(code)
                ? current.filter((day) => day !== code)
                : [...current, code]
        ));
    };

    return (
        <div className="scc-repeat">
            <div className="scc-repeat-head">
                <input
                    id="scc-recurring"
                    className="scc-checkbox"
                    type="checkbox"
                    checked={form.recurring}
                    onChange={(event) => onChange('recurring', event.target.checked)}
                />
                <div>
                    <label className="scc-repeat-label" htmlFor="scc-recurring">Repeat weekly</label>
                    <p className="scc-repeat-sub">Automatically create this class every week on selected days.</p>
                </div>
            </div>

            {form.recurring && (
                <>
                    <div className="scc-repeat-body">
                        <div className="scc-repeat-group">
                            <span className="scc-label">Repeat on</span>
                            <div className="scc-day-row" role="group" aria-label="Repeat on days">
                                {DAY_CODES.map((code) => {
                                    const on = form.repeat_days.includes(code);

                                    return (
                                        <button
                                            key={code}
                                            type="button"
                                            className={`scc-day-chip${on ? ' is-on' : ''}`}
                                            aria-pressed={on}
                                            onClick={() => toggleDay(code)}
                                        >
                                            {on && <span aria-hidden="true">✓</span>}
                                            {DAY_LABELS[code]}
                                        </button>
                                    );
                                })}
                            </div>
                            <FieldError error={errors.repeat_days} />
                        </div>

                        <div className="scc-repeat-group">
                            <span className="scc-label">Ends</span>
                            <div className="scc-ends-row">
                                <div className="scc-control">
                                    <select
                                        className="scc-input scc-select"
                                        value={form.ends_mode}
                                        aria-label="How the repeat ends"
                                        onChange={(event) => onChange('ends_mode', event.target.value)}
                                    >
                                        <option value="on_date">On date</option>
                                        <option value="after_sessions">After sessions</option>
                                    </select>
                                    <span className="scc-select-chevron" aria-hidden="true">
                                        <ChevronDown size={15} />
                                    </span>
                                </div>

                                {form.ends_mode === 'on_date' ? (
                                    <div className="scc-control scc-ends-value">
                                        <input
                                            className={`scc-input${errors.recurring_until ? ' has-error' : ''}`}
                                            type="date"
                                            value={form.recurring_until}
                                            min={form.start_date || undefined}
                                            aria-label="Repeat end date"
                                            onChange={(event) => onChange('recurring_until', event.target.value)}
                                        />
                                    </div>
                                ) : (
                                    <div className="scc-control scc-ends-value">
                                        <input
                                            className={`scc-input${errors.session_count ? ' has-error' : ''}`}
                                            type="number"
                                            min={2}
                                            max={MAX_SESSIONS}
                                            value={form.session_count}
                                            aria-label="Number of sessions"
                                            onChange={(event) => onChange('session_count', event.target.value)}
                                        />
                                    </div>
                                )}
                            </div>
                            <FieldError error={errors.recurring_until ?? errors.session_count} />
                        </div>
                    </div>

                    <p className="scc-repeat-note">
                        {sessionCount > MAX_SESSIONS
                            ? `This repeat is over the ${MAX_SESSIONS}-session limit. Pick a closer end date.`
                            : sessionCount > 0
                                ? `This will create ${sessionCount} session${sessionCount === 1 ? '' : 's'} in total.`
                                : 'Pick the days and an end for the repeat.'}
                    </p>
                </>
            )}
        </div>
    );
}
