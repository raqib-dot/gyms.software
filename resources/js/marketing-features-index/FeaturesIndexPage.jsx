import { t } from '../marketing-i18n/translate';
import React from 'react';
import RegistrationWaitlistButton from '../registration-waitlist/RegistrationWaitlistButton';
import FeatureIcon, { IconTile, Tick } from './FeatureIcons';

function Eyebrow({ children }) {
    return <span className="fx-eyebrow"><span aria-hidden="true" />{t(children)}</span>;
}

function TrialButton({ signup, label }) {
    return signup.open
        ? <a className="fx-button fx-button-primary" href={signup.url}>{t(label)}<FeatureIcon name="arrow" /></a>
        : <RegistrationWaitlistButton className="fx-button fx-button-primary">{t(signup.closedMessage)}</RegistrationWaitlistButton>;
}

function Annotation({ children, className = '' }) {
    return <div className={`fx-annotation ${className}`} aria-hidden="true"><svg viewBox="0 0 76 38" fill="none"><path d="M4 10C19 26 42 22 62 12M52 5l14 5-8 14" /></svg><span>{t(children)}</span></div>;
}

function FeatureMenu({ categories, signup, copy, trialPrice }) {
    const offer = <><span className="fx-trial-price">{t(trialPrice)}</span><span className="fx-trial-term">{t(copy.trialTerm)}</span><span className="fx-trial-action">{t(signup.open ? <>{t(copy.trialTileAction)}<FeatureIcon name="arrow" /></> : signup.closedMessage)}</span></>;
    return <div className="fx-menu-wrap">
        <nav className="fx-menu" aria-label={t(copy.featuresLabel)}>
            {categories.map(category => <a className="fx-menu-tile" href={`#feat-${category.slug}`} key={category.slug}><IconTile name={category.icon} /><span>{t(category.title)}</span></a>)}
            {t(signup.open
                ? <a className="fx-menu-tile fx-trial-tile" href={signup.url} aria-label={t(`${copy.trialLabel} — ${trialPrice}`)}>{t(offer)}</a>
                : <button className="fx-menu-tile fx-trial-tile" type="button" data-registration-waitlist aria-haspopup="dialog">{t(offer)}</button>)}
        </nav>
        <Annotation>{t(copy.hero.annotation)}</Annotation>
    </div>;
}

function FeatureCard({ category, index }) {
    const wide = category.slug === 'multi-location';
    return <article className={`fx-card${wide ? ' fx-card-wide' : ''}`} id={`feat-${category.slug}`} aria-labelledby={`fx-${category.slug}-title`}>
        <IconTile name={category.icon} />
        <div className="fx-card-copy">
            <h2 id={`fx-${category.slug}-title`}>{t(index + 1)}. {t(category.title)}</h2>
            <p>{t(category.description)}</p>
        </div>
        <ul className="fx-checklist">{category.bullets.map(bullet => <li key={bullet}><Tick /><span>{t(bullet)}</span></li>)}</ul>
        <a className="fx-feature-link" href={category.href} aria-label={t(`${category.linkLabel}: ${category.title}`)}>{t(category.linkLabel)}<FeatureIcon name="arrow" /></a>
    </article>;
}

function OrbitArtwork() {
    return <svg className="fx-orbits" viewBox="0 0 1440 290" preserveAspectRatio="none" fill="none" aria-hidden="true">
        <g stroke="currentColor" strokeWidth="1">
            <ellipse cx="145" cy="170" rx="240" ry="52" transform="rotate(-24 145 170)" />
            <ellipse cx="108" cy="205" rx="234" ry="47" transform="rotate(-24 108 205)" />
            <ellipse cx="85" cy="239" rx="219" ry="41" transform="rotate(-24 85 239)" />
            <ellipse cx="1320" cy="97" rx="262" ry="76" transform="rotate(-18 1320 97)" />
            <ellipse cx="1334" cy="119" rx="260" ry="74" transform="rotate(-18 1334 119)" />
        </g>
        <g fill="currentColor"><path d="m76 30 6 15 16 6-16 6-6 15-6-15-16-6 16-6Z" /><path d="m410 229 5 13 14 5-14 5-5 13-5-13-14-5 14-5Z" /></g>
    </svg>;
}

export default function FeaturesIndexPage({ payload }) {
    const { copy, categories, signup, pricingUrl, trialPrice } = payload;
    return <div className="fx-page"><div className="fx-grid-motif" aria-hidden="true" /><div className="fx-container">
        <section className="fx-hero" aria-labelledby="fx-hero-title">
            <div className="fx-hero-copy">
                <Eyebrow>{t(copy.eyebrow)}</Eyebrow>
                <h1 id="fx-hero-title">{t(copy.hero.title)} <span>{t(copy.hero.highlight)}</span></h1>
                <p>{t(copy.hero.body)}</p>
                <div className="fx-actions"><TrialButton signup={signup} label={t(copy.trialLabel)} /><a className="fx-button fx-button-secondary" href={pricingUrl}>{t(copy.pricingLabel)}</a></div>
                <ul className="fx-trust">{copy.hero.notes.map(note => <li key={note}><Tick />{t(note)}</li>)}</ul>
            </div>
            <FeatureMenu categories={categories} signup={signup} copy={copy} trialPrice={trialPrice} />
        </section>

        <section className="fx-cards" aria-label={t(copy.featuresLabel)}>
            {categories.map((category, index) => <FeatureCard category={category} index={index} key={category.slug} />)}
        </section>

        <section className="fx-closing" id="trial" aria-labelledby="fx-closing-title">
            <OrbitArtwork />
            <div className="fx-closing-copy"><Eyebrow>{t(copy.closing.eyebrow)}</Eyebrow><h2 id="fx-closing-title">{t(copy.closing.title)} <span>{t(trialPrice)}.</span></h2><p>{t(trialPrice)} {t(copy.closing.body)}</p><TrialButton signup={signup} label={t(copy.trialLabel)} /></div>
            <Annotation className="fx-closing-note">{t(copy.closing.annotation)}</Annotation>
        </section>
    </div></div>;
}
