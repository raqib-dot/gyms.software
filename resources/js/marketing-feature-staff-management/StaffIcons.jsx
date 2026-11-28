import { t } from '../marketing-i18n/translate';
import React from 'react';
import Users from 'lucide-react/dist/esm/icons/users';
import UserRound from 'lucide-react/dist/esm/icons/user-round';
import ContactRound from 'lucide-react/dist/esm/icons/contact-round';
import Send from 'lucide-react/dist/esm/icons/send';
import ShieldCheck from 'lucide-react/dist/esm/icons/shield-check';
import LockKeyhole from 'lucide-react/dist/esm/icons/lock-keyhole';
import History from 'lucide-react/dist/esm/icons/history';
import CalendarDays from 'lucide-react/dist/esm/icons/calendar-days';
import ChartNoAxesColumnIncreasing from 'lucide-react/dist/esm/icons/chart-no-axes-column-increasing';
import Crown from 'lucide-react/dist/esm/icons/crown';
import Check from 'lucide-react/dist/esm/icons/check';
import ArrowRight from 'lucide-react/dist/esm/icons/arrow-right';
import ChevronDown from 'lucide-react/dist/esm/icons/chevron-down';
import House from 'lucide-react/dist/esm/icons/house';
import MapPin from 'lucide-react/dist/esm/icons/map-pin';
import Settings from 'lucide-react/dist/esm/icons/settings';
import Search from 'lucide-react/dist/esm/icons/search';
import Bell from 'lucide-react/dist/esm/icons/bell';
import Zap from 'lucide-react/dist/esm/icons/zap';
import KeyRound from 'lucide-react/dist/esm/icons/key-round';

const icons = { users: Users, user: UserRound, contact: ContactRound, send: Send, shield: ShieldCheck, lock: LockKeyhole, history: History, calendar: CalendarDays, bars: ChartNoAxesColumnIncreasing, crown: Crown, check: Check, arrow: ArrowRight, down: ChevronDown, home: House, location: MapPin, settings: Settings, search: Search, bell: Bell, zap: Zap, key: KeyRound, trophy: ContactRound };

export function Icon({ name, ...props }) {
    const Component = icons[name] ?? Users;
    return <Component size={22} strokeWidth={1.8} aria-hidden="true" {...props} />;
}

export function Tile({ name, tone = '' }) {
    return <span className={`sm-icon-tile ${tone ? `sm-tone-${tone}` : ''}`}><Icon name={name} /></span>;
}

export function Tick() {
    return <span className="sm-tick"><Icon name="check" /></span>;
}

export function Checklist({ items }) {
    return <ul className="sm-checklist">{items.map(item => <li key={item}><Tick /><span>{t(item)}</span></li>)}</ul>;
}
