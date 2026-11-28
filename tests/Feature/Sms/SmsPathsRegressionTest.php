<?php

namespace Tests\Feature\Sms;

use App\Exceptions\Sms\SmsSentButNotRecordedException;
use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymSmsAddon;
use App\Models\ServerNode;
use App\Models\SmsDestinationRate;
use App\Models\User;
use App\Services\SmsAddonService;
use App\Services\TwilioConfigService;
use App\Services\TwilioService;
use App\Support\SmsPhoneNumber;
use App\Support\TwilioWebhookUrls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;
use Twilio\Exceptions\EnvironmentException;
use Twilio\Exceptions\RestException;

class SmsPathsRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_saving_the_staff_edit_page_keeps_a_members_sms_opt_out(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        [, $owner, $member] = $this->createOwnerAndMember([
            'sms_consent_given_at' => now()->subMonth(),
            'sms_opted_out_at' => now()->subDay(),
        ]);

        $payload = $this->actingAs($owner)->get(route('members.edit', $member))->viewData('memberEditPayload');
        $this->assertFalse($payload['form']['sms_consent_given']);

        // The edit page posts the box as it was shown, unticked, with an
        // unrelated change.
        $this->actingAs($owner)->put(route('members.update', $member), [
            'first_name' => $member->first_name,
            'last_name' => $member->last_name,
            'email' => $member->email,
            'phone' => $member->phone,
            'emergency_contact_name' => 'Sam Carter',
            'sms_consent_given' => '0',
            'sms_consent_shown' => '0',
        ])->assertRedirect();

        $member->refresh();
        $this->assertSame('Sam Carter', $member->emergency_contact_name);
        // Both kept, so a later START from the member turns texts back on.
        $this->assertNotNull($member->sms_opted_out_at);
        $this->assertNotNull($member->sms_consent_given_at);
        $this->assertFalse(app(SmsAddonService::class)->getMemberEligibilityStatus($member)['eligible']);

        // Staff ticking the box records new consent, dated today rather than
        // the first consent the member later withdrew.
        $this->travelTo(now()->addMinutes(5));
        $this->actingAs($owner)->put(route('members.update', $member), [
            'first_name' => $member->first_name,
            'last_name' => $member->last_name,
            'email' => $member->email,
            'phone' => $member->phone,
            'sms_consent_given' => '1',
            'sms_consent_shown' => '0',
        ])->assertRedirect();

        $member->refresh();
        $this->assertNull($member->sms_opted_out_at);
        $this->assertSame(now()->toDateTimeString(), $member->sms_consent_given_at?->toDateTimeString());
    }

    public function test_an_edit_page_opened_before_the_member_opted_out_does_not_turn_texts_back_on(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        [, $owner, $member] = $this->createOwnerAndMember();

        // Staff open the page while texts are on.
        $payload = $this->actingAs($owner)->get(route('members.edit', $member))->viewData('memberEditPayload');
        $this->assertTrue($payload['form']['sms_consent_given']);

        // The member texts STOP while the page is open.
        app(SmsAddonService::class)->handleStop($member->fresh());

        // Staff save an unrelated change with the box still ticked.
        $this->actingAs($owner)->put(route('members.update', $member), [
            'first_name' => $member->first_name,
            'last_name' => $member->last_name,
            'email' => $member->email,
            'phone' => $member->phone,
            'emergency_contact_name' => 'Alex Carter',
            'sms_consent_given' => '1',
            'sms_consent_shown' => '1',
        ])->assertRedirect();

        $member->refresh();
        $this->assertSame('Alex Carter', $member->emergency_contact_name);
        $this->assertNotNull($member->sms_opted_out_at);
        $this->assertSame('opted_out', app(SmsAddonService::class)->getMemberEligibilityStatus($member)['reason']);
    }

    public function test_the_edit_page_shows_an_opted_out_member_as_opted_out(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        [, $owner, $member] = $this->createOwnerAndMember([
            'sms_opted_out_at' => now()->subDay(),
        ]);

        $payload = $this->actingAs($owner)->get(route('members.edit', $member))->viewData('memberEditPayload');

        $this->assertFalse($payload['form']['sms_consent_given']);
        $this->assertTrue($payload['security']['smsOptedOut']);

        // The Consent chip reads the opt-out, and the page posts what the box showed.
        $section = (string) file_get_contents(resource_path('js/members-edit/components/PersonalSection.jsx'));
        $this->assertStringContainsString('<span className="mc-badge is-red">Opted out</span>', $section);

        $app = (string) file_get_contents(resource_path('js/members-edit/MemberEditApp.jsx'));
        $this->assertStringContainsString("data.append('sms_consent_shown', payload?.form?.sms_consent_given ? '1' : '0');", $app);
    }

    public function test_changing_a_verified_phone_number_anywhere_clears_the_verification(): void
    {
        [, , $member] = $this->createOwnerAndMember();
        $this->assertNotNull($member->phone_verified_at);

        // The same number written with spaces is still verified.
        $member->update(['phone' => '+44 7700 900123']);
        $this->assertNotNull($member->fresh()->phone_verified_at);

        // So is the local form of the same number in the gym's country.
        $member->update(['phone' => '07700 900123']);
        $this->assertNotNull($member->fresh()->phone_verified_at);

        // The member portal, staff API and profile settings save like this.
        $member->update(['phone' => '+447700900999']);
        $this->assertNull($member->fresh()->phone_verified_at);
    }

    public function test_staff_rewriting_a_local_number_in_international_form_keeps_the_verification(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        [, $owner, $member] = $this->createOwnerAndMember(['phone' => '07700 900123']);

        $this->actingAs($owner)->put(route('members.update', $member), [
            'first_name' => $member->first_name,
            'last_name' => $member->last_name,
            'email' => $member->email,
            'phone' => '+44 7700 900123',
            'sms_consent_given' => '1',
            'sms_consent_shown' => '1',
        ])->assertRedirect();

        $this->assertNotNull($member->fresh()->phone_verified_at);

        $this->actingAs($owner)->put(route('members.update', $member), [
            'first_name' => $member->first_name,
            'last_name' => $member->last_name,
            'email' => $member->email,
            'phone' => '07700 900999',
            'sms_consent_given' => '1',
            'sms_consent_shown' => '1',
        ])->assertRedirect();

        $this->assertNull($member->fresh()->phone_verified_at);
    }

    public function test_member_portal_contact_change_clears_phone_verification(): void
    {
        config([
            'cluster.node_role' => 'admin',
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);

        [$gym, , $member] = $this->createOwnerAndMember();
        $gym->forceFill(['subdomain' => 'flexfitness', 'is_active' => true])->save();

        $this->actingAs($member)->putJson('https://flexfitness.gyms.software/member/profile/contact', [
            'phone' => '+447700900999',
        ])->assertOk();

        $member->refresh();
        $this->assertSame('+447700900999', $member->phone);
        $this->assertNull($member->phone_verified_at);
        $this->assertSame('not_verified', app(SmsAddonService::class)->getMemberEligibilityStatus($member)['reason']);
    }

    public function test_member_portal_tells_the_member_when_a_new_number_pauses_gym_texts(): void
    {
        config([
            'cluster.node_role' => 'admin',
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);

        [$gym, , $member] = $this->createOwnerAndMember();
        $gym->forceFill(['subdomain' => 'flexfitness', 'is_active' => true])->save();

        // The same number typed with spaces: texts carry on.
        $this->actingAs($member)->putJson('https://flexfitness.gyms.software/member/profile/contact', [
            'phone' => '+44 7700 900123',
        ])->assertOk()->assertJsonPath('message', 'Contact details saved.');

        // A different number: texts stop until the gym checks it.
        $this->actingAs($member)->putJson('https://flexfitness.gyms.software/member/profile/contact', [
            'phone' => '+447700900999',
        ])->assertOk()->assertJsonPath('message', 'Contact details saved. Texts from the gym are paused until the gym checks your new number.');

        // Nothing left to pause on the next change.
        $this->actingAs($member)->putJson('https://flexfitness.gyms.software/member/profile/contact', [
            'phone' => '+447700900888',
        ])->assertOk()->assertJsonPath('message', 'Contact details saved.');
    }

    public function test_numbers_typed_with_spaces_or_without_a_country_code_can_be_texted(): void
    {
        $this->assertSame('+15551234567', SmsPhoneNumber::toE164('+1 555 123 4567'));
        $this->assertSame('+447700900000', SmsPhoneNumber::toE164('+44 7700 900000'));
        $this->assertSame('+447700900123', SmsPhoneNumber::toE164('+44 (0)7700 900123'));
        $this->assertSame('+447700900123', SmsPhoneNumber::toE164('0044 7700-900123'));
        $this->assertSame('+447700900123', SmsPhoneNumber::toE164('07700 900123', 'GB'));
        $this->assertNull(SmsPhoneNumber::toE164('07700 900123'));
        $this->assertNull(SmsPhoneNumber::toE164('call me'));

        [$gym, $owner, $member] = $this->createOwnerAndMember(['phone' => '07700 900123']);
        $addon = $this->createAddon($gym);

        $this->assertTrue(app(SmsAddonService::class)->getMemberEligibilityStatus($member)['eligible']);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')
            ->once()
            ->with('+447700900123', 'Hello', ['messagingServiceSid' => 'MG123'])
            ->andReturn((object) ['sid' => 'SMSPACED', 'status' => 'queued']);
        $this->app->instance(TwilioService::class, $twilio);

        $this->actingAs($owner)
            ->postJson(route('addons.sms.send', $member), ['body' => 'Hello'])
            ->assertOk()
            ->assertJsonPath('message.to_number', '+447700900123');

        // A reply from +447700900123 finds the member stored as typed.
        $other = Gym::factory()->create(['country' => 'GB']);
        User::factory()->member()->create(['gym_id' => $other->id, 'phone' => '+447700900123']);

        $found = app(SmsAddonService::class)->findInboundMember($addon, '+447700900123');
        $this->assertSame($member->id, $found?->id);
    }

    public function test_a_reply_finds_a_member_whose_number_has_slashes_or_non_breaking_spaces(): void
    {
        [$gym] = $this->createOwnerAndMember(['phone' => '+447700900000']);
        $addon = $this->createAddon($gym);

        $slashed = User::factory()->member()->create(['gym_id' => $gym->id, 'phone' => '07700/900/456']);
        $nbsp = User::factory()->member()->create(['gym_id' => $gym->id, 'phone' => "+44\u{00A0}7700\u{00A0}900\u{00A0}789"]);

        $service = app(SmsAddonService::class);
        $this->assertSame($slashed->id, $service->findInboundMember($addon, '+447700900456')?->id);
        $this->assertSame($nbsp->id, $service->findInboundMember($addon, '+447700900789')?->id);
    }

    public function test_twilio_refusing_a_thread_text_shows_a_plain_message_and_refunds_the_credit(): void
    {
        [$gym, $owner, $member] = $this->createOwnerAndMember();
        $addon = $this->createAddon($gym);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')
            ->once()
            ->andThrow(new RestException('The To number is not a valid mobile number', 21614, 400));
        $this->app->instance(TwilioService::class, $twilio);

        $this->actingAs($owner)
            ->postJson(route('addons.sms.send', $member), ['body' => 'Hello'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This number cannot receive texts. It may be a landline.');

        $this->assertSame(100, (int) $addon->fresh()->credit_balance_pence);
        $this->assertDatabaseMissing('sms_credit_ledger', ['gym_sms_addon_id' => $addon->id]);
    }

    public function test_a_member_twilio_says_opted_out_is_recorded_as_opted_out(): void
    {
        [$gym, $owner, $member] = $this->createOwnerAndMember();
        $addon = $this->createAddon($gym);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')
            ->once()
            ->andThrow(new RestException('Attempt to send to unsubscribed recipient', 21610, 400));
        $this->app->instance(TwilioService::class, $twilio);

        $this->actingAs($owner)
            ->postJson(route('addons.sms.send', $member), ['body' => 'Hello'])
            ->assertStatus(422)
            ->assertJsonPath('reason', 'opted_out');

        $this->assertNotNull($member->fresh()->sms_opted_out_at);
        $this->assertSame(100, (int) $addon->fresh()->credit_balance_pence);
    }

    public function test_twilio_not_answering_says_the_text_may_have_gone_out(): void
    {
        [$gym, $owner, $member] = $this->createOwnerAndMember();
        $addon = $this->createAddon($gym);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('sendMessage')
            ->once()
            ->andThrow(new EnvironmentException('Operation timed out after 60000 milliseconds'));
        $this->app->instance(TwilioService::class, $twilio);

        $this->actingAs($owner)
            ->postJson(route('addons.sms.send', $member), ['body' => 'Hello'])
            ->assertStatus(503)
            ->assertJsonPath('message', 'The text service did not answer, so the text may not have gone out. You have not been charged. Check the conversation before you send it again.');

        $this->assertSame(100, (int) $addon->fresh()->credit_balance_pence);
    }

    public function test_bulk_sms_counts_a_text_sent_but_not_saved_as_sent(): void
    {
        $this->withoutMiddleware(EnsureGymHasCurrentPlan::class);

        [$gym, $owner, $member] = $this->createOwnerAndMember();
        $this->createAddon($gym);

        $service = Mockery::mock(SmsAddonService::class);
        $service->shouldReceive('sendToMember')
            ->once()
            ->andThrow(new SmsSentButNotRecordedException('SMBULK', new \RuntimeException('database went away')));
        $this->app->instance(SmsAddonService::class, $service);

        $this->actingAs($owner)
            ->postJson(route('members.bulk'), [
                'action' => 'sms',
                'ids' => [$member->id],
                'body' => 'Hello',
            ])
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('skipped', []);
    }

    public function test_a_text_sent_but_not_saved_is_not_shown_as_an_error(): void
    {
        [$gym, $owner, $member] = $this->createOwnerAndMember();
        $this->createAddon($gym);

        $service = Mockery::mock(SmsAddonService::class);
        $service->shouldReceive('sendToMember')
            ->once()
            ->andThrow(new SmsSentButNotRecordedException('SMSAVED', new \RuntimeException('database went away')));
        $this->app->instance(SmsAddonService::class, $service);

        $this->actingAs($owner)
            ->postJson(route('addons.sms.send', $member), ['body' => 'Hello'])
            ->assertOk()
            ->assertJsonPath('sent', true)
            ->assertJsonPath('twilio_message_sid', 'SMSAVED');
    }

    public function test_a_thread_text_over_twilios_limit_is_refused_before_sending(): void
    {
        [$gym, $owner, $member] = $this->createOwnerAndMember();
        $this->createAddon($gym);

        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldNotReceive('sendMessage');
        $this->app->instance(TwilioService::class, $twilio);

        $this->actingAs($owner)
            ->postJson(route('addons.sms.send', $member), ['body' => str_repeat('a', 1601)])
            ->assertStatus(422)
            ->assertJsonPath('errors.body.0', 'A text can be up to 1,600 characters.');
    }

    public function test_a_client_node_gives_twilio_its_own_address_not_the_shared_admin_url(): void
    {
        config(['cluster.node_role' => 'client', 'app.url' => 'https://node-7.gyms.software']);

        $config = Mockery::mock(TwilioConfigService::class);
        $config->shouldNotReceive('resolveConfig');

        $this->assertSame([
            'sms_url' => 'https://node-7.gyms.software/webhooks/twilio/inbound',
            'status_callback' => 'https://node-7.gyms.software/webhooks/twilio/status',
        ], TwilioWebhookUrls::forThisNode($config));

        config(['cluster.node_role' => 'admin']);
        $admin = Mockery::mock(TwilioConfigService::class);
        $admin->shouldReceive('resolveConfig')->andReturn([
            'account_sid' => 'AC1',
            'auth_token' => 'token',
            'webhook_base_url' => 'https://admin.gyms.software',
        ]);

        $this->assertSame('https://admin.gyms.software/webhooks/twilio/status', TwilioWebhookUrls::forThisNode($admin)['status_callback']);

        // No Webhook Base URL: the admin node's own address, never the host of
        // the request, which can be a gym's address that redirects elsewhere.
        config(['app.url' => 'https://gyms.software']);
        URL::forceRootUrl('https://flexfitness.gyms.software');
        $blank = Mockery::mock(TwilioConfigService::class);
        $blank->shouldReceive('resolveConfig')->andReturn([
            'account_sid' => 'AC1',
            'auth_token' => 'token',
            'webhook_base_url' => '',
        ]);

        $this->assertSame('https://gyms.software/webhooks/twilio/inbound', TwilioWebhookUrls::forThisNode($blank)['sms_url']);
    }

    public function test_repair_command_points_only_this_nodes_gyms_at_this_node(): void
    {
        config(['cluster.node_role' => 'admin']);

        $config = Mockery::mock(TwilioConfigService::class);
        $config->shouldReceive('resolveConfig')->andReturn([
            'account_sid' => 'AC1',
            'auth_token' => 'token',
            'webhook_base_url' => 'https://admin.gyms.software',
        ]);
        $this->app->instance(TwilioConfigService::class, $config);

        $hosted = Gym::factory()->create(['server_node_id' => null]);
        GymSmsAddon::query()->create([
            'gym_id' => $hosted->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => '+442080000001',
            'twilio_phone_number_sid' => 'PNHERE',
            'twilio_messaging_service_sid' => 'MGHERE',
            'credit_balance_pence' => 0,
        ]);

        $elsewhereNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Node 9',
            'url' => 'https://node-9.example.test',
            'region' => 'test',
            'api_token_hash' => 'test-token-hash',
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
        $movedAway = Gym::factory()->create(['server_node_id' => $elsewhereNode->id]);
        GymSmsAddon::query()->create([
            'gym_id' => $movedAway->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => '+442080000002',
            'twilio_phone_number_sid' => 'PNAWAY',
            'twilio_messaging_service_sid' => 'MGAWAY',
            'credit_balance_pence' => 0,
        ]);

        // A paused gym keeps its number, so STOP replies to it must come
        // here too.
        $paused = Gym::factory()->create(['server_node_id' => null]);
        GymSmsAddon::query()->create([
            'gym_id' => $paused->id,
            'status' => 'suspended',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => '+442080000003',
            'twilio_phone_number_sid' => 'PNPAUSED',
            'credit_balance_pence' => 0,
        ]);

        // Never bought a number: nothing to point.
        $noNumber = Gym::factory()->create(['server_node_id' => null]);
        GymSmsAddon::query()->create([
            'gym_id' => $noNumber->id,
            'status' => 'inactive',
            'provisioning_status' => 'none',
            'credit_balance_pence' => 0,
        ]);

        $urls = [
            'sms_url' => 'https://admin.gyms.software/webhooks/twilio/inbound',
            'status_callback' => 'https://admin.gyms.software/webhooks/twilio/status',
        ];
        $twilio = Mockery::mock(TwilioService::class);
        $twilio->shouldReceive('updateWebhooks')->once()->with('PNHERE', 'MGHERE', $urls);
        $twilio->shouldReceive('updateWebhooks')->once()->with('PNPAUSED', '', $urls);
        $this->app->instance(TwilioService::class, $twilio);

        $this->artisan('sms:point-twilio-webhooks-here')->assertSuccessful();
    }

    /**
     * @return array{0: Gym, 1: User, 2: User}
     */
    private function createOwnerAndMember(array $memberOverrides = []): array
    {
        $package = GymPackage::query()->create([
            'code' => 'sms-paths-' . Str::lower(Str::random(6)),
            'name' => 'SMS Paths',
            'description' => 'SMS paths package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'billing_currency' => 'GBP',
            'country' => 'GB',
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $member = User::factory()->member()->create(array_merge([
            'gym_id' => $gym->id,
            'phone' => '+447700900123',
            'phone_verified_at' => now(),
            'sms_consent_given_at' => now(),
            'sms_opted_out_at' => null,
        ], $memberOverrides));

        SmsDestinationRate::query()->create([
            'iso_code' => 'GB',
            'country_name' => 'United Kingdom',
            'rate_pence_per_segment' => 5,
            'source_price_gbp' => '0.050000',
            'is_active' => true,
        ]);

        return [$gym, $owner, $member];
    }

    private function createAddon(Gym $gym): GymSmsAddon
    {
        return GymSmsAddon::query()->create([
            'gym_id' => $gym->id,
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => '+442080000000',
            'twilio_messaging_service_sid' => 'MG123',
            'credit_balance_pence' => 100,
        ]);
    }
}
