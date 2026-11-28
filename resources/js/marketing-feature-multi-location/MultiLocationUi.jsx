import { t } from '../marketing-i18n/translate';
import React from 'react';
import Network from 'lucide-react/dist/esm/icons/network';
import Users from 'lucide-react/dist/esm/icons/users';
import UserRound from 'lucide-react/dist/esm/icons/user-round';
import QrCode from 'lucide-react/dist/esm/icons/qr-code';
import Globe from 'lucide-react/dist/esm/icons/globe';
import ShieldCheck from 'lucide-react/dist/esm/icons/shield-check';
import ChartNoAxesColumnIncreasing from 'lucide-react/dist/esm/icons/chart-no-axes-column-increasing';
import Database from 'lucide-react/dist/esm/icons/database';
import Check from 'lucide-react/dist/esm/icons/check';
import ArrowRight from 'lucide-react/dist/esm/icons/arrow-right';
import ChevronDown from 'lucide-react/dist/esm/icons/chevron-down';
import ChevronRight from 'lucide-react/dist/esm/icons/chevron-right';
import LockKeyhole from 'lucide-react/dist/esm/icons/lock-keyhole';
import Building2 from 'lucide-react/dist/esm/icons/building-2';
import Settings from 'lucide-react/dist/esm/icons/settings';
import LayoutGrid from 'lucide-react/dist/esm/icons/layout-grid';
import Server from 'lucide-react/dist/esm/icons/server';
import Activity from 'lucide-react/dist/esm/icons/activity';
import KeyRound from 'lucide-react/dist/esm/icons/key-round';

const icons = { network: Network, users: Users, user: UserRound, qr: QrCode, globe: Globe, shield: ShieldCheck, bars: ChartNoAxesColumnIncreasing, database: Database, check: Check, arrow: ArrowRight, down: ChevronDown, next: ChevronRight, lock: LockKeyhole, building: Building2, settings: Settings, grid: LayoutGrid, server: Server, activity: Activity, key: KeyRound };
export const locations = ['Downtown', 'Riverside', 'West End'];

export function Icon({ name, ...props }) {
    const Component = icons[name];
    return <Component size={22} strokeWidth={1.9} aria-hidden="true" {...props} />;
}
export function Tile({ name }) { return <span className="ml-icon-tile"><Icon name={name} /></span>; }
export function Tick() { return <span className="ml-tick"><Icon name="check" /></span>; }
export function Checklist({ items }) { return <ul className="ml-checklist">{items.map(item => <li key={item}><Tick /><span>{t(item)}</span></li>)}</ul>; }
export function Logo() { return <span className="ml-preview-logo">{"gym"}<span>{".software"}</span></span>; }
export function Photo({ index = 0, className = '' }) { return <span className={`ml-location-photo ml-photo-${index} ${className}`} />; }
export function Status({ children = 'Online' }) { return <span className="ml-online"><i />{t(children)}</span>; }
export function MiniAction({ children, icon = 'arrow', secondary = false }) { return <span className={`ml-mini-action${secondary ? ' ml-mini-secondary' : ''}`}>{t(children)}<Icon name={icon} /></span>; }
export function PreviewHeading({ title, subtitle, children }) { return <div className="ml-preview-heading"><div><strong>{t(title)}</strong>{t(subtitle ? <small>{t(subtitle)}</small> : null)}</div>{t(children)}</div>; }

export function AppFrame({ label, active = 'Network', className = '', children }) {
    return <div className={`ml-app ${className}`} role="img" aria-label={t(label)}>
        <div className="ml-app-bar"><Logo /><span><Icon name="user" /><Icon name="grid" /></span></div>
        <div className="ml-app-layout"><div className="ml-sidebar">{[['network', 'Network'], ['users', 'Members'], ['lock', 'Access control'], ['building', 'Locations'], ['activity', 'Monitoring'], ['settings', 'Settings']].map(([icon, title]) => <span className={title === active ? 'is-active' : ''} key={title}><Icon name={icon} /><span>{t(title)}</span>{t(title === 'Access control' || title === 'Locations' ? <Icon name="next" /> : null)}</span>)}</div><div className="ml-app-content">{t(children)}</div></div>
    </div>;
}

export function MemberSummary({ image, name = 'Alex Carter', memberId = '#10438' }) {
    return <div className="ml-member-summary"><img src={image} alt="" width="36" height="36" decoding="async" /><span><strong>{t(name)}</strong><small>{t(memberId)}</small></span></div>;
}
