import { t } from '../marketing-i18n/translate';
import React from 'react';
import RegistrationWaitlistButton from '../registration-waitlist/RegistrationWaitlistButton';
import { Icon, Tile, Tick, Checklist } from './AppIcons';
import { HeroPreview, AccountPreview, BookingPreview, PaymentPreview, VisitsPreview, JoinPreview, KioskPreview } from './AppPreviews';

function Ribbons() {
    return <div className="ba-ribbons" aria-hidden="true">{[0, 1, 2, 3].map(index => <svg key={index} viewBox="0 0 1600 950" preserveAspectRatio="none"><path d="M-250 820C130 100 400 790 820 420S1190 400 1780-140" /><path d="M-250 890C130 170 400 860 820 490S1190 470 1780-70" /><path d="M-250 960C130 240 400 930 820 560S1190 540 1780 0" /></svg>)}</div>;
}

function TrialAction({ signup, label }) {
    return signup.open ? <a className="ba-button ba-button-secondary" href={signup.url}>{t(label)}</a> : <RegistrationWaitlistButton className="ba-button ba-button-secondary">{t(signup.closedMessage)}</RegistrationWaitlistButton>;
}

function FeatureSection({ section, children, reverse, href }) {
    return <section className={`ba-section${reverse ? ' ba-section-reverse' : ''}`} id={section.id} aria-labelledby={`ba-${section.id}-title`}><div className="ba-section-copy"><span className="ba-eyebrow">{t(section.eyebrow)}</span><h2 id={`ba-${section.id}-title`}>{t(section.title)}</h2><p>{t(section.body)}</p><Checklist items={section.bullets} /><a className="ba-text-link" href={href}>{t(section.link)}<Icon name="arrow" /></a></div>{t(children)}</section>;
}

export default function BrandedMobileAppPage({ payload }) {
    const { copy, signup, contactUrl, featuresUrl, images, relatedUrls, samplePrices } = payload;
    const previews = [<AccountPreview images={images} />, <BookingPreview images={images} />, <PaymentPreview samplePrices={samplePrices} />, <VisitsPreview />, <JoinPreview samplePrices={samplePrices} contactUrl={contactUrl} />, <KioskPreview image={images.kiosk} />];
    const links = [relatedUrls.members, relatedUrls.classes, relatedUrls.payments, relatedUrls.members, relatedUrls.memberships, relatedUrls.access];

    return <div className="ba-page"><Ribbons /><div className="ba-container">
        <section className="ba-hero" aria-labelledby="ba-hero-title"><div className="ba-hero-copy"><a className="ba-eyebrow" href={featuresUrl}>{t(copy.hero.eyebrow)}</a><h1 id="ba-hero-title">{t(copy.hero.title)}<span>{t(copy.hero.highlight)}</span></h1><p>{t(copy.hero.body)}</p><div className="ba-actions"><a className="ba-button" href={contactUrl}>{t("Book live demo")}<Icon name="arrow" /></a><TrialAction signup={signup} label={t(copy.hero.cta)} /></div><ul className="ba-trust">{copy.hero.notes.map(note => <li key={note}><Tick solid />{t(note)}</li>)}</ul></div><HeroPreview images={images} /></section>
        <nav className="ba-features" aria-label={t(copy.featuresLabel)}>{copy.features.map(item => <a href={`#${item.target}`} className="ba-feature" key={item.target}><Tile name={item.icon} /><div><h2>{t(item.title)}</h2><p>{t(item.body)}</p></div></a>)}</nav>
        <div className="ba-sections">{copy.sections.map((section, index) => <FeatureSection key={section.id} section={section} reverse={index % 2 === 1} href={links[index]}>{t(previews[index])}</FeatureSection>)}</div>
        <section className="ba-apps" id="native-apps" aria-labelledby="ba-apps-title"><div className="ba-apps-copy"><span className="ba-eyebrow">{t(copy.apps.eyebrow)}</span><h2 id="ba-apps-title">{t(copy.apps.title)}</h2><p>{t(copy.apps.body)}</p><a className="ba-text-link" href={contactUrl}>{t(copy.apps.link)}<Icon name="arrow" /></a></div><div className="ba-app-options">{copy.apps.options.map((option, index) => <article className={`ba-app-option${index ? ' ba-native-option' : ''}`} key={option.title}><Tile name={option.icon} />{t(index ? <span className="ba-addon-badge">{t(copy.apps.badge)}</span> : null)}<h3>{t(option.title)}</h3><Checklist items={option.bullets} /></article>)}</div></section>
        <section className="ba-benefits" aria-labelledby="ba-benefits-title"><header><h2 id="ba-benefits-title">{t(copy.benefits.title)}</h2><p>{t(copy.benefits.body)}</p></header><div className="ba-benefit-grid">{copy.benefits.items.map(item => <article key={item.title}><Tile name={item.icon} /><div><h3>{t(item.title)}</h3><p>{t(item.body)}</p></div></article>)}</div></section>
        <section className="ba-closing" aria-labelledby="ba-closing-title"><h2 id="ba-closing-title">{t(copy.closing.title)}<span>{t(copy.closing.highlight)}</span></h2><p>{t(copy.closing.body)}</p><a className="ba-button" href={contactUrl}>{t("Book live demo")}<Icon name="arrow" /></a><small>{t(copy.closing.signature)}</small></section>
    </div></div>;
}
