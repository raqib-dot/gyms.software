import React from 'react';
import { Building2, FolderOpen, RefreshCw } from 'lucide-react';
import { formatNumber } from '../../admin-server-nodes/formatters';
import { postForm } from '../actions';

export default function TenantsCard({ node, tenants, urls, csrf }) {
    return (
        <section className="snv-card snv-tenants">
            <header className="snv-card-head snv-panel-pad">
                <h2><Building2 size={16} aria-hidden="true" /> Hosted Tenants</h2>
                {node.isAdmin ? (
                    <span className="snv-head-hint">Admin-local tenants use <code>server_node_id = null</code></span>
                ) : null}
                {urls.fetchGymStats ? (
                    <button type="button" className="snv-btn snv-btn-outline snv-btn-sm" onClick={() => postForm(urls.fetchGymStats, csrf)}>
                        <RefreshCw size={13} aria-hidden="true" />
                        Refresh Gym Stats
                    </button>
                ) : null}
            </header>

            {tenants.length === 0 ? (
                <div className="snv-tenants-empty">
                    <span className="snv-empty-art" aria-hidden="true"><FolderOpen size={30} /></span>
                    <p>No tenants hosted on this server.</p>
                    <small>Tenants assigned to this node will appear here.</small>
                </div>
            ) : (
                <div className="snv-table-scroll">
                    <table className="snv-table">
                        <thead>
                            <tr>
                                <th>Gym</th>
                                <th>Users</th>
                                <th>Members</th>
                                <th>Active Memberships</th>
                                <th>Status</th>
                                <th><span className="snv-sr-only">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            {tenants.map((tenant) => (
                                <tr key={tenant.id}>
                                    <td className="snv-cell-strong">{tenant.name}</td>
                                    <td>{formatNumber(tenant.users)}</td>
                                    <td>{tenant.members != null ? formatNumber(tenant.members) : '—'}</td>
                                    <td>{tenant.activeMemberships != null ? formatNumber(tenant.activeMemberships) : '—'}</td>
                                    <td>
                                        <span className={`snv-badge ${tenant.isActive ? 'is-green' : 'is-rose'}`}>
                                            {tenant.isActive ? 'Active' : 'Inactive'}
                                        </span>
                                    </td>
                                    <td className="snv-cell-actions">
                                        <a href={tenant.viewUrl}>View</a>
                                        <a href={tenant.moveUrl}>Move</a>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}
