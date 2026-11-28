// @ts-check
import React, { useEffect, useRef } from 'react';
import { formatMoney } from '../util/money.js';

function prefersReducedMotion() {
    try {
        return typeof window !== 'undefined'
            && window.matchMedia
            && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    } catch (_e) {
        return false;
    }
}

/**
 * Money value that count-up animates whenever it changes — a small,
 * satisfying "the total just went up" cue when the cashier adds an
 * item (the same micro-interaction Square/Toast use).
 *
 * Performance note: this writes straight to the DOM node's textContent
 * on each animation frame and NEVER calls setState. So the tween runs
 * at 60fps without triggering a single React re-render — no churn, no
 * #185 hazard, and it composes safely inside memoised parents.
 *
 * Respects prefers-reduced-motion (jumps straight to the value) and
 * tracks the mid-tween value so a rapid second change continues
 * smoothly from wherever it was rather than snapping.
 */
export default function AnimatedMoney({ value, className, durationMs = 320 }) {
    const ref = useRef(null);
    // Last displayed numeric value — seeds the next tween's "from" so an
    // interruption mid-animation continues smoothly.
    const fromRef = useRef(Number(value) || 0);
    const rafRef = useRef(null);

    useEffect(() => {
        const el = ref.current;
        if (!el) return undefined;
        const to = Number(value) || 0;
        const from = fromRef.current;

        if (from === to || prefersReducedMotion()) {
            fromRef.current = to;
            el.textContent = formatMoney(to);
            return undefined;
        }

        let start = 0;
        const step = (ts) => {
            if (!start) start = ts;
            const t = Math.min(1, (ts - start) / durationMs);
            const eased = 1 - Math.pow(1 - t, 3); // easeOutCubic
            const current = from + (to - from) * eased;
            fromRef.current = current;
            el.textContent = formatMoney(current);
            if (t < 1) {
                rafRef.current = requestAnimationFrame(step);
            } else {
                fromRef.current = to;
                el.textContent = formatMoney(to);
            }
        };
        rafRef.current = requestAnimationFrame(step);
        return () => {
            if (rafRef.current) cancelAnimationFrame(rafRef.current);
        };
    }, [value, durationMs]);

    // Initial paint shows the formatted value so SSR / first render is
    // correct before the effect runs.
    return (
        <span ref={ref} className={className}>
            {formatMoney(Number(value) || 0)}
        </span>
    );
}
