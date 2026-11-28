<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Jobs\ProcessBilling;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\MemberCsvService;
use App\Services\StripeMemberBillingService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The new-member form: "Billing Start" sets the first automatic payment, and
 * the package's member cap counts the whole network when members are shared.
 */
class MemberFormBillingStartAndNetworkCapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);
        Mail::fake();
        Notification::fake();
        // The nightly billing run only charges gyms hosted on this node.
        config([
            'cluster.node_role' => 'admin',
            'app.url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
        ]);
        $this->travelTo(Carbon::parse('2026-09-27 10:00:00', 'UTC'));
        TenantContext::applyGymTimezone('UTC');
    }

    #[Test]
    public function billing_start_after_the_start_date_is_the_first_automatic_payment(): void
    {
        [$owner, $plan] = $this->gymWithAutomaticPlan();

        $membership = $this->createMember($owner, $plan, '2026-09-27', '2026-10-01');

        // Staff agreed to bill on the 1st: not 27 Oct and every 27th after.
        $this->assertTrue((bool) $membership->auto_renew);
        $this->assertSame('2026-10-01', $membership->next_billing_date->toDateString());
        $this->assertSame(1, (int) $membership->billing_day);
    }

    #[Test]
    public function free_months_before_billing_start_are_not_charged(): void
    {
        [$owner, $plan] = $this->gymWithAutomaticPlan();

        $membership = $this->createMember($owner, $plan, '2026-09-27', '2026-12-01');

        $this->assertSame('2026-12-01', $membership->next_billing_date->toDateString());
        $this->assertSame(Membership::STATUS_ACTIVE, (string) $membership->status);
    }

    #[Test]
    public function billing_start_on_the_start_date_keeps_the_first_period_as_before(): void
    {
        [$owner, $plan] = $this->gymWithAutomaticPlan();

        $membership = $this->createMember($owner, $plan, '2026-09-27', '2026-09-27');

        // Not charged the day they join: the first period is covered as it
        // always was, and the first automatic payment is a month later.
        $this->assertSame('2026-10-27', $membership->next_billing_date->toDateString());
    }

    #[Test]
    public function a_backdated_start_with_billing_start_left_on_today_is_not_charged_today(): void
    {
        [$owner, $plan] = $this->gymWithAutomaticPlan();

        // A member who joined last week and paid the desk for it. The form
        // left Billing Start on today.
        $membership = $this->createMember($owner, $plan, '2026-09-20', '2026-09-27');

        $this->assertSame('2026-10-20', $membership->next_billing_date->toDateString());
        $this->assertSame(20, (int) $membership->billing_day);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function backdatedDates(): array
    {
        return [
            'start last week, billing start today' => ['2026-09-20', '2026-09-27', '2026-10-20'],
            'both this month, both passed' => ['2026-09-01', '2026-09-15', '2026-10-01'],
            'both on the same day last week' => ['2026-09-20', '2026-09-20', '2026-10-20'],
            'start more than a period back' => ['2026-08-01', '2026-08-01', '2026-10-01'],
            'start on the 31st months back' => ['2026-01-31', '2026-02-10', '2026-09-30'],
            'backdated start, billing start still to come' => ['2026-09-20', '2026-10-01', '2026-10-01'],
        ];
    }

    #[Test]
    #[DataProvider('backdatedDates')]
    public function backdated_dates_never_make_the_first_payment_due_today_or_earlier(string $start, string $billingStart, string $expected): void
    {
        [$owner, $plan] = $this->gymWithAutomaticPlan();

        $membership = $this->createMember($owner, $plan, $start, $billingStart);

        $this->assertTrue($membership->next_billing_date->copy()->startOfDay()->gt(today()));
        $this->assertSame($expected, $membership->next_billing_date->toDateString());
    }

    #[Test]
    public function a_backdated_member_with_a_card_saved_at_the_desk_is_not_charged_tonight(): void
    {
        [$owner, $plan] = $this->gymWithAutomaticPlan();
        $membership = $this->createMember($owner, $plan, '2026-09-20', '2026-09-27');
        $this->saveCard($membership);
        $charged = [];
        $this->fakeCardCharges($charged);

        $this->travelTo(Carbon::parse('2026-09-27 23:30:00', 'UTC'));
        (new ProcessBilling())->handle();

        $this->assertSame([], $charged);
        $this->assertSame(0, Payment::query()->where('membership_id', $membership->id)->where('amount', '>', 0)->count());
        $this->assertFalse($membership->fresh()->isPastDue());
    }

    #[Test]
    public function the_first_automatic_payment_is_taken_on_billing_start_and_not_before(): void
    {
        [$owner, $plan] = $this->gymWithAutomaticPlan();
        $membership = $this->createMember($owner, $plan, '2026-09-27', '2026-10-01');
        $this->saveCard($membership);
        $charged = [];
        $this->fakeCardCharges($charged);

        foreach (['2026-09-27 23:30:00', '2026-09-28 03:00:00', '2026-09-29 03:00:00', '2026-09-30 03:00:00'] as $night) {
            $this->travelTo(Carbon::parse($night, 'UTC'));
            (new ProcessBilling())->handle();
        }
        $this->assertSame([], $charged);

        $this->travelTo(Carbon::parse('2026-10-01 03:00:00', 'UTC'));
        (new ProcessBilling())->handle();

        $this->assertSame(['2026-10-01'], $charged);
        $payment = Payment::query()->where('membership_id', $membership->id)->where('amount', '>', 0)->sole();
        $this->assertSame('2026-10-01', $payment->billing_period_start->toDateString());
        $this->assertSame('2026-10-31', $payment->billing_period_end->toDateString());
        $this->assertSame('2026-11-01', $membership->fresh()->next_billing_date->toDateString());
    }

    #[Test]
    public function front_desk_can_put_billing_start_up_to_three_months_after_the_start(): void
    {
        [$owner, $plan, $gym] = $this->gymWithAutomaticPlan();
        $desk = User::factory()->frontDesk()->create(['gym_id' => $gym->id, 'approved_at' => now(), 'is_active' => true]);

        $this->actingAs($desk)->postJson(route('members.store'), $this->memberForm($plan, 'too.late@example.test', '2026-09-27', '2026-12-28'))
            ->assertStatus(422)
            ->assertJsonPath('errors.billing_start_date.0', 'Billing Start can be up to 3 months after the start date, so 27 Dec 2026 at the latest. Ask the gym owner if it needs to be later.');
        $this->assertFalse(User::query()->where('email', 'too.late@example.test')->exists());

        $this->assertSame('2026-12-27', $this->createMember($desk, $plan, '2026-09-27', '2026-12-27')->next_billing_date->toDateString());

        // The owner can give longer.
        $this->assertSame('2027-03-01', $this->createMember($owner, $plan, '2026-09-27', '2027-03-01')->next_billing_date->toDateString());
    }

    #[Test]
    public function putting_off_the_first_payment_is_recorded_with_who_did_it(): void
    {
        [$owner, $plan] = $this->gymWithAutomaticPlan();

        $putOff = $this->createMember($owner, $plan, '2026-09-27', '2026-12-01');
        $asUsual = $this->createMember($owner, $plan, '2026-09-27', '2026-09-27');

        $entry = AuditLog::query()
            ->where('auditable_type', Membership::class)
            ->where('auditable_id', $putOff->id)
            ->where('event', AuditLog::EVENT_MEMBERSHIP_CHANGE)
            ->sole();
        $this->assertSame((int) $owner->id, (int) $entry->user_id);
        $this->assertSame('2026-12-01', $entry->new_values['next_billing_date']);
        $this->assertSame('First automatic payment set to 1 Dec 2026 with Billing Start when the member was added.', $entry->notes);

        $this->assertFalse(AuditLog::query()
            ->where('auditable_type', Membership::class)
            ->where('auditable_id', $asUsual->id)
            ->exists());
    }

    #[Test]
    public function a_plan_paid_at_the_gym_is_not_moved_by_billing_start(): void
    {
        [$owner, , $gym] = $this->gymWithAutomaticPlan();
        $atGym = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30,
            'billing_period' => 'monthly',
            'is_active' => true,
            'renewal_collection' => MembershipPlan::RENEWAL_COLLECTION_AT_GYM,
        ]);

        $membership = $this->createMember($owner, $atGym, '2026-09-27', '2026-10-01');

        $this->assertFalse((bool) $membership->auto_renew);
        $this->assertSame('2026-10-27', $membership->next_billing_date->toDateString());
    }

    #[Test]
    public function the_member_form_counts_every_gym_in_a_network_that_shares_members(): void
    {
        [$gym, $owner, $sister] = $this->networkAtItsCap();

        $this->assertSame(0, $gym->fresh()->memberSlotsLeft());

        $this->actingAs($owner)->postJson(route('members.store'), [
            'first_name' => 'One',
            'last_name' => 'Toomany',
            'email' => 'one.toomany@example.test',
            'date_of_birth' => '1990-01-01',
            'transactional_consent' => '1',
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.package.0', 'This gym has reached its package limit of 3 members. Please upgrade your plan.');

        $this->assertSame(3, $this->networkMemberCount($gym, $sister));
    }

    #[Test]
    public function the_csv_import_counts_every_gym_in_a_network_that_shares_members(): void
    {
        [$gym, $owner, $sister] = $this->networkAtItsCap();

        $csv = implode(',', MemberCsvService::CSV_HEADERS)."\n"
            .implode(',', array_map(
                fn (string $header): string => '"'.match ($header) {
                    'email' => 'import.toomany@example.test',
                    'first_name' => 'Import',
                    'surname' => 'Toomany',
                    default => '',
                }.'"',
                MemberCsvService::CSV_HEADERS,
            ))."\n";

        $response = $this->actingAs($owner)->postJson(route('members.import'), [
            'csv_file' => UploadedFile::fake()->createWithContent('members.csv', $csv),
        ])->assertOk();

        $this->assertSame(0, $response->json('results.created'));
        $this->assertSame(1, $response->json('results.failed'));
        $this->assertSame(3, $this->networkMemberCount($gym, $sister));
    }

    #[Test]
    public function the_billing_page_counts_members_the_way_the_cap_does(): void
    {
        [$gym, $owner] = $this->networkAtItsCap();

        // One member here and two at the sister gym: the package is full, and
        // the page has to say so rather than show one of three.
        $response = $this->actingAs($owner)->get(route('settings.billing'))->assertOk();

        $members = collect($response->viewData('usageMetrics'))->firstWhere('key', 'max_members');

        $this->assertSame(3, $members['used']);
        $this->assertSame(3, $members['limit']);
        $this->assertSame(100, $members['percentage']);
        $this->assertSame('red', $members['status']);
        $this->assertSame(3, $gym->fresh()->memberCountForLimit());
    }

    #[Test]
    public function the_settings_overview_counts_members_the_way_the_cap_does(): void
    {
        [, $owner] = $this->networkAtItsCap();

        $content = $this->actingAs($owner)->get(route('settings.index'))->assertOk()->getContent();

        preg_match('/id="settings-overview-props">\s*(.*?)\s*<\/script>/s', $content, $matches);
        $payload = json_decode(html_entity_decode($matches[1] ?? '', ENT_QUOTES), true);

        $this->assertSame('3 of 3', $payload['gym']['membersLabel']);
    }

    #[Test]
    public function a_gym_that_does_not_share_members_counts_only_its_own(): void
    {
        [$gym, , $sister] = $this->networkAtItsCap();
        DB::table('gym_networks')->where('id', $gym->gym_network_id)->update(['share_dataset' => false]);

        $this->assertSame(1, $gym->fresh()->memberCountForLimit());
        $this->assertSame(2, $sister->fresh()->memberCountForLimit());
        $this->assertSame(2, $gym->fresh()->memberSlotsLeft());
    }

    /**
     * @return array{0: User, 1: MembershipPlan, 2: Gym}
     */
    private function gymWithAutomaticPlan(): array
    {
        $gym = Gym::factory()->create(['timezone' => 'UTC', 'is_active' => true]);

        // A plan that renews by itself can only be sold by a gym that can
        // charge it.
        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'is_active' => true,
            'renewal_collection' => MembershipPlan::RENEWAL_COLLECTION_AUTOMATIC,
        ]);

        return [$owner, $plan, $gym];
    }

    private function createMember(User $staff, MembershipPlan $plan, string $start, string $billingStart): Membership
    {
        $email = Str::lower(Str::random(10)).'@example.test';

        $this->actingAs($staff)->postJson(route('members.store'), $this->memberForm($plan, $email, $start, $billingStart))
            ->assertOk()
            ->assertJsonMissingPath('warning');

        $member = User::query()->where('email', $email)->firstOrFail();

        return Membership::query()->where('user_id', $member->id)->latest('id')->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function memberForm(MembershipPlan $plan, string $email, string $start, string $billingStart): array
    {
        return [
            'first_name' => 'New',
            'last_name' => 'Member',
            'email' => $email,
            'date_of_birth' => '1990-01-01',
            'membership_plan_id' => $plan->id,
            'membership_start_date' => $start,
            'billing_start_date' => $billingStart,
            'transactional_consent' => '1',
        ];
    }

    /**
     * A card saved at the desk after the member was added.
     */
    private function saveCard(Membership $membership): void
    {
        MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_billing_start_'.$membership->id,
            'metadata' => ['payment_method_id' => 'pm_billing_start', 'card_brand' => 'visa', 'card_last4' => '4242'],
        ]);
    }

    /**
     * @param  array<int, string>  $charged  the day each charge was taken
     */
    private function fakeCardCharges(array &$charged): void
    {
        $stripe = Mockery::mock(StripeMemberBillingService::class)->makePartial();
        $stripe->shouldReceive('chargeSavedCard')
            ->andReturnUsing(function (Membership $membership, Payment $payment) use (&$charged): bool {
                $charged[] = today()->toDateString();
                $payment->forceFill([
                    'status' => 'succeeded',
                    'processed_at' => now(),
                    'provider_payment_id' => 'pi_billing_start_'.count($charged),
                ])->save();

                return true;
            });

        $this->app->instance(StripeMemberBillingService::class, $stripe);
    }

    /**
     * A package for three members, one member at this gym and two at a
     * sister gym that shares its members with it.
     *
     * @return array{0: Gym, 1: User, 2: Gym}
     */
    private function networkAtItsCap(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'CAP-'.Str::upper(Str::random(8)),
            'name' => 'Three members',
            'description' => 'Package for the member cap test',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 10.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => ['max_members' => 3],
        ]);

        $networkId = DB::table('gym_networks')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Linked gyms',
            'share_dataset' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'gym_network_id' => $networkId,
            'settings' => ['features' => ['member_import_enabled' => true]],
        ]);
        $sister = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'gym_network_id' => $networkId,
        ]);

        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id, 'approved_at' => now(), 'is_active' => true]);
        User::factory()->member()->create(['gym_id' => $gym->id]);
        User::factory()->member()->count(2)->create(['gym_id' => $sister->id]);

        return [$gym, $owner, $sister];
    }

    private function networkMemberCount(Gym $gym, Gym $sister): int
    {
        return User::query()
            ->withoutGlobalScope('gym')
            ->whereIn('gym_id', [$gym->id, $sister->id])
            ->where('role', User::ROLE_MEMBER)
            ->count();
    }
}
