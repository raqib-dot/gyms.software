import { t } from '../marketing-i18n/translate';
import React from 'react';

const paths = {
    arrow: <path d="M4 12h16m-6-6 6 6-6 6" />,
    keypad: <>{t([5, 12, 19].flatMap(y => [5, 12, 19].map(x => <rect key={`${x}-${y}`} x={x - 1.6} y={y - 1.6} width="3.2" height="3.2" rx=".8" />)))}</>,
    qr: <><rect x="3" y="3" width="7" height="7" rx="1" /><rect x="14" y="3" width="7" height="7" rx="1" /><rect x="3" y="14" width="7" height="7" rx="1" /><path d="M14 14h3v3h-3zm6 0v3m-6 3h3m3 0h1v1" /></>,
    finger: <><path d="M3 10a9 9 0 0 1 17-2M2 14v2M6 18c1-2 1-4 1-6a5 5 0 0 1 10 0v3M10 19c.8-2.5 1-5 1-7a1 1 0 0 1 2 0c0 5-.5 7-1 9M17 19l-1 3M5 7a8 8 0 0 1 14 5v3M6 22l1-2" /></>,
    rfid: <><path d="m9 5 8 5v10l-8-5V5ZM9 8 4 5v10l5 3m9-13a6 6 0 0 1 3 10M16 7a3 3 0 0 1 2 5" /></>,
    turnstile: <><rect x="3" y="8" width="4" height="9" rx="1" /><rect x="17" y="8" width="4" height="9" rx="1" /><path d="M7 11h10m-5 0v7m0-7 3-5" /></>,
    camera: <><path d="M3 6h5l2-3h4l2 3h5v15H3V6Z" /><circle cx="12" cy="13" r="4" /><path d="M18 9h.01" /></>,
    users: <><circle cx="9" cy="7" r="3" /><path d="M3 20v-3a6 6 0 0 1 12 0v3H3ZM16 4a3 3 0 0 1 0 6m2 3a5 5 0 0 1 3 5v2h-3" /></>,
    shield: <><path d="m12 3 8 3v6c0 5-8 9-8 9s-8-4-8-9V6l8-3Z" /><path d="m8 12 3 3 5-6" /></>,
    lock: <><rect x="4" y="10" width="16" height="11" rx="2" /><path d="M8 10V7a4 4 0 0 1 8 0v3M12 14v3" /></>,
    clock: <><circle cx="12" cy="12" r="9" /><path d="M12 6v6l4 2" /></>,
    scan: <><path d="M8 3H3v5m13-5h5v5M3 16v5h5m13-5v5h-5M3 12h18" /><circle cx="12" cy="7" r="2" /><path d="M8 18a4 4 0 0 1 8 0" /></>,
    search: <><circle cx="10" cy="10" r="6" /><path d="m15 15 5 5" /></>,
    home: <><path d="m3 10 9-7 9 7v11H3V10Z" /><path d="M9 21v-8h6v8" /></>,
    heart: <path d="M20 5a5 5 0 0 0-8 1 5 5 0 0 0-8-1c-4 4 0 9 8 15 8-6 12-11 8-15Z" />,
    check: <path d="m5 12 4 4L19 6" />,
};

export function Icon({ name, className = '' }) {
    return <svg className={className} width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">{t(paths[name] ?? paths.shield)}</svg>;
}
export function Tile({ name }) {
    return <span className="ac-icon-tile"><Icon name={name} /></span>;
}
export function Check({ solid = false }) {
    return <span className={`ac-check${solid ? ' ac-check-solid' : ''}`} aria-hidden="true"><Icon name="check" /></span>;
}
export function Checklist({ items }) {
    return <ul className="ac-checklist">{items.map(item => <li key={item}><Check /><span>{t(item)}</span></li>)}</ul>;
}
export function Eyebrow({ children }) {
    return <span className="ac-eyebrow"><span aria-hidden="true">✦</span>{t(children)}</span>;
}
