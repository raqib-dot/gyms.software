<?php

namespace Tests\Feature;

use App\Mail\ReachCampaignMail;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\ReachEmailTemplate;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A template test send goes out at once to whatever address is typed in, so
 * a script holding an owner's session could use it to mail strangers. Both
 * test-send routes are capped per gym.
 */
class ReachTemplateTestSendThrottleTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::clearCurrentGym();

        parent::tearDown();
    }

    /**
     * @return array{0: User, 1: ReachEmailTemplate}
     */
    private function ownerWithTemplate(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'reach-test-send-'.uniqid(),
            'name' => 'Reach Test Send',
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['reach_enabled' => true, 'reach' => true],
        ]);
        $gym = Gym::factory()->create(['gym_package_id' => $package->id]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        TenantContext::setCurrentGym($gym->id);
        $template = ReachEmailTemplate::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Spring offer',
            'subject' => 'Spring offer',
            'html' => '<p>Hello</p>',
        ]);
        TenantContext::clearCurrentGym();

        return [$owner, $template];
    }

    #[Test]
    public function the_editor_test_send_stops_after_ten_in_a_minute(): void
    {
        Mail::fake();
        [$owner, $template] = $this->ownerWithTemplate();
        $url = route('reach.editor.templates.send-test', $template);

        for ($i = 1; $i <= 10; $i++) {
            $this->actingAs($owner)
                ->postJson($url, ['to' => "stranger{$i}@example.test", 'subject' => 'Hi'])
                ->assertOk();
        }

        $this->actingAs($owner)
            ->postJson($url, ['to' => 'stranger11@example.test', 'subject' => 'Hi'])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many test emails. Wait a minute and try again.');

        Mail::assertSent(ReachCampaignMail::class, 10);

        // The cap is per gym: another gym's owner can still send.
        [$otherOwner, $otherTemplate] = $this->ownerWithTemplate();
        $this->actingAs($otherOwner)
            ->postJson(route('reach.editor.templates.send-test', $otherTemplate), ['to' => 'me@example.test', 'subject' => 'Hi'])
            ->assertOk();

        // A minute later the first gym can send again.
        $this->travel(61)->seconds();
        $this->actingAs($owner)
            ->postJson($url, ['to' => 'stranger12@example.test', 'subject' => 'Hi'])
            ->assertOk();
    }

    #[Test]
    public function the_form_test_send_shares_the_cap_and_returns_to_the_template(): void
    {
        Mail::fake();
        [$owner, $template] = $this->ownerWithTemplate();

        for ($i = 1; $i <= 10; $i++) {
            $this->actingAs($owner)
                ->postJson(route('reach.editor.templates.send-test', $template), ['to' => "stranger{$i}@example.test", 'subject' => 'Hi'])
                ->assertOk();
        }

        $this->actingAs($owner)
            ->post(route('reach.templates.send-test', $template), ['test_email' => 'stranger11@example.test'])
            ->assertRedirect(route('reach.templates.edit', $template))
            ->assertSessionHas('error', 'Too many test emails. Wait a minute and try again.');

        Mail::assertSent(ReachCampaignMail::class, 10);
    }

    #[Test]
    public function test_sends_stop_after_sixty_in_an_hour(): void
    {
        Mail::fake();
        [$owner, $template] = $this->ownerWithTemplate();
        $url = route('reach.editor.templates.send-test', $template);

        // Ten a minute keeps under the per-minute cap.
        for ($minute = 0; $minute < 6; $minute++) {
            for ($i = 1; $i <= 10; $i++) {
                $this->actingAs($owner)
                    ->postJson($url, ['to' => "stranger{$minute}{$i}@example.test", 'subject' => 'Hi'])
                    ->assertOk();
            }
            $this->travel(61)->seconds();
        }

        $this->actingAs($owner)
            ->postJson($url, ['to' => 'one-more@example.test', 'subject' => 'Hi'])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many test emails in the last hour. Try again later.');

        Mail::assertSent(ReachCampaignMail::class, 60);
    }
}
