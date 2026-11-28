import { t } from '../marketing-i18n/translate';
import React from 'react';
import RegistrationWaitlistButton from '../registration-waitlist/RegistrationWaitlistButton';
import { Icon } from '../marketing-home/ProductPreviews';
import { Check, Tile } from '../marketing-gyms/ProductPreviews';
import { MartialArtsBooking, MartialArtsDashboard, MartialArtsMessages, MartialArtsPlans, MartialArtsTimetable } from './ProductPreviews';

function Highlight({ title, highlight }) {
    if (!highlight || !title.endsWith(highlight)) return title;
    return <>{t(title.slice(0, -highlight.length))}<span className="bx-blue">{t(highlight)}</span></>;
}

function DemoLink({ href, children = 'Book live demo' }) {
    return <a className="ig-button" href={href}>{t(children)}<Icon name="arrow" /></a>;
}

function SectionHeading({ content, id }) {
    return <header className="ig-section-heading">
        <span className="ig-eyebrow">{t(content.eyebrow)}</span>
        <h2 id={id}>{t(content.title)}</h2>
        {t(content.body ? <p>{t(content.body)}</p> : null)}
    </header>;
}

export default function MartialArtsPage({ payload }) {
    const { copy, signup, images, featuresUrl, contactUrl } = payload;
    const previews = {
        operations: <MartialArtsTimetable />,
        bookings: <MartialArtsBooking image={images.booking} />,
        engagement: <MartialArtsMessages image={images.engagement} />,
        payments: <MartialArtsPlans featuresUrl={featuresUrl} />,
    };

    return <div className="ig-page bx-page ma-page studio-page"><div className="ig-container">
        <section className="ig-hero" aria-labelledby="ig-hero-title">
            <div className="ig-hero-copy">
                <span className="ig-eyebrow">{t(copy.hero.eyebrow)}</span>
                <h1 id="ig-hero-title">{t(copy.hero.title)}{' '}<span>{t(copy.hero.highlight)}</span></h1>
                <p>{t(copy.hero.body)}</p>
                <div className="bx-actions" id="start-trial">
                    <DemoLink href={contactUrl} />
                    {t(signup.open
                        ? <a className="bx-secondary" href={signup.url}>{t(copy.hero.cta)}</a>
                        : <RegistrationWaitlistButton>{t(signup.closedMessage)}</RegistrationWaitlistButton>)}
                </div>
                <ul className="ig-trust">{copy.hero.notes.map(note => <li key={note}><Check />{t(note)}</li>)}</ul>
            </div>
            <MartialArtsDashboard featuresUrl={featuresUrl} />
        </section>

        <nav className="ig-feature-grid" aria-label={t(copy.featuresLabel)}>
            {copy.features.map(feature => <a className="ig-feature" href={`#${feature.target}`} key={feature.title}>
                <Tile name={feature.icon} /><h2>{t(feature.title)}</h2><p>{t(feature.body)}</p>
            </a>)}
        </nav>

        <div className="ig-sections">{copy.sections.map((section, index) => <section
            className={`ig-section bx-section-${section.id}${index % 2 === 1 ? ' ig-section-reverse' : ''}`}
            key={section.id} id={section.id} aria-labelledby={`${section.id}-title`}>
            <div className="ig-section-copy">
                <span className="ig-eyebrow">{t(section.eyebrow)}</span>
                <h2 id={`${section.id}-title`}><Highlight title={t(section.title)} highlight={t(section.highlight)} /></h2>
                <p>{t(section.body)}</p>
                <ul className="ig-checklist">{section.bullets.map(bullet => <li key={bullet}><Check />{t(bullet)}</li>)}</ul>
                <div className="bx-actions">
                    {t(section.id === 'operations' ? <DemoLink href={contactUrl}>{t("Book demo")}</DemoLink> : null)}
                    <a className="bx-secondary" href={`${featuresUrl}#${section.anchor}`}>{t(section.link)}{t(section.id !== 'operations' ? <Icon name="arrow" /> : null)}</a>
                </div>
            </div>
            <div className="ig-section-visual">{t(previews[section.id])}</div>
        </section>)}</div>

        <section className="ig-benefits" aria-labelledby="ig-benefits-title">
            <SectionHeading content={copy.benefits} id="ig-benefits-title" />
            <div className="ig-benefit-grid">{copy.benefits.items.map(benefit => <article className="ig-benefit" key={benefit.title}>
                <Tile name={benefit.icon} /><h3>{t(benefit.title)}</h3><p>{t(benefit.body)}</p>
            </article>)}</div>
        </section>

        <section className="bx-stories" aria-labelledby="bx-stories-title">
            <SectionHeading content={copy.workflows} id="bx-stories-title" />
            <div className="bx-story-grid">{copy.stories.map(story => <figure className="bx-story" key={story.name}>
                <div className="bx-stars" aria-label={t("5 out of 5 stars")}>★★★★★</div>
                <blockquote>“{t(story.quote)}”</blockquote>
                <figcaption><span className="bx-story-avatar" aria-hidden="true">{t(story.initials)}</span><span><strong>{t(story.name)}</strong><small>{t(story.role)}</small></span></figcaption>
            </figure>)}</div>
            <div className="bx-metrics">{copy.metrics.map(metric => <div className="bx-metric" key={metric.label}>
                <Icon name={metric.icon} /><div><strong>{t(metric.value)}</strong><span>{t(metric.label)}</span></div>
            </div>)}</div>
            <p className="bx-example-note">{t("Illustrative academy stories and results.")}</p>
        </section>

        <section className="ig-closing bx-closing" aria-labelledby="ig-closing-title">
            <img className="bx-closing-photo" src={images.closing} alt={t("A martial artist training in a bright modern dojo")} width="1916" height="821" loading="lazy" decoding="async" />
            <div className="ig-closing-copy">
                <h2 id="ig-closing-title">{t(copy.closing.title)}{' '}<span>{t(copy.closing.highlight)}</span></h2>
                <p>{t(copy.closing.body)}</p>
                <div className="bx-actions"><DemoLink href={contactUrl} /><a className="bx-secondary" href={contactUrl}>{t("Talk to sales")}</a></div>
            </div>
        </section>
    </div></div>;
}
