import React, { useState } from 'react';
import { CheckCircle2, Copy, Eye, EyeOff, PencilLine, Settings2, ShieldCheck, XCircle } from 'lucide-react';
import { copyText, postForm } from '../actions';

function ConfigValue({ label, value, warn = false }) {
    return (
        <div className="snv-config-item">
            <span className="snv-config-label">{label}</span>
            <code className={`snv-config-value${warn ? ' is-warn' : ''}`}>{value}</code>
        </div>
    );
}

function VerifyRow({ ok, children }) {
    const Icon = ok ? CheckCircle2 : XCircle;
    return (
        <p className={`snv-verify-row ${ok ? 'is-ok' : 'is-risk'}`}>
            <Icon size={15} aria-hidden="true" />
            <span>{children}</span>
        </p>
    );
}

function CopyChip({ text, label = 'Copy' }) {
    const [copied, setCopied] = useState(false);
    return (
        <button
            type="button"
            className="snv-chip-btn"
            onClick={async () => {
                try {
                    await copyText(text);
                    setCopied(true);
                    window.setTimeout(() => setCopied(false), 2000);
                } catch {
                    // Clipboard unavailable.
                }
            }}
        >
            <Copy size={12} aria-hidden="true" />
            {copied ? 'Copied' : label}
        </button>
    );
}

export default function ConfigCard({ node, config, urls, csrf, clusterVerify }) {
    const [showToken, setShowToken] = useState(false);
    const token = config.clientEnv?.clusterApiToken;

    return (
        <section className="snv-card snv-panel snv-config">
            <header className="snv-card-head">
                <h2>
                    <Settings2 size={16} aria-hidden="true" />
                    {node.isAdmin ? 'Admin Node Configuration' : 'Client Node Configuration'}
                </h2>
                {urls.edit ? (
                    <a className="snv-btn snv-btn-outline snv-btn-sm" href={urls.edit}>
                        <PencilLine size={13} aria-hidden="true" />
                        Edit Configuration
                    </a>
                ) : null}
                {!node.isAdmin && urls.verifyConfig ? (
                    <button type="button" className="snv-btn snv-btn-outline snv-btn-sm" onClick={() => postForm(urls.verifyConfig, csrf)}>
                        <ShieldCheck size={13} aria-hidden="true" />
                        Verify Config
                    </button>
                ) : null}
            </header>

            <div className="snv-config-grid">
                <ConfigValue label="NODE_ROLE" value={config.nodeRole} />
                <ConfigValue label="NODE_ID" value={config.nodeId} />
                <ConfigValue label="CLUSTER_ADMIN_URL" value={config.clusterAdminUrl || '—'} />
                <ConfigValue label="HEARTBEAT INTERVAL" value={`${config.heartbeatInterval}s`} />
                <ConfigValue label="AUTH CACHE TTL" value={`${config.authCacheTtl}s`} />
                <ConfigValue label="ADMIN HOSTS TENANTS" value={config.adminHostsTenants ? 'Yes' : 'No'} />
            </div>

            {config.roleMismatch ? (
                <div className="snv-note is-risk">
                    This record is the admin node, but the runtime NODE_ROLE is “{config.runtimeRole}”.
                </div>
            ) : null}
            {config.adminUrlMismatch ? (
                <div className="snv-note is-warn">
                    On the admin node, CLUSTER_ADMIN_URL should match APP_URL ({config.appUrl}).
                </div>
            ) : null}

            {config.clientEnv ? (
                <div className="snv-client-env">
                    <div className="snv-client-env-head">
                        <h3>Client .env Cluster Values</h3>
                        <span>Use these values in the client server .env</span>
                    </div>
                    <div className="snv-env-line">
                        <code>NODE_ID={config.clientEnv.nodeId}</code>
                        <CopyChip text={`NODE_ID=${config.clientEnv.nodeId}`} />
                    </div>
                    {token ? (
                        <div className="snv-env-line">
                            <code>CLUSTER_API_TOKEN={showToken ? token : '••••••••••••••••••••••••'}</code>
                            <button type="button" className="snv-chip-btn" onClick={() => setShowToken((value) => !value)}>
                                {showToken ? <EyeOff size={12} aria-hidden="true" /> : <Eye size={12} aria-hidden="true" />}
                                {showToken ? 'Hide' : 'Reveal'}
                            </button>
                            <CopyChip text={`CLUSTER_API_TOKEN=${token}`} />
                        </div>
                    ) : (
                        <div className="snv-note is-risk">
                            CLUSTER_API_TOKEN is unavailable — the stored token could not be decrypted. Rotate the API token to generate a new one.
                        </div>
                    )}
                    {config.clientEnv.tokenJustRotated ? (
                        <div className="snv-note is-ok">A new API token was just generated for this server.</div>
                    ) : null}
                </div>
            ) : null}

            {clusterVerify ? (
                <div className="snv-verify">
                    <VerifyRow ok={Boolean(clusterVerify.token_ok)}>
                        CLUSTER_API_TOKEN — {clusterVerify.token_ok ? 'Valid (HMAC handshake succeeded)' : 'Invalid or unreachable'}
                    </VerifyRow>
                    <VerifyRow ok={Boolean(clusterVerify.node_id_ok)}>
                        NODE_ID — {clusterVerify.node_id_ok ? `Matches (${clusterVerify.remote_node_id ?? ''})` : 'Mismatch or unknown'}
                    </VerifyRow>
                    <VerifyRow ok={Boolean(clusterVerify.role_ok)}>
                        NODE_ROLE — {clusterVerify.role_ok
                            ? `Client (${clusterVerify.remote_node_role ?? 'client'})`
                            : `Expected client, got ${clusterVerify.remote_node_role || 'unknown'}`}
                    </VerifyRow>
                    {clusterVerify.public_route_ok != null ? (
                        <VerifyRow ok={Boolean(clusterVerify.public_route_ok)}>
                            Public URL Routing — {clusterVerify.public_route_ok
                                ? 'Valid (hostname reaches correct client node)'
                                : 'Invalid (hostname is not reaching the expected client node)'}
                        </VerifyRow>
                    ) : null}
                    {clusterVerify.error ? <div className="snv-note is-risk">{clusterVerify.error}</div> : null}
                    {clusterVerify.notice ? <div className="snv-note is-warn">{clusterVerify.notice}</div> : null}
                    {clusterVerify.manual_registry_repair?.commands ? (
                        <div className="snv-note is-info">
                            <strong>Manual runtime registry repair required.</strong> Run this on the admin or node shell, then verify again:
                            <pre>{clusterVerify.manual_registry_repair.commands.run_on_admin_shell
                                || clusterVerify.manual_registry_repair.commands.run_on_node_shell}</pre>
                        </div>
                    ) : null}
                    {clusterVerify.token_ok && clusterVerify.node_id_ok && clusterVerify.role_ok && clusterVerify.public_route_ok !== false ? (
                        <div className="snv-note is-ok">
                            Cluster config is valid. Cluster auth, heartbeat, provisioning, and login routing should work correctly.
                        </div>
                    ) : null}
                </div>
            ) : null}
        </section>
    );
}
