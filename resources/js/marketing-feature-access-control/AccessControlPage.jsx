import { t } from '../marketing-i18n/translate';
import React from 'react';
import RegistrationWaitlistButton from '../registration-waitlist/RegistrationWaitlistButton';
import { Icon, Tile, Check, Checklist, Eyebrow } from './AccessIcons';
import { HeroPreview, RecentEntries, RulesPreview, PhotoPreview, LivePreview } from './AccessPreviews';

function TextLink({ href, children }) {
    return <a className="ac-text-link" href={href}>{t(children)}<Icon name="arrow" /></a>;
}

function TrialAction({ signup, secondary = false }) {
    const className = `ac-button${secondary ? ' ac-button-secondary' : ''}`;
    return signup.open ? <a className={className} href={signup.url}>{t("Start 14-day trial")}{t(secondary ? null : <Icon name="arrow" />)}</a> : <RegistrationWaitlistButton className={className}>{t(signup.closedMessage)}</RegistrationWaitlistButton>;
}

function Copy({ section, href, checklist = true }) {
    return <div className="ac-section-copy"><Eyebrow>{t(section.eyebrow)}</Eyebrow><h2 id={`ac-${section.id}-title`}>{t(section.title)}{t(section.highlight ? <> <span>{t(section.highlight)}</span></> : null)}</h2><p>{t(section.body)}</p>{t(checklist ? <Checklist items={section.bullets} /> : null)}{t(href ? <TextLink href={href}>{t(section.link)}</TextLink> : null)}</div>;
}

function MethodItems({ items }) {
    return <div className="ac-method-grid">{items.map(item => <div className="ac-method" key={item.title}><Tile name={item.icon} /><div><h3>{t(item.title)}</h3><p>{t(item.body)}</p></div></div>)}</div>;
}

function BackgroundRibbons() {
    return <div className="ac-background" aria-hidden="true">{[0, 1].map(index => <svg key={index} viewBox="0 0 1600 800" preserveAspectRatio="none"><path d="M-200 660C260 0 720 1050 1290 340S1710 390 1850 140" /><path d="M-200 710C260 50 720 1100 1290 390S1710 440 1850 190" /><path d="M-200 760C260 100 720 1150 1290 440S1710 490 1850 240" /></svg>)}</div>;
}

export default function AccessControlPage({ payload }) {
    const { copy, signup, featuresUrl, contactUrl, solutionsUrl, images, trialPrice, relatedUrls } = payload;
    const [dashboard, methods, rules, verification, live, setup] = copy.sections;
    return <div className="ac-page"><BackgroundRibbons /><div className="ac-container">
        <section className="ac-hero" aria-labelledby="ac-hero-title"><div className="ac-hero-copy"><a className="ac-back" href={featuresUrl}><span aria-hidden="true">←</span>{t(copy.hero.eyebrow)}</a><h1 id="ac-hero-title">{t(copy.hero.title)}</h1><p className="ac-hero-subtitle">{t(copy.hero.subtitle)} <span>{t(copy.hero.accent)}</span></p><p className="ac-hero-description">{t(copy.hero.body)}</p><div className="ac-actions"><a className="ac-button" href={contactUrl}>{t("Book live demo")}<Icon name="arrow" /></a><TrialAction signup={signup} secondary /></div><ul className="ac-trust">{copy.hero.notes.map(note => <li key={note}><Check solid />{t(note)}</li>)}</ul></div><HeroPreview memberImage={images.member} /></section>

        <nav className="ac-features" aria-label={t(copy.featuresLabel)}>{copy.features.map(feature => <a className="ac-feature" href={`#${feature.target}`} key={feature.title}><Tile name={feature.icon} /><h2>{t(feature.title)}</h2><p>{t(feature.body)}</p></a>)}</nav>

        <section className="ac-card ac-dashboard-section" id="dashboard" aria-labelledby="ac-dashboard-title"><Copy section={dashboard} href={contactUrl} /><RecentEntries memberImage={images.member} /></section>

        <div className="ac-methods-rules"><section className="ac-card ac-methods-section" id="methods" aria-labelledby="ac-methods-title"><Copy section={methods} checklist={false} /><MethodItems items={methods.items} /></section><section className="ac-card ac-rules-section" id="rules" aria-labelledby="ac-rules-title"><div><Copy section={rules} checklist={false} /><MethodItems items={rules.items} /></div><RulesPreview /></section></div>

        <section className="ac-photo-section" id="verification" aria-labelledby="ac-verification-title"><PhotoPreview images={images} /><div className="ac-card"><Copy section={verification} href={relatedUrls.memberships} /></div></section>

        <section className="ac-live-section" id="live" aria-labelledby="ac-live-title"><div className="ac-card"><Copy section={live} href={contactUrl} checklist={false} /></div><LivePreview memberImage={images.member} /></section>

        <section className="ac-setup-section" id="setup" aria-labelledby="ac-setup-title"><div className="ac-card"><Copy section={setup} href={solutionsUrl} checklist={false} /></div><div className="ac-setup-cards">{copy.setups.map((item, index) => <article className="ac-card ac-setup" key={item.title}><h3>{t(item.title)}</h3><p>{t(item.body)}</p><Checklist items={item.bullets} /><a className="ac-button" href={[relatedUrls.gyms, relatedUrls.multiLocation, contactUrl][index]}>{t("Get started")}<Icon name="arrow" /></a></article>)}</div></section>

        <section className="ac-benefits-section" aria-labelledby="ac-benefits-title"><div className="ac-card ac-benefits"><Eyebrow>{t(copy.benefits.eyebrow)}</Eyebrow><h2 id="ac-benefits-title">{t(copy.benefits.title)}</h2><div className="ac-benefit-grid">{copy.benefits.items.map(item => <article key={item.title}><Tile name={item.icon} /><h3>{t(item.title)}</h3><p>{t(item.body)}</p></article>)}</div></div><aside className="ac-card ac-proof"><Eyebrow>{t(copy.proof.eyebrow)}</Eyebrow><h3>{t(copy.proof.title)}</h3><p>{t(copy.proof.body)}</p><div className="ac-proof-signature"><span className="ac-logo">{"gym"}<span>{".software"}</span></span><strong>{t(copy.proof.signature)}</strong><Icon name="heart" /></div><div className="ac-proof-stats">{copy.proof.stats.map(stat => <div key={stat.label}><Icon name={stat.icon} /><div><strong>{t(stat.value)}</strong><span>{t(stat.label)}</span></div></div>)}</div></aside></section>

        <section className="ac-closing" id="start-trial" aria-labelledby="ac-closing-title"><span className="ac-closing-star" aria-hidden="true">✦</span><h2 id="ac-closing-title">{t(copy.closing.title)} <span>{t("for ")}{t(trialPrice)}.</span></h2><p>{t(copy.closing.body)}</p><TrialAction signup={signup} /></section>
    </div></div>;
}
