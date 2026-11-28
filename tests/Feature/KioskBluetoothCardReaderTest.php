<?php

namespace Tests\Feature;

use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\KioskLink;
use App\Models\MembershipPlan;
use App\Models\StripeTerminalReader;
use App\Models\User;
use App\Services\StripeTerminalPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Taking a membership payment on a Bluetooth card reader.
 *
 * A handheld reader — a BBPOS WisePad 3 — is the opposite of the countertop
 * one this file's sibling covers. Stripe will not take a payment command for
 * it, because it has no connection of its own: the Terminal SDK on the tablet
 * asks it for the card. Everything here pins the parts of that split which
 * cost real money if they slip.
 *
 * The one that matters most: nothing may be pushed to Stripe for one of these.
 * A process_payment_intent call would be refused, and the code that handles a
 * refusal reads it as "the reader said no" — which would cancel a payment the
 * member was about to make.
 */
class KioskBluetoothCardReaderTest extends TestCase
{
    use RefreshDatabase;

    protected FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => 'sk_test_bluetooth_reader']);

        $this->stripe = FakeStripeHttpClient::install();
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function a_handheld_reader_payment_is_never_pushed_to_stripe(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createBluetoothReader($gym);
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);

        $this->stubPaymentIntentCreate();

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertOk()->assertJson([
            'success' => true,
            'collection_mode' => StripeTerminalReader::COLLECTION_MODE_NATIVE_SDK,
            'reader_is_mobile' => true,
            'reader_serial_number' => 'WSP-TEST-0001',
        ]);

        // The secret is the whole point: without it the tablet's SDK has no
        // way to pick this payment up.
        $this->assertSame('pi_bt_1_secret_test', $response->json('client_secret'));

        $this->stripe->assertCalled('POST', '/v1/payment_intents');
        $this->stripe->assertNotCalled('POST', '/v1/terminal/readers/tmr_none/process_payment_intent');

        foreach ($this->stripe->requestsFor('POST', '/v1/payment_intents') as $request) {
            $this->assertSame(['card_present'], $request['params']['payment_method_types'] ?? null);
        }
    }

    #[Test]
    public function a_reader_stripe_has_no_id_for_is_still_locked_while_it_is_in_use(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createBluetoothReader($gym);
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);

        $this->stubPaymentIntentCreate();

        $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk();

        $intent = BillingIntent::query()
            ->where('provider', StripeTerminalPaymentService::PROVIDER)
            ->latest('id')
            ->firstOrFail();

        // Stripe issues no tmr_ id for a handheld until a tablet has connected
        // it, so the serial is what claims the device. Two payments must never
        // be open on one reader, whichever kind it is.
        $this->assertSame('serial:WSP-TEST-0001', (string) $intent->provider_flow_id);
        $this->assertSame(
            StripeTerminalReader::COLLECTION_MODE_NATIVE_SDK,
            (string) ($intent->metadata['collection_mode'] ?? '')
        );

        $this->stripe->stub('GET', '/v1/payment_intents/pi_bt_1', [
            'id' => 'pi_bt_1',
            'object' => 'payment_intent',
            'status' => 'requires_payment_method',
            'amount' => 3000,
            'currency' => 'gbp',
        ]);

        // Asked from a second terminal assigned the same reader. The tablet
        // that started the payment may replace its own (that is its "Try
        // again"), so the lock is shown against somebody else.
        $otherLink = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);

        $second = $this->postJson(
            '/api/kiosk/'.$otherLink->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $otherLink->secret()]
        );

        $second->assertStatus(422);
        $this->assertStringContainsString('already taking a payment', (string) $second->json('message'));
    }

    #[Test]
    public function a_declined_card_is_reported_without_asking_stripe_about_the_reader(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createBluetoothReader($gym);
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);

        $this->stubPaymentIntentCreate();

        $start = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk();

        $reference = (string) $start->json('reference');

        // The SDK collected, the card was refused, and the payment is still
        // open for another card. There is no reader action to read this off —
        // Stripe was never part of the conversation — so last_payment_error is
        // the only place it appears.
        $this->stripe->stub('GET', '/v1/payment_intents/pi_bt_1', [
            'id' => 'pi_bt_1',
            'object' => 'payment_intent',
            'status' => 'requires_payment_method',
            'amount' => 3000,
            'currency' => 'gbp',
            'last_payment_error' => [
                'code' => 'card_declined',
                'decline_code' => 'insufficient_funds',
                'message' => 'Your card has insufficient funds.',
            ],
        ]);

        $status = $this->getJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments/'.$reference,
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $status->assertOk()->assertJson([
            'settled' => false,
            'last_payment_error_code' => 'card_declined',
            'last_payment_error_message' => 'Your card has insufficient funds.',
        ]);

        // Retrying a declined card on the same PaymentIntent is Stripe's own
        // rule, so the payment must not have been written off here.
        $this->assertNotSame('failed', (string) $status->json('status'));

        // And nothing may have been asked of a reader Stripe is not talking to.
        $this->stripe->assertNotCalled('GET', '/v1/terminal/readers/tmr_none');
    }

    #[Test]
    public function cancelling_a_handheld_payment_does_not_cancel_an_action_on_stripe(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createBluetoothReader($gym);
        $plan = $this->createPlan($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_REGISTRATION, $reader);

        $this->stubPaymentIntentCreate();

        $reference = (string) $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments',
            ['purpose' => 'registration', 'membership_plan_id' => $plan->id],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk()->json('reference');

        $this->stripe->stub('GET', '/v1/payment_intents/pi_bt_1', [
            'id' => 'pi_bt_1',
            'object' => 'payment_intent',
            'status' => 'requires_payment_method',
            'amount' => 3000,
            'currency' => 'gbp',
        ]);
        $this->stripe->stub('POST', '/v1/payment_intents/pi_bt_1/cancel', [
            'id' => 'pi_bt_1',
            'object' => 'payment_intent',
            'status' => 'canceled',
        ]);

        $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/payments/'.$reference.'/cancel',
            [],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk();

        // Cancelling the PaymentIntent is what stops the money. There is no
        // reader action on Stripe's side to take off a handheld, and asking
        // for one would only return an error to swallow.
        $this->stripe->assertCalled('POST', '/v1/payment_intents/pi_bt_1/cancel');
        $this->stripe->assertNotCalled('POST', '/v1/terminal/readers/tmr_none/cancel_action');
    }

    #[Test]
    public function a_tablet_matches_a_reader_the_gym_entered_and_gets_it_assigned(): void
    {
        $gym = $this->createStripeReadyGym();
        $link = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN, null);

        // The gym entered this handheld in Settings by its serial. That row is
        // the record; the tablet only ever matches it.
        $entered = $this->createBluetoothReader($gym);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/mobile-readers',
            [
                'serial_number' => 'WSP-TEST-0001',
                'device_type' => StripeTerminalReader::DEVICE_TYPE_WISEPAD3,
                'stripe_reader_id' => 'tmr_from_sdk',
                'stripe_location_id' => 'tml_test_1',
                'label' => 'Front desk handheld',
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertOk()->assertJson([
            'success' => true,
            'reader' => ['serial_number' => 'WSP-TEST-0001'],
        ]);

        // Matched, not duplicated.
        $this->assertSame(1, StripeTerminalReader::query()
            ->where('gym_id', $gym->id)
            ->where('serial_number', 'WSP-TEST-0001')
            ->count());

        $reader = $entered->refresh();
        $this->assertSame('tmr_from_sdk', (string) $reader->stripe_reader_id);
        $this->assertSame((int) $reader->id, $link->fresh()->cardReaderId());
    }

    #[Test]
    public function a_tablet_cannot_add_a_reader_the_gym_never_entered(): void
    {
        // The reported symptom: a handheld switched on near a kiosk paired
        // with it and then appeared on the gym's card readers by itself. The
        // gym's list is the gym's to write.
        $gym = $this->createStripeReadyGym();
        $link = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN, null);

        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/mobile-readers',
            [
                'serial_number' => 'WSP-STRANGER-0003',
                'device_type' => StripeTerminalReader::DEVICE_TYPE_WISEPAD3,
                'label' => 'Somebody elses handheld',
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertStatus(422);
        $this->assertDatabaseMissing('stripe_terminal_readers', ['serial_number' => 'WSP-STRANGER-0003']);
        $this->assertSame(0, $link->fresh()->cardReaderId());
    }


    #[Test]
    public function a_removed_reader_does_not_come_back_when_a_tablet_reports_it(): void
    {
        // Removing archives the row rather than deleting it, so the row is
        // still there to be found — and clearing archived_at is what put the
        // reader back on the gym's card readers the moment the app opened.
        $gym = $this->createStripeReadyGym();
        $reader = $this->createBluetoothReader($gym);
        $link = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN, $reader);

        app(\App\Services\StripeTerminalService::class)->archiveReader($reader);
        $this->assertTrue($reader->refresh()->isArchived());

        $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/mobile-readers',
            [
                'serial_number' => 'WSP-TEST-0001',
                'device_type' => StripeTerminalReader::DEVICE_TYPE_WISEPAD3,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertStatus(422);

        $this->assertTrue($reader->refresh()->isArchived());
    }

    #[Test]
    public function a_countertop_reader_cannot_be_registered_as_a_handheld_one(): void
    {
        $gym = $this->createStripeReadyGym();
        $link = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN, null);

        // A row with no Stripe id would never take a payment, because nothing
        // would push an amount to it. Its pairing code is the path that works.
        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/mobile-readers',
            [
                'serial_number' => 'STR-S700-0009',
                'device_type' => StripeTerminalReader::DEVICE_TYPE_S700,
            ],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        );

        $response->assertStatus(422);
        $this->assertStringContainsString('pairing code', (string) $response->json('message'));
        $this->assertDatabaseMissing('stripe_terminal_readers', ['serial_number' => 'STR-S700-0009']);
    }

    #[Test]
    public function an_owner_adds_a_handheld_by_model_and_serial_and_stripe_is_not_asked(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->post(route('settings.kiosk.card-readers.store'), [
                'device_model' => StripeTerminalReader::DEVICE_TYPE_M2,
                // Typed by hand off the back of a reader, so not tidy.
                'serial_number' => ' strm 2613 8003393 ',
                'label' => 'Shop counter',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $reader = StripeTerminalReader::query()
            ->where('gym_id', $gym->id)
            ->where('serial_number', 'STRM26138003393')
            ->firstOrFail();

        $this->assertSame(StripeTerminalReader::DEVICE_TYPE_M2, (string) $reader->device_type);
        $this->assertSame('Shop counter', (string) $reader->label);
        $this->assertTrue($reader->isMobile());
        $this->assertNull($reader->stripe_reader_id);
        // Nobody has seen it yet. A tablet stamps this when it pairs.
        $this->assertNull($reader->last_seen_at);

        // Stripe learns about a handheld when a tablet connects to it, and
        // will not register one from a pairing code it does not have.
        $this->stripe->assertNotCalled('POST', '/v1/terminal/readers');
    }

    #[Test]
    public function the_model_has_to_be_chosen_before_a_reader_is_added(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->post(route('settings.kiosk.card-readers.store'), ['registration_code' => 'puppies-plug-could'])
            ->assertSessionHasErrors('device_model');

        $this->actingAs($owner)
            ->post(route('settings.kiosk.card-readers.store'), [
                'device_model' => 'not_a_reader',
                'registration_code' => 'puppies-plug-could',
            ])
            ->assertSessionHasErrors('device_model');

        // A handheld with no serial has nothing a tablet could look for.
        $this->actingAs($owner)
            ->post(route('settings.kiosk.card-readers.store'), [
                'device_model' => StripeTerminalReader::DEVICE_TYPE_WISEPAD3,
            ])
            ->assertSessionHasErrors('serial_number');

        $this->assertSame(0, StripeTerminalReader::query()->where('gym_id', $gym->id)->count());
        $this->stripe->assertNotCalled('POST', '/v1/terminal/readers');
    }

    #[Test]
    public function every_model_in_the_dropdown_has_a_name_and_a_way_to_connect(): void
    {
        $models = StripeTerminalReader::connectableModels();

        $this->assertSame(['Countertop', 'Handheld (Bluetooth)'], array_keys($models));

        foreach ($models as $group) {
            foreach ($group as $deviceType => $model) {
                // A model with no name would show Stripe's device_type string.
                $this->assertNotSame($deviceType, $model['name']);
                $this->assertSame($model['connection'], StripeTerminalReader::connectionFor($deviceType));
            }
        }

        // The split the payment code depends on: whatever pairs over Bluetooth
        // must also be a reader the server never pushes a payment to.
        foreach ($models['Handheld (Bluetooth)'] as $deviceType => $model) {
            $this->assertContains($deviceType, StripeTerminalReader::MOBILE_DEVICE_TYPES);
        }

        foreach ($models['Countertop'] as $deviceType => $model) {
            $this->assertNotContains($deviceType, StripeTerminalReader::MOBILE_DEVICE_TYPES);
        }
    }

    #[Test]
    public function a_tablet_naming_the_model_in_the_sdks_words_is_still_understood(): void
    {
        $gym = $this->createStripeReadyGym();

        // A tablet may only pair with a reader the gym has entered, so the
        // gym enters this one first, filed under another handheld model.
        $reader = $this->createBluetoothReader($gym);
        $reader->forceFill(['device_type' => StripeTerminalReader::DEVICE_TYPE_M2])->save();

        $link = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN, null);

        // The Terminal SDK's enum says WISEPAD_3. Stripe's API, and this
        // table, say bbpos_wisepad3.
        $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/mobile-readers',
            ['serial_number' => (string) $reader->serial_number, 'device_type' => 'wisepad_3', 'stripe_reader_id' => 'tmr_sdk_name'],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk();

        $this->assertDatabaseHas('stripe_terminal_readers', [
            'id' => $reader->id,
            'serial_number' => (string) $reader->serial_number,
            'device_type' => StripeTerminalReader::DEVICE_TYPE_WISEPAD3,
        ]);
    }

    #[Test]
    public function a_tablet_pairing_lands_on_the_reader_the_owner_already_added(): void
    {
        $gym = $this->createStripeReadyGym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)->post(route('settings.kiosk.card-readers.store'), [
            'device_model' => StripeTerminalReader::DEVICE_TYPE_CHIPPER2X,
            'serial_number' => 'CHB204000000001',
            'label' => 'Reception',
        ])->assertSessionHasNoErrors();

        $added = StripeTerminalReader::query()->where('serial_number', 'CHB204000000001')->firstOrFail();
        $link = $this->createKioskLink($gym, KioskLink::TYPE_CHECK_IN, $added);

        // The tablet reports a model name nothing here has heard of, and no
        // label. Neither may undo what the owner set.
        $this->postJson(
            '/api/kiosk/'.$link->token().'/card-reader/mobile-readers',
            ['serial_number' => 'CHB204000000001', 'device_type' => 'chipper_9z', 'stripe_reader_id' => 'tmr_chipper'],
            ['X-Kiosk-Secret' => (string) $link->secret()]
        )->assertOk();

        $this->assertSame(1, StripeTerminalReader::query()->where('gym_id', $gym->id)->count());

        $added->refresh();
        $this->assertSame(StripeTerminalReader::DEVICE_TYPE_CHIPPER2X, (string) $added->device_type);
        $this->assertSame('Reception', (string) $added->label);
        $this->assertSame('tmr_chipper', (string) $added->stripe_reader_id);
        $this->assertNotNull($added->last_seen_at);
    }

    private function stubPaymentIntentCreate(): void
    {
        $this->stripe->stub('POST', '/v1/payment_intents', [
            'id' => 'pi_bt_1',
            'object' => 'payment_intent',
            'status' => 'requires_payment_method',
            'client_secret' => 'pi_bt_1_secret_test',
            'amount' => 3000,
            'currency' => 'gbp',
        ]);
    }

    /**
     * A WisePad 3 as it exists before any tablet has connected to it: known by
     * its serial, with no Stripe id yet, because Stripe issues none until the
     * SDK attaches it to a location.
     */
    #[Test]
    public function a_reconnecting_tablet_cannot_rename_the_reader(): void
    {
        // The tablet only ever echoes back the name this site gave it, so it
        // has nothing to teach us about a reader that already has one. It used
        // to be taken at its word, which is how a tablet still holding an old
        // name could undo a rename the gym had just made.
        $gym = $this->createStripeReadyGym();
        $reader = $this->createBluetoothReader($gym);
        $reader->forceFill(['label' => 'front till'])->save();

        app(\App\Services\StripeTerminalService::class)->registerMobileReader($gym, [
            'serial_number' => 'WSP-TEST-0001',
            'device_type' => StripeTerminalReader::DEVICE_TYPE_WISEPAD3,
            'label' => 'Testmode Reader',
            'stripe_reader_id' => 'tmr_test_handheld',
            'stripe_location_id' => 'tml_test_1',
        ]);

        $this->assertSame('front till', $reader->refresh()->label);
    }

    #[Test]
    public function adding_a_reader_by_serial_keeps_the_name_the_gym_typed(): void
    {
        // A sync makes a row for a reader Stripe already knows and names it
        // whatever Stripe invented — "Testmode Reader" on a test account.
        // Adding that reader by serial afterwards used to find that row, see a
        // name that was not blank, and throw away the one just typed. The gym
        // filled in a name and watched the page call it "Testmode Reader".
        $gym = $this->createStripeReadyGym();
        $reader = $this->createBluetoothReader($gym);
        $reader->forceFill(['label' => 'Testmode Reader'])->save();

        app(\App\Services\StripeTerminalService::class)->addBluetoothReader(
            $gym,
            StripeTerminalReader::DEVICE_TYPE_WISEPAD3,
            'WSP-TEST-0001',
            'Front desk handheld'
        );

        $this->assertSame('Front desk handheld', $reader->refresh()->label);
    }

    #[Test]
    public function a_nameless_reader_still_takes_the_name_the_tablet_reports(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createBluetoothReader($gym);
        $reader->forceFill(['label' => ''])->save();

        app(\App\Services\StripeTerminalService::class)->registerMobileReader($gym, [
            'serial_number' => 'WSP-TEST-0001',
            'device_type' => StripeTerminalReader::DEVICE_TYPE_WISEPAD3,
            'label' => 'Front desk handheld',
        ]);

        $this->assertSame('Front desk handheld', $reader->refresh()->label);
    }

    #[Test]
    public function the_tablet_says_how_far_through_its_firmware_update_a_new_reader_is(): void
    {
        // Stripe knows nothing about this: it reports every handheld offline,
        // and a first pairing spends up to twenty-five minutes installing
        // firmware. The gym watching the Terminals page has only the tablet's
        // word, which is what this records.
        $gym = $this->createStripeReadyGym();
        $reader = $this->createBluetoothReader($gym);

        app(\App\Services\StripeTerminalService::class)->recordHandheldState($gym, [
            'serial_number' => 'WSP-TEST-0001',
            'state' => StripeTerminalReader::PAIRING_STATE_UPDATING,
            'update_progress' => 43,
        ]);

        $reader->refresh();

        $this->assertSame(StripeTerminalReader::PAIRING_STATE_UPDATING, $reader->pairing_state);
        $this->assertSame(43, $reader->update_progress);
        $this->assertSame(StripeTerminalReader::PAIRING_STATE_UPDATING, $reader->livePairingState());

        // And nothing was asked of Stripe to find it out.
        $this->stripe->assertNotCalled('post', 'terminal/readers');
    }

    #[Test]
    public function a_tablet_that_has_gone_quiet_stops_being_quoted(): void
    {
        // The worst outcome here is a page that shows "updating, 43%" for ever
        // because the tablet was switched off mid-update. Silence has to read
        // as "nothing is happening", not as the last thing that was true.
        $gym = $this->createStripeReadyGym();
        $reader = $this->createBluetoothReader($gym);

        $reader->forceFill([
            'pairing_state' => StripeTerminalReader::PAIRING_STATE_UPDATING,
            'update_progress' => 43,
            'heard_from_at' => now()->subSeconds(StripeTerminalReader::PAIRING_STATE_TTL_SECONDS + 30),
        ])->save();

        $this->assertSame('', $reader->refresh()->livePairingState());
    }

    #[Test]
    public function a_finished_pairing_replaces_the_update_progress(): void
    {
        $gym = $this->createStripeReadyGym();
        $reader = $this->createBluetoothReader($gym);

        $service = app(\App\Services\StripeTerminalService::class);

        $service->recordHandheldState($gym, [
            'serial_number' => 'WSP-TEST-0001',
            'state' => StripeTerminalReader::PAIRING_STATE_UPDATING,
            'update_progress' => 99,
        ]);
        $service->recordHandheldState($gym, [
            'serial_number' => 'WSP-TEST-0001',
            'state' => StripeTerminalReader::PAIRING_STATE_CONNECTED,
        ]);

        $reader->refresh();

        $this->assertSame(StripeTerminalReader::PAIRING_STATE_CONNECTED, $reader->pairing_state);
        // A percentage left over from the update would read as still updating.
        $this->assertNull($reader->update_progress);
    }

    #[Test]
    public function a_reader_from_another_gym_is_not_updated(): void
    {
        $gym = $this->createStripeReadyGym();
        $this->createBluetoothReader($gym);
        $other = $this->createStripeReadyGym('acct_test_other');

        $result = app(\App\Services\StripeTerminalService::class)->recordHandheldState($other, [
            'serial_number' => 'WSP-TEST-0001',
            'state' => StripeTerminalReader::PAIRING_STATE_UPDATING,
            'update_progress' => 10,
        ]);

        $this->assertNull($result);
    }

    private function createBluetoothReader(Gym $gym): StripeTerminalReader
    {
        $reader = new StripeTerminalReader;

        $reader->forceFill([
            'gym_id' => $gym->id,
            'stripe_reader_id' => null,
            'stripe_location_id' => 'tml_test_1',
            'stripe_account_id' => 'acct_test_kiosk',
            'label' => 'Front desk handheld',
            'device_type' => StripeTerminalReader::DEVICE_TYPE_WISEPAD3,
            'serial_number' => 'WSP-TEST-0001',
            'status' => null,
            'livemode' => false,
        ])->save();

        return $reader->refresh();
    }

    private function createStripeReadyGym(string $accountId = 'acct_test_kiosk'): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'kiosk-bt-reader-'.uniqid(),
            'name' => 'Kiosk package',
            'description' => 'Kiosk package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_pin' => true,
                'kiosk_qr_code' => true,
                'epos' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'country' => 'GB',
            'address_line_1' => '1 Test Street',
            'city' => 'Leeds',
            'postcode' => 'LS1 1AA',
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code'],
                'registration_payment_methods' => ['stripe'],
                'registration_pay_at_reception' => true,
            ],
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => $accountId,
            'access_token' => 'sk_test_connected_account',
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
            'metadata' => [
                'details_submitted' => true,
                'charges_enabled' => true,
                'payouts_enabled' => true,
            ],
        ]);

        return $gym;
    }

    private function createPlan(Gym $gym): MembershipPlan
    {
        return MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'is_visible' => true,
            'price' => 30.00,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'billing_interval' => 1,
        ]);
    }

    private function createKioskLink(Gym $gym, string $type, ?StripeTerminalReader $reader): KioskLink
    {
        return KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => $type,
            'settings' => array_filter([
                'enabled' => true,
                'registration_payment_methods' => ['stripe'],
                'registration_pay_at_reception' => true,
                'card_reader_id' => $reader?->id,
            ], static fn ($value): bool => $value !== null),
        ]);
    }
}
