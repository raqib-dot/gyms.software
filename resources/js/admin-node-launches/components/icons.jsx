import React from 'react';

const base = (size) => ({
    width: size,
    height: size,
    viewBox: '0 0 24 24',
    fill: 'none',
    stroke: 'currentColor',
    strokeWidth: 2,
    strokeLinecap: 'round',
    strokeLinejoin: 'round',
    'aria-hidden': true,
});

export const IconSearch = ({ size = 15 }) => (
    <svg {...base(size)}><circle cx="11" cy="11" r="7" /><path d="m20 20-3.5-3.5" /></svg>
);

export const IconX = ({ size = 13 }) => (
    <svg {...base(size)}><path d="M18 6 6 18M6 6l12 12" /></svg>
);

export const IconChevronDown = ({ size = 14 }) => (
    <svg {...base(size)}><path d="m6 9 6 6 6-6" /></svg>
);

export const IconChevronLeft = ({ size = 15 }) => (
    <svg {...base(size)}><path d="m15 18-6-6 6-6" /></svg>
);

export const IconChevronRight = ({ size = 15 }) => (
    <svg {...base(size)}><path d="m9 18 6-6-6-6" /></svg>
);

export const IconArrowDown = ({ size = 12 }) => (
    <svg {...base(size)}><path d="M12 5v14M19 12l-7 7-7-7" /></svg>
);

export const IconArrowUp = ({ size = 12 }) => (
    <svg {...base(size)}><path d="M12 19V5M5 12l7-7 7 7" /></svg>
);

export const IconArrowUpDown = ({ size = 12 }) => (
    <svg {...base(size)}><path d="m21 16-4 4-4-4M17 20V4M3 8l4-4 4 4M7 4v16" /></svg>
);

export const IconDownload = ({ size = 15 }) => (
    <svg {...base(size)}><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3" /></svg>
);

export const IconRocket = ({ size = 15 }) => (
    <svg {...base(size)}>
        <path d="M4.5 16.5c-1.5 1.26-2 5-2 5s3.74-.5 5-2c.71-.84.7-2.13-.09-2.91a2.18 2.18 0 0 0-2.91-.09z" />
        <path d="M12 15l-3-3a22 22 0 0 1 2-3.95A12.88 12.88 0 0 1 22 2c0 2.72-.78 7.5-6 11a22.35 22.35 0 0 1-4 2z" />
        <path d="M9 12H4s.55-3.03 2-4c1.62-1.08 5 0 5 0M12 15v5s3.03-.55 4-2c1.08-1.62 0-5 0-5" />
    </svg>
);

export const IconFilter = ({ size = 15 }) => (
    <svg {...base(size)}><path d="M22 3H2l8 9.46V19l4 2v-8.54L22 3z" /></svg>
);

export const IconCalendar = ({ size = 14 }) => (
    <svg {...base(size)}><rect x="3" y="4" width="18" height="18" rx="2" /><path d="M16 2v4M8 2v4M3 10h18" /></svg>
);

export const IconBox = ({ size = 18 }) => (
    <svg {...base(size)}>
        <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z" />
        <path d="M3.27 6.96 12 12.01l8.73-5.05M12 22.08V12" />
    </svg>
);

export const IconPlayCircle = ({ size = 18 }) => (
    <svg {...base(size)}><circle cx="12" cy="12" r="10" /><path d="m10 8 6 4-6 4V8z" /></svg>
);

export const IconCheck = ({ size = 18 }) => (
    <svg {...base(size)}><path d="M20 6 9 17l-5-5" /></svg>
);

export const IconAlertTriangle = ({ size = 18 }) => (
    <svg {...base(size)}><path d="m10.29 3.86-8.47 14.14A2 2 0 0 0 3.53 21h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4M12 17h.01" /></svg>
);

export const IconLayers = ({ size = 15 }) => (
    <svg {...base(size)}><path d="m12 2 10 5-10 5L2 7l10-5zM2 17l10 5 10-5M2 12l10 5 10-5" /></svg>
);

export const IconMore = ({ size = 15 }) => (
    <svg width={size} height={size} viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
        <circle cx="5" cy="12" r="1.8" /><circle cx="12" cy="12" r="1.8" /><circle cx="19" cy="12" r="1.8" />
    </svg>
);

export const IconEye = ({ size = 14 }) => (
    <svg {...base(size)}><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z" /><circle cx="12" cy="12" r="3" /></svg>
);

export const IconExternal = ({ size = 14 }) => (
    <svg {...base(size)}><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6M15 3h6v6M10 14 21 3" /></svg>
);

export const IconServer = ({ size = 14 }) => (
    <svg {...base(size)}><rect x="2" y="2" width="20" height="8" rx="2" /><rect x="2" y="14" width="20" height="8" rx="2" /><path d="M6 6h.01M6 18h.01" /></svg>
);

export const IconCopy = ({ size = 13 }) => (
    <svg {...base(size)}><rect x="9" y="9" width="11" height="11" rx="2" /><path d="M5 15V5a2 2 0 0 1 2-2h10" /></svg>
);

export const IconCheckSmall = ({ size = 13 }) => (
    <svg {...base(size)}><path d="M20 6 9 17l-5-5" /></svg>
);

export const IconRefresh = ({ size = 14 }) => (
    <svg {...base(size)}><path d="M21 12a9 9 0 1 1-2.64-6.36M21 3v6h-6" /></svg>
);

export const IconBroom = ({ size = 14 }) => (
    <svg {...base(size)}><path d="m19.36 2.72 1.92 1.92-8.5 8.5-1.92-1.92 8.5-8.5zM10.5 11.5 4 18v2h2l6.5-6.5M4 20l3-3" /></svg>
);

export const IconBuilding = ({ size = 14 }) => (
    <svg {...base(size)}><rect x="4" y="2" width="16" height="20" rx="2" /><path d="M9 22v-4h6v4M8 6h.01M16 6h.01M12 6h.01M12 10h.01M12 14h.01M16 10h.01M16 14h.01M8 10h.01M8 14h.01" /></svg>
);

export const IconInfo = ({ size = 14 }) => (
    <svg {...base(size)}><circle cx="12" cy="12" r="10" /><path d="M12 16v-4M12 8h.01" /></svg>
);
