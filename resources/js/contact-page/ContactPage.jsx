import { t } from '../marketing-i18n/translate.js';
import React, { useCallback, useState } from 'react';
import { ArrowRight, Check, FileText, Handshake, Headphones, Mail, MessageSquare } from 'lucide-react';
import ContactForm from './ContactForm';
import { ContactDetails, HeroPanel, LocationMap } from './panels';

const ASSURANCES = ['Real people', 'One business day', 'Straight answers'];

export default function ContactPage({ payload }) {
    const [presetTopic, setPresetTopic] = useState('');
    const [presetNonce, setPresetNonce] = useState(0);
    const urls = payload.urls || {};
    const email = payload.contactEmail || '';

    const jumpToForm = useCallback((topic) => {
        if (topic) {
            setPresetTopic(topic);
            setPresetNonce((count) => count + 1);
        }

        document.getElementById('contact-form')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }, []);

    // Every card goes somewhere that works: the form, a real mailbox, or the
    // sign-in behind which the support centre lives.
    const channels = [
        {
            key: 'message',
            icon: MessageSquare,
            title: 'Send us a message',
            body: 'Tell us what you need and we will reply, usually within one business day.',
            action: 'Go to the form',
            onClick: () => jumpToForm(''),
        },
        {
            key: 'email',
            icon: Mail,
            title: 'Email us',
            body: 'Prefer email? Write to us directly and we will pick it up.',
            action: email !== '' ? email : 'Email the team',
            href: email !== '' ? `mailto:${email}` : undefined,
        },
        {
            key: 'support',
            icon: Headphones,
            title: 'Support',
            body: 'Already a customer? Get help with your account, setup or something that is not working.',
            action: 'Sign in to support',
            href: urls.support,
        },
        {
            key: 'partnerships',
            icon: Handshake,
            title: 'Partnerships',
            body: 'Interested in integrations or reselling gyms.software?',
            action: 'Partner with us',
            onClick: () => jumpToForm('partnerships'),
        },
    ];

    return (
        <div className="contact-page">
            <section className="mk-section cp-hero">
                <div className="mk-container">
                    <div className="cp-hero-grid">
                        <div className="cp-hero-copy">
                            <span className="mk-eyebrow">{t("Contact us")}</span>
                            <h1 className="mk-h1 cp-hero-title"> {t("We’re here")} <span className="mk-gradient">{t("to help.")}</span>
                            </h1>
                            <p className="mk-lede"> {t("Have a question, need support, or want to discuss how gyms.software fits your gym? Our team is ready to help.")} </p>
                            <ul className="cp-assurances">
                                {ASSURANCES.map((item) => (
                                    <li key={item}>
                                        <span className="cp-assurance-tick" aria-hidden="true">
                                            <Check size={12} strokeWidth={3} />
                                        </span>
                                        {t(item)}
                                    </li>
                                ))}
                            </ul>
                        </div>

                        <HeroPanel onPick={jumpToForm} />
                    </div>
                </div>
            </section>

            <section className="mk-section cp-channels-section">
                <div className="mk-container">
                    <div className="cp-channels">
                        {channels.map(({ key, icon: Icon, title, body, action, href, onClick }) => (
                            <article className="cp-channel" key={key}>
                                <span className="cp-channel-icon" aria-hidden="true">
                                    <Icon size={19} />
                                </span>
                                <h2>{t(title)}</h2>
                                <p>{t(body)}</p>
                                {href ? (
                                    <a className="cp-channel-link" href={href}>
                                        {t(action)}
                                        <ArrowRight size={15} aria-hidden="true" />
                                    </a>
                                ) : (
                                    <button type="button" className="cp-channel-link" onClick={onClick}>
                                        {t(action)}
                                        <ArrowRight size={15} aria-hidden="true" />
                                    </button>
                                )}
                            </article>
                        ))}
                    </div>
                </div>
            </section>

            <section className="mk-section cp-main-section" id="contact-form">
                <div className="mk-container">
                    <div className="cp-main-grid">
                        <ContactForm payload={payload} presetTopic={presetTopic} presetNonce={presetNonce} />
                        <ContactDetails payload={payload} />
                    </div>
                </div>
            </section>

            <section className="mk-section cp-location-section">
                <div className="mk-container">
                    <div className="cp-location">
                        <div className="cp-location-copy">
                            <span className="mk-eyebrow">{t("Our location")}</span>
                            <h2 className="mk-h2 cp-location-title"> {t("Based in the UK. Supporting gyms")} <span className="mk-gradient">{t("everywhere.")}</span>
                            </h2>
                            <p className="mk-lede"> {t("We are a UK-based team working with gyms around the world. Whether you are nearby or across the globe, we are here to help.")} </p>
                        </div>

                        <LocationMap />
                    </div>
                </div>
            </section>

            <section className="mk-section cp-help-section">
                <div className="mk-container">
                    <div className="cp-help">
                        <span className="cp-help-icon" aria-hidden="true">
                            <FileText size={20} />
                        </span>
                        <div className="cp-help-copy">
                            <span className="mk-eyebrow">{t("Prefer to look first?")}</span>
                            <h2>{t("See how the platform works")}</h2>
                            <p>{t("Walkthroughs, pricing and honest ways to size up gyms.software before you talk to us.")}</p>
                        </div>
                        <a className="mk-btn mk-btn-secondary" href={urls.resources || '#contact-form'}> {t("Explore the platform")} <ArrowRight size={16} aria-hidden="true" />
                        </a>
                    </div>
                </div>
            </section>
        </div>
    );
}
