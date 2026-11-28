<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\GymNetwork;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AnonymousFeedbackTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0:string,1:string}
     */
    private function makeKioskAuth(Gym $gym, string $type = KioskLink::TYPE_CHECK_OUT): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-feedback-' . strtolower(Str::random(8)),
            'name' => 'Feedback Kiosk Package',
            'description' => 'Feedback Kiosk Package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_qr_code' => true,
                'fingerprint' => false,
            ],
            'limits' => [
                'kiosk_licenses' => 1,
            ],
        ]);

        $gym->update([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
            ],
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => $type,
        ]);

        $secret = $link->secret();
        $this->assertNotEmpty($secret);

        return [$link->token(), (string) $secret];
    }

    #[Test]
    public function anonymous_feedback_can_be_submitted_from_kiosk(): void
    {
        $gym = Gym::factory()->create();
        [$token, $secret] = $this->makeKioskAuth($gym);

        $response = $this->postJson("/api/kiosk/{$token}/feedback", [
            'anonymous' => true,
            'category' => 'facilities',
            'rating' => 3,
            'comment' => 'Facilities could be cleaner.',
        ], ['X-Kiosk-Secret' => $secret]);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
                'message' => 'Thank you for your feedback!',
            ]);

        $this->assertDatabaseHas('feedback', [
            'gym_id' => $gym->id,
            'user_id' => null,
            'type' => 'general',
            'category' => 'facilities',
            'rating' => 3,
            'message' => 'Facilities could be cleaner.',
            'is_anonymous' => 1,
        ]);
    }

    #[Test]
    public function member_can_submit_anonymous_feedback_from_kiosk(): void
    {
        $gym = Gym::factory()->create();
        [$token, $secret] = $this->makeKioskAuth($gym);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $response = $this->postJson("/api/kiosk/{$token}/feedback", [
            'anonymous' => true,
            'member_id' => $member->id,
            'category' => 'staff',
            'rating' => 5,
            'comment' => 'Staff is very helpful!',
        ], ['X-Kiosk-Secret' => $secret]);

        $response->assertStatus(201);

        $this->assertDatabaseHas('feedback', [
            'gym_id' => $gym->id,
            'user_id' => null, // Anonymous even if member_id provided
            'type' => 'general',
            'category' => 'staff',
            'rating' => 5,
            'is_anonymous' => 1,
        ]);
    }

    #[Test]
    public function member_can_submit_identified_feedback_from_kiosk(): void
    {
        $gym = Gym::factory()->create();
        [$token, $secret] = $this->makeKioskAuth($gym);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $response = $this->postJson("/api/kiosk/{$token}/feedback", [
            'anonymous' => false,
            'member_id' => $member->id,
            'category' => 'classes',
            'rating' => 4,
            'comment' => 'Classes are great!',
        ], ['X-Kiosk-Secret' => $secret]);

        $response->assertStatus(201);

        $this->assertDatabaseHas('feedback', [
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'type' => 'general',
            'category' => 'classes',
            'rating' => 4,
            'is_anonymous' => 0,
        ]);
    }

    #[Test]
    public function identified_feedback_rejects_member_ids_from_other_gyms(): void
    {
        $gym = Gym::factory()->create();
        [$token, $secret] = $this->makeKioskAuth($gym);

        $otherGym = Gym::factory()->create();
        $otherMember = User::factory()->create([
            'gym_id' => $otherGym->id,
            'role' => 'member',
        ]);

        $response = $this->postJson("/api/kiosk/{$token}/feedback", [
            'anonymous' => false,
            'member_id' => $otherMember->id,
            'category' => 'classes',
            'rating' => 4,
        ], ['X-Kiosk-Secret' => $secret]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['member_id']);
    }

    #[Test]
    public function identified_feedback_accepts_a_member_from_a_linked_gym(): void
    {
        // The sign-out kiosk finds members across the gym network, so a
        // member of a linked gym who signed out here can send it with their name.
        $network = GymNetwork::query()->create(['name' => null, 'share_dataset' => false, 'gym_package_id' => null]);
        $gym = Gym::factory()->create(['gym_network_id' => $network->id]);
        [$token, $secret] = $this->makeKioskAuth($gym);

        $homeGym = Gym::factory()->create(['gym_network_id' => $network->id]);
        $member = User::factory()->create([
            'gym_id' => $homeGym->id,
            'role' => 'member',
        ]);

        $this->postJson("/api/kiosk/{$token}/feedback", [
            'anonymous' => false,
            'member_id' => $member->id,
            'category' => 'facilities',
            'rating' => 4,
        ], ['X-Kiosk-Secret' => $secret])->assertStatus(201);

        $this->assertDatabaseHas('feedback', [
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'is_anonymous' => 0,
        ]);
    }

    #[Test]
    public function legacy_feedback_route_is_disabled_by_default(): void
    {
        $gym = Gym::factory()->create();

        $response = $this->postJson('/api/feedback/kiosk/' . $gym->id, [
            'anonymous' => true,
            'category' => 'general',
            'rating' => 3,
        ]);

        $response->assertNotFound();
    }

    #[Test]
    public function kiosk_feedback_requires_valid_token(): void
    {
        $response = $this->postJson('/api/kiosk/not-a-real-token/feedback', [
            'anonymous' => true,
            'category' => 'general',
            'rating' => 3,
        ]);

        $response->assertStatus(404);
    }

    #[Test]
    public function kiosk_feedback_validates_category(): void
    {
        $gym = Gym::factory()->create();
        [$token, $secret] = $this->makeKioskAuth($gym);

        $response = $this->postJson("/api/kiosk/{$token}/feedback", [
            'anonymous' => true,
            'category' => 'invalid_category',
            'rating' => 3,
        ], ['X-Kiosk-Secret' => $secret]);

        $response->assertStatus(422);
    }

    #[Test]
    public function kiosk_feedback_validates_rating_range(): void
    {
        $gym = Gym::factory()->create();
        [$token, $secret] = $this->makeKioskAuth($gym);

        $response = $this->postJson("/api/kiosk/{$token}/feedback", [
            'anonymous' => true,
            'category' => 'general',
            'rating' => 6,
        ], ['X-Kiosk-Secret' => $secret]);

        $response->assertStatus(422);
    }

    #[Test]
    public function kiosk_feedback_comment_is_optional(): void
    {
        $gym = Gym::factory()->create();
        [$token, $secret] = $this->makeKioskAuth($gym);

        $response = $this->postJson("/api/kiosk/{$token}/feedback", [
            'anonymous' => true,
            'category' => 'general',
            'rating' => 4,
        ], ['X-Kiosk-Secret' => $secret]);

        $response->assertStatus(201);

        $this->assertDatabaseHas('feedback', [
            'gym_id' => $gym->id,
            'type' => 'general',
            'category' => 'general',
            'rating' => 4,
            'message' => '',
            'subject' => 'General feedback',
            'is_anonymous' => 1,
        ]);
    }

    #[Test]
    public function anonymous_feedback_triggers_dashboard_alert(): void
    {
        $gym = Gym::factory()->create();
        [$token, $secret] = $this->makeKioskAuth($gym);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        // Submit anonymous feedback
        $this->postJson("/api/kiosk/{$token}/feedback", [
            'anonymous' => true,
            'category' => 'general',
            'rating' => 2,
        ], ['X-Kiosk-Secret' => $secret]);

        $this->actingAs($owner);

        $response = $this->get('/dashboard/view');

        $response->assertViewHas('alerts');
        $alerts = $response->viewData('alerts');
        $newFeedbackAlerts = array_filter($alerts, fn ($alert) => str_contains($alert['title'], 'New Feedback'));
        $this->assertCount(1, $newFeedbackAlerts);
    }
}
