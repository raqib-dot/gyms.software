<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\CheckIn;
use App\Models\Feedback;
use App\Models\Gym;
use App\Models\LoginAttempt;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\Reports\GymReportCsv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Names, emails, notes and addresses in these exports are typed by members,
 * visitors or anyone hitting a login form. A cell starting with = + - @ runs
 * as a formula when the file is opened in Excel or Sheets, so every export
 * must hand those cells over as text.
 */
class CsvExportFormulaInjectionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_member_export_neutralises_member_typed_values(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create(['settings' => ['features' => ['member_import_enabled' => true]]]);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'formula-member@example.test',
            'first_name' => '=1+1',
            'last_name' => '@SUM(A1)',
            'city' => '-2+3',
            'postcode' => 'SW1A 1AA',
            'biometric_template' => '+' . str_repeat('A', 120),
        ]);

        $csv = $this->actingAs($owner)->get(route('members.export'))->assertOk()->streamedContent();
        $row = $this->rowContaining($csv, 'formula-member@example.test');

        $this->assertSame("'=1+1", $row[2]);
        $this->assertSame("'@SUM(A1)", $row[3]);
        $this->assertSame("'-2+3", $row[15]);
        $this->assertSame('SW1A 1AA', $row[16]);
        // Machine data that imports back must not gain a prefix.
        $this->assertSame('+' . str_repeat('A', 120), $row[12]);
    }

    #[Test]
    public function the_admin_user_export_neutralises_names_and_keeps_the_id_numeric(): void
    {
        $admin = $this->softwareAdmin();
        $user = User::factory()->member()->create([
            'name' => '=HYPERLINK("http://evil.test","open")',
            'email' => 'formula-user@example.test',
        ]);

        $csv = $this->actingAs($admin)
            ->get('/api/super-admin/users/export')
            ->assertOk()
            ->streamedContent();
        $row = $this->rowContaining($csv, 'formula-user@example.test');

        $this->assertSame((string) $user->id, $row[0]);
        $this->assertSame("'=HYPERLINK(\"http://evil.test\",\"open\")", $row[1]);
    }

    #[Test]
    public function both_awaiting_approval_exports_neutralise_names(): void
    {
        $admin = $this->softwareAdmin();
        $gym = Gym::factory()->create(['name' => '+Formula Gym']);
        User::factory()->trainer()->create([
            'name' => '=1+1',
            'email' => 'formula-pending@example.test',
            'gym_id' => $gym->id,
            'approved_at' => null,
            'onboarding_checkout_completed_at' => now(),
        ]);

        $pageCsv = $this->actingAs($admin)
            ->get(route('admin.users.awaiting-approval', ['export' => 'csv']))
            ->assertOk()
            ->streamedContent();
        $pageRow = $this->rowContaining($pageCsv, 'formula-pending@example.test');

        $this->assertSame("'=1+1", $pageRow[0]);
        $this->assertSame("'+Formula Gym", $pageRow[3]);

        $apiCsv = $this->actingAs($admin)
            ->get('/api/super-admin/approvals/export')
            ->assertOk()
            ->streamedContent();
        $apiRow = $this->rowContaining($apiCsv, 'formula-pending@example.test');

        $this->assertSame("'=1+1", $apiRow[0]);
        $this->assertSame("'+Formula Gym", $apiRow[3]);
    }

    #[Test]
    public function the_check_in_history_export_neutralises_names_and_notes(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'first_name' => '=1+1',
            'last_name' => 'Member',
            'member_number' => 'MEMFORMULA1',
        ]);
        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'checked_in_at' => now()->subMinutes(10),
            'location' => '@SUM(A1)',
            'override_reason' => '-2+3',
        ]);

        $csv = $this->actingAs($owner)->get(route('dashboard.activity.export'))->assertOk()->streamedContent();
        $row = $this->rowContaining($csv, 'MEMFORMULA1');

        $this->assertSame("'=1+1 Member", $row[2]);
        $this->assertSame("'@SUM(A1)", $row[7]);
        $this->assertSame("'-2+3", $row[13]);
    }

    #[Test]
    public function the_login_attempt_export_neutralises_the_typed_email(): void
    {
        $admin = $this->softwareAdmin();
        LoginAttempt::query()->create([
            'type' => 'web',
            'method' => 'password',
            'status' => 'failed',
            'email' => '=HYPERLINK("http://evil.test")',
            'ip_address' => '203.0.113.9',
            'failure_reason' => 'invalid_credentials',
            'failed_attempts' => 3,
        ]);

        $csv = $this->actingAs($admin)->get(route('admin.login-attempts.export'))->assertOk()->streamedContent();
        $row = $this->rowContaining($csv, '203.0.113.9');

        $this->assertSame("'=HYPERLINK(\"http://evil.test\")", $row[4]);
        $this->assertSame('3', $row[14]);
    }

    #[Test]
    public function the_feedback_export_neutralises_the_member_comment(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        Feedback::factory()->create([
            'gym_id' => $gym->id,
            'category' => 'general',
            'message' => '=1+1 formula comment',
        ]);

        $csv = $this->actingAs($owner)->get(route('feedback.export'))->assertOk()->streamedContent();
        $row = $this->rowContaining($csv, 'formula comment');

        $this->assertSame("'=1+1 formula comment", $row[4]);
    }

    #[Test]
    public function the_membership_report_neutralises_names_and_keeps_the_price(): void
    {
        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => '@Plan', 'price' => 25]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'first_name' => '=1+1',
            'last_name' => 'Member',
            'email' => 'formula-report@example.test',
        ]);
        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
        ]);

        $csv = app(GymReportCsv::class)->memberships($gym->id, now()->subDay(), now()->addDay());
        $row = $this->rowContaining($csv, 'formula-report@example.test');

        $this->assertSame("'=1+1 Member", $row[0]);
        $this->assertSame("'@Plan", $row[2]);
        $this->assertSame('25.00', $row[6]);
    }

    private function softwareAdmin(): User
    {
        config()->set('cluster.node_role', 'admin');

        return User::factory()->softwareAdmin()->create(['approved_at' => now(), 'gym_id' => null]);
    }

    /**
     * @return array<int, string|null>
     */
    private function rowContaining(string $csv, string $needle): array
    {
        $rows = array_map('str_getcsv', preg_split('/\r\n|\r|\n/', trim($csv)));

        foreach ($rows as $row) {
            if (in_array($needle, $row, true)) {
                return $row;
            }
            foreach ($row as $cell) {
                if (is_string($cell) && str_contains($cell, $needle)) {
                    return $row;
                }
            }
        }

        $this->fail("No CSV row contains {$needle}:\n{$csv}");
    }
}
