import React, { useCallback, useEffect, useRef, useState } from 'react';
import Sidebar from './components/Sidebar';
import Topbar from './components/Topbar';
import {
    BillingCard,
    ClassesCard,
    MembershipCard,
    PinCard,
    QrCard,
    QrModal,
    VisitsCard,
} from './components/Cards';

function HeroArt() {
    return (
        <div className="mpd-hero-art">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.1" strokeLinecap="round" aria-hidden="true">
                <path d="M6.5 6.5v11" />
                <path d="M17.5 6.5v11" />
                <path d="M3.5 9v6" />
                <path d="M20.5 9v6" />
                <path d="M6.5 12h11" />
            </svg>
        </div>
    );
}

export default function MemberDashboardApp({ payload }) {
    const [menuOpen, setMenuOpen] = useState(false);
    const [qrOpen, setQrOpen] = useState(false);
    const logoutFormRef = useRef(null);

    const closeMenu = useCallback(() => setMenuOpen(false), []);
    const logout = useCallback(() => logoutFormRef.current?.submit(), []);

    useEffect(() => {
        if (menuOpen || qrOpen) {
            document.body.setAttribute('data-mpd-lock', 'true');
        } else {
            document.body.removeAttribute('data-mpd-lock');
        }
    }, [menuOpen, qrOpen]);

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
                        <p className="mpd-hero-greeting">{hero.greeting} 👋</p>
                        <h1>{hero.title}</h1>
                        <p>{hero.copy}</p>
                    </section>

                    <div className="mpd-grid">
                        <MembershipCard payload={payload} />
                        <QrCard payload={payload} onEnlarge={() => setQrOpen(true)} />
                        <PinCard payload={payload} />
                    </div>

                    <div className="mpd-grid">
                        <VisitsCard payload={payload} />
                        <BillingCard payload={payload} />
                        {payload.classes.enabled && <ClassesCard payload={payload} />}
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

            {qrOpen && <QrModal payload={payload} onClose={() => setQrOpen(false)} />}

            <form ref={logoutFormRef} method="POST" action={routes.logout} style={{ display: 'none' }}>
                <input type="hidden" name="_token" value={payload.csrf} />
            </form>
        </div>
    );
}
