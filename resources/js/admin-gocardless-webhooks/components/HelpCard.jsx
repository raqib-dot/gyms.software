import React from 'react';
import { CheckCircle2, ExternalLink, FileText } from 'lucide-react';

const TIPS = [
    'Ensure endpoint URL is publicly accessible (HTTPS)',
    'Verify webhook secret matches GoCardless settings',
    'Check signature validation implementation',
    'Confirm your server returns 2xx responses',
    'Review logs for detailed error messages',
];

export default function HelpCard({ groups, webhooksGuideUrl }) {
    return (
        <section className="gcw-card gcw-panel">
            <div className="gcw-panel-head">
                <span className="gcw-panel-icon" aria-hidden="true"><FileText size={16} /></span>
                <div>
                    <h2>Processing Summary &amp; Help</h2>
                    <p className="gcw-subtle">Understand event processing and resolve common webhook issues.</p>
                </div>
            </div>

            <div className="gcw-panel-grid">
                <div className="gcw-box">
                    <p className="gcw-box-title">Event Types</p>
                    <p className="gcw-box-caption">Common events we receive</p>
                    <ul className="gcw-event-groups">
                        {groups.map((group) => (
                            <li key={group.key}>
                                <span className="gcw-mono">{group.key}</span>
                                <span className="gcw-count-pill">{group.count}</span>
                            </li>
                        ))}
                    </ul>
                </div>

                <div className="gcw-box">
                    <p className="gcw-box-title">Troubleshooting Tips</p>
                    <ul className="gcw-tips">
                        {TIPS.map((tip) => (
                            <li key={tip}>
                                <CheckCircle2 size={14} aria-hidden="true" />
                                {tip}
                            </li>
                        ))}
                    </ul>
                </div>
            </div>

            <p className="gcw-panel-foot">
                Need help? Check the{' '}
                <a className="gcw-link" href={webhooksGuideUrl} target="_blank" rel="noreferrer">
                    GoCardless webhook docs
                    <ExternalLink size={12} aria-hidden="true" />
                </a>
            </p>
        </section>
    );
}
