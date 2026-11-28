import { t } from '../marketing-i18n/translate';
import React, { useId } from 'react';

const shapes = {
    user: <><circle cx="12" cy="7" r="4" /><path d="M4 21v-2a8 8 0 0 1 16 0v2Z" /></>,
    users: <><circle cx="9" cy="7" r="3" /><path d="M3 21v-3a6 6 0 0 1 12 0v3Zm13-17a3 3 0 0 1 0 6m2 3a5 5 0 0 1 3 5v3h-3" /></>,
    calendar: <><rect x="3" y="5" width="18" height="16" rx="3" /><path d="M7 3v5m10-5v5M3 11h18M7 15h3m4 0h3M7 18h3" /></>,
    mail: <><rect x="2" y="4" width="20" height="16" rx="3" /><path d="m3 6 9 7 9-7" /></>,
    database: <><ellipse cx="12" cy="5" rx="9" ry="3" /><path d="M3 5v7c0 4 18 4 18 0V5M3 12v7c0 4 18 4 18 0v-7" /></>,
    barcode: <path d="M3 4v16M6 4v16M10 4v16M12 4v16M16 4v16M20 4v16" />,
    chart: <><path d="M4 20V12m5 8V8m5 12V4m5 16V1" /></>,
    target: <><circle cx="11" cy="13" r="9" /><circle cx="11" cy="13" r="5" /><path d="m11 13 9-9m-5 0h5v5" /></>,
    help: <><circle cx="12" cy="12" r="9" /><path d="M9 8a3 3 0 1 1 5 3l-2 2m0 4h.01" /></>,
    search: <><circle cx="10" cy="10" r="6" /><path d="m15 15 6 6" /></>,
    home: <><path d="m3 10 9-7 9 7v11H3Z" /><path d="M9 21v-8h6v8" /></>,
    card: <><rect x="2" y="4" width="20" height="16" rx="3" /><path d="M2 9h20M6 15h4" /></>,
    note: <><path d="M14 3H4v18h16V9l-6-6Z" /><path d="M14 3v6h6M8 13h8m-8 4h5" /></>,
    message: <><path d="M21 11a9 9 0 0 1-9 9H4l-3 2 2-6a9 9 0 1 1 18-5Z" /><path d="M7 11h10m-10 4h6" /></>,
    bell: <><path d="M5 16h14l-2-3V8a5 5 0 0 0-10 0v5l-2 3Zm5 4h4" /></>,
    settings: <><path d="m10 2-1 3-3 1-3-1-1 5 3 2-1 4 4 4 4-1 2 3 5-1-1-3 1-3 3-1-1-5-3 1-3-1-1-3Z" /><circle cx="12" cy="12" r="3" /></>,
    phone: <path d="M5 2 2 5c0 8 9 17 17 17l3-3-6-5-3 3-6-6 3-3-5-6Z" />,
    location: <><path d="M19 9c0 5-7 13-7 13S5 14 5 9a7 7 0 0 1 14 0Z" /><circle cx="12" cy="9" r="2" /></>,
    shield: <><path d="m12 2 9 4v6c0 5-9 10-9 10S3 17 3 12V6Z" /><path d="m8 12 3 3 5-6" /></>,
    check: <path d="m5 12 4 4L19 6" />,
    arrow: <path d="M3 12h18m-6-6 6 6-6 6" />,
    back: <path d="m15 5-7 7 7 7" />,
    down: <path d="m6 9 6 6 6-6" />,
    close: <path d="m6 6 12 12M6 18 18 6" />,
    smile: <><circle cx="12" cy="12" r="9" /><path d="M8 9h.01M16 9h.01M7 14c2 4 8 4 10 0" /></>,
};

export function Icon({ name, ...props }) {
    return <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" {...props}>{t(shapes[name] ?? shapes.user)}</svg>;
}
export function Tile({ name }) { return <span className="crm-icon-tile"><Icon name={name} /></span>; }
export function Tick({ green = false }) { return <span className={`crm-tick${green ? ' crm-tick-green' : ''}`}><Icon name="check" /></span>; }
export function Checklist({ items }) { return <ul className="crm-checklist">{items.map(item => <li key={item}><Tick /><span>{t(item)}</span></li>)}</ul>; }
export function Avatar({ name, image, large = false }) {
    const className = `crm-avatar${large ? ' crm-avatar-large' : ''}`;
    return image ? <img className={className} src={image} alt="" width={large ? 52 : 24} height={large ? 52 : 24} loading="lazy" /> : <span className={className} data-tone={name.charCodeAt(0) % 5} aria-hidden="true">{t(name.split(' ').map(word => word[0]).slice(0, 2).join(''))}</span>;
}

export function TabGroup({ items, selected, onChange, label, children }) {
    const prefix = useId();
    return <div className="crm-tab-group"><div className="crm-tab-list" role="tablist" aria-label={t(label)}>{items.map((item, index) => <button type="button" role="tab" key={item.id} id={`${prefix}-tab-${item.id}`} aria-selected={selected === item.id} aria-controls={`${prefix}-panel-${item.id}`} tabIndex={selected === item.id ? 0 : -1} onClick={() => onChange(item.id)} onKeyDown={event => {
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
        event.preventDefault();
        const next = event.key === 'Home' ? 0 : event.key === 'End' ? items.length - 1 : (index + (event.key === 'ArrowRight' ? 1 : -1) + items.length) % items.length;
        onChange(items[next].id);
        event.currentTarget.parentElement.children[next].focus();
    }}>{t(item.label)}</button>)}</div>{items.map(item => <div className="crm-tab-panel" role="tabpanel" key={item.id} id={`${prefix}-panel-${item.id}`} aria-labelledby={`${prefix}-tab-${item.id}`} hidden={selected !== item.id} tabIndex={0}>{t(children(item.id))}</div>)}</div>;
}
