<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\LoginIpBlock;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\PosRegister;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A POS terminal is a tablet standing in for the register at the desk, so it
 * opens the till at /pos and whoever is working it signs in there. The licence
 * still lives on a kiosk link, but the tablet is never sent to a kiosk page on
 * a token.
 *
 * The same till is where staff are sent when they press "renew on the till" on
 * a member's membership, so the second half of this file follows that handoff
 * from the button to the extended membership row.
 */
class PosTerminalOpensStaffTillTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        // Pinned so the expected address below is the one a gym would see.
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');
    }

    #[Test]
    public function the_terminals_page_points_a_pos_licence_at_the_till(): void
    {
        [, $owner, $link] = $this->gymWithPosLicence();

        $response = $this->actingAs($owner)->get(route('settings.kiosk.links.index'));

        $response->assertOk();
        // The full link: the till is not in the menu, so the link has to open
        // the till on its own, and it carries the licence secret to do so.
        $response->assertSee('https://premium-fitness.gyms.software/pos?secret='.rawurlencode((string) $link->secret()), false);
        $this->assertStringNotContainsString(
            '/kiosk/'.$link->short_code,
            $response->getContent(),
            'a POS tablet is not sent to a kiosk page on a token'
        );
    }

    // ── The till is not in the menu ──────────────────────────────────────

    #[Test]
    public function the_till_is_not_in_the_staff_menu(): void
    {
        [, $owner] = $this->gymWithPosLicence();

        $response = $this->actingAs($owner)->get(route('dashboard'));

        $response->assertOk();

        // The menu is React, fed from a JSON attribute, so slashes arrive escaped.
        $html = $response->getContent();
        $this->assertStringNotContainsString('POS Till Terminal', $html);
        $this->assertStringNotContainsString('\/pos&quot;', $html);
        $this->assertStringNotContainsString('\/pos"', $html);
        // The shop stays.
        $this->assertStringContainsString('\/pos\/products', $html);
    }

    #[Test]
    public function an_owner_who_types_the_till_address_is_sent_to_the_terminals_page_for_the_link(): void
    {
        [$gym, $owner] = $this->gymWithPosLicence();
        $till = $this->tillFor($gym);

        $this->actingAs($owner)
            ->get('https://premium-fitness.gyms.software/pos')
            ->assertRedirect(route('settings.kiosk.links.index'))
            ->assertSessionHas('error');

        $this->actingAs($owner)
            ->get('https://premium-fitness.gyms.software/pos/registers/'.$till->id)
            ->assertRedirect(route('settings.kiosk.links.index'));
    }

    #[Test]
    public function front_desk_staff_without_the_link_are_told_to_ask_for_it(): void
    {
        [$gym] = $this->gymWithPosLicence();

        $desk = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => User::ROLE_GYM_FRONT_DESK,
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $this->actingAs($desk)
            ->get('https://premium-fitness.gyms.software/pos')
            ->assertForbidden();
    }

    #[Test]
    public function the_terminal_link_opens_the_till_for_signed_in_staff_as_themselves(): void
    {
        [$gym, $owner, $link] = $this->gymWithPosLicence();
        $till = $this->tillFor($gym);

        // The secret is dropped from the address once it has been read.
        $this->actingAs($owner)
            ->get('https://premium-fitness.gyms.software/pos?secret='.$link->secret())
            ->assertRedirect('https://premium-fitness.gyms.software/pos')
            ->assertCookieMissing('pos_terminal_auth');

        $this->assertAuthenticatedAs($owner, 'web');

        $this->get('https://premium-fitness.gyms.software/pos')
            ->assertRedirect(route('pos.register', ['register' => $till->id]));

        // Their own session, not a terminal one: the rest of the portal is
        // still theirs, and the till treats them as a desk computer.
        $this->get('https://premium-fitness.gyms.software/dashboard')->assertOk();
        $this->get('https://premium-fitness.gyms.software/pos/registers/'.$till->id)
            ->assertOk()
            ->assertSee('data-pos-terminal-session="0"', false);
    }

    #[Test]
    public function the_terminal_link_keeps_the_rest_of_its_query_for_the_till(): void
    {
        [, $owner, $till, $membership, , $link] = $this->gymWithTill();

        $this->actingAs($owner)
            ->get(route('pos.index', ['renew_membership_id' => $membership->id, 'secret' => $link->secret()]))
            ->assertRedirect(route('pos.index', ['renew_membership_id' => $membership->id]));

        $this->get(route('pos.index', ['renew_membership_id' => $membership->id]))
            ->assertRedirect(route('pos.register', [
                'register' => $till->id,
                'renew_membership_id' => (string) $membership->id,
            ]));
    }

    #[Test]
    public function a_wrong_secret_on_the_link_does_not_open_the_till_for_signed_in_staff(): void
    {
        [, $owner] = $this->gymWithPosLicence();

        $this->actingAs($owner)
            ->get('https://premium-fitness.gyms.software/pos?secret=not-the-secret')
            ->assertRedirect(route('settings.kiosk.links.index'));
    }

    #[Test]
    public function rotating_the_licence_closes_the_till_a_staff_member_opened_from_its_old_link(): void
    {
        [, $owner, $link] = $this->gymWithPosLicence();

        $this->openTillFromLink($owner, $link);
        $this->get('https://premium-fitness.gyms.software/pos')->assertOk();

        // What rotating the licence does to the row: a new secret.
        $link->forceFill([
            'secret_hash' => hash('sha256', 'a-new-secret'),
            'secret_encrypted' => Crypt::encryptString('a-new-secret'),
        ])->save();

        $this->get('https://premium-fitness.gyms.software/pos')
            ->assertRedirect(route('settings.kiosk.links.index'));

        // Still signed in as themselves: only the till closed.
        $this->assertAuthenticatedAs($owner, 'web');
    }

    #[Test]
    public function a_browser_with_nobody_signed_in_is_signed_in_as_the_till_account_by_the_link(): void
    {
        [, $owner, $link] = $this->gymWithPosLicence();

        $this->get('https://premium-fitness.gyms.software/pos?secret='.$link->secret())
            ->assertRedirect('https://premium-fitness.gyms.software/pos')
            ->assertCookie('pos_terminal_auth');

        $this->assertAuthenticatedAs($owner, 'web');

        // And is a terminal session, held to the till like a paired tablet.
        $this->get('https://premium-fitness.gyms.software/dashboard')
            ->assertRedirect('https://premium-fitness.gyms.software/pos');
    }

    #[Test]
    public function pairing_hands_the_tablet_the_till_url(): void
    {
        [, $owner, $link] = $this->gymWithPosLicence();

        $start = $this->postJson('/api/kiosk/pairing', [
            'kiosk_type' => 'pos',
            'device' => ['model' => 'rk3566_r', 'app_version' => '1.0.2-pos'],
        ])->assertCreated();

        $code = (string) $start->json('code');

        $this->actingAs($owner)
            ->from(route('settings.kiosk.links.index'))
            ->post(route('settings.kiosk.links.pair', ['type' => KioskLink::TYPE_POS]), [
                'link_id' => $link->id,
                'kiosk_key' => $code,
            ])
            ->assertSessionHas('success');

        $poll = $this->getJson('/api/kiosk/pairing/'.$code.'?poll_token='.$start->json('poll_token'))
            ->assertOk()
            ->assertJsonPath('status', 'claimed')
            ->assertJsonPath('kiosk.type', KioskLink::TYPE_POS);

        $this->assertSame('https://premium-fitness.gyms.software/pos', (string) $poll->json('kiosk.url'));
    }

    #[Test]
    public function a_tablet_that_opens_the_till_cold_is_asked_to_sign_in(): void
    {
        $this->gymWithPosLicence();

        // Not a 404: the tablet shows the sign-in page, and the cashier's own
        // account is what the sale is recorded against.
        $this->get('https://premium-fitness.gyms.software/pos')
            ->assertRedirectContains('/gym/login');
    }

    // ── A paired tablet signs itself in ──────────────────────────────────

    #[Test]
    public function a_paired_tablet_opens_the_till_with_its_licence_secret(): void
    {
        [, $owner, $link] = $this->gymWithPosLicence();

        $this->withHeader('X-Kiosk-Secret', (string) $link->secret())
            ->get('https://premium-fitness.gyms.software/pos')
            ->assertRedirect('https://premium-fitness.gyms.software/pos')
            ->assertCookie('pos_terminal_auth');

        $this->assertAuthenticatedAs($owner, 'web');
    }

    #[Test]
    public function a_tablet_whose_session_ran_out_is_signed_back_in_from_its_cookie(): void
    {
        [, $owner, $link] = $this->gymWithPosLicence();

        $cookie = json_encode(['id' => $link->id, 'secret_hash' => $link->secret_hash]);

        // No header this time: the app only sends it on its first request.
        $this->withCookie('pos_terminal_auth', $cookie)
            ->get('https://premium-fitness.gyms.software/pos')
            ->assertRedirect('https://premium-fitness.gyms.software/pos');

        $this->assertAuthenticatedAs($owner, 'web');
    }

    #[Test]
    public function signing_out_on_the_tablet_lands_back_on_the_till(): void
    {
        [, $owner, $link] = $this->gymWithPosLicence();

        $cookie = json_encode(['id' => $link->id, 'secret_hash' => $link->secret_hash]);

        $this->withCookie('pos_terminal_auth', $cookie)
            ->get('https://premium-fitness.gyms.software/gym/login')
            ->assertRedirect('https://premium-fitness.gyms.software/pos');

        $this->assertAuthenticatedAs($owner, 'web');
    }

    #[Test]
    public function a_tablet_session_is_held_to_the_till(): void
    {
        [, , $link] = $this->gymWithPosLicence();

        $this->withHeader('X-Kiosk-Secret', (string) $link->secret())
            ->get('https://premium-fitness.gyms.software/pos');

        $this->flushHeaders();

        $this->get('https://premium-fitness.gyms.software/dashboard')
            ->assertRedirect('https://premium-fitness.gyms.software/pos');
    }

    #[Test]
    public function a_restarted_tablet_takes_its_own_till_back_but_a_second_device_is_still_stopped(): void
    {
        [$gym, , $link] = $this->gymWithPosLicence();

        $till = PosRegister::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front desk',
            'code' => 'FD'.strtoupper(Str::random(3)),
            'is_active' => true,
        ]);

        $this->withHeader('X-Kiosk-Secret', (string) $link->secret())
            ->get('https://premium-fitness.gyms.software/pos');
        $this->flushHeaders();

        $claim = 'https://premium-fitness.gyms.software/pos/register/'.$till->id.'/session/claim';

        $this->postJson($claim, ['session_instance_id' => 'tab_before', 'device_id' => 'tablet-1'])->assertOk();

        // The app was restarted: a new page, the same tablet, well inside the
        // 90 seconds the first page still counts as live.
        $this->postJson($claim, ['session_instance_id' => 'tab_after', 'device_id' => 'tablet-1'])->assertOk();

        $this->postJson($claim, ['session_instance_id' => 'tab_elsewhere', 'device_id' => 'laptop-9'])
            ->assertStatus(409);
    }

    #[Test]
    public function the_till_page_tells_a_paired_tablet_it_is_one(): void
    {
        [$gym, , $link] = $this->gymWithPosLicence();
        $till = $this->tillFor($gym);

        $this->withHeader('X-Kiosk-Secret', (string) $link->secret())
            ->get('https://premium-fitness.gyms.software/pos');
        $this->flushHeaders();

        // The till hides "Open shift" on a paired tablet signed in as the
        // owner, so cashiers are never asked for the owner's till PIN.
        $this->get('https://premium-fitness.gyms.software/pos/registers/'.$till->id)
            ->assertOk()
            ->assertSee('data-pos-terminal-session="1"', false);
    }

    #[Test]
    public function the_till_page_on_a_desk_computer_is_not_a_paired_tablet(): void
    {
        [$gym, $owner, $link] = $this->gymWithPosLicence();
        $till = $this->tillFor($gym);

        $this->openTillFromLink($owner, $link);

        $this->get('https://premium-fitness.gyms.software/pos/registers/'.$till->id)
            ->assertOk()
            ->assertSee('data-pos-terminal-session="0"', false);
    }

    #[Test]
    public function a_wrong_or_revoked_secret_still_gets_the_sign_in_page(): void
    {
        [, , $link] = $this->gymWithPosLicence();

        $this->withHeader('X-Kiosk-Secret', 'not-the-secret')
            ->get('https://premium-fitness.gyms.software/pos')
            ->assertRedirectContains('/gym/login');

        $secret = (string) $link->secret();
        $link->forceFill(['revoked_at' => now()])->save();

        $this->withHeader('X-Kiosk-Secret', $secret)
            ->get('https://premium-fitness.gyms.software/pos')
            ->assertRedirectContains('/gym/login');

        $this->assertGuest('web');
    }

    #[Test]
    public function revoking_the_licence_signs_the_tablet_out(): void
    {
        [, , $link] = $this->gymWithPosLicence();

        $this->withHeader('X-Kiosk-Secret', (string) $link->secret())
            ->get('https://premium-fitness.gyms.software/pos');

        $link->forceFill(['revoked_at' => now()])->save();
        $this->flushHeaders();

        $this->get('https://premium-fitness.gyms.software/pos')
            ->assertRedirect('https://premium-fitness.gyms.software/pos');

        $this->assertGuest('web');
    }

    #[Test]
    public function a_check_in_licence_secret_does_not_open_the_till(): void
    {
        [$gym] = $this->gymWithPosLicence();

        $checkIn = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'short_code' => KioskLink::generateUniqueShortCode(),
        ]);

        $this->withHeader('X-Kiosk-Secret', (string) $checkIn->secret())
            ->get('https://premium-fitness.gyms.software/pos')
            ->assertRedirectContains('/gym/login');
    }

    // ── Accounts the tablet cannot work as ───────────────────────────────
    //
    // Signing a tablet in as one of these used to send it round in circles:
    // signed in, turned away on the next request, signed straight back in.
    // The sign-in page was caught in the same loop, so nobody could use it.

    #[Test]
    public function a_deleted_first_owner_is_passed_over_for_the_gyms_next_owner(): void
    {
        [$gym, $firstOwner, $link] = $this->gymWithPosLicence();

        $newOwner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        // Support replaced the owner. The old account is soft-deleted and the
        // session can never load it again.
        $firstOwner->delete();

        $this->withHeader('X-Kiosk-Secret', (string) $link->secret())
            ->get('https://premium-fitness.gyms.software/pos')
            ->assertRedirect('https://premium-fitness.gyms.software/pos');

        $this->assertAuthenticatedAs($newOwner, 'web');
    }

    #[Test]
    public function with_its_only_owner_deleted_the_tablet_shows_the_sign_in_page(): void
    {
        [, $owner, $link] = $this->gymWithPosLicence();
        $owner->delete();

        $cookie = json_encode(['id' => $link->id, 'secret_hash' => $link->secret_hash]);

        // A cashier can sign in by hand here instead of watching it bounce.
        $this->withCookie('pos_terminal_auth', $cookie)
            ->get('https://premium-fitness.gyms.software/gym/login')
            ->assertOk();

        $this->assertGuest('web');
    }

    #[Test]
    public function an_owner_who_must_change_their_password_is_not_signed_in_on_the_tablet(): void
    {
        [, $owner, $link] = $this->gymWithPosLicence();
        $owner->forceFill(['must_change_password' => true])->save();

        // The till would send them to their profile, and a till session is
        // held away from every page but the till.
        $this->withHeader('X-Kiosk-Secret', (string) $link->secret())
            ->get('https://premium-fitness.gyms.software/pos')
            ->assertRedirectContains('/gym/login');

        $this->assertGuest('web');
    }

    #[Test]
    public function a_tablet_on_a_blocked_address_is_not_signed_in(): void
    {
        [, , $link] = $this->gymWithPosLicence();

        LoginIpBlock::block('127.0.0.1');

        $this->withHeader('X-Kiosk-Secret', (string) $link->secret())
            ->get('https://premium-fitness.gyms.software/pos')
            ->assertRedirectContains('/gym/login');

        $this->assertGuest('web');
    }

    // ── "Renew on the till" ──────────────────────────────────────────────

    #[Test]
    public function renewing_a_membership_sends_staff_to_the_till_with_the_membership_on_the_link(): void
    {
        [, $owner, , $membership] = $this->gymWithTill();

        $this->actingAs($owner)
            ->postJson(route('memberships.renew', ['membership' => $membership->id]))
            ->assertOk()
            ->assertJsonPath('redirect', route('pos.index', ['renew_membership_id' => $membership->id]));
    }

    #[Test]
    public function the_till_opens_that_renewal_with_the_member_and_their_plan_already_on_the_sale(): void
    {
        [, $owner, $till, $membership, $member, $link] = $this->gymWithTill();

        // The desk computer has the till open from its terminal link.
        $this->openTillFromLink($owner, $link);

        // One till, so the chooser sends them straight to it — and has to take
        // the renewal with it, or they arrive at an empty basket.
        $this->actingAs($owner)
            ->get(route('pos.index', ['renew_membership_id' => $membership->id]))
            ->assertRedirect(route('pos.register', [
                'register' => $till->id,
                'renew_membership_id' => (string) $membership->id,
            ]));

        $page = $this->actingAs($owner)->get(route('pos.register', [
            'register' => $till->id,
            'renew_membership_id' => $membership->id,
        ]));

        $page->assertOk();

        $deepLink = $this->deepLinkOn($page->getContent());

        $this->assertSame($membership->id, $deepLink['renewal']['membership_id']);
        $this->assertNull($deepLink['problem']);
        // The member is attached, because the server refuses a renewal whose
        // customer is not the membership's owner.
        $this->assertSame($member->id, $deepLink['renewal']['customer']['id']);
        // Priced from the plan, not from anything the browser sent. Cast
        // because a round number comes back through JSON as an int.
        $this->assertSame(50.0, (float) $deepLink['renewal']['line']['unit_price']);
        $this->assertStringContainsString('Monthly', $deepLink['renewal']['line']['name']);
    }

    #[Test]
    public function the_till_will_not_open_a_renewal_for_another_gyms_member(): void
    {
        [, $owner, $till, , , $link] = $this->gymWithTill();
        [, , , $otherGymsMembership] = $this->gymWithTill('rival-fitness');

        $this->openTillFromLink($owner, $link);

        $page = $this->actingAs($owner)->get(route('pos.register', [
            'register' => $till->id,
            'renew_membership_id' => $otherGymsMembership->id,
        ]));

        $page->assertOk();

        $deepLink = $this->deepLinkOn($page->getContent());

        $this->assertNull($deepLink['renewal']);
        $this->assertNotNull($deepLink['problem']);
    }

    #[Test]
    public function a_renewal_paid_at_the_till_extends_the_membership_instead_of_writing_a_second_one(): void
    {
        [$gym, $owner, $till, $membership, $member] = $this->gymWithTill();

        $plan = $membership->membership_plan_id;

        // What the till posts once the cashier has taken the cash: the same
        // cart the deep link seeded, with the membership id riding alongside
        // it. Drop that id and this sale writes a SECOND membership row and
        // leaves the expired one alone, which is the whole reason it is here.
        $this->actingAs($owner)->postJson(
            '/pos/register/'.$till->id.'/orders/checkout',
            [
                'cart_id' => 'cart-'.Str::random(10),
                'customer_id' => $member->id,
                'renew_membership_id' => $membership->id,
                'items' => [[
                    'membership_plan_id' => $plan,
                    'product_name' => 'Membership renewal - Monthly',
                    'item_type' => 'membership',
                    'quantity' => 1,
                    'unit_price' => 50.00,
                    'tax_rate_percent' => 0,
                ]],
                'total' => 50.00,
                'payments' => [[
                    'method' => 'cash',
                    'amount' => 50.00,
                    'tendered' => 50.00,
                ]],
            ]
        )->assertOk()->assertJson(['ok' => true]);

        $this->assertSame(
            1,
            Membership::query()->where('user_id', $member->id)->count(),
            'the renewal extended the membership rather than writing a second one'
        );

        $membership->refresh();
        $this->assertFalse($membership->isOverdue());
        $this->assertNotNull($membership->last_payment_date);
        $this->assertSame('cash', $membership->payment_method);

        $this->assertDatabaseHas('transactions', [
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'payment_status' => 'paid',
        ]);
    }

    /**
     * The deep link the till was handed, read back off the rendered page the
     * way the client reads it — `data-pos-deep-link` on the mount node.
     *
     * @return array<string, mixed>
     */
    private function deepLinkOn(string $html): array
    {
        $matched = preg_match('/data-pos-deep-link="([^"]*)"/', $html, $matches);

        $this->assertSame(1, $matched, 'the page carried no deep link for the till to read');

        $decoded = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);

        $this->assertIsArray($decoded, 'the deep link was not readable JSON');

        return $decoded;
    }

    /**
     * A gym with the till switched on, one register, and one member whose
     * membership is overdue — the state somebody presses "renew on the till"
     * in.
     *
     * @return array{0: Gym, 1: User, 2: PosRegister, 3: Membership, 4: User, 5: KioskLink}
     */
    private function gymWithTill(string $subdomain = 'premium-fitness'): array
    {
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
            'features' => ['epos' => true, 'kiosk' => true, 'kiosk_pos_enabled' => true],
            'limits' => ['kiosk_pos_licenses' => 1],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'currency' => 'GBP',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'subdomain' => $subdomain,
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $till = PosRegister::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front desk',
            'code' => 'FD'.strtoupper(Str::random(3)),
            'is_active' => true,
        ]);

        $plan = MembershipPlan::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Monthly',
            'price' => 50,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
        ]);

        $membership = Membership::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'start_date' => now()->subMonth()->toDateString(),
            'next_billing_date' => now()->subDay()->toDateString(),
            'auto_renew' => true,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
            'short_code' => KioskLink::generateUniqueShortCode(),
            'settings' => ['enabled' => true],
        ]);

        return [$gym, $owner, $till, $membership->refresh(), $member, $link];
    }

    /**
     * What a staff member does on the desk computer: opens the POS terminal
     * link from the Terminals page while signed in as themselves.
     */
    private function openTillFromLink(User $staff, KioskLink $link): void
    {
        $this->actingAs($staff)
            ->get(route('pos.index', ['secret' => $link->secret()]))
            ->assertRedirect(route('pos.index'));
    }

    private function tillFor(Gym $gym): PosRegister
    {
        return PosRegister::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front desk',
            'code' => 'FD'.strtoupper(Str::random(3)),
            'is_active' => true,
        ]);
    }

    /**
     * @return array{0: Gym, 1: User, 2: KioskLink}
     */
    private function gymWithPosLicence(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Terminal package',
            'description' => 'Terminal package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_pos_enabled' => true,
                'epos' => true,
            ],
            'limits' => [
                'kiosk_signin_register_licenses' => 1,
                'kiosk_pos_licenses' => 1,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'subdomain' => 'premium-fitness',
            'kiosk_settings' => ['enabled' => true, 'check_in_methods' => ['pin', 'qr_code']],
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
            'short_code' => KioskLink::generateUniqueShortCode(),
            'settings' => ['enabled' => true],
        ]);

        return [$gym, $owner, $link];
    }
}
