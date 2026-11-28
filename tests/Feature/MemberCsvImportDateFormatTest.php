<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\MemberCsvService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class MemberCsvImportDateFormatTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_imports_members_when_csv_dates_are_in_dd_mm_yyyy_format(): void
    {
        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
        ]);

        // Membership dates must be in the future: the importer expires memberships whose
        // end date is past, which would leave activeMembership null. Day > 12 keeps the
        // dd-mm-yyyy ordering unambiguous.
        $membershipStart = now()->addMonth()->startOfMonth()->addDays(14);
        $membershipEnd = now()->addMonths(2)->startOfMonth()->addDays(26);

        $csv = implode("\n", [
            implode(',', MemberCsvService::CSV_HEADERS),
            implode(',', [
                'MEM240101ABCD',
                'jane.doe@example.com',
                'Jane',
                'Doe',
                '15-01-1990',
                '27-01-2026',
                $membershipStart->format('d-m-Y'),
                $membershipEnd->format('d-m-Y'),
                (string) $plan->id,
                $plan->name,
                'member-photos/1/photo_example.jpg',
                '+44 7700 900123',
                '',
                '1',
                'High Street',
                'London',
                'SW1A 1AA',
                '1',
                '12345',
            ]),
        ]) . "\n";

        $file = UploadedFile::fake()->createWithContent('members.csv', $csv);

        $results = app(MemberCsvService::class)->importMembers((int) $gym->id, $file);

        $this->assertSame(1, $results['created']);
        $this->assertSame(0, $results['updated']);
        $this->assertSame(0, $results['failed']);

        $member = User::query()
            ->where('gym_id', $gym->id)
            ->where('role', 'member')
            ->where('email', 'jane.doe@example.com')
            ->firstOrFail();

        $this->assertSame('1990-01-15', $member->date_of_birth?->format('Y-m-d'));
        $this->assertSame('2026-01-27', $member->created_at->toDateString());

        $member->loadMissing('activeMembership');
        $membership = $member->activeMembership;

        $this->assertNotNull($membership);
        $this->assertSame($membershipStart->format('Y-m-d'), $membership->start_date?->format('Y-m-d'));
        $this->assertSame($membershipEnd->format('Y-m-d'), $membership->end_date?->format('Y-m-d'));
    }

    #[Test]
    public function it_imports_members_when_csv_dates_are_in_dd_slash_mm_slash_yyyy_format(): void
    {
        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
        ]);

        // Future membership dates with day > 12 (see note in the dd-mm-yyyy test above).
        $membershipStart = now()->addMonth()->startOfMonth()->addDays(14);
        $membershipEnd = now()->addMonths(2)->startOfMonth()->addDays(26);

        $csv = implode("\n", [
            implode(',', MemberCsvService::CSV_HEADERS),
            implode(',', [
                'MEM240101WXYZ',
                'slash.dates@example.com',
                'Slash',
                'Dates',
                '15/01/1990',
                '27/01/2026',
                $membershipStart->format('d/m/Y'),
                $membershipEnd->format('d/m/Y'),
                (string) $plan->id,
                $plan->name,
                'member-photos/1/photo_example.jpg',
                '+44 7700 900123',
                '',
                '1',
                'High Street',
                'London',
                'SW1A 1AA',
                '1',
                '12345',
            ]),
        ]) . "\n";

        $file = UploadedFile::fake()->createWithContent('members.csv', $csv);

        $results = app(MemberCsvService::class)->importMembers((int) $gym->id, $file);

        $this->assertSame(1, $results['created']);
        $this->assertSame(0, $results['updated']);
        $this->assertSame(0, $results['failed']);

        $member = User::query()
            ->where('gym_id', $gym->id)
            ->where('role', 'member')
            ->where('email', 'slash.dates@example.com')
            ->firstOrFail();

        $this->assertSame('1990-01-15', $member->date_of_birth?->format('Y-m-d'));
        $this->assertSame('2026-01-27', $member->created_at->toDateString());

        $member->loadMissing('activeMembership');
        $membership = $member->activeMembership;

        $this->assertNotNull($membership);
        $this->assertSame($membershipStart->format('Y-m-d'), $membership->start_date?->format('Y-m-d'));
        $this->assertSame($membershipEnd->format('Y-m-d'), $membership->end_date?->format('Y-m-d'));
    }
}
