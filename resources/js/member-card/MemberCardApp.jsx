import React, { useCallback, useEffect, useRef, useState } from 'react';
import Sidebar from '../member-dashboard/components/Sidebar';
import Topbar from '../member-dashboard/components/Topbar';
import Icon from '../member-dashboard/icons';
import downloadCardPng from './downloadCard';

function PanelTitle({ icon, children }) {
    return (
        <h2 className="mpd-card-title">
            <span className="mpd-card-title-icon"><Icon name={icon} size={16} /></span>
            {children}
        </h2>
    );
}

function QrFrame({ svg, t }) {
    return (
        <div className="mpc-qr-frame">
            {svg
                ? <span dangerouslySetInnerHTML={{ __html: svg }} style={{ display: 'contents' }} />
                : <span className="mpd-qr-fallback">{t.qr_unavailable}</span>}
        </div>
    );
}

function MembershipCard({ card, t }) {
    return (
        <div className="mpc-card" data-testid="member-card">
            <div className="mpc-card-brand">
                <span className="mpc-card-brand-mark">
                    {card.gym_logo_url
                        ? <img src={card.gym_logo_url} alt="" />
                        : <Icon name="dumbbell" size={22} />}
                </span>
                <span className="mpc-card-gym">{card.gym_name}</span>
            </div>

            <div className="mpc-card-body">
                <div className="mpc-card-details">
                    <h3 className="mpc-card-name">{card.member_name}</h3>
                    {card.member_number !== '' && (
                        <div className="mpc-card-field">
                            <span>{t.member_id}</span>
                            <strong data-testid="member-card-number">{card.member_number}</strong>
                        </div>
                    )}
                    {card.plan_name !== '' && (
                        <div className="mpc-card-field">
                            <span>{t.plan}</span>
                            <strong>{card.plan_name}</strong>
                        </div>
                    )}
                    <div className="mpc-card-field">
                        <span>{t.status}</span>
                        <span className={`mpd-pill ${card.active ? 'is-active' : 'is-inactive'}`}>{card.status_label}</span>
                    </div>
                </div>

                <QrFrame svg={card.qr_svg} t={t} />
            </div>

            {card.validity && (
                <div className="mpc-card-validity">
                    <span>{card.validity.label}</span>
                    <strong>{card.validity.value}</strong>
                </div>
            )}
        </div>
    );
}

function CardPanel({ payload, onFullscreen }) {
    const { card, wallet, t } = payload;

    return (
        <section className="mpd-card">
            <div className="mpd-card-head">
                <PanelTitle icon="card">{t.your_card}</PanelTitle>
            </div>

            <MembershipCard card={card} t={t} />

            <div className="mpc-actions">
                {wallet.apple && (
                    <a className="mpc-action-btn is-apple" href={wallet.apple.pass_url} data-testid="member-card-wallet-apple">
                        <Icon name="apple" size={17} filled />
                        {wallet.apple.label}
                    </a>
                )}
                {wallet.google && (
                    <a className="mpc-action-btn" href={wallet.google.pass_url} data-testid="member-card-wallet-google">
                        <Icon name="globe" size={17} />
                        {wallet.google.label}
                    </a>
                )}
                <button type="button" className="mpc-action-btn" onClick={() => downloadCardPng(card, t)} data-testid="member-card-download">
                    <Icon name="download" size={17} />
                    {t.download_card}
                </button>
            </div>

            {!wallet.configured && (
                <p className="mpd-muted" data-testid="member-card-wallet-unavailable">{wallet.unavailable_copy}</p>
            )}

            <button type="button" className="mpc-fullscreen-link" onClick={onFullscreen} data-testid="member-card-fullscreen-open" aria-haspopup="dialog">
                <Icon name="expand" size={16} />
                {t.view_fullscreen}
            </button>
        </section>
    );
}

function MembershipDetailsPanel({ payload }) {
    const { details } = payload;

    return (
        <section className="mpd-card">
            <div className="mpd-card-head">
                <PanelTitle icon="user">{details.title}</PanelTitle>
                {details.billing_href && (
                    <a className="mpd-card-link" href={details.billing_href}>
                        {details.billing_label}
                        <Icon name="chevronRight" size={14} />
                    </a>
                )}
            </div>

            <div className={`mpc-plan-banner${details.plan.ok ? '' : ' is-inactive'}`} data-testid="member-card-plan">
                <span className="mpc-plan-icon"><Icon name="badgeCheck" size={20} /></span>
                <div className="mpc-plan-copy">
                    <strong>{details.plan.name}</strong>
                    {details.plan.copy && <span>{details.plan.copy}</span>}
                </div>
            </div>

            <div className="mpc-details-grid" data-testid="member-card-details">
                {details.rows.map((row) => (
                    <div className="mpc-detail" key={row.key}>
                        <span className="mpc-detail-icon"><Icon name={row.icon} size={17} /></span>
                        <div className="mpc-detail-copy">
                            <span>{row.label}</span>
                            {row.pill
                                ? <span className={`mpd-pill ${row.ok ? 'is-active' : 'is-inactive'}`}>{row.value}</span>
                                : <strong>{row.value}</strong>}
                        </div>
                    </div>
                ))}
            </div>
        </section>
    );
}

const statusIcons = {
    qr: 'qr',
    membership: 'badgeCheck',
    pin: 'lock',
    wallet: 'card',
};

function AccessStatusPanel({ payload }) {
    const { access_status: status } = payload;

    return (
        <section className="mpd-card">
            <div className="mpd-card-head">
                <PanelTitle icon="badgeCheck">{status.title}</PanelTitle>
            </div>

            <div className="mpc-status-list" data-testid="member-card-access-status">
                {status.rows.map((row) => (
                    <div className="mpc-status-row" key={row.key}>
                        <span className="mpc-status-icon"><Icon name={statusIcons[row.key] ?? 'check'} size={19} /></span>
                        <div className="mpc-status-copy">
                            <span>{row.title}</span>
                            <strong className={row.ok ? '' : 'is-muted'}>{row.value}</strong>
                        </div>
                        <span className={`mpd-list-check${row.ok ? '' : ' is-muted'}`}>
                            <Icon name="check" size={14} strokeWidth={2.6} />
                        </span>
                    </div>
                ))}
            </div>

            <div className="mpc-note">
                <Icon name="shield" size={18} />
                <span>{status.note}</span>
            </div>
        </section>
    );
}

function StepsPanel({ payload }) {
    const { steps } = payload;

    return (
        <section className="mpd-card">
            <div className="mpd-card-head">
                <PanelTitle icon="arrowRight">{steps.title}</PanelTitle>
            </div>
            <div className="mpc-steps">
                {steps.items.map((step, index) => (
                    <React.Fragment key={index}>
                        {index > 0 && <span className="mpc-step-arrow" aria-hidden="true"><Icon name="arrowRight" size={18} /></span>}
                        <div className="mpc-step">
                            <span className="mpc-step-number">{index + 1}</span>
                            <strong>{step.title}</strong>
                            <p>{step.copy}</p>
                        </div>
                    </React.Fragment>
                ))}
            </div>
        </section>
    );
}

const methodIcons = {
    qr: 'qr',
    pin: 'keypad',
    wallet: 'card',
    staff: 'user',
};

function MethodsPanel({ payload }) {
    const { methods, pin, t } = payload;
    const [pinRevealed, setPinRevealed] = useState(false);

    return (
        <section className="mpd-card">
            <div className="mpd-card-head">
                <PanelTitle icon="qr">{methods.title}</PanelTitle>
            </div>
            <div className="mpc-methods">
                {methods.items.map((method) => (
                    <div className={`mpc-method${method.recommended ? ' is-recommended' : ''}`} key={method.key}>
                        <span className="mpc-method-icon"><Icon name={methodIcons[method.key] ?? 'check'} size={22} /></span>
                        <strong>{method.title}</strong>
                        <p>{method.copy}</p>

                        {method.key === 'pin' && (
                            pin.is_set ? (
                                pin.can_reveal ? (
                                    <div className="mpc-method-pin">
                                        <strong data-testid="member-pin-value">{pinRevealed ? pin.value : '•••••'}</strong>
                                        <button type="button" onClick={() => setPinRevealed((value) => !value)} data-testid="member-pin-toggle">
                                            <Icon name={pinRevealed ? 'eyeOff' : 'eye'} size={15} />
                                            {pinRevealed ? t.hide_pin : t.show_pin}
                                        </button>
                                    </div>
                                ) : (
                                    <span className="mpc-method-pin-note">{t.pin_set_cannot_reveal}</span>
                                )
                            ) : (
                                <span className="mpc-method-pin-note">{t.pin_not_set}</span>
                            )
                        )}

                        {method.recommended && <span className="mpc-recommended">{t.recommended}</span>}
                    </div>
                ))}
            </div>
        </section>
    );
}

function ActivityPanel({ payload }) {
    const { activity } = payload;

    return (
        <section className="mpd-card">
            <div className="mpd-card-head">
                <div className="mpc-head-stack">
                    <PanelTitle icon="clock">{activity.title}</PanelTitle>
                    {activity.subtitle && <span className="mpc-head-subtitle" data-testid="member-card-visits-week">{activity.subtitle}</span>}
                </div>
                {activity.view_all_href && activity.items.length > 0 && (
                    <a className="mpd-card-link" href={activity.view_all_href}>
                        {activity.view_all_label}
                        <Icon name="external" size={14} />
                    </a>
                )}
            </div>

            {activity.items.length === 0 ? (
                <div className="mpd-empty" data-testid="member-card-activity-empty">{activity.empty}</div>
            ) : (
                <div className="mpd-list" data-testid="member-card-activity">
                    {activity.items.map((item, index) => (
                        <div className="mpd-list-row" key={index}>
                            <span className={`mpd-list-check${item.ok ? '' : ' is-muted'}`}>
                                <Icon name="check" size={14} strokeWidth={2.6} />
                            </span>
                            <div className="mpd-list-copy">
                                <strong>{item.title}</strong>
                                <span>
                                    {[item.location, [item.date_label, item.time_label].filter(Boolean).join(', ')]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </span>
                            </div>
                            <span className={`mpc-activity-pill${item.ok ? '' : ' is-failed'}`}>{item.status_label}</span>
                        </div>
                    ))}
                </div>
            )}
        </section>
    );
}

function HelpPanel({ payload }) {
    const { help } = payload;

    return (
        <section className="mpd-card">
            <div className="mpd-card-head">
                <PanelTitle icon="headset">{help.title}</PanelTitle>
            </div>
            <div className="mpc-help-list">
                {help.rows.map((row) => (
                    <a className="mpc-help-row" href={row.href} key={row.key}>
                        <div className="mpc-help-copy">
                            <strong>{row.title}</strong>
                            <span>{row.copy}</span>
                        </div>
                        <Icon name="chevronRight" size={18} />
                    </a>
                ))}
            </div>
        </section>
    );
}

function FullscreenModal({ payload, onClose }) {
    const { card, t } = payload;

    useEffect(() => {
        const onKey = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };
        document.addEventListener('keydown', onKey);

        return () => document.removeEventListener('keydown', onKey);
    }, [onClose]);

    return (
        <div
            className="mpd-modal-backdrop"
            data-testid="member-card-modal"
            onClick={(event) => {
                if (event.target === event.currentTarget) {
                    onClose();
                }
            }}
        >
            <div className="mpd-modal" role="dialog" aria-modal="true" aria-labelledby="mpc-modal-title">
                <div className="mpd-modal-head">
                    <strong id="mpc-modal-title">{t.member_qr}</strong>
                    <button type="button" className="mpd-modal-close" onClick={onClose}>{t.close}</button>
                </div>
                <div className="mpd-qr-frame mpc-modal-qr">
                    {card.qr_svg
                        ? <span dangerouslySetInnerHTML={{ __html: card.qr_svg }} style={{ display: 'contents' }} />
                        : <span className="mpd-qr-fallback">{t.qr_unavailable}</span>}
                </div>
                <div className="mpc-modal-meta">
                    <strong>{card.member_name}</strong>
                    {card.member_number !== '' && <span>{t.member_id}: {card.member_number}</span>}
                </div>
                <p className="mpd-muted">{t.fullscreen_help}</p>
            </div>
        </div>
    );
}

function HeroArt() {
    return (
        <div className="mpd-hero-art">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.1" strokeLinecap="round" aria-hidden="true">
                <rect x="2.5" y="5" width="19" height="14" rx="2.5" />
                <path d="M2.5 9.5h19" />
                <path d="M6 14.5h4" />
            </svg>
        </div>
    );
}

export default function MemberCardApp({ payload }) {
    const [menuOpen, setMenuOpen] = useState(false);
    const [fullscreenOpen, setFullscreenOpen] = useState(false);
    const logoutFormRef = useRef(null);

    const closeMenu = useCallback(() => setMenuOpen(false), []);
    const logout = useCallback(() => logoutFormRef.current?.submit(), []);

    useEffect(() => {
        if (menuOpen || fullscreenOpen) {
            document.body.setAttribute('data-mpd-lock', 'true');
        } else {
            document.body.removeAttribute('data-mpd-lock');
        }
    }, [menuOpen, fullscreenOpen]);

    useEffect(() => {
        const onResize = () => {
            if (window.matchMedia('(min-width: 921px)').matches) {
                setMenuOpen(false);
            }
        };
        window.addEventListener('resize', onResize);

        return () => window.removeEventListener('resize', onResize);
    }, []);

    if (!payload) {
        return null;
    }

    const { hero, footer, routes, t } = payload;

    return (
        <div className="mpd-app">
            <Sidebar payload={payload} open={menuOpen} onClose={closeMenu} onLogout={logout} />
            {menuOpen && <button type="button" className="mpd-scrim" onClick={closeMenu} aria-label={t.close_menu} />}

            <div className="mpd-main">
                <Topbar payload={payload} onOpenMenu={() => setMenuOpen(true)} onLogout={logout} />

                <main className="mpd-content">
                    <section className="mpd-hero">
                        <HeroArt />
                        {hero.status && (
                            <span
                                className={`mpc-hero-pill${hero.status.ok ? '' : ' is-inactive'}`}
                                data-testid="member-card-hero-status"
                            >
                                <Icon name={hero.status.ok ? 'badgeCheck' : 'lock'} size={15} />
                                {hero.status.label}
                            </span>
                        )}
                        <p className="mpd-hero-greeting mpc-eyebrow">{hero.eyebrow}</p>
                        <h1>{hero.title}</h1>
                        <p>{hero.copy}</p>
                    </section>

                    <div className="mpc-grid">
                        <CardPanel payload={payload} onFullscreen={() => setFullscreenOpen(true)} />
                        <div className="mpc-stack">
                            <MembershipDetailsPanel payload={payload} />
                            <ActivityPanel payload={payload} />
                        </div>
                    </div>

                    <div className="mpc-grid">
                        <StepsPanel payload={payload} />
                        <HelpPanel payload={payload} />
                    </div>

                    <div className="mpc-grid">
                        <MethodsPanel payload={payload} />
                        <AccessStatusPanel payload={payload} />
                    </div>

                    <footer className="mpd-footer">
                        <span>{footer.line}</span>
                        <span className="mpd-footer-brand">
                            {t.powered_by}
                            {footer.platform_logo_url
                                ? <img src={footer.platform_logo_url} alt="gyms.software" />
                                : 'gyms.software'}
                        </span>
                    </footer>
                </main>
            </div>

            {fullscreenOpen && <FullscreenModal payload={payload} onClose={() => setFullscreenOpen(false)} />}

            <form ref={logoutFormRef} method="POST" action={routes.logout} style={{ display: 'none' }}>
                <input type="hidden" name="_token" value={payload.csrf} />
            </form>
        </div>
    );
}
