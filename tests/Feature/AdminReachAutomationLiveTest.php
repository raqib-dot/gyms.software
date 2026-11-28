<?php

namespace Tests\Feature;

use App\Models\EmailLog;
use App\Models\Gym;
use App\Models\ReachAutomation;
use App\Models\ReachAutomationLog;
use App\Models\ReachEmailTemplate;
use App\Models\ReachSmsTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AdminReachAutomationLiveTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_reach_automation_routes_are_registered(): void
    {
        foreach ([
            'admin.reach.automations.index',
            'admin.reach.automations.data',
            'admin.reach.automations.store',
            'admin.reach.automations.create',
            'admin.reach.automations.edit',
            'admin.reach.automations.update',
            'admin.reach.automations.toggle',
            'admin.reach.automations.template',
            'admin.reach.automations.duplicate',
            'admin.reach.automations.analytics',
            'admin.reach.automations.activity',
            'admin.reach.automations.activity.data',
            'admin.reach.automations.destroy',
        ] as $routeName) {
            $this->assertTrue(Route::has($routeName), "Missing route [{$routeName}].");
        }
    }

    public function test_data_endpoint_returns_real_automation_metrics_templates_rows_and_activity(): void
    {
        $admin = $this->softwareAdmin();
        $emailTemplate = $this->emailTemplate('Lifecycle email');
        $smsTemplate = $this->smsTemplate('Lifecycle SMS');
        $gym = Gym::factory()->create(['name' => 'Atlas Gym']);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Avery Owner',
            'email' => 'avery@example.test',
            'phone' => '+447700900123',
        ]);

        $automation = ReachAutomation::query()->create([
            'name' => 'Lifecycle Nudge',
            'key' => 'lifecycle_nudge',
            'description' => 'A real custom automation row.',
            'channel' => 'both',
            'trigger_event' => 'owner_lifecycle_nudge',
            'email_template_id' => $emailTemplate->id,
            'sms_template_id' => $smsTemplate->id,
            'enabled' => true,
            'is_system' => false,
            'status' => 'active',
            'delay_amount' => 2,
            'delay_unit' => 'hours',
            'audience_rules' => ['roles' => ['gym_owner']],
            'created_by_user_id' => $admin->id,
        ]);

        EmailLog::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $owner->id,
            'recipient_email' => 'avery@example.test',
            'recipient_name' => 'Avery Owner',
            'email_type' => 'lifecycle_nudge',
            'subject' => 'Welcome back',
            'status' => EmailLog::STATUS_SENT,
            'message_id' => 'email-sent-1',
            'sent_at' => now()->subMinutes(20),
        ]);

        EmailLog::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $owner->id,
            'recipient_email' => 'avery@example.test',
            'recipient_name' => 'Avery Owner',
            'email_type' => 'lifecycle_nudge',
            'subject' => 'Opened email',
            'status' => EmailLog::STATUS_OPENED,
            'message_id' => 'email-opened-1',
            'sent_at' => now()->subMinutes(10),
        ]);

        ReachAutomationLog::query()->create([
            'reach_automation_id' => $automation->id,
            'automation_key' => 'lifecycle_nudge',
            'channel' => 'sms',
            'recipient_phone' => '+447700900123',
            'recipient_name' => 'Avery Owner',
            'gym_id' => $gym->id,
            'user_id' => $owner->id,
            'preview' => 'Finish setup',
            'provider' => 'twilio',
            'provider_message_id' => 'SM123',
            'status' => 'delivered',
            'sent_at' => now()->subMinutes(8),
            'delivered_at' => now()->subMinutes(7),
        ]);

        $response = $this->actingAs($admin)
            ->getJson(route('admin.reach.automations.data'));

        $response->assertOk()
            ->assertJsonStructure([
                'metrics' => [
                    'activeAutomations',
                    'activeAutomationsTrend',
                    'emailsSent',
                    'emailsSentTrend',
                    'smsSent',
                    'smsSentTrend',
                    'engagementRate',
                    'engagementRateTrend',
                ],
                'filters' => [
                    'availableChannels',
                    'availableStatuses',
                    'availableTriggers',
                ],
                'templates' => [
                    'email',
                    'sms',
                ],
                'automations',
                'recentActivity',
                'routes',
            ])
            ->assertJsonPath('metrics.emailsSent', 2)
            ->assertJsonPath('metrics.smsSent', 1);

        $payload = $response->json();
        $this->assertEquals(50.0, $payload['metrics']['engagementRate']);
        $automationRow = collect($payload['automations'])->firstWhere('key', 'lifecycle_nudge');

        $this->assertNotNull($automationRow);
        $this->assertSame('Lifecycle Nudge', $automationRow['name']);
        $this->assertSame('both', $automationRow['channel']);
        $this->assertTrue($automationRow['enabled']);
        $this->assertSame('active', $automationRow['status']);
        $this->assertSame('owner_lifecycle_nudge', $automationRow['trigger_event']);
        $this->assertSame($emailTemplate->id, $automationRow['email_template_id']);
        $this->assertSame($smsTemplate->id, $automationRow['sms_template_id']);
        $this->assertSame('Open Rate', $automationRow['performance']['label']);
        $this->assertContains('gym_welcome', collect($payload['automations'])->pluck('key')->all());
        $this->assertSame('Lifecycle email', $payload['templates']['email'][0]['name']);
        $this->assertSame('Lifecycle SMS', $payload['templates']['sms'][0]['name']);
        $this->assertSame('lifecycle_nudge', $payload['recentActivity'][0]['automation_key']);
    }

    public function test_admin_can_create_edit_toggle_update_templates_duplicate_and_delete_custom_automation(): void
    {
        $admin = $this->softwareAdmin();
        $emailTemplate = $this->emailTemplate('Original email');
        $newEmailTemplate = $this->emailTemplate('New email');
        $smsTemplate = $this->smsTemplate('Original SMS');
        $newSmsTemplate = $this->smsTemplate('New SMS');

        $createResponse = $this->actingAs($admin)->postJson(route('admin.reach.automations.store'), [
            'name' => 'Owner Welcome Steps',
            'key' => 'owner_welcome_steps',
            'description' => 'Created from the React form.',
            'channel' => 'both',
            'trigger_event' => 'owner_created',
            'email_template_id' => $emailTemplate->id,
            'sms_template_id' => $smsTemplate->id,
            'enabled' => true,
            'status' => 'active',
            'delay_amount' => 15,
            'delay_unit' => 'minutes',
            'audience_rules' => ['roles' => ['gym_owner']],
        ]);

        $createResponse->assertCreated()
            ->assertJsonPath('automation.key', 'owner_welcome_steps')
            ->assertJsonPath('automation.enabled', true);

        $automation = ReachAutomation::query()->where('key', 'owner_welcome_steps')->firstOrFail();

        $this->actingAs($admin)
            ->patchJson(route('admin.reach.automations.toggle', $automation), ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('automation.enabled', false)
            ->assertJsonPath('automation.status', 'paused');

        $this->assertDatabaseHas('reach_automations', [
            'id' => $automation->id,
            'enabled' => false,
            'status' => 'paused',
        ]);

        $this->actingAs($admin)
            ->patchJson(route('admin.reach.automations.template', $automation), [
                'email_template_id' => $newEmailTemplate->id,
                'sms_template_id' => $newSmsTemplate->id,
            ])
            ->assertOk()
            ->assertJsonPath('automation.email_template_id', $newEmailTemplate->id)
            ->assertJsonPath('automation.sms_template_id', $newSmsTemplate->id);

        $this->actingAs($admin)
            ->putJson(route('admin.reach.automations.update', $automation), [
                'name' => 'Owner Welcome Steps Updated',
                'key' => 'owner_welcome_steps',
                'description' => 'Updated from edit page.',
                'channel' => 'email',
                'trigger_event' => 'owner_updated',
                'email_template_id' => $newEmailTemplate->id,
                'enabled' => true,
                'status' => 'active',
                'delay_amount' => 1,
                'delay_unit' => 'days',
                'audience_rules' => ['roles' => ['gym_owner'], 'plans' => ['trial']],
            ])
            ->assertOk()
            ->assertJsonPath('automation.name', 'Owner Welcome Steps Updated')
            ->assertJsonPath('automation.channel', 'email')
            ->assertJsonPath('automation.trigger_event', 'owner_updated');

        $duplicateResponse = $this->actingAs($admin)
            ->postJson(route('admin.reach.automations.duplicate', $automation));

        $duplicateResponse->assertCreated()
            ->assertJsonPath('automation.is_system', false)
            ->assertJsonPath('automation.enabled', false);

        $copyKey = $duplicateResponse->json('automation.key');
        $this->assertStringContainsString('owner_welcome_steps_copy', $copyKey);

        $systemAutomation = ReachAutomation::query()->create([
            'name' => 'Protected System Automation',
            'key' => 'protected_system_automation',
            'description' => 'Cannot be deleted.',
            'channel' => 'email',
            'trigger_event' => 'system_event',
            'email_template_id' => $newEmailTemplate->id,
            'enabled' => true,
            'is_system' => true,
            'status' => 'active',
        ]);

        $this->actingAs($admin)
            ->deleteJson(route('admin.reach.automations.destroy', $systemAutomation))
            ->assertForbidden();

        $this->actingAs($admin)
            ->deleteJson(route('admin.reach.automations.destroy', $automation))
            ->assertOk();

        $this->assertSoftDeleted('reach_automations', ['id' => $automation->id]);
    }

    public function test_create_and_edit_pages_render_react_form_payloads(): void
    {
        $admin = $this->softwareAdmin();
        $emailTemplate = $this->emailTemplate('Editable email');

        $automation = ReachAutomation::query()->create([
            'name' => 'Editable Automation',
            'key' => 'editable_automation',
            'description' => 'For edit page.',
            'channel' => 'email',
            'trigger_event' => 'editable_event',
            'email_template_id' => $emailTemplate->id,
            'enabled' => false,
            'is_system' => false,
            'status' => 'draft',
        ]);

        $this->withoutVite();

        $this->actingAs($admin)
            ->get(route('admin.reach.automations.create'))
            ->assertOk()
            ->assertSee('"mode":"create"', false)
            ->assertSee('id="reach-automations-root"', false);

        $this->actingAs($admin)
            ->get(route('admin.reach.automations.edit', $automation))
            ->assertOk()
            ->assertSee('"mode":"edit"', false)
            ->assertSee('editable_automation');
    }

    public function test_activity_data_and_analytics_use_real_logs_with_filters_and_empty_states(): void
    {
        $admin = $this->softwareAdmin();
        $emailTemplate = $this->emailTemplate('Analytics email');
        $gym = Gym::factory()->create(['name' => 'Beacon Gym']);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Blair Owner',
            'email' => 'blair@example.test',
        ]);

        $automation = ReachAutomation::query()->create([
            'name' => 'Analytics Automation',
            'key' => 'analytics_automation',
            'description' => 'Has real logs.',
            'channel' => 'email',
            'trigger_event' => 'analytics_event',
            'email_template_id' => $emailTemplate->id,
            'enabled' => true,
            'is_system' => false,
            'status' => 'active',
        ]);

        foreach ([
            ['status' => 'delivered', 'provider_message_id' => 'pm-delivered', 'subject' => 'Delivered'],
            ['status' => 'opened', 'provider_message_id' => 'pm-opened', 'subject' => 'Opened'],
            ['status' => 'failed', 'provider_message_id' => 'pm-failed', 'subject' => 'Failed', 'failure_reason' => 'Mailbox rejected'],
        ] as $index => $row) {
            ReachAutomationLog::query()->create([
                'reach_automation_id' => $automation->id,
                'automation_key' => 'analytics_automation',
                'channel' => 'email',
                'recipient_email' => "blair{$index}@example.test",
                'recipient_name' => 'Blair Owner',
                'gym_id' => $gym->id,
                'user_id' => $owner->id,
                'subject' => $row['subject'],
                'preview' => $row['subject'] . ' preview',
                'provider' => 'mailcow',
                'provider_message_id' => $row['provider_message_id'],
                'status' => $row['status'],
                'failure_reason' => $row['failure_reason'] ?? null,
                'sent_at' => now()->subMinutes(30 - $index),
                'delivered_at' => in_array($row['status'], ['delivered', 'opened'], true) ? now()->subMinutes(20 - $index) : null,
                'opened_at' => $row['status'] === 'opened' ? now()->subMinutes(10) : null,
                'failed_at' => $row['status'] === 'failed' ? now()->subMinutes(5) : null,
            ]);
        }

        $this->actingAs($admin)
            ->getJson(route('admin.reach.automations.analytics', $automation))
            ->assertOk()
            ->assertJsonPath('summary.sends', 3)
            ->assertJsonPath('summary.delivered', 2)
            ->assertJsonPath('summary.opened', 1)
            ->assertJsonPath('summary.failed', 1)
            ->assertJsonPath('latestErrors.0.failure_reason', 'Mailbox rejected')
            ->assertJsonPath('recentRecipients.0.gym', 'Beacon Gym');

        $activityResponse = $this->actingAs($admin)
            ->getJson(route('admin.reach.automations.activity.data', [
                'status' => 'failed',
                'search' => 'Mailbox',
                'automation' => 'analytics_automation',
            ]));

        $activityResponse->assertOk()
            ->assertJsonPath('data.0.status', 'failed')
            ->assertJsonPath('data.0.failure_reason', 'Mailbox rejected')
            ->assertJsonPath('meta.total', 1);

        $emptyAutomation = ReachAutomation::query()->create([
            'name' => 'Empty Analytics',
            'key' => 'empty_analytics',
            'channel' => 'email',
            'trigger_event' => 'empty_event',
            'email_template_id' => $emailTemplate->id,
            'enabled' => false,
            'is_system' => false,
            'status' => 'draft',
        ]);

        $this->actingAs($admin)
            ->getJson(route('admin.reach.automations.analytics', $emptyAutomation))
            ->assertOk()
            ->assertJsonPath('summary.sends', 0)
            ->assertJsonPath('empty', true);
    }

    public function test_active_automation_validation_requires_matching_templates_but_drafts_can_be_incomplete(): void
    {
        $admin = $this->softwareAdmin();
        $emailTemplate = $this->emailTemplate('Required email');

        $this->actingAs($admin)
            ->postJson(route('admin.reach.automations.store'), [
                'name' => 'Missing SMS',
                'key' => 'missing_sms',
                'channel' => 'sms',
                'trigger_event' => 'sms_event',
                'enabled' => true,
                'status' => 'active',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sms_template_id']);

        $this->actingAs($admin)
            ->postJson(route('admin.reach.automations.store'), [
                'name' => 'Draft Missing SMS',
                'key' => 'draft_missing_sms',
                'channel' => 'sms',
                'trigger_event' => 'sms_event',
                'enabled' => false,
                'status' => 'draft',
            ])
            ->assertCreated()
            ->assertJsonPath('automation.status', 'draft');

        $this->actingAs($admin)
            ->postJson(route('admin.reach.automations.store'), [
                'name' => 'Active Email',
                'key' => 'active_email',
                'channel' => 'email',
                'trigger_event' => 'email_event',
                'email_template_id' => $emailTemplate->id,
                'enabled' => true,
                'status' => 'active',
            ])
            ->assertCreated()
            ->assertJsonPath('automation.email_template_id', $emailTemplate->id);
    }

    private function softwareAdmin(): User
    {
        config()->set('cluster.node_role', 'admin');

        return User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    private function emailTemplate(string $name): ReachEmailTemplate
    {
        return ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->create([
                'gym_id' => null,
                'name' => $name,
                'subject' => "{$name} subject",
                'editor_state_json' => null,
                'html' => "<p>{$name}</p>",
            ]);
    }

    private function smsTemplate(string $name): ReachSmsTemplate
    {
        return ReachSmsTemplate::query()->create([
            'name' => $name,
            'body' => "{$name} body with {{gym_name}}",
            'created_by_user_id' => null,
        ]);
    }
}
