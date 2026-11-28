<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminGymsReactTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The 2026_09_16 reprice migration seeds the basic/scale/pro catalogue
        // rows at migrate time; these tests create their own package rows with
        // those codes.
        GymPackage::query()->whereIn('code', ['basic', 'scale', 'pro'])->delete();
    }

    public function test_all_gyms_page_bootstraps_react_payload(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        Gym::factory()->create([
            'name' => 'Premium Fitness',
            'email' => 'hello@premiumfitness.one',
            'subdomain' => 'premiumfitness',
            'city' => 'London',
            'country' => 'GB',
            'subscription_status' => 'active',
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.index'));

        $response->assertOk();
        $response->assertSee('id="admin-gyms-root"', false);
        $response->assertSee('id="admin-gyms-props"', false);
        $response->assertSee('data-admin-gyms-entry="resources/js/admin-gyms/index.jsx"', false);
        $response->assertSee('Premium Fitness');
        $response->assertSee('premiumfitness');
        $response->assertSee('"ssoLogin"', false);
        $response->assertSee('magic-login', false);
        $response->assertDontSee('app-filter-bar', false);
    }

    public function test_new_gyms_page_bootstraps_react_payload(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $newGym = Gym::factory()->create([
            'name' => 'Peak Performance Gym',
            'email' => 'hello@peakperformance.co.uk',
            'subdomain' => 'peak-performance',
            'city' => 'London',
            'postcode' => 'EC1A',
            'country' => 'GB',
            'subscription_status' => 'trial',
            'is_active' => false,
            'created_at' => now()->subHours(2),
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $newGym->id,
            'name' => 'James Walker',
            'first_name' => 'James',
            'last_name' => 'Walker',
            'email' => 'james@peakperformance.co.uk',
            'is_active' => true,
            'approved_at' => now(),
            'email_verified_at' => now(),
        ]);

        Gym::factory()->create([
            'name' => 'Old Archive Gym',
            'created_at' => now()->subDays(45),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.new'));

        $response->assertOk();
        $response->assertSee('id="admin-new-gyms-root"', false);
        $response->assertSee('id="admin-new-gyms-props"', false);
        $response->assertSee('data-admin-new-gyms-entry="resources/js/admin-new-gyms/index.jsx"', false);
        $response->assertSee('Peak Performance Gym');
        $response->assertSee('James Walker');
        $response->assertSee('"onboardingFunnel"', false);
        $response->assertSee('"recentActivity"', false);
        $response->assertDontSee('Old Archive Gym');
        $response->assertDontSee('<table class="table', false);
    }

    public function test_awaiting_onboarding_page_bootstraps_react_payload(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Premium Onboarding Gym',
            'email' => 'hello@premium-onboarding.test',
            'subdomain' => 'premium-onboarding',
            'custom_domain' => 'premium-onboarding.test',
            'city' => 'London',
            'postcode' => 'WC2B 6PQ',
            'country' => 'GB',
            'subscription_status' => 'trial',
            'is_active' => false,
            'created_at' => now()->subDays(2),
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'John Carter',
            'first_name' => 'John',
            'last_name' => 'Carter',
            'email' => 'john@premium-onboarding.test',
            'approved_at' => now()->subDay(),
            'approved_by' => $admin->id,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'onboarding_checkout_completed_at' => null,
            'onboarding_completed_at' => null,
            'is_active' => true,
            'created_at' => now()->subDays(3),
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => Gym::factory()->create(['name' => 'Already Active Gym'])->id,
            'email' => 'active-owner@example.test',
            'approved_at' => now(),
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'onboarding_completed_at' => null,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.awaiting-onboarding'));

        $response->assertOk();
        $response->assertSee('id="admin-awaiting-onboarding-root"', false);
        $response->assertSee('id="admin-awaiting-onboarding-props"', false);
        $response->assertSee('data-admin-awaiting-onboarding-entry="resources/js/admin-awaiting-onboarding/index.jsx"', false);
        $response->assertSee('Premium Onboarding Gym');
        $response->assertSee('John Carter');
        $response->assertSee('"metrics"', false);
        $response->assertSee('"checklistHealth"', false);
        $response->assertSee('"attentionItems"', false);
        $response->assertDontSee('Already Active Gym');
        $response->assertDontSee('<table class="table', false);

        $payload = $this->extractAdminAwaitingOnboardingPayload($response->getContent());

        $this->assertSame('Awaiting Onboarding', $payload['meta']['title']);
        $this->assertSame(1, $payload['table']['total']);

        $rows = collect($payload['table']['rows'])->keyBy('id');
        $this->assertArrayHasKey($gym->id, $rows);
        $this->assertSame($owner->email, $rows->get($gym->id)['owner']['email']);
        $this->assertSame('Incomplete', $rows->get($gym->id)['billingSetup']['label']);
    }

    public function test_awaiting_onboarding_empty_payload_uses_zero_state_consistently(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
        ]);

        Gym::factory()->create([
            'name' => 'Already Active Gym',
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.awaiting-onboarding'));

        $response->assertOk();

        $payload = $this->extractAdminAwaitingOnboardingPayload($response->getContent());

        $this->assertSame('All clear', $payload['meta']['badge']);
        $this->assertSame(
            'Track gyms that still need setup, billing, domain verification, staff invitations, or go-live approval.',
            $payload['meta']['subtitle']
        );

        $this->assertSame([
            'pendingCount' => 0,
            'notStartedCount' => 0,
            'inProgressCount' => 0,
            'billingMissingCount' => 0,
            'readyToFinishCount' => 0,
            'completedThisWeekCount' => 0,
            'avgCompletionRate' => 0,
        ], $payload['derivedStats']);

        $tabs = collect($payload['tabs'])->pluck('count', 'value');
        $this->assertSame(0, $tabs->get('all'));
        $this->assertSame(0, $tabs->get('not_started'));
        $this->assertSame(0, $tabs->get('in_progress'));
        $this->assertSame(0, $tabs->get('billing_missing'));
        $this->assertSame(0, $tabs->get('ready_to_finish'));

        $metrics = collect($payload['metrics'])->keyBy('id');
        $this->assertSame('0', $metrics->get('pending')['value']);
        $this->assertSame('No gyms waiting', $metrics->get('pending')['caption']);
        $this->assertNull($metrics->get('pending')['trend']);
        $this->assertSame('0', $metrics->get('completed')['value']);
        $this->assertSame('No completions this week', $metrics->get('completed')['caption']);
        $this->assertNull($metrics->get('completed')['trend']);
        $this->assertSame('0', $metrics->get('billing_missing')['value']);
        $this->assertSame('No billing blockers', $metrics->get('billing_missing')['caption']);
        $this->assertNull($metrics->get('billing_missing')['trend']);
        $this->assertSame('0%', $metrics->get('completion_rate')['value']);
        $this->assertSame('No active onboarding', $metrics->get('completion_rate')['caption']);
        $this->assertNull($metrics->get('completion_rate')['trend']);

        $this->assertSame(0, $payload['checklistHealth']['totalSteps']);
        $this->assertSame(0, $payload['checklistHealth']['completionPercent']);
        $this->assertSame('No onboarding steps are currently pending.', $payload['checklistHealth']['helperText']);
        $this->assertSame([0, 0, 0, 0], collect($payload['checklistHealth']['items'])->pluck('value')->all());
        $this->assertSame([0, 0, 0, 0], collect($payload['checklistHealth']['items'])->pluck('percent')->all());

        $this->assertSame([], $payload['nextUp']);
        $this->assertSame([0, 0, 0], collect($payload['attentionItems'])->pluck('value')->all());
        $this->assertSame([0, 0, 0], collect($payload['commonBlockers'])->pluck('value')->all());
        $this->assertSame([0, 0, 0, 0, 0], collect($payload['funnel'])->pluck('value')->all());
        $this->assertSame([0, 0, 0, 0, 0], collect($payload['funnel'])->pluck('percent')->all());

        $this->assertSame([], $payload['recentActivity']['items']);
        $this->assertSame('No recent onboarding activity.', $payload['recentActivity']['emptyMessage']);

        foreach ($payload['quickActions'] as $action) {
            $this->assertTrue($action['disabled']);
            // The reminder and domain emails do not exist yet, so those two
            // buttons say that whatever the queue holds.
            $this->assertSame(
                in_array($action['id'], ['send_reminder', 'domain_instructions'], true)
                    ? 'Not available yet. Contact the owner yourself.'
                    : 'No pending gyms available.',
                $action['disabledReason']
            );
        }

        $this->assertSame(0, $payload['table']['total']);
        $this->assertSame('All gyms are active', $payload['table']['emptyState']['title']);
        $this->assertSame(
            'There are no gyms waiting to complete onboarding right now.',
            $payload['table']['emptyState']['description']
        );
        $this->assertSame('Invite Gym', $payload['table']['emptyState']['primaryAction']['label']);
        $this->assertSame('View All Gyms', $payload['table']['emptyState']['secondaryAction']['label']);

        $this->assertFalse($payload['pagination']['shouldRender']);
        $this->assertSame([], $payload['pagination']['pages']);
    }

    public function test_all_gyms_action_required_counts_unapproved_gym_owners(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Pending Atlas Gym',
            'is_active' => true,
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'pending-owner@atlas-gym.test',
            'approved_at' => null,
            'approved_by' => null,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'onboarding_checkout_completed_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.index'));

        $response->assertOk();

        $payload = $this->extractAdminGymsPayload($response->getContent());
        $metrics = collect($payload['metrics'])->keyBy('id');

        $this->assertSame('1', $metrics->get('pendingApproval')['value']);
        $this->assertSame(1, $payload['sidebar']['actionRequired']['badge']);
        $this->assertSame('1 gyms awaiting approval', $payload['sidebar']['actionRequired']['items'][0]['label']);
    }

    public function test_edit_gym_page_bootstraps_react_payload(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $package = GymPackage::query()->create([
            'code' => 'pro',
            'name' => 'Pro',
            'description' => 'Complete gym management package.',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 149.00,
            'billing_period' => 'monthly',
            'features' => [
                'reach_enabled' => true,
                'fingerprint' => true,
            ],
            'limits' => [
                'max_gyms' => 5,
            ],
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Premium Fitness',
            'email' => 'hello@premiumfitness.one',
            'phone' => '+44 20 7946 0958',
            'website' => 'https://premiumfitness.one',
            'description' => 'Premium Fitness is a modern fitness center focused on results.',
            'subdomain' => 'premiumfitness',
            'custom_domain' => 'premiumfitness.one',
            'county' => 'Greater London',
            'city' => 'London',
            'country' => 'GB',
            'currency' => 'GBP',
            'timezone' => 'Europe/London',
            'subscription_status' => 'active',
            'is_active' => true,
            'gym_package_id' => $package->id,
            'settings' => [
                'support' => [
                    'email' => 'support@premiumfitness.one',
                ],
                'members' => [
                    'registration_enabled' => true,
                ],
                'payments' => [
                    'online_enabled' => true,
                ],
                'bookings' => [
                    'classes_enabled' => true,
                    'pt_enabled' => true,
                ],
                'directory' => [
                    'public_visible' => false,
                ],
                'security' => [
                    'enforce_staff_2fa' => true,
                ],
            ],
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.edit', $gym));

        $response->assertOk();
        $response->assertSee('id="admin-gym-edit-root"', false);
        $response->assertSee('id="admin-gym-edit-props"', false);
        $response->assertSee('data-admin-gym-edit-entry="resources/js/admin-gym-edit/index.jsx"', false);
        $response->assertSee('Premium Fitness');
        $response->assertSee('hello@premiumfitness.one');
        $response->assertSee('support@premiumfitness.one');
        $response->assertSee('premiumfitness');
        $response->assertSee('Greater London');
        // The "Member & Booking Rules" switches were saved but nothing obeyed
        // them (staff 2FA showed as on for every gym), so the page no longer
        // offers them.
        $response->assertDontSee('"memberRegistrationEnabled"', false);
        $response->assertDontSee('"onlinePaymentsEnabled"', false);
        $response->assertDontSee('"classBookingsEnabled"', false);
        $response->assertDontSee('"ptBookingsEnabled"', false);
        $response->assertDontSee('"publicDirectoryVisible"', false);
        $response->assertDontSee('"staff2faRequired"', false);
        $response->assertDontSee('"autoApproveMembers"', false);
        $response->assertSee(route('admin.gyms.update', $gym, false));
        $response->assertSee(route('admin.gyms.destroy', $gym, false));
        $response->assertDontSee('x-data="gymPublicLoginRoutingForm', false);
    }

    public function test_view_gym_page_bootstraps_react_payload(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $package = GymPackage::query()->create([
            'code' => 'pro',
            'name' => 'Pro Plan',
            'description' => 'Complete gym management package.',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 149.00,
            'billing_period' => 'monthly',
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Premium Fitness',
            'email' => 'hello@premiumfitness.one',
            'phone' => '+44 20 7946 0958',
            'subdomain' => 'premiumfitness',
            'custom_domain' => 'premiumfitness.one',
            'address_line_1' => '123 Kingsway',
            'city' => 'London',
            'postcode' => 'WC2B 6PQ',
            'country' => 'GB',
            'currency' => 'GBP',
            'timezone' => 'Europe/London',
            'subscription_status' => 'active',
            'is_active' => true,
            'gym_package_id' => $package->id,
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Paul Roberts',
            'email' => 'paul@premiumfitness.one',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.show', $gym));

        $response->assertOk();
        $response->assertSee('id="admin-gym-view-root"', false);
        $response->assertSee('id="admin-gym-view-props"', false);
        $response->assertSee('data-admin-gym-view-entry="resources/js/admin-gym-view/index.jsx"', false);
        $response->assertSee('Premium Fitness');
        $response->assertSee('hello@premiumfitness.one');
        $response->assertSee('premiumfitness.one');
        $response->assertSee('Paul Roberts');
        $response->assertSee('"magicLogin"', false);
        $response->assertSee('magic-login', false);
        $response->assertDontSee('John Smith');
        $response->assertDontSee('Sarah Lee');
        $response->assertSee(route('admin.gyms.edit', $gym, false));
        $response->assertSee(route('admin.gyms.index', absolute: false));
        $response->assertDontSee('tenant-migration-progress-modal', false);
    }

    public function test_view_gym_deactivate_and_activate_actions_change_the_gym(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Premium Fitness',
            'subdomain' => 'premiumfitness',
            'subscription_status' => 'active',
            'is_active' => true,
        ]);

        // Submit each action the way the page's form does: its own method,
        // address and hidden fields, nothing else.
        foreach (['Deactivate Gym' => false, 'Activate Gym' => true] as $label => $activeAfterwards) {
            $html = $this->actingAs($admin)->get(route('admin.gyms.show', $gym))->assertOk()->getContent();
            $action = collect($this->extractAdminGymViewPayload($html)['actions'] ?? [])->firstWhere('label', $label);
            $this->assertIsArray($action, "The gym page offers no \"{$label}\" action.");

            $this->actingAs($admin)
                ->from(route('admin.gyms.show', $gym))
                ->call($action['method'], $action['href'], $action['payload'] ?? [])
                ->assertRedirect(route('admin.gyms.show', $gym))
                ->assertSessionHasNoErrors()
                ->assertSessionHas('success');

            $gym->refresh();
            $this->assertSame($activeAfterwards, (bool) $gym->is_active);
            // Nothing else on the gym is touched.
            $this->assertSame('premiumfitness', $gym->subdomain);
            $this->assertSame('Premium Fitness', $gym->name);
        }
    }

    public function test_edit_gym_update_persists_canonical_settings(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Premium Fitness',
            'email' => 'hello@premiumfitness.one',
            'subdomain' => 'premiumfitness',
            'custom_domain' => 'premiumfitness.one',
            'city' => 'London',
            'county' => 'Greater London',
            'postcode' => 'SW18 1GH',
            'country' => 'GB',
            'currency' => 'GBP',
            'timezone' => 'Europe/London',
            'subscription_status' => 'active',
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->put(route('admin.gyms.update', $gym), [
            'subdomain' => 'premiumfitness',
            'custom_domain' => 'premiumfitness.one',
            'name' => 'Premium Fitness',
            'email' => 'hello@premiumfitness.one',
            'support_email' => 'support@premiumfitness.one',
            'phone' => '+44 20 7946 0958',
            'website' => 'https://premiumfitness.one',
            'description' => 'Premium Fitness is a modern fitness center focused on results.',
            'address_line_1' => 'Unit 7, Powerhouse Business Park',
            'address_line_2' => '',
            'city' => 'London',
            'county' => 'Greater London',
            'postcode' => 'SW18 1GH',
            'country' => 'GB',
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'is_active' => '1',
            'tenant_database' => $gym->tenant_database,
            'linked_gym_ids' => [$gym->id],
            'member_import_enabled' => '1',
            // Sent by a page loaded before the switches were removed.
            'allow_new_member_registration' => '0',
            'allow_online_payments' => '0',
            'enable_class_bookings' => '1',
            'enable_pt_bookings' => '1',
            'enforce_staff_2fa' => '1',
        ]);

        $response->assertRedirect(route('admin.gyms.show', $gym));

        $gym->refresh();

        $this->assertSame('support@premiumfitness.one', $gym->getSetting('support.email'));
        $this->assertTrue($gym->getSetting('features.member_import_enabled'));
        // Nothing obeyed these, so they are no longer stored as if they did.
        $this->assertNull($gym->getSetting('members.registration_enabled'));
        $this->assertNull($gym->getSetting('payments.online_enabled'));
        $this->assertNull($gym->getSetting('bookings.classes_enabled'));
        $this->assertNull($gym->getSetting('bookings.pt_enabled'));
        $this->assertNull($gym->getSetting('directory.public_visible'));
        $this->assertNull($gym->getSetting('security.enforce_staff_2fa'));
        $this->assertNull($gym->getSetting('members.auto_approve'));
        // Staff 2FA is the gym's own column, which this page never set.
        $this->assertFalse((bool) $gym->require_2fa_for_staff);
    }

    public function test_view_gym_payment_gateway_row_follows_the_real_connections(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create([
            // Left behind by the removed switch. It must not read as connected.
            'settings' => ['payments' => ['online_enabled' => true]],
        ]);

        $row = collect($this->actingAs($admin)->get(route('admin.gyms.show', $gym))
            ->assertOk()
            ->viewData('adminGymViewPayload')['integrations'] ?? [])
            ->firstWhere('label', 'Payment Gateway');

        $this->assertSame('Not configured', $row['provider']);
        $this->assertSame('No data available', $row['status']);

        \App\Models\GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'connected_at' => now(),
        ]);

        $row = collect($this->actingAs($admin)->get(route('admin.gyms.show', $gym))
            ->assertOk()
            ->viewData('adminGymViewPayload')['integrations'] ?? [])
            ->firstWhere('label', 'Payment Gateway');

        $this->assertSame('GoCardless', $row['provider']);
        $this->assertSame('Connected', $row['status']);
    }

    public function test_edit_gym_react_source_uses_one_canonical_theme_agnostic_layout(): void
    {
        $jsx = file_get_contents(resource_path('js/admin-gym-edit/index.jsx'));
        $css = file_get_contents(resource_path('css/admin-gym-edit.css'));

        $this->assertStringContainsString('function BasicInformationPanel', $jsx);
        $this->assertStringContainsString('function DomainPanel', $jsx);
        $this->assertStringContainsString('function AccessServicesPanel', $jsx);
        $this->assertStringContainsString('function AddressPanel', $jsx);
        $this->assertStringContainsString('function LinkedGymsPanel', $jsx);
        $this->assertStringContainsString('function SettingsPanel', $jsx);
        $this->assertStringContainsString('function BillingPanel', $jsx);
        $this->assertStringContainsString('function DangerZone', $jsx);

        $this->assertDoesNotMatchRegularExpression('/function\s+Dark[A-Z]/', $jsx);
        $this->assertStringNotContainsString('useDarkTheme', $jsx);
        $this->assertStringNotContainsString('isDark ?', $jsx);
        $this->assertStringNotContainsString('DarkPreservedInputs', $jsx);
        $this->assertStringNotContainsString('LightPreservedInputs', $jsx);
        $this->assertStringNotContainsString('age-dark-', $jsx);
        $this->assertStringNotContainsString('age-dark-', $css);
    }

    private function extractAdminGymsPayload(string $html): array
    {
        $this->assertMatchesRegularExpression(
            '/<script\b(?=[^>]*\bnonce="[^"]+")(?=[^>]*\btype="application\/json")(?=[^>]*\bid="admin-gyms-props")[^>]*>\s*(.*?)\s*<\/script>/s',
            $html
        );

        preg_match(
            '/<script\b(?=[^>]*\bnonce="[^"]+")(?=[^>]*\btype="application\/json")(?=[^>]*\bid="admin-gyms-props")[^>]*>\s*(.*?)\s*<\/script>/s',
            $html,
            $matches
        );

        $payload = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);

        $this->assertIsArray($payload);

        return $payload;
    }

    private function extractAdminGymViewPayload(string $html): array
    {
        $this->assertSame(1, preg_match(
            '/<script\b(?=[^>]*\btype="application\/json")(?=[^>]*\bid="admin-gym-view-props")[^>]*>\s*(.*?)\s*<\/script>/s',
            $html,
            $matches
        ));

        $payload = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);

        $this->assertIsArray($payload);

        return $payload;
    }

    private function extractAdminAwaitingOnboardingPayload(string $html): array
    {
        $this->assertMatchesRegularExpression(
            '/<script\b(?=[^>]*\bnonce="[^"]+")(?=[^>]*\btype="application\/json")(?=[^>]*\bid="admin-awaiting-onboarding-props")[^>]*>\s*(.*?)\s*<\/script>/s',
            $html
        );

        preg_match(
            '/<script\b(?=[^>]*\bnonce="[^"]+")(?=[^>]*\btype="application\/json")(?=[^>]*\bid="admin-awaiting-onboarding-props")[^>]*>\s*(.*?)\s*<\/script>/s',
            $html,
            $matches
        );

        $payload = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);

        $this->assertIsArray($payload);

        return $payload;
    }
}
