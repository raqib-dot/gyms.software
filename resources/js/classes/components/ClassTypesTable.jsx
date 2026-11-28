import React from 'react';
import { LayoutGrid, Pencil, Trash2 } from 'lucide-react';

export default function ClassTypesTable({ types = [], permissions = {}, csrf, createUrl }) {
    if (types.length === 0) {
        return (
            <div className="cls-empty">
                <LayoutGrid size={34} aria-hidden="true" />
                <p className="cls-empty-title">No class types match this view</p>
                <p className="cls-empty-sub">Class types are the templates you schedule sessions from.</p>
                {permissions.create && createUrl && (
                    <a className="cls-button cls-button-primary" href={createUrl}>Create a class</a>
                )}
            </div>
        );
    }

    return (
        <div className="cls-table-scroll">
            <table className="cls-table">
                <thead>
                    <tr>
                        <th scope="col">Class</th>
                        <th scope="col">Duration</th>
                        <th scope="col">Capacity</th>
                        <th scope="col">Booking</th>
                        <th scope="col">Upcoming</th>
                        <th scope="col">Status</th>
                        {permissions.create && <th scope="col"><span className="cls-sr-only">Actions</span></th>}
                    </tr>
                </thead>
                <tbody>
                    {types.map((type) => (
                        <tr key={type.id}>
                            <td>
                                <a className="cls-table-name" href={type.url}>
                                    <span className="cls-dot" style={{ '--cls-session-color': type.color }} aria-hidden="true" />
                                    {type.name}
                                </a>
                                {type.category_label && (
                                    <span className="cls-table-sub">{type.category_label}</span>
                                )}
                            </td>
                            <td>{type.duration_minutes > 0 ? `${type.duration_minutes} min` : <span className="cls-muted">—</span>}</td>
                            <td>{type.capacity ?? <span className="cls-muted">Unlimited</span>}</td>
                            <td>
                                {type.requires_booking ? 'Booking required' : 'Drop in'}
                                {type.allows_waitlist && <span className="cls-table-sub">Waitlist on</span>}
                            </td>
                            <td>
                                {type.upcoming_sessions > 0
                                    ? `${type.upcoming_sessions} ${type.upcoming_sessions === 1 ? 'session' : 'sessions'}`
                                    : <span className="cls-muted">None booked in</span>}
                            </td>
                            <td>
                                <span className="cls-pill" data-status={type.is_active ? 'scheduled' : 'cancelled'}>
                                    {type.is_active ? 'Active' : 'Off'}
                                </span>
                            </td>
                            {permissions.create && (
                                <td className="cls-table-actions">
                                    <a className="cls-icon-button" href={type.edit_url} title={`Edit ${type.name}`}>
                                        <Pencil size={14} aria-hidden="true" />
                                        <span className="cls-sr-only">Edit {type.name}</span>
                                    </a>
                                    <form
                                        method="POST"
                                        action={type.delete_url}
                                        onSubmit={(event) => {
                                            const message = type.upcoming_sessions > 0
                                                ? `Delete ${type.name}? Its ${type.upcoming_sessions} upcoming ${type.upcoming_sessions === 1 ? 'session is' : 'sessions are'} cancelled too, and anyone booked in is told.`
                                                : `Delete ${type.name}?`;

                                            if (!window.confirm(message)) {
                                                event.preventDefault();
                                            }
                                        }}
                                    >
                                        <input type="hidden" name="_token" value={csrf} />
                                        <input type="hidden" name="_method" value="DELETE" />
                                        <button type="submit" className="cls-icon-button cls-icon-danger" title={`Delete ${type.name}`}>
                                            <Trash2 size={14} aria-hidden="true" />
                                            <span className="cls-sr-only">Delete {type.name}</span>
                                        </button>
                                    </form>
                                </td>
                            )}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
