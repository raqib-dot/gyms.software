<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\User;
use App\Services\MemberCsvService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The member export is built to be imported back (CSV_HEADERS is shared by
 * both). The export prefixes an apostrophe to cells that a spreadsheet would
 * run as formulas, so the import has to take that apostrophe off again or
 * every round trip stores it in the member's phone, name or address.
 */
class MemberCsvRoundTripTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function exported_members_import_back_without_the_formula_apostrophe(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        $gym = Gym::factory()->create(['settings' => ['features' => ['member_import_enabled' => true]]]);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'round-trip@example.test',
            'first_name' => '-Ann',
            'last_name' => '=Smith',
            'phone' => '+44 7700 900123',
            'city' => '@Home',
            'postcode' => 'SW1A 1AA',
        ]);

        $csv = $this->actingAs($owner)->get(route('members.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString("'+44 7700 900123", $csv);

        // Scramble the stored values so the import has to write them back.
        $member->forceFill([
            'first_name' => 'X',
            'last_name' => 'Y',
            'phone' => '0',
            'city' => 'Z',
        ])->save();

        $results = app(MemberCsvService::class)->importMembers(
            (int) $gym->id,
            UploadedFile::fake()->createWithContent('members.csv', $csv)
        );

        $this->assertSame(0, $results['failed'], (string) json_encode($results['errors']));
        $this->assertGreaterThanOrEqual(1, $results['updated']);

        $member->refresh();
        $this->assertSame('-Ann', $member->first_name);
        $this->assertSame('=Smith', $member->last_name);
        $this->assertSame('+44 7700 900123', $member->phone);
        $this->assertSame('@Home', $member->city);
        $this->assertSame('SW1A 1AA', $member->postcode);
    }

    #[Test]
    public function a_formula_apostrophe_after_leading_spaces_is_still_taken_off(): void
    {
        $gym = Gym::factory()->create();

        // A spreadsheet or a hand edit can leave a space before the apostrophe.
        $row = array_fill_keys(MemberCsvService::CSV_HEADERS, '');
        $row['email'] = 'spaced@example.test';
        $row['first_name'] = "  '-Ann";
        $row['surname'] = 'Jones';
        $row['phone_number'] = " '+44 7700 900123";
        $row['is_active'] = '1';

        $csv = implode(',', MemberCsvService::CSV_HEADERS) . "\n" . implode(',', array_map(
            fn ($v) => '"' . str_replace('"', '""', $v) . '"',
            array_values($row)
        )) . "\n";

        $results = app(MemberCsvService::class)->importMembers(
            (int) $gym->id,
            UploadedFile::fake()->createWithContent('members.csv', $csv)
        );

        $this->assertSame(1, $results['created'], (string) json_encode($results['errors']));
        $member = User::query()->where('email', 'spaced@example.test')->firstOrFail();
        $this->assertSame('-Ann', $member->first_name);
        $this->assertSame('+44 7700 900123', $member->phone);
    }

    #[Test]
    public function an_apostrophe_that_is_part_of_the_value_is_kept(): void
    {
        $gym = Gym::factory()->create();

        $row = array_fill_keys(MemberCsvService::CSV_HEADERS, '');
        $row['email'] = 'obrien@example.test';
        $row['first_name'] = "'Sean";
        $row['surname'] = "O'Brien";
        $row['is_active'] = '1';

        $csv = implode(',', MemberCsvService::CSV_HEADERS) . "\n" . implode(',', array_map(
            fn ($v) => '"' . str_replace('"', '""', $v) . '"',
            array_values($row)
        )) . "\n";

        $results = app(MemberCsvService::class)->importMembers(
            (int) $gym->id,
            UploadedFile::fake()->createWithContent('members.csv', $csv)
        );

        $this->assertSame(1, $results['created'], (string) json_encode($results['errors']));
        $member = User::query()->where('email', 'obrien@example.test')->firstOrFail();
        $this->assertSame("'Sean", $member->first_name);
        $this->assertSame("O'Brien", $member->last_name);
    }
}
