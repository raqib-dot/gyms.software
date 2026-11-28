import React, { useState } from 'react';
import { ArrowRight, Building2, MoreVertical } from 'lucide-react';
import { EmptyState, Panel, Skeleton } from './Panel';
import { formatCurrency, formatDate, formatNumber, titleize } from './formatters';

const statusClass = {
    active: 'is-active',
    trial: 'is-trial',
    pending_setup: 'is-warning',
    suspended: 'is-danger',
    cancelled: 'is-muted',
};

export default function RecentGymsTable({ gyms = [], loading }) {
    const [openMenu, setOpenMenu] = useState(null);
    const openGym = (gym) => {
        const route = gym.routes?.view ?? gym.route;
        if (route) {
            window.location.href = route;
        }
    };

    return (
        <Panel
            title="Recently Registered Gyms"
            className="ad-panel-table"
            action={<a className="ad-text-link" href="/super-admin/gyms">View all gyms</a>}
        >
            {loading && gyms.length === 0 ? (
                <Skeleton rows={7} />
            ) : gyms.length === 0 ? (
                <EmptyState
                    icon={Building2}
                    title="Your platform has no gyms yet"
                    body="Add the first gym to start tracking members, memberships, and revenue."
                    action={<a className="ad-empty-action" href="/super-admin/gyms/create">Add New Gym <ArrowRight size={15} aria-hidden="true" /></a>}
                />
            ) : (
                <>
                    <div className="ad-table-wrap">
                        <table className="ad-table">
                            <thead>
                                <tr>
                                    <th>Gym</th>
                                    <th>Location</th>
                                    <th>Owner</th>
                                    <th>Plan</th>
                                    <th>Members</th>
                                    <th>MRR</th>
                                    <th>Status</th>
                                    <th>Joined</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {gyms.map((gym) => (
                                    <tr
                                        className="is-clickable"
                                        key={gym.id}
                                        tabIndex={0}
                                        onClick={() => openGym(gym)}
                                        onKeyDown={(event) => {
                                            if (event.key === 'Enter' || event.key === ' ') {
                                                event.preventDefault();
                                                openGym(gym);
                                            }
                                        }}
                                    >
                                        <td><a href={gym.routes?.view ?? gym.route} className="ad-table-strong" onClick={(event) => event.stopPropagation()}>{gym.name}</a></td>
                                        <td>{gym.location}</td>
                                        <td>
                                            <span className="ad-owner">
                                                <span>{gym.ownerInitials ?? 'SA'}</span>
                                                {gym.ownerName}
                                            </span>
                                        </td>
                                        <td><span className={`ad-plan plan-${String(gym.plan).toLowerCase().replace(/\s+/g, '-')}`}>{gym.plan}</span></td>
                                        <td>{formatNumber(gym.activeMembers)}</td>
                                        <td>{formatCurrency(gym.mrr, gym.currency ?? 'GBP')}</td>
                                        <td><span className={`ad-status ${statusClass[gym.status] ?? 'is-muted'}`}>{titleize(gym.status)}</span></td>
                                        <td>{formatDate(gym.joinedAt)}</td>
                                        <td className="ad-actions-cell" onClick={(event) => event.stopPropagation()}>
                                            <button
                                                type="button"
                                                className="ad-icon-button"
                                                aria-label={`Actions for ${gym.name}`}
                                                aria-expanded={openMenu === gym.id}
                                                onClick={() => setOpenMenu(openMenu === gym.id ? null : gym.id)}
                                            >
                                                <MoreVertical size={16} aria-hidden="true" />
                                            </button>
                                            {openMenu === gym.id && (
                                                <div className="ad-row-menu" role="menu">
                                                    <a role="menuitem" href={gym.routes?.view}>View Gym</a>
                                                    <a role="menuitem" href={gym.routes?.edit}>Edit Gym</a>
                                                    <a role="menuitem" href={gym.routes?.billing}>View Billing</a>
                                                    {gym.permissions?.impersonate && gym.routes?.impersonate && (
                                                        <a role="menuitem" href={gym.routes.impersonate}>Magic SSO / Impersonate</a>
                                                    )}
                                                    {gym.permissions?.suspend && (
                                                        <a role="menuitem" href={gym.routes?.edit}>{gym.status === 'suspended' ? 'Reactivate' : 'Suspend'}</a>
                                                    )}
                                                </div>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <div className="ad-table-footer">
                        <span>Showing {formatNumber(gyms.length)} of {formatNumber(gyms.length)} gyms</span>
                        <a href="/super-admin/gyms">Open gym directory</a>
                    </div>
                </>
            )}
        </Panel>
    );
}
