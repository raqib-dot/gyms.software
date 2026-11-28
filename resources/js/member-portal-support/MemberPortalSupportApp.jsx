import React, { useCallback, useEffect, useRef, useState } from 'react';
import Sidebar from '../member-dashboard/components/Sidebar';
import Topbar from '../member-dashboard/components/Topbar';
import Icon from '../member-dashboard/icons';
import IndexPage from './components/IndexPage';
import CreatePage from './components/CreatePage';
import ShowPage from './components/ShowPage';
import { clearAllDrafts } from './draftStorage';

function Toast({ toast, onClose }) {
    useEffect(() => {
        if (!toast) {
            return undefined;
        }
        const timer = setTimeout(onClose, 6000);

        return () => clearTimeout(timer);
    }, [toast, onClose]);

    if (!toast) {
        return null;
    }

    return (
        <div
            className={`mps-toast${toast.kind === 'error' ? ' is-error' : ''}`}
            role={toast.kind === 'error' ? 'alert' : 'status'}
            data-testid="member-support-toast"
        >
            <Icon name={toast.kind === 'error' ? 'close' : 'check'} size={17} />
            <span>{toast.text}</span>
            <button type="button" onClick={onClose} aria-label="×">
                <Icon name="close" size={15} />
            </button>
        </div>
    );
}

export default function MemberPortalSupportApp({ payload }) {
    const [menuOpen, setMenuOpen] = useState(false);
    const [toast, setToast] = useState(null);
    const logoutFormRef = useRef(null);

    const closeMenu = useCallback(() => setMenuOpen(false), []);
    // A saved draft can hold private details; it should not outlive the
    // member's sign-in on a shared device.
    const logout = useCallback(() => {
        clearAllDrafts();
        logoutFormRef.current?.submit();
    }, []);
    const closeToast = useCallback(() => setToast(null), []);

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

    const { footer, t } = payload;

    return (
        <div className="mpd-app">
            <Sidebar payload={payload} open={menuOpen} onClose={closeMenu} onLogout={logout} />
            {menuOpen && <button type="button" className="mpd-scrim" onClick={closeMenu} aria-label={t.close_menu} />}

            <div className="mpd-main">
                <Topbar payload={payload} onOpenMenu={() => setMenuOpen(true)} onLogout={logout} />

                <main className="mpd-content">
                    <Toast toast={toast} onClose={closeToast} />

                    {payload.view === 'index' && <IndexPage payload={payload} />}
                    {payload.view === 'create' && <CreatePage payload={payload} onToast={setToast} />}
                    {payload.view === 'show' && <ShowPage payload={payload} onToast={setToast} />}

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

            <form ref={logoutFormRef} method="POST" action={payload.routes.logout} style={{ display: 'none' }}>
                <input type="hidden" name="_token" value={payload.csrf} />
            </form>
        </div>
    );
}
