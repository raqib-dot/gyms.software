import { t } from '../marketing-i18n/translate';
import React from 'react';
import RegistrationWaitlistButton from '../registration-waitlist/RegistrationWaitlistButton';
import { Icon, Tile, Tick, Checklist } from './ScheduleIcons';
import { TimetablePreview, WaitingListPreview, WaitingNotification, RulesPreview, InstructorsPreview, BookingPreview } from './SchedulePreviews';

function BackgroundWaves() {
    return <div className="cs-background" aria-hidden="true">{[0, 1, 2, 3].map(index => <svg key={index} viewBox="0 0 1600 700" preserveAspectRatio="none"><path className="cs-wave-wide" d="M-190 430C120-120 310 940 860 470S1370-140 1770 110" /><path className="cs-wave-soft" d="M-190 530C120-20 310 1040 860 570S1370-40 1770 210" /><path className="cs-wave-line" d="M-190 405C120-145 310 915 860 445S1370-165 1770 85" /><path className="cs-wave-line" d="M-190 480C120-70 310 990 860 520S1370-90 1770 160" /></svg>)}</div>;
}

function Eyebrow({ children }) { return <span className="cs-eyebrow">{t(children)}</span>; }

function SectionCopy({ section }) {
    return <div className="cs-section-copy"><Eyebrow>{t(section.eyebrow)}</Eyebrow><h2 id={`cs-${section.id}-title`}>{t(section.title)}</h2><p>{t(section.body)}</p><Checklist items={section.bullets} /></div>;
}

function DemoButton({ href }) {
    return <a className="cs-button" href={href}>{t("Book live demo")}<Icon name="arrow" /></a>;
}

export default function ClassSchedulingPage({ payload }) {
    const { copy, signup, contactUrl, images } = payload;
    const [timetable, waiting, rules, instructors, booking] = copy.sections;

    return <div className="cs-page"><BackgroundWaves /><div className="cs-container">
        <section className="cs-hero" aria-labelledby="cs-hero-title"><div className="cs-hero-copy"><Eyebrow>{t(copy.hero.eyebrow)}</Eyebrow><h1 id="cs-hero-title">{t(copy.hero.title)}<span>{t(copy.hero.highlight)}</span></h1><p>{t(copy.hero.body)}</p><div className="cs-actions" id="start-trial"><DemoButton href={contactUrl} />{t(signup.open ? <a href={signup.url} className="cs-button cs-button-secondary">{t(copy.hero.cta)}</a> : <RegistrationWaitlistButton className="cs-button cs-button-secondary">{t(signup.closedMessage)}</RegistrationWaitlistButton>)}</div><ul className="cs-trust">{copy.hero.notes.map(note => <li key={note}><Tick />{t(note)}</li>)}</ul></div><div className="cs-hero-visual"><TimetablePreview hero /><span className="cs-preview-caption">{t("Illustrative timetable")}</span></div></section>

        <nav className="cs-shortcuts" aria-label={t(copy.featuresLabel)}>{copy.features.map((feature, index) => <a className="cs-shortcut" href={`#${feature.target}`} key={feature.title}><Tile name={['calendar', 'users', 'settings', 'user', 'monitor', 'bars'][index]} /><h2>{t(feature.title)}</h2><p>{t(feature.body)}</p></a>)}</nav>

        <div className="cs-sections">
            <section className="cs-section cs-timetable-section" id={timetable.id} aria-labelledby={`cs-${timetable.id}-title`}><SectionCopy section={timetable} /><div className="cs-section-visual"><TimetablePreview /></div></section>
            <section className="cs-section cs-waiting-section" id={waiting.id} aria-labelledby={`cs-${waiting.id}-title`}><div className="cs-section-visual"><WaitingListPreview /></div><SectionCopy section={waiting} /><WaitingNotification /></section>
            <section className="cs-section cs-rules-section" id={rules.id} aria-labelledby={`cs-${rules.id}-title`}><SectionCopy section={rules} /><div className="cs-section-visual"><RulesPreview /></div></section>
            <section className="cs-section cs-instructors-section" id={instructors.id} aria-labelledby={`cs-${instructors.id}-title`}><div className="cs-section-visual"><InstructorsPreview /></div><SectionCopy section={instructors} /></section>
            <section className="cs-section cs-booking-section" id={booking.id} aria-labelledby={`cs-${booking.id}-title`}><SectionCopy section={booking} /><div className="cs-section-visual"><BookingPreview image={images.class} /></div></section>
        </div>

        <section className="cs-benefits" aria-labelledby="cs-benefits-title"><header className="cs-section-heading"><h2 id="cs-benefits-title">{t(copy.benefits.title)}</h2><p>{t(copy.benefits.body)}</p></header><div className="cs-benefit-grid">{copy.benefits.items.map(item => <article className="cs-benefit" key={item.title}><Tile name={item.icon} /><div><h3>{t(item.title)}</h3><p>{t(item.body)}</p></div></article>)}</div></section>

        <section className="cs-workflow" aria-labelledby="cs-workflow-title"><h2 id="cs-workflow-title">{t(copy.workflows.title)}</h2><div className="cs-steps">{copy.workflows.items.map((item, index) => <article className="cs-step" key={item.title}><span>{t(index + 1)}</span><div><h3>{t(item.title)}</h3><p>{t(item.body)}</p></div></article>)}</div></section>

        <section className="cs-closing" aria-labelledby="cs-closing-title"><Tile name="calendar" /><div><h2 id="cs-closing-title">{t(copy.closing.title)} <span>{t(copy.closing.highlight)}</span></h2><p>{t(copy.closing.body)}</p><DemoButton href={contactUrl} /></div></section>
    </div></div>;
}
