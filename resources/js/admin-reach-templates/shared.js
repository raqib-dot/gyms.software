// Shared labels and helpers for the Email Templates island.

export const CATEGORY_META = {
    onboarding: { label: 'Onboarding', tone: 'blue' },
    account: { label: 'Account', tone: 'cyan' },
    verification: { label: 'Verification', tone: 'green' },
    membership: { label: 'Membership', tone: 'purple' },
    messaging: { label: 'Messaging', tone: 'amber' },
    marketing: { label: 'Marketing', tone: 'pink' },
    announcement: { label: 'Announcement', tone: 'pink' },
    custom: { label: 'Custom', tone: 'slate' },
    system: { label: 'System', tone: 'slate' },
};

export const TYPE_LABELS = {
    system: 'System',
    transactional: 'Transactional',
    custom: 'Custom',
    marketing: 'Marketing',
};

export const categoryLabel = (category) => CATEGORY_META[category]?.label || category;

export const relativeTime = (iso) => {
    if (!iso) {
        return '—';
    }
    const then = new Date(iso).getTime();
    if (Number.isNaN(then)) {
        return '—';
    }
    const seconds = Math.max(0, Math.round((Date.now() - then) / 1000));
    if (seconds < 60) {
        return 'just now';
    }
    const minutes = Math.round(seconds / 60);
    if (minutes < 60) {
        return `${minutes}m ago`;
    }
    const hours = Math.round(minutes / 60);
    if (hours < 24) {
        return `${hours}h ago`;
    }
    const days = Math.round(hours / 24);
    if (days < 30) {
        return `${days} ${days === 1 ? 'day' : 'days'} ago`;
    }
    const months = Math.round(days / 30);
    if (months < 12) {
        return `${months} ${months === 1 ? 'month' : 'months'} ago`;
    }
    const years = Math.round(months / 12);
    return `${years} ${years === 1 ? 'year' : 'years'} ago`;
};

export const exactTime = (iso) => {
    if (!iso) {
        return '';
    }
    const date = new Date(iso);
    return Number.isNaN(date.getTime()) ? '' : date.toLocaleString();
};

// Render a subject pattern with {{placeholders}} highlighted. Returns an
// array of strings / marked segments for JSX interpolation.
export const splitSubject = (subject) => {
    if (!subject) {
        return [];
    }
    return subject.split(/(\{\{[^}]+\}\})/g).filter(Boolean).map((part) => ({
        text: part,
        isToken: /^\{\{[^}]+\}\}$/.test(part),
    }));
};
