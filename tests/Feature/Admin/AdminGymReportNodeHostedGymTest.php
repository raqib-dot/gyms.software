<?php

namespace Tests\Feature\Admin;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\Reports\GymReportBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A gym hosted on a client node keeps its members on that node, so the admin
 * node's own tables hold nothing (or an old copy) for it. The report must take
 * what the node's heartbeat reports and never score the gym as empty.
 */
class AdminGymReportNodeHostedGymTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_gym_on_a_client_node_shows_the_counts_its_node_reported(): void
    {
        [$ironParadise, $moved, $local] = $this->seedGyms();

        $builder = app(GymReportBuilder::class);
        $payload = $builder->build($builder->normaliseFilters([]), true);
        $rows = collect($payload['table']['rows'])->keyBy('id');

        $row = $rows[$ironParadise->id];
        $this->assertSame(600, $row['members']);
        $this->assertSame(450, $row['activeMemberships']);
        $this->assertNull($row['newMembers']);
        $this->assertNull($row['attendanceToday']);
        $this->assertNull($row['lastActivityAt']);
        $this->assertSame('unknown', $row['risk']);
        $this->assertSame('Not available', $row['riskLabel']);

        // Moved off the admin node without a purge: the old local copy is ignored.
        $this->assertSame(40, $rows[$moved->id]['members']);
        $this->assertSame(30, $rows[$moved->id]['activeMemberships']);
        $this->assertSame('unknown', $rows[$moved->id]['risk']);

        // A gym on the admin node itself is counted and scored as before.
        $this->assertSame(2, $rows[$local->id]['members']);
        $this->assertSame(0, $rows[$local->id]['activeMemberships']);
        $this->assertSame('medium', $rows[$local->id]['risk']);

        $kpis = collect($payload['kpis'])->keyBy('key');
        $this->assertSame(642, $kpis['totalMembers']['value']);
        $this->assertSame(480, $kpis['activeMemberships']['value']);
    }

    #[Test]
    public function a_gym_on_a_client_node_is_left_out_of_the_at_risk_list(): void
    {
        [$ironParadise, $moved, $local] = $this->seedGyms();

        $builder = app(GymReportBuilder::class);
        $payload = $builder->build($builder->normaliseFilters(['risk_only' => '1', 'sort' => 'risk_desc']), true);

        $this->assertSame([$local->id], array_column($payload['table']['rows'], 'id'));
    }

    #[Test]
    public function the_csv_carries_the_node_counts_and_marks_the_rest_not_available(): void
    {
        [$ironParadise] = $this->seedGyms();

        $builder = app(GymReportBuilder::class);
        $csv = $builder->toCsv($builder->build($builder->normaliseFilters([]), true));

        $line = Collection::make(explode("\n", $csv))
            ->first(fn (string $line) => str_starts_with($line, '"Iron Paradise"') || str_starts_with($line, 'Iron Paradise'));

        $this->assertNotNull($line);
        $cells = str_getcsv($line);

        // Members, Active memberships, New members, Growth %, Attendance today, Churn risk, Last activity.
        $this->assertSame(['600', '450', 'Not available', 'Not available', 'Not available', 'Not available', 'Not available'], array_slice($cells, 6));
    }

    /**
     * @return array{0: Gym, 1: Gym, 2: Gym}
     */
    private function seedGyms(): array
    {
        $ironParadise = Gym::factory()->subscribed()->create(['name' => 'Iron Paradise']);
        $moved = Gym::factory()->subscribed()->create(['name' => 'Moved Gym']);
        $local = Gym::factory()->subscribed()->create(['name' => 'Local Gym']);

        $node = ServerNode::query()->create([
            'name' => 'Client node 2',
            'url' => 'https://node-2.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'stats' => [
                'gym_stats' => [
                    $ironParadise->uuid => [
                        'uuid' => $ironParadise->uuid,
                        'name' => 'Iron Paradise',
                        'user_count' => 604,
                        'member_count' => 600,
                        'active_membership_count' => 450,
                    ],
                    $moved->uuid => [
                        'uuid' => $moved->uuid,
                        'name' => 'Moved Gym',
                        'user_count' => 42,
                        'member_count' => 40,
                        'active_membership_count' => 30,
                    ],
                ],
            ],
        ]);

        $ironParadise->forceFill(['server_node_id' => $node->id])->save();
        $moved->forceFill(['server_node_id' => $node->id])->save();

        User::factory()->count(3)->create(['gym_id' => $moved->id, 'role' => User::ROLE_MEMBER]);
        User::factory()->count(2)->create(['gym_id' => $local->id, 'role' => User::ROLE_MEMBER]);

        return [$ironParadise, $moved, $local];
    }
}
