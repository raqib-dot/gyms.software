import React from 'react';
import { CalendarClock } from 'lucide-react';

export default function InstalmentPlansPanel({ schedules, canCreate, busyAction, onCreate, onCancel }) {
    return (
        <div className="gcm-panel" id="gcs-instalments">
            <div className="gcm-toolbar">
                <h2 className="gcs-panel-title">Instalment plans</h2>
                <button
                    type="button"
                    className="gcm-button"
                    disabled={!canCreate}
                    title={canCreate ? undefined : 'Needs an active mandate and a connected account.'}
                    onClick={onCreate}
                >
                    <CalendarClock size={14} aria-hidden="true" />
                    Set up instalment plan
                </button>
            </div>

            <div className="gcm-table-scroll">
                <table className="gcm-table gcs-table">
                    <thead>
                        <tr>
                            <th>Plan</th>
                            <th>Status</th>
                            <th>Total</th>
                            <th>Instalments</th>
                            <th>Starts</th>
                            <th className="gcs-th-action">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        {schedules.length === 0 && (
                            <tr>
                                <td colSpan={6}>
                                    <div className="gcm-empty">
                                        <strong>No instalment plans</strong>
                                        Split a fixed amount into a run of Direct Debit collections on this member&apos;s mandate.
                                    </div>
                                </td>
                            </tr>
                        )}
                        {schedules.map((schedule) => (
                            <tr key={schedule.id}>
                                <td>
                                    <p className="gcm-cell-main">{schedule.name}</p>
                                    <p className="gcm-cell-sub">
                                        <span className="gcs-mono">{schedule.id}</span>
                                        {schedule.created_by && <> · by {schedule.created_by}</>}
                                    </p>
                                </td>
                                <td>
                                    <span className="gcm-badge" data-tone={schedule.status.tone}>{schedule.status.label}</span>
                                    {schedule.status_reason && <p className="gcm-cell-sub">{schedule.status_reason}</p>}
                                </td>
                                <td>{schedule.total}</td>
                                <td>
                                    <p className="gcm-cell-main">{schedule.count}</p>
                                    <p className="gcm-cell-sub">{schedule.cadence}</p>
                                </td>
                                <td>{schedule.start_date ?? '—'}</td>
                                <td className="gcs-td-action">
                                    {schedule.can_cancel && (
                                        <button
                                            type="button"
                                            className="gcm-row-button"
                                            disabled={busyAction === `cancel-schedule-${schedule.id}`}
                                            onClick={() => onCancel(schedule)}
                                        >
                                            Cancel
                                        </button>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}
