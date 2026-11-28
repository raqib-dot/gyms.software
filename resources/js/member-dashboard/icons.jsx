import React from 'react';

const paths = {
    home: <><path d="M3 10.5 12 3l9 7.5" /><path d="M5 9.5V21h14V9.5" /><path d="M9.5 21v-6h5v6" /></>,
    card: <><rect x="2.5" y="5" width="19" height="14" rx="2.5" /><path d="M2.5 9.5h19" /><path d="M6 14.5h4" /></>,
    chart: <><path d="M4 20V10" /><path d="M10 20V4" /><path d="M16 20v-8" /><path d="M22 20H2" /></>,
    invoice: <><path d="M6 2.5h9l4 4V21.5H6z" /><path d="M14.5 2.5v4.5H19" /><path d="M9 12h6" /><path d="M9 16h6" /></>,
    user: <><circle cx="12" cy="8" r="3.5" /><path d="M5 20.5c.8-3.5 3.5-5.5 7-5.5s6.2 2 7 5.5" /></>,
    headset: <><path d="M4.5 13.5v-2a7.5 7.5 0 0 1 15 0v2" /><rect x="3" y="13" width="4" height="6" rx="1.6" /><rect x="17" y="13" width="4" height="6" rx="1.6" /></>,
    calendar: <><rect x="3" y="5" width="18" height="16" rx="2.5" /><path d="M3 9.5h18" /><path d="M8 2.5V6" /><path d="M16 2.5V6" /></>,
    calendarPlus: <><rect x="3" y="5" width="18" height="16" rx="2.5" /><path d="M3 9.5h18" /><path d="M8 2.5V6" /><path d="M16 2.5V6" /><path d="M12 12.5v5" /><path d="M9.5 15h5" /></>,
    list: <><path d="M8.5 6h12" /><path d="M8.5 12h12" /><path d="M8.5 18h12" /><path d="M3.5 6h.01" /><path d="M3.5 12h.01" /><path d="M3.5 18h.01" /></>,
    logout: <><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" /><path d="m16 17 5-5-5-5" /><path d="M21 12H9" /></>,
    globe: <><circle cx="12" cy="12" r="9" /><path d="M3 12h18" /><path d="M12 3c2.6 2.5 3.9 5.5 3.9 9S14.6 18.5 12 21c-2.6-2.5-3.9-5.5-3.9-9S9.4 5.5 12 3Z" /></>,
    bell: <><path d="M18 9a6 6 0 1 0-12 0c0 5-2 6-2 6h16s-2-1-2-6" /><path d="M10 19a2.2 2.2 0 0 0 4 0" /></>,
    menu: <><path d="M4 7h16" /><path d="M4 12h16" /><path d="M4 17h16" /></>,
    close: <><path d="m6 6 12 12" /><path d="M18 6 6 18" /></>,
    chevronDown: <path d="m6 9.5 6 6 6-6" />,
    chevronRight: <path d="m9.5 6 6 6-6 6" />,
    chevronLeft: <path d="m14.5 6-6 6 6 6" />,
    flame: <path d="M12 3c1 2.6-.4 4.2-1.8 5.7C8.8 10.2 8 11.6 8 13.4a4 4 0 0 0 8 0c0-1.2-.4-2.4-1.1-3.3-.4.8-1 1.5-1.7 1.9.3-2.3-.3-5-1.6-6.9C11.3 4.5 11.5 3.7 12 3Z" />,
    fingerprint: <><path d="M7.5 7.2A6.5 6.5 0 0 1 18.5 12c0 2.8-.6 5.5-1.7 7.8" /><path d="M12 8.5A3.5 3.5 0 0 1 15.5 12c0 2.5-.5 4.9-1.5 7" /><path d="M12 12c0 2.5-.6 4.8-1.8 6.8" /><path d="M8.7 10.5a3.5 3.5 0 0 0-.2 1.5c0 1.9-.5 3.7-1.4 5.2" /><path d="M5.6 9A6.5 6.5 0 0 0 5.5 12c0 1.2-.2 2.4-.6 3.5" /></>,
    camera: <><path d="M4 7.5h2.5L8.5 5h7l2 2.5H20a1.5 1.5 0 0 1 1.5 1.5v9.5A1.5 1.5 0 0 1 20 20H4a1.5 1.5 0 0 1-1.5-1.5V9A1.5 1.5 0 0 1 4 7.5Z" /><circle cx="12" cy="13.5" r="3.4" /></>,
    arrowRight: <><path d="M4 12h16" /><path d="m14 6 6 6-6 6" /></>,
    check: <path d="m5 12.5 4.5 4.5L19 7.5" />,
    badgeCheck: <><path d="M12 2.6 14.4 5l3.3-.4.7 3.2 2.9 1.7-1.4 3 1.4 3-2.9 1.7-.7 3.2-3.3-.4L12 22.4 9.6 20l-3.3.4-.7-3.2L2.7 15.5l1.4-3-1.4-3 2.9-1.7.7-3.2L9.6 5 12 2.6Z" /><path d="m8.8 12.4 2.2 2.2 4.2-4.6" /></>,
    qr: <><rect x="3" y="3" width="7" height="7" rx="1" /><rect x="14" y="3" width="7" height="7" rx="1" /><rect x="3" y="14" width="7" height="7" rx="1" /><path d="M14 14h3v3h-3z" /><path d="M18 18h3v3h-3z" /></>,
    lock: <><rect x="4.5" y="10.5" width="15" height="10" rx="2" /><path d="M8 10.5V7.5a4 4 0 0 1 8 0v3" /></>,
    eye: <><path d="M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12Z" /><circle cx="12" cy="12" r="2.8" /></>,
    eyeOff: <><path d="M4 4l16 16" /><path d="M9.9 5.9A9.4 9.4 0 0 1 12 5.5c6 0 9.5 6.5 9.5 6.5a17 17 0 0 1-3.2 3.9" /><path d="M6.4 6.8A16.5 16.5 0 0 0 2.5 12S6 18.5 12 18.5a9.6 9.6 0 0 0 4-1" /><path d="M10 10.2a2.8 2.8 0 0 0 3.9 3.9" /></>,
    clock: <><circle cx="12" cy="12" r="9" /><path d="M12 7v5l3.5 2" /></>,
    gear: <><circle cx="12" cy="12" r="3" /><path d="M19.4 15a1.7 1.7 0 0 0 .34 1.87l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.7 1.7 0 0 0-1.87-.34 1.7 1.7 0 0 0-1 1.55V21a2 2 0 1 1-4 0v-.09A1.7 1.7 0 0 0 9 19.4a1.7 1.7 0 0 0-1.87.34l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.7 1.7 0 0 0 .34-1.87 1.7 1.7 0 0 0-1.55-1H3a2 2 0 1 1 0-4h.09A1.7 1.7 0 0 0 4.6 9a1.7 1.7 0 0 0-.34-1.87l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.7 1.7 0 0 0 1.87.34H9a1.7 1.7 0 0 0 1-1.55V3a2 2 0 1 1 4 0v.09a1.7 1.7 0 0 0 1 1.55 1.7 1.7 0 0 0 1.87-.34l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.7 1.7 0 0 0-.34 1.87v.05a1.7 1.7 0 0 0 1.55 1H21a2 2 0 1 1 0 4h-.09a1.7 1.7 0 0 0-1.55 1Z" /></>,
    external: <><path d="M14 4h6v6" /><path d="m20 4-8.5 8.5" /><path d="M19 13.5V19a1.5 1.5 0 0 1-1.5 1.5H5A1.5 1.5 0 0 1 3.5 19V6.5A1.5 1.5 0 0 1 5 5h5.5" /></>,
    dumbbell: <><path d="M6.5 6.5v11" /><path d="M17.5 6.5v11" /><path d="M3 9v6" /><path d="M21 9v6" /><path d="M6.5 12h11" /></>,
    download: <><path d="M12 3.5v11" /><path d="m7.5 10.5 4.5 4.5 4.5-4.5" /><path d="M4.5 20.5h15" /></>,
    expand: <><path d="M14.5 3.5h6v6" /><path d="m20.5 3.5-6.5 6.5" /><path d="M9.5 20.5h-6v-6" /><path d="m3.5 20.5 6.5-6.5" /></>,
    shield: <><path d="M12 2.8 4.5 5.6v5.6c0 4.6 3 8.4 7.5 9.9 4.5-1.5 7.5-5.3 7.5-9.9V5.6L12 2.8Z" /><path d="m8.8 11.8 2.2 2.2 4.2-4.4" /></>,
    keypad: <><circle cx="6" cy="6" r="1.4" /><circle cx="12" cy="6" r="1.4" /><circle cx="18" cy="6" r="1.4" /><circle cx="6" cy="12" r="1.4" /><circle cx="12" cy="12" r="1.4" /><circle cx="18" cy="12" r="1.4" /><circle cx="6" cy="18" r="1.4" /><circle cx="12" cy="18" r="1.4" /><circle cx="18" cy="18" r="1.4" /></>,
    bank: <><path d="M3.5 9.5 12 4l8.5 5.5" /><path d="M4.5 9.5h15V11h-15z" /><path d="M6.5 11v6.5" /><path d="M12 11v6.5" /><path d="M17.5 11v6.5" /><path d="M4 20h16" /></>,
    mail: <><rect x="2.5" y="5" width="19" height="14" rx="2.5" /><path d="m3.5 7 8.5 6.5L20.5 7" /></>,
    phone: <path d="M5.5 3.5h3l1.5 4-2 1.5a12.5 12.5 0 0 0 5.5 5.5l1.5-2 4 1.5v3a2 2 0 0 1-2.2 2A16.5 16.5 0 0 1 3.5 5.7a2 2 0 0 1 2-2.2Z" />,
    pencil: <><path d="M4 20h4L20 8l-4-4L4 16v4Z" /><path d="m13.5 6.5 4 4" /></>,
    search: <><circle cx="11" cy="11" r="6.5" /><path d="m15.8 15.8 4.7 4.7" /></>,
    pin: <><path d="M12 21.5s-7-6.1-7-11a7 7 0 0 1 14 0c0 4.9-7 11-7 11Z" /><circle cx="12" cy="10.5" r="2.6" /></>,
    levels: <><path d="M4.5 19.5v-4" /><path d="M9.5 19.5v-7" /><path d="M14.5 19.5V9" /><path d="M19.5 19.5V5.5" /></>,
    apple: <path d="M16.6 12.9c0-2.2 1.8-3.3 1.9-3.3-1-1.5-2.6-1.7-3.2-1.8-1.4-.1-2.7.8-3.4.8-.7 0-1.8-.8-2.9-.8-1.5 0-2.9.9-3.7 2.2-1.6 2.7-.4 6.8 1.1 9 .7 1.1 1.6 2.3 2.8 2.3 1.1 0 1.5-.7 2.9-.7s1.7.7 2.9.7c1.2 0 2-1.1 2.7-2.2.9-1.2 1.2-2.4 1.2-2.5-.1 0-2.3-.9-2.3-3.7ZM14.4 5.9c.6-.8 1-1.8.9-2.9-.9 0-2 .6-2.6 1.4-.6.7-1.1 1.8-1 2.8 1 .1 2.1-.5 2.7-1.3Z" />,
    paperclip: <path d="m20.5 11.5-8 8a5 5 0 0 1-7-7l8.5-8.5a3.3 3.3 0 0 1 4.7 4.7L10.4 17a1.7 1.7 0 0 1-2.4-2.4l7.5-7.6" />,
    upload: <><path d="M12 15.5v-11" /><path d="m7.5 8.5 4.5-4.5 4.5 4.5" /><path d="M4.5 20.5h15" /></>,
    zap: <path d="M13 2.5 4.5 13.5H11l-1 8 8.5-11H13l1-8Z" />,
    bulb: <><path d="M9 18.5h6" /><path d="M10 21.5h4" /><path d="M8.5 14.5a5.8 5.8 0 1 1 7 0c-.9.7-1.5 1.4-1.5 2.5v.5h-4v-.5c0-1.1-.6-1.8-1.5-2.5Z" /></>,
    send: <><path d="M21 3.5 10 14.5" /><path d="M21 3.5 14 20.5l-4-6-6-4Z" /></>,
    file: <><path d="M6 2.5h9l4 4V21.5H6z" /><path d="M14.5 2.5v4.5H19" /></>,
};

export default function Icon({ name, size = 20, filled = false, strokeWidth = 1.8, className }) {
    const body = paths[name];
    if (!body) {
        return null;
    }

    return (
        <svg
            className={className}
            width={size}
            height={size}
            viewBox="0 0 24 24"
            fill={filled ? 'currentColor' : 'none'}
            stroke={filled ? 'none' : 'currentColor'}
            strokeWidth={filled ? undefined : strokeWidth}
            strokeLinecap="round"
            strokeLinejoin="round"
            aria-hidden="true"
        >
            {body}
        </svg>
    );
}
