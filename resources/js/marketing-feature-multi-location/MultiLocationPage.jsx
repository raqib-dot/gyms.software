import { t } from '../marketing-i18n/translate';
import React from 'react';
import RegistrationWaitlistButton from '../registration-waitlist/RegistrationWaitlistButton';
import { Checklist, Icon, Tick, Tile } from './MultiLocationUi';
import { ConnectedLocations, LinkedLocations, LocationWebsites, MemberAccess, NetworkHero } from './LocationPreviews';
import { DataProtection, SystemMonitoring } from './OperationsPreviews';

const sectionPreviews = { linked: LinkedLocations, access: MemberAccess, branding: LocationWebsites, infrastructure: SystemMonitoring, guardrails: DataProtection };
const featureIcons = ['network', 'grid', 'globe', 'shield', 'bars', 'database'];

function Eyebrow({ children }) { return <span className="ml-eyebrow">{t(children)}</span>; }
function Actions({ signup, contactUrl, label }) {
    return <div className="ml-actions">{t(signup.open ? <a className="ml-button" href={signup.url}>{t(label)}<Icon name="arrow" /></a> : <RegistrationWaitlistButton className="ml-button">{t(signup.closedMessage)}</RegistrationWaitlistButton>)}<a className="ml-button ml-button-secondary" href={contactUrl}>{t("Book a demo")}</a></div>;
}

function FeatureSection({ section, index, images }) {
    const Preview = sectionPreviews[section.id];
    return <section className={`ml-section ml-section-${section.id}${index % 2 ? ' ml-section-reverse' : ''}`} id={section.id} aria-labelledby={`ml-${section.id}-title`}>
        <div className="ml-section-copy"><Eyebrow>{t(section.eyebrow)}</Eyebrow><h2 id={`ml-${section.id}-title`}>{t(section.title)}</h2><p>{t(section.body)}</p><Checklist items={section.bullets} /></div>
        <div className="ml-section-visual"><Preview images={images} /></div>
    </section>;
}

export default function MultiLocationPage({ payload }) {
    const { copy, images, signup, contactUrl } = payload;
    return <div className="ml-page" style={{ '--ml-location-photos': `url("${images.locations}")` }}><div className="ml-container">
        <section className="ml-hero" aria-labelledby="ml-hero-title"><div className="ml-hero-copy"><Eyebrow>{t(copy.hero.eyebrow)}</Eyebrow><h1 id="ml-hero-title">{t(copy.hero.title)}<span>{t(copy.hero.highlight)}</span></h1><p>{t(copy.hero.body)}</p><Actions signup={signup} contactUrl={contactUrl} label={t(copy.hero.cta)} /><ul className="ml-trust">{copy.hero.notes.map(note => <li key={note}><Tick />{t(note)}</li>)}</ul></div><div className="ml-hero-visual"><NetworkHero memberImage={images.member} /><span className="ml-preview-caption">{t("Illustrative product previews")}</span></div></section>

        <nav className="ml-shortcuts" aria-label={t(copy.featuresLabel)}>{copy.features.map((feature, index) => <a href={`#${feature.target}`} className="ml-shortcut" key={feature.title}><Tile name={featureIcons[index]} /><h2>{t(feature.title)}</h2><p>{t(feature.body)}</p></a>)}</nav>

        <div className="ml-sections">{copy.sections.map((section, index) => <FeatureSection section={section} index={index} images={images} key={section.id} />)}</div>

        <section className="ml-benefits" aria-labelledby="ml-benefits-title"><header><Eyebrow>{t(copy.benefits.eyebrow)}</Eyebrow><h2 id="ml-benefits-title">{t(copy.benefits.title)}</h2></header><div className="ml-benefits-grid">{copy.benefits.items.map((item, index) => <article key={item.title}><Tile name={['users', 'grid', 'settings', 'database'][index]} /><div><h3>{t(item.title)}</h3><p>{t(item.body)}</p></div></article>)}</div></section>

        <section className="ml-workflow" aria-labelledby="ml-workflow-title"><header><Eyebrow>{t(copy.workflows.eyebrow)}</Eyebrow><h2 id="ml-workflow-title">{t(copy.workflows.title)}</h2></header><div className="ml-steps">{copy.workflows.items.map((item, index) => <article key={item.title}><span>{t(index + 1)}</span><div><h3>{t(item.title)}</h3><p>{t(item.body)}</p></div></article>)}</div></section>

        <section className="ml-closing" id="start-trial" aria-labelledby="ml-closing-title"><div className="ml-closing-waves" aria-hidden="true"><svg viewBox="0 0 450 180" fill="none">{[0, 8, 16, 24, 32].map(offset => <path key={offset} d={`M-30 ${155+offset}C50 ${-55+offset} 200 ${255+offset} 284 ${96+offset}S424 ${76+offset} 480 ${25+offset}`} />)}</svg></div><div className="ml-closing-copy"><h2 id="ml-closing-title">{t(copy.closing.title)}<span>{t(copy.closing.highlight)}</span></h2><p>{t(copy.closing.body)}</p><Actions signup={signup} contactUrl={contactUrl} label={t(copy.hero.cta)} /></div><ConnectedLocations note={t(copy.closing.note)} /></section>
    </div></div>;
}
