import { t } from '../marketing-i18n/translate';
import React from 'react';
import RegistrationWaitlistButton from '../registration-waitlist/RegistrationWaitlistButton';
import { Icon, Tile, Tick, Checklist, Note } from './BillingUi';
import { BillingDashboard, PaymentAccounts, RecoveryRules, MemberPayments, FrontDeskPayment, PaymentHistory } from './BillingPreviews';

const previews = { accounts: PaymentAccounts, recovery: RecoveryRules, 'self-service': MemberPayments, 'in-person': FrontDeskPayment, invoicing: PaymentHistory };

function BackgroundWaves() {
    return <div className="bp-waves" aria-hidden="true">{[0, 1, 2, 3].map(index => <svg key={index} viewBox="0 0 1600 750" preserveAspectRatio="none"><path className="bp-wave-wide" d="M-250 190C170-100 300 800 830 410S1390 40 1850 260" /><path className="bp-wave-soft" d="M-250 300C170 10 300 910 830 520S1390 150 1850 370" /><path className="bp-wave-line" d="M-250 155C170-135 300 765 830 375S1390 5 1850 225" /><path className="bp-wave-line" d="M-250 190C170-100 300 800 830 410S1390 40 1850 260" /></svg>)}</div>;
}

function Eyebrow({ children }) { return <span className="bp-eyebrow">{t(children)}</span>; }

function Actions({ signup, contactUrl, label }) {
    return <div className="bp-actions">{t(signup.open ? <a href={signup.url} className="bp-button">{t(label)}<Icon name="arrow" /></a> : <RegistrationWaitlistButton className="bp-button">{t(signup.closedMessage)}</RegistrationWaitlistButton>)}<a href={contactUrl} className="bp-button bp-button-secondary">{t("Book live demo")}</a></div>;
}

function BillingSection({ section, index, images }) {
    const Preview = previews[section.id];
    return <section id={section.id} className={`bp-section bp-section-${section.id}${index % 2 ? ' bp-section-reverse' : ''}`} aria-labelledby={`bp-${section.id}-title`}>
        <div className="bp-section-copy"><Eyebrow>{t(section.eyebrow)}</Eyebrow><h2 id={`bp-${section.id}-title`}>{t(section.title)}</h2><p>{t(section.body)}</p><Checklist items={section.bullets} /></div>
        <div className="bp-section-visual"><Preview memberImage={images.member} /></div>
        {t(section.note ? <Note>{t(section.note)}</Note> : null)}
    </section>;
}

export default function BillingAndPaymentsPage({ payload }) {
    const { copy, images, signup, contactUrl } = payload;
    return <div className="bp-page"><BackgroundWaves /><div className="bp-container">
        <section className="bp-hero" aria-labelledby="bp-hero-title"><div className="bp-hero-copy"><Eyebrow>{t(copy.hero.eyebrow)}</Eyebrow><h1 id="bp-hero-title">{t(copy.hero.title)}<span>{t(copy.hero.highlight)}</span></h1><p>{t(copy.hero.body)}</p><div id="start-trial"><Actions signup={signup} contactUrl={contactUrl} label={t(copy.hero.cta)} /></div><ul className="bp-trust">{copy.hero.notes.map(note => <li key={note}><Tick />{t(note)}</li>)}</ul></div><div className="bp-hero-visual"><BillingDashboard /><span className="bp-preview-caption">{t("Illustrative product previews")}</span><Note>{t(copy.hero.note)}</Note></div></section>

        <nav className="bp-shortcuts" aria-label={t(copy.featuresLabel)}>{copy.features.map((feature, index) => <a href={`#${feature.target}`} className="bp-shortcut" key={feature.title}><Tile name={['card', 'alert', 'lock', 'user', 'card', 'file'][index]} /><h2>{t(feature.title)}</h2><p>{t(feature.body)}</p></a>)}</nav>

        <div className="bp-sections">{copy.sections.map((section, index) => <BillingSection key={section.id} section={section} index={index} images={images} />)}</div>

        <section className="bp-benefits" aria-labelledby="bp-benefits-title"><header><h2 id="bp-benefits-title">{t(copy.benefits.titleLead ?? copy.benefits.title)}{t(copy.benefits.titleLead ? <> <span>{t(copy.benefits.highlight)}</span></> : null)}</h2><p>{t(copy.benefits.body)}</p></header><div className="bp-benefit-grid">{copy.benefits.items.map((benefit, index) => <article key={benefit.title}><Tile name={['layers', 'clock', 'lock', 'bars'][index]} /><div><h3>{t(benefit.title)}</h3><p>{t(benefit.body)}</p></div></article>)}</div></section>

        <section className="bp-workflow" aria-labelledby="bp-workflow-title"><header><Eyebrow>{t(copy.workflows.eyebrow)}</Eyebrow><h2 id="bp-workflow-title">{t(copy.workflows.title)}</h2></header><div className="bp-workflow-grid">{copy.workflows.items.map((item, index) => <article key={item.title}><span className="bp-step-number">{t(index + 1)}</span><h3>{t(item.title)}</h3><p>{t(item.body)}</p></article>)}</div></section>

        <section className="bp-closing" aria-labelledby="bp-closing-title"><Tile name="card" /><div><h2 id="bp-closing-title">{t(copy.closing.title)} <span>{t(copy.closing.highlight)}</span></h2><p>{t(copy.closing.body)}</p><Actions signup={signup} contactUrl={contactUrl} label={t(copy.hero.cta)} /></div></section>
    </div></div>;
}
