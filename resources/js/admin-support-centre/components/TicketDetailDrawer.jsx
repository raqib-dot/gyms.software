import React, { useState } from 'react';
import { ExternalLink, LoaderCircle, Send, X } from 'lucide-react';
import { AssigneeAvatar, PriorityBadge, SlaBadge, StatusBadge } from './SupportAtoms';

export default function TicketDetailDrawer({ detail, loading, error, onClose, onBulkUpdate }) {
    const ticket = detail?.ticket;
    const [reply, setReply] = useState('');

    if (!detail) {
        return null;
    }

    return (
        <div className="asc-drawer-backdrop" role="presentation">
            <aside className="asc-drawer" role="dialog" aria-modal="true" aria-label="Ticket details">
                <div className="asc-drawer-head">
                    <div>
                        <span>{ticket?.ticketNumber ?? 'Ticket'}</span>
                        <h2>{ticket?.subject ?? 'Loading ticket...'}</h2>
                    </div>
                    <button type="button" className="asc-icon-only" onClick={onClose} aria-label="Close ticket details">
                        <X size={18} aria-hidden="true" />
                    </button>
                </div>

                {loading && (
                    <div className="asc-drawer-loading">
                        <LoaderCircle size={18} aria-hidden="true" />
                        Loading ticket thread...
                    </div>
                )}

                {error && (
                    <div className="asc-drawer-error" role="alert">
                        Ticket details could not be loaded. Open the full ticket page instead.
                    </div>
                )}

                {ticket && (
                    <>
                        <div className="asc-drawer-meta">
                            <div>
                                <span>Gym</span>
                                <strong>{ticket.gymName}</strong>
                                <small>{ticket.gymEmail || ticket.ownerEmail}</small>
                            </div>
                            <div>
                                <span>Owner</span>
                                <strong>{ticket.ownerName}</strong>
                                <small>{ticket.ownerEmail}</small>
                            </div>
                            <div>
                                <span>Status</span>
                                <StatusBadge status={ticket.status} label={ticket.statusLabel} tone={ticket.statusTone} />
                            </div>
                            <div>
                                <span>Priority</span>
                                <PriorityBadge priority={ticket.priority} label={ticket.priorityLabel} tone={ticket.priorityTone} />
                            </div>
                            <div>
                                <span>SLA</span>
                                <SlaBadge status={ticket.slaStatus} label={ticket.slaRemainingLabel} />
                            </div>
                            <div>
                                <span>Assignee</span>
                                <strong>{ticket.assigneeName}</strong>
                            </div>
                        </div>

                        <div className="asc-drawer-actions">
                            <button type="button" onClick={() => onBulkUpdate({ status: 'answered', assignee_id: ticket.assigneeId ?? null }, [ticket.id])}>
                                Mark answered
                            </button>
                            <button type="button" onClick={() => onBulkUpdate({ status: 'closed', assignee_id: ticket.assigneeId ?? null }, [ticket.id])}>
                                Close ticket
                            </button>
                            <a href={ticket.detailUrl}>
                                <ExternalLink size={15} aria-hidden="true" />
                                Full page
                            </a>
                        </div>
                    </>
                )}

                <div className="asc-thread">
                    {(detail.messages ?? []).map((message) => (
                        <article className={`asc-message ${message.isStaffReply ? 'is-staff' : ''}`} key={message.id}>
                            <AssigneeAvatar name={message.authorName} initials={message.authorInitials} />
                            <div>
                                <header>
                                    <strong>{message.authorName}</strong>
                                    <time>{message.time}</time>
                                </header>
                                <p>{message.body}</p>
                            </div>
                        </article>
                    ))}
                </div>

                <form
                    className="asc-reply-composer"
                    onSubmit={(event) => {
                        event.preventDefault();
                        setReply('');
                    }}
                >
                    <textarea
                        value={reply}
                        onChange={(event) => setReply(event.target.value)}
                        placeholder="Draft an internal reply note..."
                        rows={4}
                    />
                    <button type="submit" disabled={reply.trim() === ''}>
                        <Send size={15} aria-hidden="true" />
                        Save draft
                    </button>
                </form>
            </aside>
        </div>
    );
}
