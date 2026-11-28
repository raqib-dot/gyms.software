import { useMemo, useState } from 'react';

export const DEFAULT_FILTERS = { search: '', role: '', status: '', sort: 'name_asc' };

export const SORTS = [
    { value: 'name_asc', label: 'Name A–Z' },
    { value: 'name_desc', label: 'Name Z–A' },
    { value: 'recent', label: 'Recently signed in' },
    { value: 'joined_desc', label: 'Newest first' },
];

const nameOf = (person) => person.name.toLocaleLowerCase();
const timeOf = (stamp) => (stamp?.iso ? Date.parse(stamp.iso) : 0);

const COMPARATORS = {
    name_asc: (a, b) => nameOf(a).localeCompare(nameOf(b)),
    name_desc: (a, b) => nameOf(b).localeCompare(nameOf(a)),
    recent: (a, b) => timeOf(b.last_active) - timeOf(a.last_active),
    joined_desc: (a, b) => timeOf(b.joined) - timeOf(a.joined),
};

/**
 * The directory is filtered in the browser. A gym's staff list is the handful
 * of people who work there, so the whole list is on the page already and a
 * round trip per keystroke would only add lag.
 */
export function useDirectory(staff) {
    const [filters, setFilters] = useState(DEFAULT_FILTERS);

    const setFilter = (key, value) => setFilters((current) => ({ ...current, [key]: value }));
    const clearFilters = () => setFilters(DEFAULT_FILTERS);

    const rows = useMemo(() => {
        const term = filters.search.trim().toLocaleLowerCase();

        const matched = staff.filter((person) => {
            if (filters.role && person.role.key !== filters.role) {
                return false;
            }

            if (filters.status && person.status.key !== filters.status) {
                return false;
            }

            if (term === '') {
                return true;
            }

            return [person.name, person.email, person.phone, person.role.label]
                .filter(Boolean)
                .some((field) => String(field).toLocaleLowerCase().includes(term));
        });

        return matched.sort(COMPARATORS[filters.sort] ?? COMPARATORS.name_asc);
    }, [staff, filters]);

    const statusOptions = useMemo(() => {
        const seen = new Map();
        staff.forEach((person) => seen.set(person.status.key, person.status.label));

        return Array.from(seen, ([value, label]) => ({ value, label }));
    }, [staff]);

    const roleOptions = useMemo(() => {
        const seen = new Map();
        staff.forEach((person) => seen.set(person.role.key, person.role.label));

        return Array.from(seen, ([value, label]) => ({ value, label }));
    }, [staff]);

    const activeFilters = ['search', 'role', 'status'].filter((key) => filters[key] !== '').length;

    return { filters, setFilter, clearFilters, rows, statusOptions, roleOptions, activeFilters };
}

export const showStaffToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `stf-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.classList.add('is-visible'), 10);
    window.setTimeout(() => toast.remove(), 5000);
};
