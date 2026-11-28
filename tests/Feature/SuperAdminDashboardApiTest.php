<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\ServerNode;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SuperAdminDashboardApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        Carbon::setTestNow(Carbon::parse('2026-05-23 12:00:00', 'UTC'));

        // The 2026_09_16 reprice migration seeds the basic/scale/pro catalogue
        // rows at migrate time; these tests create their own package rows with
        // those codes.
        GymPackage::query()->whereIn('code', ['basic', 'scale', 'pro'])->delete();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_super_admin_dashboard_api_returns_real_platform_data(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $node = ServerNode::query()->create([
            'name' => 'Europe Node',
            'url' => 'https://eu.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $pro = GymPackage::query()->create([
            'code' => 'pro',
            'name' => 'Pro',
            'currency' => 'GBP',
            'price' => 149,
            'billing_period' => 'monthly',
            'is_active' => true,
            'is_public' => true,
        ]);

        $basic = GymPackage::query()->create([
            'code' => 'basic',
            'name' => 'Basic',
            'currency' => 'GBP',
            'price' => 79,
            'billing_period' => 'monthly',
            'is_active' => true,
            'is_public' => true,
        ]);

        $iron = Gym::factory()->create([
            'name' => 'Iron Paradise Gym',
            'city' => 'Birmingham',
            'country' => 'UK',
            'subscription_status' => 'active',
            'gym_package_id' => $pro->id,
            'server_node_id' => $node->id,
            'created_at' => Carbon::parse('2026-05-22 09:00:00'),
        ]);

        $fithub = Gym::factory()->create([
            'name' => 'FitHub Downtown',
            'city' => 'New York',
            'country' => 'US',
            'subscription_status' => 'trial',
            'gym_package_id' => $basic->id,
            'created_at' => Carbon::parse('2026-05-15 09:00:00'),
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $iron->id,
            'name' => 'Mr Iron',
            'email' => 'owner@iron.test',
        ]);

        $ironMembers = User::factory()->count(2)->member()->create(['gym_id' => $iron->id]);
        $fithubMember = User::factory()->member()->create(['gym_id' => $fithub->id]);

        Membership::factory()->create([
            'gym_id' => $iron->id,
            'user_id' => $ironMembers[0]->id,
            'status' => 'active',
            'activated_at' => Carbon::parse('2026-05-05 10:00:00'),
            'price_paid' => 49,
        ]);

        Membership::factory()->create([
            'gym_id' => $iron->id,
            'user_id' => $ironMembers[1]->id,
            'status' => 'active',
            'activated_at' => Carbon::parse('2026-05-10 10:00:00'),
            'price_paid' => 69,
        ]);

        Membership::factory()->create([
            'gym_id' => $fithub->id,
            'user_id' => $fithubMember->id,
            'status' => 'cancelled',
            'cancelled_at' => Carbon::parse('2026-05-20 10:00:00'),
            'price_paid' => 39,
        ]);

        Payment::factory()->succeeded()->create([
            'gym_id' => $iron->id,
            'user_id' => $ironMembers[0]->id,
            'amount' => 1000,
            'processed_at' => Carbon::parse('2026-05-21 13:00:00'),
            'created_at' => Carbon::parse('2026-05-21 13:00:00'),
        ]);

        Payment::factory()->pending()->create([
            'gym_id' => $iron->id,
            'user_id' => $ironMembers[1]->id,
            'amount' => 250,
            'created_at' => Carbon::parse('2026-05-18 13:00:00'),
        ]);

        Payment::factory()->create([
            'gym_id' => $fithub->id,
            'user_id' => $fithubMember->id,
            'amount' => 50,
            'status' => 'failed',
            'created_at' => Carbon::parse('2026-05-19 13:00:00'),
        ]);

        SupportTicket::query()->create([
            'gym_id' => $iron->id,
            'created_by' => $ironMembers[0]->id,
            'subject' => 'Door access issue',
            'status' => SupportTicket::STATUS_OPEN,
            'scope' => SupportTicket::SCOPE_PLATFORM_SUPPORT,
        ]);

        SupportTicket::query()->create([
            'gym_id' => $iron->id,
            'created_by' => $ironMembers[1]->id,
            'subject' => 'Billing question',
            'status' => SupportTicket::STATUS_WAITING_ON_STAFF,
            'scope' => SupportTicket::SCOPE_PLATFORM_SUPPORT,
        ]);

        SupportTicket::query()->create([
            'gym_id' => $fithub->id,
            'created_by' => $fithubMember->id,
            'subject' => 'Resolved setup question',
            'status' => SupportTicket::STATUS_CLOSED,
            'scope' => SupportTicket::SCOPE_PLATFORM_SUPPORT,
            'closed_at' => Carbon::parse('2026-05-23 09:00:00'),
        ]);

        $response = $this->actingAs($admin)->getJson('/api/super-admin/dashboard?from=2026-05-01&to=2026-05-31');

        $response->assertOk()
            ->assertJsonPath('filters.from', '2026-05-01')
            ->assertJsonPath('filters.to', '2026-05-31')
            ->assertJsonPath('kpis.totalGyms.value', 2)
            ->assertJsonPath('kpis.totalMembers.value', 3)
            ->assertJsonPath('kpis.activeMemberships.value', 2)
            ->assertJsonPath('kpis.monthlyRevenue.value', 1000)
            ->assertJsonPath('recentGyms.0.name', 'Iron Paradise Gym')
            ->assertJsonPath('recentGyms.0.ownerName', 'Mr Iron')
            ->assertJsonPath('billingSnapshot.outstandingInvoices.amount', 250)
            ->assertJsonPath('billingSnapshot.failedPayments.count', 1)
            ->assertJsonPath('supportTickets.open.count', 1)
            ->assertJsonPath('supportTickets.inProgress.count', 1)
            ->assertJsonPath('supportTickets.resolvedToday.count', 1)
            ->assertJsonPath('quickActions.0.route', '/super-admin/gyms/create')
            ->assertJsonMissing(['value' => 286540]);
    }

    public function test_dashboard_filters_scope_every_panel_to_matching_gyms(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $ukGym = Gym::factory()->create(['country' => 'UK', 'subscription_status' => 'active']);
        $usGym = Gym::factory()->create(['country' => 'US', 'subscription_status' => 'trial']);

        $ukMember = User::factory()->member()->create(['gym_id' => $ukGym->id]);
        $usMember = User::factory()->member()->create(['gym_id' => $usGym->id]);

        Membership::factory()->create(['gym_id' => $ukGym->id, 'user_id' => $ukMember->id, 'status' => 'active']);
        Membership::factory()->create(['gym_id' => $usGym->id, 'user_id' => $usMember->id, 'status' => 'active']);
        Payment::factory()->succeeded()->create(['gym_id' => $ukGym->id, 'user_id' => $ukMember->id, 'amount' => 300, 'processed_at' => now()]);
        Payment::factory()->succeeded()->create(['gym_id' => $usGym->id, 'user_id' => $usMember->id, 'amount' => 700, 'processed_at' => now()]);

        $response = $this->actingAs($admin)->getJson('/api/super-admin/dashboard?country=US');

        $response->assertOk()
            ->assertJsonPath('filters.country', 'US')
            ->assertJsonPath('kpis.totalGyms.value', 1)
            ->assertJsonPath('kpis.totalMembers.value', 1)
            ->assertJsonPath('kpis.monthlyRevenue.value', 700)
            ->assertJsonPath('recentGyms.0.id', $usGym->id);
    }

    public function test_dashboard_trends_compare_against_a_previous_period_of_the_same_length(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create([
            'subscription_status' => 'active',
            'created_at' => Carbon::parse('2026-01-05 09:00:00'),
        ]);

        // One member a day: flat signups, so no range should show a change.
        foreach (range(0, 15) as $daysAgo) {
            User::factory()->member()->create([
                'gym_id' => $gym->id,
                'created_at' => Carbon::parse('2026-05-23 10:00:00')->subDays($daysAgo),
            ]);
        }

        $singleDay = $this->actingAs($admin)->getJson('/api/super-admin/dashboard?from=2026-05-23&to=2026-05-23');

        $singleDay->assertOk()->assertJsonPath('kpis.totalMembers.trendDirection', 'up');
        $this->assertEquals(0.0, $singleDay->json('kpis.totalMembers.trend'));

        $week = $this->actingAs($admin)->getJson('/api/super-admin/dashboard?from=2026-05-17&to=2026-05-23');

        $week->assertOk()->assertJsonPath('kpis.totalMembers.trendDirection', 'up');
        $this->assertEquals(0.0, $week->json('kpis.totalMembers.trend'));
    }

    public function test_super_admin_dashboard_kpis_include_remote_node_stats_and_platform_package_mrr(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $pro = GymPackage::query()->create([
            'code' => 'pro',
            'name' => 'Pro',
            'currency' => 'GBP',
            'price' => 149,
            'billing_period' => 'monthly',
            'is_active' => true,
            'is_public' => true,
        ]);

        $basic = GymPackage::query()->create([
            'code' => 'basic',
            'name' => 'Basic',
            'currency' => 'GBP',
            'price' => 79,
            'billing_period' => 'monthly',
            'is_active' => true,
            'is_public' => true,
        ]);

        $activeGymUuid = (string) Str::uuid();
        $cancelledGymUuid = (string) Str::uuid();

        $node = ServerNode::query()->create([
            'name' => 'Europe Remote Node',
            'url' => 'https://eu-remote.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
            'last_heartbeat_at' => now(),
            'stats' => [
                'gym_stats' => [
                    $activeGymUuid => [
                        'uuid' => $activeGymUuid,
                        'name' => 'Remote Pro Gym',
                        'member_count' => 14,
                        'active_membership_count' => 6,
                    ],
                    $cancelledGymUuid => [
                        'uuid' => $cancelledGymUuid,
                        'name' => 'Remote Cancelled Gym',
                        'member_count' => 3,
                        'active_membership_count' => 0,
                    ],
                ],
            ],
        ]);

        Gym::factory()->create([
            'uuid' => $activeGymUuid,
            'name' => 'Remote Pro Gym',
            'country' => 'GB',
            'subscription_status' => 'active',
            'gym_package_id' => $pro->id,
            'server_node_id' => $node->id,
            'created_at' => Carbon::parse('2026-04-10 09:00:00'),
            'updated_at' => Carbon::parse('2026-05-10 09:00:00'),
        ]);

        Gym::factory()->create([
            'uuid' => $cancelledGymUuid,
            'name' => 'Remote Cancelled Gym',
            'country' => 'GB',
            'subscription_status' => 'cancelled',
            'gym_package_id' => $basic->id,
            'server_node_id' => $node->id,
            'created_at' => Carbon::parse('2026-03-10 09:00:00'),
            'subscription_ends_at' => Carbon::parse('2026-05-20 09:00:00'),
            'updated_at' => Carbon::parse('2026-05-20 09:00:00'),
        ]);

        $response = $this->actingAs($admin)->getJson('/api/super-admin/dashboard?from=2026-05-01&to=2026-05-31');

        $response->assertOk()
            ->assertJsonPath('kpis.totalGyms.value', 2)
            ->assertJsonPath('kpis.totalGyms.subtitle', 'Across 1 country')
            ->assertJsonPath('kpis.totalMembers.value', 17)
            ->assertJsonPath('kpis.activeMemberships.value', 6)
            ->assertJsonPath('kpis.monthlyRevenue.value', 149)
            ->assertJsonPath('kpis.monthlyRevenue.subtitle', 'From active package assignments')
            ->assertJsonPath('kpis.churnRate.value', 50);
    }

    public function test_platform_package_mrr_prices_each_gym_in_its_billing_currency(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $pro = GymPackage::query()->create([
            'code' => 'pro',
            'name' => 'Pro',
            'currency' => 'GBP',
            'price' => 120,
            'billing_period' => 'monthly',
            'is_active' => true,
            'is_public' => true,
            'prices' => ['USD' => ['price' => 149, 'stripe_price_id' => 'price_usd']],
        ]);

        Gym::factory()->create([
            'subscription_status' => 'active',
            'is_active' => true,
            'gym_package_id' => $pro->id,
            'billing_currency' => 'USD',
        ]);
        Gym::factory()->create([
            'subscription_status' => 'active',
            'is_active' => true,
            'gym_package_id' => $pro->id,
            'billing_currency' => 'USD',
        ]);
        Gym::factory()->create([
            'subscription_status' => 'active',
            'is_active' => true,
            'gym_package_id' => $pro->id,
            'billing_currency' => 'GBP',
        ]);

        $response = $this->actingAs($admin)->getJson('/api/super-admin/dashboard?from=2026-05-01&to=2026-05-31');

        // Two USD gyms at the USD price beat one GBP gym at the base price;
        // the GBP bucket is named, not added to the USD figure.
        $response->assertOk()
            ->assertJsonPath('kpis.monthlyRevenue.value', 298)
            ->assertJsonPath('kpis.monthlyRevenue.currency', 'USD')
            ->assertJsonPath('kpis.monthlyRevenue.subtitle', 'From active package assignments; more billed in GBP');
    }

    public function test_gym_tenant_admin_cannot_access_super_admin_dashboard(): void
    {
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => Gym::factory()->create()->id,
        ]);

        $this->actingAs($owner)
            ->getJson('/api/super-admin/dashboard')
            ->assertForbidden();

        $this->actingAs($owner)
            ->get('/super-admin/dashboard')
            ->assertForbidden();
    }

    public function test_super_admin_search_returns_groupable_routes(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create([
            'name' => 'Iron Paradise Gym',
            'city' => 'Birmingham',
            'country' => 'UK',
            'subscription_status' => 'active',
        ]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'name' => 'Alex Iron',
            'email' => 'alex@iron.test',
        ]);
        $payment = Payment::factory()->pending()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'payment_reference' => 'INV-IRON-1029',
            'amount' => 999,
        ]);
        SupportTicket::query()->create([
            'gym_id' => $gym->id,
            'created_by' => $member->id,
            'subject' => 'Iron gate support',
            'status' => SupportTicket::STATUS_OPEN,
            'scope' => SupportTicket::SCOPE_PLATFORM_SUPPORT,
        ]);

        $response = $this->actingAs($admin)->getJson('/api/super-admin/search?q=Iron');

        $response->assertOk()
            ->assertJsonFragment([
                'type' => 'gym',
                'title' => 'Iron Paradise Gym',
                'route' => "/super-admin/gyms/{$gym->id}",
            ])
            ->assertJsonFragment([
                'type' => 'payment',
                'title' => "Payment {$payment->payment_reference}",
            ])
            ->assertJsonFragment([
                'type' => 'support_ticket',
                'title' => 'Iron gate support',
            ]);
    }

    public function test_notifications_api_lists_and_marks_all_read(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\PaymentFailedNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => $admin->id,
            'data' => json_encode([
                'title' => 'Payment failed',
                'message' => 'Iron Paradise Gym has a failed subscription payment',
                'action_url' => '/super-admin/billing/payments?status=failed',
            ]),
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin)
            ->getJson('/api/super-admin/notifications')
            ->assertOk()
            ->assertJsonPath('unreadCount', 1)
            ->assertJsonPath('items.0.title', 'Payment failed')
            ->assertJsonPath('items.0.read', false);

        $this->actingAs($admin)
            ->postJson('/api/super-admin/notifications/mark-all-read')
            ->assertOk()
            ->assertJsonPath('unreadCount', 0);

        $this->assertDatabaseMissing('notifications', [
            'notifiable_id' => $admin->id,
            'read_at' => null,
        ]);
    }

    public function test_admin_nodes_and_export_are_available_to_super_admins(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $node = ServerNode::query()->create([
            'name' => 'US East',
            'url' => 'https://us.example.test',
            'region' => 'us-east',
            'api_token_hash' => bcrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $this->actingAs($admin)
            ->getJson('/api/super-admin/admin-nodes')
            ->assertOk()
            ->assertJsonFragment([
                'id' => null,
                'name' => 'Global (All Gyms)',
            ])
            ->assertJsonFragment([
                'id' => $node->id,
                'name' => 'US East',
            ]);

        $this->actingAs($admin)
            ->get('/api/super-admin/dashboard/export?from=2026-05-01&to=2026-05-31')
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8')
            ->assertHeader('content-disposition', 'attachment; filename=gym-software-super-admin-dashboard-2026-05-01-to-2026-05-31.csv');
    }
}
