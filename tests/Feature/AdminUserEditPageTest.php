<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\User;
use App\Models\UserDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminUserEditPageTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->softwareAdmin()->create(['gym_id' => null]);
    }

    #[Test]
    public function edit_page_bootstraps_react_payload(): void
    {
        $admin = $this->admin();
        $gym = Gym::factory()->create();
        $user = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'first_name' => 'Wajid',
            'last_name' => 'Akhtar',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.users.edit', $user));

        $response->assertOk();
        $response->assertSee('admin-user-edit-root', false);
        $response->assertSee('admin-user-edit-props', false);

        $payload = $response->viewData('adminUserEditPayload');
        $this->assertSame('Wajid Akhtar', $payload['user']['name']);
        $this->assertSame((string) $gym->id, $payload['form']['gym_id']);
        $this->assertArrayHasKey('stats', $payload);
        $this->assertArrayHasKey('security', $payload);
        $this->assertArrayHasKey('activity', $payload);
        $this->assertSame(route('admin.users.update', $user, false), $payload['urls']['update']);
    }

    #[Test]
    public function json_update_saves_extended_profile_fields(): void
    {
        $admin = $this->admin();
        $gym = Gym::factory()->create();
        $user = User::factory()->member()->create(['gym_id' => $gym->id]);

        $response = $this->actingAs($admin)->putJson(route('admin.users.update', $user), [
            'name' => 'Updated Member',
            'first_name' => 'Updated',
            'last_name' => 'Member',
            'email' => $user->email,
            'role' => 'member',
            'gym_id' => $gym->id,
            'phone' => '+44 7700 900123',
            'gender' => 'male',
            'city' => 'London',
            'emergency_contact_name' => 'Zara Akhtar',
            'emergency_contact_relationship' => 'Sister',
            'preferred_contact_method' => 'sms',
            'notes' => 'VIP member - corporate plan.',
            'is_active' => true,
            'sms_consent' => true,
        ]);

        $response->assertOk();
        $response->assertJson(['success' => true]);

        $user->refresh();
        $this->assertSame('Updated Member', $user->name);
        $this->assertSame('+44 7700 900123', $user->phone);
        $this->assertSame('London', $user->city);
        $this->assertSame('Zara Akhtar', $user->emergency_contact_name);
        $this->assertSame('Sister', $user->emergency_contact_relationship);
        $this->assertSame('VIP member - corporate plan.', $user->notes);
        $this->assertNotNull($user->sms_consent_given_at);
        $this->assertNull($user->sms_opted_out_at);
        $this->assertSame('sms', $user->notification_preferences['preferred_contact_method'] ?? null);
        // Stored the way the gym's own member form spells it.
        $this->assertSame('Male', $user->gender);
    }

    #[Test]
    public function saving_a_member_keeps_the_gender_spelling_the_gym_forms_accept(): void
    {
        $admin = $this->admin();
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'gender' => 'Female']);

        $payload = $this->actingAs($admin)->get(route('admin.users.edit', $member))
            ->assertOk()
            ->viewData('adminUserEditPayload');

        $this->assertSame('Female', $payload['form']['gender']);
        $this->assertSame(['', 'Male', 'Female'], array_column($payload['options']['genders'], 'value'));

        $this->actingAs($admin)->putJson(route('admin.users.update', $member), [
            'name' => $member->name,
            'email' => $member->email,
            'role' => 'member',
            'gym_id' => $gym->id,
            'phone' => '+44 7700 900456',
            'gender' => $payload['form']['gender'],
        ])->assertOk();

        $this->assertSame('Female', $member->fresh()->gender);
    }

    #[Test]
    public function a_gender_saved_lowercase_earlier_is_shown_and_saved_in_the_gym_spelling(): void
    {
        $admin = $this->admin();
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'gender' => 'male']);

        $form = $this->actingAs($admin)->get(route('admin.users.edit', $member))
            ->assertOk()
            ->viewData('adminUserEditPayload')['form'];

        $this->assertSame('Male', $form['gender']);

        $this->actingAs($admin)->putJson(route('admin.users.update', $member), [
            'name' => $member->name,
            'email' => $member->email,
            'role' => 'member',
            'gym_id' => $gym->id,
            'gender' => $form['gender'],
        ])->assertOk();

        $this->assertSame('Male', $member->fresh()->gender);
    }

    #[Test]
    public function a_software_admin_cannot_remove_their_own_admin_role(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin)->putJson(route('admin.users.update', $admin), [
            'name' => $admin->name,
            'email' => $admin->email,
            'role' => User::ROLE_GYM_OWNER,
            'gym_id' => Gym::factory()->create()->id,
            'is_active' => true,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['role']);
        $this->assertSame(User::ROLE_SOFTWARE_ADMIN, $admin->fresh()->role);
    }

    #[Test]
    public function a_software_admin_cannot_deactivate_their_own_account(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin)->putJson(route('admin.users.update', $admin), [
            'name' => $admin->name,
            'email' => $admin->email,
            'role' => User::ROLE_SOFTWARE_ADMIN,
            'is_active' => false,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['is_active']);
        $this->assertTrue((bool) $admin->fresh()->is_active);
    }

    #[Test]
    public function a_software_admin_can_still_change_another_admins_role_and_status(): void
    {
        $admin = $this->admin();
        $other = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create();

        $this->actingAs($admin)->putJson(route('admin.users.update', $other), [
            'name' => $other->name,
            'email' => $other->email,
            'role' => User::ROLE_GYM_OWNER,
            'gym_id' => $gym->id,
            'is_active' => false,
        ])->assertOk();

        $other->refresh();
        $this->assertSame(User::ROLE_GYM_OWNER, $other->role);
        $this->assertFalse((bool) $other->is_active);
    }

    #[Test]
    public function json_update_returns_validation_errors(): void
    {
        $admin = $this->admin();
        $user = User::factory()->member()->create();

        $response = $this->actingAs($admin)->putJson(route('admin.users.update', $user), [
            'name' => '',
            'email' => 'not-an-email',
            'role' => 'member',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['name', 'email']);
    }

    #[Test]
    public function documents_can_be_uploaded_downloaded_and_deleted(): void
    {
        Storage::fake('local');

        $admin = $this->admin();
        $user = User::factory()->member()->create();

        $upload = $this->actingAs($admin)->post(route('admin.users.documents.store', $user), [
            'document' => UploadedFile::fake()->create('waiver.pdf', 120, 'application/pdf'),
            'name' => 'Waiver Form',
            'type' => 'waiver',
        ], ['Accept' => 'application/json']);

        $upload->assertOk();
        $upload->assertJson(['success' => true]);
        $documentId = $upload->json('document.id');

        $document = UserDocument::query()->findOrFail($documentId);
        $this->assertSame('Waiver Form', $document->name);
        $this->assertSame('waiver', $document->type);
        Storage::disk('local')->assertExists($document->path);

        $download = $this->actingAs($admin)->get(route('admin.users.documents.download', [$user, $document]));
        $download->assertOk();
        $download->assertDownload('Waiver Form.pdf');

        $payload = $this->actingAs($admin)->get(route('admin.users.edit', $user))->viewData('adminUserEditPayload');
        $this->assertCount(1, $payload['documents']['items']);
        $this->assertSame('Waiver', $payload['documents']['items'][0]['typeLabel']);

        $delete = $this->actingAs($admin)->deleteJson(route('admin.users.documents.destroy', [$user, $document]));
        $delete->assertOk();
        $this->assertDatabaseMissing('user_documents', ['id' => $document->id]);
        Storage::disk('local')->assertMissing($document->path);
    }

    #[Test]
    public function document_download_is_scoped_to_the_route_user(): void
    {
        Storage::fake('local');

        $admin = $this->admin();
        $owner = User::factory()->member()->create();
        $otherUser = User::factory()->member()->create();

        $path = UploadedFile::fake()->create('id.pdf', 10, 'application/pdf')
            ->store('user-documents/' . $owner->id, 'local');
        $document = UserDocument::query()->create([
            'user_id' => $owner->id,
            'name' => 'ID Proof',
            'type' => 'identity',
            'path' => $path,
            'size_bytes' => 10240,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.users.documents.download', [$otherUser, $document]))
            ->assertNotFound();
    }
}
