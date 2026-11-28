import React from 'react';
import {
    Activity, CalendarCheck, Circle, Clock, Dumbbell, MapPin, Tag, Users, UserRound, Zap,
} from 'lucide-react';

const FALLBACK_NAME = 'Morning Yoga';

function SummaryItem({ icon: Icon, label, children }) {
    return (
        <div className="cc-summary-item">
            <span className="cc-summary-icon" aria-hidden="true">
                <Icon size={14} />
            </span>
            <div>
                <p className="cc-summary-label">{label}</p>
                <p className="cc-summary-value">{children}</p>
            </div>
        </div>
    );
}

export default function PreviewRail({ form, categoryLabel, trainerName, difficultyLabel }) {
    const name = form.name.trim();
    const color = form.color || '#2563EB';

    return (
        <aside className="cc-rail">
            <section className="cc-card" aria-label="Class preview">
                <h2 className="cc-card-title">Class Preview</h2>
                <p className="cc-card-sub">This is how your class will appear to members.</p>

                <div className="cc-preview-banner" style={{ background: color }}>
                    <span className="cc-preview-banner-shine" aria-hidden="true" />
                    <span className="cc-preview-banner-icon" aria-hidden="true">
                        <Dumbbell size={24} />
                    </span>
                </div>

                <h3 className={`cc-preview-name${name === '' ? ' is-placeholder' : ''}`}>
                    {name === '' ? FALLBACK_NAME : name}
                </h3>

                <div className="cc-chip-row">
                    <span className="cc-chip">
                        <Clock size={13} aria-hidden="true" /> {form.duration_minutes || '60'} mins
                    </span>
                    <span className="cc-chip">
                        <Users size={13} aria-hidden="true" /> Max {form.max_capacity || '20'}
                    </span>
                    {form.location.trim() !== '' && (
                        <span className="cc-chip">
                            <MapPin size={13} aria-hidden="true" /> {form.location.trim()}
                        </span>
                    )}
                </div>

                <hr className="cc-preview-divider" />

                <div className="cc-chip-row">
                    <span className={`cc-chip${form.requires_booking ? ' is-on' : ' is-off'}`}>
                        <CalendarCheck size={13} aria-hidden="true" />
                        {form.requires_booking ? 'Booking required' : 'No booking needed'}
                    </span>
                    <span className={`cc-chip${form.allows_waitlist ? ' is-on' : ' is-off'}`}>
                        <Clock size={13} aria-hidden="true" />
                        {form.allows_waitlist ? 'Waitlist on' : 'Waitlist off'}
                    </span>
                    <span className={`cc-chip${form.is_active ? ' is-on' : ' is-off'}`}>
                        <Zap size={13} aria-hidden="true" />
                        {form.is_active ? 'Active' : 'Inactive'}
                    </span>
                </div>
            </section>

            <section className="cc-card" aria-label="Class summary">
                <h2 className="cc-card-title">Class Summary</h2>
                <div className="cc-summary-grid" style={{ marginTop: 14 }}>
                    <SummaryItem icon={Tag} label="Category">
                        {categoryLabel ?? 'Not selected'}
                    </SummaryItem>
                    <SummaryItem icon={UserRound} label="Instructor">
                        {trainerName ?? 'Unassigned'}
                    </SummaryItem>
                    <SummaryItem icon={Activity} label="Difficulty">
                        {difficultyLabel ?? 'Not set'}
                    </SummaryItem>
                    <SummaryItem icon={Tag} label="Tags">
                        {form.tags.length > 0 ? form.tags.join(', ') : 'None'}
                    </SummaryItem>
                    <SummaryItem icon={Circle} label="Color">
                        <span className="cc-summary-dot" style={{ background: color }} aria-hidden="true" />
                        {color.toUpperCase()}
                    </SummaryItem>
                </div>
            </section>
        </aside>
    );
}
