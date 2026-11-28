import { t } from '../marketing-i18n/translate';
import React from 'react';
import { UserRound, Bookmark, CreditCard, History, Globe2, ScanLine, Smartphone, Star, TrendingUp, Check, ArrowRight, ChevronLeft, ChevronRight, CalendarDays, House, Settings, MessageCircle, ShieldCheck, Bell, Wifi, BatteryFull } from 'lucide-react';

const icons = { user: UserRound, bookmark: Bookmark, card: CreditCard, history: History, globe: Globe2, scan: ScanLine, phone: Smartphone, star: Star, chart: TrendingUp, check: Check, arrow: ArrowRight, back: ChevronLeft, next: ChevronRight, calendar: CalendarDays, home: House, settings: Settings, message: MessageCircle, shield: ShieldCheck, bell: Bell, wifi: Wifi, battery: BatteryFull };

export function Icon({ name, ...props }) {
    const Component = icons[name] ?? Smartphone;
    return <Component size={22} strokeWidth={1.8} aria-hidden="true" {...props} />;
}
export function Tile({ name }) { return <span className="ba-icon-tile"><Icon name={name} /></span>; }
export function Tick({ solid = false }) { return <span className={`ba-tick${solid ? ' ba-tick-solid' : ''}`}><Icon name="check" /></span>; }
export function Checklist({ items }) { return <ul className="ba-checklist">{items.map(item => <li key={item}><Tick /><span>{t(item)}</span></li>)}</ul>; }
