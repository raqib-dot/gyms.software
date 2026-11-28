import React, { useCallback, useEffect, useRef, useState } from 'react';
import { ChevronLeft, ChevronRight, History } from 'lucide-react';

import { EmptyBlock } from './StaffBits';
import { fetchJson, withQuery } from '../services/staffApi';

/**
 * Reads the audit trail for the gym, narrowed to entries a staff account made.
 * Only field names are shown for edits — audit rows can hold hashes and tokens.
 */
export default function ActivityTab({ initial, url, windowDays }) {
    const [state, setState] = useState(initial);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);
    const abortRef = useRef(null);

    useEffect(() => () => abortRef.current?.abort(), []);

    const load = useCallback(async (params) => {
        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;
        setLoading(true);
        setError(null);

        try {
            setState(await fetchJson(withQuery(url, params), controller.signal));
        } catch (requestError) {
            if (requestError.name !== 'AbortError') {
                setError(requestError.message);
            }
        } finally {
            if (!controller.signal.aborted) {
                setLoading(false);
            }
        }
    }, [url]);

    const { pagination, filters, actors, rows } = state;

    return (
        <section className="stf-panel" data-loading={loading ? 'true' : 'false'}>
            <header className="stf-panel-head">
                <div>
                    <h2>Activity</h2>
                    <p>Changes staff accounts made in the last {windowDays} days.</p>
                </div>
                <select
                    className="stf-select"
                    value={filters.user ?? ''}
                    aria-label="Filter activity by staff member"
                    onChange={(event) => load({ user: event.target.value, page: 1 })}
                >
                    <option value="">Everyone</option>
                    {actors.map((actor) => (
                        <option key={actor.value} value={actor.value}>{actor.label}</option>
                    ))}
                </select>
            </header>

            {error && <p className="stf-error-text">{error}</p>}

            {rows.length === 0 && !loading
                ? (
                    <EmptyBlock
                        icon={History}
                        title="Nothing recorded yet"
                        body="Edits made from the dashboard show up here once staff start using it."
                    />
                )
                : (
                    <>
                        <div className="stf-table-scroll">
                            <table className="stf-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Who</th>
                                        <th scope="col">Did</th>
                                        <th scope="col">To</th>
                                        <th scope="col">Changed</th>
                                        <th scope="col">IP</th>
                                        <th scope="col">When</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {rows.map((entry) => (
                                        <tr key={entry.id}>
                                            <td className="stf-strong">{entry.actor}</td>
                                            <td>{entry.event}</td>
                                            <td>{entry.subject}</td>
                                            <td className="stf-quiet">
                                                {entry.fields.length > 0 ? entry.fields.join(', ') : '—'}
                                            </td>
                                            <td className="stf-quiet">{entry.ip ?? '—'}</td>
                                            <td className="stf-quiet">{entry.at_label}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        <footer className="stf-pager">
                            <span className="stf-quiet">
                                {pagination.total === 0
                                    ? 'No entries'
                                    : `${pagination.from}–${pagination.to} of ${pagination.total}`}
                            </span>
                            <div className="stf-pager-buttons">
                                <button
                                    type="button"
                                    className="stf-icon-button"
                                    aria-label="Previous page"
                                    disabled={loading || pagination.current_page <= 1}
                                    onClick={() => load({ user: filters.user ?? '', page: pagination.current_page - 1 })}
                                >
                                    <ChevronLeft size={16} aria-hidden="true" />
                                </button>
                                <span className="stf-quiet">Page {pagination.current_page} of {pagination.last_page}</span>
                                <button
                                    type="button"
                                    className="stf-icon-button"
                                    aria-label="Next page"
                                    disabled={loading || pagination.current_page >= pagination.last_page}
                                    onClick={() => load({ user: filters.user ?? '', page: pagination.current_page + 1 })}
                                >
                                    <ChevronRight size={16} aria-hidden="true" />
                                </button>
                            </div>
                        </footer>
                    </>
                )}
        </section>
    );
}
