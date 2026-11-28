<?php

namespace Tests\Feature;

use App\Mail\ReachCampaignMail;
use App\Models\Gym;
use App\Models\GymInvitation;
use App\Models\ReachEmailTemplate;
use App\Models\User;
use App\Services\EmailNotificationSettingsService;
use App\Services\ReachEmailTemplateLibrary;
use App\Services\SignupAvailabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Admin → Gyms → Invite Gym, the item in the sidebar's GYMS menu.
 */
class AdminGymInvitationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        config()->set('app.soft_maintenance_mode', false);
        Mail::fake();
    }

    #[Test]
    public function the_dialog_offers_platform_templates_with_the_invitation_starter_first_choice(): void
    {
        $admin = User::factory()->softwareAdmin()->create();

        $response = $this->actingAs($admin)
            ->getJson(route('admin.gyms.invitations.options'))
            ->assertOk();

        $starter = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->where('name', ReachEmailTemplateLibrary::GYM_INVITATION_TEMPLATE_NAME)
            ->firstOrFail();

        $response->assertJsonPath('defaultTemplateUuid', $starter->uuid);
        $this->assertContains($starter->uuid, array_column($response->json('templates'), 'uuid'));

        // Opening it again does not make a second copy.
        $this->actingAs($admin)->getJson(route('admin.gyms.invitations.options'))->assertOk();
        $this->assertSame(1, ReachEmailTemplate::query()->withoutGlobalScope('gym')
            ->where('name', ReachEmailTemplateLibrary::GYM_INVITATION_TEMPLATE_NAME)->count());
    }

    public static function previousInvitationDesigns(): array
    {
        return [
            'original' => ['gym-invitation-original.html'],
            'blue logo' => ['gym-invitation-blue-logo.html'],
            'light logo' => ['gym-invitation-light-logo.html'],
            'premium' => ['gym-invitation-premium.html'],
            'VIP' => ['gym-invitation-vip.html'],
        ];
    }

    #[Test]
    #[DataProvider('previousInvitationDesigns')]
    public function opening_the_dialog_refreshes_the_original_starter_without_changing_its_subject(string $fixture): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $template = ReachEmailTemplate::create([
            'gym_id' => null,
            'name' => ReachEmailTemplateLibrary::GYM_INVITATION_TEMPLATE_NAME,
            'subject' => 'A personal invitation for {{gym_name}}',
            'html' => file_get_contents(base_path('tests/Fixtures/email/'.$fixture)),
        ]);

        $this->actingAs($admin)->getJson(route('admin.gyms.invitations.options'))
            ->assertOk()->assertJsonPath('defaultTemplateUuid', $template->uuid);

        $template->refresh();
        $this->assertStringContainsString('alt="Gyms.Software"', $template->html);
        $this->assertSame(ReachEmailTemplateLibrary::gymInvitationTemplate()['html'], $template->html);
        $this->assertSame('A personal invitation for {{gym_name}}', $template->subject);
    }

    #[Test]
    #[DataProvider('previousInvitationDesigns')]
    public function opening_the_dialog_preserves_custom_html_and_saved_editor_designs(string $fixture): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $original = file_get_contents(base_path('tests/Fixtures/email/'.$fixture));

        foreach ([[$original.'<!-- Custom content -->', null], [$original, ['version' => 1]]] as [$html, $state]) {
            $template = ReachEmailTemplate::create([
                'gym_id' => null,
                'name' => ReachEmailTemplateLibrary::GYM_INVITATION_TEMPLATE_NAME,
                'subject' => 'Custom invitation',
                'html' => $html,
                'editor_state_json' => $state,
            ]);

            $this->actingAs($admin)->getJson(route('admin.gyms.invitations.options'))->assertOk();

            $template->refresh();
            $this->assertSame($html, $template->html);
            $this->assertSame($state, $template->editor_state_json);
            $this->assertSame('Custom invitation', $template->subject);
            $template->delete();
        }
    }

    #[Test]
    #[DataProvider('previousInvitationDesigns')]
    public function sending_an_original_starter_refreshes_it_even_if_the_dialog_was_already_open(string $fixture): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $template = ReachEmailTemplate::create([
            'gym_id' => null,
            'name' => ReachEmailTemplateLibrary::GYM_INVITATION_TEMPLATE_NAME,
            'subject' => 'Welcome to {{platform_name}}',
            'html' => file_get_contents(base_path('tests/Fixtures/email/'.$fixture)),
        ]);

        $this->actingAs($admin)->postJson(route('admin.gyms.invitations.store'), [
            'email' => 'owner@example.test',
            'template_uuid' => $template->uuid,
        ])->assertOk();

        Mail::assertSent(ReachCampaignMail::class, function (ReachCampaignMail $mail): bool {
            $this->assertStringContainsString('alt="Gyms.Software"', $mail->htmlContent);
            $this->assertStringContainsString('/images/logo-white.png', $mail->htmlContent);
            $this->assertStringContainsString('/images/logo-black.png', $mail->htmlContent);
            $this->assertStringNotContainsString('{{', $mail->htmlContent);
            $this->assertStringContainsString('Hi there,', $mail->htmlContent);

            return true;
        });
    }

    #[Test]
    public function an_admin_sends_the_chosen_template_with_a_working_invite_link(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['name' => 'Sam Admin']);
        $uuid = $this->actingAs($admin)->getJson(route('admin.gyms.invitations.options'))->json('defaultTemplateUuid');

        $this->actingAs($admin)
            ->postJson(route('admin.gyms.invitations.store'), [
                'email' => 'Owner@IronOak.test',
                'contact_name' => 'Jamie Rivers',
                'gym_name' => 'Iron Oak',
                'template_uuid' => $uuid,
            ])
            ->assertOk()
            ->assertJsonPath('invitation.email', 'owner@ironoak.test');

        $invitation = GymInvitation::query()->sole();
        $this->assertNotNull($invitation->sent_at);
        $this->assertSame($admin->id, $invitation->invited_by_user_id);

        Mail::assertSent(ReachCampaignMail::class, function (ReachCampaignMail $mail) use ($invitation): bool {
            $this->assertTrue($mail->hasTo('owner@ironoak.test'));
            $this->assertStringContainsString('Iron Oak', $mail->subjectLine);
            $this->assertStringContainsString('Hi Jamie Rivers,', $mail->htmlContent);
            $this->assertStringContainsString('You have been invited to set up an account for Iron Oak on', $mail->htmlContent);
            $this->assertStringContainsString('alt="Gyms.Software"', $mail->htmlContent);
            $this->assertStringContainsString('owner@ironoak.test', $mail->htmlContent);
            $this->assertStringContainsString($invitation->expires_at->format('F j, Y'), $mail->htmlContent);
            $this->assertStringNotContainsString('Sam Admin', $mail->htmlContent);
            $this->assertStringNotContainsString('{{', $mail->htmlContent);

            // The button's link carries the token whose hash was stored.
            $this->assertMatchesRegularExpression('#/register/invite/([A-Za-z0-9]+)#', $mail->htmlContent);
            preg_match('#/register/invite/([A-Za-z0-9]+)#', $mail->htmlContent, $match);
            $this->assertSame($invitation->token_hash, GymInvitation::hashToken($match[1]));

            return true;
        });
    }

    #[Test]
    public function a_template_with_tags_an_invitation_cannot_fill_is_refused(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $template = ReachEmailTemplate::create([
            'gym_id' => null,
            'name' => 'Feature news',
            'subject' => 'New: {{feature_name}}',
            'html' => '<p>Hi {{owner_first_name}}</p>',
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.gyms.invitations.store'), [
                'email' => 'owner@example.test',
                'template_uuid' => $template->uuid,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('template_uuid');

        Mail::assertNothingSent();
        $this->assertSame(0, GymInvitation::query()->count());
    }

    #[Test]
    public function an_address_that_already_owns_a_gym_is_refused(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create();
        User::factory()->gymOwner()->create(['gym_id' => $gym->id, 'email' => 'taken@example.test']);
        $uuid = $this->actingAs($admin)->getJson(route('admin.gyms.invitations.options'))->json('defaultTemplateUuid');

        $this->actingAs($admin)
            ->postJson(route('admin.gyms.invitations.store'), [
                'email' => 'taken@example.test',
                'template_uuid' => $uuid,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        Mail::assertNothingSent();
    }

    #[Test]
    public function an_invitation_is_not_reported_as_sent_when_marketing_emails_are_switched_off(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $uuid = $this->actingAs($admin)->getJson(route('admin.gyms.invitations.options'))->json('defaultTemplateUuid');

        app(EmailNotificationSettingsService::class)->setEnabled('marketing_emails', false);

        $response = $this->actingAs($admin)
            ->postJson(route('admin.gyms.invitations.store'), [
                'email' => 'nobody.told@example.test',
                'template_uuid' => $uuid,
            ])
            ->assertStatus(422)
            ->assertJsonMissingPath('invitation');

        $this->assertStringContainsString('Marketing Emails', (string) $response->json('message'));
        Mail::assertNothingSent();
        $this->assertSame(0, GymInvitation::query()->count());
    }

    #[Test]
    public function an_invitation_is_not_reported_as_sent_while_the_email_service_is_disabled(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $uuid = $this->actingAs($admin)->getJson(route('admin.gyms.invitations.options'))->json('defaultTemplateUuid');

        app(EmailNotificationSettingsService::class)->setOutboundDisabled(true);

        $response = $this->actingAs($admin)
            ->postJson(route('admin.gyms.invitations.store'), [
                'email' => 'nobody.told@example.test',
                'template_uuid' => $uuid,
            ])
            ->assertStatus(422)
            ->assertJsonMissingPath('invitation');

        $this->assertStringContainsString('email service is switched off', (string) $response->json('message'));
        Mail::assertNothingSent();
        $this->assertSame(0, GymInvitation::query()->count());
    }

    #[Test]
    public function gym_staff_cannot_send_invitations(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->getJson(route('admin.gyms.invitations.options'))
            ->assertForbidden();
    }

    #[Test]
    public function the_invite_link_opens_signup_while_closed_but_only_for_the_invited_address(): void
    {
        app(SignupAvailabilityService::class)->setOpen(false);
        $this->makeInvitation('invited@example.test', 'opensesame123');

        $this->get('/register')->assertForbidden();

        $this->get('/register/invite/opensesame123')->assertRedirect(route('register'));

        $this->get('/register')
            ->assertOk()
            ->assertSee('value="invited@example.test"', false);

        $this->postJson('/register/otp/send', [
            'email' => 'someone.else@example.test',
            'transactional_consent' => true,
        ])->assertForbidden();

        $this->postJson('/register/otp/send', [
            'email' => 'invited@example.test',
            'transactional_consent' => true,
        ])->assertOk();
    }

    #[Test]
    public function an_expired_invite_link_says_so_while_signups_are_closed(): void
    {
        app(SignupAvailabilityService::class)->setOpen(false);
        $this->makeInvitation('late@example.test', 'toolate456', now()->subDay());

        $this->get('/register/invite/toolate456')
            ->assertStatus(410)
            ->assertSee('This invitation has expired or was already used');

        $this->get('/register')->assertForbidden();
    }

    private function makeInvitation(string $email, string $token, $expiresAt = null): GymInvitation
    {
        return GymInvitation::create([
            'email' => $email,
            'token_hash' => GymInvitation::hashToken($token),
            'sent_at' => now(),
            'expires_at' => $expiresAt ?? now()->addDays(GymInvitation::LIFETIME_DAYS),
        ]);
    }
}
