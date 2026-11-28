<?php

namespace Tests\Feature;

use App\Models\Feedback;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ReadsMembersPayload;
use Tests\Concerns\ReadsPlansPayload;
use Tests\TestCase;

/**
 * Staff roles carry capabilities (App\Models\User::DASHBOARD_ROLE_CAPABILITIES).
 * These tests pin that a coach and a front desk are turned away from the
 * owner and manager pages, still reach the pages their own capabilities cover,
 * and that the owner still reaches all of it.
 */
class StaffRolePermissionsTest extends TestCase
{
    use ReadsMembersPayload;
    use ReadsPlansPayload;
    use RefreshDatabase;

    private Gym $gym;

    private User $owner;

    private User $manager;

    private User $frontDesk;

    private User $coach;

    private User $member;

    private MembershipPlan $plan;

    private MembershipPlan $otherPlan;

    private Membership $membership;

    private ?Payment $payment = null;

    protected function setUp(): void
    {
        parent::setUp();

        $package = GymPackage::query()->create([
            'code' => 'roles-'.Str::lower((string) Str::uuid()),
            'name' => 'Roles Package',
            'description' => 'Every feature on, so only the role decides.',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [
                'classes_enabled' => true,
                'kiosk_pos_enabled' => true,
                'reports_enabled' => true,
                'kiosk_signin_register_enabled' => true,
                'reach_enabled' => true,
                'website_enabled' => true,
                'epos_enabled' => true,
            ],
            'limits' => [],
        ]);

        $this->gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'settings' => ['features' => ['member_import_enabled' => true]],
        ]);

        $this->owner = $this->staff('gymOwner');
        $this->manager = $this->staff('gymManager');
        $this->frontDesk = $this->staff('frontDesk');
        $this->coach = $this->staff('trainer');

        $this->member = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'is_active' => true,
        ]);

        $this->plan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Monthly',
            'price' => 30,
        ]);
        $this->otherPlan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Annual',
            'price' => 300,
        ]);

        $this->membership = Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member->id,
            'membership_plan_id' => $this->plan->id,
            'status' => Membership::STATUS_ACTIVE,
        ]);
    }

    /**
     * A paid payment on the membership, made only by the tests that read it:
     * others check that no payment gets written.
     */
    private function paymentOnFile(): Payment
    {
        return $this->payment ??= Payment::factory()->forMembership($this->membership)->succeeded()->create([
            'amount' => 30,
            'payment_reference' => 'PAY-ROLES-0001',
        ]);
    }

    private function staff(string $state): User
    {
        return User::factory()->{$state}()->create([
            'gym_id' => $this->gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    /**
     * Pages and actions only the owner or a manager should reach.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private function ownerAndManagerOnly(): array
    {
        return [
            ['GET', route('reports.index')],
            ['GET', route('reports.data')],
            ['GET', route('reports.revenue')],
            ['GET', route('reports.memberships.data')],
            ['GET', route('reports.export', ['type' => 'revenue'])],
            ['POST', route('reports.schedules.store')],
            ['GET', route('settings.index')],
            ['GET', route('settings.activity')],
            ['GET', route('settings.gym')],
            ['GET', route('settings.billing')],
            ['GET', route('settings.integrations')],
            ['GET', route('settings.payments')],
            ['GET', route('settings.payments.summary')],
            ['GET', route('settings.notifications')],
            ['GET', route('settings.website')],
            ['GET', route('settings.website.classic')],
            ['POST', route('memberships.plans.store')],
            ['PUT', route('memberships.plans.update', $this->plan)],
            ['POST', route('memberships.plans.active', $this->plan)],
            ['POST', route('memberships.plans.reorder', $this->plan)],
            ['GET', route('members.export')],
        ];
    }

    /**
     * Member and membership work: front desk yes, coach no.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private function memberManagement(): array
    {
        return [
            ['POST', route('members.bulk')],
            ['GET', route('members.import.form')],
            ['POST', route('members.import')],
            ['GET', route('members.import.template')],
            ['POST', route('memberships.pause', $this->membership)],
            ['POST', route('memberships.cancel', $this->membership)],
            ['POST', route('memberships.change-plan', $this->membership)],
            ['POST', route('memberships.record-payment', $this->membership)],
            ['POST', route('memberships.auto-renew', $this->membership)],
            ['GET', route('memberships.create')],
            ['POST', route('memberships.store')],
            ['GET', route('members.create')],
            ['POST', route('members.store')],
        ];
    }

    /**
     * The payments ledger reads, one payment and its receipt, and the plans
     * page with its monthly income: anyone with finance.view.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private function financeReads(): array
    {
        return [
            ['GET', route('payments.index')],
            ['GET', route('payments.data')],
            ['GET', route('payments.insights')],
            ['GET', route('payments.show', $this->paymentOnFile())],
            ['GET', route('payments.receipt', $this->paymentOnFile())],
            ['GET', route('memberships.index')],
            ['GET', route('memberships.plans')],
            ['GET', route('memberships.plans.data')],
        ];
    }

    private function assertRefused(User $user, array $requests): void
    {
        $leaked = [];

        foreach ($requests as [$method, $url]) {
            $status = $this->actingAs($user)->json($method, $url)->getStatusCode();

            if ($status !== 403) {
                $leaked[] = "{$method} {$url} -> {$status}";
            }
        }

        $this->assertSame([], $leaked, "{$user->role} should have been refused these:\n".implode("\n", $leaked));
    }

    private function assertAllowed(User $user, array $requests): void
    {
        $refused = [];

        foreach ($requests as [$method, $url]) {
            $response = $this->actingAs($user)->json($method, $url);
            $status = $response->getStatusCode();

            // A validation error or a redirect is the page letting them in;
            // only a refusal or a crash counts against it.
            if ($status === 403 || $status >= 500) {
                $refused[] = "{$method} {$url} -> {$status}";
            }
        }

        $this->assertSame([], $refused, "{$user->role} should have been let into these:\n".implode("\n", $refused));
    }

    #[Test]
    public function a_coach_is_refused_owner_pages_member_management_and_the_ledger(): void
    {
        $this->assertRefused($this->coach, [
            ...$this->ownerAndManagerOnly(),
            ...$this->memberManagement(),
            ...$this->financeReads(),
            ['POST', route('memberships.plans.duplicate', $this->plan)],
            ['POST', route('memberships.resume', $this->membership)],
            ['POST', route('memberships.renew', $this->membership)],
            ['GET', route('settings.billing.portal')],
            ['DELETE', route('settings.website.media.stage.destroy', ['token' => 'staged-token'])],
        ]);

        $this->assertDatabaseCount('membership_plans', 2);
    }

    #[Test]
    public function a_coach_cannot_stop_a_members_auto_renew_or_sell_them_a_plan(): void
    {
        $this->membership->forceFill(['auto_renew' => true])->save();
        $members = User::query()->where('gym_id', $this->gym->id)->count();

        // Turning auto-renew off would cancel the member's Direct Debit.
        $this->actingAs($this->coach)
            ->postJson(route('memberships.auto-renew', $this->membership), ['auto_renew' => false])
            ->assertForbidden();
        $this->assertTrue((bool) $this->membership->fresh()->auto_renew);

        // A "cash" sale would record takings nobody collected and let the
        // member in straight away.
        $this->actingAs($this->coach)
            ->postJson(route('memberships.store'), [
                'user_id' => $this->member->id,
                'membership_plan_id' => $this->otherPlan->id,
                'payment_method' => 'cash',
            ])
            ->assertForbidden();

        $this->actingAs($this->coach)
            ->postJson(route('members.store'), [
                'first_name' => 'Coach',
                'last_name' => 'Added',
                'email' => 'coach-added@example.test',
                'date_of_birth' => '1990-01-01',
                'membership_plan_id' => $this->plan->id,
                'transactional_consent' => true,
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('memberships', 1);
        $this->assertDatabaseMissing('payments', ['user_id' => $this->member->id]);
        $this->assertSame($members, User::query()->where('gym_id', $this->gym->id)->count());
    }

    #[Test]
    public function a_coach_is_not_offered_add_member_or_add_membership_links(): void
    {
        $withoutPlan = User::factory()->member()->create(['gym_id' => $this->gym->id, 'is_active' => true]);

        // JSON props may or may not escape the slashes.
        $links = fn (string $html): string => str_replace('\/', '/', $html);

        $coachPage = $links((string) $this->actingAs($this->coach)->get(route('members.show', $withoutPlan))->assertOk()->getContent());
        $this->assertStringNotContainsString('/members/create', $coachPage);
        $this->assertStringNotContainsString('/memberships/create', $coachPage);
        $this->assertStringNotContainsString('add_membership', $coachPage);

        $deskPage = $links((string) $this->actingAs($this->frontDesk)->get(route('members.show', $withoutPlan))->assertOk()->getContent());
        $this->assertStringContainsString('/members/create', $deskPage);
        $this->assertStringContainsString('/memberships/create', $deskPage);
    }

    #[Test]
    public function a_front_desk_is_refused_reports_settings_plans_and_the_full_export(): void
    {
        $this->assertRefused($this->frontDesk, [
            ...$this->ownerAndManagerOnly(),
            ['POST', route('memberships.plans.duplicate', $this->plan)],
            ['GET', route('settings.billing.portal')],
            ['DELETE', route('settings.website.media.stage.destroy', ['token' => 'staged-token'])],
        ]);

        $this->assertDatabaseCount('membership_plans', 2);
    }

    #[Test]
    public function staff_who_cannot_open_billing_are_not_sent_there_when_the_gym_has_no_plan(): void
    {
        $this->gym->forceFill(['subscription_status' => 'expired'])->save();
        $this->assertTrue($this->gym->fresh()->isNoCurrentPlan());

        $this->actingAs($this->frontDesk)->get(route('members.index'))->assertRedirect(route('dashboard'));
        $this->actingAs($this->coach)->get(route('classes.index'))->assertRedirect(route('dashboard'));
        $this->actingAs($this->owner)->get(route('members.index'))->assertRedirect(route('settings.billing'));
    }

    #[Test]
    public function a_coach_still_reaches_the_dashboard_members_list_and_classes(): void
    {
        $this->actingAs($this->coach)->get(route('dashboard'))->assertOk();
        $this->actingAs($this->coach)->get(route('members.index'))->assertOk();
        $this->actingAs($this->coach)->get(route('classes.index'))->assertOk();
    }

    #[Test]
    public function a_front_desk_still_manages_members_reads_the_ledger_and_works_the_till(): void
    {
        $this->assertAllowed($this->frontDesk, [
            ...$this->memberManagement(),
            ...$this->financeReads(),
            ['GET', route('members.index')],
            ['GET', route('memberships.index')],
            ['POST', route('memberships.resume', $this->membership)],
        ]);

        $this->actingAs($this->frontDesk)->get(route('payments.index'))->assertOk();

        // The till is not in the menu; it opens from the POS terminal link.
        $posLink = \App\Models\KioskLink::factory()->create([
            'gym_id' => $this->gym->id,
            'type' => \App\Models\KioskLink::TYPE_POS,
            'short_code' => \App\Models\KioskLink::generateUniqueShortCode(),
            'settings' => ['enabled' => true],
        ]);
        $this->actingAs($this->frontDesk)->get(route('pos.index'))->assertForbidden();
        $this->actingAs($this->frontDesk)
            ->get(route('pos.index', ['secret' => $posLink->secret()]))
            ->assertRedirect(route('pos.index'));
        $this->get(route('pos.index'))->assertOk();
    }

    #[Test]
    public function the_owner_still_reaches_everything(): void
    {
        $this->assertAllowed($this->owner, [
            ...$this->ownerAndManagerOnly(),
            ...$this->memberManagement(),
            ...$this->financeReads(),
            ['GET', route('settings.billing.portal')],
        ]);

        $this->actingAs($this->owner)->get(route('reports.index'))->assertOk();
        $this->actingAs($this->owner)->get(route('settings.index'))->assertOk();
    }

    #[Test]
    public function a_manager_sets_plans_and_reads_reports(): void
    {
        $this->assertAllowed($this->manager, [
            ...$this->ownerAndManagerOnly(),
            ['POST', route('memberships.plans.duplicate', $this->plan)],
        ]);

        $this->assertDatabaseCount('membership_plans', 3);
    }

    #[Test]
    public function the_members_list_offers_import_to_the_desk_and_export_only_to_the_owner_and_a_manager(): void
    {
        $desk = $this->membersPayload($this->actingAs($this->frontDesk)->get(route('members.index'))->assertOk());
        $this->assertTrue($desk['permissions']['import']);
        $this->assertFalse($desk['permissions']['export']);
        $this->assertSame(route('members.import.form'), $desk['routes']['import']);
        $this->assertArrayNotHasKey('export', $desk['routes']);

        $coach = $this->membersPayload($this->actingAs($this->coach)->get(route('members.index'))->assertOk());
        $this->assertFalse($coach['permissions']['import']);
        $this->assertFalse($coach['permissions']['export']);

        $owner = $this->membersPayload($this->actingAs($this->owner)->get(route('members.index'))->assertOk());
        $this->assertTrue($owner['permissions']['import']);
        $this->assertTrue($owner['permissions']['export']);
        $this->assertSame(route('members.export'), $owner['routes']['export']);
    }

    #[Test]
    public function the_plans_page_only_offers_editing_to_the_owner_and_a_manager(): void
    {
        $this->assertFalse($this->plansPayload($this->actingAs($this->frontDesk)->get(route('memberships.index'))->assertOk())['permissions']['manage']);
        $this->assertTrue($this->plansPayload($this->actingAs($this->manager)->get(route('memberships.index'))->assertOk())['permissions']['manage']);
        $this->assertTrue($this->plansPayload($this->actingAs($this->owner)->get(route('memberships.index'))->assertOk())['permissions']['manage']);
    }

    #[Test]
    public function only_someone_who_manages_settings_can_waive_an_unpaid_period(): void
    {
        $this->membership->forceFill([
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => now()->subDays(3),
        ])->save();

        $this->actingAs($this->frontDesk)
            ->postJson(route('memberships.record-payment', $this->membership), ['method' => 'waived'])
            ->assertForbidden();

        $this->assertTrue($this->membership->fresh()->isPastDue());
        $this->assertDatabaseMissing('payments', ['membership_id' => $this->membership->id]);

        $this->actingAs($this->frontDesk)
            ->postJson(route('memberships.record-payment', $this->membership), ['method' => 'cash'])
            ->assertOk();

        $this->assertFalse($this->membership->fresh()->isPastDue());
    }

    #[Test]
    public function the_owner_can_waive_an_unpaid_period(): void
    {
        $this->membership->forceFill([
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => now()->subDays(3),
        ])->save();

        $this->actingAs($this->owner)
            ->postJson(route('memberships.record-payment', $this->membership), ['method' => 'waived'])
            ->assertOk();

        $this->assertFalse($this->membership->fresh()->isPastDue());
    }

    #[Test]
    public function the_membership_page_only_offers_waiving_to_someone_who_can(): void
    {
        $this->assertFalse($this->showPermissions($this->frontDesk)['canWaivePayment']);
        $this->assertTrue($this->showPermissions($this->owner)['canWaivePayment']);
    }

    #[Test]
    public function the_membership_page_shows_a_coach_no_payments_and_no_links_into_finance_pages(): void
    {
        $payment = $this->paymentOnFile();
        $coach = $this->showPayload($this->coach);

        $this->assertFalse($coach['permissions']['canViewPayments']);
        $this->assertSame([], $coach['payments']);
        $this->assertNull($coach['urls']['payments']);
        $this->assertSame(route('members.index'), $coach['urls']['back']);
        $this->assertSame([], array_values(array_filter(
            $coach['timeline'] ?? [],
            fn (array $event): bool => str_starts_with((string) ($event['title'] ?? ''), 'Payment'),
        )));

        $coachJson = str_replace('\/', '/', json_encode($coach));
        $this->assertStringNotContainsString('/payments/'.$payment->id, $coachJson);
        $this->assertStringNotContainsString('PAY-ROLES-0001', $coachJson);

        $desk = $this->showPayload($this->frontDesk);

        $this->assertTrue($desk['permissions']['canViewPayments']);
        $this->assertSame([route('payments.show', $payment)], array_column($desk['payments'], 'url'));
        $this->assertSame(route('payments.index'), $desk['urls']['payments']);
        $this->assertSame(route('memberships.index'), $desk['urls']['back']);
    }

    #[Test]
    public function the_header_search_only_sends_staff_who_see_the_money_to_the_plans_page(): void
    {
        $plansTarget = function (User $viewer): string {
            $html = (string) $this->actingAs($viewer)->get(route('members.index'))->assertOk()->getContent();

            $this->assertSame(
                1,
                preg_match('/<script[^>]*id="app-header-props"[^>]*>(.*?)<\/script>/s', $html, $matches),
                'Header payload not found.'
            );

            $header = json_decode($matches[1], true);
            $this->assertIsArray($header['search'] ?? null);

            return (string) $header['search']['plansUrl'];
        };

        $this->assertSame('', $plansTarget($this->coach));
        $this->assertSame(route('memberships.index'), $plansTarget($this->frontDesk));
    }

    /**
     * @return array<string, mixed>
     */
    private function showPermissions(User $viewer): array
    {
        $payload = $this->showPayload($viewer);
        $this->assertIsArray($payload['permissions'] ?? null);

        return $payload['permissions'];
    }

    /**
     * @return array<string, mixed>
     */
    private function showPayload(User $viewer): array
    {
        $html = (string) $this->actingAs($viewer)
            ->get(route('memberships.show', $this->membership))
            ->assertOk()
            ->getContent();

        $this->assertSame(
            1,
            preg_match('/<script[^>]*id="membership-show-props"[^>]*>(.*?)<\/script>/s', $html, $matches),
            'Membership page payload not found.'
        );

        $payload = json_decode(html_entity_decode($matches[1]), true);
        $this->assertIsArray($payload);

        return $payload;
    }

    #[Test]
    public function only_the_owner_can_delete_feedback(): void
    {
        $feedback = Feedback::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $this->member->id,
        ]);

        foreach ([$this->coach, $this->frontDesk] as $staff) {
            $this->actingAs($staff)->delete(route('feedback.destroy', $feedback))->assertForbidden();
        }

        $this->assertNotSoftDeleted($feedback);

        $this->actingAs($this->owner)
            ->delete(route('feedback.destroy', $feedback))
            ->assertRedirect(route('feedback.index'));
    }

    #[Test]
    public function deleting_a_member_only_returns_to_a_page_on_this_site(): void
    {
        $appUrl = rtrim(url('/'), '/');
        $appHost = (string) parse_url($appUrl, PHP_URL_HOST);

        $cases = [
            '/gym/memberships' => '/gym/memberships',
            $appUrl.'/gym/memberships' => $appUrl.'/gym/memberships',
            '//evil.example/phish' => null,
            '/\\evil.example/phish' => null,
            "/\t/evil.example/phish" => null,
            $appUrl.'.evil.example/phish' => null,
            'https://'.$appHost.'@evil.example/phish' => null,
            'https://evil.example/phish' => null,
            'javascript:alert(1)' => null,
        ];

        foreach ($cases as $redirectTo => $expected) {
            $member = User::factory()->member()->create(['gym_id' => $this->gym->id]);

            $response = $this->actingAs($this->owner)
                ->delete(route('members.destroy', $member), ['redirect_to' => $redirectTo]);

            $location = $response->headers->get('Location');

            if ($expected === null) {
                $this->assertSame(route('members.index'), $location, "redirect_to [{$redirectTo}] should have been ignored.");
            } else {
                $this->assertSame(url($expected), $location, "redirect_to [{$redirectTo}] should have been followed.");
            }
        }
    }
}
