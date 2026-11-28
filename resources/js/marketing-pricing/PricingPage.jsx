import React, { useState } from 'react';
import RegistrationWaitlistButton from '../registration-waitlist/RegistrationWaitlistButton';
import DashboardPreview from './DashboardPreview';
import Icon from './PricingIcon';
import usePricingCurrency from './usePricingCurrency';

function SignupButton({ payload, href = payload.urls.signup, className = '', children }) {
    return payload.signup.open
        ? <a className={`mp-button ${className}`} href={href}>{children ?? payload.copy.startTrial}<Icon name="arrow" /></a>
        : <RegistrationWaitlistButton className={`mp-waitlist ${className}`}>{payload.signup.closedMessage}</RegistrationWaitlistButton>;
}

function PlanCard({ plan, index, annual, onMonthly, payload }) {
    const { copy } = payload;
    const unavailable = annual && plan.annual === null && !plan.custom;
    const price = plan.custom ? copy.custom : `${plan.symbol}${annual ? plan.annual ?? plan.monthly : plan.monthly}`;
    return <article className={`mp-plan${plan.popular ? ' mp-plan-popular' : ''}`} aria-labelledby={`mp-plan-${plan.id}`}>
        {plan.popular ? <span className="mp-popular mk-label">{copy.popular}</span> : null}
        <div className="mp-plan-heading"><span className="mp-plan-icon"><Icon name={plan.popular ? 'crown' : index === 0 ? 'basic' : 'building'} /></span><div><h2 id={`mp-plan-${plan.id}`}>{plan.name}</h2><p>{plan.summary}</p></div></div>
        <div className="mp-price" aria-live="polite"><strong>{price}</strong>{!plan.custom ? <span>{annual && !unavailable ? copy.annualCadence : copy.monthlyCadence}</span> : null}</div>
        <ul className="mp-plan-features">{plan.bullets.map((bullet, i) => <li key={`${i}-${bullet}`}><Icon name="check" /><span>{bullet}</span></li>)}</ul>
        {plan.custom ? <a className="mp-button mp-button-outline" href={plan.signupUrl}>{copy.contact}<Icon name="arrow" /></a>
            : unavailable ? <button type="button" className="mp-button mp-button-outline" onClick={onMonthly}>{copy.viewMonthly}<Icon name="arrow" /></button>
                : <SignupButton payload={payload} href={plan.signupUrl} className={plan.popular ? '' : 'mp-button-outline'} />}
    </article>;
}

function FeatureValue({ value, copy }) {
    if (value === true) return <span className="mp-included" role="img" aria-label={copy.included}><Icon name="check" /></span>;
    if (value === false || value == null || value === '—') return <span className="mp-not-included" aria-label={copy.notIncluded}>–</span>;
    return <span>{value}</span>;
}

function Comparison({ payload }) {
    const { copy, plans, rows } = payload;
    return <section className="mp-panel mp-comparison" aria-labelledby="mp-comparison-title">
        <div className="mp-section-heading"><div><span className="mp-eyebrow mk-label">{copy.compareEyebrow}</span><h2 id="mp-comparison-title">{copy.compareHeading}</h2></div><p id="mp-comparison-hint">{copy.compareHint}</p></div>
        <div className="mp-table-scroll" role="region" aria-labelledby="mp-comparison-title" aria-describedby="mp-comparison-hint" tabIndex="0">
            <table className="mp-table mk-table"><thead><tr><th scope="col">{copy.feature}</th>{plans.map(plan => <th scope="col" key={plan.id} className={plan.popular ? 'mp-popular-column' : ''}><span>{plan.name}{plan.popular ? <Icon name="crown" /> : null}</span></th>)}</tr></thead>
                <tbody>{rows.map(row => <tr key={row.key} data-feature-row={row.row_id}><th scope="row">{row.label}</th>{plans.map(plan => <td key={plan.id} className={plan.popular ? 'mp-popular-column' : ''}><FeatureValue value={plan.features[row.key]} copy={copy} /></td>)}</tr>)}</tbody>
            </table>
        </div>
    </section>;
}

function Addons({ payload, annual }) {
    const { copy, addons } = payload;
    if (!addons || addons.length === 0) return null;
    return <section className="mp-panel mp-addons" id="addons" aria-labelledby="mp-addons-title">
        <div className="mp-section-heading"><div><span className="mp-eyebrow mk-label">{copy.addonsEyebrow}</span><h2 id="mp-addons-title">{copy.addonsHeading}</h2><p>{copy.addonsDescription}</p></div><a className="mp-contact-link" href={payload.urls.contact}>{copy.contact}<Icon name="arrow" /></a></div>
        <div className="mp-addon-grid">{addons.map((addon) => {
            const price = annual && addon.priceYearly ? addon.priceYearly : addon.price;
            return <article className={`mp-addon${addon.featured ? ' mp-addon-featured' : ''}`} key={addon.key || addon.title}>
                <div className="mp-addon-top"><span className="mp-addon-category mk-label">{addon.category}</span>{addon.badge ? <span className="mp-addon-badge mk-label">{addon.badge}</span> : null}</div>
                <h3 className="mp-addon-title">{addon.title}</h3>
                <div className="mp-addon-price" aria-live="polite"><strong>{price}</strong></div>
                <p className="mp-addon-copy">{addon.copy}</p>
                {addon.bullets && addon.bullets.length > 0 ? <ul className="mp-addon-bullets">{addon.bullets.map((bullet, i) => <li key={`${i}-${bullet}`}><Icon name="check" /><span>{bullet}</span></li>)}</ul> : null}
                {addon.note ? <p className="mp-addon-note">{addon.note}</p> : null}
                <a className="mp-button mp-button-outline mp-addon-cta" href={payload.urls.contact}>{addon.cta}<Icon name="arrow" /></a>
            </article>;
        })}</div>
    </section>;
}

function Faq({ payload }) {
    const { copy } = payload;
    return <section className="mp-panel mp-faq" id="faq" aria-labelledby="mp-faq-title">
        <div className="mp-section-heading"><div><span className="mp-eyebrow mk-label">{copy.faqEyebrow}</span><h2 id="mp-faq-title">{copy.faqHeading}</h2><p>{copy.faqDescription}</p></div><a className="mp-contact-link" href={payload.urls.contact}>{copy.contact}<Icon name="arrow" /></a></div>
        <div className="mp-faq-grid">{payload.faqs.map((faq, index) => <details className="mp-question mk-disclosure" key={index}><summary>{faq.q}<Icon name="plus" /></summary><p>{faq.a}</p></details>)}</div>
    </section>;
}

export default function PricingPage({ payload: initialPayload }) {
    const { payload, pendingCurrency, failed, changeCurrency } = usePricingCurrency(initialPayload);
    const [annual, setAnnual] = useState(false);
    const { copy } = payload;
    return <main className="mp-page">
        <div className="mp-ribbons" aria-hidden="true" />
        <section className="mp-hero mp-container" aria-labelledby="mp-hero-title">
            <div className="mp-hero-copy"><span className="mp-eyebrow mk-label">{copy.eyebrow}</span><h1 id="mp-hero-title">{copy.hero}</h1><p>{copy.description}</p><div className="mp-actions"><SignupButton payload={payload} /><a className="mp-button mp-button-white" href={payload.urls.contact}>{copy.contact}</a></div><ul className="mp-assurances">{copy.assurances.map(text => <li key={text}><span><Icon name="check" /></span>{text}</li>)}</ul></div>
            <DashboardPreview />
        </section>
        <div className="mp-container mp-content">
            <section className="mp-plans" aria-label={copy.eyebrow}>
                <div className="mp-plan-controls">
                    {payload.currencies.length > 1 ? <div className="mp-currencies"><span>{copy.pricesIn}</span><div role="group" aria-label={copy.currency} aria-busy={pendingCurrency !== null}>{payload.currencies.map(currency => <a href={currency.url} key={currency.code} aria-current={currency.selected ? 'true' : undefined} data-loading={pendingCurrency === currency.code ? 'true' : undefined} onClick={event => changeCurrency(event, currency)}>{currency.code}</a>)}</div></div> : null}
                    {failed ? <p className="mp-currency-error" role="alert">{copy.currencyError}</p> : null}
                    <div className="mp-billing-toggle" role="group" aria-label={`${copy.monthly} / ${copy.annual}`}><button type="button" aria-pressed={!annual} onClick={() => setAnnual(false)}>{copy.monthly}</button><button type="button" aria-pressed={annual} onClick={() => setAnnual(true)}>{copy.annual}{copy.saving ? <span className="mp-savings mk-label">{copy.saving}</span> : null}</button></div>
                </div>
                <div className="mp-plan-grid">{payload.plans.map((plan, index) => <PlanCard key={plan.id} plan={plan} index={index} annual={annual} onMonthly={() => setAnnual(false)} payload={payload} />)}</div>
            </section>
            <Comparison payload={payload} />
            <Addons payload={payload} annual={annual} />
            <Faq payload={payload} />
            <section className="mp-trial" id="trial" aria-labelledby="mp-trial-title"><div><span className="mp-eyebrow mk-label">{copy.trialEyebrow}</span><h2 id="mp-trial-title">{copy.trialHeading}</h2><p>{copy.trialDescription}</p></div><div className="mp-actions"><SignupButton payload={payload} className="mp-button-white" /><a className="mp-button mp-button-glass" href={payload.urls.features}>{copy.featuresLink}</a></div></section>
        </div>
    </main>;
}
