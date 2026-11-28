// @ts-check
import { formatMoney } from '../util/money.js';

const COUNT_DISPLAY_CAP = 9999;

/**
 * Reads the today-summary endpoint's `today` block into plain numbers.
 *
 * @param {Record<string, unknown> | null | undefined} today
 */
export function readTodaySummary(today) {
    const t = today || {};
    const num = (v) => {
        const n = Number(v || 0);
        return Number.isFinite(n) ? n : 0;
    };

    return {
        salesCount: num(t.sales_count),
        salesTotal: num(t.sales_total),
        takings: num(t.gross_revenue),
        refundsTotal: num(t.refunds_total),
        registerSalesCount: num(t.register_sales_count),
        registerSalesTotal: num(t.register_sales_total),
        registerTakings: num(t.register_revenue),
        registerRefundsTotal: num(t.register_refunds_total),
        averageBasket: num(t.average_basket),
    };
}

/**
 * What the topbar chip says.
 *
 * The money figure is takings after refunds, the same basis as the Z-report.
 * A refund today for a sale from an earlier day comes off today's figure, so
 * with no sales yet it can be below zero. When refunds have been given the
 * tooltip spells out sold, refunded and after refunds on their own lines, so
 * a cashier never reads "0 sales" next to a minus figure with no reason.
 *
 * @param {ReturnType<typeof readTodaySummary>} s
 * @param {(amount: number) => string} [money]
 */
export function describeTodaySummary(s, money = formatMoney) {
    const hasRefunds = s.refundsTotal > 0;

    if (s.salesCount === 0 && !hasRefunds && s.takings === 0) {
        return {
            empty: true,
            count: '0',
            amount: '',
            label: 'Today: 0 sold',
            tooltip: 'No sales yet today',
            belowZero: false,
        };
    }

    const sales = `${s.salesCount} sale${s.salesCount === 1 ? '' : 's'}`;
    const lines = hasRefunds
        ? [
            `Today: ${sales} · ${money(s.salesTotal)} sold`,
            `Refunds: ${money(s.refundsTotal)}`,
            `Taken after refunds: ${money(s.takings)}`,
        ]
        : [`Today: ${sales} · ${money(s.takings)}`];

    if (s.registerSalesCount > 0 || s.registerRefundsTotal > 0) {
        lines.push(s.registerRefundsTotal > 0
            ? `This register: ${s.registerSalesCount} · ${money(s.registerTakings)} after ${money(s.registerRefundsTotal)} refunds`
            : `This register: ${s.registerSalesCount} · ${money(s.registerTakings)}`);
    }

    if (s.averageBasket > 0) {
        lines.push(`Avg basket: ${money(s.averageBasket)}`);
    }

    return {
        empty: false,
        count: String(Math.min(s.salesCount, COUNT_DISPLAY_CAP)),
        amount: money(s.takings),
        label: hasRefunds ? 'after refunds' : '',
        tooltip: lines.join('\n'),
        belowZero: s.takings < 0,
    };
}
