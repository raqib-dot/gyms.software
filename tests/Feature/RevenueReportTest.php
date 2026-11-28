<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Payment;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RevenueReportTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function revenue_page_renders_the_react_payload_from_real_rows(): void
    {
        $owner = $this->makeOwner();
        $member = User::factory()->member()->create(['gym_id' => $owner->gym_id]);

        // A recurring direct debit collection outside the POS.
        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'amount' => 40,
            'status' => 'succeeded',
            'payment_method' => 'direct_debit',
            'payment_type' => 'recurring',
            'is_recurring' => true,
            'processed_at' => now()->subDay(),
        ]);

        // A POS sale with a shop item and a class item.
        $transaction = Transaction::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'subtotal' => 60,
            'total_amount' => 60,
            'amount_due' => 0,
            'payment_status' => 'paid',
            'status' => 'completed',
            'completed_at' => now()->subDay(),
        ]);
        TransactionItem::create([
            'transaction_id' => $transaction->id,
            'name' => 'Protein bar',
            'item_type' => 'product',
            'quantity' => 1,
            'unit_price' => 45,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'line_total' => 45,
        ]);
        TransactionItem::create([
            'transaction_id' => $transaction->id,
            'name' => 'Yoga drop-in',
            'item_type' => 'class',
            'quantity' => 1,
            'unit_price' => 15,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'line_total' => 15,
        ]);

        $response = $this->actingAs($owner)->get('/reports/revenue');

        $response->assertStatus(200)
            ->assertViewHas('revenuePayload')
            ->assertSee('revenue-report-root', false);

        $payload = $response->viewData('revenuePayload');

        $this->assertSame('Revenue Report', $payload['meta']['title']);
        $this->assertCount(6, $payload['kpis']);
        $this->assertSame(100.0, collect($payload['kpis'])->firstWhere('key', 'total_revenue')['value']);
        $this->assertSame(2, collect($payload['kpis'])->firstWhere('key', 'transactions')['value']);

        // Method donut: 40 direct debit + 60 with no linked payment row.
        $methods = collect($payload['method_breakdown']['items']);
        $this->assertSame(40.0, $methods->firstWhere('key', 'direct_debit')['amount']);
        $this->assertSame(60.0, $methods->firstWhere('key', 'not_recorded')['amount']);

        // Category donut: the POS total is split 45/15 across its items.
        $categories = collect($payload['category_breakdown']['items']);
        $this->assertSame(40.0, $categories->firstWhere('key', 'memberships')['amount']);
        $this->assertSame(45.0, $categories->firstWhere('key', 'shop')['amount']);
        $this->assertSame(15.0, $categories->firstWhere('key', 'classes')['amount']);

        // Source donut: membership billing vs in-club POS.
        $sources = collect($payload['source_breakdown']['items']);
        $this->assertSame(40.0, $sources->firstWhere('key', 'membership_billing')['amount']);
        $this->assertSame(60.0, $sources->firstWhere('key', 'pos')['amount']);

        $this->assertSame(40.0, $payload['stats']['recurring_revenue']['amount']);
        $this->assertNotEmpty($payload['breakdown_rows']);
    }

    #[Test]
    public function refunds_are_counted_on_the_day_they_were_given_back(): void
    {
        $owner = $this->makeOwner();
        $member = User::factory()->member()->create(['gym_id' => $owner->gym_id]);

        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'amount' => 50,
            'status' => 'refunded',
            'payment_method' => 'card',
            'payment_type' => 'one_time',
            'processed_at' => now()->subDays(3),
            'refunded_at' => now()->subDay(),
            'refund_amount' => 50,
        ]);

        $response = $this->actingAs($owner)->getJson('/reports/revenue/data?preset=30d');

        $response->assertStatus(200);
        $kpis = collect($response->json('kpis'));

        $this->assertEquals(50, $kpis->firstWhere('key', 'refunds')['value']);
        // Collected 50, refunded 50 — nets out inside the window.
        $this->assertEquals(0, $kpis->firstWhere('key', 'total_revenue')['value']);
    }

    #[Test]
    public function a_staff_refund_is_taken_off_once_not_twice(): void
    {
        $owner = $this->makeOwner();
        $member = User::factory()->member()->create(['gym_id' => $owner->gym_id]);

        $payment = Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'amount' => 50,
            'status' => 'succeeded',
            'payment_method' => 'cash',
            'payment_provider' => 'cash',
            'payment_type' => 'one_time',
            'processed_at' => now()->subDays(3),
            'refund_amount' => 0,
            'refunded_at' => null,
        ]);

        // The real staff refund path: marks the original row refunded AND
        // writes a negative ledger row for the same money.
        app(\App\Services\PaymentService::class)->refundPaymentRecord($payment, 50, 'Changed mind', $owner);
        $this->assertSame(2, Payment::query()->where('gym_id', $owner->gym_id)->count());

        $response = $this->actingAs($owner)->getJson('/reports/revenue/data?preset=30d');

        $response->assertStatus(200);
        $kpis = collect($response->json('kpis'));

        $this->assertEquals(50, $kpis->firstWhere('key', 'refunds')['value']);
        // Took 50, gave 50 back: nothing left, not minus 50.
        $this->assertEquals(0, $kpis->firstWhere('key', 'total_revenue')['value']);
        // The ledger row is not a second sale.
        $this->assertEquals(1, $kpis->firstWhere('key', 'transactions')['value']);
    }

    #[Test]
    public function a_partly_refunded_till_sale_still_counts_its_takings(): void
    {
        $owner = $this->makeOwner();
        $member = User::factory()->member()->create(['gym_id' => $owner->gym_id]);

        $sale = Transaction::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'source' => 'pos',
            'subtotal' => 79.99,
            'total_amount' => 79.99,
            'amount_due' => 0,
            'payment_status' => 'paid',
            'status' => 'partially_refunded',
            'completed_at' => now()->subDays(2),
        ]);
        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'transaction_id' => $sale->id,
            'amount' => 79.99,
            'status' => 'succeeded',
            'payment_method' => 'card',
            'payment_type' => 'one_time',
            'processed_at' => now()->subDays(2),
            'refunded_at' => now()->subDay(),
            'refund_amount' => 9.99,
        ]);

        $kpis = collect($this->actingAs($owner)->getJson('/reports/revenue/data?preset=30d')->assertOk()->json('kpis'));

        // Taken 79.99, 9.99 given back: 70 net. Before, the sale dropped out
        // and only the refund was left, so the report went negative.
        $this->assertEquals(9.99, $kpis->firstWhere('key', 'refunds')['value']);
        $this->assertEquals(70, round((float) $kpis->firstWhere('key', 'total_revenue')['value'], 2));
    }

    #[Test]
    public function data_endpoint_honours_the_method_and_category_filters(): void
    {
        $owner = $this->makeOwner();
        $member = User::factory()->member()->create(['gym_id' => $owner->gym_id]);

        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'amount' => 40,
            'status' => 'succeeded',
            'payment_method' => 'direct_debit',
            'payment_type' => 'recurring',
            'processed_at' => now()->subDay(),
        ]);
        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'amount' => 25,
            'status' => 'succeeded',
            'payment_method' => 'cash',
            'payment_type' => 'one_time',
            'processed_at' => now()->subDay(),
        ]);

        $response = $this->actingAs($owner)->getJson('/reports/revenue/data?preset=30d&method=cash');

        $response->assertStatus(200)
            ->assertJsonPath('filters.method', 'cash');
        $this->assertEquals(25, collect($response->json('kpis'))->firstWhere('key', 'total_revenue')['value']);

        $response = $this->actingAs($owner)->getJson('/reports/revenue/data?preset=30d&category=memberships');

        $response->assertStatus(200)
            ->assertJsonPath('filters.category', 'memberships');
        $this->assertEquals(40, collect($response->json('kpis'))->firstWhere('key', 'total_revenue')['value']);
    }

    #[Test]
    public function revenue_csv_lists_the_same_money_as_the_report(): void
    {
        $owner = $this->makeOwner();
        $member = User::factory()->member()->create(['gym_id' => $owner->gym_id]);

        // A Direct Debit membership collection: a payment with no till sale.
        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'amount' => 40,
            'status' => 'succeeded',
            'payment_method' => 'direct_debit',
            'payment_type' => 'recurring',
            'is_recurring' => true,
            'processed_at' => now()->subDays(2),
            // 10 of it given back yesterday.
            'refund_amount' => 10,
            'refunded_at' => now()->subDay(),
        ]);

        // A paid till sale, taken by card.
        $sale = Transaction::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'subtotal' => 60,
            'total_amount' => 60,
            'amount_due' => 0,
            'payment_status' => 'paid',
            'status' => 'completed',
            'completed_at' => now()->subDays(2),
        ]);
        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'transaction_id' => $sale->id,
            'amount' => 60,
            'status' => 'succeeded',
            'payment_method' => 'card',
            'processed_at' => now()->subDays(2),
        ]);

        // A voided sale and a sale still waiting for payment: no money taken.
        foreach (['voided' => 'paid', 'pending' => 'pending'] as $status => $paymentStatus) {
            Transaction::factory()->create([
                'gym_id' => $owner->gym_id,
                'user_id' => $member->id,
                'subtotal' => 777,
                'total_amount' => 777,
                'amount_due' => $status === 'pending' ? 777 : 0,
                'payment_status' => $paymentStatus,
                'status' => $status,
                'completed_at' => null,
            ]);
        }

        $response = $this->actingAs($owner)->get('/reports/export/revenue?format=csv&preset=7d');
        $response->assertStatus(200);

        $rows = array_map('str_getcsv', array_filter(explode("\n", (string) $response->streamedContent())));
        $header = array_shift($rows);
        $amountAt = array_search('Amount', $header, true);
        $methodAt = array_search('Payment Method', $header, true);

        $amounts = array_map(fn ($row) => (float) str_replace(',', '', $row[$amountAt]), $rows);
        sort($amounts);
        // The refund is its own negative line, on the day it was given back.
        $this->assertSame([-10.0, 40.0, 60.0], $amounts);
        $this->assertEqualsCanonicalizing(['direct_debit', 'direct_debit', 'card'], array_column($rows, $methodAt));

        // The file adds up to the on-screen total.
        $kpis = collect($this->actingAs($owner)->getJson('/reports/revenue/data?preset=7d')->json('kpis'));
        $this->assertEquals($kpis->firstWhere('key', 'total_revenue')['value'], array_sum($amounts));
    }

    #[Test]
    public function revenue_csv_follows_the_method_category_and_location_filters_on_screen(): void
    {
        $owner = $this->makeOwner();
        $member = User::factory()->member()->create(['gym_id' => $owner->gym_id]);

        // A Direct Debit membership collection.
        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'amount' => 40,
            'status' => 'succeeded',
            'payment_method' => 'direct_debit',
            'payment_type' => 'recurring',
            'is_recurring' => true,
            'processed_at' => now()->subDays(2),
        ]);

        // Cash taken outside the till for something that is not a membership.
        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'membership_id' => null,
            'amount' => 25,
            'status' => 'succeeded',
            'payment_method' => 'cash',
            'payment_type' => 'one_time',
            'is_recurring' => false,
            'processed_at' => now()->subDays(2),
        ]);

        // A shop sale at the front desk till, paid by card.
        $sale = Transaction::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'subtotal' => 60,
            'total_amount' => 60,
            'amount_due' => 0,
            'payment_status' => 'paid',
            'status' => 'completed',
            'completed_at' => now()->subDays(2),
        ]);
        $sale->forceFill(['location' => 'Front desk'])->save();
        TransactionItem::create([
            'transaction_id' => $sale->id,
            'name' => 'Protein bar',
            'item_type' => 'product',
            'quantity' => 1,
            'unit_price' => 60,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'line_total' => 60,
        ]);
        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'transaction_id' => $sale->id,
            'amount' => 60,
            'status' => 'succeeded',
            'payment_method' => 'card',
            'processed_at' => now()->subDays(2),
        ]);

        $amounts = function (string $filters) use ($owner): array {
            $response = $this->actingAs($owner)->get('/reports/export/revenue?format=csv&preset=7d'.$filters);
            $response->assertStatus(200);

            $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", (string) $response->streamedContent()))));
            $header = array_shift($rows);
            $amountAt = array_search('Amount', $header, true);

            $amounts = array_map(fn ($row) => (float) $row[$amountAt], $rows);
            sort($amounts);

            return $amounts;
        };

        $this->assertSame([25.0, 40.0, 60.0], $amounts(''));
        $this->assertSame([60.0], $amounts('&method=card'));
        $this->assertSame([25.0], $amounts('&method=cash'));
        $this->assertSame([40.0], $amounts('&category=memberships'));
        $this->assertSame([60.0], $amounts('&category=shop'));
        $this->assertSame([60.0], $amounts('&scope='.urlencode('location:Front desk')));

        // A card-only file adds up to the card-only total on screen.
        $kpis = collect($this->actingAs($owner)->getJson('/reports/revenue/data?preset=7d&method=card')->json('kpis'));
        $this->assertEquals($kpis->firstWhere('key', 'total_revenue')['value'], array_sum($amounts('&method=card')));
    }

    #[Test]
    public function revenue_csv_keeps_references_as_text_and_amounts_as_plain_numbers(): void
    {
        $owner = $this->makeOwner();
        $member = User::factory()->member()->create(['gym_id' => $owner->gym_id]);

        // A bank transfer whose reference came from outside the gym, and a
        // refund over a thousand given back yesterday.
        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'amount' => 1500,
            'status' => 'succeeded',
            'payment_method' => 'bank_transfer',
            'payment_reference' => '=HYPERLINK("https://example.test","Open")',
            'processed_at' => now()->subDays(2),
            'refund_amount' => 1234,
            'refunded_at' => now()->subDay(),
        ]);

        $response = $this->actingAs($owner)->get('/reports/export/revenue?format=csv&preset=7d');
        $response->assertStatus(200);

        $rows = array_map('str_getcsv', array_filter(explode("\n", (string) $response->streamedContent())));
        $header = array_shift($rows);
        $referenceAt = array_search('Reference', $header, true);
        $amountAt = array_search('Amount', $header, true);

        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            // A spreadsheet shows the reference instead of running it.
            $this->assertSame('\'=HYPERLINK("https://example.test","Open")', $row[$referenceAt]);
        }

        // No thousands separator, so the refund stays a negative number and
        // is not turned into text.
        $amounts = array_column($rows, $amountAt);
        sort($amounts);
        $this->assertSame(['-1234.00', '1500.00'], $amounts);
    }

    #[Test]
    public function revenue_exports_are_logged_for_csv_and_pdf(): void
    {
        $owner = $this->makeOwner();

        $csv = $this->actingAs($owner)->get('/reports/export/revenue?format=csv&preset=7d');
        $csv->assertStatus(200);
        $this->assertStringContainsString('text/csv', (string) $csv->headers->get('Content-Type'));

        $pdf = $this->actingAs($owner)->get('/reports/export/revenue?format=pdf&preset=7d');
        $pdf->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $pdf->headers->get('Content-Type'));

        $this->assertDatabaseHas('gym_report_exports', [
            'gym_id' => $owner->gym_id,
            'report_type' => 'revenue',
            'format' => 'csv',
        ]);
        $this->assertDatabaseHas('gym_report_exports', [
            'gym_id' => $owner->gym_id,
            'report_type' => 'revenue',
            'format' => 'pdf',
        ]);
    }

    #[Test]
    public function a_till_sale_split_between_cash_and_card_counts_each_part_under_its_own_method(): void
    {
        $owner = $this->makeOwner();
        $member = User::factory()->member()->create(['gym_id' => $owner->gym_id]);

        $sale = Transaction::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'subtotal' => 60,
            'total_amount' => 60,
            'amount_due' => 0,
            'payment_status' => 'paid',
            'status' => 'completed',
            'completed_at' => now()->subDay(),
        ]);
        // Paid the way TransactionService::recordPaymentLegs records a split:
        // 20.00 cash, and 40.00 card with a 5.00 tip on the card leg.
        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'transaction_id' => $sale->id,
            'amount' => 20,
            'status' => 'succeeded',
            'payment_method' => 'cash',
            'payment_type' => 'one_time',
            'processed_at' => now()->subDay(),
        ]);
        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'transaction_id' => $sale->id,
            'amount' => 45,
            'status' => 'succeeded',
            'payment_method' => 'card',
            'payment_type' => 'one_time',
            'processed_at' => now()->subDay(),
            'metadata' => ['transaction_id' => $sale->id, 'tip_amount' => 5],
        ]);

        $payload = $this->actingAs($owner)->getJson('/reports/revenue/data?preset=7d')->assertOk()->json();

        // The donut splits the sale by what each method paid. It used to put
        // all 60.00 on card and show no cash at all.
        $methods = collect($payload['method_breakdown']['items']);
        $this->assertEquals(20, $methods->firstWhere('key', 'cash')['amount']);
        $this->assertEquals(40, $methods->firstWhere('key', 'card')['amount']);
        $this->assertEquals(60, collect($payload['kpis'])->firstWhere('key', 'total_revenue')['value']);

        // Filtered by method, each filter counts only its own part, not the
        // whole sale twice.
        foreach (['cash' => 20, 'card' => 40] as $method => $expected) {
            $filtered = $this->actingAs($owner)->getJson('/reports/revenue/data?preset=7d&method='.$method)->assertOk()->json();
            $this->assertEquals($expected, collect($filtered['kpis'])->firstWhere('key', 'total_revenue')['value'], $method);
            $this->assertEquals($expected, $filtered['breakdown_rows'][1]['gross'], $method);
            $this->assertEquals($expected, $filtered['method_breakdown']['total'], $method);
        }

        // The CSV has one line per method for the part each paid.
        $csv = function (string $filters) use ($owner): array {
            $response = $this->actingAs($owner)->get('/reports/export/revenue?format=csv&preset=7d'.$filters);
            $response->assertStatus(200);
            $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", (string) $response->streamedContent()))));
            $header = array_shift($rows);

            return collect($rows)
                ->mapWithKeys(fn ($row) => [$row[array_search('Payment Method', $header, true)] => (float) $row[array_search('Amount', $header, true)]])
                ->sortKeys()
                ->all();
        };

        $this->assertSame(['card' => 40.0, 'cash' => 20.0], $csv(''));
        $this->assertSame(['cash' => 20.0], $csv('&method=cash'));
        $this->assertSame(['card' => 40.0], $csv('&method=card'));
    }

    #[Test]
    public function money_in_another_currency_is_shown_on_its_own_and_never_added_to_the_gyms_currency(): void
    {
        $owner = $this->makeOwner();
        $owner->gym->forceFill(['currency' => 'EUR'])->save();
        $member = User::factory()->member()->create(['gym_id' => $owner->gym_id]);

        // Taken since the gym moved to euros.
        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'amount' => 100,
            'currency' => 'EUR',
            'status' => 'succeeded',
            'payment_method' => 'cash',
            'payment_type' => 'one_time',
            'processed_at' => now()->subDay(),
        ]);
        // A renewal still collected on a plan left in pounds, a till sale
        // in pounds, and a pound payment still owed.
        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'amount' => 40,
            'currency' => 'GBP',
            'status' => 'succeeded',
            'payment_method' => 'direct_debit',
            'payment_type' => 'recurring',
            'is_recurring' => true,
            'processed_at' => now()->subDay(),
        ]);
        $sale = Transaction::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'subtotal' => 15,
            'total_amount' => 15,
            'currency' => 'GBP',
            'amount_due' => 0,
            'payment_status' => 'paid',
            'status' => 'completed',
            'completed_at' => now()->subDay(),
        ]);
        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'transaction_id' => $sale->id,
            'amount' => 15,
            'currency' => 'GBP',
            'status' => 'succeeded',
            'payment_method' => 'card',
            'processed_at' => now()->subDay(),
        ]);
        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'amount' => 25,
            'currency' => 'GBP',
            'status' => 'pending',
            'payment_method' => 'direct_debit',
        ]);

        $kpi = fn (array $payload, string $key) => collect($payload['kpis'])->firstWhere('key', $key)['value'];

        // The gym's own currency by default: 100 euros, not 155 of anything.
        $euros = $this->actingAs($owner)->getJson('/reports/revenue/data?preset=7d')->assertOk()->json();
        $this->assertSame('EUR', $euros['meta']['currency']);
        $this->assertSame('€', $euros['meta']['currency_symbol']);
        $this->assertSame(['EUR', 'GBP'], array_column($euros['filters']['options']['currencies'], 'value'));
        $this->assertEquals(100, $kpi($euros, 'total_revenue'));
        $this->assertEquals(0, $kpi($euros, 'outstanding'));

        // Pounds when the owner picks them.
        $pounds = $this->actingAs($owner)->getJson('/reports/revenue/data?preset=7d&currency=GBP')->assertOk()->json();
        $this->assertSame('GBP', $pounds['filters']['currency']);
        $this->assertSame('£', $pounds['meta']['currency_symbol']);
        $this->assertEquals(55, $kpi($pounds, 'total_revenue'));
        $this->assertEquals(25, $kpi($pounds, 'outstanding'));

        // A currency the gym never took falls back to its own.
        $other = $this->actingAs($owner)->getJson('/reports/revenue/data?preset=7d&currency=USD')->assertOk()->json();
        $this->assertSame('EUR', $other['filters']['currency']);

        // The export from the page holds the currency on screen.
        $response = $this->actingAs($owner)->get('/reports/export/revenue?format=csv&preset=7d&currency=GBP');
        $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", (string) $response->streamedContent()))));
        $header = array_shift($rows);
        $this->assertEqualsCanonicalizing(['GBP', 'GBP'], array_column($rows, array_search('Currency', $header, true)));

        // A scheduled email's file lists every currency, each line labelled.
        $scheduled = app(\App\Services\Reports\GymReportCsv::class)->revenue($owner->gym_id, now()->subDays(7), now());
        $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", $scheduled))));
        $header = array_shift($rows);
        $byCurrency = [];
        foreach ($rows as $row) {
            $currency = $row[array_search('Currency', $header, true)];
            $byCurrency[$currency] = ($byCurrency[$currency] ?? 0) + (float) $row[array_search('Amount', $header, true)];
        }
        ksort($byCurrency);
        $this->assertEquals(['EUR' => 100, 'GBP' => 55], $byCurrency);
    }

    #[Test]
    public function a_refunded_other_payment_comes_off_the_other_category(): void
    {
        $owner = $this->makeOwner();
        $member = User::factory()->member()->create(['gym_id' => $owner->gym_id]);

        $payment = Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $member->id,
            'membership_id' => null,
            'amount' => 50,
            'status' => 'succeeded',
            'payment_method' => 'cash',
            'payment_provider' => 'cash',
            'payment_type' => 'one_time',
            'processed_at' => now()->subDays(3),
            'refund_amount' => 0,
            'refunded_at' => null,
        ]);
        app(\App\Services\PaymentService::class)->refundPaymentRecord($payment, 50, 'Charged by mistake', $owner);

        $kpis = collect($this->actingAs($owner)->getJson('/reports/revenue/data?preset=30d&category=other')->assertOk()->json('kpis'));

        // Taken 50, given 50 back. Before, "Other" kept the 50 and dropped
        // the refund.
        $this->assertEquals(50, $kpis->firstWhere('key', 'refunds')['value']);
        $this->assertEquals(0, $kpis->firstWhere('key', 'total_revenue')['value']);

        // Not a membership refund either.
        $memberships = collect($this->actingAs($owner)->getJson('/reports/revenue/data?preset=30d&category=memberships')->assertOk()->json('kpis'));
        $this->assertEquals(0, $memberships->firstWhere('key', 'refunds')['value']);
    }

    #[Test]
    public function a_failed_direct_debit_refund_does_not_lower_the_outstanding_balance(): void
    {
        $owner = $this->makeOwner();
        $owes = User::factory()->member()->create(['gym_id' => $owner->gym_id]);
        $refunded = User::factory()->member()->create(['gym_id' => $owner->gym_id]);

        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $owes->id,
            'amount' => 30,
            'status' => 'failed',
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
        ]);
        // The ledger row of a GoCardless refund the bank sent back, as
        // GoCardlessWebhookService::handleRefundEvent leaves it.
        Payment::factory()->create([
            'gym_id' => $owner->gym_id,
            'user_id' => $refunded->id,
            'amount' => -20,
            'status' => 'failed',
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'refunded_at' => now()->subDay(),
            'metadata' => ['refund_entry' => true, 'refund_reversed' => 'funds_returned'],
        ]);

        $outstanding = collect($this->actingAs($owner)->getJson('/reports/revenue/data?preset=30d')->assertOk()->json('kpis'))
            ->firstWhere('key', 'outstanding');
        $this->assertEquals(30, $outstanding['value']);
        $this->assertSame(1, $outstanding['members']);

        $overview = $this->actingAs($owner)->getJson('/reports/data?preset=30d')->assertOk()->json('highlights.outstanding');
        $this->assertEquals(30, $overview['value']);
        $this->assertSame(1, $overview['members']);
    }

    private function makeOwner(): User
    {
        $package = GymPackage::query()->create([
            'code' => 'revenue-report-'.uniqid(),
            'name' => 'Reports Package',
            'description' => 'Reports-enabled package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'reports_enabled' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        // TIMESTAMP fixtures must be written under the gym's timezone or
        // they read back shifted inside the request (see project notes).
        \App\Services\TenantContext::applyGymTimezoneByGymId($gym->id);

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }
}
