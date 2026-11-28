import React, { useEffect, useRef, useState } from 'react';
import { Search } from 'lucide-react';
import { Badge, Spinner } from '../../admin-system-settings/components/ui.jsx';
import { Drawer, formatDate, formatNumber } from './shared.jsx';

const ASSIGNMENT_TONES = { active: 'green', trial: 'purple', cancelled: 'neutral' };

/**
 * Assigned gyms for one package: current + historical assignments, plus a
 * gym search to assign the package. Assigning replaces the gym's previous
 * email package; cancelling drops the gym back to its SaaS-package limit.
 */
export default function AssignmentsDrawer({
    open,
    row,
    assignments,
    loading,
    busyId,
    onClose,
    onSearchGyms,
    onAssign,
    onCancelAssignment,
}) {
    const [term, setTerm] = useState('');
    const [results, setResults] = useState(null);
    const [searching, setSearching] = useState(false);
    const debounceRef = useRef(null);

    useEffect(() => {
        if (!open) {
            setTerm('');
            setResults(null);
        }
    }, [open]);

    const runSearch = (value) => {
        setTerm(value);
        window.clearTimeout(debounceRef.current);
        debounceRef.current = window.setTimeout(async () => {
            setSearching(true);
            try {
                const gyms = await onSearchGyms(value);
                setResults(gyms);
            } catch {
                setResults([]);
            } finally {
                setSearching(false);
            }
        }, 300);
    };

    const assignable = row && ['active', 'trial'].includes(row.status);

    return (
        <Drawer
            open={open}
            title={row ? `${row.name} — Assigned Gyms` : 'Assigned Gyms'}
            subtitle={row
                ? `${formatNumber(row.assignedGyms)} current assignment${row.assignedGyms === 1 ? '' : 's'}`
                : undefined}
            labelId="epk-assignments-title"
            onClose={() => onClose()}
        >
            {assignable ? (
                <section className="epk-form-section" aria-labelledby="epk-assign-search-title">
                    <h3 id="epk-assign-search-title">Assign to a gym</h3>
                    <label className="epk-search" style={{ maxWidth: 'none' }}>
                        <Search size={14} aria-hidden="true" />
                        <input
                            type="search"
                            value={term}
                            placeholder="Search gyms by name..."
                            aria-label="Search gyms to assign this package"
                            onChange={(event) => runSearch(event.target.value)}
                        />
                        {searching ? <Spinner size={13} /> : null}
                    </label>
                    {results !== null ? (
                        results.length === 0 ? (
                            <p className="epk-field-hint">No gyms match that search.</p>
                        ) : (
                            <div className="epk-gym-results">
                                {results.map((gym) => (
                                    <button
                                        key={gym.id}
                                        type="button"
                                        className="epk-gym-result"
                                        disabled={busyId === `gym-${gym.id}`}
                                        onClick={() => onAssign(gym)}
                                    >
                                        <strong>{gym.name}</strong>
                                        <span>
                                            {gym.currentPackage
                                                ? `On ${gym.currentPackage} — assigning replaces it`
                                                : 'No email package yet'}
                                        </span>
                                    </button>
                                ))}
                            </div>
                        )
                    ) : null}
                    {row?.status === 'trial' ? (
                        <p className="epk-field-hint">
                            Assignments to this package run as {row.trialDays}-day trials and expire automatically.
                            A gym can use the trial once.
                        </p>
                    ) : null}
                </section>
            ) : (
                <p className="epk-field-hint">
                    Only active or trial packages can be assigned to gyms.
                </p>
            )}

            <section className="epk-form-section" aria-labelledby="epk-assign-list-title">
                <h3 id="epk-assign-list-title">Assignments</h3>
                {loading ? (
                    <div className="epk-empty"><Spinner size={16} /></div>
                ) : (!assignments || assignments.length === 0) ? (
                    <div className="epk-empty">No gyms have been assigned to this package.</div>
                ) : (
                    <div>
                        {assignments.map((assignment) => (
                            <div key={assignment.id} className="epk-assign-row">
                                <span className="epk-assign-meta">
                                    <strong>{assignment.gymName}</strong>
                                    <span>
                                        {formatNumber(assignment.usedThisMonth)}
                                        {assignment.limit !== null ? ` / ${formatNumber(assignment.limit)}` : ''} sent this month
                                        {' · since '}{formatDate(assignment.assignedAt)}
                                        {assignment.status === 'trial' && assignment.trialEndsAt
                                            ? ` · trial ends ${formatDate(assignment.trialEndsAt)}`
                                            : ''}
                                    </span>
                                </span>
                                <Badge tone={ASSIGNMENT_TONES[assignment.status] || 'neutral'}>
                                    {assignment.current || assignment.status === 'cancelled'
                                        ? assignment.status
                                        : 'expired'}
                                </Badge>
                                {assignment.current ? (
                                    <button
                                        type="button"
                                        className="sys-button-danger sys-button"
                                        disabled={busyId === `assignment-${assignment.id}`}
                                        onClick={() => onCancelAssignment(assignment)}
                                    >
                                        {busyId === `assignment-${assignment.id}` ? <Spinner size={12} /> : 'Cancel'}
                                    </button>
                                ) : null}
                            </div>
                        ))}
                    </div>
                )}
            </section>
        </Drawer>
    );
}
