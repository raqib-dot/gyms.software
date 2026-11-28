import { t } from '../marketing-i18n/translate.js';
import React from 'react';
import {
    Building2,
    ChevronRight,
    Clock3,
    Handshake,
    LifeBuoy,
    Mail,
    MapPin,
    MessageSquare,
    Sparkles,
} from 'lucide-react';

/**
 * The four enquiry types, shown beside the form and again on the routing
 * cards. `topic` must match a value in App\Models\Enquiry::TOPICS.
 */
export const ENQUIRY_TYPES = [
    {
        topic: 'sales',
        icon: Sparkles,
        title: 'Sales enquiries',
        blurb: 'Talk to our team about your requirements',
    },
    {
        topic: 'product_support',
        icon: LifeBuoy,
        title: 'Product support',
        blurb: 'Get help with your account or setup',
    },
    {
        topic: 'partnerships',
        icon: Handshake,
        title: 'Partnerships',
        blurb: 'Interested in working together?',
    },
    {
        topic: 'general',
        icon: MessageSquare,
        title: 'General enquiries',
        blurb: 'Anything else? We are happy to help.',
    },
];

/**
 * The hero's right-hand column.
 *
 * The thread illustrates what actually happens after the form is sent - an
 * acknowledgement, then a reply by email. It is deliberately not a live-chat
 * window with a working composer: there is no chat service behind this page,
 * and a box you can type into would promise one.
 */
export function HeroPanel({ onPick }) {
    return (
        <div className="cp-hero-panel">
            <figure className="cp-thread" aria-label={t("An example email exchange with the team")}>
                <div className="cp-thread-head" aria-hidden="true">
                    <span className="cp-thread-avatar">
                        <Mail size={15} />
                    </span>
                    <span className="cp-thread-who">
                        <strong>{t("Your enquiry")}</strong>
                        <small>{t("Answered by email")}</small>
                    </span>
                </div>

                <div className="cp-thread-body" aria-hidden="true">
                    <div className="cp-bubble">
                        <p>{t("I’d like to know more about multi-site pricing for 5 locations.")}</p>
                        <time>10:24</time>
                    </div>

                    <div className="cp-bubble is-ours">
                        <p>{t("Happy to help. What are you running at the moment?")}</p>
                        <time>10:26</time>
                    </div>

                    <div className="cp-typing" role="presentation">
                        <span />
                        <span />
                        <span />
                    </div>
                </div>

                <figcaption className="cp-thread-foot">
                    <Clock3 size={13} aria-hidden="true" /> {t("Replies land in your inbox, usually within one business day.")} </figcaption>
            </figure>

            <ul className="cp-types">
                {ENQUIRY_TYPES.map(({ topic, icon: Icon, title, blurb }) => (
                    <li key={topic}>
                        <button type="button" className="cp-type" onClick={() => onPick(topic)}>
                            <span className="cp-type-icon" aria-hidden="true">
                                <Icon size={16} />
                            </span>
                            <span className="cp-type-text">
                                <strong>{t(title)}</strong>
                                <small>{t(blurb)}</small>
                            </span>
                            <ChevronRight size={16} className="cp-type-chevron" aria-hidden="true" />
                        </button>
                    </li>
                ))}
            </ul>
        </div>
    );
}

export function ContactDetails({ payload }) {
    const email = payload.contactEmail || '';
    const officeLines = payload.officeLines || [];
    const supportUrl = payload.urls?.support;

    return (
        <section className="cp-card cp-details-card">
            <span className="mk-eyebrow">{t("Our details")}</span>
            <h2 className="cp-card-title">{t("Contact information")}</h2>
            <p className="cp-card-lede">{t("Prefer to reach us directly? Here is how to get hold of the team.")}</p>

            <ul className="cp-detail-rows">
                {email !== '' && (
                    <li>
                        <span className="cp-detail-icon" aria-hidden="true">
                            <Mail size={17} />
                        </span>
                        <div>
                            <p className="cp-detail-label">{t("Email")}</p>
                            <a className="cp-detail-link" href={`mailto:${email}`}>
                                {email}
                            </a>
                        </div>
                    </li>
                )}

                <li>
                    <span className="cp-detail-icon" aria-hidden="true">
                        <Clock3 size={17} />
                    </span>
                    <div>
                        <p className="cp-detail-label">{t("Reply time")}</p>
                        <p className="cp-detail-value">{t("Usually within one business day")}</p>
                    </div>
                </li>

                {officeLines.length > 0 && (
                    <li>
                        <span className="cp-detail-icon" aria-hidden="true">
                            <MapPin size={17} />
                        </span>
                        <div>
                            <p className="cp-detail-label">{t("Office")}</p>
                            {officeLines.map((line) => (
                                <p className="cp-detail-value" key={line}>
                                    {t(line)}
                                </p>
                            ))}
                        </div>
                    </li>
                )}

                {supportUrl && (
                    <li>
                        <span className="cp-detail-icon" aria-hidden="true">
                            <Building2 size={17} />
                        </span>
                        <div>
                            <p className="cp-detail-label">{t("Already a customer?")}</p>
                            <a className="cp-detail-link" href={supportUrl}> {t("Sign in and use the support centre")} </a>
                            <p className="cp-detail-note">{t("It reaches us with your gym attached.")}</p>
                        </div>
                    </li>
                )}
            </ul>
        </section>
    );
}

/**
 * A drawn map, not an embedded one: an interactive map would mean a provider
 * key, a third-party script in the CSP and a request on every page view, and
 * there is no street address to pin anyway.
 */
export function LocationMap() {
    return (
        <div className="cp-map" role="img" aria-label={t("Illustration of a map of London, where the team is based")}>
            <svg viewBox="0 0 640 360" preserveAspectRatio="xMidYMid slice" focusable="false" aria-hidden="true">
                <g className="cp-map-roads">
                    <path d="M-20 96h680M-20 214h680M-20 300h680" />
                    <path d="M104-20v400M268-20v400M430-20v400M556-20v400" />
                    <path d="M-20 44 320 168 680 40M-20 330 214 214 470 300 680 236" />
                    <path d="M104 96 268 214M430 96 556 214" />
                </g>

                <g className="cp-map-lanes">
                    <path d="M-20 140h680M-20 262h680M170-20v400M348-20v400M496-20v400" />
                </g>

                <g className="cp-map-blocks">
                    <rect x="126" y="112" width="30" height="18" rx="3" />
                    <rect x="196" y="152" width="42" height="24" rx="3" />
                    <rect x="292" y="112" width="36" height="20" rx="3" />
                    <rect x="452" y="152" width="38" height="22" rx="3" />
                    <rect x="376" y="230" width="44" height="26" rx="3" />
                    <rect x="140" y="236" width="26" height="16" rx="3" />
                    <rect x="512" y="112" width="28" height="18" rx="3" />
                </g>

                <g className="cp-map-green">
                    <ellipse cx="212" cy="66" rx="54" ry="22" />
                    <ellipse cx="498" cy="326" rx="62" ry="24" />
                </g>

                <g className="cp-map-river">
                    <path d="M-20 196c90 34 176-18 268 4 96 22 168 62 272 34" />
                </g>

                <g className="cp-map-labels">
                    <text x="86" y="70">CAMDEN</text>
                    <text x="404" y="72">ISLINGTON</text>
                    <text x="70" y="186">NOTTING HILL</text>
                    <text x="196" y="252">KENSINGTON</text>
                    <text x="404" y="286">SOUTHWARK</text>
                    <text x="470" y="182">THE CITY</text>
                </g>
            </svg>

            <div className="cp-map-pin">
                <span className="cp-map-pin-dot" aria-hidden="true">
                    <MapPin size={14} />
                </span>
                <span className="cp-map-pin-text">
                    <strong>{t("London, UK")}</strong>
                    <small>gyms.software</small>
                </span>
            </div>
        </div>
    );
}
