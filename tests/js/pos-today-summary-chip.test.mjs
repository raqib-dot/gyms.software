// @ts-check
//
// The till's "today" chip shows takings after refunds, the same figure the
// Z-report nets to. A refund today for yesterday's sale, with nothing sold
// yet, makes that figure negative. The chip must not then read "0 sales"
// next to a minus figure with a rising arrow and no word about refunds.
// The server half is tests/Feature/PosEndOfDayFiguresTest.php.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

import {
    describeTodaySummary,
    readTodaySummary,
} from '../../resources/js/pos-register/topbar/todaySummaryText.js';

const money = (n) => `${n < 0 ? '-' : ''}£${Math.abs(n).toFixed(2)}`;

test('nothing sold and nothing refunded shows the quiet empty chip', () => {
    const view = describeTodaySummary(readTodaySummary({ sales_count: 0, gross_revenue: 0 }), money);
    assert.equal(view.empty, true);
    assert.equal(view.label, 'Today: 0 sold');
    assert.equal(view.tooltip, 'No sales yet today');
});

test('a missing or broken payload reads as the empty chip, not NaN', () => {
    assert.equal(describeTodaySummary(readTodaySummary(null), money).empty, true);
    assert.equal(describeTodaySummary(readTodaySummary({ sales_count: 'x', gross_revenue: undefined }), money).empty, true);
});

test('sales with no refunds read as before', () => {
    const view = describeTodaySummary(readTodaySummary({
        sales_count: 3,
        sales_total: 45,
        gross_revenue: 45,
        refunds_total: 0,
        register_sales_count: 2,
        register_sales_total: 30,
        register_revenue: 30,
        register_refunds_total: 0,
        average_basket: 15,
    }), money);

    assert.equal(view.empty, false);
    assert.equal(view.count, '3');
    assert.equal(view.amount, '£45.00');
    assert.equal(view.label, '');
    assert.equal(view.belowZero, false);
    assert.equal(view.tooltip, 'Today: 3 sales · £45.00\nThis register: 2 · £30.00\nAvg basket: £15.00');
});

test('a refund of yesterday\'s sale with no sales today is labelled, not shown as sales', () => {
    const view = describeTodaySummary(readTodaySummary({
        sales_count: 0,
        sales_total: 0,
        gross_revenue: -20,
        refunds_total: 20,
        register_sales_count: 0,
        register_sales_total: 0,
        register_revenue: -20,
        register_refunds_total: 20,
        average_basket: 0,
    }), money);

    assert.equal(view.empty, false, 'The refund must not be hidden behind "0 sold".');
    assert.equal(view.amount, '-£20.00');
    assert.equal(view.label, 'after refunds');
    assert.equal(view.belowZero, true);
    assert.equal(
        view.tooltip,
        'Today: 0 sales · £0.00 sold\nRefunds: £20.00\nTaken after refunds: -£20.00\nThis register: 0 · -£20.00 after £20.00 refunds',
    );
});

test('refunds on a day with sales say what was sold and what came off', () => {
    const view = describeTodaySummary(readTodaySummary({
        sales_count: 1,
        sales_total: 30,
        gross_revenue: 25,
        refunds_total: 5,
        register_sales_count: 0,
        register_refunds_total: 0,
        average_basket: 30,
    }), money);

    assert.equal(view.amount, '£25.00');
    assert.equal(view.label, 'after refunds');
    assert.equal(view.belowZero, false);
    assert.match(view.tooltip, /^Today: 1 sale · £30\.00 sold\nRefunds: £5\.00\nTaken after refunds: £25\.00/);
});

test('a huge count is capped so the chip keeps its width', () => {
    const view = describeTodaySummary(readTodaySummary({ sales_count: 123456, sales_total: 1, gross_revenue: 1 }), money);
    assert.equal(view.count, '9999');
    assert.match(view.tooltip, /123456 sales/);
});

test('the chip renders from the helper', () => {
    const chip = readFileSync('resources/js/pos-register/topbar/TodaySummaryChip.jsx', 'utf8');
    assert.match(chip, /describeTodaySummary\(data\)/);
    assert.match(chip, /readTodaySummary\(res\?\.today\)/);
});
