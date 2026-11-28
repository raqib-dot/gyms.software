import React from 'react';
import {
    Bell, Calendar, CalendarClock, ChevronDown, Clock, Eye, Info, LineChart,
    Loader2, LogIn, MapPin, Repeat, Users, UserRound,
} from 'lucide-react';
import {
    addMinutesToTime, formatDateLong, formatTime, recurrenceLabel,
    CHECKIN_OPTIONS, BOOKING_CLOSE_OPTIONS, MAX_SESSIONS,
} from '../lib';
import { Switch } from './fields';

function CardHead({ icon: Icon, title, sub }) {
    return (
        <div className="scc-card-head">
            <span className="scc-card-head-icon" aria-hidden="true">
                <Icon size={17} />
            </span>
            <div>
                <h2 className="scc-card-title">{title}</h2>
                {sub && <p className="scc-card-sub">{sub}</p>}
            </div>
        </div>
    );
}

function RuleSelect({ name, value, options, onChange }) {
    return (
        <div className="scc-rule-select">
            <select
                value={value}
                aria-label={name === 'checkin_opens_minutes' ? 'Check-in opens' : 'Booking closes'}
                onChange={(event) => onChange(name, event.target.value)}
            >
                {options.map((option) => (
                    <option key={option.value} value={option.value}>{option.label}</option>
                ))}
            </select>
            <span className="scc-select-chevron" aria-hidden="true">
                <ChevronDown size={13} />
            </span>
        </div>
    );
}

export default function SummaryRail({
    form, onChange, className, trainerName, firstSessionDate, sessionCount, availability, ready,
}) {
    const startLabel = formatTime(form.start_time);
    const endLabel = formatTime(addMinutesToTime(form.start_time, Number(form.duration_minutes) || 0));
    const repeatLabel = recurrenceLabel(form);
    const overLimit = sessionCount > MAX_SESSIONS;

    return (
        <aside className="scc-rail">
            <section className="scc-card" aria-label="Class preview">
                <CardHead icon={Eye} title="Class Preview" sub="This is how your class will appear to members." />

                <div className="scc-preview">
                    <div className="scc-preview-top">
                        <span className="scc-preview-icon" aria-hidden="true">
                            <UserRound size={17} />
                        </span>
                        <h3 className={`scc-preview-name${className ? '' : ' is-placeholder'}`}>
                            {className ?? 'Select a class type'}
                        </h3>
                        <span className="scc-badge">Upcoming</span>
                    </div>

                    <div className="scc-preview-grid">
                        <p className="scc-preview-row">
                            <Calendar size={14} aria-hidden="true" />
                            <span>{firstSessionDate ? formatDateLong(firstSessionDate) : 'No date yet'}</span>
                        </p>
                        <p className="scc-preview-row">
                            <Clock size={14} aria-hidden="true" />
                            <span>
                                {startLabel && endLabel
                                    ? `${startLabel} – ${endLabel} (${form.duration_minutes} mins)`
                                    : 'No time yet'}
                            </span>
                        </p>
                        <p className="scc-preview-row">
                            <UserRound size={14} aria-hidden="true" />
                            <span>{trainerName ?? 'No trainer assigned'}</span>
                        </p>
                        <p className="scc-preview-row">
                            <MapPin size={14} aria-hidden="true" />
                            <span>{form.location.trim() !== '' ? form.location.trim() : 'No location'}</span>
                        </p>
                    </div>

                    <hr className="scc-preview-divider" />

                    <p className="scc-preview-row">
                        <Users size={14} aria-hidden="true" />
                        <span>Capacity: {form.capacity || '—'} members</span>
                    </p>
                </div>
            </section>

            <section className="scc-card" aria-label="Schedule summary">
                <CardHead icon={LineChart} title="Schedule Summary" />

                <div className="scc-summary-list">
                    <div className="scc-summary-row">
                        <Users size={14} aria-hidden="true" />
                        <span className="scc-summary-key">Availability</span>
                        {availability.state === 'checking' && (
                            <span className="scc-summary-val">
                                <Loader2 size={12} className="scc-spin" aria-hidden="true" style={{ verticalAlign: -1, marginRight: 5 }} />
                                Checking…
                            </span>
                        )}
                        {availability.state === 'clear' && (
                            <span className="scc-summary-val is-good"><span className="scc-dot" aria-hidden="true" />All clear</span>
                        )}
                        {availability.state === 'conflicts' && (
                            <span className="scc-summary-val is-bad">
                                <span className="scc-dot" aria-hidden="true" />
                                {availability.conflicts.length}{availability.truncated ? '+' : ''} clash{availability.conflicts.length === 1 && !availability.truncated ? '' : 'es'}
                            </span>
                        )}
                        {availability.state === 'idle' && <span className="scc-summary-val">—</span>}
                    </div>

                    <div className="scc-summary-row">
                        <Repeat size={14} aria-hidden="true" />
                        <span className="scc-summary-key">Recurrence</span>
                        <span className="scc-summary-val">{repeatLabel ?? 'One-off session'}</span>
                    </div>

                    <div className="scc-summary-row">
                        <CalendarClock size={14} aria-hidden="true" />
                        <span className="scc-summary-key">Total sessions</span>
                        <span className={`scc-summary-val${overLimit ? ' is-bad' : ''}`}>
                            {overLimit
                                ? `Over the ${MAX_SESSIONS} limit`
                                : sessionCount > 0
                                    ? `${sessionCount} session${sessionCount === 1 ? '' : 's'}`
                                    : '—'}
                        </span>
                    </div>

                    <div className="scc-summary-row">
                        <Info size={14} aria-hidden="true" />
                        <span className="scc-summary-key">Status</span>
                        {ready
                            ? <span className="scc-summary-val is-good"><span className="scc-dot" aria-hidden="true" />Ready to publish</span>
                            : <span className="scc-summary-val is-warn"><span className="scc-dot" aria-hidden="true" />Missing details</span>}
                    </div>
                </div>

                {availability.state === 'conflicts' && (
                    <ul className="scc-conflict-list">
                        {availability.conflicts.slice(0, 3).map((conflict, index) => (
                            <li key={index}>{conflict.label}</li>
                        ))}
                        {availability.conflicts.length > 3 && (
                            <li>+{availability.conflicts.length - 3} more clash{availability.conflicts.length - 3 === 1 ? '' : 'es'}</li>
                        )}
                    </ul>
                )}

                <div className={`scc-banner ${ready ? 'is-ready' : 'is-waiting'}`} role="status">
                    <Info size={14} aria-hidden="true" />
                    {ready
                        ? 'Your class is ready to be scheduled.'
                        : 'Fill in the class type, date and time to schedule this class.'}
                </div>
            </section>

            <section className="scc-card" aria-label="Booking and reminders">
                <CardHead icon={Bell} title="Booking & Reminders" />

                <div className="scc-rule-row">
                    <LogIn size={14} aria-hidden="true" />
                    <span className="scc-rule-key">Check-in opens</span>
                    <span className="scc-rule-spacer" />
                    <RuleSelect
                        name="checkin_opens_minutes"
                        value={form.checkin_opens_minutes}
                        options={CHECKIN_OPTIONS}
                        onChange={onChange}
                    />
                </div>

                <div className="scc-rule-row">
                    <Clock size={14} aria-hidden="true" />
                    <span className="scc-rule-key">Booking closes</span>
                    <span className="scc-rule-spacer" />
                    <RuleSelect
                        name="booking_closes_minutes"
                        value={form.booking_closes_minutes}
                        options={BOOKING_CLOSE_OPTIONS}
                        onChange={onChange}
                    />
                </div>

                <div className="scc-rule-row">
                    <Bell size={14} aria-hidden="true" />
                    <span className="scc-rule-key">Waitlist</span>
                    <span className="scc-rule-spacer" />
                    <span className="scc-switch-label">{form.allows_waitlist ? 'Enabled' : 'Disabled'}</span>
                    <Switch
                        name="allows_waitlist"
                        checked={form.allows_waitlist}
                        onChange={onChange}
                        label="Waitlist"
                    />
                </div>

                <p className="scc-rule-note">These rules apply to every session this schedule creates.</p>
            </section>
        </aside>
    );
}
