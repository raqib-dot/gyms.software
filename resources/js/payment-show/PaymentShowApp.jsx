import React, { useCallback, useEffect, useRef, useState } from 'react';
import {
    ArrowLeft,
    CircleCheck,
    Copy,
    Download,
    EllipsisVertical,
    Landmark,
    ListFilter,
    RotateCcw,
    TriangleAlert,
    Undo2,
} from 'lucide-react';

import DetailsCard from './components/DetailsCard';
import MemberCard from './components/MemberCard';
import MembershipCard from './components/MembershipCard';
import MetricCards from './components/MetricCards';
import NoteCard from './components/NoteCard';
import OverviewCard from './components/OverviewCard';
import RefundEntriesCard from './components/RefundEntriesCard';
import RefundPanel from './components/RefundPanel';
import TimelineCard from './components/TimelineCard';

function HeaderMenu({ routes, meta, onRetry, busy }) {
    const [open, setOpen] = useState(false);
    const wrapRef = useRef(null);

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const close = (event) => {
            if (!wrapRef.current?.contains(event.target)) {
                setOpen(false);
            }
        };

        document.addEventListener('mousedown', close);
        return () => document.removeEventListener('mousedown', close);
    }, [open]);

    const copyReference = async () => {
        try {
            await navigator.clipboard.writeText(meta.reference);
        } catch {
            // Clipboard access refused; nothing worth interrupting for.
        }
        setOpen(false);
    };

    return (
        <div className="ps-menu-wrap" ref={wrapRef}>
            <button
                type="button"
                className="ps-menu-button"
                aria-haspopup="menu"
                aria-expanded={open}
                onClick={() => setOpen((value) => !value)}
                title="More actions"
            >
                <EllipsisVertical size={16} aria-hidden="true" />
                <span className="ps-sr-only">More actions</span>
            </button>

            {open && (
                <div className="ps-menu" role="menu">
                    <button type="button" role="menuitem" onClick={copyReference}>
                        <Copy size={14} aria-hidden="true" />
                        Copy payment reference
                    </button>
                    {routes.retry && (
                        <button
                            type="button"
                            role="menuitem"
                            disabled={busy}
                            onClick={() => {
                                setOpen(false);
                                onRetry();
                            }}
                        >
                            <RotateCcw size={14} aria-hidden="true" />
                            Retry this payment
                        </button>
                    )}
                    {routes.gocardless && (
                        <a role="menuitem" href={routes.gocardless}>
                            <Landmark size={14} aria-hidden="true" />
                            GoCardless member operations
                        </a>
                    )}
                </div>
            )}
        </div>
    );
}

export default function PaymentShowApp({ payload: initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [busy, setBusy] = useState(null);
    const [flash, setFlash] = useState(null);
    const flashTimer = useRef(null);

    const showFlash = useCallback((tone, message) => {
        setFlash({ tone, message });
        window.clearTimeout(flashTimer.current);
        flashTimer.current = window.setTimeout(() => setFlash(null), 6000);
    }, []);

    const postJson = useCallback(async (url, body) => {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': payload?.csrf ?? '',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
            body: JSON.stringify(body ?? {}),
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

    const processRefund = useCallback(async (form) => {
        setBusy('refund');
        try {
            const data = await postJson(payload.routes.refund, form);
            if (data.payload) {
                setPayload(data.payload);
            }
            showFlash('good', data.message ?? 'Refund processed.');
            return true;
        } catch (error) {
            showFlash('bad', error.message);
            return false;
        } finally {
            setBusy(null);
        }
    }, [payload?.routes?.refund, postJson, showFlash]);

    const saveNote = useCallback(async (note) => {
        setBusy('note');
        try {
            const data = await postJson(payload.routes.note, { note });
            if (data.payload) {
                setPayload(data.payload);
            }
            showFlash('good', data.message ?? 'Note saved.');
            return true;
        } catch (error) {
            showFlash('bad', error.message);
            return false;
        } finally {
            setBusy(null);
        }
    }, [payload?.routes?.note, postJson, showFlash]);

    const retryPayment = useCallback(async () => {
        setBusy('retry');
        try {
            const data = await postJson(payload.routes.retry, {});
            showFlash('good', data.message ?? 'Payment collected.');
            window.setTimeout(() => window.location.reload(), 900);
        } catch (error) {
            showFlash('bad', error.message);
            setBusy(null);
        }
    }, [payload?.routes?.retry, postJson, showFlash]);

    if (!payload) {
        return (
            <div className="payment-show">
                <div className="ps-banner" data-tone="bad">
                    <TriangleAlert size={15} aria-hidden="true" />
                    This page could not load its data. Refresh to try again.
                </div>
            </div>
        );
    }

    const { meta, routes, permissions, refund_source: refundSource } = payload;

    return (
        <div className="payment-show">
            <header className="ps-page-head">
                <div>
                    <h1>Payment {meta.reference}</h1>
                    <p className="ps-page-sub">{meta.provider} · {meta.method}</p>
                </div>
                <div className="ps-page-actions">
                    <a className="ps-button" href={routes.index}>
                        <ArrowLeft size={14} aria-hidden="true" />
                        Back to payments
                    </a>
                    <a className="ps-button" href={routes.provider_index}>
                        <ListFilter size={14} aria-hidden="true" />
                        View {meta.provider} payments
                    </a>
                    <a className="ps-button ps-button-accent" href={routes.receipt} target="_blank" rel="noreferrer">
                        <Download size={14} aria-hidden="true" />
                        Download receipt
                    </a>
                    <HeaderMenu routes={routes} meta={meta} onRetry={retryPayment} busy={busy === 'retry'} />
                </div>
            </header>

            {flash && (
                <div className="ps-banner" data-tone={flash.tone} role="status">
                    {flash.tone === 'good'
                        ? <CircleCheck size={15} aria-hidden="true" />
                        : <TriangleAlert size={15} aria-hidden="true" />}
                    {flash.message}
                </div>
            )}

            {meta.is_refund_entry && (
                <div className="ps-banner">
                    <Undo2 size={15} aria-hidden="true" />
                    <span>
                        This row was generated automatically when a refund was processed.
                        {refundSource && (
                            <> Original payment: <a href={refundSource.url}>{refundSource.reference}</a></>
                        )}
                    </span>
                </div>
            )}

            <MetricCards metrics={payload.metrics} />

            <div className="ps-layout">
                <div className="ps-col">
                    <OverviewCard overview={payload.overview} />

                    <div className="ps-split">
                        <MembershipCard membership={payload.membership} />
                        <DetailsCard details={payload.details} />
                    </div>

                    <div className="ps-split">
                        <TimelineCard timeline={payload.timeline} />
                        <NoteCard
                            note={payload.note}
                            canEdit={Boolean(permissions.manage)}
                            busy={busy === 'note'}
                            onSave={saveNote}
                        />
                    </div>

                    {payload.refund_entries.length > 0 && (
                        <RefundEntriesCard entries={payload.refund_entries} />
                    )}
                </div>

                <div className="ps-col">
                    <MemberCard member={payload.member} membershipUrl={payload.membership?.url} />
                    <RefundPanel
                        refund={payload.refund}
                        currencySymbol={meta.currency_symbol}
                        busy={busy === 'refund'}
                        onSubmit={processRefund}
                    />
                </div>
            </div>
        </div>
    );
}
