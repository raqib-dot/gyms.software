import React from 'react';
import Icon from '../icons';

const navIcons = {
    dashboard: 'home',
    card: 'card',
    visits: 'chart',
    billing: 'invoice',
    profile: 'user',
    support: 'headset',
    classes: 'calendarPlus',
    bookings: 'list',
};

export default function Sidebar({ payload, open, onClose, onLogout }) {
    const { gym, member, nav, t } = payload;

    return (
        <aside className={`mpd-sidebar${open ? ' is-open' : ''}`} aria-label={t.navigation}>
            <button type="button" className="mpd-iconbtn mpd-sidebar-close" onClick={onClose} aria-label={t.close_menu}>
                <Icon name="close" />
            </button>

            <div className="mpd-brand">
                <div className="mpd-brand-logo">
                    {gym.logo_url
                        ? <img src={gym.logo_url} alt={gym.name} />
                        : <span>{gym.initials}</span>}
                </div>
                <div className="mpd-brand-name">{gym.name}</div>
            </div>

            <div className="mpd-portal-label">{t.member_portal}</div>

            <div className="mpd-member-chip">
                <div className="mpd-avatar">{member.initials}</div>
                <div className="mpd-member-chip-copy">
                    <strong>{member.name}</strong>
                    <span>{member.email}</span>
                </div>
            </div>

            <nav className="mpd-nav" aria-label={t.navigation}>
                {nav.items.map((item) => (
                    <a
                        key={item.key}
                        href={item.href}
                        className={item.key === nav.active ? 'is-active' : ''}
                        aria-current={item.key === nav.active ? 'page' : undefined}
                    >
                        <span className="mpd-nav-icon"><Icon name={navIcons[item.key] ?? 'chevronRight'} /></span>
                        <span className="mpd-nav-label">{item.label}</span>
                        {item.badge > 0
                            ? <span className="mpd-nav-badge" data-testid="member-support-unread-badge">{item.badge > 99 ? '99+' : item.badge}</span>
                            : <span className="mpd-nav-chevron"><Icon name="chevronRight" size={16} /></span>}
                    </a>
                ))}
            </nav>

            <button type="button" className="mpd-logout" onClick={onLogout} data-testid="member-portal-logout">
                <span className="mpd-nav-icon"><Icon name="logout" /></span>
                <span className="mpd-nav-label">{t.logout}</span>
            </button>
        </aside>
    );
}
