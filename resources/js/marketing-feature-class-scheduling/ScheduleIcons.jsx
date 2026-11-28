import { t } from '../marketing-i18n/translate';
import React from 'react';
import CalendarDays from 'lucide-react/dist/esm/icons/calendar-days';
import Users from 'lucide-react/dist/esm/icons/users';
import UserRound from 'lucide-react/dist/esm/icons/user-round';
import Settings from 'lucide-react/dist/esm/icons/settings';
import Monitor from 'lucide-react/dist/esm/icons/monitor';
import ChartNoAxesColumnIncreasing from 'lucide-react/dist/esm/icons/chart-no-axes-column-increasing';
import Check from 'lucide-react/dist/esm/icons/check';
import ArrowRight from 'lucide-react/dist/esm/icons/arrow-right';
import ChevronLeft from 'lucide-react/dist/esm/icons/chevron-left';
import ChevronRight from 'lucide-react/dist/esm/icons/chevron-right';
import ChevronDown from 'lucide-react/dist/esm/icons/chevron-down';
import House from 'lucide-react/dist/esm/icons/house';
import Search from 'lucide-react/dist/esm/icons/search';
import Bell from 'lucide-react/dist/esm/icons/bell';
import Clock from 'lucide-react/dist/esm/icons/clock';
import ShieldCheck from 'lucide-react/dist/esm/icons/shield-check';
import RefreshCw from 'lucide-react/dist/esm/icons/refresh-cw';

const icons = { calendar: CalendarDays, users: Users, user: UserRound, settings: Settings, monitor: Monitor, bars: ChartNoAxesColumnIncreasing, check: Check, arrow: ArrowRight, back: ChevronLeft, next: ChevronRight, down: ChevronDown, home: House, search: Search, bell: Bell, clock: Clock, shield: ShieldCheck, refresh: RefreshCw, qr: Monitor };

export function Icon({ name, ...props }) {
    const Component = icons[name] ?? CalendarDays;
    return <Component size={22} strokeWidth={1.8} aria-hidden="true" {...props} />;
}

export function Tile({ name }) { return <span className="cs-icon-tile"><Icon name={name} /></span>; }
export function Tick() { return <span className="cs-tick"><Icon name="check" /></span>; }
export function Checklist({ items }) {
    return <ul className="cs-checklist">{items.map(item => <li key={item}><Tick /><span>{t(item)}</span></li>)}</ul>;
}
