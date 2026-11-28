import React, { useState } from 'react';
import { formatNumber } from '../formatters';

export default function SecuritySummary({ security, blocks, whitelists, onAction }) {
    const [busyKey, setBusyKey] = useState(null);

    const removeRule = async (key, url) => {
        if (busyKey) {
            return;
        }
        setBusyKey(key);
        await onAction(url, { method: 'DELETE' });
        setBusyKey(null);
    };

    const activeRules = (security?.blockedIpCount ?? 0) + (security?.whitelistCount ?? 0);

    return (
        <section className="la-card la-panel la-summary">
            <div className="la-card-head">
                <h2>Active security rules</h2>
                <span className="la-badge is-blue">{formatNumber(activeRules)}</span>
            </div>

            <div className="la-summary-facts">
                <p className="la-summary-fact">
                    <span className={`la-dot ${security?.repeatFailureIps24h > 0 ? 'is-rose' : 'is-green'}`} aria-hidden="true" />
                    {security?.repeatFailureIps24h > 0
                        ? `${formatNumber(security.repeatFailureIps24h)} IP${security.repeatFailureIps24h === 1 ? '' : 's'} with 3+ failed attempts in the last 24 hours`
                        : 'No IPs with repeated failures in the last 24 hours'}
                </p>
                {security?.whitelistExpiringSoon > 0 ? (
                    <p className="la-summary-fact">
                        <span className="la-dot is-amber" aria-hidden="true" />
                        {formatNumber(security.whitelistExpiringSoon)} whitelist entr{security.whitelistExpiringSoon === 1 ? 'y' : 'ies'} expiring within 7 days
                    </p>
                ) : null}
            </div>

            <div className="la-rule-section">
                <div className="la-rule-head">
                    <h3>Blocked IPs</h3>
                    <span className="la-badge is-amber">{formatNumber(blocks?.length ?? 0)}</span>
                </div>
                {(!blocks || blocks.length === 0) ? (
                    <p className="la-empty">No IPs are currently blocked.</p>
                ) : (
                    <div className="la-rule-list">
                        {blocks.map((block) => (
                            <div key={block.id} className="la-rule is-block">
                                <div className="la-rule-body">
                                    <p className="la-rule-title">{block.ipAddress}</p>
                                    <p className="la-rule-meta">
                                        {block.blockedUntilDisplay ? `Until ${block.blockedUntilDisplay}` : 'Until manually re-enabled'}
                                        {block.reason ? ` · ${block.reason}` : ''}
                                        {block.blockedBy ? ` · by ${block.blockedBy}` : ''}
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    className="la-btn is-small"
                                    disabled={busyKey !== null}
                                    onClick={() => removeRule(`block-${block.id}`, block.unblockUrl)}
                                >
                                    {busyKey === `block-${block.id}` ? 'Working…' : 'Re-enable'}
                                </button>
                            </div>
                        ))}
                    </div>
                )}
            </div>

            <div className="la-rule-section">
                <div className="la-rule-head">
                    <h3>Admin whitelist</h3>
                    <span className="la-badge is-green">{formatNumber(whitelists?.length ?? 0)}</span>
                </div>
                {(!whitelists || whitelists.length === 0) ? (
                    <p className="la-empty">No active whitelist entries.</p>
                ) : (
                    <div className="la-rule-list">
                        {whitelists.map((entry) => (
                            <div key={entry.id} className="la-rule is-whitelist">
                                <div className="la-rule-body">
                                    <p className="la-rule-title">{entry.cidr}</p>
                                    <p className="la-rule-meta">
                                        {entry.expiresAtDisplay ? `Expires ${entry.expiresAtDisplay}` : 'No expiry'}
                                        {entry.label ? ` · ${entry.label}` : ''}
                                        {entry.createdBy ? ` · by ${entry.createdBy}` : ''}
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    className="la-btn is-small"
                                    disabled={busyKey !== null}
                                    onClick={() => removeRule(`whitelist-${entry.id}`, entry.removeUrl)}
                                >
                                    {busyKey === `whitelist-${entry.id}` ? 'Working…' : 'Remove'}
                                </button>
                            </div>
                        ))}
                    </div>
                )}
            </div>
        </section>
    );
}
