<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\ClusterSyncJobService;
use App\Services\SupportTicketClusterSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class SupportTicketScopeMigrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        SupportTicket::flushColumnPresenceCache();
        \App\Models\SupportTicketMessage::flushColumnPresenceCache();
    }

    protected function tearDown(): void
    {
        // The legacy-schema tests drop real columns. MySQL DDL implicitly
        // commits, so RefreshDatabase's transaction rollback cannot undo the
        // drops, and the models' static column-presence caches would otherwise
        // leak "column missing" into every test class that runs afterwards
        // (e.g. public contact enquiries silently falling back to the
        // platform_support scope default). Restore the shared-case columns and
        // reset the caches before handing the process to the next test.
        $this->restoreSharedSupportCaseColumns();

        parent::tearDown();
    }

    private function restoreSharedSupportCaseColumns(): void
    {
        $migration = include database_path('migrations/2026_03_12_120000_add_scope_fields_to_support_cases.php');
        $migration->up();

        SupportTicket::flushColumnPresenceCache();
        \App\Models\SupportTicketMessage::flushColumnPresenceCache();
    }

    public function test_support_ticket_tables_have_shared_case_columns(): void
    {
        $this->assertTrue(Schema::hasColumn('support_tickets', 'scope'));
        $this->assertTrue(Schema::hasColumn('support_tickets', 'requester_user_id'));
        $this->assertTrue(Schema::hasColumn('support_tickets', 'assigned_user_id'));
        $this->assertTrue(Schema::hasColumn('support_ticket_messages', 'is_staff_reply'));
    }

    public function test_legacy_owner_replied_status_is_normalized_to_waiting_on_staff(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'subject' => 'Legacy status normalization',
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'status' => 'owner_replied',
            'last_reply_at' => now(),
        ]);

        $ticket = $ticket->fresh();

        $this->assertSame('platform_support', $ticket->scope);
        $this->assertSame($owner->id, $ticket->requester_user_id);
        $this->assertSame('waiting_on_staff', $ticket->status);
    }

    public function test_member_support_cases_do_not_sync_to_admin(): void
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
        ]);

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $member->id,
            'requester_user_id' => $member->id,
            'scope' => 'member_support',
            'subject' => 'Member support should stay local',
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'status' => 'open',
            'last_reply_at' => now(),
        ]);

        $message = $ticket->messages()->create([
            'user_id' => $member->id,
            'body' => 'Please keep this on the tenant host.',
            'is_admin_reply' => false,
            'is_staff_reply' => false,
        ]);

        $syncJobs = Mockery::mock(ClusterSyncJobService::class);
        $syncJobs->shouldNotReceive('dispatchToAdminOrQueue');

        $service = new SupportTicketClusterSyncService($syncJobs);
        $service->syncOwnerActivityToAdmin($ticket, $message);

        $this->addToAssertionCount(1);
    }

    public function test_member_support_inbox_gracefully_renders_empty_state_when_shared_case_columns_are_missing(): void
    {
        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'slug' => 'flex-fitness',
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $this->dropSharedSupportCaseColumns();

        $this->actingAs($owner)
            ->get('https://' . ($gym->subdomain ?: $gym->slug) . '.gyms.software/gym/support/members')
            ->assertOk()
            ->assertSee('id="member-support-root"', false)
            ->assertSee('Member Support');
    }

    public function test_legacy_platform_support_ticket_creation_still_works_without_shared_case_columns(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $this->dropSharedSupportCaseColumns();

        $ticket = SupportTicket::create([
            'gym_id' => $gym->id,
            'created_by' => $owner->id,
            'scope' => SupportTicket::SCOPE_PLATFORM_SUPPORT,
            'requester_user_id' => $owner->id,
            'subject' => 'Legacy support ticket',
            'priority' => SupportTicket::PRIORITY_NORMAL,
            'status' => SupportTicket::STATUS_OPEN,
            'last_reply_at' => now(),
        ]);

        $ticket->messages()->create([
            'user_id' => $owner->id,
            'body' => 'Legacy schema message',
            'is_staff_reply' => false,
        ]);

        $this->assertDatabaseHas('support_tickets', [
            'id' => $ticket->id,
            'created_by' => $owner->id,
            'subject' => 'Legacy support ticket',
        ]);

        $this->assertDatabaseHas('support_ticket_messages', [
            'support_ticket_id' => $ticket->id,
            'user_id' => $owner->id,
            'body' => 'Legacy schema message',
            'is_admin_reply' => 0,
        ]);
    }

    private function dropSharedSupportCaseColumns(): void
    {
        Schema::table('support_ticket_messages', function (Blueprint $table): void {
            if (Schema::hasColumn('support_ticket_messages', 'is_staff_reply')) {
                $table->dropIndex(['is_staff_reply', 'created_at']);
                $table->dropColumn('is_staff_reply');
            }
        });

        Schema::table('support_tickets', function (Blueprint $table): void {
            if (Schema::hasColumn('support_tickets', 'assigned_user_id')) {
                $table->dropConstrainedForeignId('assigned_user_id');
            }

            if (Schema::hasColumn('support_tickets', 'requester_user_id')) {
                $table->dropConstrainedForeignId('requester_user_id');
                $table->dropIndex(['requester_user_id', 'status']);
            }

            if (Schema::hasColumn('support_tickets', 'scope')) {
                $table->dropIndex(['scope', 'status']);
                $table->dropColumn('scope');
            }
        });

        SupportTicket::flushColumnPresenceCache();
        \App\Models\SupportTicketMessage::flushColumnPresenceCache();
    }
}
