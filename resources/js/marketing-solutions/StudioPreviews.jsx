import { t } from '../marketing-i18n/translate';
import React from 'react';
import { Icon } from '../marketing-home/ProductPreviews';
import { Check, Tile, PreviewFrame, Stats, GrowthChart } from '../marketing-gyms/ProductPreviews';

export function BookingPhone({ content }) {
    return <div className="ig-phone studio-phone" aria-hidden="true">
        <div className="ig-phone-island" />
        <div className="ig-phone-top"><span>9:41</span><span>••• ▰</span></div>
        <span className="ig-phone-brand">{"gym"}<span>{".software"}</span></span>
        <div className="studio-phone-success"><Check large /></div>
        <strong>{t(content.title)}</strong>
        <small>{t(content.body)}</small>
        <div className="studio-phone-details"><span><Icon name="calendar" />{t(content.time)}</span><span><Icon name="bolt" />{t(content.location)}</span><span><Icon name="users" />{t(content.instructor)}</span></div>
        <span className="ig-phone-action">{t(content.action)}</span>
        <div className="ig-phone-nav"><Icon name="screen" /><Icon name="calendar" /><Icon name="users" /></div>
    </div>;
}

export function StudioDashboard({ sessions, content }) {
    return <figure className="ig-hero-visual studio-dashboard" aria-label={t(content.label)}>
        <PreviewFrame title={t("Dashboard")} subtitle={t(content.subtitle)} className="ig-dashboard-preview">
            <Stats items={content.stats} />
            <GrowthChart title={t(content.chartTitle)} />
            <div className="studio-upcoming"><strong>{t(content.upcomingTitle)}</strong>{sessions.slice(0, content.upcomingCount ?? 3).map(session => <div className="studio-upcoming-row" key={session.time}>
                <span className="ig-member-avatar" aria-hidden="true">{t(session.instructor.slice(0, 1))}</span>
                <span className="studio-session-name"><strong>{t(session.name)}</strong><small>{t(session.time)}{t(" · with ")}{t(session.instructor)}</small></span>
                <span className="studio-booked">{t(session.booked)}/{t(session.capacity)}<small>{t("booked")}</small></span>
            </div>)}</div>
        </PreviewFrame>
        <BookingPhone content={content.phone} />
        <figcaption>{t("Illustrative product preview · sample data")}</figcaption>
    </figure>;
}

export function StudioTimetable({ sessions, content }) {
    return <figure className="ig-members-visual studio-timetable">
        <PreviewFrame title={t(content.title)} subtitle={t(content.subtitle)}>
            <div className="studio-timetable-toolbar"><span>{t("Today")}</span><small>{t(sessions.length)} {t(content.countLabel)}</small></div>
            <table className="studio-session-table">
                <caption className="sr-only">{t(content.description)}</caption>
                <thead><tr><th scope="col">{t("Time")}</th><th scope="col">{t(content.sessionLabel)}</th><th scope="col">{t("Instructor")}</th><th scope="col">{t("Booked")}</th></tr></thead>
                <tbody>{sessions.map(session => <tr key={session.time}><th scope="row">{t(session.time)}</th><td>{t(session.name)}</td><td>{t(session.instructor)}</td><td><span className="studio-capacity">{t(session.booked)}/{t(session.capacity)}</span></td></tr>)}</tbody>
            </table>
        </PreviewFrame>
        <figcaption>{t(content.caption)}</figcaption>
    </figure>;
}

export function StudioBookingPreview({ image, alt, confirmation, height = 933 }) {
    return <figure className="ig-photo studio-booking-photo">
        <img src={image} alt={t(alt)} width="1400" height={height} loading="lazy" decoding="async" />
        <div className="ig-checkin-card studio-booking-card"><Check large /><strong>{t(confirmation.title)}</strong><span>{t(confirmation.name)}</span><span>{t(confirmation.time)}</span><span className="studio-booking-message">{t(confirmation.message)}</span><small>{t("Example booking confirmation")}</small></div>
    </figure>;
}

export function StudioMessagesPreview({ image, alt, messages, caption }) {
    return <figure className="ig-photo studio-experience-photo">
        <img src={image} alt={t(alt)} width="1400" height="933" loading="lazy" decoding="async" />
        <div className="ig-notifications">{messages.map(([icon, title, body]) => <div className="ig-notification" key={title}><Tile name={icon} /><div><strong>{t(title)}</strong><span>{t(body)}</span></div></div>)}<span className="ig-photo-caption">{t(caption)}</span></div>
    </figure>;
}

export function StudioPlansPreview({ plans, title, label, caption }) {
    return <figure className="studio-plans" aria-label={t(label)}>
        <div className="studio-plans-heading"><strong>{t(title)}</strong><span>{t("Example studio pricing")}</span></div>
        <div className="studio-plan-grid">{plans.map((plan, index) => <div className={`studio-plan${index === 0 ? ' studio-plan-featured' : ''}`} key={plan.title}>
            <strong className="studio-plan-title">{t(plan.title)}</strong>
            <div className="studio-plan-price">{t(plan.price)}<small>{t(plan.period)}</small></div>
            <ul>{plan.items.map(item => <li key={item}><Check />{t(item)}</li>)}</ul>
        </div>)}</div>
        <figcaption>{t(caption)}</figcaption>
    </figure>;
}
