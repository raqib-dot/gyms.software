import { t } from '../marketing-i18n/translate';
import React from 'react';
import CreditCard from 'lucide-react/dist/esm/icons/credit-card';
import TriangleAlert from 'lucide-react/dist/esm/icons/triangle-alert';
import LockKeyhole from 'lucide-react/dist/esm/icons/lock-keyhole';
import UserRound from 'lucide-react/dist/esm/icons/user-round';
import Users from 'lucide-react/dist/esm/icons/users';
import FileText from 'lucide-react/dist/esm/icons/file-text';
import Check from 'lucide-react/dist/esm/icons/check';
import ArrowRight from 'lucide-react/dist/esm/icons/arrow-right';
import ChevronDown from 'lucide-react/dist/esm/icons/chevron-down';
import ChevronRight from 'lucide-react/dist/esm/icons/chevron-right';
import House from 'lucide-react/dist/esm/icons/house';
import CalendarDays from 'lucide-react/dist/esm/icons/calendar-days';
import Package from 'lucide-react/dist/esm/icons/package';
import ChartNoAxesColumnIncreasing from 'lucide-react/dist/esm/icons/chart-no-axes-column-increasing';
import MessageSquare from 'lucide-react/dist/esm/icons/message-square';
import Settings from 'lucide-react/dist/esm/icons/settings';
import Search from 'lucide-react/dist/esm/icons/search';
import Bell from 'lucide-react/dist/esm/icons/bell';
import ShieldCheck from 'lucide-react/dist/esm/icons/shield-check';
import Clock from 'lucide-react/dist/esm/icons/clock';
import Layers from 'lucide-react/dist/esm/icons/layers';
import Wallet from 'lucide-react/dist/esm/icons/wallet';
import Banknote from 'lucide-react/dist/esm/icons/banknote';
import Filter from 'lucide-react/dist/esm/icons/list-filter';
import Download from 'lucide-react/dist/esm/icons/download';
import CircleX from 'lucide-react/dist/esm/icons/circle-x';
import RefreshCw from 'lucide-react/dist/esm/icons/refresh-cw';

const icons = { card: CreditCard, alert: TriangleAlert, lock: LockKeyhole, user: UserRound, users: Users, file: FileText, check: Check, arrow: ArrowRight, down: ChevronDown, next: ChevronRight, home: House, calendar: CalendarDays, box: Package, bars: ChartNoAxesColumnIncreasing, message: MessageSquare, settings: Settings, search: Search, bell: Bell, shield: ShieldCheck, clock: Clock, layers: Layers, wallet: Wallet, cash: Banknote, filter: Filter, download: Download, close: CircleX, refresh: RefreshCw };

export function Icon({ name, ...props }) {
    const Component = icons[name] ?? CreditCard;
    return <Component size={22} strokeWidth={1.8} aria-hidden="true" {...props} />;
}

export function Tile({ name }) {
    return <span className="bp-icon-tile"><Icon name={name} /></span>;
}

export function Tick() {
    return <span className="bp-tick"><Icon name="check" /></span>;
}

export function Checklist({ items }) {
    return <ul className="bp-checklist">{items.map(item => <li key={item}><Tick /><span>{t(item)}</span></li>)}</ul>;
}

export function Logo() {
    return <span className="bp-preview-logo">{"gym"}<span>{".software"}</span></span>;
}

export function Avatar({ initials = 'EW', index = 0 }) {
    return <span className={`bp-avatar bp-avatar-${index % 4}`}>{t(initials)}</span>;
}

export function MiniAction({ children, secondary = false }) {
    return <span className={`bp-mini-action${secondary ? ' bp-mini-action-secondary' : ''}`}>{t(children)}</span>;
}

export function Status({ children = 'Successful', tone = 'green' }) {
    return <span className={`bp-status bp-status-${tone}`}><Icon name={tone === 'red' ? 'close' : 'check'} />{t(children)}</span>;
}

export function PreviewHeading({ title, subtitle, children }) {
    return <div className="bp-preview-heading"><div><strong>{t(title)}</strong>{t(subtitle ? <small>{t(subtitle)}</small> : null)}</div>{t(children)}</div>;
}

export function AppFrame({ children, label, className = '', hero = false }) {
    return <div className={`bp-app ${className}`} role="img" aria-label={t(label)}>
        {t(hero ? <header className="bp-app-header"><Logo /><span className="bp-app-search"><Icon name="search" />{t("Search members, payments, invoices…")}</span><Icon name="bell" /><Icon name="settings" /><Avatar initials="ST" index={1} /><span className="bp-app-owner"><strong>{t("Sarah Taylor")}</strong><small>{t("Gym Owner")}</small></span></header> : null)}
        <div className="bp-app-layout"><aside className="bp-app-sidebar">{t(!hero ? <Logo /> : null)}<div>{[['home', 'Dashboard'], ['users', 'Members'], ['calendar', 'Bookings'], ['card', 'Billing & payments'], ['box', 'Products'], ['bars', 'Reports'], ['message', 'Messages'], ['settings', 'Settings']].map(([icon, text]) => <span className={icon === 'card' ? 'is-active' : ''} key={icon}><Icon name={icon} />{t(text)}</span>)}</div></aside><div className="bp-app-content">{t(children)}</div></div>
    </div>;
}

export function Note({ children, className = '' }) {
    return <div className={`bp-note ${className}`} aria-hidden="true"><span>{t(children)}</span><svg viewBox="0 0 90 62"><path d="M72 4C78 35 42 56 12 44M12 44l13-6M12 44l8 12" /></svg></div>;
}
