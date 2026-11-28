import React, { useCallback, useEffect, useRef, useState } from 'react';
import Sidebar from '../member-dashboard/components/Sidebar';
import Topbar from '../member-dashboard/components/Topbar';
import Icon from '../member-dashboard/icons';

function HeroArt() {
    return (
        <div className="mpd-hero-art">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.1" strokeLinecap="round" aria-hidden="true">
                <path d="M4 9.5 12 4l8 5.5" />
                <path d="M5.5 9.5v8.5M18.5 9.5v8.5M9.75 9.5v8.5M14.25 9.5v8.5" />
                <path d="M3.5 18h17" />
            </svg>
        </div>
    );
}

export default function MemberBillingSetupApp({ payload }) {
    const [menuOpen, setMenuOpen] = useState(false);
    const [redirecting, setRedirecting] = useState(false);
    const logoutFormRef = useRef(null);
    const startFormRef = useRef(null);

    const closeMenu = useCallback(() => setMenuOpen(false), []);
    const logout = useCallback(() => logoutFormRef.current?.submit(), []);

    useEffect(() => {
        if (menuOpen) {
            document.body.setAttribute('data-mpd-lock', 'true');
        } else {
            document.body.removeAttribute('data-mpd-lock');
        }
    }, [menuOpen]);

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

    const { hero, error, next, action, footer, routes, t } = payload;

    const start = () => {
        setRedirecting(true);
        startFormRef.current?.submit();
    };

    return (
        <div className="mpd-app">
            <Sidebar payload={payload} open={menuOpen} onClose={closeMenu} onLogout={logout} />
            {menuOpen && <button type="button" className="mpd-scrim" onClick={closeMenu} aria-label={t.close_menu} />}

            <div className="mpd-main">
                <Topbar payload={payload} onOpenMenu={() => setMenuOpen(true)} onLogout={logout} />

                <main className="mpd-content">
                    <section className="mpd-hero">
                        <HeroArt />
                        <p className="mpd-hero-greeting mbs-eyebrow">{hero.eyebrow}</p>
                        <h1>{hero.title}</h1>
                        <p>{hero.copy}</p>
                    </section>

                    {error && (
                        <div className="mbs-error" role="alert" data-testid="member-billing-setup-error">
                            <Icon name="close" size={15} strokeWidth={2.4} />
                            {error}
                        </div>
                    )}

                    <div className="mbs-grid">
                        <section className="mpd-card" data-testid="member-billing-setup-next">
                            <div className="mpd-card-head">
                                <h2 className="mpd-card-title">
                                    <span className="mpd-card-title-icon"><Icon name="list" size={16} /></span>
                                    {next.title}
                                </h2>
                            </div>

                            <div className="mbs-rows">
                                {next.rows.map((row) => (
                                    <div className="mbs-row" key={row.key}>
                                        <span className="mbs-row-icon"><Icon name={row.icon} size={19} /></span>
                                        <div className="mbs-row-copy">
                                            <strong>{row.title}</strong>
                                            <span>{row.copy}</span>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </section>

                        <section className="mpd-card" data-testid="member-billing-setup-action">
                            <div className="mpd-card-head">
                                <h2 className="mpd-card-title">
                                    <span className="mpd-card-title-icon"><Icon name="bank" size={16} /></span>
                                    {action.title}
                                </h2>
                            </div>
                            <p className="mpd-muted">{action.copy}</p>

                            <div className="mpp-form-actions mbs-actions">
                                <button
                                    type="button"
                                    className="mpp-btn is-primary"
                                    onClick={start}
                                    disabled={redirecting}
                                    data-testid="member-billing-setup-start"
                                >
                                    {redirecting ? t.redirecting : action.button}
                                </button>
                                {action.back_href && (
                                    <a className="mpp-btn" href={action.back_href}>{action.back_label}</a>
                                )}
                            </div>
                        </section>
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

            <form ref={startFormRef} method="POST" action={action.endpoint} style={{ display: 'none' }}>
                <input type="hidden" name="_token" value={payload.csrf} />
                {action.plan_id && <input type="hidden" name="plan_id" value={action.plan_id} />}
            </form>

            <form ref={logoutFormRef} method="POST" action={routes.logout} style={{ display: 'none' }}>
                <input type="hidden" name="_token" value={payload.csrf} />
            </form>
        </div>
    );
}
