import React, { useEffect } from 'react';
import { ArrowRight, ExternalLink, X } from 'lucide-react';
import Avatar from './Avatar';

function DetailRow({ label, value }) {
    return (
        <div className="act-detail-row">
            <span className="act-detail-label">{label}</span>
            <span className="act-detail-value">{value ?? '—'}</span>
        </div>
    );
}

export default function VisitDetails({ record, onClose }) {
    useEffect(() => {
        const onKeydown = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };
        document.addEventListener('keydown', onKeydown);
        return () => document.removeEventListener('keydown', onKeydown);
    }, [onClose]);

    if (!record) {
        return null;
    }

    const member = record.member ?? {};
    const status = record.status ?? {};
    const details = record.details ?? {};
    const terminal = details.terminal;
    const metaParts = [
        member.number ? `#${member.number}` : null,
        member.age ? `${member.age} years old` : null,
        member.gender,
    ].filter(Boolean);

    return (
        <aside className="act-drawer" role="dialog" aria-label="Visit details">
            <div className="act-drawer-head">
                <h2 className="act-drawer-title">Visit Details</h2>
                <button type="button" className="act-icon-btn" aria-label="Close visit details" onClick={onClose}>
                    <X size={16} aria-hidden="true" />
                </button>
            </div>

            <div className="act-drawer-body">
                <div className="act-drawer-member">
                    <Avatar photoUrl={member.photo_url} initials={member.initials} size={56} alt="" />
                    <div className="act-drawer-member-text">
                        <span className="act-drawer-member-name">
                            {member.name ?? 'Unknown'}
                            <span className={`act-badge is-${member.is_guest ? 'override' : status.key === 'denied' && !member.id ? 'denied' : 'success'}`}>
                                {member.is_guest ? 'Guest' : member.id ? 'Member' : 'Unknown'}
                            </span>
                        </span>
                        {metaParts.length > 0 && (
                            <span className="act-drawer-member-meta">{metaParts.join(' • ')}</span>
                        )}
                        {record.plan && (
                            <span className="act-drawer-member-plan">
                                {record.plan.name}{record.plan.cadence ? ` (${record.plan.cadence})` : ''}
                                {record.membership_expires && (
                                    <span className="act-muted"> — expires {record.membership_expires}</span>
                                )}
                            </span>
                        )}
                    </div>
                </div>

                <div className="act-drawer-times">
                    <div className="act-drawer-time">
                        <span className="act-detail-label">Check-In</span>
                        <span className="act-drawer-time-value">{record.time ?? '—'}</span>
                        <span className="act-muted">{record.day_label}</span>
                    </div>
                    <ArrowRight size={15} className="act-drawer-time-arrow" aria-hidden="true" />
                    <div className="act-drawer-time">
                        <span className="act-detail-label">Check-Out</span>
                        <span className="act-drawer-time-value">{record.checked_out_time ?? '—'}</span>
                        <span className="act-muted">
                            {record.duration_label
                                ? `Duration ${record.duration_label}`
                                : record.still_in_gym
                                    ? 'Still checked in'
                                    : status.key === 'denied' ? 'Access denied' : ''}
                        </span>
                    </div>
                </div>

                {(details.timeline ?? []).length > 0 && (
                    <section className="act-drawer-section">
                        <h3 className="act-drawer-section-title">Timeline</h3>
                        <ol className="act-timeline">
                            {details.timeline.map((event, index) => (
                                <li key={index} className={`act-timeline-item is-${event.tone ?? 'neutral'}`}>
                                    <span className="act-timeline-dot" aria-hidden="true" />
                                    <span className="act-timeline-time">{event.time}</span>
                                    <span className="act-timeline-text">
                                        <span className="act-timeline-title">{event.title}</span>
                                        {event.subtitle && <span className="act-timeline-sub">{event.subtitle}</span>}
                                    </span>
                                </li>
                            ))}
                        </ol>
                    </section>
                )}

                <section className="act-drawer-section">
                    <h3 className="act-drawer-section-title">Terminal Details</h3>
                    {terminal ? (
                        <>
                            <DetailRow label="Terminal Name" value={terminal.name} />
                            <DetailRow label="Location" value={terminal.location} />
                            <DetailRow label="Device ID" value={terminal.device_id} />
                            <DetailRow label="IP Address" value={terminal.ip_address} />
                            <DetailRow label="Firmware" value={terminal.firmware} />
                            <DetailRow
                                label="Status"
                                value={terminal.status ? (
                                    <span className={`act-terminal-status is-${terminal.status}`}>
                                        {terminal.status.charAt(0).toUpperCase() + terminal.status.slice(1)}
                                    </span>
                                ) : '—'}
                            />
                        </>
                    ) : (
                        <>
                            <DetailRow label="Terminal" value={record.terminal?.name} />
                            <DetailRow label="Location" value={record.terminal?.location} />
                            <DetailRow label="Method" value={record.method?.label} />
                        </>
                    )}
                </section>

                <section className="act-drawer-section">
                    <h3 className="act-drawer-section-title">Notes / Reason</h3>
                    <p className="act-drawer-note">
                        {details.note ?? status.reason ?? '—'}
                        {details.override_by && (
                            <span className="act-muted"> (override by {details.override_by})</span>
                        )}
                    </p>
                </section>

                <section className="act-drawer-section">
                    <div className="act-drawer-photos">
                        <figure className="act-drawer-photo">
                            <figcaption>Signup Photo</figcaption>
                            {record.photos?.signup
                                ? <img src={record.photos.signup} alt="Signup photo" loading="lazy" />
                                : <span className="act-drawer-photo-empty">No photo on profile</span>}
                        </figure>
                        <figure className="act-drawer-photo">
                            <figcaption>Check-In Photo</figcaption>
                            {record.photos?.capture
                                ? <img src={record.photos.capture} alt="Check-in photo" loading="lazy" />
                                : <span className="act-drawer-photo-empty">No photo captured</span>}
                        </figure>
                    </div>
                </section>
            </div>

            {member.profile_url && (
                <div className="act-drawer-foot">
                    <a className="act-btn act-btn-primary act-btn-block" href={member.profile_url}>
                        <ExternalLink size={14} aria-hidden="true" />
                        View Full Member Profile
                    </a>
                </div>
            )}
        </aside>
    );
}
