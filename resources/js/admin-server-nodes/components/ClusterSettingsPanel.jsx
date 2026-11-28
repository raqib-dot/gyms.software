import React from 'react';
import { Settings2, ExternalLink } from 'lucide-react';

function ConfigRow({ label, children, mono = false }) {
    return (
        <div className="srv-config-row">
            <span>{label}</span>
            {mono ? <code>{children}</code> : <strong>{children}</strong>}
        </div>
    );
}

export default function ClusterSettingsPanel({ currentServer, heartbeat, csrf, urls }) {
    const isAdmin = currentServer.role === 'admin';

    return (
        <section className="srv-card srv-panel srv-settings">
            <header className="srv-rail-head">
                <h2>
                    <span className="srv-rail-icon is-blue" aria-hidden="true"><Settings2 size={15} /></span>
                    This server's cluster config
                </h2>
                {currentServer.showUrl ? (
                    <a className="srv-btn srv-btn-outline" href={currentServer.showUrl}>
                        Health &amp; config
                        <ExternalLink size={13} aria-hidden="true" />
                    </a>
                ) : null}
            </header>

            <p className="srv-settings-intro">
                Runtime values the server rendering this page is using. Client nodes get theirs from
                the .env block on each node's detail page.
            </p>

            <div className="srv-config-grid">
                <ConfigRow label="NODE_ROLE">
                    <span className={`srv-tag ${isAdmin ? 'is-blue' : 'is-amber'}`}>{currentServer.role}</span>
                </ConfigRow>
                <ConfigRow label="NODE_ID" mono>
                    {currentServer.nodeId || 'NOT SET'}
                </ConfigRow>
                <ConfigRow label="CLUSTER_ADMIN_URL" mono>
                    {currentServer.clusterAdminUrl || 'NOT SET'}
                </ConfigRow>
                <ConfigRow label="APP_URL" mono>
                    {currentServer.appUrl || 'NOT SET'}
                </ConfigRow>
                <ConfigRow label="Heartbeat interval">
                    {heartbeat.interval}s <small className="srv-cell-note">(stale after {heartbeat.staleAfter}s)</small>
                </ConfigRow>
                <ConfigRow label="Admin hosts tenants">
                    {currentServer.adminHostsTenants ? 'Yes' : 'No'}
                </ConfigRow>
            </div>

            {currentServer.adminUrlMismatch ? (
                <p className="srv-settings-warn">
                    CLUSTER_ADMIN_URL should match APP_URL on the admin node. They currently differ.
                </p>
            ) : null}

            {!currentServer.registered ? (
                <div className="srv-settings-register">
                    <p>No server_nodes record matches this NODE_ID{currentServer.nodeId ? '' : ' (NODE_ID is not set)'}.</p>
                    {currentServer.canRegisterCurrent ? (
                        <form method="POST" action={urls.registerCurrent}>
                            <input type="hidden" name="_token" value={csrf} />
                            <button type="submit" className="srv-btn srv-btn-primary">Register this server</button>
                            <small>Creates or updates the admin node entry in server_nodes so health and config links work.</small>
                        </form>
                    ) : null}
                </div>
            ) : (
                <p className="srv-settings-ok">
                    Registered as <strong>{currentServer.nodeName}</strong>.
                </p>
            )}
        </section>
    );
}
