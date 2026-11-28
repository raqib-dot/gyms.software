<?php

namespace Tests\Feature;

use App\Jobs\SendReachAutomationEmailJob;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Notifications\NewMemberRegisteredNotification;
use App\Services\EmailRecipientComplianceService;
use App\Services\MemberCsvService;
use App\Services\MembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The member import is how a gym moves over from another system, so a
 * mistake in it lands on every member at once: members who could get no
 * email, members merged into one, two members on one PIN, members switched
 * off by a blank cell, imports past the package's cap, big files that never
 * finished and Excel files that failed on accented names.
 */
class MemberCsvImportSafetyTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function imported_members_can_be_sent_a_password_reset(): void
    {
        $gym = Gym::factory()->create();

        $results = $this->import($gym, [
            ['email' => 'Jane.Doe@Example.test', 'first_name' => 'Jane', 'surname' => 'Doe'],
            ['member_number' => 'OLD-2', 'first_name' => 'No', 'surname' => 'Email'],
        ]);

        $this->assertSame(2, $results['created'], (string) json_encode($results['errors']));

        $member = User::query()->where('email', 'jane.doe@example.test')->firstOrFail();
        $this->assertNotNull($member->email_verified_at);
        $this->assertNull(app(EmailRecipientComplianceService::class)->blockedReason(
            'jane.doe@example.test',
            ['subject' => 'Reset your Iron Paradise password'],
        ));

        // The placeholder is not an address and must stay unverified.
        $placeholder = User::query()->where('member_number', 'OLD-2')->firstOrFail();
        $this->assertSame(MemberCsvService::REQUEST_ON_NEXT_SIGNON_TOKEN, $placeholder->email);
        $this->assertNull($placeholder->email_verified_at);
    }

    #[Test]
    public function the_repair_verifies_members_already_imported_or_added_through_the_api(): void
    {
        $gym = Gym::factory()->create();
        $marker = MemberCsvService::REQUEST_ON_NEXT_SIGNON_TOKEN;

        $imported = User::factory()->member()->unverified()->create([
            'gym_id' => $gym->id,
            'email' => 'imported@example.test',
            'photo_path' => $marker,
        ]);
        $api = User::factory()->member()->unverified()->create([
            'gym_id' => $gym->id,
            'email' => 'api@example.test',
            'notification_preferences' => ['transactional_opt_in' => true, 'email_consent_source' => 'member_api_create'],
        ]);
        $kiosk = User::factory()->member()->unverified()->create([
            'gym_id' => $gym->id,
            'email' => 'kiosk@example.test',
            'notification_preferences' => ['transactional_opt_in' => true, 'email_consent_source' => 'kiosk'],
        ]);
        $placeholder = User::factory()->member()->unverified()->create([
            'gym_id' => $gym->id,
            'email' => $marker,
            'photo_path' => $marker,
        ]);
        // Imported, then photographed at the kiosk, so the marker is gone.
        // Nothing says where the email came from: counted, not verified.
        $visited = User::factory()->member()->unverified()->create([
            'gym_id' => $gym->id,
            'email' => 'visited@example.test',
            'photo_path' => 'member-photos/1/visited.jpg',
            'notification_preferences' => null,
        ]);

        Log::spy();

        $migration = require base_path('database/migrations/2026_09_27_131500_verify_emails_of_imported_and_api_members.php');
        $migration->up();

        $this->assertNotNull($imported->fresh()->email_verified_at);
        $this->assertNotNull($api->fresh()->email_verified_at);
        $this->assertNull($kiosk->fresh()->email_verified_at);
        $this->assertNull($placeholder->fresh()->email_verified_at);
        $this->assertNull($visited->fresh()->email_verified_at);

        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context): bool => str_contains($message, 'may have been imported')
                && $context['members'] === 1
                && $context['members_by_gym'] === [(string) $gym->id => 1]
        )->once();

        // Running it again changes nothing.
        $before = $imported->fresh()->email_verified_at;
        $this->travel(5)->minutes();
        $migration->up();
        $this->assertEquals($before, $imported->fresh()->email_verified_at);
    }

    #[Test]
    public function members_created_through_the_api_can_be_emailed(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)->postJson('/api/members', [
            'first_name' => 'Api',
            'last_name' => 'Member',
            'email' => 'api.member@example.test',
            'transactional_consent' => true,
        ])->assertCreated();

        $member = User::query()->where('email', 'api.member@example.test')->firstOrFail();
        $this->assertNotNull($member->email_verified_at);
    }

    #[Test]
    public function reimporting_an_export_keeps_members_without_an_email_apart(): void
    {
        $gym = Gym::factory()->create();
        $members = collect(['Ann', 'Bob', 'Cat'])->map(fn (string $name) => User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => MemberCsvService::REQUEST_ON_NEXT_SIGNON_TOKEN,
            'first_name' => $name,
            'last_name' => 'Walker',
        ]));

        ob_start();
        (app(MemberCsvService::class)->exportMembersCallback((int) $gym->id))();
        $csv = (string) ob_get_clean();

        $results = app(MemberCsvService::class)->importMembers(
            (int) $gym->id,
            UploadedFile::fake()->createWithContent('members.csv', $csv),
        );

        $this->assertSame(0, $results['failed'], (string) json_encode($results['errors']));
        $this->assertSame(3, $results['updated']);
        $this->assertSame(0, $results['created']);

        foreach ($members as $i => $member) {
            $this->assertSame(['Ann', 'Bob', 'Cat'][$i], $member->fresh()->first_name);
        }
    }

    #[Test]
    public function a_real_email_fills_in_a_member_saved_without_one(): void
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => MemberCsvService::REQUEST_ON_NEXT_SIGNON_TOKEN,
            'email_verified_at' => null,
            'member_number' => 'OLD-77',
        ]);

        $results = $this->import($gym, [
            ['member_number' => 'OLD-77', 'email' => 'found@example.test', 'first_name' => 'Found', 'surname' => 'Later'],
        ]);

        $this->assertSame(1, $results['updated'], (string) json_encode($results['errors']));
        $member->refresh();
        $this->assertSame('found@example.test', $member->email);
        $this->assertNotNull($member->email_verified_at);
    }

    #[Test]
    public function a_row_is_not_written_over_a_different_member_who_shares_the_email(): void
    {
        $gym = Gym::factory()->create();

        $results = $this->import($gym, [
            ['member_number' => 'FAM-1', 'email' => 'family@example.test', 'first_name' => 'Dad', 'surname' => 'Hill'],
            ['member_number' => 'FAM-2', 'email' => 'family@example.test', 'first_name' => 'Son', 'surname' => 'Hill'],
            ['email' => 'none', 'first_name' => 'No', 'surname' => 'Address'],
        ]);

        $this->assertSame(1, $results['created']);
        $this->assertSame(2, $results['failed']);
        $this->assertSame('Dad', User::query()->where('member_number', 'FAM-1')->value('first_name'));
        $this->assertStringContainsString('email belongs to member FAM-1. If this row is that member, put FAM-1 in member_number', $results['errors'][0]['error']);
        $this->assertStringContainsString('If it is someone else, give them their own email', $results['errors'][0]['error']);
        $this->assertStringContainsString('not a valid email address', $results['errors'][1]['error']);
    }

    #[Test]
    public function an_imported_pin_that_another_member_holds_is_refused(): void
    {
        $gym = Gym::factory()->create();
        $holder = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'holder@example.test',
            'pin_code' => User::encodePinForStorage('48213'),
        ]);

        $results = $this->import($gym, [
            ['email' => 'clash@example.test', 'first_name' => 'Clash', 'surname' => 'One', 'pin_code' => '48213'],
            ['email' => 'first@example.test', 'first_name' => 'First', 'surname' => 'Two', 'pin_code' => '73951'],
            ['email' => 'second@example.test', 'first_name' => 'Second', 'surname' => 'Three', 'pin_code' => '73951'],
            // A member keeping the PIN they already have is not a clash.
            ['email' => 'holder@example.test', 'first_name' => 'Holder', 'surname' => 'Same', 'pin_code' => '48213'],
        ]);

        $this->assertSame(1, $results['created'], (string) json_encode($results['errors']));
        $this->assertSame(1, $results['updated']);
        $this->assertSame(2, $results['failed']);
        $this->assertSame([2, 4], array_column($results['errors'], 'row'));
        $this->assertStringContainsString('already used by another member', $results['errors'][0]['error']);

        $this->assertNull(User::query()->where('email', 'clash@example.test')->first());
        $this->assertSame($holder->id, User::findByPin((int) $gym->id, '48213')?->id);
        $this->assertSame('first@example.test', User::findByPin((int) $gym->id, '73951')?->email);
    }

    #[Test]
    public function generated_pins_are_unique_and_read_the_gyms_pins_once(): void
    {
        $gym = Gym::factory()->create();
        $existing = User::factory()->member()->count(5)->create(['gym_id' => $gym->id]);

        $pinReads = 0;
        DB::listen(function ($query) use (&$pinReads): void {
            if (str_contains($query->sql, 'select `id`, `pin_code` from `users`')) {
                $pinReads++;
            }
        });

        $rows = [];
        for ($i = 1; $i <= 25; $i++) {
            $rows[] = ['email' => "bulk{$i}@example.test", 'first_name' => 'Bulk', 'surname' => (string) $i];
        }

        $results = $this->import($gym, $rows);

        $this->assertSame(25, $results['created'], (string) json_encode($results['errors']));
        $this->assertSame(1, $pinReads);

        $pins = User::query()->where('gym_id', $gym->id)->where('role', 'member')->get()
            ->map(fn (User $user) => $user->revealed_pin);
        $this->assertCount(30, $pins->filter());
        $this->assertCount(30, $pins->unique());
        $this->assertCount(5, $existing);
    }

    #[Test]
    public function a_blank_is_active_cell_leaves_members_active(): void
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'regular@example.test',
            'is_active' => true,
        ]);

        $results = $this->import($gym, [
            ['email' => 'regular@example.test', 'first_name' => 'Regular', 'surname' => 'Member', 'is_active' => ''],
            ['email' => 'newbie@example.test', 'first_name' => 'New', 'surname' => 'Member', 'is_active' => ''],
            ['email' => 'leaver@example.test', 'first_name' => 'Left', 'surname' => 'Member', 'is_active' => '0'],
            ['email' => 'unsure@example.test', 'first_name' => 'Unsure', 'surname' => 'Member', 'is_active' => 'maybe'],
        ]);

        $this->assertSame(2, $results['created'], (string) json_encode($results['errors']));
        $this->assertSame(1, $results['updated']);
        $this->assertSame(1, $results['failed']);
        $this->assertTrue($member->fresh()->is_active);
        $this->assertTrue((bool) User::query()->where('email', 'newbie@example.test')->value('is_active'));
        $this->assertFalse((bool) User::query()->where('email', 'leaver@example.test')->value('is_active'));
    }

    #[Test]
    public function an_excel_windows_1252_file_imports_accented_names(): void
    {
        $gym = Gym::factory()->create();

        // Bytes as Excel's "CSV (Comma delimited)" writes them: é is 0xE9 and
        // the curly apostrophe is 0x92. Neither is valid UTF-8 on its own.
        $csv = "email,first_name,surname\r\n"
            ."jose@example.test,Jos\xE9,O\x92Brien\r\n";

        $results = app(MemberCsvService::class)->importMembers(
            (int) $gym->id,
            UploadedFile::fake()->createWithContent('members.csv', $csv),
        );

        $this->assertSame(1, $results['created'], (string) json_encode($results['errors']));
        $member = User::query()->where('email', 'jose@example.test')->firstOrFail();
        $this->assertSame('José', $member->first_name);
        $this->assertSame("O\u{2019}Brien", $member->last_name);
    }

    #[Test]
    public function the_import_stops_at_the_packages_member_limit(): void
    {
        [$gym, $owner] = $this->gymWithImport(maxMembers: 3);
        User::factory()->member()->create(['gym_id' => $gym->id, 'email' => 'already@example.test']);
        $gone = User::factory()->member()->create(['gym_id' => $gym->id, 'email' => 'gone@example.test']);
        $gone->delete();

        $csv = $this->csv([
            ['email' => 'already@example.test', 'first_name' => 'Already', 'surname' => 'Here'],
            ['email' => 'one@example.test', 'first_name' => 'One', 'surname' => 'New'],
            ['email' => 'two@example.test', 'first_name' => 'Two', 'surname' => 'New'],
            ['email' => 'three@example.test', 'first_name' => 'Three', 'surname' => 'New'],
            // Bringing a deleted member back takes a place too.
            ['email' => 'gone@example.test', 'first_name' => 'Gone', 'surname' => 'Back'],
        ]);

        $response = $this->actingAs($owner)->postJson(route('members.import'), [
            'csv_file' => UploadedFile::fake()->createWithContent('members.csv', $csv),
        ])->assertOk();

        $limitMessage = 'This gym has reached its package limit of 3 members. Please upgrade your plan.';
        $this->assertSame(1, $response->json('results.updated'));
        $this->assertSame(2, $response->json('results.created'));
        $this->assertSame(0, $response->json('results.restored'));
        $this->assertSame(2, $response->json('results.failed'));
        $this->assertSame([5, 6], array_column($response->json('results.errors'), 'row'));
        $this->assertSame([$limitMessage, $limitMessage], array_column($response->json('results.errors'), 'error'));
        $this->assertSame(3, User::query()->where('gym_id', $gym->id)->where('role', 'member')->count());
        $this->assertTrue($gone->fresh()->trashed());

        // The member form counts the same way and says the same thing.
        $this->actingAs($owner)->postJson(route('members.store'), [])
            ->assertStatus(422)
            ->assertJsonPath('errors.package.0', $limitMessage);
    }

    #[Test]
    public function a_restored_member_whose_old_pin_went_to_someone_else_gets_a_new_one(): void
    {
        $gym = Gym::factory()->create();

        $returning = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'returning@example.test',
            'pin_code' => User::encodePinForStorage('48213'),
        ]);
        $returning->delete();
        // Handed out while they were away.
        $holder = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'holder@example.test',
            'pin_code' => User::encodePinForStorage('48213'),
        ]);
        $keeps = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'keeps@example.test',
            'pin_code' => User::encodePinForStorage('51739'),
        ]);
        $keeps->delete();

        $results = $this->import($gym, [
            ['email' => 'returning@example.test', 'first_name' => 'Back', 'surname' => 'Again'],
            ['email' => 'keeps@example.test', 'first_name' => 'Keeps', 'surname' => 'Pin'],
            // The PIN a restored member kept is taken from here on.
            ['email' => 'late@example.test', 'first_name' => 'Late', 'surname' => 'Comer', 'pin_code' => '51739'],
        ]);

        $this->assertSame(2, $results['restored'], (string) json_encode($results['errors']));
        $this->assertSame([2], $results['new_pins']);
        $this->assertSame(1, $results['failed']);
        $this->assertSame(4, $results['errors'][0]['row']);
        $this->assertStringContainsString('already used by another member', $results['errors'][0]['error']);

        $newPin = $returning->fresh()->revealed_pin;
        $this->assertMatchesRegularExpression('/^\d{5}$/', (string) $newPin);
        $this->assertNotSame('48213', $newPin);
        $this->assertSame($holder->id, User::findByPin((int) $gym->id, '48213')?->id);
        $this->assertSame($returning->id, User::findByPin((int) $gym->id, (string) $newPin)?->id);
        $this->assertSame('51739', $keeps->fresh()->revealed_pin);
    }

    #[Test]
    public function the_import_page_tells_staff_which_restored_members_got_a_new_pin(): void
    {
        [$gym, $owner] = $this->gymWithImport();
        $returning = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'returning@example.test',
            'pin_code' => User::encodePinForStorage('48213'),
        ]);
        $returning->delete();
        User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'holder@example.test',
            'pin_code' => User::encodePinForStorage('48213'),
        ]);

        $response = $this->actingAs($owner)->postJson(route('members.import'), [
            'csv_file' => UploadedFile::fake()->createWithContent('members.csv', $this->csv([
                ['email' => 'returning@example.test', 'first_name' => 'Back', 'surname' => 'Again'],
            ])),
        ])->assertOk();

        $this->assertSame([2], $response->json('results.new_pins'));
        $this->assertStringContainsString(
            'The member restored on row 2 has a new PIN, because another member now has their old one. Their profile shows the new PIN.',
            (string) $response->json('message'),
        );
    }

    #[Test]
    public function an_exported_row_whose_member_number_is_not_found_is_not_made_a_new_member(): void
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => MemberCsvService::REQUEST_ON_NEXT_SIGNON_TOKEN,
            'member_number' => '00123',
            'first_name' => 'Zero',
        ]);

        $results = $this->import($gym, [
            // Excel turned 00123 into 123.
            ['member_number' => '123', 'email' => MemberCsvService::REQUEST_ON_NEXT_SIGNON_TOKEN, 'first_name' => 'Zero', 'surname' => 'Lost'],
        ]);

        $this->assertSame(0, $results['created']);
        $this->assertSame(1, $results['failed']);
        $this->assertStringContainsString('member_number 123 was not found', $results['errors'][0]['error']);
        $this->assertSame(1, User::query()->where('gym_id', $gym->id)->where('role', 'member')->count());
        $this->assertSame('Zero', $member->fresh()->first_name);
    }

    #[Test]
    public function a_row_goes_to_the_member_it_names_when_several_share_an_email(): void
    {
        $gym = Gym::factory()->create();

        // Left, then joined again under the same email with a new number.
        $old = User::factory()->member()->create([
            'gym_id' => $gym->id, 'email' => 'rejoin@example.test', 'member_number' => 'OLD-1', 'first_name' => 'Old',
        ]);
        $old->delete();
        $current = User::factory()->member()->create([
            'gym_id' => $gym->id, 'email' => 'rejoin@example.test', 'member_number' => 'NEW-1', 'first_name' => 'Current',
        ]);

        // A parent and child on one address.
        $parent = User::factory()->member()->create([
            'gym_id' => $gym->id, 'email' => 'family@example.test', 'member_number' => 'FAM-1', 'first_name' => 'Parent',
        ]);
        $child = User::factory()->member()->create([
            'gym_id' => $gym->id, 'email' => 'family@example.test', 'member_number' => 'FAM-2', 'first_name' => 'Child',
        ]);

        // A number Excel stripped the zeros from, on the right email.
        $zeros = User::factory()->member()->create([
            'gym_id' => $gym->id, 'email' => 'zeros@example.test', 'member_number' => '000457', 'first_name' => 'Zeros',
        ]);

        $results = $this->import($gym, [
            ['email' => 'rejoin@example.test', 'first_name' => 'Rejoined', 'surname' => 'Member'],
            ['email' => 'family@example.test', 'member_number' => 'FAM-2', 'first_name' => 'Kid', 'surname' => 'Hill'],
            ['email' => 'zeros@example.test', 'member_number' => '457', 'first_name' => 'Kept', 'surname' => 'Number'],
        ]);

        $this->assertSame(0, $results['failed'], (string) json_encode($results['errors']));
        $this->assertSame(3, $results['updated']);
        $this->assertSame(0, $results['restored']);

        $this->assertSame('Rejoined', $current->fresh()->first_name);
        $this->assertTrue($old->fresh()->trashed());
        $this->assertSame('Old', $old->fresh()->first_name);
        $this->assertSame('Kid', $child->fresh()->first_name);
        $this->assertSame('Parent', $parent->fresh()->first_name);
        $this->assertSame('Kept', $zeros->fresh()->first_name);
        $this->assertSame('000457', $zeros->fresh()->member_number);
    }

    #[Test]
    public function an_edited_export_with_utf8_and_windows_1252_cells_keeps_both(): void
    {
        $gym = Gym::factory()->create();
        $existing = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'existing@example.test',
            'first_name' => 'José',
            'last_name' => 'Martínez',
            'city' => 'Málaga',
        ]);

        // The export starts with a byte order mark so Excel reads it as UTF-8.
        ob_start();
        (app(MemberCsvService::class)->exportMembersCallback((int) $gym->id))();
        $export = (string) ob_get_clean();
        $this->assertStringStartsWith(MemberCsvService::UTF8_BOM.'member_number,', $export);
        $this->assertStringContainsString("Jos\xC3\xA9", $export);

        ob_start();
        (app(MemberCsvService::class)->importTemplateCallback())();
        $this->assertStringStartsWith(MemberCsvService::UTF8_BOM.'member_number,', (string) ob_get_clean());

        // Untouched cells are still UTF-8 (é is C3 A9). What the owner typed
        // in Excel is Windows-1252 (ë is EB, ü is FC, ö is F6).
        $csv = MemberCsvService::UTF8_BOM."email,first_name,surname,city\r\n"
            ."existing@example.test,Jos\xC3\xA9,Mart\xC3\xADnez,M\xC3\xA1laga\r\n"
            ."jose@example.test,Jos\xC3\xA9,Garc\xC3\xADa,\r\n"
            ."zoe@example.test,Zo\xEB,Br\xFCck,K\xF6ln\r\n";

        $results = app(MemberCsvService::class)->importMembers(
            (int) $gym->id,
            UploadedFile::fake()->createWithContent('members.csv', $csv),
        );

        $this->assertSame(0, $results['failed'], (string) json_encode($results['errors']));
        $this->assertSame(1, $results['updated']);
        $this->assertSame(2, $results['created']);

        $existing->refresh();
        $this->assertSame('José', $existing->first_name);
        $this->assertSame('Martínez', $existing->last_name);
        $this->assertSame('Málaga', $existing->city);

        $jose = User::query()->where('email', 'jose@example.test')->firstOrFail();
        $this->assertSame('José', $jose->first_name);
        $this->assertSame('García', $jose->last_name);

        $zoe = User::query()->where('email', 'zoe@example.test')->firstOrFail();
        $this->assertSame('Zoë', $zoe->first_name);
        $this->assertSame('Brück', $zoe->last_name);
        $this->assertSame('Köln', $zoe->city);
    }

    #[Test]
    public function a_plan_named_by_name_prices_the_membership_like_a_plan_named_by_id(): void
    {
        $gym = Gym::factory()->create();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Standard',
            'price' => 30.00,
        ]);

        $results = $this->import($gym, [
            [
                'email' => 'by.name@example.test',
                'first_name' => 'By',
                'surname' => 'Name',
                'date_of_birth' => '15-01-1990',
                'membership_plan_name' => 'standard',
                'membership_start_date' => now()->startOfMonth()->format('d-m-Y'),
                'membership_end_date' => now()->addMonth()->format('d-m-Y'),
            ],
        ]);

        $this->assertSame(0, $results['failed'], (string) json_encode($results['errors']));
        $membership = User::query()->where('email', 'by.name@example.test')->firstOrFail()->activeMembership;
        $this->assertNotNull($membership);
        $this->assertSame($plan->id, (int) $membership->membership_plan_id);
        $this->assertEquals(30.00, (float) $membership->price_paid);
    }

    #[Test]
    public function importing_members_with_a_plan_sends_no_new_member_emails(): void
    {
        Notification::fake();
        Queue::fake();

        $package = GymPackage::query()->create([
            'code' => 'IMPORT-REACH',
            'name' => 'Import with Reach',
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['reach_enabled' => true, 'reach' => true],
        ]);
        $gym = Gym::factory()->create(['gym_package_id' => $package->id]);
        User::factory()->gymOwner()->create(['gym_id' => $gym->id, 'is_active' => true]);
        User::factory()->create(['gym_id' => $gym->id, 'role' => User::ROLE_GYM_MANAGER, 'is_active' => true]);
        MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Standard', 'price' => 30.00]);
        MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Staff', 'price' => 0]);

        $results = $this->import($gym, [
            ['email' => 'one@example.test', 'first_name' => 'One', 'surname' => 'Moved', 'date_of_birth' => '15-01-1990', 'membership_plan_name' => 'Standard'],
            ['email' => 'two@example.test', 'first_name' => 'Two', 'surname' => 'Moved', 'date_of_birth' => '15-01-1990', 'membership_plan_name' => 'Standard'],
            ['email' => 'three@example.test', 'first_name' => 'Three', 'surname' => 'Moved', 'date_of_birth' => '15-01-1990', 'membership_plan_name' => 'Staff'],
        ]);

        $this->assertSame(0, $results['failed'], (string) json_encode($results['errors']));
        $this->assertSame(3, Membership::query()->where('gym_id', $gym->id)->where('status', Membership::STATUS_ACTIVE)->count());

        // Members moved over from another system are not new sign-ups: no
        // email to the owner and manager for each row, and no welcome email.
        Notification::assertNothingSent();
        Queue::assertNotPushed(SendReachAutomationEmailJob::class);
    }

    #[Test]
    public function a_membership_sold_outside_an_import_still_tells_the_staff(): void
    {
        Notification::fake();

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id, 'is_active' => true]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'price' => 30.00]);

        app(MembershipService::class)->createMembership($member, $plan, [
            'payment_method' => 'cash',
            'paid_via_pos' => true,
        ]);

        Notification::assertSentTo($owner, NewMemberRegisteredNotification::class);
    }

    /**
     * A subscribed gym with member import switched on, and its owner.
     *
     * @return array{0:Gym,1:User}
     */
    private function gymWithImport(?int $maxMembers = null): array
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
            'limits' => $maxMembers === null ? [] : ['max_members' => $maxMembers],
        ]);
        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'settings' => ['features' => ['member_import_enabled' => true]],
        ]);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id, 'approved_at' => now(), 'is_active' => true]);

        return [$gym, $owner];
    }

    #[Test]
    public function a_member_number_taken_outside_the_gyms_members_fails_the_row_with_a_plain_reason(): void
    {
        $gym = Gym::factory()->create();
        $otherGym = Gym::factory()->create();

        // The number is unique across every gym on the server, and across
        // staff accounts too, so the import's own look-up (this gym's
        // members) does not find either of these.
        User::factory()->member()->create(['gym_id' => $otherGym->id, 'member_number' => '1001']);
        User::factory()->gymOwner()->create(['gym_id' => $gym->id, 'member_number' => 'M2']);

        $results = $this->import($gym, [
            ['member_number' => '1001', 'first_name' => 'Ann', 'surname' => 'One'],
            ['member_number' => 'm2', 'email' => 'bob@example.test', 'first_name' => 'Bob', 'surname' => 'Two'],
            ['member_number' => '1002', 'first_name' => 'Cat', 'surname' => 'Three'],
        ]);

        $this->assertSame(1, $results['created'], (string) json_encode($results['errors']));
        $this->assertSame(2, $results['failed']);
        $this->assertStringContainsString('member_number 1001 is already used at another gym or by a staff account', $results['errors'][0]['error']);
        $this->assertStringContainsString('Leave member_number blank to give this member a new number', $results['errors'][0]['error']);
        $this->assertStringContainsString('member_number m2 is already used', $results['errors'][1]['error']);
        $this->assertStringNotContainsString('SQLSTATE', (string) json_encode($results['errors']));
        $this->assertSame(1, User::query()->where('gym_id', $gym->id)->where('role', 'member')->count());
    }

    #[Test]
    public function a_row_the_database_refuses_does_not_show_staff_the_sql(): void
    {
        $gym = Gym::factory()->create();

        Log::spy();

        $results = $this->import($gym, [
            ['member_number' => 'LONG-1', 'first_name' => 'Too', 'surname' => 'Long', 'postcode' => str_repeat('A', 300), 'pin_code' => '48213'],
        ]);

        $this->assertSame(1, $results['failed']);
        $this->assertSame('This row could not be saved. Check its values and import it again. If it keeps failing, contact our support team', $results['errors'][0]['error']);
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context = []): bool => str_contains($message, 'Member import row refused by the database')
                && $context['row'] === 2
                && ! str_contains((string) $context['error'], 'insert into'),
        )->once();
    }

    #[Test]
    public function two_people_on_one_email_in_the_same_file_are_not_merged_into_one_member(): void
    {
        $gym = Gym::factory()->create();

        $results = $this->import($gym, [
            ['email' => 'parent@example.test', 'first_name' => 'Anna', 'surname' => 'Hill', 'pin_code' => '11111'],
            ['email' => 'Parent@example.test', 'first_name' => 'Ben', 'surname' => 'Hill', 'pin_code' => '22222'],
            // The same person twice is a repeated row, not a second person.
            ['email' => 'parent@example.test', 'first_name' => 'anna', 'surname' => 'HILL'],
        ]);

        $this->assertSame(1, $results['created'], (string) json_encode($results['errors']));
        $this->assertSame(1, $results['updated']);
        $this->assertSame(1, $results['failed']);
        $this->assertSame(3, $results['errors'][0]['row']);
        $this->assertStringContainsString('email is the same as row 2, which has a different name', $results['errors'][0]['error']);
        $this->assertStringContainsString('If they are two people, give this one their own email', $results['errors'][0]['error']);

        $members = User::query()->where('gym_id', $gym->id)->where('role', 'member')->get();
        $this->assertCount(1, $members);
        $this->assertSame('11111', $members[0]->revealed_pin);
    }

    #[Test]
    public function a_later_turn_still_sees_the_email_an_earlier_turn_used(): void
    {
        $gym = Gym::factory()->create();
        $rows = [
            ['email' => 'parent@example.test', 'first_name' => 'Anna', 'surname' => 'Hill'],
            ['email' => 'parent@example.test', 'first_name' => 'Ben', 'surname' => 'Hill'],
        ];
        $file = fn () => UploadedFile::fake()->createWithContent('members.csv', $this->csv($rows));

        $first = app(MemberCsvService::class)->importMembers((int) $gym->id, $file(), secondsToSpend: 0.0);
        $this->assertSame(1, $first['created'], (string) json_encode($first['errors']));
        $this->assertSame(1, $first['next_start']);

        $second = app(MemberCsvService::class)->importMembers((int) $gym->id, $file(), startAt: 1);

        $this->assertSame(0, $second['updated']);
        $this->assertSame(1, $second['failed']);
        $this->assertStringContainsString('email is the same as row 2', $second['errors'][0]['error']);
        $this->assertSame('Anna', User::query()->where('gym_id', $gym->id)->where('email', 'parent@example.test')->value('first_name'));
    }

    #[Test]
    public function rows_for_members_who_share_an_email_but_have_their_own_numbers_still_go_in(): void
    {
        $gym = Gym::factory()->create();

        $parent = User::factory()->member()->create([
            'gym_id' => $gym->id, 'email' => 'family@example.test', 'member_number' => 'FAM-1', 'first_name' => 'Parent',
        ]);
        $child = User::factory()->member()->create([
            'gym_id' => $gym->id, 'email' => 'family@example.test', 'member_number' => 'FAM-2', 'first_name' => 'Child',
        ]);

        $results = $this->import($gym, [
            ['email' => 'family@example.test', 'member_number' => 'FAM-1', 'first_name' => 'Mum', 'surname' => 'Hill'],
            ['email' => 'family@example.test', 'member_number' => 'FAM-2', 'first_name' => 'Kid', 'surname' => 'Hill'],
            // No number: it would land on whichever of the two is newer.
            ['email' => 'family@example.test', 'first_name' => 'Gran', 'surname' => 'Hill'],
        ]);

        $this->assertSame(2, $results['updated'], (string) json_encode($results['errors']));
        $this->assertSame(1, $results['failed']);
        $this->assertSame(4, $results['errors'][0]['row']);
        $this->assertSame('Mum', $parent->fresh()->first_name);
        $this->assertSame('Kid', $child->fresh()->first_name);
    }

    /**
     * @param  array<int,array<string,string>>  $rows
     */
    private function import(Gym $gym, array $rows): array
    {
        return app(MemberCsvService::class)->importMembers(
            (int) $gym->id,
            UploadedFile::fake()->createWithContent('members.csv', $this->csv($rows)),
        );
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
