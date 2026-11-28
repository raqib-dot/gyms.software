<?php

namespace Tests\Feature;

use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Models\Gym;
use App\Models\GymNetwork;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\MembershipPlan;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\MemberSupportCaseCreatedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * On the admin node the session cookie is shared by every *.gyms.software
 * host, so someone signed in to gym A still carries that session when they
 * open gym B's public website. B's public pages must still show B's data.
 */
class TenantWebsiteOtherGymSessionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(TenantLocalePrefixRedirect::class);

        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
            'cluster.admin_hosts_tenants' => true,
        ]);
    }

    public function test_staff_of_another_gym_sees_this_gyms_plans_and_can_open_its_memberships_page(): void
    {
        $package = $this->createWebsitePackage();
        $gymA = $this->createPublishedWebsiteGym($package, 'othergyma');
        $gymB = $this->createPublishedWebsiteGym($package, 'othergymb');

        MembershipPlan::factory()->create([
            'gym_id' => $gymB->id,
            'name' => 'Gym B Unlimited',
            'price' => 55,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $staffOfA = User::factory()->gymOwner()->create([
            'gym_id' => $gymA->id,
            'approved_at' => now(),
        ]);

        $this->actingAs($staffOfA)
            ->get('http://othergymb.gyms.software/en/memberships')
            ->assertOk()
            ->assertSeeText('Gym B Unlimited');
    }

    public function test_enquiry_sent_while_signed_in_to_another_gym_still_alerts_this_gyms_team(): void
    {
        Notification::fake();

        $package = $this->createWebsitePackage();
        $gymA = $this->createPublishedWebsiteGym($package, 'enquirya');
        $gymB = $this->createPublishedWebsiteGym($package, 'enquiryb');

        $ownerOfB = User::factory()->gymOwner()->create([
            'gym_id' => $gymB->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
        $memberOfA = User::factory()->gymOwner()->create([
            'gym_id' => $gymA->id,
            'approved_at' => now(),
        ]);

        $this->actingAs($memberOfA)
            ->post('http://enquiryb.gyms.software/en/contact/enquiry', [
                'full_name' => 'Jordan Prospect',
                'email' => 'jordan.prospect@example.test',
                'subject' => 'Interested in joining',
                'message' => 'Can you tell me which plan is best for beginner strength training?',
                'transactional_consent' => true,
            ])
            ->assertRedirect();

        Notification::assertSentTo($ownerOfB, MemberSupportCaseCreatedNotification::class);
    }

    /**
     * In a network that shares its data, gym B is part of A's dataset, but
     * staff, payment connections and new rows still follow the current gym.
     * Someone signed in to A must not leave B's public site running as A.
     */
    public function test_enquiry_from_a_shared_network_sibling_alerts_this_gyms_team_not_the_senders(): void
    {
        Notification::fake();

        $package = $this->createWebsitePackage();
        [$gymA, $gymB] = $this->createSharedNetwork($package, 'sharedenqa', 'sharedenqb');

        $ownerOfA = User::factory()->gymOwner()->create(['gym_id' => $gymA->id, 'approved_at' => now(), 'is_active' => true]);
        $ownerOfB = User::factory()->gymOwner()->create(['gym_id' => $gymB->id, 'approved_at' => now(), 'is_active' => true]);

        $this->actingAs($ownerOfA)
            ->post('http://sharedenqb.gyms.software/en/contact/enquiry', [
                'full_name' => 'Jordan Prospect',
                'email' => 'jordan.shared@example.test',
                'subject' => 'Interested in joining',
                'message' => 'Can you tell me which plan is best for beginner strength training?',
                'transactional_consent' => true,
            ])
            ->assertRedirect();

        $this->assertSame([$gymB->id], SupportTicket::query()->withoutGlobalScopes()->pluck('gym_id')->all());
        Notification::assertSentTo($ownerOfB, MemberSupportCaseCreatedNotification::class);
        Notification::assertNotSentTo($ownerOfA, MemberSupportCaseCreatedNotification::class);
    }

    public function test_checkout_on_a_shared_network_sibling_uses_that_gyms_members_and_stripe_account(): void
    {
        $package = $this->createWebsitePackage();
        [$gymA, $gymB] = $this->createSharedNetwork($package, 'sharedcoa', 'sharedcob');
        $plan = $this->createPlan($gymB);

        User::factory()->member()->create(['gym_id' => $gymB->id, 'email' => 'existing.b@example.test']);
        GymPaymentConnection::query()->create([
            'gym_id' => $gymB->id,
            'provider' => 'stripe',
            'connection_type' => 'oauth',
            'environment' => 'test',
            'status' => 'connected',
            'provider_account_id' => 'acct_gym_b',
        ]);

        $ownerOfA = User::factory()->gymOwner()->create(['gym_id' => $gymA->id, 'approved_at' => now()]);

        $this->actingAs($ownerOfA)
            ->postJson('http://sharedcob.gyms.software/en/memberships/checkout/email-check', [
                'email' => 'Existing.B@example.test',
                'plan_id' => $plan->id,
            ])
            ->assertOk()
            ->assertJsonPath('exists', true);

        // The request ran as gym B, so B's Stripe account is the one checkout finds.
        $this->assertSame($gymB->id, (int) app('current_gym'));
        $this->assertSame('acct_gym_b', GymPaymentConnection::findForGym($gymB->id, 'stripe', 'connected', latest: true)?->provider_account_id);

        // Starting checkout with that email sends them to sign in, rather than
        // making a second member at B.
        $this->actingAs($ownerOfA)
            ->from('http://sharedcob.gyms.software/en/memberships/checkout')
            ->post('http://sharedcob.gyms.software/en/memberships/checkout', $this->checkoutPayload($plan, 'existing.b@example.test'))
            ->assertRedirect('http://sharedcob.gyms.software/en/memberships/checkout')
            ->assertSessionHas('existing_member_detected', true);

        $this->assertSame(1, User::query()->withoutGlobalScopes()->where('email', 'existing.b@example.test')->count());
    }

    public function test_member_signed_in_at_another_gym_is_checked_against_this_gyms_members(): void
    {
        Notification::fake();

        $package = $this->createWebsitePackage();
        $gymA = $this->createPublishedWebsiteGym($package, 'membera');
        $gymB = $this->createPublishedWebsiteGym($package, 'memberb');
        $plan = $this->createPlan($gymB);

        User::factory()->member()->create(['gym_id' => $gymB->id, 'email' => 'member.of.b@example.test']);
        $ownerOfB = User::factory()->gymOwner()->create(['gym_id' => $gymB->id, 'approved_at' => now(), 'is_active' => true]);
        $memberOfA = User::factory()->member()->create(['gym_id' => $gymA->id]);

        $this->actingAs($memberOfA, 'member')
            ->postJson('http://memberb.gyms.software/en/memberships/checkout/email-check', [
                'email' => 'member.of.b@example.test',
                'plan_id' => $plan->id,
            ])
            ->assertOk()
            ->assertJsonPath('exists', true);

        $this->actingAs($memberOfA, 'member')
            ->post('http://memberb.gyms.software/en/contact/enquiry', [
                'full_name' => 'Jordan Prospect',
                'email' => 'jordan.member@example.test',
                'subject' => 'Interested in joining',
                'message' => 'Can you tell me which plan is best for beginner strength training?',
                'transactional_consent' => true,
            ])
            ->assertRedirect();

        Notification::assertSentTo($ownerOfB, MemberSupportCaseCreatedNotification::class);
    }

    /**
     * @return array{0: Gym, 1: Gym}
     */
    private function createSharedNetwork(GymPackage $package, string $subdomainA, string $subdomainB): array
    {
        $network = GymNetwork::query()->create([
            'name' => 'Shared network',
            'share_dataset' => true,
            'gym_package_id' => $package->id,
        ]);

        $gymA = $this->createPublishedWebsiteGym($package, $subdomainA);
        $gymB = $this->createPublishedWebsiteGym($package, $subdomainB);
        $gymA->forceFill(['gym_network_id' => $network->id])->save();
        $gymB->forceFill(['gym_network_id' => $network->id])->save();

        return [$gymA->fresh(), $gymB->fresh()];
    }

    private function createPlan(Gym $gym): MembershipPlan
    {
        return MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Pay As You Go',
            'price' => 20,
            'billing_period' => 'per_session',
            'auto_renew' => false,
            'is_visible' => true,
            'is_active' => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function checkoutPayload(MembershipPlan $plan, string $email): array
    {
        return [
            'plan_id' => $plan->id,
            'payment_method' => 'cash',
            'first_name' => 'Casey',
            'last_name' => 'Existing',
            'email' => $email,
            'phone' => '07123456789',
            'date_of_birth' => '1990-01-01',
            'emergency_contact_name' => 'Sam Existing',
            'emergency_contact_phone' => '07123456780',
            'transactional_consent' => '1',
            'waiver_accepted' => '1',
        ];
    }

    private function createPublishedWebsiteGym(GymPackage $package, string $subdomain): Gym
    {
        return Gym::factory()->create([
            'subdomain' => $subdomain,
            'custom_domain' => null,
            'is_active' => true,
            'name' => ucfirst($subdomain).' Gym',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'website' => [
                    'status' => 'published',
                    'template_key' => 'strength',
                    'pages' => [
                        'home' => ['enabled' => true],
                        'memberships' => ['enabled' => true],
                        'contact' => ['enabled' => true],
                    ],
                ],
                // Pay at the counter is the simplest method to switch on, and
                // with no method at all online checkout is closed.
                'payments' => ['providers' => ['cash' => ['enabled' => true]]],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);
    }

    private function createWebsitePackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'website-other-gym-'.str()->lower((string) str()->uuid()),
            'name' => 'Website Other Gym',
            'description' => 'Website-enabled package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['website_enabled' => true],
            'limits' => [],
        ]);
    }
}
