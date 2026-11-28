<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\BrandedResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Email is not unique across users: one person can be a member at one gym and
 * own another. Password reset must change the account the person asked about,
 * and the link must open on a host where that account can sign in.
 */
class PasswordResetSharedEmailTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'shared.person@example.test';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);
        // Gym::tenantBaseUrl() reads the base domain from settings first.
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');
    }

    /**
     * @return array{0: User, 1: User}
     */
    private function memberAndOwnerSharingAnEmail(): array
    {
        $memberGym = Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);
        $ownerGym = Gym::factory()->create([
            'subdomain' => 'ownersgym',
            'custom_domain' => null,
            'is_active' => true,
        ]);

        // The member row is created first so it has the lower id, which is the
        // row a plain email lookup returns.
        $member = User::factory()->member()->create([
            'gym_id' => $memberGym->id,
            'email' => self::EMAIL,
            'password' => Hash::make('MemberOld#2026'),
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $ownerGym->id,
            'email' => self::EMAIL,
            'password' => Hash::make('OwnerOld#2026'),
        ]);

        return [$member, $owner];
    }

    /**
     * Render the queued mail the way the queue worker does: with no request
     * of its own, so the URL generator falls back to APP_URL.
     */
    private function renderResetUrlAsQueueWorker(BrandedResetPasswordNotification $notification, User $notifiable): string
    {
        app('url')->setRequest(Request::create((string) config('app.url')));

        return (string) ($notification->toMail($notifiable)->viewData['resetUrl'] ?? '');
    }

    #[Test]
    public function gym_forgot_password_emails_the_owner_not_a_member_at_another_gym_with_the_same_email(): void
    {
        [$member, $owner] = $this->memberAndOwnerSharingAnEmail();
        Notification::fake();

        $this->post('/forgot-password', [
            'email' => self::EMAIL,
            'surface' => 'gym',
        ])->assertRedirect();

        Notification::assertSentTo($owner, BrandedResetPasswordNotification::class);
        Notification::assertNotSentTo($member, BrandedResetPasswordNotification::class);
    }

    #[Test]
    public function gym_reset_changes_the_owner_password_and_leaves_the_member_alone(): void
    {
        [$member, $owner] = $this->memberAndOwnerSharingAnEmail();

        // Tokens are stored per email, so this token is the one either account's link carries.
        $token = Password::broker()->createToken($owner);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => self::EMAIL,
            'password' => 'OwnerNew#2026x',
            'password_confirmation' => 'OwnerNew#2026x',
            'surface' => 'gym',
        ])->assertRedirect();

        $this->assertTrue(Hash::check('OwnerNew#2026x', (string) $owner->fresh()->password));
        $this->assertTrue(Hash::check('MemberOld#2026', (string) $member->fresh()->password));
    }

    #[Test]
    public function the_emailed_link_resets_the_account_it_was_sent_for(): void
    {
        [$member, $owner] = $this->memberAndOwnerSharingAnEmail();
        Notification::fake();

        $this->post('/forgot-password', [
            'email' => self::EMAIL,
            'surface' => 'gym',
        ]);

        $sent = Notification::sent($owner, BrandedResetPasswordNotification::class)->first();
        $this->assertInstanceOf(BrandedResetPasswordNotification::class, $sent);

        $resetUrl = $this->renderResetUrlAsQueueWorker($sent, $owner);
        parse_str((string) parse_url($resetUrl, PHP_URL_QUERY), $query);
        $token = basename((string) parse_url($resetUrl, PHP_URL_PATH));

        $this->assertSame($owner->uuid, $query['account'] ?? null);

        $this->get($resetUrl)->assertOk()
            ->assertSee('name="account" value="' . $owner->uuid . '"', false);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $query['email'] ?? '',
            'surface' => $query['surface'] ?? '',
            'account' => $query['account'] ?? '',
            'password' => 'OwnerNew#2026x',
            'password_confirmation' => 'OwnerNew#2026x',
        ])->assertRedirect();

        $this->assertTrue(Hash::check('OwnerNew#2026x', (string) $owner->fresh()->password));
        $this->assertTrue(Hash::check('MemberOld#2026', (string) $member->fresh()->password));
    }

    #[Test]
    public function admin_sent_reset_link_goes_to_the_chosen_account(): void
    {
        [$member, $owner] = $this->memberAndOwnerSharingAnEmail();
        Notification::fake();

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $this->actingAs($admin)
            ->postJson(route('admin.users.send-reset-link', $owner, false))
            ->assertOk();

        $sent = Notification::sent($owner, BrandedResetPasswordNotification::class)->first();
        $this->assertInstanceOf(BrandedResetPasswordNotification::class, $sent);
        Notification::assertNotSentTo($member, BrandedResetPasswordNotification::class);

        $resetUrl = $this->renderResetUrlAsQueueWorker($sent, $owner);
        parse_str((string) parse_url($resetUrl, PHP_URL_QUERY), $query);
        $this->assertSame($owner->uuid, $query['account'] ?? null);
    }

    #[Test]
    public function member_reset_link_opens_on_the_gym_host_the_member_used(): void
    {
        config(['cluster.node_role' => 'client']);
        [$member] = $this->memberAndOwnerSharingAnEmail();
        Notification::fake();

        $this->post('http://flexfitness.gyms.software/forgot-password', [
            'email' => self::EMAIL,
            'surface' => 'member',
        ])->assertRedirect();

        $sent = Notification::sent($member, BrandedResetPasswordNotification::class)->first();
        $this->assertInstanceOf(BrandedResetPasswordNotification::class, $sent);

        $resetUrl = $this->renderResetUrlAsQueueWorker($sent, $member);

        $this->assertStringStartsWith('http://flexfitness.gyms.software/reset-password/', $resetUrl);
    }

    #[Test]
    public function member_reset_link_sent_from_the_platform_host_uses_the_members_gym_host(): void
    {
        [$member] = $this->memberAndOwnerSharingAnEmail();
        Notification::fake();

        Password::sendResetLink(['email' => self::EMAIL, 'id' => $member->id]);

        $sent = Notification::sent($member, BrandedResetPasswordNotification::class)->first();
        $this->assertInstanceOf(BrandedResetPasswordNotification::class, $sent);

        $resetUrl = $this->renderResetUrlAsQueueWorker($sent, $member);

        $this->assertStringStartsWith('https://flexfitness.gyms.software/reset-password/', $resetUrl);
    }

    #[Test]
    public function member_reset_finished_on_the_platform_host_sends_them_to_their_gym_sign_in(): void
    {
        [$member] = $this->memberAndOwnerSharingAnEmail();
        $token = Password::broker()->createToken($member);

        $response = $this->post('https://gyms.software/reset-password', [
            'token' => $token,
            'email' => self::EMAIL,
            'surface' => 'member',
            'account' => $member->uuid,
            'password' => 'MemberNew#2026x',
            'password_confirmation' => 'MemberNew#2026x',
        ]);

        $response->assertRedirect('https://flexfitness.gyms.software/member/login');
        $this->assertTrue(Hash::check('MemberNew#2026x', (string) $member->fresh()->password));
    }

    #[Test]
    public function a_link_naming_an_account_with_a_different_email_changes_nothing(): void
    {
        [$member, $owner] = $this->memberAndOwnerSharingAnEmail();
        $stranger = User::factory()->member()->create([
            'gym_id' => $member->gym_id,
            'email' => 'someone.else@example.test',
            'password' => Hash::make('StrangerOld#2026'),
        ]);

        $token = Password::broker()->createToken($owner);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => self::EMAIL,
            'account' => (string) $stranger->uuid,
            'password' => 'Hijacked#2026x',
            'password_confirmation' => 'Hijacked#2026x',
            'surface' => 'gym',
        ])->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('OwnerOld#2026', (string) $owner->fresh()->password));
        $this->assertTrue(Hash::check('MemberOld#2026', (string) $member->fresh()->password));
        $this->assertTrue(Hash::check('StrangerOld#2026', (string) $stranger->fresh()->password));
    }

    #[Test]
    public function a_link_naming_an_account_that_does_not_exist_changes_nothing(): void
    {
        [$member, $owner] = $this->memberAndOwnerSharingAnEmail();
        $token = Password::broker()->createToken($owner);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => self::EMAIL,
            'account' => '00000000-0000-4000-8000-000000000000',
            'password' => 'Hijacked#2026x',
            'password_confirmation' => 'Hijacked#2026x',
            'surface' => 'gym',
        ])->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('OwnerOld#2026', (string) $owner->fresh()->password));
        $this->assertTrue(Hash::check('MemberOld#2026', (string) $member->fresh()->password));
    }

    /**
     * On the admin node one session cookie covers every gym's host, so a
     * member portal session at one gym is still open while the same person
     * resets the password for their account at another gym.
     *
     * @return array<string, int>
     */
    private function openMemberSession(User $member): array
    {
        return [Auth::guard('member')->getName() => $member->id];
    }

    #[Test]
    public function gym_forgot_password_emails_the_owner_while_their_member_session_is_open(): void
    {
        [$member, $owner] = $this->memberAndOwnerSharingAnEmail();
        Notification::fake();

        $this->withSession($this->openMemberSession($member))
            ->post('/forgot-password', [
                'email' => self::EMAIL,
                'surface' => 'gym',
            ])->assertRedirect();

        Notification::assertSentTo($owner, BrandedResetPasswordNotification::class);
        Notification::assertNotSentTo($member, BrandedResetPasswordNotification::class);
    }

    #[Test]
    public function the_owner_reset_link_opens_while_their_member_session_is_open(): void
    {
        [$member, $owner] = $this->memberAndOwnerSharingAnEmail();
        $token = Password::broker()->createToken($owner);

        $this->withSession($this->openMemberSession($member))
            ->get('/reset-password/' . $token . '?' . http_build_query([
                'email' => self::EMAIL,
                'surface' => 'gym',
                'account' => (string) $owner->uuid,
            ]))
            ->assertOk();
    }

    #[Test]
    public function the_owner_reset_form_changes_the_password_while_their_member_session_is_open(): void
    {
        [$member, $owner] = $this->memberAndOwnerSharingAnEmail();
        $token = Password::broker()->createToken($owner);

        $this->withSession($this->openMemberSession($member))
            ->post('/reset-password', [
                'token' => $token,
                'email' => self::EMAIL,
                'surface' => 'gym',
                'account' => (string) $owner->uuid,
                'password' => 'OwnerNew#2026x',
                'password_confirmation' => 'OwnerNew#2026x',
            ])->assertRedirect();

        $this->assertTrue(Hash::check('OwnerNew#2026x', (string) $owner->fresh()->password));
        $this->assertTrue(Hash::check('MemberOld#2026', (string) $member->fresh()->password));
    }
}
