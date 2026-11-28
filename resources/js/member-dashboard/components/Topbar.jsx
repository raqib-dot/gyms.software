import React, { useEffect, useRef, useState } from 'react';
import Icon from '../icons';

export default function Topbar({ payload, onOpenMenu, onLogout }) {
    const { member, locale_switcher: locales, notifications, routes, t } = payload;
    const [accountOpen, setAccountOpen] = useState(false);
    const accountRef = useRef(null);
    const localeFormRef = useRef(null);
    const [locale, setLocale] = useState(locales?.current ?? 'en');

    useEffect(() => {
        if (!accountOpen) {
            return undefined;
        }

        const onDocClick = (event) => {
            if (accountRef.current && !accountRef.current.contains(event.target)) {
                setAccountOpen(false);
            }
        };
        const onKey = (event) => {
            if (event.key === 'Escape') {
                setAccountOpen(false);
            }
        };

        document.addEventListener('mousedown', onDocClick);
        document.addEventListener('keydown', onKey);

        return () => {
            document.removeEventListener('mousedown', onDocClick);
            document.removeEventListener('keydown', onKey);
        };
    }, [accountOpen]);

    const changeLocale = (event) => {
        setLocale(event.target.value);
        // The DOM select already holds the new value, so the form can post
        // synchronously (deferred submits never run in backgrounded tabs).
        localeFormRef.current?.submit();
    };

    return (
        <header className="mpd-topbar">
            <div className="mpd-topbar-left">
                <button type="button" className="mpd-iconbtn mpd-menu-toggle" onClick={onOpenMenu} aria-label={t.menu} data-testid="member-portal-menu-toggle">
                    <Icon name="menu" />
                </button>
            </div>

            <div className="mpd-topbar-right">
                {locales && (
                    <form ref={localeFormRef} method="POST" action={locales.action} className="mpd-language">
                        <input type="hidden" name="_token" value={payload.csrf} />
                        <input type="hidden" name="redirect_to" value={locales.redirect_to} />
                        <Icon name="globe" size={18} />
                        <span className="mpd-language-label">{t.language}</span>
                        <label className="sr-only" htmlFor="mpd-language-select" style={{ position: 'absolute', width: 1, height: 1, overflow: 'hidden', clip: 'rect(0 0 0 0)' }}>
                            {t.language}
                        </label>
                        <select id="mpd-language-select" name="locale" value={locale} onChange={changeLocale}>
                            {locales.options.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.flag} {option.label}
                                </option>
                            ))}
                        </select>
                    </form>
                )}

                <a className="mpd-iconbtn" href={notifications.href ?? '#'} aria-label={t.notifications}>
                    <Icon name="bell" />
                    {notifications.count > 0 && (
                        <span className="mpd-bell-dot">{notifications.count > 99 ? '99+' : notifications.count}</span>
                    )}
                </a>

                <div className="mpd-account" ref={accountRef}>
                    <button
                        type="button"
                        className="mpd-account-toggle"
                        onClick={() => setAccountOpen((value) => !value)}
                        aria-haspopup="menu"
                        aria-expanded={accountOpen}
                        aria-label={t.account_menu}
                    >
                        <span className="mpd-avatar">{member.initials}</span>
                        <Icon name="chevronDown" size={16} />
                    </button>

                    {accountOpen && (
                        <div className="mpd-account-menu" role="menu">
                            {routes.profile && (
                                <a href={routes.profile} role="menuitem">
                                    <Icon name="user" size={17} />
                                    {t.profile}
                                </a>
                            )}
                            <button type="button" role="menuitem" className="is-danger" onClick={onLogout}>
                                <Icon name="logout" size={17} />
                                {t.logout}
                            </button>
                        </div>
                    )}
                </div>
            </div>
        </header>
    );
}
