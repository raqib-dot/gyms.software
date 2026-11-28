import React from 'react';
import { ArrowLeft, Loader2, Webhook, Zap } from 'lucide-react';

export default function HeaderBar({ urls, runningProbe, onTestOauth }) {
    return (
        <header className="spc-header">
            <div className="spc-header-title">
                <span className="spc-header-icon" aria-hidden="true">S</span>
                <div>
                    <h1>Stripe Partner Overview</h1>
                    <p>Monitor and manage your Stripe Connect partner integration and connected gym accounts.</p>
                </div>
            </div>
            <div className="spc-header-actions">
                <button type="button" className="spc-btn" onClick={onTestOauth} disabled={Boolean(runningProbe)}>
                    {runningProbe === 'oauth'
                        ? <Loader2 size={14} className="spc-spin" aria-hidden="true" />
                        : <Zap size={14} aria-hidden="true" />}
                    Test OAuth
                </button>
                <a className="spc-btn" href={urls.events}>
                    <Webhook size={14} aria-hidden="true" />
                    View Webhook Logs
                </a>
                <a className="spc-btn" href={urls.billing}>
                    <ArrowLeft size={14} aria-hidden="true" />
                    Back to Billing
                </a>
            </div>
        </header>
    );
}
