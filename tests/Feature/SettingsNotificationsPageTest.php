<?php

namespace Tests\Feature;

use App\Events\PaymentFailed;
use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\PaymentFailedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SettingsNotificationsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);
    }

    public function test_the_payload_lists_the_catalog_with_defaults(): void
    {
        [, $owner] = $this->createGymAndOwner();

        $payload = $this->payload($this->actingAs($owner)->get(route('settings.notifications'))->assertOk());

        $this->assertTrue($payload['canEdit']);
        $this->assertSame(route('settings.notifications.update'), $payload['routes']['update']);

        $entries = collect($payload['notifications'])->keyBy('key');

        // The two payment-failure notifications the page exists for default to
        // email + web on.
        foreach (['gocardless_payment_failed', 'stripe_payment_failed'] as $key) {
            $entry = $entries->get($key);
            $this->assertNotNull($entry, "Missing catalog entry {$key}");
            $this->assertTrue($entry['enabled']);
            $this->assertTrue($entry['channels']['email']);
            $this->assertTrue($entry['channels']['web']);
            $this->assertFalse($entry['channels']['sms']);
            $this->assertSame('roles', $entry['send_to']);
            $this->assertEqualsCanonicalizing(['gym_owner', 'gym_admin'], $entry['roles']);
        }

        $this->assertSame('Payments', collect($payload['categories'])->firstWhere('key', 'payments')['label']);
        $this->assertContains('gym_owner', array_column($payload['staffRoles'], 'key'));

        $tabs = array_column($payload['tabs'], 'current', 'key');
        $this->assertTrue($tabs['notifications']);
    }

    public function test_updates_persist_and_merge_with_defaults(): void
    {
        [$gym, $owner] = $this->createGymAndOwner();

        $this->actingAs($owner)
            ->putJson(route('settings.notifications.update'), [
                'notifications' => [
                    'gocardless_payment_failed' => [
                        'channels' => ['sms' => true],
                        'send_to' => 'all',
                    ],
                    'payment_received' => [
                        'enabled' => false,
                        'name' => 'Money in',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('settings.notifications', fn ($entries) => collect($entries)->firstWhere('key', 'gocardless_payment_failed')['channels']['sms'] === true);

        $stored = $gym->refresh()->notification_settings['staff'];

        $this->assertSame(['sms' => true], $stored['gocardless_payment_failed']['channels']);
        $this->assertSame('all', $stored['gocardless_payment_failed']['send_to']);
        $this->assertFalse($stored['payment_received']['enabled']);
        $this->assertSame('Money in', $stored['payment_received']['name']);

        // Untouched fields stay on defaults, so email remains enabled.
        $payload = $this->payload($this->actingAs($owner)->get(route('settings.notifications'))->assertOk());
        $entry = collect($payload['notifications'])->firstWhere('key', 'gocardless_payment_failed');
        $this->assertTrue($entry['channels']['email']);
        $this->assertTrue($entry['channels']['sms']);
    }

    public function test_values_equal_to_defaults_are_not_stored(): void
    {
        [$gym, $owner] = $this->createGymAndOwner();

        $this->actingAs($owner)
            ->putJson(route('settings.notifications.update'), [
                'notifications' => [
                    'payment_failed' => [
                        'enabled' => true,
                        'channels' => ['email' => true, 'sms' => false, 'web' => true],
                        'send_to' => 'roles',
                        'roles' => ['gym_admin', 'gym_owner'],
                    ],
                ],
            ])
            ->assertOk();

        $this->assertSame([], $gym->refresh()->notification_settings['staff']);
    }

    public function test_only_managers_can_update(): void
    {
        [$gym] = $this->createGymAndOwner();

        $frontDesk = User::factory()->frontDesk()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $this->actingAs($frontDesk)
            ->putJson(route('settings.notifications.update'), [
                'notifications' => ['payment_failed' => ['enabled' => false]],
            ])
            ->assertForbidden();
    }

    public function test_unknown_notification_keys_are_rejected(): void
    {
        [, $owner] = $this->createGymAndOwner();

        $this->actingAs($owner)
            ->putJson(route('settings.notifications.update'), [
                'notifications' => ['made_up_key' => ['enabled' => false]],
            ])
            ->assertUnprocessable();
    }

    public function test_a_failed_gocardless_debit_notifies_owner_by_email_and_web_by_default(): void
    {
        [$gym, $owner] = $this->createGymAndOwner();

        Notification::fake();

        $payment = Payment::factory()->create([
            'gym_id' => $gym->id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'is_recurring' => true,
            'status' => 'failed',
        ]);

        event(new PaymentFailed($payment));

        Notification::assertSentTo($owner, PaymentFailedNotification::class, function ($notification, $channels) {
            return in_array('mail', $channels, true) && in_array('database', $channels, true);
        });
    }

    public function test_disabling_a_notification_stops_it_sending(): void
    {
        [$gym, $owner] = $this->createGymAndOwner();

        $this->actingAs($owner)
            ->putJson(route('settings.notifications.update'), [
                'notifications' => ['gocardless_payment_failed' => ['enabled' => false]],
            ])
            ->assertOk();

        Notification::fake();

        $payment = Payment::factory()->create([
            'gym_id' => $gym->id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'is_recurring' => true,
            'status' => 'failed',
        ]);

        event(new PaymentFailed($payment));

        Notification::assertNotSentTo($owner, PaymentFailedNotification::class);
    }

    public function test_role_targeting_limits_recipients(): void
    {
        [$gym, $owner] = $this->createGymAndOwner();

        $frontDesk = User::factory()->frontDesk()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $this->actingAs($owner)
            ->putJson(route('settings.notifications.update'), [
                'notifications' => [
                    'stripe_payment_failed' => ['send_to' => 'roles', 'roles' => ['gym_front_desk']],
                ],
            ])
            ->assertOk();

        Notification::fake();

        $payment = Payment::factory()->create([
            'gym_id' => $gym->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'is_recurring' => true,
            'status' => 'failed',
        ]);

        event(new PaymentFailed($payment));

        Notification::assertSentTo($frontDesk, PaymentFailedNotification::class);
        Notification::assertNotSentTo($owner, PaymentFailedNotification::class);
    }

    private function createGymAndOwner(array $attributes = []): array
    {
        $gym = Gym::factory()->create(array_merge([
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
            'locale' => 'en',
            'country' => 'GB',
        ], $attributes));

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        return [$gym, $owner];
    }

    private function payload(TestResponse $response): array
    {
        $html = (string) $response->getContent();

        preg_match('/id="settings-notifications-props"[^>]*>(.*?)<\/script>/s', $html, $matches);

        $this->assertNotEmpty($matches[1] ?? '', 'Notification settings payload script not found.');

        return json_decode(html_entity_decode($matches[1]), true, 512, JSON_THROW_ON_ERROR);
    }
}
