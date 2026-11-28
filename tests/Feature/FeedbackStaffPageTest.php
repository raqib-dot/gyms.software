<?php

namespace Tests\Feature;

use App\Models\Feedback;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The staff feedback page counts and filters by the statuses and categories
 * feedback is really saved with.
 */
class FeedbackStaffPageTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $package = GymPackage::query()->create([
            'code' => 'pkg-feedback-page-'.strtolower(Str::random(8)),
            'name' => 'Feedback Page Package',
            'description' => 'Feedback Page Package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $this->gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $this->owner = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'gym_owner',
        ]);
    }

    #[Test]
    public function pending_and_responded_match_new_and_answered_feedback(): void
    {
        $unanswered = $this->feedback(['status' => 'new', 'category' => 'facilities']);
        $answered = $this->feedback([
            'status' => 'in_progress',
            'category' => 'staff',
            'response' => 'Thanks, we have fixed it.',
            'responded_by' => $this->owner->id,
            'responded_at' => now(),
        ]);
        $this->feedback(['status' => 'resolved', 'category' => 'staff']);
        $this->feedback(['status' => 'archived', 'category' => 'staff']);

        $this->actingAs($this->owner);

        // Nothing saves "pending", so the card counted nothing at all.
        $this->get('/feedback')
            ->assertOk()
            ->assertViewHas('stats', fn (array $stats) => $stats['pending'] === 1);

        $this->assertSame([$unanswered->id], $this->listedIds('/feedback?status=pending'));
        $this->assertSame([$answered->id], $this->listedIds('/feedback?status=responded'));

        // Kiosk and app feedback is saved as "facilities"; the page sends "facility".
        $this->assertSame([$unanswered->id], $this->listedIds('/feedback?category=facility'));
    }

    #[Test]
    public function this_month_leaves_out_the_same_month_last_year(): void
    {
        $this->travelTo(Carbon::parse('2026-09-15 12:00:00'));

        $this->feedback(['created_at' => Carbon::parse('2026-09-02 09:00:00')]);
        $this->feedback(['created_at' => Carbon::parse('2025-09-10 09:00:00')]);
        $this->feedback(['created_at' => Carbon::parse('2026-08-30 09:00:00')]);

        $this->actingAs($this->owner)
            ->get('/feedback')
            ->assertOk()
            ->assertViewHas('stats', fn (array $stats) => $stats['this_month'] === 1 && $stats['total'] === 3);
    }

    #[Test]
    public function the_feedback_detail_endpoint_answers_with_the_reply(): void
    {
        $feedback = $this->feedback([
            'status' => 'in_progress',
            'response' => 'Thanks for telling us.',
            'responded_by' => $this->owner->id,
            'responded_at' => now(),
        ]);

        $this->actingAs($this->owner)
            ->getJson("/api/feedback/{$feedback->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $feedback->id)
            ->assertJsonPath('data.response', 'Thanks for telling us.')
            ->assertJsonPath('data.responder.id', $this->owner->id);
    }

    #[Test]
    public function the_list_links_to_the_csv_export_and_the_detail_page_links_back(): void
    {
        $feedback = $this->feedback(['status' => 'new']);

        $this->actingAs($this->owner);

        // Both links sat in a section the layout never printed.
        $this->get('/feedback')
            ->assertOk()
            ->assertSee('href="'.route('feedback.export').'"', false)
            ->assertSee('Export CSV');

        $this->get("/feedback/{$feedback->id}")
            ->assertOk()
            ->assertSee('Back to List');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function feedback(array $attributes = []): Feedback
    {
        return Feedback::factory()->create(array_merge(['gym_id' => $this->gym->id], $attributes));
    }

    /**
     * @return array<int, int>
     */
    private function listedIds(string $url): array
    {
        return $this->get($url)
            ->assertOk()
            ->viewData('feedback')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
