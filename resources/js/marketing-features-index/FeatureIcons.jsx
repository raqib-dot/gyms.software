import React from 'react';
import Users from 'lucide-react/dist/esm/icons/users';
import LockKeyhole from 'lucide-react/dist/esm/icons/lock-keyhole';
import ShieldCheck from 'lucide-react/dist/esm/icons/shield-check';
import CalendarDays from 'lucide-react/dist/esm/icons/calendar-days';
import Smartphone from 'lucide-react/dist/esm/icons/smartphone';
import CreditCard from 'lucide-react/dist/esm/icons/credit-card';
import Send from 'lucide-react/dist/esm/icons/send';
import ShoppingBag from 'lucide-react/dist/esm/icons/shopping-bag';
import ChartNoAxesColumnIncreasing from 'lucide-react/dist/esm/icons/chart-no-axes-column-increasing';
import Building2 from 'lucide-react/dist/esm/icons/building-2';
import Check from 'lucide-react/dist/esm/icons/check';
import ArrowRight from 'lucide-react/dist/esm/icons/arrow-right';

const icons = {
    dumbbell: Users, users: Users, lock: LockKeyhole, settings: ShieldCheck,
    calendar: CalendarDays, globe: Smartphone, 'credit-card': CreditCard,
    send: Send, 'shopping-bag': ShoppingBag, 'chart-line': ChartNoAxesColumnIncreasing,
    buildings: Building2, check: Check, arrow: ArrowRight,
};

export default function FeatureIcon({ name, ...props }) {
    const Icon = icons[name];
    return <Icon aria-hidden="true" strokeWidth={2.2} {...props} />;
}

export function IconTile({ name }) {
    return <span className="fx-icon-tile"><FeatureIcon name={name} /></span>;
}

export function Tick() {
    return <span className="fx-tick"><FeatureIcon name="check" /></span>;
}
