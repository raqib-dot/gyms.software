import React from 'react';
import { Clock, Flag, Lock, Shield, ShieldCheck } from 'lucide-react';
import { relativeTime } from './securityPrimitives.jsx';

export function SecurityMetricCard({ icon: Icon, tone, label, value, support }) {
    return (
        <div className={`sys-sec-metric is-${tone}`}>
            <span className="sys-sec-metric-icon">
                <Icon size={16} aria-hidden="true" />
            </span>
            <span className="sys-sec-metric-label">{label}</span>
            <span className="sys-sec-metric-value">{value}</span>
            <span className="sys-sec-metric-support">{support}</span>
        </div>
    );
}

export default function SecurityOverview({ overview }) {
    const twoFactor = overview.twoFactor || {};
    const session = overview.session || {};
    const firewall = overview.firewall || {};
    const scan = overview.scan || null;
    const failed = overview.failedLogins || {};

    const twoFactorCard = twoFactor.allProtected
        ? { tone: 'green', value: 'Enabled', support: 'All admin users protected' }
        : (twoFactor.protected > 0
            ? { tone: 'amber', value: 'Partial', support: `${twoFactor.protected} of ${twoFactor.total} admins protected` }
            : { tone: 'red', value: 'Off', support: 'No admin has 2FA enabled' });

    const sessionCard = session.secure
        ? { tone: 'green', value: 'Active', support: 'Sessions are secure' }
        : { tone: 'amber', value: 'Review', support: 'Check cookie and driver settings' };

    const firewallCard = firewall.ipBlockingEnabled
        ? {
            tone: 'green',
            value: 'Active',
            support: firewall.activeBlocks > 0
                ? `${firewall.activeBlocks} IP${firewall.activeBlocks === 1 ? '' : 's'} currently blocked`
                : 'Automatic IP blocking is on',
        }
        : { tone: 'red', value: 'Off', support: 'Automatic IP blocking is disabled' };

    const scanCard = scan
        ? { tone: 'blue', value: relativeTime(scan.ranAt), support: scan.summary || `Score ${scan.score}%` }
        : { tone: 'neutral', value: 'Not yet run', support: 'Run a security scan below' };

    const delta = Number(failed.delta || 0);
    const failedConcerning = Number(failed.last24h || 0) >= 25 || delta >= 10;
    const failedCard = {
        tone: failedConcerning ? 'red' : (Number(failed.last24h || 0) > 0 ? 'amber' : 'green'),
        value: String(failed.last24h ?? 0),
        support: `${delta >= 0 ? '+' : ''}${delta} vs yesterday`,
    };

    return (
        <section className="sys-panel" aria-labelledby="sys-sec-overview-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-sec-overview-title">Security Overview</h2>
                </div>
            </header>
            <div className="sys-sec-metrics">
                <SecurityMetricCard icon={ShieldCheck} label="Two-Factor Authentication" {...twoFactorCard} />
                <SecurityMetricCard icon={Lock} label="Session Security" {...sessionCard} />
                <SecurityMetricCard icon={Shield} label="Firewall Status" {...firewallCard} />
                <SecurityMetricCard icon={Clock} label="Last Security Scan" {...scanCard} />
                <SecurityMetricCard icon={Flag} label="Failed Login Attempts" {...failedCard} />
            </div>
        </section>
    );
}
