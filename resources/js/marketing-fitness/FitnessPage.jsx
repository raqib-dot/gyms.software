import { t } from '../marketing-i18n/translate';
import React from 'react';
import RegistrationWaitlistButton from '../registration-waitlist/RegistrationWaitlistButton';
import { Check, Tile } from '../marketing-gyms/ProductPreviews';
import { Icon } from '../marketing-home/ProductPreviews';
import { FitnessDashboard, FitnessTimetable, FitnessBooking, FitnessMessages, FitnessPlans } from './ProductPreviews';

function Highlight({ title, highlight }) {
    if (!highlight || !title.endsWith(highlight)) return title;
    return <>{t(title.slice(0, -highlight.length))}<span className="fs-blue">{t(highlight)}</span></>;
}

function DemoLink({ href, children = 'Book live demo' }) {
    return <a className="ig-button" href={href}>{t(children)}<Icon name="arrow" /></a>;
}

function SectionHeading({ content, id }) {
    return <header className="ig-section-heading"><span className="ig-eyebrow">{t(content.eyebrow)}</span><h2 id={id}>{t(content.title)}</h2>{t(content.body ? <p>{t(content.body)}</p> : null)}</header>;
}

export default function FitnessPage({ payload }) {
    const { copy, signup, images, featuresUrl, contactUrl } = payload;
    const previews = {
        operations: <FitnessTimetable />,
        bookings: <FitnessBooking image={images.booking} />,
        engagement: <FitnessMessages image={images.engagement} />,
        payments: <FitnessPlans featuresUrl={featuresUrl} />,
    };

    return <div className="ig-page fs-page studio-page"><div className="ig-container">
        <section className="ig-hero" aria-labelledby="ig-hero-title">
            <div className="ig-hero-copy"><span className="ig-eyebrow">{t(copy.hero.eyebrow)}</span>
                <h1 id="ig-hero-title">{t(copy.hero.title)}{' '}<span>{t(copy.hero.highlight)}</span></h1>
                <p>{t(copy.hero.body)}</p>
                <div className="fs-actions"><DemoLink href={contactUrl} />{t(signup.open ? <a className="fs-secondary" href={signup.url}>{t(copy.hero.cta)}</a> : <RegistrationWaitlistButton>{t(signup.closedMessage)}</RegistrationWaitlistButton>)}</div>
                <ul className="ig-trust">{copy.hero.notes.map(note => <li key={note}><Check />{t(note)}</li>)}</ul>
            </div>
            <FitnessDashboard />
        </section>

        <nav className="ig-feature-grid" aria-label={t(copy.featuresLabel)}>{copy.features.map(feature => <a className="ig-feature" href={`#${feature.target}`} key={feature.title}><Tile name={feature.icon} /><h2>{t(feature.title)}</h2><p>{t(feature.body)}</p><Icon name="arrow" className="ig-feature-arrow" /></a>)}</nav>

        <div className="ig-sections">{copy.sections.map((section, index) => <section className={`ig-section fs-section-${section.id}${index % 2 === 1 ? ' ig-section-reverse' : ''}`} key={section.id} id={section.id} aria-labelledby={`${section.id}-title`}>
            <div className="ig-section-copy"><span className="ig-eyebrow">{t(section.eyebrow)}</span><h2 id={`${section.id}-title`}><Highlight title={t(section.title)} highlight={t(section.highlight)} /></h2><p>{t(section.body)}</p>
                <ul className="ig-checklist">{section.bullets.map(bullet => <li key={bullet}><Check />{t(bullet)}</li>)}</ul>
                <div className="fs-actions">{t(section.id === 'operations' ? <DemoLink href={contactUrl}>{t("Book demo")}</DemoLink> : null)}<a className="fs-secondary" href={`${featuresUrl}#${section.anchor}`}>{t(section.link)}{t(section.id !== 'operations' ? <Icon name="arrow" /> : null)}</a></div>
            </div>
            <div className="ig-section-visual">{t(previews[section.id])}</div>
        </section>)}</div>

        <section className="ig-benefits" aria-labelledby="ig-benefits-title"><SectionHeading content={copy.benefits} id="ig-benefits-title" /><div className="ig-benefit-grid">{copy.benefits.items.map(benefit => <article className="ig-benefit" key={benefit.title}><Tile name={benefit.icon} /><h3>{t(benefit.title)}</h3><p>{t(benefit.body)}</p></article>)}</div></section>

        <section className="ig-workflows" aria-labelledby="ig-workflows-title"><SectionHeading content={copy.workflows} id="ig-workflows-title" /><div className="ig-workflow-grid">{copy.workflows.items.map(workflow => <article className="ig-workflow" key={workflow.title}>
            <span className="fs-workflow-label"><Icon name={workflow.icon} />{t(workflow.time)}</span><h3>{t(workflow.title)}</h3><p>{t(workflow.body)}</p>
        </article>)}</div></section>

        <div className="fs-capabilities">{copy.capabilities.map(item => <div className="fs-capability" key={item.title}><Icon name={item.icon} /><div><strong>{t(item.title)}</strong><span>{t(item.body)}</span></div></div>)}</div>

        <section className="ig-closing fs-closing" aria-labelledby="ig-closing-title">
            <img className="fs-closing-photo" src={images.closing} alt={t("Members training together in a group fitness class")} width="1536" height="1024" loading="lazy" decoding="async" />
            <div className="ig-closing-copy"><h2 id="ig-closing-title">{t(copy.closing.title)}{' '}<span>{t(copy.closing.highlight)}</span></h2><p>{t(copy.closing.body)}</p><div className="fs-actions"><DemoLink href={contactUrl} /><a className="fs-secondary" href={contactUrl}>{t("Talk to sales")}</a></div></div>
        </section>
    </div></div>;
}
