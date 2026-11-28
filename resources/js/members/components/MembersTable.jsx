import React from 'react';
import { UsersRound } from 'lucide-react';
import { AccessBadge, AttendanceMeter, MemberAvatar, MembershipCell, StatusPill } from './MemberBits';
import RowActions from './RowActions';

const COLUMNS = ['Member', 'Membership', 'Access', 'Last check-in', 'Attendance', 'Joined', 'Status'];

export function EmptyState({ filtered, createUrl, onClear }) {
    return (
        <div className="mbr-empty">
            <UsersRound size={34} aria-hidden="true" />
            <h3>{filtered ? 'No members match these filters' : 'No members yet'}</h3>
            <p>
                {filtered
                    ? 'Widen the search or clear a filter to see more.'
                    : 'Members appear here once they are added or sign up online.'}
            </p>
            {filtered
                ? <button type="button" className="mbr-button mbr-button-secondary" onClick={onClear}>Clear all filters</button>
                : <a className="mbr-button mbr-button-primary" href={createUrl}>Add member</a>}
        </div>
    );
}

export default function MembersTable({ members, selectedIds, onToggle, onCheckIn, onDelete }) {
    return (
        <div className="mbr-table-scroll">
            <table className="mbr-table">
                <thead>
                    <tr>
                        <th className="mbr-col-check" scope="col">
                            <span className="mbr-sr-only">Select</span>
                        </th>
                        {COLUMNS.map((column) => <th key={column} scope="col">{column}</th>)}
                        <th className="mbr-col-actions" scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    {members.map((member) => (
                        <tr key={member.id} data-selected={selectedIds.has(member.id) ? 'true' : 'false'}>
                            <td className="mbr-col-check">
                                <input
                                    type="checkbox"
                                    className="mbr-checkbox"
                                    checked={selectedIds.has(member.id)}
                                    aria-label={`Select ${member.name}`}
                                    onChange={() => onToggle(member.id)}
                                />
                            </td>
                            <td>
                                <div className="mbr-member">
                                    <MemberAvatar member={member} />
                                    <div className="mbr-member-text">
                                        <a href={member.urls.show} className="mbr-member-name">{member.name}</a>
                                        <span className="mbr-member-email">{member.email}</span>
                                        <span className="mbr-member-id">ID: {member.member_number}</span>
                                    </div>
                                </div>
                            </td>
                            <td><MembershipCell membership={member.membership} /></td>
                            <td><AccessBadge access={member.access} /></td>
                            <td className="mbr-cell-quiet">{member.last_check_in.label}</td>
                            <td><AttendanceMeter attendance={member.attendance} /></td>
                            <td className="mbr-cell-quiet">{member.joined.label}</td>
                            <td><StatusPill status={member.status} /></td>
                            <td className="mbr-col-actions">
                                <RowActions member={member} onCheckIn={onCheckIn} onDelete={onDelete} />
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
