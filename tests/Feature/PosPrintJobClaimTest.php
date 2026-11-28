<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\PosPrinter;
use App\Models\PosPrintJob;
use App\Models\PosRegister;
use App\Models\PosRegisterSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The till app prints but cannot ask the site for anything, so the till page
 * takes the jobs waiting for its printer and says how each one went. A job
 * goes to one till only, an old one is not printed late, and one that keeps
 * failing is left for a person.
 */
class PosPrintJobClaimTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $staff;

    private PosPrinter $printer;

    private PosRegister $till;

    protected function setUp(): void
    {
        parent::setUp();

        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Till package',
            'description' => 'Till package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['epos' => true],
            'limits' => [],
        ]);

        $this->gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'currency' => 'GBP',
            'timezone' => 'Europe/London',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $this->staff = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'gym_owner',
        ]);

        $this->printer = $this->makePrinter('Counter printer', '192.168.1.50', true);
        $this->till = $this->makeTill('Front desk', 'FD1', $this->printer);
    }

    #[Test]
    public function a_till_is_handed_the_jobs_for_its_printer_and_nobody_else_gets_them(): void
    {
        $receipt = $this->queueReceipt($this->printer);
        $this->queueDrawerKick();
        $this->queueTestPage();
        $otherTill = $this->makeTill('Shop', 'SH1', $this->printer);

        $first = $this->claim($this->till)->assertOk();

        $first->assertJsonPath('printer.name', 'Counter printer')
            ->assertJsonPath('printer.address', '192.168.1.50')
            ->assertJsonCount(3, 'jobs')
            ->assertJsonPath('jobs.0.id', $receipt->id)
            ->assertJsonPath('jobs.0.type', 'receipt')
            ->assertJsonPath('jobs.0.attempt', 1)
            ->assertJsonPath('jobs.0.payload.order_number', 'R-1001')
            ->assertJsonPath('jobs.0.payload.items.0.name', 'Protein bar')
            ->assertJsonPath('jobs.1.type', 'cash_drawer_kick')
            ->assertJsonPath('jobs.2.type', 'test')
            ->assertJsonPath('print_jobs.pending', 3);

        $this->assertSame(
            [PosPrintJob::STATUS_PRINTING],
            PosPrintJob::query()->distinct()->pluck('status')->all()
        );
        $this->assertSame(1, (int) $receipt->fresh()->attempts);

        // The second till shares the printer and asks straight after.
        $this->claim($otherTill)->assertOk()->assertJsonCount(0, 'jobs');
        $this->claim($this->till)->assertOk()->assertJsonCount(0, 'jobs');
    }

    #[Test]
    public function a_job_for_another_printer_is_left_where_it_is(): void
    {
        $backOffice = $this->makePrinter('Back office', '192.168.1.60', false);
        $theirs = $this->queueReceipt($backOffice);
        // Queued from a till with no printer picked, so it belongs to the
        // gym's default printer, which is the one this till prints to.
        $unaddressed = $this->queueReceipt(null);

        $this->claim($this->till)
            ->assertOk()
            ->assertJsonCount(1, 'jobs')
            ->assertJsonPath('jobs.0.id', $unaddressed->id);

        $this->assertSame(PosPrintJob::STATUS_QUEUED, $theirs->fresh()->status);

        $backTill = $this->makeTill('Office', 'OF1', $backOffice);

        $this->claim($backTill)
            ->assertOk()
            ->assertJsonCount(1, 'jobs')
            ->assertJsonPath('jobs.0.id', $theirs->id);
    }

    #[Test]
    public function the_till_says_a_job_printed(): void
    {
        $job = $this->queueReceipt($this->printer);
        $this->claim($this->till)->assertOk();

        $this->answer($job, ['status' => 'printed', 'attempt' => 1])
            ->assertOk()
            ->assertJsonPath('changed', true)
            ->assertJsonPath('job.status', PosPrintJob::STATUS_PRINTED)
            ->assertJsonPath('print_jobs.pending', 0);

        $this->assertSame(PosPrintJob::STATUS_PRINTED, $job->fresh()->status);
        $this->assertNull($job->fresh()->error);
    }

    #[Test]
    public function a_job_that_keeps_failing_is_left_for_a_person(): void
    {
        $job = $this->queueReceipt($this->printer);
        $reason = 'The till could not reach Counter printer. Check it is switched on, then print it again.';

        for ($try = 1; $try <= PosPrintJob::MAX_ATTEMPTS; $try++) {
            $this->claim($this->till)->assertOk()->assertJsonPath('jobs.0.attempt', $try);

            $this->answer($job, ['status' => 'failed', 'attempt' => $try, 'error' => $reason])
                ->assertOk()
                ->assertJsonPath('job.status', PosPrintJob::STATUS_FAILED)
                ->assertJsonPath('job.can_retry', $try < PosPrintJob::MAX_ATTEMPTS)
                ->assertJsonPath('print_jobs.failed', 1);

            $this->assertSame($reason, $job->fresh()->error);

            // A failed job is not handed out again until somebody asks.
            $this->claim($this->till)->assertOk()->assertJsonCount(0, 'jobs');

            $retry = $this->actingAs($this->staff)
                ->postJson('/pos/register/'.$this->till->id.'/print-jobs/'.$job->id.'/retry');

            $try < PosPrintJob::MAX_ATTEMPTS ? $retry->assertOk() : $retry->assertStatus(422);
        }

        $this->assertSame(PosPrintJob::STATUS_FAILED, $job->fresh()->status);
        $this->assertSame(PosPrintJob::MAX_ATTEMPTS, (int) $job->fresh()->attempts);
    }

    #[Test]
    public function an_answer_about_an_earlier_try_changes_nothing(): void
    {
        $job = $this->queueReceipt($this->printer);
        $this->claim($this->till)->assertOk();
        $this->answer($job, ['status' => 'failed', 'attempt' => 1])->assertOk();

        $this->assertSame('The printer did not print this.', $job->fresh()->error);

        $this->actingAs($this->staff)
            ->postJson('/pos/register/'.$this->till->id.'/print-jobs/'.$job->id.'/retry')
            ->assertOk();

        // Queued again and not yet taken: there is no try to answer for.
        $this->answer($job, ['status' => 'printed', 'attempt' => 1])
            ->assertOk()
            ->assertJsonPath('changed', false);

        $this->claim($this->till)->assertOk()->assertJsonPath('jobs.0.attempt', 2);

        $this->answer($job, ['status' => 'printed', 'attempt' => 1])
            ->assertOk()
            ->assertJsonPath('changed', false)
            ->assertJsonPath('job.status', PosPrintJob::STATUS_PRINTING);

        $this->answer($job, ['status' => 'printed', 'attempt' => 2])
            ->assertOk()
            ->assertJsonPath('changed', true);

        $this->answer($job, ['status' => 'cancelled'])->assertStatus(422);
    }

    #[Test]
    public function a_job_nobody_printed_in_time_is_let_go_and_not_printed_late(): void
    {
        $oldReceipt = $this->queueReceipt($this->printer);
        $oldKick = $this->queueDrawerKick();
        $freshKick = $this->queueDrawerKick();
        $silent = $this->queueReceipt($this->printer);
        $fresh = $this->queueReceipt($this->printer);

        $this->age($oldReceipt, 11);
        $this->age($oldKick, 3);
        DB::table('pos_print_jobs')->where('id', $silent->id)->update(['status' => PosPrintJob::STATUS_PRINTING]);
        $this->age($silent, 61);

        $this->claim($this->till)
            ->assertOk()
            ->assertJsonCount(2, 'jobs')
            ->assertJsonPath('jobs.0.id', $freshKick->id)
            ->assertJsonPath('jobs.1.id', $fresh->id);

        $this->assertSame(PosPrintJob::STATUS_CANCELLED, $oldReceipt->fresh()->status);
        $this->assertSame('This was not printed in time. Print it again if you still need it.', $oldReceipt->fresh()->error);
        $this->assertSame(PosPrintJob::STATUS_CANCELLED, $oldKick->fresh()->status);
        $this->assertSame('The drawer was not opened in time. Open it again if you still need to.', $oldKick->fresh()->error);
        $this->assertSame(PosPrintJob::STATUS_FAILED, $silent->fresh()->status);
    }

    #[Test]
    public function somebody_from_another_gym_cannot_take_or_answer_for_a_job(): void
    {
        $job = $this->queueReceipt($this->printer);
        $stranger = User::factory()->create([
            'gym_id' => Gym::factory()->create()->id,
            'role' => 'gym_owner',
        ]);

        $claim = $this->actingAs($stranger)->postJson('/pos/register/'.$this->till->id.'/print-jobs/claim');
        $this->assertContains($claim->status(), [403, 404]);

        $result = $this->actingAs($stranger)
            ->postJson('/pos/register/'.$this->till->id.'/print-jobs/'.$job->id.'/result', ['status' => 'printed']);
        $this->assertContains($result->status(), [403, 404]);

        $this->assertSame(PosPrintJob::STATUS_QUEUED, $job->fresh()->status);
    }

    private function claim(PosRegister $till): TestResponse
    {
        return $this->actingAs($this->staff)->postJson('/pos/register/'.$till->id.'/print-jobs/claim');
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function answer(PosPrintJob $job, array $body): TestResponse
    {
        return $this->actingAs($this->staff)
            ->postJson('/pos/register/'.$this->till->id.'/print-jobs/'.$job->id.'/result', $body);
    }

    private function makePrinter(string $name, string $address, bool $default): PosPrinter
    {
        return PosPrinter::query()->create([
            'gym_id' => $this->gym->id,
            'name' => $name,
            'purpose' => PosPrinter::PURPOSE_RECEIPT,
            'connection_type' => 'network',
            'address' => $address,
            'paper_size' => '80mm',
            'is_default' => $default,
            'is_active' => true,
        ]);
    }

    private function makeTill(string $name, string $code, PosPrinter $printer): PosRegister
    {
        $till = PosRegister::query()->create([
            'gym_id' => $this->gym->id,
            'name' => $name,
            'code' => $code,
            'is_active' => true,
            'settings' => ['receipt_printer_id' => $printer->id],
        ]);

        PosRegisterSession::query()->create([
            'gym_id' => $this->gym->id,
            'pos_register_id' => $till->id,
            'opened_by_user_id' => $this->staff->id,
            'opened_at' => now(),
            'opening_float' => 0,
        ]);

        return $till;
    }

    /**
     * A receipt job in the shape PosOrdersController::queueReceipt stores.
     */
    private function queueReceipt(?PosPrinter $printer): PosPrintJob
    {
        return PosPrintJob::query()->create([
            'gym_id' => $this->gym->id,
            'transaction_id' => null,
            'pos_printer_id' => $printer?->id,
            'created_by_user_id' => $this->staff->id,
            'status' => PosPrintJob::STATUS_QUEUED,
            'attempts' => 0,
            'client_ref' => (string) Str::uuid(),
            'payload' => [
                'type' => 'receipt',
                'order_number' => 'R-1001',
                'register' => 'Front desk',
                'currency' => 'GBP',
                'totals' => [
                    'subtotal' => 2.08,
                    'discount_total' => 0.0,
                    'tax_total' => 0.42,
                    'tip_amount' => 0.0,
                    'total' => 2.50,
                    'change_given' => 0.0,
                ],
                'items' => [
                    ['name' => 'Protein bar', 'quantity' => 1, 'unit_price' => 2.50, 'discount_amount' => 0.0, 'line_total' => 2.50],
                ],
                'payments' => [['method' => 'cash', 'amount' => 2.50]],
            ],
        ]);
    }

    /** Queued the way a browser till asks for the drawer. */
    private function queueDrawerKick(): PosPrintJob
    {
        $id = $this->actingAs($this->staff)
            ->postJson('/pos/register/'.$this->till->id.'/devices/cash-drawer/open', ['reason' => 'cash_sale'])
            ->assertOk()
            ->json('print_job_id');

        return PosPrintJob::query()->findOrFail($id);
    }

    /** Queued the way a browser till asks for a test page. */
    private function queueTestPage(): PosPrintJob
    {
        $id = $this->actingAs($this->staff)
            ->postJson('/pos/register/'.$this->till->id.'/devices/printer/test', ['printer_id' => $this->printer->id])
            ->assertCreated()
            ->json('job.id');

        return PosPrintJob::query()->findOrFail($id);
    }

    private function age(PosPrintJob $job, int $minutes): void
    {
        DB::table('pos_print_jobs')->where('id', $job->id)->update(['updated_at' => now()->subMinutes($minutes)]);
    }
}
