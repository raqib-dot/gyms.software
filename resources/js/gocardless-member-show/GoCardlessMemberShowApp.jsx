import React, { useCallback, useRef, useState } from 'react';
import { ArrowLeft, CircleCheck, TriangleAlert } from 'lucide-react';

import SummaryCards from './components/SummaryCards';
import PaymentsPanel from './components/PaymentsPanel';
import Sidebar from './components/Sidebar';
import RefundDialog from './components/RefundDialog';
import ConfirmDialog from './components/ConfirmDialog';
import InstalmentPlansPanel from './components/InstalmentPlansPanel';
import InstalmentPlanDialog from './components/InstalmentPlanDialog';
import OutboundPaymentsPanel from './components/OutboundPaymentsPanel';
import SendMoneyDialog from './components/SendMoneyDialog';

const queryToParams = (query) => {
    const params = new URLSearchParams();

    if (query.search) params.set('search', query.search);
    if (query.range && query.range !== '12m') params.set('range', query.range);
    if (query.statuses?.length) params.set('statuses', query.statuses.join(','));
    if (query.page > 1) params.set('page', String(query.page));
    if (query.per_page && query.per_page !== 10) params.set('per_page', String(query.per_page));

    return params;
};

export default function GoCardlessMemberShowApp({ payload: initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [query, setQuery] = useState(initialPayload?.query ?? {
        search: '', range: '12m', statuses: [], page: 1, per_page: 10,
    });
    const [loading, setLoading] = useState(false);
    const [busyAction, setBusyAction] = useState(null);
    const [dialog, setDialog] = useState(null); // { kind: 'refund' | 'pause' | 'resume' | 'cancel-mandate' | 'instalment-plan' | 'cancel-schedule' | 'send-money' | 'cancel-outbound' }
    const [flash, setFlash] = useState(null);
    const flashTimer = useRef(null);
    const requestId = useRef(0);

    const showFlash = useCallback((tone, message) => {
        setFlash({ tone, message });
        window.clearTimeout(flashTimer.current);
        flashTimer.current = window.setTimeout(() => setFlash(null), 6000);
    }, []);

    const fetchData = useCallback(async (nextQuery, { sync = false } = {}) => {
        const id = requestId.current + 1;
        requestId.current = id;
        setLoading(true);

        const params = queryToParams(nextQuery);
        if (sync) params.set('sync', '1');

        try {
            const response = await fetch(`${payload.routes.data}?${params.toString()}`, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error('The payment list could not be refreshed. Try again.');
            }

            const data = await response.json();

            if (requestId.current === id && data.payload) {
                setPayload(data.payload);
                params.delete('sync');
                const url = params.toString()
                    ? `${window.location.pathname}?${params.toString()}`
                    : window.location.pathname;
                window.history.replaceState(null, '', url);
            }
        } catch (error) {
            if (requestId.current === id) {
                showFlash('bad', error.message);
            }
        } finally {
            if (requestId.current === id) {
                setLoading(false);
            }
        }
    }, [payload?.routes?.data, showFlash]);

    const apply = useCallback((changes, options) => {
        setQuery((current) => {
            const next = { ...current, ...changes };
            fetchData(next, options);
            return next;
        });
    }, [fetchData]);

    const postAction = useCallback(async (url, body, actionKey) => {
        setBusyAction(actionKey);

        try {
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
                throw new Error(firstError ?? data.message ?? 'The request could not be completed. Try again.');
            }

            if (data.payload) {
                setPayload(data.payload);
            }
            showFlash('good', data.message ?? 'Done.');
            return true;
        } catch (error) {
            showFlash('bad', error.message);
            return false;
        } finally {
            setBusyAction(null);
        }
    }, [payload?.csrf, showFlash]);

    if (!payload) {
        return (
            <div className="gcm gcs">
                <div className="gcm-banner" data-tone="bad">
                    <TriangleAlert size={15} aria-hidden="true" />
                    This page could not load its data. Refresh to try again.
                </div>
            </div>
        );
    }

    const { member, actions } = payload;

    return (
        <div className="gcm gcs">
            <a className="gcs-back" href={payload.routes.back}>
                <ArrowLeft size={14} aria-hidden="true" />
                Back to GoCardless members
            </a>

            <header className="gcs-head">
                <span className="gcs-avatar">
                    {member.photo_url
                        ? <img src={member.photo_url} alt="" />
                        : member.initials}
                </span>
                <div className="gcs-head-body">
                    <h1>{member.name}</h1>
                    <p className="gcm-page-sub">
                        Direct Debit mandate, billing health, and recent GoCardless payments for this member.
                    </p>
                    <div className="gcs-head-chips">
                        {member.member_since && <span className="gcs-chip">Member since {member.member_since}</span>}
                        {member.member_number && <span className="gcs-chip">Member ID: {member.member_number}</span>}
                    </div>
                </div>
            </header>

            {flash && (
                <div className="gcm-banner" data-tone={flash.tone} role="status">
                    {flash.tone === 'good'
                        ? <CircleCheck size={15} aria-hidden="true" />
                        : <TriangleAlert size={15} aria-hidden="true" />}
                    {flash.message}
                </div>
            )}

            <SummaryCards cards={payload.cards} />

            <div className="gcs-columns">
                <div className="gcs-main">
                    <PaymentsPanel
                        payments={payload.payments}
                        query={query}
                        loading={loading}
                        exportRoute={payload.routes.export}
                        onApply={apply}
                        onRefresh={() => {
                            apply({}, { sync: true });
                            showFlash('good', 'Refreshed. Mandate state re-syncs with GoCardless on every load.');
                        }}
                    />

                    <InstalmentPlansPanel
                        schedules={payload.instalment_schedules ?? []}
                        canCreate={actions.instalments.can_create}
                        busyAction={busyAction}
                        onCreate={() => setDialog({ kind: 'instalment-plan' })}
                        onCancel={(schedule) => setDialog({ kind: 'cancel-schedule', schedule })}
                    />

                    {actions.outbound.enabled && (
                        <OutboundPaymentsPanel
                            payments={payload.outbound_payments ?? []}
                            canSend={actions.outbound.can_send}
                            blockedReason={actions.outbound.blocked_reason}
                            busyAction={busyAction}
                            onSend={() => setDialog({ kind: 'send-money' })}
                            onCancel={(outbound) => setDialog({ kind: 'cancel-outbound', outbound })}
                        />
                    )}
                </div>

                <Sidebar
                    member={member}
                    details={payload.details}
                    actions={actions}
                    risk={payload.risk}
                    busyAction={busyAction}
                    onOpenDialog={setDialog}
                    onRetry={(url) => postAction(url, {}, 'retry')}
                />
            </div>

            {dialog?.kind === 'refund' && (
                <RefundDialog
                    refundable={actions.refundable}
                    currencySymbol={payload.meta.currency_symbol}
                    busy={busyAction === 'refund'}
                    onClose={() => setDialog(null)}
                    onSubmit={async (form) => {
                        const ok = await postAction(payload.routes.refund, form, 'refund');
                        if (ok) setDialog(null);
                    }}
                />
            )}

            {dialog?.kind === 'pause' && (
                <ConfirmDialog
                    title="Pause subscription"
                    message={`Pause the Direct Debit subscription for ${member.name}? No payments are collected while it is paused.`}
                    confirmLabel="Pause subscription"
                    busy={busyAction === 'pause'}
                    onClose={() => setDialog(null)}
                    onConfirm={async () => {
                        const ok = await postAction(payload.routes.pause_subscription, {}, 'pause');
                        if (ok) setDialog(null);
                    }}
                />
            )}

            {dialog?.kind === 'resume' && (
                <ConfirmDialog
                    title="Resume subscription"
                    message={`Resume the Direct Debit subscription for ${member.name}? Collections start again on the next billing date.`}
                    confirmLabel="Resume subscription"
                    busy={busyAction === 'resume'}
                    onClose={() => setDialog(null)}
                    onConfirm={async () => {
                        const ok = await postAction(payload.routes.resume_subscription, {}, 'resume');
                        if (ok) setDialog(null);
                    }}
                />
            )}

            {dialog?.kind === 'instalment-plan' && (
                <InstalmentPlanDialog
                    limits={actions.instalments}
                    currencySymbol={payload.meta.currency_symbol}
                    busy={busyAction === 'instalment-plan'}
                    onClose={() => setDialog(null)}
                    onSubmit={async (form) => {
                        const ok = await postAction(payload.routes.create_instalment_schedule, form, 'instalment-plan');
                        if (ok) setDialog(null);
                    }}
                />
            )}

            {dialog?.kind === 'cancel-schedule' && (
                <ConfirmDialog
                    danger
                    title="Cancel instalment plan"
                    message={`Cancel "${dialog.schedule.name}"? GoCardless stops collecting the instalments that are still to come. Instalments already collected are not refunded.`}
                    confirmLabel="Cancel plan"
                    busy={busyAction === `cancel-schedule-${dialog.schedule.id}`}
                    onClose={() => setDialog(null)}
                    onConfirm={async () => {
                        const ok = await postAction(dialog.schedule.cancel_url, {}, `cancel-schedule-${dialog.schedule.id}`);
                        if (ok) setDialog(null);
                    }}
                />
            )}

            {dialog?.kind === 'send-money' && (
                <SendMoneyDialog
                    memberName={member.name}
                    maxReferenceLength={actions.outbound.max_reference_length}
                    currencySymbol={payload.meta.currency_symbol}
                    busy={busyAction === 'send-money'}
                    onClose={() => setDialog(null)}
                    onSubmit={async (form) => {
                        const ok = await postAction(payload.routes.send_outbound_payment, form, 'send-money');
                        if (ok) setDialog(null);
                    }}
                />
            )}

            {dialog?.kind === 'cancel-outbound' && (
                <ConfirmDialog
                    danger
                    title="Cancel payment"
                    message={`Cancel the ${dialog.outbound.amount} payment to ${member.name}? It will not be sent.`}
                    confirmLabel="Cancel payment"
                    busy={busyAction === `cancel-outbound-${dialog.outbound.id}`}
                    onClose={() => setDialog(null)}
                    onConfirm={async () => {
                        const ok = await postAction(dialog.outbound.cancel_url, {}, `cancel-outbound-${dialog.outbound.id}`);
                        if (ok) setDialog(null);
                    }}
                />
            )}

            {dialog?.kind === 'cancel-mandate' && (
                <ConfirmDialog
                    danger
                    title="Cancel mandate"
                    message={`Cancel the Direct Debit mandate for ${member.name}? This stops all future collections. The member has to set up a new mandate to pay by Direct Debit again.`}
                    confirmLabel="Cancel mandate"
                    busy={busyAction === 'cancel-mandate'}
                    onClose={() => setDialog(null)}
                    onConfirm={async () => {
                        const ok = await postAction(payload.routes.cancel_mandate, {}, 'cancel-mandate');
                        if (ok) setDialog(null);
                    }}
                />
            )}
        </div>
    );
}
