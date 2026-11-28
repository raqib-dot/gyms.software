<?php

namespace Tests\Feature;

use App\Events\PaymentSucceeded;
use App\Models\Gym;
use App\Models\GymEmailUsageCounter;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use App\Notifications\MembershipPaymentFailedNotification;
use App\Notifications\PaymentSuccessful;
use App\Services\EmailNotificationSettingsService;
use App\Services\GymBillingSettingsPayload;
use App\Services\MemberPaymentReceiptMailer;
use App\Services\PaymentService;
use App\Services\ReceiptNumberService;
use App\Services\ReceiptPdfService;
use App\Services\TenantContext;
use App\Services\TransactionService;
use Carbon\Carbon;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\MailManager;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * Member receipts: what they say about the gym, how they are numbered, the
 * tax line, refund documents and the automatic receipt email.
 */
class MemberPaymentReceiptsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Timestamps are written and read back in UTC. The receipt email
        // switches to the gym's own zone, as a queue worker does.
        TenantContext::applyGymTimezone('UTC');
    }

    protected function tearDown(): void
    {
        TenantContext::applyGymTimezone('UTC');

        parent::tearDown();
    }

    public function test_receipts_use_none_of_the_email_allowance_so_a_payment_failed_notice_still_goes_out(): void
    {
        // Basic allows 500 emails a month. A gym on weekly plans sends about
        // four receipts per member per month, so counted receipts could use
        // the whole allowance and hold back the notice that collects money.
        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'array');
        app(MailManager::class)->forgetMailers();

        [$gym, , $member, $membership] = $this->scenario([
            'payments' => ['tax' => ['pdf_receipts' => false]],
        ]);
        $package = GymPackage::query()->create([
            'code' => 'receipts-email-limited',
            'name' => 'Email limited',
            'description' => 'Three emails a month',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => ['monthly_email_limit' => 3],
        ]);
        $gym->forceFill(['gym_package_id' => $package->id])->save();
        GymEmailUsageCounter::query()->create([
            'gym_id' => $gym->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'total_sent' => 2,
        ]);

        // Sent the way a payment going through sends them. (The event also
        // emails staff, which counts like any other gym email.)
        foreach ([20, 20, 20] as $amount) {
            $this->assertTrue(app(MemberPaymentReceiptMailer::class)->send($this->payment($gym, $member, $membership, $amount)->id));
        }

        $member->notifyNow(
            new MembershipPaymentFailedNotification($membership, null, 'The bank refused the payment.'),
            ['mail'],
        );

        $subjects = collect(app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages())
            ->map(fn ($sent): string => (string) $sent->getOriginalMessage()->getSubject())
            ->all();

        $this->assertSame(3, collect($subjects)->filter(fn (string $subject): bool => $subject === 'Your receipt from Receipt Fitness')->count());
        $this->assertTrue(collect($subjects)->contains(fn (string $subject): bool => str_contains($subject, "payment didn't go through")));
        // Only the payment-failed notice was counted.
        $this->assertSame(3, (int) GymEmailUsageCounter::query()->where('gym_id', $gym->id)->value('total_sent'));
    }

    public function test_a_payment_made_before_tax_was_turned_on_shows_no_vat_line_or_number_afterwards(): void
    {
        // The gym registered for VAT and turned the switch on yesterday. A
        // payment from before then had no VAT in it, even though its receipt
        // is only opened now.
        [$gym, , $member, $membership] = $this->scenario([
            'pos' => ['receipt' => ['vat_number' => 'GB123456789']],
            'payments' => ['tax' => [
                'percentage' => 20,
                'inclusive_pricing' => true,
                'show_on_receipts' => true,
                'show_on_receipts_since' => now()->subDay()->toIso8601String(),
            ]],
        ]);
        $before = $this->payment($gym, $member, $membership, 60.00);
        $before->forceFill(['processed_at' => now()->subDays(3)])->save();
        $after = $this->payment($gym, $member, $membership, 60.00);

        $service = app(PaymentService::class);
        $old = $service->generateReceipt($before->fresh());
        $this->assertSame([], $old['tax_lines']);
        $this->assertNull($old['gym']['vat_number']);

        $html = view('payments.receipt', ['payment' => $before->fresh(), 'receipt' => $old])->render();
        $this->assertStringNotContainsString('VAT (20%) included', $html);
        $this->assertStringNotContainsString('GB123456789', $html);

        $new = $service->generateReceipt($after->fresh());
        $this->assertSame([['label' => 'VAT (20%) included', 'amount' => '£10.00']], $new['tax_lines']);
        $this->assertSame('GB123456789', $new['gym']['vat_number']);
    }

    public function test_a_receipt_already_issued_keeps_its_tax_line_when_the_settings_change(): void
    {
        [$gym, , $member, $membership] = $this->scenario([
            'pos' => ['receipt' => ['vat_number' => 'GB123456789']],
            'payments' => ['tax' => ['percentage' => 20, 'label' => 'VAT', 'inclusive_pricing' => true, 'show_on_receipts' => true]],
        ]);
        $issued = $this->payment($gym, $member, $membership, 60.00);
        $notIssued = $this->payment($gym, $member, $membership, 60.00);
        $noTaxYet = $this->payment($gym, $member, $membership, 60.00);

        $service = app(PaymentService::class);
        $this->assertSame('£10.00', $service->generateReceipt($issued)['tax_lines'][0]['amount']);

        // The gym changes its rate, label and number.
        $settings = $gym->fresh()->settings;
        data_set($settings, 'payments.tax.percentage', 5);
        data_set($settings, 'payments.tax.label', 'GST');
        data_set($settings, 'pos.receipt.vat_number', 'GST-999');
        $gym->forceFill(['settings' => $settings])->save();

        $again = $service->generateReceipt($issued->fresh());
        $this->assertSame([['label' => 'VAT (20%) included', 'amount' => '£10.00']], $again['tax_lines']);
        $this->assertSame('GB123456789', $again['gym']['vat_number']);
        $this->assertSame('VAT no.', $again['gym']['tax_number_label']);

        // A receipt issued from now on uses the new settings.
        $later = $service->generateReceipt($notIssued->fresh());
        $this->assertSame([['label' => 'GST (5%) included', 'amount' => '£2.86']], $later['tax_lines']);
        $this->assertSame('GST-999', $later['gym']['vat_number']);
        $this->assertSame('GST no.', $later['gym']['tax_number_label']);

        // A receipt issued while tax was off stays without it.
        $settings = $gym->fresh()->settings;
        data_set($settings, 'payments.tax.show_on_receipts', false);
        $gym->forceFill(['settings' => $settings])->save();
        $this->assertSame([], $service->generateReceipt($noTaxYet->fresh())['tax_lines']);

        data_set($settings, 'payments.tax.show_on_receipts', true);
        $gym->forceFill(['settings' => $settings])->save();
        $this->assertSame([], $service->generateReceipt($noTaxYet->fresh())['tax_lines']);
    }

    public function test_a_till_sale_shows_its_tax_only_once_the_gym_shows_tax_on_receipts(): void
    {
        // Products default to a 20% rate, so a gym that is not VAT registered
        // would otherwise print VAT on every till sale.
        [$gym, , $member] = $this->scenario();
        $service = app(PaymentService::class);

        $receipt = $service->generateReceipt($this->tillPayment($gym, $member, 'TXN-TAX-1'));
        $this->assertSame([], $receipt['tax_lines']);

        $settings = $gym->fresh()->settings ?? [];
        data_set($settings, 'pos.receipt.vat_number', 'GB123456789');
        data_set($settings, 'payments.tax.show_on_receipts', true);
        $gym->forceFill(['settings' => $settings])->save();

        $receipt = $service->generateReceipt($this->tillPayment($gym->fresh(), $member, 'TXN-TAX-2'));
        $this->assertSame([['label' => 'VAT', 'amount' => '£5.00']], $receipt['tax_lines']);
    }

    public function test_a_gym_moved_here_without_its_counter_carries_on_from_its_highest_number(): void
    {
        // The gym's payments came with it, numbered on the other server, but
        // its counter row stayed behind. RCP-0001 must not be handed out again.
        [$gym, , $member, $membership] = $this->scenario();
        $this->assertNull(DB::table('gym_receipt_sequences')->where('gym_id', $gym->id)->first());

        foreach (['RCP-0041', 'OLD-0007'] as $number) {
            $moved = $this->payment($gym, $member, $membership, 10);
            $moved->forceFill(['metadata' => ['receipt_number' => $number]])->save();
        }

        $receipt = app(PaymentService::class)->generateReceipt($this->payment($gym, $member, $membership, 10));

        $this->assertSame('RCP-0042', $receipt['receipt_number']);
    }

    public function test_issuing_a_receipt_number_does_not_clear_the_gym_report_figures(): void
    {
        // A payment's saved events clear the gym's cached reports. Giving a
        // receipt its number, or marking it emailed, changes no figure.
        Notification::fake();
        [$gym, , $member, $membership] = $this->scenario();
        $payment = $this->payment($gym, $member, $membership, 20);

        $updates = 0;
        Payment::updated(function () use (&$updates): void {
            $updates++;
        });

        app(PaymentService::class)->generateReceipt($payment);
        event(new PaymentSucceeded($this->payment($gym, $member, $membership, 20)));

        $this->assertSame(0, $updates);
        $this->assertNotNull(ReceiptNumberService::storedNumber($payment->fresh()));
    }

    public function test_the_attached_receipt_is_dated_in_the_gym_time_zone(): void
    {
        [$gym, , $member, $membership] = $this->scenario([
            'payments' => ['tax' => ['pdf_receipts' => true]],
        ]);
        $gym->forceFill(['timezone' => 'America/New_York'])->save();
        $payment = $this->payment($gym, $member, $membership, 20);
        $payment->forceFill(['processed_at' => Carbon::parse('2026-09-20 02:30:00', 'UTC')])->save();

        $pdfs = new class extends ReceiptPdfService {
            /** @var array<string, mixed> */
            public array $receipt = [];

            public function render(Payment $payment, array $receipt): ?string
            {
                $this->receipt = $receipt;

                return '%PDF-test';
            }
        };
        $this->app->instance(ReceiptPdfService::class, $pdfs);

        // The worker last worked for a gym in UTC.
        (new PaymentSuccessful($payment->fresh()))->toMail($member);

        $this->assertSame('19/09/2026 22:30', $pdfs->receipt['date']);
    }

    public function test_a_receipt_shows_the_gym_address_vat_number_and_tax_and_follows_the_gym_numbering(): void
    {
        [$gym, , $member, $membership] = $this->scenario([
            'pos' => ['receipt' => ['vat_number' => 'GB123456789']],
            'payments' => ['tax' => [
                'percentage' => 20,
                'label' => 'VAT',
                'inclusive_pricing' => true,
                'show_on_receipts' => true,
                'receipt_prefix' => 'GYM',
                'next_receipt_number' => 1001,
            ]],
        ]);
        $first = $this->payment($gym, $member, $membership, 60.00);
        $second = $this->payment($gym, $member, $membership, 30.00);

        $receipt = app(PaymentService::class)->generateReceipt($first);

        $this->assertSame('GYM-1001', $receipt['receipt_number']);
        $this->assertSame('1 High Street, Leeds, LS1 1AA', $receipt['gym']['address']);
        $this->assertSame('GB123456789', $receipt['gym']['vat_number']);
        $this->assertSame([['label' => 'VAT (20%) included', 'amount' => '£10.00']], $receipt['tax_lines']);

        $this->assertSame('GYM-1002', app(PaymentService::class)->generateReceipt($second)['receipt_number']);
        // A receipt keeps its number however often it is opened.
        $this->assertSame('GYM-1001', app(PaymentService::class)->generateReceipt($first->fresh())['receipt_number']);

        $html = view('payments.receipt', [
            'payment' => $first->fresh(),
            'receipt' => app(PaymentService::class)->generateReceipt($first->fresh()),
        ])->render();
        $this->assertStringContainsString('GYM-1001', $html);
        $this->assertStringContainsString('VAT no. GB123456789', $html);
        $this->assertStringContainsString('1 High Street, Leeds, LS1 1AA', $html);
        $this->assertStringContainsString('VAT (20%) included', $html);
    }

    public function test_no_tax_line_is_shown_until_the_gym_gives_its_vat_number(): void
    {
        // The rate defaults to 20%. A gym that is not VAT registered must not
        // hand out receipts that claim VAT.
        [$gym, , $member, $membership] = $this->scenario();
        $payment = $this->payment($gym, $member, $membership, 60.00);

        $receipt = app(PaymentService::class)->generateReceipt($payment);

        $this->assertSame([], $receipt['tax_lines']);
        $this->assertNull($receipt['gym']['vat_number']);
        $this->assertSame('RCP-0001', $receipt['receipt_number']);
    }

    public function test_the_default_tax_rate_and_a_vat_number_alone_do_not_put_tax_on_a_receipt(): void
    {
        // An Irish or German gym, or one that typed a US tax id into the VAT
        // number field, never chose the 20% default. Tax is only shown once
        // the owner turns on "Show tax on member receipts".
        [$gym, , $member, $membership] = $this->scenario([
            'pos' => ['receipt' => ['vat_number' => 'IE1234567T']],
        ]);

        $receipt = app(PaymentService::class)->generateReceipt($this->payment($gym, $member, $membership, 60.00));

        $this->assertSame([], $receipt['tax_lines']);
        $this->assertSame('IE1234567T', $receipt['gym']['vat_number']);
    }

    public function test_a_failed_or_pending_payment_gets_no_receipt_number_and_no_tax_line(): void
    {
        // Staff can open the receipt of any payment. One that failed took no
        // money, so it must not use up a number (numbers are never taken
        // back) or say how much VAT was in it.
        [$gym, , $member, $membership] = $this->scenario([
            'pos' => ['receipt' => ['vat_number' => 'GB123456789']],
            'payments' => ['tax' => ['percentage' => 20, 'inclusive_pricing' => true, 'show_on_receipts' => true]],
        ]);
        $failed = $this->payment($gym, $member, $membership, 60.00);
        $failed->forceFill(['status' => 'failed'])->save();
        $pending = $this->payment($gym, $member, $membership, 30.00);
        $pending->forceFill(['status' => 'pending'])->save();

        $service = app(PaymentService::class);
        foreach ([$failed, $pending] as $payment) {
            $receipt = $service->generateReceipt($payment->fresh());

            $this->assertSame('R-'.$payment->uuid, $receipt['receipt_number']);
            $this->assertSame([], $receipt['tax_lines']);
            $this->assertArrayNotHasKey('receipt_number', (array) $payment->fresh()->metadata);

            $html = view('payments.receipt', ['payment' => $payment->fresh(), 'receipt' => $receipt])->render();
            $this->assertStringNotContainsString('VAT (20%) included', $html);
        }

        $this->assertSame(0, (int) (DB::table('gym_receipt_sequences')->where('gym_id', $gym->id)->value('last_number') ?? 0));

        // Once the pending payment goes through, it takes the first number.
        $pending->forceFill(['status' => 'succeeded'])->save();
        $receipt = $service->generateReceipt($pending->fresh());
        $this->assertSame('RCP-0001', $receipt['receipt_number']);
        $this->assertSame('£5.00', $receipt['tax_lines'][0]['amount']);
    }

    public function test_a_refund_the_bank_sent_back_gets_no_receipt_number(): void
    {
        [$gym, , $member, $membership] = $this->scenario();
        $payment = $this->payment($gym, $member, $membership, 40.00);
        $refundRow = Payment::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'amount' => -40.00,
            'currency' => 'GBP',
            'status' => 'failed',
            'processed_at' => now(),
            'metadata' => [
                'refund_entry' => true,
                'refund_for_payment_id' => $payment->id,
                'refund_reversed' => 'funds_returned',
            ],
        ]);

        $receipt = app(PaymentService::class)->generateReceipt($refundRow);

        $this->assertSame('R-'.$refundRow->uuid, $receipt['receipt_number']);
        $this->assertArrayNotHasKey('receipt_number', (array) $refundRow->fresh()->metadata);
    }

    public function test_payments_made_before_the_series_started_keep_their_old_reference(): void
    {
        // The migration dates every gym's series from the day it runs. A
        // receipt a member already downloaded must not change number, and
        // old receipts opened later must not take numbers from the series.
        [$gym, , $member, $membership] = $this->scenario();
        $gym->forceFill(['created_at' => now()->subYears(2)])->save();
        DB::table('gym_receipt_sequences')->insert([
            'gym_id' => $gym->id,
            'last_number' => 0,
            'numbering_started_at' => now()->subDay(),
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        $old = $this->payment($gym, $member, $membership, 25.00);
        $old->forceFill(['processed_at' => now()->subMonths(18)])->save();
        $new = $this->payment($gym, $member, $membership, 25.00);

        $service = app(PaymentService::class);
        $this->assertSame('R-'.$old->uuid, $service->generateReceipt($old->fresh())['receipt_number']);
        $this->assertArrayNotHasKey('receipt_number', (array) $old->fresh()->metadata);
        $this->assertSame('RCP-0001', $service->generateReceipt($new->fresh())['receipt_number']);
    }

    public function test_a_gym_opened_after_the_series_started_numbers_all_its_payments_but_not_older_ones_moved_in(): void
    {
        // Another gym's row shows when the series started on this server.
        [$earlierGym] = $this->scenario();
        DB::table('gym_receipt_sequences')->insert([
            'gym_id' => $earlierGym->id,
            'last_number' => 0,
            'numbering_started_at' => now()->subDays(10),
            'created_at' => now()->subDays(10),
            'updated_at' => now()->subDays(10),
        ]);

        // A gym moved here from another server, with a payment from before.
        [$movedGym, , $member, $membership] = $this->scenario();
        $movedGym->forceFill(['created_at' => now()->subYears(3)])->save();
        $old = $this->payment($movedGym, $member, $membership, 25.00);
        $old->forceFill(['processed_at' => now()->subMonths(6)])->save();
        $new = $this->payment($movedGym, $member, $membership, 25.00);

        $service = app(PaymentService::class);
        $this->assertSame('R-'.$old->uuid, $service->generateReceipt($old->fresh())['receipt_number']);
        $this->assertSame('RCP-0001', $service->generateReceipt($new->fresh())['receipt_number']);
    }

    public function test_a_refund_names_the_receipt_number_of_the_payment_even_if_nobody_opened_it(): void
    {
        [$gym, , $member, $membership] = $this->scenario();
        $payment = $this->payment($gym, $member, $membership, 30.00);
        // Paid in cash, so the refund needs no provider.
        $payment->forceFill(['payment_method' => 'cash', 'payment_provider' => 'manual'])->save();
        $service = app(PaymentService::class);

        $service->refundPaymentRecord($payment->fresh(), 10.00, 'Missed class');

        $refundRow = Payment::query()->where('gym_id', $gym->id)->where('amount', '<', 0)->firstOrFail();
        $refund = $service->generateReceipt($refundRow);

        // The payment's receipt is numbered first, so its number comes first.
        $this->assertSame('RCP-0001', $refund['refund_for']);
        $this->assertSame('RCP-0002', $refund['receipt_number']);
        $this->assertSame('RCP-0001', $service->generateReceipt($payment->fresh())['receipt_number']);
    }

    public function test_no_receipt_email_goes_to_a_till_placeholder_address(): void
    {
        Notification::fake();
        [$gym, , $member, $membership] = $this->scenario();
        $member->forceFill(['email' => 'till-'.$gym->id.'-abcdefghij@no-email.invalid'])->save();

        event(new PaymentSucceeded($this->payment($gym, $member, $membership, 20)));

        Notification::assertNotSentTo($member, PaymentSuccessful::class);
    }

    public function test_setting_the_next_receipt_number_lower_never_repeats_a_number(): void
    {
        [$gym, , $member, $membership] = $this->scenario([
            'payments' => ['tax' => ['receipt_prefix' => 'RCP', 'next_receipt_number' => 50]],
        ]);

        $this->assertSame('RCP-0050', app(PaymentService::class)->generateReceipt($this->payment($gym, $member, $membership, 10))['receipt_number']);

        $settings = $gym->fresh()->settings;
        data_set($settings, 'payments.tax.next_receipt_number', 1);
        $gym->forceFill(['settings' => $settings])->save();

        $this->assertSame('RCP-0051', app(PaymentService::class)->generateReceipt($this->payment($gym, $member, $membership, 10))['receipt_number']);
        $this->assertSame(52, app(GymBillingSettingsPayload::class)->form($gym->fresh())['tax']['next_receipt_number']);
    }

    public function test_a_refund_is_its_own_document_and_does_not_list_the_sold_items(): void
    {
        [$gym, , $member] = $this->scenario();
        $sale = Transaction::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'transaction_number' => 'TXN-SALE-1',
            'subtotal' => 34.99,
            'total_amount' => 34.99,
            'currency' => 'GBP',
        ]);
        TransactionItem::query()->create([
            'uuid' => (string) Str::uuid(),
            'transaction_id' => $sale->id,
            'name' => 'Protein tub',
            'item_type' => 'product',
            'quantity' => 1,
            'unit_price' => 34.99,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'line_total' => 34.99,
        ]);
        $payment = Payment::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'transaction_id' => $sale->id,
            'payment_method' => 'cash',
            'payment_provider' => 'manual',
            'amount' => 34.99,
            'currency' => 'GBP',
            'status' => 'succeeded',
            'processed_at' => now(),
        ]);

        $service = app(PaymentService::class);
        $original = $service->generateReceipt($payment);
        $this->assertSame('RCP-0001', $original['receipt_number']);
        $this->assertSame('TXN-SALE-1', $original['sale_number']);
        $this->assertSame('Protein tub', $original['items'][0]['description']);

        $service->refundPaymentRecord($payment->fresh(), 34.99, 'Damaged tub');

        $refundRow = Payment::query()
            ->where('gym_id', $gym->id)
            ->where('amount', '<', 0)
            ->firstOrFail();
        $refund = $service->generateReceipt($refundRow);

        $this->assertSame('Refund', $refund['title']);
        $this->assertSame('RCP-0002', $refund['receipt_number']);
        $this->assertSame('RCP-0001', $refund['refund_for']);
        $this->assertSame([], $refund['items']);
        $this->assertSame('£34.99', $refund['total']);
    }

    public function test_the_till_receipt_names_the_gym_address_and_vat_number(): void
    {
        [$gym, , $member] = $this->scenario([
            'pos' => ['receipt' => ['vat_number' => 'GB987654321']],
        ]);
        $sale = Transaction::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'subtotal' => 5,
            'total_amount' => 5,
        ]);
        $sale->load(['items.product', 'user', 'staff', 'gym']);

        $receiptData = app(TransactionService::class)->generateReceipt($sale);
        $this->assertSame('1 High Street, Leeds, LS1 1AA', $receiptData['gym']['address']);
        $this->assertSame('GB987654321', $receiptData['gym']['vat_number']);

        $html = view('pos.receipt', ['transaction' => $sale, 'receiptData' => $receiptData])->render();
        $this->assertStringContainsString('1 High Street, Leeds, LS1 1AA', $html);
        $this->assertStringContainsString('VAT no. GB987654321', $html);
    }

    public function test_the_member_is_emailed_one_receipt_when_a_payment_succeeds(): void
    {
        Notification::fake();
        [$gym, , $member, $membership] = $this->scenario([
            'payments' => ['tax' => ['pdf_receipts' => true]],
        ]);
        $payment = $this->payment($gym, $member, $membership, 49.99, 'EUR');

        // The event can fire twice for one payment. One email goes out.
        event(new PaymentSucceeded($payment));
        event(new PaymentSucceeded($payment->fresh()));

        Notification::assertSentToTimes($member, PaymentSuccessful::class, 1);
        $metadata = $payment->fresh()->metadata;
        $this->assertNotEmpty($metadata['receipt_emailed_at'] ?? null);
        $this->assertSame('RCP-0001', $metadata['receipt_number'] ?? null);

        $mail = (new PaymentSuccessful($payment->fresh()))->toMail($member);
        $this->assertSame('Your receipt from Receipt Fitness', $mail->subject);
        $this->assertStringContainsString('€49.99', implode(' ', $mail->introLines));
        $this->assertStringContainsString('RCP-0001', implode(' ', $mail->introLines));
        $this->assertStringContainsString('/member/billing/payments/'.$payment->id.'/receipt', (string) $mail->actionUrl);
        $this->assertCount(1, $mail->rawAttachments);
        $this->assertStringStartsWith('%PDF', $mail->rawAttachments[0]['data']);

        // Render through the delivery channel: toMail() alone only exposes
        // the receipt data and would miss a fallback to Laravel's old design.
        Storage::fake('local');
        $gym->update(['logo_path' => 'gyms/'.$gym->id.'/receipt-logo.png']);
        Storage::disk('local')->put($gym->logo_path, file_get_contents(public_path('images/logo-blue.png')));
        $mailer = new Mailer('receipt-presentation', app('view'), new ArrayTransport, new Dispatcher);
        $mailer->alwaysFrom('noreply@gyms.software', 'Gyms Software');
        $factory = Mockery::mock(MailFactory::class);
        $factory->shouldReceive('mailer')->andReturn($mailer);
        $this->app->instance(MailFactory::class, $factory);

        $email = app(MailChannel::class)
            ->send($member, new PaymentSuccessful($payment->fresh()))
            ->getSymfonySentMessage()->getOriginalMessage();

        $this->assertStringContainsString('class="email-shell"', $email->getHtmlBody());
        $this->assertStringContainsString('alt="Receipt Fitness"', $email->getHtmlBody());
        $this->assertStringContainsString('src="cid:', $email->getHtmlBody());
        $this->assertStringContainsString('€49.99', $email->getHtmlBody());
        $this->assertStringContainsString('RCP-0001', $email->getHtmlBody());
        // The gym signs off before the copy-the-link small print.
        $this->assertMatchesRegularExpression('#<p>Receipt Fitness</p>.*trouble clicking#s', $email->getHtmlBody());
        $this->assertStringContainsString('€49.99', $email->getTextBody());
        $this->assertCount(2, $email->getAttachments());
        $this->assertStringStartsWith('%PDF', $email->getAttachments()[1]->getBody());
    }

    public function test_no_receipt_email_when_the_gym_or_the_platform_turned_receipts_off(): void
    {
        Notification::fake();
        [$gym, , $member, $membership] = $this->scenario([
            'payments' => ['billing' => ['automatic_receipts' => false]],
        ]);
        event(new PaymentSucceeded($this->payment($gym, $member, $membership, 20)));
        Notification::assertNotSentTo($member, PaymentSuccessful::class);

        [$otherGym, , $otherMember, $otherMembership] = $this->scenario();
        app(EmailNotificationSettingsService::class)->setEnabled('payment_receipts', false);
        event(new PaymentSucceeded($this->payment($otherGym, $otherMember, $otherMembership, 20)));
        Notification::assertNotSentTo($otherMember, PaymentSuccessful::class);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{0: Gym, 1: User, 2: User, 3: Membership}
     */
    private function scenario(array $settings = []): array
    {
        $gym = Gym::factory()->create([
            'name' => 'Receipt Fitness',
            'address_line_1' => '1 High Street',
            'address_line_2' => null,
            'city' => 'Leeds',
            'postcode' => 'LS1 1AA',
            'settings' => $settings,
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'member'.$gym->id.'@example.test',
            'approved_at' => now(),
            'is_active' => true,
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 49.99,
            'billing_period' => 'monthly',
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
        ]);

        return [$gym, $owner, $member, $membership];
    }

    /**
     * A till sale of 30.00 with 5.00 tax on its lines, paid in full.
     */
    private function tillPayment(Gym $gym, User $member, string $saleNumber): Payment
    {
        $sale = Transaction::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'transaction_number' => $saleNumber,
            'subtotal' => 25.00,
            'tax_amount' => 5.00,
            'total_amount' => 30.00,
            'currency' => 'GBP',
        ]);

        return Payment::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'transaction_id' => $sale->id,
            'payment_method' => 'cash',
            'payment_provider' => 'manual',
            'amount' => 30.00,
            'currency' => 'GBP',
            'status' => 'succeeded',
            'processed_at' => now(),
        ]);
    }

    private function payment(Gym $gym, User $member, Membership $membership, float $amount, string $currency = 'GBP'): Payment
    {
        return Payment::factory()->forMembership($membership)->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'amount' => $amount,
            'currency' => $currency,
            'status' => 'succeeded',
            'processed_at' => now(),
            'refund_amount' => 0,
            'metadata' => [],
        ]);
    }
}
