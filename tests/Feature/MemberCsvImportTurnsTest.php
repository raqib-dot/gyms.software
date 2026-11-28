<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\MemberCsvService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A big member file took longer than the web server and Cloudflare wait for
 * a reply, so it is imported in turns that each carry on from the last. A
 * row is saved whole or not at all, and a file imported again does not add
 * the same membership twice.
 */
class MemberCsvImportTurnsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_file_imported_in_turns_carries_on_where_the_last_turn_stopped(): void
    {
        $gym = Gym::factory()->create();
        $rows = [
            ['email' => 'one@example.test', 'first_name' => 'One', 'surname' => 'Turn'],
            ['email' => 'two@example.test', 'first_name' => 'Two', 'surname' => 'Turn'],
            ['email' => 'three@example.test', 'first_name' => 'Three', 'surname' => 'Turn'],
        ];

        // No time to spend: each turn still does one row, so it always moves on.
        $first = $this->import($gym, $rows, startAt: 0, secondsToSpend: 0.0);
        $this->assertSame(1, $first['created']);
        $this->assertSame(3, $first['total_rows']);
        $this->assertSame(1, $first['next_start']);

        $second = $this->import($gym, $rows, startAt: $first['next_start'], secondsToSpend: 0.0);
        $this->assertSame(1, $second['created']);
        $this->assertSame(2, $second['next_start']);

        $last = $this->import($gym, $rows, startAt: $second['next_start'], secondsToSpend: 0.0);
        $this->assertSame(1, $last['created']);
        $this->assertNull($last['next_start']);

        $this->assertSame(
            ['one@example.test', 'three@example.test', 'two@example.test'],
            User::query()->where('gym_id', $gym->id)->where('role', 'member')->orderBy('email')->pluck('email')->all(),
        );

        // Without a time limit the whole file goes in one turn, as before.
        $all = $this->import($gym, $rows);
        $this->assertSame(3, $all['updated']);
        $this->assertNull($all['next_start']);
    }

    #[Test]
    public function the_import_page_can_start_part_way_through_the_file(): void
    {
        [$gym, $owner] = $this->gymWithImport();

        $response = $this->actingAs($owner)->postJson(route('members.import'), [
            'csv_file' => UploadedFile::fake()->createWithContent('members.csv', $this->csv([
                ['email' => 'done@example.test', 'first_name' => 'Done', 'surname' => 'Before'],
                ['email' => 'next@example.test', 'first_name' => 'Next', 'surname' => 'Row'],
                ['email' => 'last@example.test', 'first_name' => 'Last', 'surname' => 'Row'],
            ])),
            'start' => 1,
        ])->assertOk();

        $this->assertSame(2, $response->json('results.created'));
        $this->assertSame(3, $response->json('results.total_rows'));
        $this->assertNull($response->json('results.next_start'));
        $this->assertFalse(User::query()->where('email', 'done@example.test')->exists());
        $this->assertTrue(User::query()->where('email', 'last@example.test')->exists());
    }

    #[Test]
    public function an_import_page_that_does_not_send_start_gets_every_row_in_one_go(): void
    {
        [$gym, $owner] = $this->gymWithImport();
        $service = $this->oneRowTurns();

        // The page staff had open before this change sends Accept: JSON but
        // no start, and reads the first reply as the end of the import.
        $response = $this->actingAs($owner)->postJson(route('members.import'), [
            'csv_file' => UploadedFile::fake()->createWithContent('members.csv', $this->csv([
                ['email' => 'a@example.test', 'first_name' => 'A', 'surname' => 'Row'],
                ['email' => 'b@example.test', 'first_name' => 'B', 'surname' => 'Row'],
                ['email' => 'c@example.test', 'first_name' => 'C', 'surname' => 'Row'],
            ])),
        ])->assertOk();

        $this->assertSame([null], $service->turnLimits);
        $this->assertSame(3, $response->json('results.created'));
        $this->assertNull($response->json('results.next_start'));
        $this->assertStringStartsWith('Import complete: 3 created', (string) $response->json('message'));
        $this->assertSame(3, User::query()->where('gym_id', $gym->id)->where('role', 'member')->count());
    }

    #[Test]
    public function a_turn_that_stops_part_way_does_not_say_the_import_is_complete(): void
    {
        [, $owner] = $this->gymWithImport();
        $service = $this->oneRowTurns();

        $response = $this->actingAs($owner)->postJson(route('members.import'), [
            'csv_file' => UploadedFile::fake()->createWithContent('members.csv', $this->csv([
                ['email' => 'a@example.test', 'first_name' => 'A', 'surname' => 'Row'],
                ['email' => 'b@example.test', 'first_name' => 'B', 'surname' => 'Row'],
            ])),
            'start' => '0',
        ])->assertOk();

        $this->assertSame([20.0], $service->turnLimits);
        $this->assertSame(1, $response->json('results.created'));
        $this->assertSame(1, $response->json('results.next_start'));
        $this->assertSame(
            'Import not finished: 1 created, 0 updated. Rows from row 3 on are not imported yet.',
            $response->json('message'),
        );
    }

    #[Test]
    public function only_one_import_turn_runs_for_a_gym_at_a_time(): void
    {
        [$gym, $owner] = $this->gymWithImport();
        $file = fn () => UploadedFile::fake()->createWithContent('members.csv', $this->csv([
            ['email' => 'once@example.test', 'first_name' => 'Once', 'surname' => 'Only'],
        ]));

        // A turn that outlasted the web server is still running.
        $running = Cache::lock('member-import:'.$gym->id, 60);
        $this->assertTrue($running->get());

        $this->actingAs($owner)->postJson(route('members.import'), ['csv_file' => $file(), 'start' => '0'])
            ->assertStatus(409)
            ->assertJson(['busy' => true]);
        $this->assertFalse(User::query()->where('email', 'once@example.test')->exists());

        $running->release();

        $this->actingAs($owner)->postJson(route('members.import'), ['csv_file' => $file(), 'start' => '0'])
            ->assertOk()
            ->assertJsonPath('results.created', 1);

        // Let go once the turn is over, so the page's next turn can start.
        $this->assertTrue(Cache::lock('member-import:'.$gym->id, 60)->get());
    }

    #[Test]
    public function a_restored_member_whose_plan_change_fails_is_counted_as_failed_only(): void
    {
        $gym = Gym::factory()->create();
        $current = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $withdrawn = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'is_active' => false]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'back@example.test',
            'first_name' => 'Before',
        ]);
        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $current->id,
            'status' => 'active',
        ]);
        $member->delete();

        $results = $this->import($gym, [
            [
                'email' => 'back@example.test',
                'first_name' => 'After',
                'surname' => 'Return',
                'membership_plan_id' => (string) $withdrawn->id,
            ],
        ]);

        $this->assertSame(1, $results['failed']);
        $this->assertSame(0, $results['restored']);
        $this->assertSame(0, $results['updated']);
        $this->assertStringStartsWith("The member's details were saved, but their membership could not be updated:", $results['errors'][0]['error']);
        $this->assertFalse(User::withTrashed()->findOrFail($member->id)->trashed());
    }

    #[Test]
    public function a_new_members_number_is_handed_out_before_the_row_is_saved(): void
    {
        $gym = Gym::factory()->create();
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'general.member_ids', ['auto_generate' => true, 'prefix' => 'IM', 'next_number' => 7]);
        $gym->settings = $settings;
        $gym->save();

        // The gym row is locked while the next number is taken. Inside the
        // row's transaction it stayed locked until the whole row was saved,
        // and kiosk sign-ups for the gym waited on the import.
        $outside = DB::transactionLevel();
        $lockedAt = [];
        DB::listen(function (QueryExecuted $query) use (&$lockedAt): void {
            if (preg_match('/from [`"]?gyms[`"]?.*for update/i', $query->sql) === 1) {
                $lockedAt[] = $query->connection->transactionLevel();
            }
        });

        $results = $this->import($gym, [
            ['email' => 'numbered@example.test', 'first_name' => 'Numbered', 'surname' => 'Member'],
        ]);

        $this->assertSame(1, $results['created'], (string) json_encode($results['errors']));
        $this->assertSame('IM7', User::query()->where('email', 'numbered@example.test')->value('member_number'));
        $this->assertSame([$outside + 1], $lockedAt, 'Only the short transaction that hands out the number should lock the gym row');
    }

    #[Test]
    public function a_new_member_whose_membership_fails_is_not_left_behind(): void
    {
        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'price' => 25.00]);

        $results = $this->import($gym, [
            // A membership needs a date of birth, so this row fails at the
            // membership, after the member would have been saved.
            [
                'email' => 'no.dob@example.test',
                'first_name' => 'No',
                'surname' => 'Birthday',
                'membership_plan_id' => (string) $plan->id,
            ],
            ['email' => 'fine@example.test', 'first_name' => 'Fine', 'surname' => 'Row'],
        ]);

        $this->assertSame(1, $results['created'], (string) json_encode($results['errors']));
        $this->assertSame(1, $results['failed']);
        $this->assertSame(2, $results['errors'][0]['row']);
        $this->assertFalse(User::withTrashed()->where('email', 'no.dob@example.test')->exists());
        $this->assertTrue(User::query()->where('email', 'fine@example.test')->exists());
    }

    #[Test]
    public function a_row_that_fails_leaves_an_existing_member_as_they_were(): void
    {
        $gym = Gym::factory()->create();
        $gone = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'gone@example.test',
            'first_name' => 'Old',
        ]);
        $gone->delete();

        $results = $this->import($gym, [
            // Dates with no plan: the membership part of the row fails.
            [
                'email' => 'gone@example.test',
                'first_name' => 'New',
                'surname' => 'Name',
                'membership_start_date' => now()->format('d-m-Y'),
            ],
        ]);

        $this->assertSame(1, $results['failed']);
        $this->assertSame(0, $results['restored']);
        $this->assertSame(0, $results['updated']);

        $gone = User::withTrashed()->findOrFail($gone->id);
        $this->assertTrue($gone->trashed());
        $this->assertSame('Old', $gone->first_name);
    }

    #[Test]
    public function a_plan_change_that_fails_says_the_details_were_saved(): void
    {
        $gym = Gym::factory()->create();
        $current = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $withdrawn = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'is_active' => false]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'moving@example.test',
            'first_name' => 'Before',
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $current->id,
            'status' => 'active',
        ]);

        $results = $this->import($gym, [
            [
                'email' => 'moving@example.test',
                'first_name' => 'After',
                'surname' => 'Move',
                'membership_plan_id' => (string) $withdrawn->id,
            ],
        ]);

        $this->assertSame(1, $results['failed']);
        $this->assertStringStartsWith("The member's details were saved, but their membership could not be updated:", $results['errors'][0]['error']);
        $this->assertSame('After', $member->fresh()->first_name);
        $this->assertSame($current->id, (int) $membership->fresh()->membership_plan_id);
    }

    #[Test]
    public function importing_a_file_again_does_not_add_the_same_membership_twice(): void
    {
        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'price' => 30.00]);

        $rows = [
            // Ran out last month: made, then expired straight away.
            [
                'email' => 'ended@example.test',
                'first_name' => 'Ended',
                'surname' => 'Member',
                'date_of_birth' => '15-01-1990',
                'membership_plan_id' => (string) $plan->id,
                'membership_start_date' => now()->subMonths(2)->format('d-m-Y'),
                'membership_end_date' => now()->subMonth()->format('d-m-Y'),
            ],
            // Running now; staff cancel it before the file goes in again.
            [
                'email' => 'cancelled@example.test',
                'first_name' => 'Cancelled',
                'surname' => 'Member',
                'date_of_birth' => '15-01-1990',
                'membership_plan_id' => (string) $plan->id,
                'membership_start_date' => now()->subDays(5)->format('d-m-Y'),
                'membership_end_date' => now()->addDays(25)->format('d-m-Y'),
            ],
        ];

        $first = $this->import($gym, $rows);
        $this->assertSame(2, $first['created'], (string) json_encode($first['errors']));

        $ended = User::query()->where('email', 'ended@example.test')->firstOrFail();
        $cancelled = User::query()->where('email', 'cancelled@example.test')->firstOrFail();
        $this->assertSame('expired', $ended->memberships()->sole()->status);
        $cancelled->memberships()->sole()->update(['status' => 'cancelled', 'cancelled_at' => now()]);

        $again = $this->import($gym, $rows);
        $this->assertSame(2, $again['updated'], (string) json_encode($again['errors']));
        $this->assertSame(0, $again['failed']);

        $this->assertSame(1, $ended->memberships()->count());
        $this->assertSame(1, $cancelled->memberships()->count());
        $this->assertFalse($cancelled->fresh()->hasActiveMembership());
    }

    /**
     * Stands in for the import service: notes the time limit each turn was
     * given, and makes any limit stop after one row so a test need not wait
     * twenty seconds to see a turn stop.
     */
    private function oneRowTurns(): object
    {
        $service = new class extends MemberCsvService
        {
            /** @var array<int,float|null> */
            public array $turnLimits = [];

            public function importMembers(
                int $gymId,
                UploadedFile $csvFile,
                ?int $newMemberSlots = null,
                ?string $memberLimitMessage = null,
                int $startAt = 0,
                ?float $secondsToSpend = null,
            ): array {
                $this->turnLimits[] = $secondsToSpend;

                return parent::importMembers($gymId, $csvFile, $newMemberSlots, $memberLimitMessage, $startAt, $secondsToSpend === null ? null : 0.0);
            }
        };
        $this->app->instance(MemberCsvService::class, $service);

        return $service;
    }

    /**
     * @param  array<int,array<string,string>>  $rows
     */
    private function import(Gym $gym, array $rows, int $startAt = 0, ?float $secondsToSpend = null): array
    {
        return app(MemberCsvService::class)->importMembers(
            (int) $gym->id,
            UploadedFile::fake()->createWithContent('members.csv', $this->csv($rows)),
            startAt: $startAt,
            secondsToSpend: $secondsToSpend,
        );
    }

    /**
     * A subscribed gym with member import switched on, and its owner.
     *
     * @return array{0:Gym,1:User}
     */
    private function gymWithImport(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'IMPORT-'.Str::upper(Str::random(8)),
            'name' => 'Import package',
            'description' => 'Package for member import tests',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 10.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);
        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'settings' => ['features' => ['member_import_enabled' => true]],
        ]);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id, 'approved_at' => now(), 'is_active' => true]);

        return [$gym, $owner];
    }

    /**
     * A file laid out like the downloaded template, with every column.
     *
     * @param  array<int,array<string,string>>  $rows
     */
    private function csv(array $rows): string
    {
        $lines = [implode(',', MemberCsvService::CSV_HEADERS)];
        foreach ($rows as $row) {
            $cells = array_merge(array_fill_keys(MemberCsvService::CSV_HEADERS, ''), $row);
            $lines[] = implode(',', array_map(
                fn ($value) => '"'.str_replace('"', '""', (string) $value).'"',
                array_values($cells),
            ));
        }

        return implode("\n", $lines)."\n";
    }
}
