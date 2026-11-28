<?php

namespace Tests\Feature\Admin;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use App\Services\SmsSendingPolicyService;
use App\Services\TwilioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Tests\TestCase;

/**
 * Platform Reach SMS goes only to people who agreed to texts and have not
 * opted out, to a number Twilio can use, and never in quiet hours where
 * they are.
 */
class AdminReachSmsRecipientsTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::set('services.twilio.platform_sender', 'GymSoftware');
        $this->gym = Gym::factory()->create(['country' => 'GB', 'timezone' => 'Europe/London']);
    }

    public function test_texts_skip_people_who_opted_out_or_never_agreed(): void
    {
        $agreed = $this->person('Agreed Person', '07700 900123', consent: true);
        $optedOut = $this->person('Opted Out', '+447700900456', consent: true, optedOut: true);
        $neverAsked = $this->person('Never Asked', '+447700900789', consent: false);

        $twilio = Mockery::mock(TwilioService::class);
        // Sent as +447700900123, not as typed.
        $twilio->shouldReceive('sendMessage')
            ->once()
            ->with('+447700900123', 'Hello from the platform', ['from' => 'GymSoftware'])
            ->andReturn((object) ['sid' => 'SM1', 'status' => 'queued']);
        $this->app->instance(TwilioService::class, $twilio);

        $this->actingAs($this->softwareAdmin())
            ->post(route('admin.reach.sms.send'), [
                'recipient_ids' => [$agreed->id, $optedOut->id, $neverAsked->id],
                'body' => 'Hello from the platform',
            ])
            ->assertRedirect(route('admin.reach.sms.index'))
            ->assertSessionHas('success', 'SMS sent to 1 recipient. 2 not sent because they have not agreed to texts or have opted out.');
    }

    public function test_search_only_offers_people_who_agreed_to_texts(): void
    {
        $this->person('Casey Agreed', '+447700900123', consent: true);
        $this->person('Casey Stopped', '+447700900456', consent: true, optedOut: true);
        $this->person('Casey Unasked', '+447700900789', consent: false);

        $names = collect(
            $this->actingAs($this->softwareAdmin())
                ->getJson(route('admin.reach.sms.search', ['q' => 'Casey']))
                ->assertOk()
                ->json()
        )->pluck('name')->all();

        $this->assertSame(['Casey Agreed'], $names);
    }

    public function test_people_of_a_gym_on_another_server_are_not_texted(): void
    {
        // The copy here says Casey agreed. Casey may have replied STOP on the
        // server that runs the gym since, and that never reaches this copy.
        $node = ServerNode::query()->create([
            'name' => 'client-sms-1',
            'url' => 'https://client-sms-1.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
        $movedGym = Gym::factory()->create([
            'country' => 'GB',
            'timezone' => 'Europe/London',
            'server_node_id' => $node->id,
        ]);
        $elsewhere = $this->person('Casey Elsewhere', '+447700900456', consent: true, gym: $movedGym);
        $here = $this->person('Casey Here', '+447700900123', consent: true);
        $platformOnly = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'name' => 'Casey Platform',
            'phone' => '+447700900789',
            'sms_consent_given_at' => now()->subMonth(),
        ]);

        $admin = $this->softwareAdmin();

        $names = collect(
            $this->actingAs($admin)
                ->getJson(route('admin.reach.sms.search', ['q' => 'Casey']))
                ->assertOk()
                ->json()
        )->pluck('name')->sort()->values()->all();

        $this->assertSame(['Casey Here', 'Casey Platform'], $names);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')
            ->twice()
            ->with(Mockery::anyOf('+447700900123', '+447700900789'), 'Hello', Mockery::any())
            ->andReturn((object) ['sid' => 'SM1', 'status' => 'queued']);
        $this->app->instance(TwilioService::class, $twilio);

        $this->actingAs($admin)
            ->post(route('admin.reach.sms.send'), [
                'recipient_ids' => [$elsewhere->id, $here->id, $platformOnly->id],
                'body' => 'Hello',
            ])
            ->assertSessionHas('success', 'SMS sent to 2 recipients. 1 not sent because their gym runs on another server, so their text choices cannot be checked here.');
    }

    public function test_quiet_hours_follow_uk_summer_time_not_utc(): void
    {
        $this->quietHours('21:00', '08:00');
        // 20:30 UTC is 21:30 in London in July.
        $this->travelTo(Carbon::parse('2026-07-01 20:30:00', 'UTC'));
        $agreed = $this->person('Agreed Person', '+447700900123', consent: true);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldNotReceive('sendMessage');
        $this->app->instance(TwilioService::class, $twilio);

        $this->actingAs($this->softwareAdmin())
            ->post(route('admin.reach.sms.send'), [
                'recipient_ids' => [$agreed->id],
                'body' => 'Hello',
            ])
            ->assertSessionHasErrors('body');
    }

    public function test_quiet_hours_are_checked_where_each_person_is(): void
    {
        $this->quietHours('21:00', '08:00');
        // 19:30 UTC in July: 20:30 in London, 23:30 in Dubai.
        $this->travelTo(Carbon::parse('2026-07-01 19:30:00', 'UTC'));

        $london = $this->person('London Person', '+447700900123', consent: true);
        $dubaiGym = Gym::factory()->create(['country' => 'AE', 'timezone' => 'Asia/Dubai']);
        $dubai = $this->person('Dubai Person', '+971501234567', consent: true, gym: $dubaiGym);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')
            ->once()
            ->with('+447700900123', 'Hello', Mockery::any())
            ->andReturn((object) ['sid' => 'SM1', 'status' => 'queued']);
        $this->app->instance(TwilioService::class, $twilio);

        $this->actingAs($this->softwareAdmin())
            ->post(route('admin.reach.sms.send'), [
                'recipient_ids' => [$london->id, $dubai->id],
                'body' => 'Hello',
            ])
            ->assertSessionHas('success', 'SMS sent to 1 recipient. 1 not sent because it is quiet hours where they are.');
    }

    private function quietHours(string $from, string $to): void
    {
        Setting::set(SmsSendingPolicyService::QUIET_HOURS_ENABLED_KEY, true, 'boolean');
        Setting::set(SmsSendingPolicyService::QUIET_HOURS_FROM_KEY, $from);
        Setting::set(SmsSendingPolicyService::QUIET_HOURS_TO_KEY, $to);
    }

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create(['gym_id' => null]);
    }

    private function person(string $name, string $phone, bool $consent, bool $optedOut = false, ?Gym $gym = null): User
    {
        return User::factory()->gymOwner()->create([
            'gym_id' => ($gym ?? $this->gym)->id,
            'name' => $name,
            'phone' => $phone,
            'sms_consent_given_at' => $consent ? now()->subMonth() : null,
            'sms_opted_out_at' => $optedOut ? now()->subDay() : null,
        ]);
    }
}
