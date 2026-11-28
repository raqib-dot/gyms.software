<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Feedback;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class FeedbackSubmissionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function authenticated_user_can_submit_feedback()
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $this->actingAs($user);

        $response = $this->postJson('/api/feedback', [
            'category' => 'facilities',
            'rating' => 4,
            'comment' => 'Great facilities!',
        ]);

        $response->assertStatus(201)
                 ->assertJson([
                     'success' => true,
                     'message' => 'Feedback submitted successfully.',
                 ]);

        $this->assertDatabaseHas('feedback', [
            'gym_id' => $gym->id,
            'user_id' => $user->id,
            'type' => 'general',
            'category' => 'facilities',
            'rating' => 4,
            'message' => 'Great facilities!',
            'subject' => 'Great facilities!',
            'is_anonymous' => 0,
        ]);
    }

    #[Test]
    public function feedback_requires_valid_category()
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $this->actingAs($user);

        $response = $this->postJson('/api/feedback', [
            'category' => 'invalid',
            'rating' => 4,
            'comment' => 'Test',
        ]);

        $response->assertStatus(422);
    }

    #[Test]
    public function feedback_rating_must_be_between_1_and_5()
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $this->actingAs($user);

        $response = $this->postJson('/api/feedback', [
            'category' => 'facilities',
            'rating' => 6,
            'comment' => 'Test',
        ]);

        $response->assertStatus(422);
    }

    #[Test]
    public function user_can_view_feedback_list()
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);

        Feedback::factory()->count(3)->create([
            'gym_id' => $gym->id,
        ]);

        $this->actingAs($user);

        $response = $this->getJson('/api/feedback');

        $response->assertStatus(200)
                 ->assertJsonStructure([
                     'success',
                     'data' => [
                         'data' => [
                             '*' => [
                                 'id',
                                 'category',
                                 'rating',
                                 'comment',
                                 'status',
                             ],
                         ],
                     ],
                 ]);
    }

    #[Test]
    public function user_can_respond_to_feedback()
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $feedback = Feedback::factory()->create([
            'gym_id' => $gym->id,
        ]);

        $this->actingAs($owner);

        $response = $this->postJson("/api/feedback/{$feedback->id}/respond", [
            'response' => 'Thank you for your feedback!',
        ]);

        $response->assertStatus(200)
                 ->assertJson([
                     'success' => true,
                     'message' => 'Response submitted successfully.',
                 ]);

        $feedback->refresh();
        $this->assertEquals('Thank you for your feedback!', $feedback->response);
    }

    #[Test]
    public function user_can_mark_feedback_as_resolved()
    {
        $gym = Gym::factory()->create();
        $package = GymPackage::query()->create([
            'code' => 'pkg-feedback-resolve-'.strtolower(Str::random(8)),
            'name' => 'Feedback Resolve Package',
            'description' => 'Feedback Resolve Package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);
        $gym->update([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $feedback = Feedback::factory()->create([
            'gym_id' => $gym->id,
            'status' => 'pending',
        ]);

        $this->actingAs($owner);

        $response = $this->patch("/feedback/{$feedback->id}/resolve");

        $response->assertRedirect()
                 ->assertSessionHas('success');

        $feedback->refresh();
        $this->assertEquals('resolved', $feedback->status);
    }
}
