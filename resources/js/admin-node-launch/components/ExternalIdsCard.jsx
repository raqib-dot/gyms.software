import React from 'react';
import { Check, Copy, ShieldCheck } from 'lucide-react';

const ORDER = [
    'vultr_instance_id',
    'nodepanel_server_id',
    'nodepanel_site_id',
    'nodepanel_database_id',
    'github_deploy_key_id',
    'cloudflare_hostname_id',
];

export default function ExternalIdsCard({ externalIds, copiedKey, onCopy }) {
    const ids = externalIds && typeof externalIds === 'object' ? externalIds : {};
    const keys = [...ORDER.filter((key) => key in ids), ...Object.keys(ids).filter((key) => !ORDER.includes(key))];
    const filled = keys.filter((key) => ids[key]).length;

    return (
        <section className="nld-card nld-card-body" aria-label="External IDs">
            <div className="nld-card-head">
                <div className="nld-card-title-row">
                    <span className="nld-card-icon"><ShieldCheck size={16} aria-hidden="true" /></span>
                    <h2 className="nld-card-title">External IDs</h2>
                    <span className="nld-count-pill">{filled} / {keys.length}</span>
                </div>
            </div>
            <div className="nld-ids-grid">
                {keys.map((key) => {
                    const value = ids[key] ? String(ids[key]) : '';
                    const copied = copiedKey === `id:${key}`;
                    return (
                        <div className="nld-id" key={key}>
                            <span className="nld-id-label">{key}</span>
                            <div className={`nld-id-value${value ? '' : ' is-empty'}`}>
                                <code title={value || undefined}>{value || '—'}</code>
                                <button
                                    type="button"
                                    className={`nld-copy is-small${copied ? ' is-copied' : ''}`}
                                    disabled={!value}
                                    aria-label={`Copy ${key}`}
                                    title={value ? `Copy ${key}` : 'Not set yet'}
                                    onClick={() => onCopy(`id:${key}`, value, `${key} copied.`)}
                                >
                                    {copied ? <Check size={13} aria-hidden="true" /> : <Copy size={13} aria-hidden="true" />}
                                </button>
                            </div>
                        </div>
                    );
                })}
            </div>
        </section>
    );
}
