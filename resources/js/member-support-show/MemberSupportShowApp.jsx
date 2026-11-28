import React, { useCallback, useMemo, useRef, useState } from 'react';
import {
    ArrowLeft,
    CircleCheck,
    History,
    ListChecks,
    MessageCircle,
    StickyNote,
    TriangleAlert,
} from 'lucide-react';

import CaseHeader from './components/CaseHeader';
import Thread from './components/Thread';
import Composer from './components/Composer';
import Snapshot from './components/Snapshot';
import { ActivityPanel, DetailsPanel } from './components/Panels';

const MESSAGE_FILTERS = [
    { value: 'all', label: 'All messages' },
    { value: 'member', label: 'Member messages' },
    { value: 'staff', label: 'Staff messages' },
];

/**
 * The member support case detail page (/gym/support/members/{id}). The blade
 * view embeds the initial payload; reply, note, close, reopen, and assign all
 * post JSON and swap in the fresh payload the server sends back.
 */
export default function MemberSupportShowApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [tab, setTab] = useState('conversation');
    const [messageFilter, setMessageFilter] = useState('all');
    const [oldestFirst, setOldestFirst] = useState(true);
    const [busy, setBusy] = useState(null);
    const [flash, setFlash] = useState(null);
    const flashTimer = useRef(null);
    const composerRef = useRef(null);

    const showFlash = useCallback((tone, message) => {
        setFlash({ tone, message });
        window.clearTimeout(flashTimer.current);
        flashTimer.current = window.setTimeout(() => setFlash(null), 6000);
    }, []);

    const send = useCallback(async (url, body) => {
        const isForm = body instanceof FormData;
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': payload?.csrf ?? '',
                'X-Requested-With': 'XMLHttpRequest',
                ...(isForm ? {} : { 'Content-Type': 'application/json' }),
            },
            credentials: 'same-origin',
            body: isForm ? body : JSON.stringify(body ?? {}),
        });

        let data = {};
        try {
            data = await response.json();
        } catch {
            // Non-JSON error page; the generic message below covers it.
        }

        if (!response.ok) {
            const firstError = data.errors ? Object.values(data.errors).flat()[0] : null;
            throw new Error(firstError ?? data.message ?? 'Something went wrong. Try again.');
        }

        return data;
    }, [payload?.csrf]);

    const sendReply = useCallback(async (message, files, internal) => {
        setBusy('reply');
        try {
            const form = new FormData();
            form.append('message', message);
            if (internal) {
                form.append('internal', '1');
            }
            files.forEach((file) => form.append('attachments[]', file));

            const data = await send(payload.routes.reply, form);
            if (data.payload) {
                setPayload(data.payload);
            }
            if (internal) {
                setTab('internal_notes');
            }
            showFlash('good', data.message ?? (internal ? 'Internal note saved.' : 'Reply sent to the member.'));
            return true;
        } catch (error) {
            showFlash('bad', error.message);
            return false;
        } finally {
            setBusy(null);
        }
    }, [payload?.routes?.reply, send, showFlash]);

    const setCaseState = useCallback(async (action) => {
        setBusy(action);
        try {
            const data = await send(payload.routes[action], {});
            if (data.payload) {
                setPayload(data.payload);
            }
            showFlash('good', data.message ?? 'Done.');
        } catch (error) {
            showFlash('bad', error.message);
        } finally {
            setBusy(null);
        }
    }, [payload?.routes, send, showFlash]);

    const assignTo = useCallback(async (userId) => {
        setBusy('assign');
        try {
            const data = await send(payload.routes.assign, { assigned_user_id: userId });
            if (data.payload) {
                setPayload(data.payload);
            }
            showFlash('good', data.message ?? 'Assignment updated.');
        } catch (error) {
            showFlash('bad', error.message);
        } finally {
            setBusy(null);
        }
    }, [payload?.routes?.assign, send, showFlash]);

    const conversation = useMemo(() => {
        if (!payload) {
            return [];
        }

        const filtered = payload.conversation.filter((message) => {
            if (messageFilter === 'member') {
                return !message.is_staff;
            }
            if (messageFilter === 'staff') {
                return message.is_staff;
            }
            return true;
        });

        return oldestFirst ? filtered : [...filtered].reverse();
    }, [payload, messageFilter, oldestFirst]);

    if (!payload) {
        return (
            <div className="support-ticket-show member-support-show">
                <div className="sts-error-shell">
                    This page could not load its data. Refresh to try again.
                </div>
            </div>
        );
    }

    const { meta, routes } = payload;

    const tabs = [
        {
            key: 'conversation',
            label: 'Conversation',
            icon: MessageCircle,
            count: payload.conversation.length,
        },
        ...(payload.reply.notes_supported ? [{
            key: 'internal_notes',
            label: 'Internal notes',
            icon: StickyNote,
            count: payload.internal_notes.length,
        }] : []),
        { key: 'activity', label: 'Activity', icon: History, count: null },
        { key: 'details', label: 'Case details', icon: ListChecks, count: null },
    ];

    const scrollToComposer = () => {
        composerRef.current?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        composerRef.current?.querySelector('textarea')?.focus({ preventScroll: true });
    };

    const showComposer = tab === 'conversation' || tab === 'internal_notes';

    return (
        <div className="support-ticket-show member-support-show">
            <nav className="sts-crumbs" aria-label="Breadcrumb">
                <a href={routes.index}>
                    <ArrowLeft size={13} aria-hidden="true" />
                    Back to all cases
                </a>
            </nav>

            <CaseHeader
                meta={meta}
                assign={payload.assign}
                busy={busy !== null}
                onReply={scrollToComposer}
                onClose={() => setCaseState('close')}
                onReopen={() => setCaseState('reopen')}
                onAssign={assignTo}
            />

            {flash && (
                <div className="sts-banner" data-tone={flash.tone} role="status">
                    {flash.tone === 'good'
                        ? <CircleCheck size={15} aria-hidden="true" />
                        : <TriangleAlert size={15} aria-hidden="true" />}
                    {flash.message}
                </div>
            )}

            <div className="sts-layout mss-layout">
                <div className="sts-col">
                    <section className="sts-card mss-tab-card">
                        <div className="mss-tabs-row">
                            <div className="mss-tabs" role="tablist" aria-label="Case sections">
                                {tabs.map(({ key, label, icon: Icon, count }) => (
                                    <button
                                        key={key}
                                        type="button"
                                        role="tab"
                                        aria-selected={tab === key}
                                        className="mss-tab"
                                        data-active={tab === key ? 'true' : undefined}
                                        onClick={() => setTab(key)}
                                    >
                                        <Icon size={14} aria-hidden="true" />
                                        {label}
                                        {count !== null && count > 0 && <span className="mss-tab-count">{count}</span>}
                                    </button>
                                ))}
                            </div>

                            {tab === 'conversation' && (
                                <div className="mss-thread-tools">
                                    <select
                                        value={messageFilter}
                                        onChange={(event) => setMessageFilter(event.target.value)}
                                        aria-label="Filter messages"
                                    >
                                        {MESSAGE_FILTERS.map((option) => (
                                            <option key={option.value} value={option.value}>{option.label}</option>
                                        ))}
                                    </select>
                                    <select
                                        value={oldestFirst ? 'oldest' : 'newest'}
                                        onChange={(event) => setOldestFirst(event.target.value === 'oldest')}
                                        aria-label="Sort messages"
                                    >
                                        <option value="oldest">Oldest first</option>
                                        <option value="newest">Newest first</option>
                                    </select>
                                </div>
                            )}
                        </div>

                        <div className="mss-tab-panel">
                            {tab === 'conversation' && (
                                <Thread
                                    messages={conversation}
                                    emptyText={payload.conversation.length === 0
                                        ? 'No messages on this case yet.'
                                        : 'No messages match this filter.'}
                                />
                            )}
                            {tab === 'internal_notes' && (
                                <Thread
                                    messages={payload.internal_notes}
                                    isNotes
                                    emptyText="No internal notes yet. Notes stay between staff — the member never sees them."
                                />
                            )}
                            {tab === 'activity' && <ActivityPanel activity={payload.activity} />}
                            {tab === 'details' && <DetailsPanel details={payload.details} />}
                        </div>
                    </section>

                    {showComposer && (
                        <Composer
                            ref={composerRef}
                            reply={payload.reply}
                            busy={busy === 'reply'}
                            onSubmit={sendReply}
                            onReopen={() => setCaseState('reopen')}
                        />
                    )}
                </div>

                <div className="sts-col mss-side">
                    <Snapshot member={payload.member} externalRequester={payload.external_requester} />
                </div>
            </div>
        </div>
    );
}
