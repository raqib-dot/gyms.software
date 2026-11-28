<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The admin user edit form posts every field on every save. Saving it without
 * touching anything must not rewrite consent records, the verification date
 * or the member's address.
 */
class AdminUserEditUnchangedSaveTest extends TestCase
{
    use RefreshDatabase;

    public function test_saving_the_form_unchanged_leaves_the_member_row_alone(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email_verified_at' => '2026-08-02 10:52:05',
            'sms_consent_given_at' => null,
            'sms_opted_out_at' => null,
            'country' => null,
            'notification_preferences' => null,
        ]);

        Carbon::setTestNow('2026-09-26 15:40:00');

        $this->actingAs($admin)
            ->putJson(route('admin.users.update', $member), $this->formPayload($admin, $member))
            ->assertOk()
            ->assertJson(['success' => true]);

        $member->refresh();
        $this->assertSame('2026-08-02 10:52:05', $member->email_verified_at?->format('Y-m-d H:i:s'));
        $this->assertNull($member->sms_consent_given_at);
        $this->assertNull($member->sms_opted_out_at);
        $this->assertNull($member->country);
        $this->assertNull($member->notification_preferences);
    }

    public function test_saving_unchanged_keeps_the_existing_consent_record(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $member = User::factory()->member()->create([
            'gym_id' => Gym::factory()->create()->id,
            'country' => 'Ireland',
            'notification_preferences' => [
                'transactional_opt_in' => true,
                'marketing_opt_in' => true,
                'push_opt_in' => true,
                'preferred_contact_method' => 'sms',
                'email_consent_source' => 'member_signup',
                'email_consent_collected_at' => '2026-01-01T00:00:00.000000Z',
            ],
            'sms_consent_given_at' => '2026-01-01 00:00:00',
            'sms_opted_out_at' => null,
        ]);

        $this->actingAs($admin)
            ->putJson(route('admin.users.update', $member), $this->formPayload($admin, $member))
            ->assertOk();

        $member->refresh();
        $this->assertSame('Ireland', $member->country);
        $this->assertSame('member_signup', $member->notification_preferences['email_consent_source']);
        $this->assertSame('2026-01-01T00:00:00.000000Z', $member->notification_preferences['email_consent_collected_at']);
        $this->assertSame('2026-01-01 00:00:00', $member->sms_consent_given_at?->format('Y-m-d H:i:s'));
        $this->assertNull($member->sms_opted_out_at);
    }

    public function test_real_changes_on_the_form_are_still_saved(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $consented = User::factory()->member()->create([
            'gym_id' => Gym::factory()->create()->id,
            'email_verified_at' => null,
            'sms_consent_given_at' => '2026-01-01 00:00:00',
            'sms_opted_out_at' => null,
            'notification_preferences' => null,
        ]);

        $payload = $this->formPayload($admin, $consented);
        $payload['sms_consent'] = false;
        $payload['marketing_consent'] = true;
        $payload['push_consent'] = true;
        $payload['country'] = 'United Kingdom';
        $payload['email_verified'] = true;

        $this->actingAs($admin)
            ->putJson(route('admin.users.update', $consented), $payload)
            ->assertOk();

        $consented->refresh();
        $this->assertNotNull($consented->sms_opted_out_at, 'Unticking SMS for a consented member records the opt-out.');
        $this->assertNotNull($consented->email_verified_at, 'Ticking verified on an unverified member verifies them.');
        $this->assertSame('United Kingdom', $consented->country);
        $this->assertTrue($consented->notification_preferences['marketing_opt_in']);
        $this->assertSame('admin_user_update', $consented->notification_preferences['email_consent_source']);
        $this->assertTrue($consented->notification_preferences['push_opt_in']);

        $payload = $this->formPayload($admin, $consented);
        $payload['sms_consent'] = true;

        $this->actingAs($admin)
            ->putJson(route('admin.users.update', $consented), $payload)
            ->assertOk();

        $consented->refresh();
        $this->assertNotNull($consented->sms_consent_given_at);
        $this->assertNull($consented->sms_opted_out_at);
    }

    public function test_edit_form_does_not_prefill_a_country_the_member_never_gave(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $member = User::factory()->member()->create(['gym_id' => Gym::factory()->create()->id, 'country' => null]);

        $payload = $this->actingAs($admin)->get(route('admin.users.edit', $member))
            ->assertOk()
            ->viewData('adminUserEditPayload');

        $this->assertSame('', $payload['form']['country']);
    }

    /**
     * The body resources/js/admin-user-edit/index.jsx toBackendPayload sends
     * when the admin opens the page and presses save.
     *
     * @return array<string, mixed>
     */
    private function formPayload(User $admin, User $user): array
    {
        $form = $this->actingAs($admin)->get(route('admin.users.edit', $user))
            ->assertOk()
            ->viewData('adminUserEditPayload')['form'];

        $orNull = static fn ($value) => trim((string) $value) === '' ? null : trim((string) $value);

        $data = [
            'name' => trim($form['name']),
            'first_name' => $orNull($form['first_name']),
            'last_name' => $orNull($form['last_name']),
            'email' => trim($form['email']),
            'phone' => $orNull($form['phone']),
            'date_of_birth' => $orNull($form['date_of_birth']),
            'gender' => $orNull($form['gender']),
            'role' => $form['role'],
            'gym_id' => $orNull($form['gym_id']),
            'trainer_id' => $orNull($form['trainer_id']),
            'address_line_1' => $orNull($form['address_line_1']),
            'address_line_2' => $orNull($form['address_line_2']),
            'city' => $orNull($form['city']),
            'postcode' => $orNull($form['postcode']),
            'country' => $orNull($form['country']),
            'emergency_contact_name' => $orNull($form['emergency_contact_name']),
            'emergency_contact_phone' => $orNull($form['emergency_contact_phone']),
            'emergency_contact_relationship' => $orNull($form['emergency_contact_relationship']),
            'preferred_contact_method' => $form['preferred_contact_method'] ?: 'email',
            'marketing_consent' => (bool) $form['marketing_consent'],
            'sms_consent' => (bool) $form['sms_consent'],
            'push_consent' => (bool) $form['push_consent'],
            'is_active' => (bool) $form['is_active'],
            'two_factor_enabled' => false,
            'notes' => $orNull($form['notes']),
        ];

        if ($form['transactional_consent']) {
            $data['transactional_consent'] = true;
        }

        if ($form['email_verified']) {
            $data['email_verified'] = true;
        }

        return $data;
    }
}
