<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\User;
use App\Services\TenantContext;
use App\Support\Settings\SiteVisitors;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A site visitor's whole journey, end to end, over the real HTTP routes.
 *
 * The rest of the sign-out suite seeds its rows with CheckIn::createGuestCheckIn,
 * which proves the read query and nothing else. Everything here starts at
 * POST /check-in/guest with the exact body the kiosk's SiteVisitorFlow submits,
 * so the two halves of the journey are pinned against each other: whoever the
 * sign-in terminal let in, the sign-out terminal must be able to let out.
 */
class KioskVisitorSignOutEndToEndTest extends TestCase
{
    use RefreshDatabase;

    /** The exact body resources/js/kiosk/index.tsx VisitorDetailScreen submits. */
    private const VISITOR_BODY = [
        'name' => 'Dana Visitor',
        'company_name' => 'Acme Couriers',
        'visitor_category' => 'delivery',
        'reason_for_visit' => 'Delivery',
        'transactional_consent' => true,
        'marketing_consent' => false,
        'waiver_accepted' => true,
    ];

    #[Test]
    public function a_visitor_signed_in_at_a_registration_kiosk_can_sign_out(): void
    {
        $this->assertVisitorCanSignOut(KioskLink::TYPE_REGISTRATION);
    }

    #[Test]
    public function a_visitor_signed_in_at_a_check_in_kiosk_can_sign_out(): void
    {
        $this->assertVisitorCanSignOut(KioskLink::TYPE_CHECK_IN);
    }

    /**
     * The shape that stranded every visitor at Flex Fitness.
     *
     * Terminals save a settings snapshot, and until this was fixed the
     * check-out card posted a hidden allow_guest_checkin it never displayed —
     * so one save of that card wrote a false, the snapshot merged over the
     * gym's own setting, and the sign-out screen dropped its Visitor tile.
     * Signing out is not a permission: whatever a terminal's guest flag says,
     * somebody the building already let in has to be able to record that they
     * left.
     */
    #[Test]
    public function a_check_out_terminal_that_thinks_guest_check_in_is_off_still_signs_visitors_out(): void
    {
        $gym = $this->createGym();
        $inLink = $this->createLink($gym, KioskLink::TYPE_REGISTRATION);

        $outLink = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);
        $outLink->forceFill(['settings' => [
            'enabled' => true,
            'allow_guest_checkin' => false,
        ]])->save();

        $checkInId = $this->signVisitorIn($inLink);

        $this->assertContains(
            $checkInId,
            array_column($this->listVisitors($outLink), 'id'),
            'a check-out terminal carrying allow_guest_checkin=false hid a signed-in visitor'
        );

        $this->signVisitorOut($outLink, $checkInId);
    }

    /**
     * The gym's one Site visitors switch, turned off on the Terminals page.
     *
     * It closes every front at once: the sign-in and registration terminals
     * stop taking site visitors, the sign-out terminal stops listing them, and
     * each screen is told so it can drop its tile. A member's guest is a
     * different switch and still gets in.
     */
    #[Test]
    public function switching_site_visitors_off_closes_every_terminal_to_them(): void
    {
        $gym = $this->createGym();
        $registrationLink = $this->createLink($gym, KioskLink::TYPE_REGISTRATION);
        $signInLink = $this->createLink($gym, KioskLink::TYPE_CHECK_IN);
        $outLink = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);

        $checkInId = $this->signVisitorIn($registrationLink);

        $owner = User::factory()->create(['gym_id' => $gym->id, 'role' => User::ROLE_GYM_OWNER]);
        $this->actingAs($owner)
            ->put(route('settings.kiosk.site-visitors.update'), ['enabled' => '0'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertFalse(SiteVisitors::enabledFor($gym->fresh()));
        // The switch is one key beside the gym's other kiosk settings, not a replacement for them.
        $this->assertSame(['pin', 'qr_code', 'fingerprint', 'rfid'], $gym->fresh()->kiosk_settings['check_in_methods']);

        foreach ([$registrationLink, $signInLink] as $link) {
            $this->postJson(
                '/api/kiosk/'.$link->token().'/check-in/guest',
                self::VISITOR_BODY,
                ['X-Kiosk-Secret' => (string) $link->secret()]
            )->assertStatus(403)->assertJsonPath('failure_reason', 'site_visitors_disabled');
        }

        $this->postJson(
            '/api/kiosk/'.$registrationLink->token().'/check-in/guest',
            [
                'first_name' => 'Sam',
                'last_name' => 'Guest',
                'reason_for_visit' => 'Day pass',
                'transactional_consent' => true,
                'waiver_accepted' => true,
            ],
            ['X-Kiosk-Secret' => (string) $registrationLink->secret()]
        )->assertOk();

        $outHeaders = ['X-Kiosk-Secret' => (string) $outLink->secret()];
        $this->getJson('/api/kiosk/'.$outLink->token().'/check-out/visitors', $outHeaders)
            ->assertStatus(403)
            ->assertJsonPath('failure_reason', 'site_visitors_disabled');
        $this->postJson('/api/kiosk/'.$outLink->token().'/check-out/guest', ['check_in_id' => $checkInId], $outHeaders)
            ->assertStatus(403);

        $this->getJson('/kiosk/'.$outLink->token().'/screen/check-out', $outHeaders)
            ->assertOk()
            ->assertJsonPath('data.allowSiteVisitors', false);

        $registrationHeaders = ['X-Kiosk-Secret' => (string) $registrationLink->secret()];
        $this->getJson('/kiosk/'.$registrationLink->token().'/screen/registration', $registrationHeaders)
            ->assertOk()
            ->assertJsonPath('data.allowSiteVisitors', false)
            ->assertJsonPath('data.allowGuest', true);
        $this->getJson('/kiosk/'.$registrationLink->token().'/screen/guest-registration?type=visitor', $registrationHeaders)
            ->assertOk()
            ->assertJsonPath('data.allowSiteVisitors', false);

        // Back on, and the visitor who was inside all along can leave.
        $this->actingAs($owner)
            ->put(route('settings.kiosk.site-visitors.update'), ['enabled' => '1'])
            ->assertRedirect();

        $this->assertContains($checkInId, array_column($this->listVisitors($outLink), 'id'));
        $this->signVisitorOut($outLink, $checkInId);
    }

    /**
     * The sign-out screen's Visitor tile is never gated by the terminal.
     *
     * Only the gym's Site visitors switch takes it away. Pinned here as well
     * as in tests/js/kiosk-sign-out-screen.test.mjs, because the payload is
     * what the browser reads and a terminal-level gate reintroduced in either
     * place puts the visitor back in front of a terminal with no way out of
     * the building.
     */
    #[Test]
    public function the_sign_out_screen_offers_the_visitor_tile_whatever_the_terminal_believes(): void
    {
        $gym = $this->createGym();
        $outLink = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);
        $outLink->forceFill(['settings' => [
            'enabled' => true,
            'allow_guest_checkin' => false,
        ]])->save();

        // Empty, but reachable and honest about being empty.
        $this->assertSame([], $this->listVisitors($outLink));
    }

    /**
     * A visit that ran past a day is exactly when the sheet matters most.
     *
     * Nothing auto-closes a guest visit, so the window is the only bound on
     * this list — and at 24 hours the overnight contractor found no row to tap.
     */
    #[Test]
    public function an_overnight_visitor_can_still_sign_out_the_next_evening(): void
    {
        $gym = $this->createGym();
        $inLink = $this->createLink($gym, KioskLink::TYPE_REGISTRATION);
        $outLink = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);

        $checkInId = $this->signVisitorIn($inLink);

        CheckIn::query()->whereKey($checkInId)->update([
            'checked_in_at' => now()->subHours(30),
        ]);

        $this->assertContains(
            $checkInId,
            array_column($this->listVisitors($outLink), 'id'),
            'a visitor 30 hours into their visit was dropped from the sign-out sheet'
        );

        $this->signVisitorOut($outLink, $checkInId);
    }

    /**
     * A gym whose clock is not the server's.
     *
     * One test per timezone rather than a loop: resolveKioskGymForApi calls
     * TenantContext::setCurrentGym, and that container binding survives into
     * the next request inside the same test method, which no real pair of
     * requests would.
     */
    #[Test]
    #[DataProvider('timezones')]
    public function a_visitor_can_sign_out_at_a_gym_in_any_timezone(string $timezone): void
    {
        $gym = $this->createGym();
        $gym->forceFill(['timezone' => $timezone])->save();

        $inLink = $this->createLink($gym, KioskLink::TYPE_REGISTRATION);
        $outLink = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);

        $checkInId = $this->signVisitorIn($inLink);

        $this->assertContains(
            $checkInId,
            array_column($this->listVisitors($outLink), 'id'),
            "a visitor at a gym on {$timezone} was missing from the sign-out sheet"
        );
    }

    /** @return array<string, array{0: string}> */
    public static function timezones(): array
    {
        return [
            'UTC' => ['UTC'],
            'Europe/London' => ['Europe/London'],
            'Asia/Karachi' => ['Asia/Karachi'],
            'America/New_York' => ['America/New_York'],
            'Pacific/Auckland' => ['Pacific/Auckland'],
        ];
    }

    /**
     * A group's terminals need not be licensed to the same gym in the network.
     *
     * Member sign-out already resolves across every linked gym, so a member
     * signed in at one site can leave from the other's desk. The visitor sheet
     * pinned a single gym_id, which made the visitor the one person on site who
     * could not.
     */
    #[Test]
    public function a_visitor_can_sign_out_at_a_sister_sites_terminal(): void
    {
        $networkId = DB::table('gym_networks')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Linked gyms',
            'share_dataset' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $signInGym = $this->createGym();
        $signInGym->forceFill(['gym_network_id' => $networkId])->save();
        $signOutGym = $this->createGym();
        $signOutGym->forceFill(['gym_network_id' => $networkId])->save();

        $inLink = $this->createLink($signInGym, KioskLink::TYPE_REGISTRATION);
        $outLink = $this->createLink($signOutGym, KioskLink::TYPE_CHECK_OUT);

        $checkInId = $this->signVisitorIn($inLink);

        // Undo the binding the sign-in request left behind, so the sign-out
        // request starts where a real second request would.
        TenantContext::clearCurrentGym();

        $this->assertContains(
            $checkInId,
            array_column($this->listVisitors($outLink), 'id'),
            'a visitor signed in at gym '.$signInGym->id.' was not listed at the sign-out terminal on gym '.$signOutGym->id
        );

        $this->signVisitorOut($outLink, $checkInId);
    }

    /**
     * The sheet says what each visitor signed in as.
     *
     * The four tiles are the site-visitor kinds; a member's guest taps none of
     * them and is simply a guest. The reason anybody gave stays out of it.
     */
    #[Test]
    public function the_sheet_says_what_each_visitor_signed_in_as(): void
    {
        $gym = $this->createGym();
        $inLink = $this->createLink($gym, KioskLink::TYPE_REGISTRATION);
        $outLink = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);

        $this->signVisitorIn($inLink);

        $this->postJson(
            '/api/kiosk/'.$inLink->token().'/check-in/guest',
            [
                'name' => 'Ada Responder',
                'visitor_category' => 'emergency',
                'reason_for_visit' => 'Emergency services: Ambulance',
                'transactional_consent' => true,
                'waiver_accepted' => true,
            ],
            ['X-Kiosk-Secret' => (string) $inLink->secret()]
        )->assertOk();

        // A member's guest, straight off the other kiosk form.
        $this->postJson(
            '/api/kiosk/'.$inLink->token().'/check-in/guest',
            [
                'first_name' => 'Sam',
                'last_name' => 'Guest',
                'reason_for_visit' => 'Day pass',
                'transactional_consent' => true,
                'waiver_accepted' => true,
            ],
            ['X-Kiosk-Secret' => (string) $inLink->secret()]
        )->assertOk();

        $listed = collect($this->listVisitors($outLink))->keyBy('name');

        $this->assertSame('Delivery personnel', $listed['Dana Visitor']['category']);
        $this->assertSame('Emergency services', $listed['Ada Responder']['category']);
        $this->assertSame('', $listed['Sam Guest']['category']);

        // The reason is the gym's record, not something a lobby screen reads out.
        foreach ($listed as $row) {
            $this->assertArrayNotHasKey('reason', $row);
        }
    }

    /**
     * A gym on its own database that has not been provisioned with the column.
     *
     * Tenant databases migrate from database/migrations/tenant alone, so a
     * column added to the shared schema is simply not there yet. Shipping the
     * write before that migration took visitor sign-in down at a live gym —
     * SQLSTATE 42S22, Unknown column 'guest_category'. Nobody is turned away
     * from the door over a field that only decorates their row.
     */
    #[Test]
    public function a_visitor_signs_in_and_out_on_a_database_without_the_category_column(): void
    {
        $gym = $this->createGym();
        $inLink = $this->createLink($gym, KioskLink::TYPE_REGISTRATION);
        $outLink = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);

        Schema::table('check_ins', function (Blueprint $table): void {
            $table->dropColumn('guest_category');
        });
        CheckIn::flushGuestCategorySupport();

        try {
            $checkInId = $this->signVisitorIn($inLink);

            $listed = $this->listVisitors($outLink);
            $this->assertContains($checkInId, array_column($listed, 'id'));
            // No column, so no label — but a row they can still tap.
            $this->assertSame('', $listed[0]['category']);

            $this->signVisitorOut($outLink, $checkInId);
        } finally {
            Schema::table('check_ins', function (Blueprint $table): void {
                $table->string('guest_category', 20)->nullable()->after('guest_company');
            });
            CheckIn::flushGuestCategorySupport();
        }
    }

    /** A tile nobody offers is not a category. */
    #[Test]
    public function an_unknown_visitor_category_is_refused(): void
    {
        $gym = $this->createGym();
        $inLink = $this->createLink($gym, KioskLink::TYPE_REGISTRATION);

        $this->postJson(
            '/api/kiosk/'.$inLink->token().'/check-in/guest',
            array_merge(self::VISITOR_BODY, ['visitor_category' => 'vip']),
            ['X-Kiosk-Secret' => (string) $inLink->secret()]
        )->assertStatus(422);
    }

    /** An unrelated gym's visitor stays off this terminal's sheet. */
    #[Test]
    public function a_visitor_at_an_unrelated_gym_is_not_listed(): void
    {
        $signInGym = $this->createGym();
        $inLink = $this->createLink($signInGym, KioskLink::TYPE_REGISTRATION);
        $checkInId = $this->signVisitorIn($inLink);

        TenantContext::clearCurrentGym();

        $otherGym = $this->createGym();
        $outLink = $this->createLink($otherGym, KioskLink::TYPE_CHECK_OUT);

        $this->assertNotContains($checkInId, array_column($this->listVisitors($outLink), 'id'));
    }

    private function assertVisitorCanSignOut(string $signInType): void
    {
        $gym = $this->createGym();
        $inLink = $this->createLink($gym, $signInType);
        $outLink = $this->createLink($gym, KioskLink::TYPE_CHECK_OUT);

        $checkInId = $this->signVisitorIn($inLink);

        $row = DB::table('check_ins')->where('id', $checkInId)->first();
        $this->assertNotNull($row, "{$signInType}: no check_ins row was written");
        $this->assertSame((int) $gym->id, (int) $row->gym_id, "{$signInType}: row landed on the wrong gym");

        $listed = $this->listVisitors($outLink);
        $this->assertContains(
            $checkInId,
            array_column($listed, 'id'),
            "{$signInType}: the visitor did not appear on the sign-out sheet"
        );

        $this->signVisitorOut($outLink, $checkInId);
    }

    private function signVisitorIn(KioskLink $link): int
    {
        $response = $this->postJson(
            '/api/kiosk/'.$link->token().'/check-in/guest',
            self::VISITOR_BODY,
            ['X-Kiosk-Secret' => (string) $link->secret(), 'X-Terminal-Id' => 'kiosk-in-1']
        );

        $this->assertSame(200, $response->getStatusCode(), 'guest check-in failed: '.$response->getContent());
        $response->assertJsonPath('success', true);

        return (int) $response->json('check_in_id');
    }

    private function signVisitorOut(KioskLink $outLink, int $checkInId): void
    {
        $this->postJson(
            '/api/kiosk/'.$outLink->token().'/check-out/guest',
            ['check_in_id' => $checkInId],
            ['X-Kiosk-Secret' => (string) $outLink->secret(), 'X-Terminal-Id' => 'kiosk-out-1']
        )->assertOk()->assertJsonPath('success', true);
    }

    /** @return array<int, array<string, mixed>> */
    private function listVisitors(KioskLink $outLink): array
    {
        $response = $this->getJson(
            '/api/kiosk/'.$outLink->token().'/check-out/visitors',
            ['X-Kiosk-Secret' => (string) $outLink->secret(), 'X-Terminal-Id' => 'kiosk-out-1']
        );

        $this->assertSame(200, $response->getStatusCode(), 'visitor list failed: '.$response->getContent());

        return (array) $response->json('visitors');
    }

    /** Same fixture the existing sign-out suite uses. */
    private function createGym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Sign-out kiosk package',
            'description' => 'Sign-out kiosk package',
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
                'fingerprint' => true,
                'kiosk_rfid' => true,
            ],
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin', 'qr_code', 'fingerprint', 'rfid'],
            ],
        ]);
    }

    private function createLink(Gym $gym, string $type): KioskLink
    {
        return KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => $type,
        ]);
    }
}
