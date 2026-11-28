<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\ClassSessionCancelledNotification;
use App\Notifications\MemberReactivationNotification;
use App\Notifications\MembershipExpiringSoon;
use App\Support\EmailConsent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MemberPortalProfileTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'admin',
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);
    }

    public function test_profile_payload_includes_overview_details_security_and_preferences(): void
    {
        $gym = $this->createGymWithPackage();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'name' => 'Amira Khan',
            'first_name' => 'Amira',
            'last_name' => 'Khan',
            'member_number' => 'IP-0042',
            'phone' => '07123456789',
            'date_of_birth' => '1992-08-12',
            'gender' => 'Female',
            'emergency_contact_name' => 'Ayesha Khan',
            'emergency_contact_relationship' => 'Spouse',
            'emergency_contact_phone' => '07711987654',
            'pin_code' => User::encodePinForStorage('24680'),
            'last_login_at' => now()->subHour(),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Iron Performance',
            'billing_period' => 'monthly',
            'billing_interval' => 1,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => now()->subMonths(3)->toDateString(),
            'end_date' => null,
            'next_billing_date' => now()->addWeeks(2)->toDateString(),
        ]);

        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'checked_in_at' => now()->subDay(),
        ]);

        Payment::factory()->forMembership($membership)->succeeded()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'amount' => 49,
            'processed_at' => now()->subDays(2),
        ]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/profile');

        $response->assertOk();
        $response->assertSee('id="member-profile-root"', false);

        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-profile-props');

        $this->assertSame('profile', $payload['nav']['active']);

        $this->assertSame('Amira Khan', $payload['overview']['name']);
        $this->assertTrue($payload['overview']['status']['ok']);
        $overviewRows = collect($payload['overview']['rows'])->keyBy('key');
        $this->assertSame('IP-0042', $overviewRows['member_id']['value']);
        $this->assertSame($member->email, $overviewRows['email']['value']);
        $this->assertSame('Flex Fitness', $overviewRows['gym']['value']);

        $this->assertSame('Amira', $payload['details']['fields']['first_name']);
        $this->assertSame('1992-08-12', $payload['details']['fields']['date_of_birth']);
        $this->assertSame('Female', $payload['details']['fields']['gender']);

        $this->assertSame('Iron Performance', $payload['membership']['plan_name']);
        $this->assertTrue($payload['membership']['active']);

        $this->assertSame('Ayesha Khan', $payload['contact']['fields']['emergency_contact_name']);
        $this->assertSame('Spouse', $payload['contact']['fields']['emergency_contact_relationship']);

        $this->assertTrue($payload['security']['pin']['is_set']);
        $this->assertSame('24680', $payload['security']['pin']['value']);
        $this->assertFalse($payload['security']['two_factor']['enabled']);
        $this->assertNotSame('', $payload['security']['last_login']['value']);

        $this->assertNotEmpty($payload['activity']['items']);

        $toggles = collect($payload['preferences']['toggles'])->keyBy('key');
        $this->assertTrue($toggles['email_notifications']['on']);
        $this->assertFalse($toggles['sms_alerts']['on']);
        $this->assertFalse($toggles['marketing_updates']['on']);
    }

    public function test_member_can_update_personal_details(): void
    {
        $member = $this->createMember();

        $response = $this->actingAs($member)->putJson('https://flexfitness.gyms.software/member/profile/details', [
            'first_name' => 'Saqib',
            'last_name' => 'Khan',
            'date_of_birth' => '1992-08-12',
            'gender' => 'Male',
            'address_line_1' => '123 Fitness Way',
            'address_line_2' => null,
            'city' => 'London',
            'county' => null,
            'postcode' => 'SW1A 1AA',
            'country' => 'United Kingdom',
        ]);

        $response->assertOk();
        $response->assertJsonPath('payload.details.fields.first_name', 'Saqib');

        $member->refresh();
        $this->assertSame('Saqib', $member->first_name);
        $this->assertSame('Saqib Khan', $member->name);
        $this->assertSame('1992-08-12', $member->date_of_birth?->format('Y-m-d'));
        $this->assertSame('Male', $member->gender);
        $this->assertSame('123 Fitness Way', $member->address_line_1);
        $this->assertSame('SW1A 1AA', $member->postcode);
    }

    public function test_member_can_save_details_when_support_stored_their_gender_in_lowercase(): void
    {
        // The platform admin user editor stores "male"/"female"/"other"; this
        // page only knows "Male" and "Female".
        $member = $this->createMember();
        $member->forceFill(['gender' => 'male'])->save();

        $shown = $this->shownProfileGender($member);
        $this->assertSame('Male', $shown);

        $this->actingAs($member)->putJson('https://flexfitness.gyms.software/member/profile/details', [
            'first_name' => 'Saqib',
            'last_name' => 'Khan',
            'gender' => $shown,
            'city' => 'London',
        ])->assertOk();

        $member->refresh();
        $this->assertSame('London', $member->city);
        $this->assertSame('Male', $member->gender);
    }

    public function test_saving_details_keeps_a_gender_the_page_has_no_option_for(): void
    {
        $member = $this->createMember();
        $member->forceFill(['gender' => 'other'])->save();

        $shown = $this->shownProfileGender($member);
        $this->assertNull($shown);

        $this->actingAs($member)->putJson('https://flexfitness.gyms.software/member/profile/details', [
            'first_name' => 'Saqib',
            'last_name' => 'Khan',
            'gender' => $shown,
            'city' => 'London',
        ])->assertOk();

        $member->refresh();
        $this->assertSame('London', $member->city);
        $this->assertSame('other', $member->gender);
    }

    public function test_member_can_still_clear_their_gender(): void
    {
        $member = $this->createMember();
        $member->forceFill(['gender' => 'Female'])->save();

        $this->actingAs($member)->putJson('https://flexfitness.gyms.software/member/profile/details', [
            'first_name' => 'Saqib',
            'last_name' => 'Khan',
            'gender' => null,
        ])->assertOk();

        $this->assertNull($member->refresh()->gender);
    }

    public function test_personal_details_validation_rejects_bad_input(): void
    {
        $member = $this->createMember();

        $response = $this->actingAs($member)->putJson('https://flexfitness.gyms.software/member/profile/details', [
            'first_name' => '',
            'last_name' => 'Khan',
            'date_of_birth' => now()->addYear()->toDateString(),
            'gender' => 'Other',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['first_name', 'date_of_birth', 'gender']);
    }

    public function test_member_can_update_contact_and_emergency_details(): void
    {
        $member = $this->createMember();

        $response = $this->actingAs($member)->putJson('https://flexfitness.gyms.software/member/profile/contact', [
            'phone' => '07123456789',
            'emergency_contact_name' => 'Ayesha Khan',
            'emergency_contact_relationship' => 'Spouse',
            'emergency_contact_phone' => '07711987654',
        ]);

        $response->assertOk();
        $response->assertJsonPath('payload.contact.fields.emergency_contact_name', 'Ayesha Khan');

        $member->refresh();
        $this->assertSame('07123456789', $member->phone);
        $this->assertSame('Ayesha Khan', $member->emergency_contact_name);
        $this->assertSame('Spouse', $member->emergency_contact_relationship);
    }

    public function test_member_can_update_communication_preferences(): void
    {
        $member = $this->createMember();

        $response = $this->actingAs($member)->putJson('https://flexfitness.gyms.software/member/profile/preferences', [
            'email_notifications' => true,
            'sms_alerts' => true,
            'marketing_updates' => true,
        ]);

        $response->assertOk();

        $member->refresh();
        $this->assertTrue((bool) data_get($member->notification_preferences, 'transactional_opt_in'));
        $this->assertTrue((bool) data_get($member->notification_preferences, 'marketing_opt_in'));
        $this->assertSame('member_portal_profile', data_get($member->notification_preferences, 'email_consent_source'));
        $this->assertNotNull($member->sms_consent_given_at);
        $this->assertNull($member->sms_opted_out_at);

        $optOut = $this->actingAs($member)->putJson('https://flexfitness.gyms.software/member/profile/preferences', [
            'email_notifications' => true,
            'sms_alerts' => false,
            'marketing_updates' => false,
        ]);

        $optOut->assertOk();

        $member->refresh();
        $this->assertFalse((bool) data_get($member->notification_preferences, 'marketing_opt_in'));
        $this->assertNotNull($member->sms_opted_out_at);
    }

    public function test_member_can_update_preferred_language(): void
    {
        config(['localization.supported_locales' => ['en', 'de']]);

        $member = $this->createMember();

        $response = $this->actingAs($member)->putJson('https://flexfitness.gyms.software/member/profile/preferences', [
            'email_notifications' => true,
            'sms_alerts' => false,
            'marketing_updates' => false,
            'preferred_language' => 'de',
        ]);

        $response->assertOk();

        $this->assertSame('de', $member->refresh()->preferred_language);
    }

    public function test_member_can_upload_profile_photo(): void
    {
        Storage::fake('public');

        $member = $this->createMember();

        // A real 1x1 PNG so the "image" validation rule passes without the GD extension.
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        $response = $this->actingAs($member)->post('https://flexfitness.gyms.software/member/profile/photo', [
            'photo' => UploadedFile::fake()->createWithContent('me.png', $png),
        ], ['Accept' => 'application/json']);

        $response->assertOk();

        $member->refresh();
        $this->assertNotNull($member->avatar_path);
        Storage::disk('public')->assertExists($member->avatar_path);
    }

    /**
     * A photo taken at the kiosk or added by staff sits on the private disk.
     * The profile used to link it through the staff route, which sends
     * members away, so the member saw a broken picture.
     */
    public function test_a_kiosk_or_staff_photo_shows_on_the_profile_through_the_members_own_route(): void
    {
        Storage::fake('local');

        $member = $this->createMember();
        $photo = "member-photos/{$member->gym_id}/kiosk.jpg";
        Storage::disk('local')->put($photo, 'kiosk-photo-bytes');
        $member->forceFill(['photo_path' => $photo, 'avatar_path' => null])->save();

        $payload = $this->decodeJsonIslandProps(
            $this->actingAs($member)->get('https://flexfitness.gyms.software/member/profile')->assertOk()->getContent(),
            'member-profile-props'
        );

        $url = (string) $payload['overview']['photo_url'];
        $this->assertStringStartsWith('/member/profile/photo', $url);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software'.$url);
        $response->assertOk();
        $this->assertSame('kiosk-photo-bytes', $response->streamedContent());
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));

        // A path outside the gym's own member photo folder is never served,
        // and the profile then shows the member's initials instead.
        $otherGymsFile = 'member-photos/'.((int) $member->gym_id + 1).'/someone.jpg';
        Storage::disk('local')->put($otherGymsFile, 'another-gym');
        $member->forceFill(['photo_path' => $otherGymsFile])->save();

        $this->actingAs($member)->get('https://flexfitness.gyms.software/member/profile/photo')->assertNotFound();
        $payload = $this->decodeJsonIslandProps(
            $this->actingAs($member)->get('https://flexfitness.gyms.software/member/profile')->assertOk()->getContent(),
            'member-profile-props'
        );
        $this->assertNull($payload['overview']['photo_url']);
    }

    public function test_replacing_the_profile_photo_takes_the_old_one_off_the_public_disk(): void
    {
        Storage::fake('public');

        $member = $this->createMember();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        $this->actingAs($member)->post('https://flexfitness.gyms.software/member/profile/photo', [
            'photo' => UploadedFile::fake()->createWithContent('first.png', $png),
        ], ['Accept' => 'application/json'])->assertOk();
        $first = $member->refresh()->avatar_path;

        $this->actingAs($member)->post('https://flexfitness.gyms.software/member/profile/photo', [
            'photo' => UploadedFile::fake()->createWithContent('second.png', $png),
        ], ['Accept' => 'application/json'])->assertOk();
        $second = $member->refresh()->avatar_path;

        // Anyone with the old link could still download the replaced face.
        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);
    }

    public function test_a_photo_over_the_size_limit_is_refused_in_plain_words(): void
    {
        Storage::fake('public');

        $member = $this->createMember();
        // A real PNG padded past 2 MB, like a normal phone camera photo.
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==')
            . str_repeat("\0", 2100 * 1024);

        $response = $this->actingAs($member)->post('https://flexfitness.gyms.software/member/profile/photo', [
            'photo' => UploadedFile::fake()->createWithContent('big.png', $png),
        ], ['Accept' => 'application/json']);

        $response->assertStatus(422);
        $response->assertJsonPath('errors.photo.0', __('member_portal.profile.photo_too_large'));
        $this->assertNull($member->refresh()->avatar_path);

        // The page checks the size itself before uploading.
        $payload = $this->decodeJsonIslandProps(
            $this->actingAs($member)->get('https://flexfitness.gyms.software/member/profile')->getContent(),
            'member-profile-props'
        );
        $this->assertSame(2048, $payload['overview']['photo']['max_kb']);
        $this->assertSame(__('member_portal.profile.photo_too_large'), $payload['overview']['photo']['too_large']);
    }

    public function test_switching_off_email_notifications_stops_optional_emails_but_not_payment_ones(): void
    {
        $member = $this->createMember();

        $this->actingAs($member)->putJson('https://flexfitness.gyms.software/member/profile/preferences', [
            'email_notifications' => false,
            'sms_alerts' => false,
            'marketing_updates' => false,
        ])->assertOk();

        $member->refresh();
        $this->assertTrue(EmailConsent::memberTurnedOffOptionalEmails($member));
        $this->assertSame(['database'], (new ClassSessionCancelledNotification(new ClassSchedule(), 'Coach is ill'))->via($member));
        $this->assertSame(['database'], (new MemberReactivationNotification(new Membership()))->via($member));
        // Missing a membership email can cost the member their access.
        $this->assertContains('mail', (new MembershipExpiringSoon(new Membership()))->via($member));

        $payload = $this->decodeJsonIslandProps(
            $this->actingAs($member)->get('https://flexfitness.gyms.software/member/profile')->getContent(),
            'member-profile-props'
        );
        $toggles = collect($payload['preferences']['toggles'])->keyBy('key');
        $this->assertFalse($toggles['email_notifications']['on']);

        $this->actingAs($member)->putJson('https://flexfitness.gyms.software/member/profile/preferences', [
            'email_notifications' => true,
            'sms_alerts' => false,
            'marketing_updates' => false,
        ])->assertOk();

        $this->assertSame(['mail', 'database'], (new ClassSessionCancelledNotification(new ClassSchedule(), 'Coach is ill'))->via($member->refresh()));
    }

    public function test_a_sign_up_box_left_unticked_is_not_an_email_opt_out(): void
    {
        $member = $this->createMember();
        $member->update(['notification_preferences' => [
            'transactional_opt_in' => false,
            'email_consent_source' => 'kiosk_guest_check_in',
        ]]);

        $this->assertFalse(EmailConsent::memberTurnedOffOptionalEmails($member->refresh()));
        $this->assertSame(['mail', 'database'], (new ClassSessionCancelledNotification(new ClassSchedule(), 'Coach is ill'))->via($member));

        // Switched off in the portal before the marker existed.
        $member->update(['notification_preferences' => [
            'transactional_opt_in' => false,
            'email_consent_source' => 'member_portal_profile',
        ]]);
        $this->assertTrue(EmailConsent::memberTurnedOffOptionalEmails($member->refresh()));
    }

    public function test_member_portal_pages_are_never_kept_in_the_browser_cache(): void
    {
        $member = $this->createMember();

        // The profile page carries the member's door PIN; Back after logging
        // out must not show it again.
        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/profile');

        $response->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_profile_payload_flags_a_required_password_change(): void
    {
        $member = $this->createMember();
        $member->update(['must_change_password' => true]);

        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/profile');

        $response->assertOk();
        $payload = $this->decodeJsonIslandProps($response->getContent(), 'member-profile-props');

        $this->assertTrue($payload['security']['password']['required']);
        $this->assertNotSame('', $payload['security']['password']['notice']);
    }

    public function test_member_can_change_password_without_current_password(): void
    {
        $member = $this->createMember();
        $member->update([
            'password' => Hash::make('OldPassword99!'),
            'must_change_password' => true,
        ]);

        $mismatched = $this->actingAs($member)->putJson('https://flexfitness.gyms.software/member/profile/password', [
            'password' => 'NewPassword99!',
            'password_confirmation' => 'SomethingElse99!',
        ]);

        $mismatched->assertStatus(422);
        $mismatched->assertJsonValidationErrors(['password']);

        $response = $this->actingAs($member)->putJson('https://flexfitness.gyms.software/member/profile/password', [
            'password' => 'NewPassword99!',
            'password_confirmation' => 'NewPassword99!',
        ]);

        $response->assertOk();

        $member->refresh();
        $this->assertTrue(Hash::check('NewPassword99!', $member->getAttributes()['password']));
        $this->assertFalse((bool) $member->must_change_password);
    }

    public function test_staff_cannot_access_member_profile_endpoints(): void
    {
        $gym = $this->createGymWithPackage();
        $staff = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_staff',
            'approved_at' => now(),
        ]);

        // The member.portal middleware turns non-members away with a redirect.
        $this->actingAs($staff)
            ->put('https://flexfitness.gyms.software/member/profile/details', [
                'first_name' => 'Nope',
                'last_name' => 'Nope',
            ])
            ->assertRedirect();

        $this->assertNotSame('Nope', $staff->refresh()->first_name);
    }

    private function createMember(): User
    {
        $gym = $this->createGymWithPackage();

        return User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
    }

    private function shownProfileGender(User $member): ?string
    {
        $response = $this->actingAs($member)->get('https://flexfitness.gyms.software/member/profile');
        $response->assertOk();

        return $this->decodeJsonIslandProps($response->getContent(), 'member-profile-props')['details']['fields']['gender'];
    }

    private function createGymWithPackage(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(fake()->unique()->bothify('????##')),
            'name' => 'Member Portal Package',
            'description' => 'Test package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => ['classes_enabled' => false],
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'is_active' => true,
        ]);
    }

    private function decodeJsonIslandProps(string $html, string $scriptId): array
    {
        $pattern = '/<script[^>]*\bid="' . preg_quote($scriptId, '/') . '"[^>]*>(.*?)<\/script>/s';

        $this->assertMatchesRegularExpression(
            $pattern,
            $html,
            "JSON island script tag #{$scriptId} not found in response."
        );

        preg_match($pattern, $html, $matches);

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
