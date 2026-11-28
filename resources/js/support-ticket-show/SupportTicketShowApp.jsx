import React, { useCallback, useRef, useState } from 'react';
import {
    ArrowLeft,
    CircleCheck,
    CircleX,
    Plus,
    RotateCcw,
    TriangleAlert,
} from 'lucide-react';

import { Chip } from './components/bits';
import SummaryCards from './components/SummaryCards';
import Conversation from './components/Conversation';
import ReplyComposer from './components/ReplyComposer';
import { ActivityCard, DetailsCard, OtherTicketsCard } from './components/SidebarCards';

export default function SupportTicketShowApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [busy, setBusy] = useState(null);
    const [flash, setFlash] = useState(null);
    const flashTimer = useRef(null);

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

    const sendReply = useCallback(async (message, files) => {
        setBusy('reply');
        try {
            const form = new FormData();
            form.append('message', message);
            files.forEach((file) => form.append('attachments[]', file));

            const data = await send(payload.routes.reply, form);
            if (data.payload) {
                setPayload(data.payload);
            }
            showFlash('good', data.message ?? 'Your reply has been added to the ticket.');
            return true;
        } catch (error) {
            showFlash('bad', error.message);
            return false;
        } finally {
            setBusy(null);
        }
    }, [payload?.routes?.reply, send, showFlash]);

    const setTicketState = useCallback(async (action) => {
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

    if (!payload) {
        return (
            <div className="support-ticket-show">
                <div className="sts-error-shell">
                    This page could not load its data. Refresh to try again.
                </div>
            </div>
        );
    }

    const { meta, routes } = payload;

    return (
        <div className="support-ticket-show">
            <nav className="sts-crumbs" aria-label="Breadcrumb">
                <a href={routes.index}>
                    <ArrowLeft size={13} aria-hidden="true" />
                    Support tickets
                </a>
                <span className="sts-crumb-sep">/</span>
                <span>{meta.reference}</span>
            </nav>

            <header className="sts-page-head">
                <div>
                    <h1>{meta.subject}</h1>
                    <div className="sts-head-badges">
                        <Chip tone="muted">{meta.reference}</Chip>
                        <Chip tone={meta.status.tone}>{meta.status.label}</Chip>
                        <Chip tone={meta.priority.tone}>Priority: {meta.priority.label}</Chip>
                        <Chip tone={meta.category.tone}>{meta.category.label}</Chip>
                    </div>
                </div>
                <div className="sts-page-actions">
                    <a className="sts-button" href={routes.create}>
                        <Plus size={14} aria-hidden="true" />
                        New ticket
                    </a>
                    {meta.is_closed ? (
                        <button
                            type="button"
                            className="sts-button"
                            disabled={busy !== null}
                            onClick={() => setTicketState('reopen')}
                        >
                            <RotateCcw size={14} aria-hidden="true" />
                            {busy === 'reopen' ? 'Reopening…' : 'Reopen ticket'}
                        </button>
                    ) : (
                        <button
                            type="button"
                            className="sts-button"
                            disabled={busy !== null}
                            onClick={() => setTicketState('close')}
                        >
                            <CircleX size={14} aria-hidden="true" />
                            {busy === 'close' ? 'Closing…' : 'Close ticket'}
                        </button>
                    )}
                </div>
            </header>

            {flash && (
                <div className="sts-banner" data-tone={flash.tone} role="status">
                    {flash.tone === 'good'
                        ? <CircleCheck size={15} aria-hidden="true" />
                        : <TriangleAlert size={15} aria-hidden="true" />}
                    {flash.message}
                </div>
            )}

            <SummaryCards summary={payload.summary} />

            <div className="sts-layout">
                <div className="sts-col">
                    <Conversation messages={payload.conversation} />
                    <ReplyComposer reply={payload.reply} busy={busy === 'reply'} onSubmit={sendReply} />
                </div>

                <div className="sts-col">
                    <DetailsCard details={payload.details} />
                    <ActivityCard activity={payload.activity} />
                    <OtherTicketsCard tickets={payload.other_tickets} indexUrl={routes.index} />
                </div>
            </div>
        </div>
    );
}
