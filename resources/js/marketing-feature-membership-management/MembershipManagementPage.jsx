import { t } from '../marketing-i18n/translate';
import React from 'react';
import RegistrationWaitlistButton from '../registration-waitlist/RegistrationWaitlistButton';
import { Icon, Tile, Check, Checklist, HeroPreview, PlansPreview, EntitlementsPreview, FreezePreview, NotificationsPreview, ExamplePlans } from './MembershipPreviews';

function Eyebrow({ children }) {
    return <span className="mm-eyebrow"><span aria-hidden="true">✦</span>{t(children)}</span>;
}

function TrialAction({ signup, secondary = false }) {
    const className = `mm-button${secondary ? ' mm-button-secondary' : ''}`;
    return signup.open
        ? <a href={signup.url} className={className}>{t("Start 14-day trial")}{t(secondary ? null : <Icon name="arrow" />)}</a>
        : <RegistrationWaitlistButton className={className}>{t(signup.closedMessage)}</RegistrationWaitlistButton>;
}

function SectionCopy({ section, href }) {
    return <div className="mm-section-copy"><Eyebrow>{t(section.eyebrow)}</Eyebrow><h2 id={`mm-${section.id}-title`}>{t(section.title)}{t(section.highlight ? <> <span>{t(section.highlight)}</span></> : null)}</h2><p>{t(section.body)}</p><Checklist items={section.bullets} /><a className="mm-text-link" href={href}>{t(section.link)}<Icon name="arrow" /></a></div>;
}

function BackgroundRibbons() {
    return <div className="mm-background" aria-hidden="true"><svg viewBox="0 0 1600 800" preserveAspectRatio="none"><path d="M-200 660C260 0 720 1050 1290 340S1710 390 1850 140" /><path d="M-200 705C260 45 720 1095 1290 385S1710 435 1850 185" /><path d="M-200 750C260 90 720 1140 1290 430S1710 480 1850 230" /></svg><svg viewBox="0 0 1600 650" preserveAspectRatio="none"><path d="M-130 520C350-70 720 970 1280 400S1750 140 1750 140" /><path d="M-130 565C350-25 720 1015 1280 445S1750 185 1750 185" /><path d="M-130 610C350 20 720 1060 1280 490S1750 230 1750 230" /></svg></div>;
}

export default function MembershipManagementPage({ payload }) {
    const { copy, signup, featuresUrl, contactUrl, trialPrice } = payload;
    const [plans, entitlements, freezes, reminders] = copy.sections;

    return <div className="mm-page"><BackgroundRibbons /><div className="mm-container">
        <section className="mm-hero" aria-labelledby="mm-hero-title">
            <div className="mm-hero-copy"><a className="mm-back" href={featuresUrl}><span aria-hidden="true">←</span>{t(copy.hero.eyebrow)}</a><h1 id="mm-hero-title">{t(copy.hero.title)}</h1><p className="mm-hero-subtitle">{t(copy.hero.subtitle)} <span>{t(copy.hero.accent)}</span></p><p className="mm-hero-description">{t(copy.hero.body)}</p><div className="mm-actions"><a className="mm-button" href={contactUrl}>{t("Book live demo")}<Icon name="arrow" /></a><TrialAction signup={signup} secondary /></div><ul className="mm-trust">{copy.hero.notes.map(note => <li key={note}><Check solid />{t(note)}</li>)}</ul></div>
            <HeroPreview />
        </section>

        <nav className="mm-feature-grid" aria-label={t(copy.featuresLabel)}>{copy.features.map(feature => <a href={`#${feature.target}`} className="mm-feature" key={feature.title}><Tile name={feature.icon} /><h2>{t(feature.title)}</h2><p>{t(feature.body)}</p></a>)}</nav>

        <div className="mm-section-grid">
            <section className="mm-card mm-plans-section" id="plans" aria-labelledby="mm-plans-title"><SectionCopy section={plans} href={contactUrl} /><PlansPreview contactUrl={contactUrl} /></section>
            <section className="mm-card mm-split-card" id="entitlements" aria-labelledby="mm-entitlements-title"><SectionCopy section={entitlements} href={`${featuresUrl}#${entitlements.anchor}`} /><EntitlementsPreview /></section>
            <section className="mm-card mm-split-card" id="freezes" aria-labelledby="mm-freezes-title"><SectionCopy section={freezes} href={`${featuresUrl}#${freezes.anchor}`} /><FreezePreview /></section>
            <section className="mm-card mm-split-card mm-reminders-section" id="reminders" aria-labelledby="mm-reminders-title"><SectionCopy section={reminders} href={`${featuresUrl}#${reminders.anchor}`} /><NotificationsPreview /></section>
            <section className="mm-card mm-examples-section" id="examples" aria-labelledby="mm-examples-title"><Eyebrow>{t(copy.examples.eyebrow)}</Eyebrow><h2 id="mm-examples-title">{t(copy.examples.title)}</h2><p>{t(copy.examples.body)}</p><ExamplePlans /><small className="mm-example-note">{t(copy.examples.note)}</small></section>
        </div>

        <section className="mm-card mm-benefits" aria-labelledby="mm-benefits-title"><div><Eyebrow>{t(copy.benefits.eyebrow)}</Eyebrow><h2 id="mm-benefits-title">{t("Why ")}<span>{t("gyms.software?")}</span></h2><p>{t(copy.benefits.body)}</p><div className="mm-benefit-grid">{copy.benefits.items.map(benefit => <article className="mm-benefit" key={benefit.title}><Tile name={benefit.icon} /><h3>{t(benefit.title)}</h3><p>{t(benefit.body)}</p></article>)}</div></div>
            <aside className="mm-proof"><Eyebrow>{t("One connected platform")}</Eyebrow><div className="mm-proof-card"><Icon name="heart" /><h3>{t("More time for your members.")}</h3><p>{t("Bring your memberships, payments and access rules together. Spend less time on everyday admin, and more time building a gym people love.")}</p><div className="mm-proof-signature"><span className="mm-proof-logo">{"gym"}<span>{".software"}</span></span><span>{t("Your plans. Your members.")}<br /><strong>{t("All in one place.")}</strong></span></div></div><div className="mm-proof-stats">{[['layers', '3', 'Plan types'], ['calendar', '7', 'Billing periods'], ['heart', 'One', 'Connected platform']].map(([icon, value, label]) => <div key={label}><Icon name={icon} /><div><strong>{t(value)}</strong><span>{t(label)}</span></div></div>)}</div></aside>
        </section>

        <section className="mm-closing" id="start-trial" aria-labelledby="mm-closing-title"><div className="mm-closing-lines" aria-hidden="true" /><Eyebrow>{t(copy.closing.eyebrow)}</Eyebrow><h2 id="mm-closing-title">{t(copy.closing.title)} <span>{t("for ")}{t(trialPrice)}.</span></h2><p>{t(copy.closing.body)}</p><TrialAction signup={signup} /></section>
    </div></div>;
}
