<?php

namespace Tests\Feature;

use App\Http\Middleware\SignInPosTerminal;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\PosRegister;
use App\Models\PosRegisterUser;
use App\Models\User;
use App\Notifications\PosManagerPinLockoutNotification;
use App\Services\GymStaffNotifier;
use App\Services\Pos\PosManagerApprovals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Localizable;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The manager PIN at the till cannot be used to guess a manager's PIN.
 *
 * It used to allow five wrong PINs per five minutes per till and address, and
 * a right PIN started the count again, so somebody who knew one manager PIN
 * could keep guessing another's all day. Wrong PINs now count against the
 * member of staff asking, the stop gets longer, a day's cap covers every till,
 * and every wrong PIN goes on the audit trail.
 *
 * Paired tablets all sign in as the same account, usually the owner's, so
 * their counts are kept per till: one counter reaching the day's cap must not
 * stop approvals on every tablet in the gym, or on the owner's own login.
 *
 * Also here: a manager's approval that is used and then handed back stays on
 * the audit trail.
 */
class PosManagerOverridePinGuardTest extends TestCase
{
    use Localizable, RefreshDatabase;

    private const MANAGER_PIN = '5937';

    private Gym $gym;

    private PosRegister $till;

    private PosRegister $otherTill;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Till package',
            'description' => 'Till package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'epos' => true,
                'kiosk' => true,
                'kiosk_pos_enabled' => true,
            ],
            'limits' => ['kiosk_pos_licenses' => 2],
        ]);

        $this->gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'currency' => 'GBP',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $this->till = PosRegister::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);

        $this->otherTill = PosRegister::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Cafe',
            'code' => 'CF1',
            'is_active' => true,
        ]);

        $this->manager = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => User::ROLE_GYM_MANAGER,
            'is_active' => true,
        ]);
        $this->manager->forceFill(['till_pin_hash' => Hash::make(self::MANAGER_PIN)])->save();
    }

    #[Test]
    public function five_wrong_pins_stop_the_till_asking_that_cashier_for_five_minutes(): void
    {
        $cashier = $this->cashier();
        $colleague = $this->cashier();

        foreach (['1357', '2468', '8024'] as $pin) {
            $this->override($cashier, $pin)
                ->assertStatus(401)
                ->assertJsonPath('message', 'That PIN does not belong to a manager here.');
        }
        $this->override($cashier, '9753')->assertStatus(401);

        $this->override($cashier, '6173')
            ->assertStatus(401)
            ->assertJsonPath('message', 'That PIN does not belong to a manager here. Too many wrong manager PINs. Try again in 5 minutes.');

        // Even the right PIN is not checked now.
        $this->override($cashier, self::MANAGER_PIN)
            ->assertStatus(429)
            ->assertJson(['error' => 'pin_locked_out']);

        // The colleague at the same till is not held up by it.
        $this->override($colleague, self::MANAGER_PIN)->assertOk()->assertJsonPath('approver.id', $this->manager->id);

        $this->travel(6)->minutes();

        $this->override($cashier, self::MANAGER_PIN)->assertOk();

        // Every wrong PIN is on the audit trail for the owner, and the PIN
        // itself is not.
        $refused = $this->refusedFor($cashier);
        $this->assertCount(5, $refused);
        $this->assertSame('wrong_pin', $refused->first()->new_values['outcome']);
        $this->assertSame(300, $refused->last()->new_values['locked_for_seconds']);
        foreach ($refused as $row) {
            foreach (['1357', '2468', '8024', '9753', '6173'] as $pin) {
                $this->assertStringNotContainsString($pin, json_encode($row->new_values));
            }
        }
    }

    #[Test]
    public function a_right_pin_does_not_wipe_the_wrong_ones(): void
    {
        $cashier = $this->cashier();

        foreach (['1357', '2468', '8024', '9753'] as $pin) {
            $this->override($cashier, $pin)->assertStatus(401);
        }

        // A manager who knows their own PIN typing it between guesses at a
        // colleague's used to start the count again.
        $this->override($cashier, self::MANAGER_PIN)->assertOk();

        $this->override($cashier, '6173')
            ->assertStatus(401)
            ->assertJsonPath('message', 'That PIN does not belong to a manager here. Too many wrong manager PINs. Try again in 5 minutes.');

        $this->override($cashier, self::MANAGER_PIN)->assertStatus(429);
    }

    #[Test]
    public function the_till_stops_asking_for_longer_the_second_time(): void
    {
        $cashier = $this->cashier();

        $this->wrongPins($cashier, $this->till, 5);
        $this->travel(6)->minutes();

        $this->wrongPins($cashier, $this->till, 4);
        $this->override($cashier, '6173')
            ->assertStatus(401)
            ->assertJsonPath('message', 'That PIN does not belong to a manager here. Too many wrong manager PINs. Try again in 30 minutes.');

        $this->travel(10)->minutes();
        $this->override($cashier, self::MANAGER_PIN)
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many wrong manager PINs. Try again in 20 minutes.');

        $this->travel(21)->minutes();
        $this->override($cashier, self::MANAGER_PIN)->assertOk();
    }

    #[Test]
    public function fifteen_wrong_pins_in_a_day_stop_approvals_on_every_till_for_four_hours(): void
    {
        $cashier = $this->cashier();

        $this->wrongPins($cashier, $this->till, 5);
        $this->wrongPins($cashier, $this->otherTill, 5);
        $this->travel(6)->minutes();

        $this->wrongPins($cashier, $this->till, 4);
        $this->override($cashier, '6173')
            ->assertStatus(401)
            ->assertJsonPath('message', 'That PIN does not belong to a manager here. Too many wrong manager PINs. Try again in 4 hours.');

        // The other till's own stop is over, but the day's count covers it.
        $this->override($cashier, self::MANAGER_PIN, $this->otherTill)
            ->assertStatus(429)
            ->assertJson(['error' => 'pin_locked_out']);

        // Only this cashier: a colleague still gets approvals.
        $this->override($this->cashier(), self::MANAGER_PIN, $this->otherTill)->assertOk();

        // Four hours, not the rest of the day.
        $this->travel(3)->hours();
        $this->override($cashier, self::MANAGER_PIN, $this->otherTill)
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many wrong manager PINs. Try again in 60 minutes.');

        $this->travel(61)->minutes();
        $this->override($cashier, self::MANAGER_PIN, $this->otherTill)->assertOk();

        // The day's count still stands, so the next wrong PIN that day stops
        // approvals for another four hours straight away.
        $this->override($cashier, '1357', $this->otherTill)
            ->assertStatus(401)
            ->assertJsonPath('message', 'That PIN does not belong to a manager here. Too many wrong manager PINs. Try again in 4 hours.');
        $this->override($cashier, self::MANAGER_PIN, $this->till)->assertStatus(429);

        // Once the day's count has run out, it starts again.
        $this->travel(21)->hours();
        $this->override($cashier, self::MANAGER_PIN)->assertOk();
        $this->override($cashier, '2468')
            ->assertStatus(401)
            ->assertJsonPath('message', 'That PIN does not belong to a manager here.');
    }

    #[Test]
    public function a_paired_tablet_that_reaches_the_days_cap_stops_approvals_on_its_own_till_only(): void
    {
        // Every paired tablet signs in as the gym's first owner.
        $owner = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => User::ROLE_GYM_OWNER,
            'is_active' => true,
        ]);
        $frontTablet = $this->posLicence();
        $cafeTablet = $this->posLicence();

        // Anyone at the front desk counter types fifteen wrong PINs.
        $this->wrongPinsOnTablet($owner, $frontTablet, $this->till, 5);
        $this->travel(6)->minutes();
        $this->wrongPinsOnTablet($owner, $frontTablet, $this->till, 5);
        $this->travel(31)->minutes();
        $this->wrongPinsOnTablet($owner, $frontTablet, $this->till, 4);
        $this->onTablet($owner, $frontTablet, '6173', $this->till, 'tablet-front')
            ->assertStatus(401)
            ->assertJsonPath('message', 'That PIN does not belong to a manager here. Too many wrong manager PINs. Try again in 4 hours.');

        // That till stops asking, even for the right PIN.
        $this->onTablet($owner, $frontTablet, self::MANAGER_PIN, $this->till)
            ->assertStatus(429)
            ->assertJson(['error' => 'pin_locked_out']);

        // The cafe tablet is signed in as the same owner, and its till still
        // takes the manager's PIN.
        $this->onTablet($owner, $cafeTablet, self::MANAGER_PIN, $this->otherTill)
            ->assertOk()
            ->assertJsonPath('approver.id', $this->manager->id);

        // So does the owner signed in as themselves, on the same till.
        $this->app['session']->forget(SignInPosTerminal::SESSION_KEY);
        $this->override($owner, self::MANAGER_PIN)
            ->assertOk()
            ->assertJsonPath('approver.id', $this->manager->id);

        // The trail says which tablet typed them, since the account on every
        // tablet is the same.
        $last = $this->refusedFor($owner)->last();
        $this->assertSame($frontTablet->id, $last->new_values['kiosk_link_id']);
        $this->assertSame('tablet-front', $last->new_values['device_id']);
        $this->assertSame(15, $last->new_values['wrong_today']);
    }

    #[Test]
    public function a_till_that_stops_asking_tells_the_owner_once_a_day(): void
    {
        Notification::fake();

        // Mid-morning, so the minutes below never cross the gym's midnight.
        $this->travelTo(Carbon::parse('2026-09-28 10:00', 'Europe/London'));

        $owner = $this->owner();
        $cashier = $this->cashier();
        $cashier->forceFill(['name' => 'Sam Jones'])->save();

        $this->wrongPins($cashier, $this->till, 5);

        Notification::assertSentToTimes($owner, PosManagerPinLockoutNotification::class, 1);
        Notification::assertSentTo($owner, PosManagerPinLockoutNotification::class, function ($notification, $channels, $notifiable, $locale) use ($owner) {
            $mail = $this->withLocale($locale, fn () => $notification->toMail($owner));
            $text = implode(' ', array_merge([$mail->subject], $mail->introLines));

            $this->assertSame('en', $locale);
            $this->assertSame(['mail', 'database'], $channels);
            $this->assertSame('Too many wrong manager PINs on Front desk', $mail->subject);
            $this->assertStringContainsString('Sam Jones has typed 5 wrong manager PINs today. They cannot get a manager approval on Front desk for 5 minutes.', $text);
            foreach (['1357', '2468', '8024', '9753', '6173'] as $pin) {
                $this->assertStringNotContainsString($pin, $text.json_encode($notification->toDatabase($owner)));
            }

            return true;
        });

        // Only the owner by default, not the manager whose PIN was guessed at.
        Notification::assertNotSentTo($this->manager, PosManagerPinLockoutNotification::class);

        // The same till stopping again that day says nothing more.
        $this->travel(6)->minutes();
        $this->wrongPins($cashier, $this->till, 5);
        Notification::assertSentToTimes($owner, PosManagerPinLockoutNotification::class, 1);

        // Another till has its own alert.
        $this->wrongPins($this->cashier(), $this->otherTill, 5);
        Notification::assertSentToTimes($owner, PosManagerPinLockoutNotification::class, 2);

        // And the next day the first till can alert again.
        $this->travelTo(Carbon::parse('2026-09-29 10:00', 'Europe/London'));
        $this->wrongPins($this->cashier(), $this->till, 5);
        Notification::assertSentToTimes($owner, PosManagerPinLockoutNotification::class, 3);
    }

    #[Test]
    public function a_tablet_that_stops_asking_is_named_by_its_device_in_the_gyms_language(): void
    {
        Notification::fake();
        $this->gym->forceFill(['locale' => 'de'])->save();

        // Every paired tablet signs in as the owner, so the alert must not
        // name the owner as the one typing.
        $owner = $this->owner();
        $owner->forceFill(['name' => 'Olivia Owner'])->save();
        $tablet = $this->posLicence();

        $this->wrongPinsOnTablet($owner, $tablet, $this->till, 4);
        $this->onTablet($owner, $tablet, '6173', $this->till, 'tablet-front')->assertStatus(401);

        Notification::assertSentTo($owner, PosManagerPinLockoutNotification::class, function ($notification, $channels, $notifiable, $locale) use ($owner, $tablet) {
            $notice = $this->withLocale($locale, fn () => $notification->toDatabase($owner));

            $this->assertSame('de', $locale);
            $this->assertSame('Zu viele falsche Manager-PINs', $notice['title']);
            $this->assertSame(
                'Am Tablet an Front desk wurden heute 5 falsche Manager-PINs eingegeben (Geräte-ID tablet-front). Das Tablet nimmt 5 Minuten lang keine Manager-PIN an.',
                $notice['message']
            );
            $this->assertStringNotContainsString('Olivia Owner', $notice['message']);
            $this->assertSame($tablet->id, $notice['kiosk_link_id']);

            return true;
        });
    }

    #[Test]
    public function an_alert_that_cannot_be_sent_does_not_break_the_till(): void
    {
        $this->owner();
        $this->mock(GymStaffNotifier::class, function ($mock): void {
            $mock->shouldReceive('send')->once()->andThrow(new \RuntimeException('Mail server down'));
        });
        Log::spy();

        $cashier = $this->cashier();
        $this->wrongPins($cashier, $this->till, 4);

        $this->override($cashier, '6173')
            ->assertStatus(401)
            ->assertJsonPath('message', 'That PIN does not belong to a manager here. Too many wrong manager PINs. Try again in 5 minutes.');

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []) => $message === 'The owner could not be told that a till stopped taking manager PINs.'
                && $context['pos_register_id'] === $this->till->id
                && $context['error'] === 'Mail server down')
            ->once();
    }

    #[Test]
    public function a_cashier_who_fumbles_their_shift_pin_does_not_lock_a_colleague_out_of_the_till(): void
    {
        $cashier = $this->cashier();
        $cashier->forceFill(['till_pin_hash' => Hash::make('4826')])->save();
        $colleague = $this->cashier();
        $colleague->forceFill(['till_pin_hash' => Hash::make('7351')])->save();

        foreach (['1357', '2468', '8024', '9753', '6173'] as $pin) {
            $this->openShift($cashier, $pin)->assertStatus(401);
        }

        $this->openShift($cashier, '4826')->assertStatus(429)->assertJson(['error' => 'pin_locked_out']);

        // Still counted per till and per person, under the key it always had.
        $this->assertTrue(RateLimiter::tooManyAttempts('pos:shift:'.$this->till->id.':user:'.$cashier->id, 5));
        $this->assertFalse(RateLimiter::tooManyAttempts('pos:shift:'.$this->till->id.':user:'.$colleague->id, 5));

        $this->openShift($colleague, '7351')->assertOk()->assertJson(['ok' => true]);
    }

    #[Test]
    public function two_managers_on_one_pin_counts_as_a_wrong_pin(): void
    {
        $other = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => User::ROLE_GYM_MANAGER,
            'is_active' => true,
        ]);
        $other->forceFill(['till_pin_hash' => Hash::make(self::MANAGER_PIN)])->save();

        $cashier = $this->cashier();

        $this->override($cashier, self::MANAGER_PIN)->assertStatus(409)->assertJson(['error' => 'shared_pin']);

        $refused = $this->refusedFor($cashier);
        $this->assertCount(1, $refused);
        $this->assertSame('shared_pin', $refused->first()->new_values['outcome']);
    }

    #[Test]
    public function an_approval_handed_back_stays_on_the_audit_trail(): void
    {
        $cashier = $this->cashier();

        $this->actingAs($cashier)
            ->postJson('/pos/register/'.$this->till->id.'/manager-override', [
                'pin' => self::MANAGER_PIN,
                'reason' => 'Refund at the counter',
                'context' => ['scope' => 'refund'],
            ])
            ->assertOk();

        $approvals = app(PosManagerApprovals::class);

        $spent = $approvals->spend($this->gym, $this->till, $cashier, 'refund', 'Refund on sale #41');
        $this->assertCount(1, $spent);

        $approvals->giveBack($spent);

        // It can be used again...
        $this->assertTrue($approvals->has($this->gym, $this->till, $cashier, 'refund'));

        // ...and the trail still says it was used once and handed back.
        $givenBack = AuditLog::query()->withoutGlobalScopes()
            ->where('event', PosManagerApprovals::EVENT_GIVEN_BACK)
            ->get();

        $this->assertCount(1, $givenBack);
        $this->assertSame($spent[0], $givenBack->first()->new_values['approval_id']);
        $this->assertSame('Refund on sale #41', $givenBack->first()->new_values['spent_on']);
        $this->assertSame($this->manager->id, $givenBack->first()->new_values['approver_id']);
        $this->assertSame($cashier->id, (int) $givenBack->first()->user_id);

        // Handing back an approval nobody used writes nothing.
        $approvals->giveBack($spent);
        $this->assertSame(1, AuditLog::query()->withoutGlobalScopes()->where('event', PosManagerApprovals::EVENT_GIVEN_BACK)->count());
    }

    // Helpers.

    private function owner(): User
    {
        return User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => User::ROLE_GYM_OWNER,
            'is_active' => true,
        ]);
    }

    private function cashier(): User
    {
        $cashier = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => User::ROLE_GYM_FRONT_DESK,
            'is_active' => true,
        ]);

        foreach ([$this->till, $this->otherTill] as $till) {
            PosRegisterUser::query()->create([
                'gym_id' => $this->gym->id,
                'pos_register_id' => $till->id,
                'user_id' => $cashier->id,
                'can_discount' => false,
                'can_refund' => false,
            ]);
        }

        return $cashier;
    }

    private function override(User $user, string $pin, ?PosRegister $till = null): TestResponse
    {
        return $this->actingAs($user)
            ->postJson('/pos/register/'.($till ?? $this->till)->id.'/manager-override', [
                'pin' => $pin,
                'reason' => 'Discount at the counter',
                'context' => ['scope' => 'cart-discount'],
            ]);
    }

    private function wrongPins(User $user, PosRegister $till, int $count): void
    {
        foreach (array_slice(['1357', '2468', '8024', '9753', '6173'], 0, $count) as $pin) {
            $this->override($user, $pin, $till)->assertStatus(401);
        }
    }

    /**
     * A POS licence, as a paired tablet signs in with.
     */
    private function posLicence(): KioskLink
    {
        return KioskLink::factory()->create([
            'gym_id' => $this->gym->id,
            'type' => KioskLink::TYPE_POS,
            'short_code' => KioskLink::generateUniqueShortCode(),
            'settings' => ['enabled' => true],
        ]);
    }

    /**
     * A manager PIN typed on a paired tablet: signed in as the gym's till
     * account, with the session SignInPosTerminal marks.
     */
    private function onTablet(User $account, KioskLink $licence, string $pin, PosRegister $till, string $deviceId = ''): TestResponse
    {
        return $this->actingAs($account)
            ->withSession([SignInPosTerminal::SESSION_KEY => (int) $licence->id])
            ->postJson('/pos/register/'.$till->id.'/manager-override', [
                'pin' => $pin,
                'reason' => 'Discount at the counter',
                'context' => ['scope' => 'cart-discount'],
                'device_id' => $deviceId,
            ]);
    }

    private function wrongPinsOnTablet(User $account, KioskLink $licence, PosRegister $till, int $count): void
    {
        foreach (array_slice(['1357', '2468', '8024', '9753', '6173'], 0, $count) as $pin) {
            $this->onTablet($account, $licence, $pin, $till)->assertStatus(401);
        }
    }

    private function openShift(User $user, string $pin): TestResponse
    {
        return $this->actingAs($user)->postJson('/pos/register/'.$this->till->id.'/shift/authenticate', [
            'pin' => $pin,
            'mode' => 'open',
            'opening_float' => 50,
        ]);
    }

    /**
     * @return \Illuminate\Support\Collection<int, AuditLog>
     */
    private function refusedFor(User $user)
    {
        return AuditLog::query()->withoutGlobalScopes()
            ->where('event', 'pos_manager_override_refused')
            ->where('user_id', $user->id)
            ->orderBy('id')
            ->get();
    }
}
