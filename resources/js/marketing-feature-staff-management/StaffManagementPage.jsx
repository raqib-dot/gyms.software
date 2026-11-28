import { t } from '../marketing-i18n/translate';
import React from 'react';
import RegistrationWaitlistButton from '../registration-waitlist/RegistrationWaitlistButton';
import { Icon, Tile, Tick, Checklist } from './StaffIcons';
import { StaffPreview, RolesPreview, InvitationsPreview, CoachPreview, ActivityPreview, SecurityPreview, TeamPreview } from './StaffPreviews';

const previews = { roles: RolesPreview, invitations: InvitationsPreview, coaches: CoachPreview, audit: ActivityPreview, security: SecurityPreview, team: TeamPreview };

function BackgroundWaves() {
    return <div className="sm-waves" aria-hidden="true">{[0, 1, 2].map(index => <svg key={index} viewBox="0 0 1600 650" preserveAspectRatio="none"><path className="sm-wave-wide" d="M-220 250C80-150 340 880 840 380S1440-140 1800 200" /><path className="sm-wave-soft" d="M-220 370C80-30 340 1000 840 500S1440-20 1800 320" /><path className="sm-wave-line" d="M-220 265C80-135 340 895 840 395S1440-125 1800 215" /><path className="sm-wave-line" d="M-220 305C80-95 340 935 840 435S1440-85 1800 255" /></svg>)}</div>;
}

function Eyebrow({ children }) { return <span className="sm-eyebrow">{t(children)}</span>; }

function Note({ children, className = '' }) {
    return <div className={`sm-note ${className}`} aria-hidden="true"><span>{t(children)}</span><svg viewBox="0 0 95 65"><path d="M77 4C80 41 47 58 12 45M13 45l14-6M13 45l8 13" /></svg></div>;
}

function Actions({ signup, contactUrl, label }) {
    return <div className="sm-actions"><a href={contactUrl} className="sm-button">{t("Book a demo")}<Icon name="arrow" /></a>{t(signup.open ? <a href={signup.url} className="sm-button sm-button-secondary">{t(label)}</a> : <RegistrationWaitlistButton className="sm-button sm-button-secondary">{t(signup.closedMessage)}</RegistrationWaitlistButton>)}</div>;
}

function Section({ section, index }) {
    const Preview = previews[section.id];
    return <section id={section.id} className={`sm-section sm-section-${section.id}${index % 2 ? ' sm-section-reverse' : ''}`} aria-labelledby={`sm-${section.id}-title`}>
        <div className="sm-section-copy"><Eyebrow>{t(section.eyebrow)}</Eyebrow><h2 id={`sm-${section.id}-title`}>{t(section.title)}{t(section.highlight ? <> <span>{t(section.highlight)}</span></> : null)}</h2><p>{t(section.body)}</p><Checklist items={section.bullets} /></div>
        <div className="sm-section-visual"><Preview /></div>
        {t(section.note ? <Note>{t(section.note)}</Note> : null)}
    </section>;
}

export default function StaffManagementPage({ payload }) {
    const { copy, signup, contactUrl, images } = payload;
    return <div className="sm-page"><BackgroundWaves /><div className="sm-container">
        <div className="sm-intro"><section className="sm-hero" aria-labelledby="sm-hero-title">
            <div className="sm-hero-copy"><Eyebrow>{t(copy.hero.eyebrow)}</Eyebrow><h1 id="sm-hero-title">{t(copy.hero.title)}<span>{t(copy.hero.highlight)}</span></h1><p>{t(copy.hero.body)}</p><div id="start-trial"><Actions signup={signup} contactUrl={contactUrl} label={t(copy.hero.cta)} /></div><ul className="sm-trust">{copy.hero.notes.map(note => <li key={note}><Tick />{t(note)}</li>)}</ul></div>
            <div className="sm-hero-visual"><StaffPreview /><div className="sm-floating sm-floating-staff"><Tile name="users" /><div><strong>12</strong><span>{t("Staff active")}</span></div></div><div className="sm-floating sm-floating-roles"><Tile name="user" /><div><strong>4</strong><span>{t("Staff roles")}</span></div></div><div className="sm-floating sm-floating-owner"><Tile name="shield" tone="green" /><strong>{t("Owner protection")}<br />{t("enabled")}</strong></div><Note className="sm-hero-note">{t("A stronger team builds happier members.")}</Note><span className="sm-preview-caption">{t("Illustrative product previews")}</span></div>
        </section><img className="sm-team-photo" src={images.team} width="1254" height="1254" alt={t("Three smiling gym team members in dark staff uniforms")} fetchPriority="high" />
        <nav className="sm-shortcuts" aria-label={t(copy.featuresLabel)}>{copy.features.map((feature, index) => <a className="sm-shortcut" href={`#${feature.target}`} key={feature.title}><Tile name={['contact', 'send', 'users', 'history', 'lock', 'shield'][index]} /><h2>{t(feature.title)}</h2><p>{t(feature.body)}</p></a>)}</nav></div>

        <div className="sm-sections">{copy.sections.map((section, index) => <Section section={section} index={index} key={section.id} />)}</div>

        <section className="sm-benefits" aria-labelledby="sm-benefits-title"><h2 id="sm-benefits-title">{t(copy.benefits.title)}</h2><div className="sm-benefit-grid">{copy.benefits.items.map((item, index) => <article key={item.title}><Tile name={['zap', 'bars', 'lock', 'users'][index]} /><div><h3>{t(item.title)}</h3><p>{t(item.body)}</p></div></article>)}</div></section>

        <section className="sm-workflow" aria-labelledby="sm-workflow-title"><h2 id="sm-workflow-title">{t(copy.workflows.title)}</h2><div className="sm-steps">{copy.workflows.items.map((item, index) => <article key={item.title}><span className="sm-step-number">{t(index + 1)}</span><h3>{t(item.title)}</h3><p>{t(item.body)}</p>{t(index < copy.workflows.items.length - 1 ? <Icon name="arrow" /> : null)}</article>)}</div></section>

        <section className="sm-closing" aria-labelledby="sm-closing-title"><Tile name="users" /><div className="sm-closing-copy"><h2 id="sm-closing-title">{t(copy.closing.title)} <span>{t(copy.closing.highlight)}</span></h2><p>{t(copy.closing.body)}</p></div><Actions signup={signup} contactUrl={contactUrl} label={t(copy.hero.cta)} /></section>
    </div></div>;
}
