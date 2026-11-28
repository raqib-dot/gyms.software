import React, { useState } from 'react';

export default function SecurityControls({ payload, onAction }) {
    const [blockForm, setBlockForm] = useState({ ip_address: '', duration_minutes: '', reason: '' });
    const [whitelistForm, setWhitelistForm] = useState({ cidr: '', expires_minutes: '', label: '' });
    const [blockBusy, setBlockBusy] = useState(false);
    const [whitelistBusy, setWhitelistBusy] = useState(false);

    const defaultMinutes = payload?.defaultBlockMinutes ?? 60;
    const currentClientIp = payload?.currentClientIp;

    const submitBlock = async (event) => {
        event.preventDefault();
        if (!payload?.urls?.blockIp || blockBusy) {
            return;
        }
        setBlockBusy(true);
        const ok = await onAction(payload.urls.blockIp, {
            body: {
                ip_address: blockForm.ip_address.trim(),
                duration_minutes: blockForm.duration_minutes ? Number(blockForm.duration_minutes) : defaultMinutes,
                reason: blockForm.reason.trim() || null,
            },
        });
        setBlockBusy(false);
        if (ok) {
            setBlockForm({ ip_address: '', duration_minutes: '', reason: '' });
        }
    };

    const submitWhitelist = async (event) => {
        event.preventDefault();
        if (!payload?.urls?.whitelistIp || whitelistBusy) {
            return;
        }
        setWhitelistBusy(true);
        const ok = await onAction(payload.urls.whitelistIp, {
            body: {
                cidr: whitelistForm.cidr.trim(),
                expires_minutes: whitelistForm.expires_minutes ? Number(whitelistForm.expires_minutes) : null,
                label: whitelistForm.label.trim() || null,
            },
        });
        setWhitelistBusy(false);
        if (ok) {
            setWhitelistForm({ cidr: '', expires_minutes: '', label: '' });
        }
    };

    return (
        <section className="la-card la-panel la-controls" id="la-security-controls">
            <div className="la-card-head">
                <h2>Security controls</h2>
                <span className="la-head-hint">Rules sync to every cluster node.</span>
            </div>

            <div className="la-controls-grid">
                <form className="la-control is-danger" onSubmit={submitBlock}>
                    <h3>Block IP address</h3>
                    <p>Immediately stop sign-ins from a specific IP.</p>
                    {currentClientIp ? (
                        <p className="la-control-note">
                            Your current IP is <code>{currentClientIp}</code> — blocking it is refused.
                        </p>
                    ) : null}

                    <label className="la-field">
                        IP address
                        <input
                            type="text"
                            className="la-input is-mono"
                            placeholder="198.51.100.23"
                            value={blockForm.ip_address}
                            onChange={(event) => setBlockForm((prev) => ({ ...prev, ip_address: event.target.value }))}
                            required
                        />
                    </label>
                    <div className="la-field-row">
                        <label className="la-field">
                            Duration (minutes)
                            <input
                                type="number"
                                className="la-input"
                                min="1"
                                max="43200"
                                placeholder={String(defaultMinutes)}
                                value={blockForm.duration_minutes}
                                onChange={(event) => setBlockForm((prev) => ({ ...prev, duration_minutes: event.target.value }))}
                            />
                        </label>
                        <label className="la-field">
                            Reason (optional)
                            <input
                                type="text"
                                className="la-input"
                                maxLength="255"
                                placeholder="Manual security block"
                                value={blockForm.reason}
                                onChange={(event) => setBlockForm((prev) => ({ ...prev, reason: event.target.value }))}
                            />
                        </label>
                    </div>
                    <button type="submit" className="la-btn is-danger" disabled={blockBusy}>
                        {blockBusy ? 'Blocking…' : 'Block IP address'}
                    </button>
                </form>

                <form className="la-control is-info" onSubmit={submitWhitelist}>
                    <h3>Admin bypass whitelist</h3>
                    <p>Let trusted office or VPN ranges bypass IP blocks. Applies to software admins only.</p>

                    <label className="la-field">
                        IP or CIDR range
                        <input
                            type="text"
                            className="la-input is-mono"
                            placeholder="203.0.113.0/24"
                            value={whitelistForm.cidr}
                            onChange={(event) => setWhitelistForm((prev) => ({ ...prev, cidr: event.target.value }))}
                            required
                        />
                    </label>
                    <div className="la-field-row">
                        <label className="la-field">
                            Expires (minutes)
                            <input
                                type="number"
                                className="la-input"
                                min="1"
                                max="525600"
                                placeholder="No expiry"
                                value={whitelistForm.expires_minutes}
                                onChange={(event) => setWhitelistForm((prev) => ({ ...prev, expires_minutes: event.target.value }))}
                            />
                        </label>
                        <label className="la-field">
                            Label (optional)
                            <input
                                type="text"
                                className="la-input"
                                maxLength="255"
                                placeholder="Office VPN"
                                value={whitelistForm.label}
                                onChange={(event) => setWhitelistForm((prev) => ({ ...prev, label: event.target.value }))}
                            />
                        </label>
                    </div>
                    <button type="submit" className="la-btn is-primary" disabled={whitelistBusy}>
                        {whitelistBusy ? 'Adding…' : 'Add to whitelist'}
                    </button>
                </form>
            </div>
        </section>
    );
}
