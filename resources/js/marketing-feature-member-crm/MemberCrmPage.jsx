import { t } from '../marketing-i18n/translate';
import React, { useState } from 'react';
import RegistrationWaitlistButton from '../registration-waitlist/RegistrationWaitlistButton';
import { Icon, Tile, Tick, Checklist } from './CrmUi';
import { DashboardPreview, ProfilePreview, MobilePreview } from './CrmProfilePreviews';
import { InactiveMembersPreview, FollowupPreview, MessagePreview } from './CrmEngagementPreviews';

function Background() {
    return <div className="crm-background" aria-hidden="true">{[0, 1, 2, 3].map(index => <svg key={index} viewBox="0 0 1600 900" preserveAspectRatio="none"><path d="M-200 700C210-110 500 1110 1130 370S1700 300 1850-100" /><path d="M-200 760C210-50 500 1170 1130 430S1700 360 1850-40" /><path d="M-200 820C210 10 500 1230 1130 490S1700 420 1850 20" /></svg>)}</div>;
}

function TrialAction({ signup, label }) {
    return signup.open ? <a className="crm-button crm-button-secondary" href={signup.url}>{t(label)}</a> : <RegistrationWaitlistButton className="crm-button crm-button-secondary">{t(signup.closedMessage)}</RegistrationWaitlistButton>;
}
function Actions({ signup, contactUrl, label }) {
    return <div className="crm-actions"><a className="crm-button" href={contactUrl}>{t("Book live demo")}<Icon name="arrow" /></a><TrialAction signup={signup} label={t(label)} /></div>;
}
function Section({ section, children, reverse, href }) {
    return <section className={`crm-section${reverse ? ' crm-section-reverse' : ''} crm-section-${section.id}`} id={section.id} aria-labelledby={`crm-${section.id}-title`}><div className="crm-section-copy"><span className="crm-eyebrow">{t(section.eyebrow)}</span><h2 id={`crm-${section.id}-title`}>{t(section.title)}</h2><p>{t(section.body)}</p><Checklist items={section.bullets} /><a className="crm-text-link" href={href}>{t(section.link)}<Icon name="arrow" /></a></div><div className="crm-section-visual">{t(children)}</div></section>;
}

export default function MemberCrmPage({ payload }) {
    const { copy, signup, images, contactUrl, featuresUrl, relatedUrls, sampleMonthlyPrice } = payload;
    const [recipient, setRecipient] = useState('Sarah Mitchell');
    function compose(name) {
        setRecipient(name);
        document.getElementById('communication')?.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth', block: 'center' });
        requestAnimationFrame(() => document.querySelector('[data-crm-message-input]')?.focus({ preventScroll: true }));
    }
    const [profile, attendance, followup, communication, mobile] = copy.sections;
    return <div className="crm-page"><Background /><div className="crm-container">
        <section className="crm-hero" aria-labelledby="crm-hero-title"><div className="crm-hero-copy"><a className="crm-eyebrow" href={featuresUrl}>{t(copy.hero.eyebrow)}</a><h1 id="crm-hero-title">{t(copy.hero.title)}<span>{t(copy.hero.highlight)}</span></h1><p>{t(copy.hero.body)}</p><Actions signup={signup} contactUrl={contactUrl} label={t(copy.hero.cta)} /><ul className="crm-trust">{copy.hero.notes.map(note => <li key={note}><Tick green />{t(note)}</li>)}</ul></div><DashboardPreview memberImage={images.member} /></section>
        <nav className="crm-feature-grid" aria-label={t(copy.featuresLabel)}>{copy.features.map(feature => <a className="crm-feature" href={`#${feature.target}`} key={feature.title}><Tile name={feature.icon} /><div><h2>{t(feature.title)}</h2><p>{t(feature.body)}</p></div></a>)}</nav>
        <div className="crm-sections">
            <Section section={profile} href={relatedUrls.memberships}><ProfilePreview memberImage={images.member} price={sampleMonthlyPrice} onCompose={compose} /></Section>
            <Section section={attendance} reverse href={relatedUrls.reports}><InactiveMembersPreview /></Section>
            <Section section={followup} href={relatedUrls.reports}><FollowupPreview onCompose={compose} /></Section>
            <Section section={communication} reverse href={contactUrl}><MessagePreview key={recipient} recipient={recipient} /></Section>
            <Section section={mobile} href={relatedUrls.mobile}><MobilePreview memberImage={images.member} /></Section>
        </div>
        <section className="crm-benefits" aria-labelledby="crm-benefits-title"><header><span className="crm-eyebrow">{t(copy.benefits.eyebrow)}</span><h2 id="crm-benefits-title">{t(copy.benefits.title)}</h2></header><div className="crm-benefit-grid">{copy.benefits.items.map(item => <article key={item.title}><Tile name={item.icon} /><div><h3>{t(item.title)}</h3><p>{t(item.body)}</p></div></article>)}</div></section>
        <section className="crm-workflows" aria-labelledby="crm-workflows-title"><header><span className="crm-eyebrow">{t(copy.workflows.eyebrow)}</span><h2 id="crm-workflows-title">{t(copy.workflows.title)}</h2></header><div className="crm-workflow-grid">{copy.workflows.items.map((item, index) => <article key={item.title}><span>{t(index + 1)}</span><div><h3>{t(item.title)}</h3><p>{t(item.body)}</p></div></article>)}</div></section>
        <section className="crm-closing" aria-labelledby="crm-closing-title"><Tile name="users" /><div><h2 id="crm-closing-title">{t(copy.closing.title)}<span>{t(copy.closing.highlight)}</span></h2><p>{t(copy.closing.body)}</p></div><Actions signup={signup} contactUrl={contactUrl} label={t(copy.hero.cta)} /></section>
    </div></div>;
}
