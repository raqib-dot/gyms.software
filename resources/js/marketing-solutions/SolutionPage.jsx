import { t } from '../marketing-i18n/translate';
import React from 'react';
import RegistrationWaitlistButton from '../registration-waitlist/RegistrationWaitlistButton';
import { Icon } from '../marketing-home/ProductPreviews';
import { Check, Tile } from '../marketing-gyms/ProductPreviews';

// While sign-ups are closed the button carries the closed message and opens
// the registration waitlist form (resources/js/app.js).
function SignupAction({ signup, label }) {
    return <div className="ig-signup" id="start-trial">
        {t(signup.open
            ? <a className="ig-button" href={signup.url}>{t(label)}<Icon name="arrow" /></a>
            : <RegistrationWaitlistButton>{t(signup.closedMessage)}</RegistrationWaitlistButton>)}
    </div>;
}

function SectionHeading({ content, id }) {
    return <header className="ig-section-heading"><span className="ig-eyebrow">{t(content.eyebrow)}</span><h2 id={id}>{t(content.title)}</h2>{t(content.body ? <p>{t(content.body)}</p> : null)}</header>;
}

function ProductSection({ section, featuresUrl, children, reverse }) {
    return <section className={`ig-section${reverse ? ' ig-section-reverse' : ''}`} id={section.id} aria-labelledby={`${section.id}-title`}>
        <div className="ig-section-copy"><span className="ig-eyebrow">{t(section.eyebrow)}</span><h2 id={`${section.id}-title`}>{t(section.title)}</h2><p>{t(section.body)}</p><ul className="ig-checklist">{section.bullets.map(bullet => <li key={bullet}><Check />{t(bullet)}</li>)}</ul><a className="ig-text-link" href={`${featuresUrl}#${section.anchor}`}>{t(section.link)}<Icon name="arrow" /></a></div>
        <div className="ig-section-visual">{t(children)}</div>
    </section>;
}

export default function SolutionPage({ payload, heroVisual, previews, pageClass = '', closingVisual }) {
    const { copy, signup, featuresUrl } = payload;

    return <div className={`ig-page ${pageClass}`}><div className="ig-container">
        <section className="ig-hero" aria-labelledby="ig-hero-title"><div className="ig-hero-copy"><span className="ig-eyebrow">{t(copy.hero.eyebrow)}</span><h1 id="ig-hero-title">{t(copy.hero.title)}{' '}<span>{t(copy.hero.highlight)}</span></h1><p>{t(copy.hero.body)}</p><SignupAction signup={signup} label={t(copy.hero.cta)} /><ul className="ig-trust">{copy.hero.notes.map(note => <li key={note}><Check />{t(note)}</li>)}</ul></div>{t(heroVisual)}</section>
        <nav className="ig-feature-grid" aria-label={t(copy.featuresLabel)}>{copy.features.map(feature => <a className="ig-feature" href={`#${feature.target}`} key={feature.title}><Tile name={feature.icon} /><h2>{t(feature.title)}</h2><p>{t(feature.body)}</p><Icon name="arrow" className="ig-feature-arrow" /></a>)}</nav>
        <div className="ig-sections">{copy.sections.map((section, index) => <ProductSection key={section.id} section={section} featuresUrl={featuresUrl} reverse={index % 2 === 1}>{t(previews[section.id])}</ProductSection>)}</div>
        <section className="ig-benefits" aria-labelledby="ig-benefits-title"><SectionHeading content={copy.benefits} id="ig-benefits-title" /><div className="ig-benefit-grid">{copy.benefits.items.map(benefit => <article className="ig-benefit" key={benefit.title}><Tile name={benefit.icon} /><h3>{t(benefit.title)}</h3><p>{t(benefit.body)}</p></article>)}</div></section>
        <section className="ig-workflows" aria-labelledby="ig-workflows-title"><SectionHeading content={copy.workflows} id="ig-workflows-title" /><div className="ig-workflow-grid">{copy.workflows.items.map((workflow, index) => <article className="ig-workflow" key={workflow.title}><div className="ig-workflow-top"><Tile name={workflow.icon} /><span>0{t(index + 1)}</span></div><span className="ig-workflow-time">{t(workflow.time)}</span><h3>{t(workflow.title)}</h3><p>{t(workflow.body)}</p></article>)}</div></section>
        <section className={`ig-closing${closingVisual ? ' ig-closing-with-visual' : ''}`} aria-labelledby="ig-closing-title">
            <div className="ig-closing-copy"><span className="ig-closing-mark" aria-hidden="true"><Icon name="users" /></span><h2 id="ig-closing-title">{t(copy.closing.title)}{' '}<span>{t(copy.closing.highlight)}</span></h2><p>{t(copy.closing.body)}</p><span className="ig-closing-signature">{t(copy.closing.signature)}</span></div>
            {t(closingVisual ? <div className="ig-closing-media">{t(closingVisual)}</div> : null)}
        </section>
    </div></div>;
}
