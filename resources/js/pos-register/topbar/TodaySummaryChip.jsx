// @ts-check
import React, { useCallback, useEffect, useRef, useState } from 'react';
import { TrendingDown, TrendingUp } from 'lucide-react';
import { useStore } from '../hooks/useStore.js';
import { getJson } from '../services/api.js';
import { describeTodaySummary, readTodaySummary } from './todaySummaryText.js';

const POLL_INTERVAL_MS = 60_000;

/**
 * TodaySummaryChip — small read-only "today" chip in the topbar.
 *
 * Two rolling counters separated by a · so the cashier sees both:
 *  • their own register's contribution
 *  • the gym's running total for the day
 *
 * Polls /pos/register/{register}/today-summary every 60 seconds. The
 * endpoint reads today's rows from `transactions`. Drops silently to a
 * hidden state if it isn't available so this never blocks the topbar
 * render.
 *
 * Designed to be self-mounting — no store wiring, no global heartbeat
 * coupling. Lives or dies entirely inside this component.
 */
export default function TodaySummaryChip() {
    const registerId = useStore((s) => s.bootstrap.config?.registerId);
    // Two-register vs one-register stores read differently: when there is
    // only one register active for the business the "store total" and the
    // "register total" are identical, so compact down to a single number.
    const [data, setData] = useState({
        ...readTodaySummary(null),
        loaded: false,
        unavailable: false,
    });

    // Refs let us bail on fetches when the component has unmounted or
    // the register id has changed mid-flight without a stale resolve
    // clobbering the new state.
    const aliveRef = useRef(true);
    const registerIdRef = useRef(registerId);

    useEffect(() => {
        registerIdRef.current = registerId;
    }, [registerId]);

    useEffect(() => () => { aliveRef.current = false; }, []);

    const fetchOnce = useCallback(async () => {
        if (!registerId) return;
        const ridAtStart = registerId;
        try {
            const res = await getJson(`/pos/register/${registerId}/today-summary`);
            if (!aliveRef.current) return;
            // Guard against a stale resolve from before a register switch.
            if (registerIdRef.current !== ridAtStart) return;
            setData({
                ...readTodaySummary(res?.today),
                loaded: true,
                unavailable: false,
            });
        } catch (_e) {
            if (!aliveRef.current) return;
            // Mark unavailable so the chip silently disappears rather
            // than showing stale zeros — typical cause: the today-summary
            // route isn't reachable from this till.
            setData((prev) => ({ ...prev, loaded: true, unavailable: true }));
        }
    }, [registerId]);

    useEffect(() => {
        if (!registerId) return undefined;
        let handle = null;
        // Initial fetch on mount, then interval. Skip polling while the
        // tab is hidden — the chip refreshes on visibility restore so
        // the cashier always sees a fresh number when they return.
        const start = () => {
            if (handle == null) handle = setInterval(fetchOnce, POLL_INTERVAL_MS);
        };
        const stop = () => {
            if (handle != null) {
                clearInterval(handle);
                handle = null;
            }
        };
        const onVisibility = () => {
            if (typeof document === 'undefined') return;
            if (document.hidden) {
                stop();
            } else {
                fetchOnce();
                start();
            }
        };
        fetchOnce();
        if (typeof document === 'undefined' || !document.hidden) start();
        if (typeof document !== 'undefined') {
            document.addEventListener('visibilitychange', onVisibility);
        }
        return () => {
            stop();
            if (typeof document !== 'undefined') {
                document.removeEventListener('visibilitychange', onVisibility);
            }
        };
    }, [registerId, fetchOnce]);

    if (data.unavailable) return null;
    if (!data.loaded) return null;
    const view = describeTodaySummary(data);
    if (view.empty) {
        // No sales yet today — show a quiet "0 sold" placeholder so the
        // chip is still discoverable but doesn't shout for attention.
        return (
            <span
                className="pos-react-topbar__chip pos-react-topbar__chip--today pos-react-topbar__chip--today-empty"
                title={view.tooltip}
                aria-label={view.tooltip}
            >
                <TrendingUp className="pos-react-topbar__chip-icon" aria-hidden="true" size={15} strokeWidth={2.3} />
                <span>{view.label}</span>
            </span>
        );
    }

    // The figure is takings after refunds. When refunds have come off it the
    // chip says so, and a figure below zero (a refund today for an earlier
    // day's sale, before anything is sold) uses the quiet style and a falling
    // arrow rather than a green rising one.
    const Icon = view.belowZero ? TrendingDown : TrendingUp;

    return (
        <span
            className={`pos-react-topbar__chip pos-react-topbar__chip--today${view.belowZero ? ' pos-react-topbar__chip--today-empty' : ''}`}
            title={view.tooltip}
            aria-label={view.tooltip.replace(/\n/g, '. ')}
        >
            <Icon className="pos-react-topbar__chip-icon" aria-hidden="true" size={15} strokeWidth={2.3} />
            <span className="pos-react-topbar__today-count">{view.count}</span>
            <span className="pos-react-topbar__today-sep" aria-hidden="true">·</span>
            <span className="pos-react-topbar__today-revenue">{view.amount}</span>
            {view.label ? <span className="pos-react-topbar__today-sep" aria-hidden="true">{view.label}</span> : null}
        </span>
    );
}
