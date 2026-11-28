import React from 'react';

const paths = {
    arrow: <path d="M4 12h16m-6-6 6 6-6 6" />,
    check: <path d="m5 12 4 4L19 6" />,
    plus: <path d="M12 5v14M5 12h14" />,
    basic: <><path d="m8 3 4 2 4-2 5 4-3 4-2-1v11H8V10l-2 1-3-4Z" /></>,
    crown: <><path d="m3 7 4 4 5-7 5 7 4-4-2 11H5Z" /><path d="M6 21h12" /></>,
    building: <><path d="M3 21V3h11v18M14 9h7v12M1 21h22M7 7h3M7 11h3M7 15h3M7 21v-3h3v3M17 13h1m-1 4h1" /></>,
    grid: <><rect x="3" y="3" width="7" height="7" rx="1" /><rect x="14" y="3" width="7" height="7" rx="1" /><rect x="3" y="14" width="7" height="7" rx="1" /><rect x="14" y="14" width="7" height="7" rx="1" /></>,
    users: <><circle cx="9" cy="8" r="3" /><path d="M3 21v-3a6 6 0 0 1 12 0v3m1-16a3 3 0 0 1 0 6m2 4a5 5 0 0 1 3 5" /></>,
    calendar: <><rect x="3" y="5" width="18" height="16" rx="2" /><path d="M7 3v4m10-4v4M3 11h18" /></>,
    card: <><rect x="2" y="4" width="20" height="16" rx="3" /><path d="M2 10h20M6 16h4" /></>,
    chart: <><path d="M4 3v18h17M8 16v-5m5 5V7m5 9v-7" /></>,
    search: <><circle cx="10" cy="10" r="6" /><path d="m15 15 5 5" /></>,
};

export default function PricingIcon({ name, className = '' }) {
    return <svg className={className} width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">{paths[name] ?? paths.grid}</svg>;
}
