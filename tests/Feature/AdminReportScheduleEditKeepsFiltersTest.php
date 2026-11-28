<?php

namespace Tests\Feature;

use App\Models\ReportSchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The edit form on the admin gym report does not send the filters back: a
 * schedule keeps the ones it was saved with. Saving an edit must leave them
 * alone instead of putting the default set in their place.
 */
class AdminReportScheduleEditKeepsFiltersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
    }

    #[Test]
    public function editing_a_schedule_without_filters_keeps_the_saved_filters(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $created = $this->actingAs($admin)
            ->postJson('/admin/reports/schedules', $this->form([
                'filters' => [
                    'range' => 'last_90',
                    'region' => 'GB',
                    'package' => 'pro',
                    'risk_only' => true,
                    'page' => 3,
                    'per_page' => 50,
                ],
            ]))
            ->assertCreated();

        $schedule = ReportSchedule::findOrFail($created->json('schedule.id'));
        $saved = $schedule->filters;

        $this->assertSame('last_90', $saved['range']);
        $this->assertSame('GB', $saved['region']);
        $this->assertSame('pro', $saved['package']);
        $this->assertTrue($saved['risk_only']);
        $this->assertArrayNotHasKey('page', $saved);

        // What the modal sends on "Save changes": every field but the filters.
        $this->actingAs($admin)
            ->putJson('/admin/reports/schedules/'.$schedule->id, $this->form([
                'name' => 'At-risk Pro gyms (UK)',
                'recipients' => ['ops@example.test', 'finance@example.test'],
            ]))
            ->assertOk();

        $schedule->refresh();

        $this->assertSame('At-risk Pro gyms (UK)', $schedule->name);
        $this->assertSame(['ops@example.test', 'finance@example.test'], $schedule->recipients);
        $this->assertSame($saved, $schedule->filters);
    }

    #[Test]
    public function an_edit_that_sends_filters_still_replaces_them(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $created = $this->actingAs($admin)
            ->postJson('/admin/reports/schedules', $this->form(['filters' => ['range' => 'last_90', 'region' => 'GB']]))
            ->assertCreated();

        $this->actingAs($admin)
            ->putJson('/admin/reports/schedules/'.$created->json('schedule.id'), $this->form([
                'filters' => ['range' => 'last_7', 'region' => 'US', 'page' => 2],
            ]))
            ->assertOk();

        $filters = ReportSchedule::findOrFail($created->json('schedule.id'))->filters;

        $this->assertSame('last_7', $filters['range']);
        $this->assertSame('US', $filters['region']);
        $this->assertArrayNotHasKey('page', $filters);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        return array_merge([
            'report_key' => ReportSchedule::REPORT_GYMS,
            'name' => 'At-risk Pro gyms',
            'frequency' => ReportSchedule::FREQUENCY_WEEKLY,
            'day_of_week' => 1,
            'send_at' => '07:00',
            'timezone' => 'Europe/London',
            'recipients' => ['ops@example.test'],
        ], $overrides);
    }
}
