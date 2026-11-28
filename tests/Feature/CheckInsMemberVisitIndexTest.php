<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The Members list sorts by each member's last visit and 30-day visit count,
 * both read from check_ins once per member of the gym. Without an index that
 * holds every column those lookups filter on, each one fetched all of the
 * member's check-in rows, so the page read the gym's whole attendance history
 * to show 20 members.
 */
class CheckInsMemberVisitIndexTest extends TestCase
{
    use RefreshDatabase;

    private const INDEX = 'check_ins_user_gym_valid_checked_in_index';

    private const COLUMNS = ['user_id', 'gym_id', 'is_valid', 'checked_in_at'];

    #[Test]
    public function check_ins_has_an_index_covering_the_members_list_visit_lookups(): void
    {
        $index = collect(Schema::getIndexes('check_ins'))->firstWhere('name', self::INDEX);

        $this->assertNotNull($index, 'check_ins is missing the member visit index.');
        $this->assertSame(self::COLUMNS, $index['columns']);
    }

    #[Test]
    public function the_last_visit_lookup_is_answered_from_the_index_alone(): void
    {
        $plan = DB::select(
            'explain select max(ci.checked_in_at) from check_ins ci'
            . ' where ci.user_id = ? and ci.gym_id = ? and ci.is_valid = 1',
            [1, 1]
        );

        // MySQL reads the answer off one end of the index and reports that it
        // needs no table at all. Any other plan names the index it walks.
        $extra = (string) ($plan[0]->Extra ?? '');
        $key = (string) ($plan[0]->key ?? '');

        $this->assertTrue(
            str_contains($extra, 'Select tables optimized away')
                || str_contains($extra, 'No matching min/max row')
                || $key === self::INDEX,
            "Last visit lookup does not use the member visit index (key: {$key}, extra: {$extra})."
        );
    }

    #[Test]
    public function the_tenant_copy_adds_the_same_index_and_leaves_an_existing_one_alone(): void
    {
        $path = database_path('migrations/tenant/2026_10_03_223600_add_member_visit_index_to_check_ins_table.php');

        $this->assertFileExists($path);
        $this->assertStringContainsString("'" . self::INDEX . "'", (string) file_get_contents($path));
        $this->assertStringContainsString("['user_id', 'gym_id', 'is_valid', 'checked_in_at']", (string) file_get_contents($path));

        // The index is already here from the shared schema, so this must not
        // try to add it a second time.
        (require $path)->up();

        $this->assertCount(
            1,
            collect(Schema::getIndexes('check_ins'))->where('name', self::INDEX)
        );
    }
}
