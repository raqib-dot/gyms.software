import React, { useState } from 'react';
import { t } from '../marketing-i18n/translate';
import WaitlistButton from '../registration-waitlist/RegistrationWaitlistButton';
import { AccessPreview, BillingPreview, ClassesPreview, DashboardPreview, Icon, IconTile, MarketingPreview, MembersPreview, OwnerPreview } from './ProductPreviews';

const benefits = [
    ['box', 'Everything in one system', 'Member records, door access, payments, timetables, campaigns and reports run from one login. No stitching four products together to see how the gym is doing.'],
    ['finger', 'Verified entry', 'Members sign in by PIN, QR, fingerprint or RFID, and every entry takes a photo. A member whose payment failed is stopped at the door, not found weeks later.'],
    ['screen', 'Custom branded mobile app', 'Your gym’s own app on iOS and Android — your name, your logo. Members book classes, pay invoices and check in from it.'],
    ['globe', 'Bring your own domain', 'Your gym’s website on the domain you already own. New members sign up and enquiries come in, straight into your dashboard.'],
];

const modules = [
    { icon: 'chart', title: 'Owner Dashboard', description: 'See check-ins, revenue, renewals and staff activity without opening five reports.', preview: OwnerPreview },
    { icon: 'users', title: 'Member CRM & Leads', description: 'One profile holds the lead history, the signup agreement, the payment trail and every visit captured at the turnstile.', preview: MembersPreview },
    { icon: 'shield', title: 'Access Control & Photo Verification', description: 'Members sign in by PIN, QR, fingerprint or RFID at the turnstile. Every entry captures a photo so owners can spot a shared membership before the renewal pays out.', preview: AccessPreview },
    { icon: 'card', title: 'Billing & Direct Debit', description: 'Collect recurring fees, track failed payments and keep invoices tied to each member.', preview: BillingPreview },
    { icon: 'calendar', title: 'Classes & Scheduling', description: 'Recurring timetables, waitlists and member self-booking from the web or the branded app. Instructor pay updates from attendance automatically.', preview: ClassesPreview },
    { icon: 'send', title: 'Email & SMS Marketing', description: "Run campaigns, automated win-backs and manage eMail's from the same dashboard your front desk uses.", preview: MarketingPreview },
];

const operatorFeatures = [
    ['target', 'Turnstile sign-in with photo', 'PIN, QR, fingerprint or RFID. Every entry captures a photo so you can see if the member is the same individual signing in again.'],
    ['users', 'Self-service kiosk', 'New members register, returning members sign in, view class timetables, then members can add on — no app, no staff desk.'],
    ['card', 'Stripe + GoCardless billing', 'Card sales go through Stripe. UK and EU direct debits through GoCardless, so all payments arrive in one place. Every charge shows up on the member’s profile.'],
    ['box', 'Branded member app + website', 'Members book classes, pay invoices, manage their membership and check-ins — from your branded iOS/Android app and a website on your own domain.'],
];

function Eyebrow({ children }) {
    return <span className="hp-eyebrow"><span />{children}</span>;
}

function Pricing({ payload }) {
    const [billingPeriod, setBillingPeriod] = useState('monthly');
    const isYearly = billingPeriod === 'yearly';
    if (!payload.packages.length) return null;
    const savings = payload.packages.map(plan => plan.yearly?.savingsPercent ?? 0);
    const maxSaving = Math.max(...savings);
    const savingLabel = maxSaving > 0 ? t(savings.every(saving => saving === maxSaving) ? 'Save :percent%' : 'Save up to :percent%', { percent: maxSaving }) : '';

    return <section className="hp-pricing hp-container" id="pricing-preview" aria-labelledby="hp-pricing-title">
        <div className="hp-section-heading"><Eyebrow>{t("Plans & pricing")}</Eyebrow><h2 id="hp-pricing-title"><span className="hp-gradient">{t("A plan for the gym you run.")}</span></h2><p>{t("Find the right fit for your members, locations and team. ")}<a href={payload.urls.pricing}>{t("Compare all plans and features →")}</a></p></div>
        <fieldset className="hp-billing-toggle">
            <legend className="sr-only">{t("Billing period")}</legend>
            <label><input className="sr-only" type="radio" name="hp-billing-period" value="monthly" checked={!isYearly} onChange={() => setBillingPeriod('monthly')} /><span>{t("Monthly")}</span></label>
            <label><input className="sr-only" type="radio" name="hp-billing-period" value="yearly" checked={isYearly} onChange={() => setBillingPeriod('yearly')} /><span>{t("Yearly ")}{savingLabel ? <span className="hp-saving-badge">{savingLabel}</span> : null}</span></label>
        </fieldset>
        <p className="sr-only" role="status">{t(isYearly ? 'Showing yearly plans, billed annually.' : 'Showing monthly plans, billed monthly.')}</p>
        <div className="hp-pricing-grid">{payload.packages.map((plan, index) => {
            const yearlyUnavailable = isYearly && !plan.yearly;
            const price = (isYearly ? plan.yearly?.price : plan.price) ?? '';
            const priceLabel = isYearly ? plan.yearly?.priceLabel : plan.priceLabel;
            const billingNote = yearlyUnavailable ? t('Yearly billing is not available.') : isYearly
                ? t(plan.yearly.savingsPercent > 0 ? ':total billed yearly · Save :percent%' : ':total billed yearly', { total: plan.yearly.totalLabel, percent: plan.yearly.savingsPercent })
                : t('Billed monthly');
            return <article className={`hp-plan${plan.featured ? ' hp-plan-featured' : ''}`} key={plan.id}>
                {plan.featured ? <div className="hp-popular">{t("Most popular")}</div> : null}
                <div className="hp-plan-heading"><IconTile name={['users', 'bars', 'box'][index % 3]} /><div><h3>{plan.name}</h3><p>{plan.description}</p></div></div>
                {yearlyUnavailable ? <div className="hp-price hp-price-unavailable">{t("Not available")}</div> : <div className={`hp-price${price.length > 6 ? ' hp-price-compact' : ''}`} aria-label={t(isYearly ? ':price per month, billed yearly' : ':price per month', { price: priceLabel })}><span className="hp-price-amount"><span className="hp-currency">{plan.symbol}</span>{price}</span><small>{t("/month")}</small></div>}
                <p className="hp-billing-note">{billingNote}</p>
                {yearlyUnavailable
                    ? <button type="button" className="hp-plan-cta" onClick={() => setBillingPeriod('monthly')}>{t("View monthly plan")}</button>
                    : payload.signup.open
                        ? <a className="hp-plan-cta" href={plan.signupUrl}>{plan.ctaLabel}</a>
                        : <WaitlistButton className="hp-plan-waitlist">{payload.signup.closedMessage}</WaitlistButton>}
                <h4>{t("Feature breakdown")}</h4><dl>{plan.features.map((feature, featureIndex) => <div key={feature.label}><dt><Icon name={['users', 'pin', 'calendar', 'screen', 'bars'][featureIndex]} />{feature.label}</dt><dd>{feature.value}</dd></div>)}</dl>
            </article>;
        })}</div>
        <div className="hp-assurances">{[['shield', 'Secure and reliable'], ['headset', 'Dedicated support'], ['bolt', 'Built for growth']].map(([icon, title]) => <span key={title}><Icon name={icon} />{t(title)}</span>)}</div>
    </section>;
}

function Footer({ payload }) {
    const { urls } = payload;
    return <footer className="mk-footer"><div className="mk-container">
        <div className="mk-footer-grid">
            <div className="mk-footer-brand"><a href={urls.home} aria-label={t("Gyms Software home")}><img src={payload.images.logoWhite} alt="Gyms Software" loading="lazy" data-logo-variant="white" /><img src={payload.images.logo} alt="Gyms Software" loading="lazy" data-logo-variant="black" /></a><p className="mk-footer-tagline">{t("All-in-one gym management software.")}</p></div>
            {payload.footerGroups.map(({ title, links }) => <div className="mk-footer-col" key={title}>
                <h4>{t(title)}</h4>
                <ul>{links.map(({ label, href }) => <li key={label}><a href={href}>{t(label)}</a></li>)}</ul>
            </div>)}
        </div>
        <div className="mk-footer-bottom">
            <span>© {payload.year} Gyms Software</span>
            <span>{t("All rights reserved.")}</span>
        </div>
    </div></footer>;
}

export default function HomePage({ payload }) {
    return <div className="hp-home">
        <main>
            <section className="hp-hero hp-container" aria-labelledby="hp-hero-title">
                <div className="hp-hero-grid"><div className="hp-hero-copy"><span className="hp-hero-eyebrow">{t("All-in-one gym management software")}</span><h1 id="hp-hero-title">{payload.hero.title}<br /><span>{payload.hero.highlight}</span></h1><p>{t("All the tools you need to manage members, take payments, schedule classes and grow your gym — in one connected platform.")}</p><div className="hp-actions"><WaitlistButton /></div></div><DashboardPreview imageUrl={payload.images.dashboard} /></div>
            </section>

            <section className="hp-outcomes hp-container" id="quick-wins" aria-label={t("Quick wins")}>
                <div className="hp-benefits">
                    {benefits.map(([icon, title, description], index) => <article className="hp-benefit" key={title}>
                        <div className="hp-benefit-top"><IconTile name={icon} /><h2>{t(title)}</h2><span className="hp-benefit-number" aria-hidden="true">0{index + 1}</span></div>
                        <p>{t(description)}</p>
                    </article>)}
                </div>
            </section>

            <section className="hp-platform hp-container" id="platform" aria-labelledby="hp-platform-title">
                <div className="hp-section-heading">
                    <Eyebrow>{t("One operating system")}</Eyebrow>
                    <h2 id="hp-platform-title">{t('Every part of your gym.')}<br /><span className="hp-blue">{t('One connected platform.')}</span></h2>
                    <p>{t('Member management, access control, billing, classes, marketing and reports — all working together.')}</p>
                </div>
                <div className="hp-feature-grid">{modules.map(({ icon, title, description, preview: Preview }) => <article className="hp-feature-card" key={icon}><div className="hp-feature-heading"><IconTile name={icon} /><div><h3><a href={payload.urls.features}>{t(title)}<Icon name="arrow" /></a></h3><p>{t(description)}</p></div></div><div className="hp-feature-preview"><Preview /></div></article>)}</div>
            </section>

            <section className="hp-operators" aria-labelledby="hp-operators-title"><div className="hp-container hp-operator-grid"><div className="hp-operator-photo"><img src={payload.images.owner} alt={t("A personal trainer coaching a gym member through a resistance exercise")} width="4240" height="2832" loading="lazy" decoding="async" /><div className="hp-checkin-overlay"><div><span><Icon name="users" /></span><p>{t("Today")}<strong>386</strong></p></div><strong>{t("check-ins")}</strong><small>{t("Peak hour: 6–8pm")}</small></div></div><div className="hp-operator-copy"><Eyebrow>{t("Built for gym operators")}</Eyebrow><h2 id="hp-operators-title">{t("Built to handle sign-in, sign-up, payments and member self-service.")}</h2><div className="hp-operator-features">{operatorFeatures.map(([icon, title, description]) => <div key={title}><IconTile name={icon} /><div><h3>{t(title)}</h3><p>{t(description)}</p></div></div>)}</div></div></div></section>

            <Pricing payload={payload} />

            <section className="hp-integrations hp-container" aria-label={t("Connected integrations")}><p>{t('Connect payments, email, messaging and access tools — all on the same platform.')}</p><div>{payload.partners.map(partner => <img key={partner.name} src={partner.src} alt={partner.name} width="120" height="42" loading="lazy" decoding="async" />)}</div></section>

            <section className="hp-trial hp-container" id="trial" aria-labelledby="hp-trial-title"><div className="hp-trial-card"><h2 id="hp-trial-title"><span className="hp-blue">{t("Try the full platform for two weeks.")}</span></h2><p>{t("Plug in turnstile sign-in, billing, classes, marketing and the branded member app.")}<br />{payload.trialDescription}</p><div className="hp-actions"><WaitlistButton /><a className="hp-button hp-button-white" href={payload.urls.contact}>{t("Book live demo")}</a></div></div></section>
        </main>
        <Footer payload={payload} />
    </div>;
}
