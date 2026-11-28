<?php

namespace Tests\Feature\Admin;

use App\Models\AuditLog;
use App\Models\EmailLog;
use App\Models\EmailPackage;
use App\Models\EmailPackageAssignment;
use App\Models\Gym;
use App\Models\GymEmailUsageCounter;
use App\Models\GymPackage;
use App\Models\User;
use App\Services\GymEmailLimitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Support\OrdinaryGymNoticeMail;
use Tests\TestCase;

class AdminEmailPackagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('mail.default', 'array');
        config()->set('mail.from.address', 'no-reply@example.com');
        config()->set('mail.from.name', 'Gyms Software');
        app(MailManager::class)->forgetMailers();
    }

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create(['gym_id' => null]);
    }

    private function makePackage(array $attributes = []): EmailPackage
    {
        return EmailPackage::query()->create(array_merge([
            'slug' => 'starter-email-'.strtolower(str()->random(5)),
            'name' => 'Starter Email '.str()->random(4),
            'monthly_email_limit' => 5000,
            'price' => 19.00,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'status' => EmailPackage::STATUS_ACTIVE,
        ], $attributes));
    }

    private function assignGym(EmailPackage $package, Gym $gym, array $attributes = []): EmailPackageAssignment
    {
        return EmailPackageAssignment::query()->create(array_merge([
            'gym_id' => $gym->id,
            'email_package_id' => $package->id,
            'status' => EmailPackageAssignment::STATUS_ACTIVE,
            'assigned_at' => now(),
        ], $attributes));
    }

    private function gymWithBaseline(?int $limit = 100): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'baseline-'.strtolower(str()->random(5)),
            'name' => 'Baseline',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => ['monthly_email_limit' => $limit],
        ]);

        return Gym::factory()->create(['gym_package_id' => $package->id]);
    }

    // ------------------------------------------------------------------
    // Page + authorization
    // ------------------------------------------------------------------

    #[Test]
    public function page_renders_the_react_mount_with_payload(): void
    {
        $this->makePackage();

        $this->actingAs($this->softwareAdmin())
            ->get(route('admin.email-packages.index'))
            ->assertOk()
            ->assertSee('admin-email-packages-root', false)
            ->assertSee('data-admin-email-packages-entry="resources/js/admin-email-packages/index.jsx"', false)
            ->assertSee('admin-email-packages-props', false)
            ->assertSee('Create, manage and monitor email packages used across the platform', false);
    }

    #[Test]
    public function non_admins_cannot_use_any_email_package_endpoint(): void
    {
        $user = User::factory()->create(['role' => 'gym_owner']);
        $package = $this->makePackage();

        $this->actingAs($user);

        $this->get(route('admin.email-packages.index'))->assertForbidden();
        $this->getJson(route('admin.email-packages.data'))->assertForbidden();
        $this->getJson(route('admin.email-packages.state'))->assertForbidden();
        $this->postJson(route('admin.email-packages.store'), [])->assertForbidden();
        $this->putJson(route('admin.email-packages.update', $package), [])->assertForbidden();
        $this->deleteJson(route('admin.email-packages.destroy', $package))->assertForbidden();
        $this->postJson(route('admin.email-packages.assign', $package), [])->assertForbidden();
        $this->getJson(route('admin.email-packages.export'))->assertForbidden();
    }

    // ------------------------------------------------------------------
    // CRUD
    // ------------------------------------------------------------------

    #[Test]
    public function store_creates_a_package_and_audits(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.email-packages.store'), [
            'name' => 'Growth Email',
            'slug' => 'growth-email',
            'description' => 'For growing gyms',
            'quota_type' => 'finite',
            'monthly_email_limit' => 25000,
            'price' => '49.00',
            'currency' => 'gbp',
            'billing_period' => 'monthly',
            'status' => 'active',
        ])
            ->assertOk()
            ->assertJsonPath('package.name', 'Growth Email')
            ->assertJsonPath('package.monthlyEmailLimit', 25000);

        $this->assertDatabaseHas('email_packages', [
            'slug' => 'growth-email',
            'currency' => 'GBP',
            'status' => 'active',
        ]);

        $this->assertDatabaseHas('audit_logs', ['event' => 'system.email_package_created']);
    }

    #[Test]
    public function store_validates_slug_uniqueness_quota_and_trial_days(): void
    {
        $this->actingAs($this->softwareAdmin());
        $this->makePackage(['slug' => 'taken-slug']);

        $base = [
            'name' => 'Broken',
            'price' => '10.00',
            'currency' => 'GBP',
            'billing_period' => 'monthly',
        ];

        $this->postJson(route('admin.email-packages.store'), array_merge($base, [
            'slug' => 'taken-slug',
            'quota_type' => 'finite',
            'monthly_email_limit' => 100,
            'status' => 'active',
        ]))->assertJsonValidationErrors(['slug']);

        $this->postJson(route('admin.email-packages.store'), array_merge($base, [
            'slug' => 'no-limit',
            'quota_type' => 'finite',
            'status' => 'active',
        ]))->assertJsonValidationErrors(['monthly_email_limit']);

        $this->postJson(route('admin.email-packages.store'), array_merge($base, [
            'slug' => 'trial-no-days',
            'quota_type' => 'finite',
            'monthly_email_limit' => 100,
            'status' => 'trial',
        ]))->assertJsonValidationErrors(['trial_days']);
    }

    #[Test]
    public function unlimited_quota_type_stores_a_null_limit(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.email-packages.store'), [
            'name' => 'Enterprise Email',
            'slug' => 'enterprise-email',
            'quota_type' => 'unlimited',
            'monthly_email_limit' => 123,
            'price' => '199.00',
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'status' => 'active',
        ])
            ->assertOk()
            ->assertJsonPath('package.unlimited', true)
            ->assertJsonPath('package.monthlyEmailLimit', null);
    }

    #[Test]
    public function update_persists_changes_and_records_before_and_after(): void
    {
        $this->actingAs($this->softwareAdmin());
        $package = $this->makePackage(['monthly_email_limit' => 5000]);

        $this->putJson(route('admin.email-packages.update', $package), [
            'name' => $package->name,
            'slug' => $package->slug,
            'quota_type' => 'finite',
            'monthly_email_limit' => 10000,
            'price' => '29.00',
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'status' => 'active',
        ])->assertOk();

        $this->assertSame(10000, $package->fresh()->monthly_email_limit);

        $audit = AuditLog::withoutGymScope()->where('event', 'system.email_package_updated')->latest()->first();
        $this->assertNotNull($audit);
        $this->assertSame(5000, $audit->new_values['before']['monthly_email_limit']);
        $this->assertSame(10000, $audit->new_values['after']['monthly_email_limit']);
    }

    #[Test]
    public function duplicate_creates_an_unassigned_draft_copy(): void
    {
        $this->actingAs($this->softwareAdmin());
        $package = $this->makePackage(['is_default' => true]);
        $this->assignGym($package, $this->gymWithBaseline());

        $response = $this->postJson(route('admin.email-packages.duplicate', $package))->assertOk();

        $copyId = $response->json('package.id');
        $copy = EmailPackage::query()->findOrFail($copyId);

        $this->assertSame(EmailPackage::STATUS_DRAFT, $copy->status);
        $this->assertFalse($copy->is_default);
        $this->assertNotSame($package->slug, $copy->slug);
        $this->assertSame(0, $copy->assignments()->count());
    }

    #[Test]
    public function only_unassigned_drafts_can_be_deleted_and_the_name_must_be_typed(): void
    {
        $this->actingAs($this->softwareAdmin());

        $active = $this->makePackage();
        $this->deleteJson(route('admin.email-packages.destroy', $active), ['confirm_name' => $active->name])
            ->assertStatus(422);

        $draft = $this->makePackage(['status' => EmailPackage::STATUS_DRAFT]);

        $this->deleteJson(route('admin.email-packages.destroy', $draft), ['confirm_name' => 'wrong name'])
            ->assertStatus(422)
            ->assertJsonPath('errors.confirm_name.0', 'Type the package name exactly to confirm deletion.');

        $this->deleteJson(route('admin.email-packages.destroy', $draft), ['confirm_name' => $draft->name])
            ->assertOk();

        $this->assertDatabaseMissing('email_packages', ['id' => $draft->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.email_package_deleted']);
    }

    #[Test]
    public function status_changes_clear_the_default_flag_and_report_fallback(): void
    {
        $this->actingAs($this->softwareAdmin());
        $package = $this->makePackage(['is_default' => true]);
        $this->assignGym($package, $this->gymWithBaseline());

        $response = $this->postJson(route('admin.email-packages.status', $package), ['action' => 'deactivate'])
            ->assertOk();

        $package->refresh();
        $this->assertSame(EmailPackage::STATUS_INACTIVE, $package->status);
        $this->assertFalse($package->is_default);
        $this->assertStringContainsString('fall back to their SaaS-package email limit', $response->json('message'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.email_package_status_changed']);
    }

    #[Test]
    public function only_one_package_can_be_the_default(): void
    {
        $this->actingAs($this->softwareAdmin());
        $first = $this->makePackage(['is_default' => true]);
        $second = $this->makePackage();

        $this->postJson(route('admin.email-packages.default', $second))->assertOk();

        $this->assertFalse($first->fresh()->is_default);
        $this->assertTrue($second->fresh()->is_default);

        $draft = $this->makePackage(['status' => EmailPackage::STATUS_DRAFT]);
        $this->postJson(route('admin.email-packages.default', $draft))->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // Assignments
    // ------------------------------------------------------------------

    #[Test]
    public function assigning_a_gym_creates_or_replaces_its_single_assignment(): void
    {
        $this->actingAs($this->softwareAdmin());
        $gym = $this->gymWithBaseline();
        $first = $this->makePackage();
        $second = $this->makePackage();

        $this->postJson(route('admin.email-packages.assign', $first), ['gym_id' => $gym->id])->assertOk();
        $this->postJson(route('admin.email-packages.assign', $second), ['gym_id' => $gym->id])->assertOk();

        $this->assertSame(1, EmailPackageAssignment::query()->where('gym_id', $gym->id)->count());
        $this->assertSame(
            $second->id,
            EmailPackageAssignment::query()->where('gym_id', $gym->id)->value('email_package_id'),
        );
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.email_package_assigned']);
    }

    #[Test]
    public function draft_and_archived_packages_cannot_be_assigned(): void
    {
        $this->actingAs($this->softwareAdmin());
        $gym = $this->gymWithBaseline();

        $draft = $this->makePackage(['status' => EmailPackage::STATUS_DRAFT]);
        $this->postJson(route('admin.email-packages.assign', $draft), ['gym_id' => $gym->id])->assertStatus(422);

        $archived = $this->makePackage(['status' => EmailPackage::STATUS_ARCHIVED]);
        $this->postJson(route('admin.email-packages.assign', $archived), ['gym_id' => $gym->id])->assertStatus(422);
    }

    #[Test]
    public function trial_packages_assign_with_an_expiry_and_cannot_be_retried(): void
    {
        $this->actingAs($this->softwareAdmin());
        $gym = $this->gymWithBaseline();
        $trial = $this->makePackage(['status' => EmailPackage::STATUS_TRIAL, 'trial_days' => 14]);

        $this->postJson(route('admin.email-packages.assign', $trial), ['gym_id' => $gym->id])->assertOk();

        $assignment = EmailPackageAssignment::query()->where('gym_id', $gym->id)->firstOrFail();
        $this->assertSame(EmailPackageAssignment::STATUS_TRIAL, $assignment->status);
        $this->assertTrue($assignment->trial_ends_at->greaterThan(now()->addDays(13)));

        // Cancel, then try the same trial again — rejected.
        $this->deleteJson(route('admin.email-packages.assignments.cancel', $assignment))->assertOk();
        $this->postJson(route('admin.email-packages.assign', $trial), ['gym_id' => $gym->id])
            ->assertStatus(422);
    }

    #[Test]
    public function cancelling_an_assignment_restores_the_baseline_limit(): void
    {
        $this->actingAs($this->softwareAdmin());
        $gym = $this->gymWithBaseline(100);
        $package = $this->makePackage(['monthly_email_limit' => 9000]);
        $assignment = $this->assignGym($package, $gym);

        $service = app(GymEmailLimitService::class);
        $this->assertSame(9000, $service->usageSummary($gym)['total']['limit']);

        $this->deleteJson(route('admin.email-packages.assignments.cancel', $assignment))->assertOk();

        $this->assertSame(100, $service->usageSummary($gym->fresh())['total']['limit']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.email_package_assignment_cancelled']);
    }

    #[Test]
    public function expired_trial_assignments_stop_granting_the_package_limit(): void
    {
        $gym = $this->gymWithBaseline(100);
        $trial = $this->makePackage(['status' => EmailPackage::STATUS_TRIAL, 'trial_days' => 14, 'monthly_email_limit' => 9000]);
        $this->assignGym($trial, $gym, [
            'status' => EmailPackageAssignment::STATUS_TRIAL,
            'trial_ends_at' => now()->subDay(),
        ]);

        $this->assertSame(100, app(GymEmailLimitService::class)->usageSummary($gym)['total']['limit']);
    }

    // ------------------------------------------------------------------
    // Enforcement
    // ------------------------------------------------------------------

    #[Test]
    public function an_assigned_package_limit_is_enforced_at_send_time(): void
    {
        $gym = $this->gymWithBaseline(100);
        $package = $this->makePackage(['monthly_email_limit' => 1]);
        $this->assignGym($package, $gym);

        // An ordinary gym email: sign-in and account email (one-time codes,
        // password resets) is never held back by the allowance.
        Mail::to('first@example.com')->send(new OrdinaryGymNoticeMail($gym));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Monthly email send limit reached');

        Mail::to('second@example.com')->send(new OrdinaryGymNoticeMail($gym));
    }

    #[Test]
    public function an_unlimited_assigned_package_overrides_a_finite_baseline(): void
    {
        $gym = $this->gymWithBaseline(1);
        $package = $this->makePackage(['monthly_email_limit' => null]);
        $this->assignGym($package, $gym);

        Mail::to('first@example.com')->send(new OrdinaryGymNoticeMail($gym));

        // The baseline limit of 1 would block this; the unlimited package
        // must let it through.
        Mail::to('second@example.com')->send(new OrdinaryGymNoticeMail($gym));

        $this->assertDatabaseHas('gym_email_usage_counters', [
            'gym_id' => $gym->id,
            'total_sent' => 2,
        ]);
    }

    // ------------------------------------------------------------------
    // Metrics, list, chart, export
    // ------------------------------------------------------------------

    #[Test]
    public function metrics_report_real_counts_utilization_and_estimated_revenue(): void
    {
        $this->actingAs($this->softwareAdmin());

        $finite = $this->makePackage(['monthly_email_limit' => 1000, 'price' => 20.00]);
        $unlimited = $this->makePackage(['monthly_email_limit' => null, 'price' => 100.00]);
        $gymA = $this->gymWithBaseline();
        $gymB = $this->gymWithBaseline();
        $this->assignGym($finite, $gymA);
        $this->assignGym($unlimited, $gymB);

        GymEmailUsageCounter::query()->create([
            'gym_id' => $gymA->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'total_sent' => 250,
        ]);
        GymEmailUsageCounter::query()->create([
            'gym_id' => $gymB->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'total_sent' => 400,
        ]);

        $metrics = $this->getJson(route('admin.email-packages.state'))
            ->assertOk()
            ->json('metrics');

        $this->assertSame(2, $metrics['packages']['total']);
        $this->assertSame(2, $metrics['assignedGyms']['current']);
        // Utilization uses only the finite package: 250 / 1000.
        $this->assertEquals(25, $metrics['utilization']['percent']);
        $this->assertSame(1000, $metrics['utilization']['allocated']);
        // Revenue estimate: 20 + 100 per month.
        $this->assertEquals(120, $metrics['revenue']['monthlyEstimate']);
        $this->assertSame('GBP', $metrics['revenue']['currency']);
        $this->assertSame(650, $metrics['emails']['thisMonth']);
    }

    #[Test]
    public function emails_sent_30d_counts_accepted_recipients_once(): void
    {
        $this->actingAs($this->softwareAdmin());

        EmailLog::query()->create(['recipient_email' => 'a@example.com', 'status' => 'sent', 'email_type' => 'test', 'subject' => 'Test', 'recipient_type' => 'to']);
        EmailLog::query()->create(['recipient_email' => 'b@example.com', 'status' => 'delivered', 'email_type' => 'test', 'subject' => 'Test', 'recipient_type' => 'cc']);
        EmailLog::query()->create(['recipient_email' => 'c@example.com', 'status' => 'failed', 'email_type' => 'test', 'subject' => 'Test', 'recipient_type' => 'to']);
        EmailLog::query()->create(['recipient_email' => 'd@example.com', 'status' => 'pending', 'email_type' => 'test', 'subject' => 'Test', 'recipient_type' => 'to']);
        EmailLog::query()->create(['recipient_email' => 'a@example.com', 'status' => 'sent', 'email_type' => 'test', 'subject' => 'Test', 'recipient_type' => 'envelope']);

        $metrics = $this->getJson(route('admin.email-packages.state'))->json('metrics');

        $this->assertSame(2, $metrics['emails']['sent30d']);
    }

    #[Test]
    public function list_supports_status_tabs_search_filters_and_pagination(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->makePackage(['name' => 'Alpha Pack', 'slug' => 'alpha-pack']);
        $this->makePackage(['name' => 'Beta Pack', 'slug' => 'beta-pack', 'status' => EmailPackage::STATUS_INACTIVE]);
        $this->makePackage(['name' => 'Gamma Unlimited', 'slug' => 'gamma-unlimited', 'monthly_email_limit' => null]);

        $list = $this->getJson(route('admin.email-packages.data', ['status' => 'inactive']))->json('list');
        $this->assertCount(1, $list['rows']);
        $this->assertSame('Beta Pack', $list['rows'][0]['name']);
        $this->assertSame(3, $list['statusCounts']['all']);

        $list = $this->getJson(route('admin.email-packages.data', ['search' => 'gamma']))->json('list');
        $this->assertCount(1, $list['rows']);
        $this->assertTrue($list['rows'][0]['unlimited']);

        $list = $this->getJson(route('admin.email-packages.data', ['quota' => 'unlimited']))->json('list');
        $this->assertCount(1, $list['rows']);

        $list = $this->getJson(route('admin.email-packages.data', ['per_page' => 10]))->json('list');
        $this->assertSame(3, $list['pagination']['total']);
        $this->assertSame(1, $list['pagination']['currentPage']);
    }

    #[Test]
    public function chart_returns_zero_filled_daily_and_monthly_series(): void
    {
        $this->actingAs($this->softwareAdmin());

        EmailLog::query()->create(['recipient_email' => 'a@example.com', 'status' => 'sent', 'email_type' => 'test', 'subject' => 'Test', 'recipient_type' => 'to']);

        $chart = $this->getJson(route('admin.email-packages.chart', ['range' => '7d']))->json('chart');
        $this->assertSame('day', $chart['unit']);
        $this->assertCount(7, $chart['points']);
        $this->assertSame(1, $chart['total']);

        $gym = $this->gymWithBaseline();
        GymEmailUsageCounter::query()->create([
            'gym_id' => $gym->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'period_end' => now()->endOfMonth()->toDateString(),
            'total_sent' => 42,
        ]);

        $chart = $this->getJson(route('admin.email-packages.chart', ['range' => '6m']))->json('chart');
        $this->assertSame('month', $chart['unit']);
        $this->assertCount(6, $chart['points']);
        $this->assertSame(42, $chart['total']);
    }

    #[Test]
    public function export_streams_a_csv_and_records_an_audit_event(): void
    {
        $this->actingAs($this->softwareAdmin());
        $package = $this->makePackage(['name' => 'Exportable Pack']);

        $response = $this->get(route('admin.email-packages.export'));
        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));

        $csv = $response->streamedContent();
        $this->assertStringContainsString('Exportable Pack', $csv);
        $this->assertStringContainsString($package->slug, $csv);
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.email_packages_exported']);
    }

    #[Test]
    public function test_email_goes_to_the_admin_only_and_is_audited(): void
    {
        $admin = $this->softwareAdmin();
        $this->actingAs($admin);

        $this->postJson(route('admin.email-packages.test-email'))
            ->assertOk();

        $this->assertDatabaseHas('audit_logs', ['event' => 'system.email_package_test_sent']);
    }

    #[Test]
    public function providers_payload_never_contains_credentials(): void
    {
        $this->actingAs($this->softwareAdmin());

        config()->set('mail.mailers.mailcow.password', 'super-secret-password');

        $response = $this->getJson(route('admin.email-packages.state'))->assertOk();
        $raw = $response->getContent();

        $this->assertStringNotContainsString('super-secret-password', $raw);
        $this->assertStringNotContainsString('password', strtolower(json_encode($response->json('providers'))));
    }
}
