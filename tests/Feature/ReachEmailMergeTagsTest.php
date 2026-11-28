<?php

namespace Tests\Feature;

use App\Jobs\SendReachEmailCampaignRecipientJob;
use App\Mail\ReachCampaignMail;
use App\Models\EmailSuppression;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\ReachAutomationSetting;
use App\Models\ReachEmailCampaign;
use App\Models\ReachEmailCampaignRecipient;
use App\Models\ReachEmailTemplate;
use App\Models\Setting;
use App\Models\User;
use App\Services\MailcastService;
use App\Services\ReachEmailPersonalization;
use App\Services\ReachEmailTemplateLibrary;
use App\Services\ReachTemplateBootstrapper;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every merge tag the Reach editors offer (and fill in the preview and the
 * test send) must be filled in the real send too. strtr leaves an unknown
 * tag in place, so members and gym owners were getting raw "{{...}}" text.
 */
class ReachEmailMergeTagsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('app.name', 'Gyms Software');
        config()->set('app.url', 'https://platform.example.test');
        config()->set('mail.from.address', 'noreply@platform.example.test');
        config()->set('cluster.cloudflare.base_domain', 'gyms.example.test');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.example.test');
    }

    protected function tearDown(): void
    {
        TenantContext::clearCurrentGym();

        parent::tearDown();
    }

    private function reachGym(array $attributes = []): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'reach-tags-'.uniqid(),
            'name' => 'Reach Tags',
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['reach_enabled' => true, 'reach' => true],
        ]);

        return Gym::factory()->create(array_merge([
            'name' => 'Iron Works',
            'subdomain' => 'ironworks',
            'custom_domain' => null,
            'website' => null,
            'email' => null,
            'gym_package_id' => $package->id,
        ], $attributes));
    }

    #[Test]
    public function a_platform_campaign_fills_the_owner_and_platform_tags(): void
    {
        Mail::fake();

        $gym = $this->reachGym();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'first_name' => 'Olivia',
            'last_name' => 'Hart',
            'email' => 'olivia@ironworks.test',
        ]);

        $starter = collect(ReachEmailTemplateLibrary::adminStarterTemplates())
            ->firstWhere('name', 'Platform Announcement');

        $campaign = ReachEmailCampaign::query()->withoutGlobalScope('gym')->create([
            'gym_id' => null,
            'name' => 'Platform news',
            'segment_key' => 'all_gym_owners',
            'subject' => $starter['subject'],
            'html' => $starter['html']
                .'<a href="{{billing_url}}">Billing</a><a href="{{login_url}}">Sign in</a>'
                .'<a href="{{unsubscribe_url}}">Unsubscribe</a> {{owner_full_name}}',
            'is_marketing' => false,
            'status' => 'queued',
            'queued_at' => now(),
        ]);
        $recipient = ReachEmailCampaignRecipient::query()->withoutGlobalScope('gym')->create([
            'gym_id' => null,
            'reach_email_campaign_id' => $campaign->id,
            'user_id' => $owner->id,
            'email' => $owner->email,
            'status' => 'pending',
        ]);

        (new SendReachEmailCampaignRecipientJob(null, $recipient->id))->handle();

        Mail::assertSent(ReachCampaignMail::class, function (ReachCampaignMail $mail): bool {
            $this->assertSame('A quick update from Gyms Software', $mail->subjectLine);
            $this->assertStringContainsString('Hi Olivia,', $mail->htmlContent);
            $this->assertStringContainsString('Olivia Hart', $mail->htmlContent);
            $this->assertStringContainsString('the owner of Iron Works on Gyms Software', $mail->htmlContent);
            $this->assertStringContainsString('href="https://ironworks.gyms.example.test/settings/billing"', $mail->htmlContent);
            $this->assertStringContainsString('href="https://ironworks.gyms.example.test/gym/login"', $mail->htmlContent);
            $this->assertStringContainsString('/email/unsubscribe?', $mail->htmlContent);
            $this->assertStringNotContainsString('{{', $mail->htmlContent);

            return true;
        });
    }

    #[Test]
    public function a_gym_campaign_fills_every_tag_the_editor_offers(): void
    {
        Mail::fake();

        $gym = $this->reachGym();
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => User::ROLE_MEMBER,
            'first_name' => 'Sam',
            'email' => 'sam@example.test',
        ]);
        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'status' => 'active',
            'start_date' => '2026-01-15',
            'end_date' => '2026-10-15',
        ]);

        // Every chip in the editor's "Insert Merge Tag" menu, plus the
        // "Expiring soon" starter an owner can start a campaign from.
        $offered = array_keys(app(MailcastService::class)->gymPreviewTokens($gym));
        $this->assertContains('login_url', $offered);
        $this->assertContains('invite_accept_url', $offered);
        $starter = collect(ReachEmailTemplateLibrary::starterTemplates())
            ->firstWhere('name', 'Membership — Expiring soon');

        $campaign = ReachEmailCampaign::query()->withoutGlobalScope('gym')->create([
            'gym_id' => $gym->id,
            'name' => 'Renew now',
            'segment_key' => 'all_members',
            'subject' => $starter['subject'],
            'html' => $starter['html'].implode(' ', array_map(fn (string $key): string => '{{'.$key.'}}', $offered))
                .'<a href="{{unsubscribe_url}}">Unsubscribe</a>',
            'status' => 'queued',
            'queued_at' => now(),
        ]);
        $recipient = ReachEmailCampaignRecipient::query()->withoutGlobalScope('gym')->create([
            'gym_id' => $gym->id,
            'reach_email_campaign_id' => $campaign->id,
            'user_id' => $member->id,
            'email' => $member->email,
            'status' => 'pending',
        ]);

        (new SendReachEmailCampaignRecipientJob($gym->id, $recipient->id))->handle();

        Mail::assertSent(ReachCampaignMail::class, function (ReachCampaignMail $mail): bool {
            $this->assertSame('Your membership expires on October 15, 2026', $mail->subjectLine);
            $this->assertStringContainsString('set to end on October 15, 2026', $mail->htmlContent);
            $this->assertStringContainsString('https://ironworks.gyms.example.test/member/login', $mail->htmlContent);
            $this->assertMatchesRegularExpression('/href="[^"]*\/email\/unsubscribe\?[^"]*signature=/', $mail->htmlContent);
            $this->assertStringNotContainsString('{{', $mail->htmlContent);

            return true;
        });
        $this->assertSame('sent', ReachEmailCampaignRecipient::query()->withoutGlobalScopes()->find($recipient->id)->status);
    }

    #[Test]
    public function an_automation_email_unsubscribe_link_works(): void
    {
        $gym = $this->reachGym();
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => User::ROLE_MEMBER,
            'email' => 'leaver@example.test',
        ]);

        $tokens = ReachEmailPersonalization::tokensForAutomation($gym, $member, null);

        $this->assertStringContainsString('/email/unsubscribe?', $tokens['unsubscribe_url']);

        // Opening the link only asks: a mail filter that fetches it must not
        // unsubscribe anyone. The button on that page posts back to the same
        // signed link, and that is what unsubscribes.
        $page = $this->get($tokens['unsubscribe_url'])->assertOk();
        $this->assertFalse(EmailSuppression::query()->where('email', 'leaver@example.test')->exists());

        $this->assertSame(1, preg_match('/<form method="post" action="([^"]+)"/', $page->getContent(), $form));
        $this->post(html_entity_decode($form[1]), ['confirm' => '1'])->assertOk();
        $this->assertTrue(EmailSuppression::query()->where('email', 'leaver@example.test')->exists());

        // A preview or test send has no member, so no real link.
        $this->assertSame('#', ReachEmailPersonalization::tokensForAutomation($gym, null, null)['unsubscribe_url']);
    }

    #[Test]
    public function the_mailcast_import_leaves_hash_colours_and_placeholder_links_alone(): void
    {
        // A new gym's templates go through this import at signup with the
        // gym's preview tokens. The preview unsubscribe link is "#", and it
        // used to be swapped back to {{unsubscribe_url}} everywhere a "#"
        // appeared, so every colour, bullet and placeholder link broke.
        config()->set('services.mailcast.enabled', true);
        config()->set('services.mailcast.base_url', 'https://mailcast.example.test');
        config()->set('services.mailcast.api_token', 'platform-token');

        $gym = $this->reachGym(["primary_color" => "#123456"]);
        $mailcast = app(MailcastService::class);
        $tokens = $mailcast->gymPreviewTokens($gym);
        $this->assertSame('#', $tokens['unsubscribe_url']);

        $imported = '<div style="background:#ffffff;color:#123456">&#8226; News'
            .' <a href="#">Read more</a>'
            .' <a href="https://ironworks.gyms.example.test/member/login">Sign in</a>'
            .' <a href="https://ironworks.gyms.example.test">Visit us</a></div>';

        Http::fake([
            'https://mailcast.example.test/api/editor/templates/import-html' => Http::response([
                'design' => ['type' => 'doc', 'version' => 1, 'body' => ['html' => $imported, 'background' => '#ffffff']],
            ], 200),
        ]);

        $result = $mailcast->buildDesignFromHtml(
            'editor-token',
            '<div style="background:#ffffff">&#8226; News <a href="#">Read more</a>'
                .' <a href="{{login_url}}">Sign in</a> <a href="{{gym_website}}">Visit us</a>'
                .' <a href="{{unsubscribe_url}}">Unsubscribe</a></div>',
            'Template',
            $tokens,
        );

        $this->assertTrue($result['success']);
        $this->assertSame('#ffffff', data_get($result, 'design.body.background'));
        $this->assertSame(
            '<div style="background:#ffffff;color:{{accent_color}}">&#8226; News'
                .' <a href="#">Read more</a>'
                .' <a href="{{login_url}}">Sign in</a>'
                .' <a href="{{gym_website}}">Visit us</a></div>',
            data_get($result, 'design.body.html'),
        );

        // Real links still go to Mailcast filled in; the unsubscribe tag is
        // left as a tag rather than a "#".
        Http::assertSent(function (HttpRequest $request): bool {
            $html = (string) data_get($request->data(), 'html');

            return str_contains($html, 'href="https://ironworks.gyms.example.test/member/login"')
                && str_contains($html, 'href="{{unsubscribe_url}}"')
                && str_contains($html, 'background:#ffffff');
        });
    }
    #[Test]
    public function gym_links_and_contact_address_never_fall_back_to_the_platform(): void
    {
        $gym = $this->reachGym();

        $tokens = ReachEmailPersonalization::tokensForAutomation($gym, null, null);
        $this->assertSame('https://ironworks.gyms.example.test', $tokens['gym_website']);
        $this->assertSame('https://ironworks.gyms.example.test', $tokens['action_url']);
        // No gym address at all: point members at the gym's site, so the
        // starters' "contact us at {{gym_email}}." line is still a sentence.
        $this->assertSame('https://ironworks.gyms.example.test', $tokens['gym_email']);

        $gym->forceFill([
            'settings' => ['mail' => ['managed_sender' => ['status' => 'provisioned', 'address' => 'ironworks@mail.example.test']]],
        ])->save();
        $this->assertSame('ironworks@mail.example.test', ReachEmailPersonalization::tokensForAutomation($gym->fresh(), null, null)['gym_email']);

        $gym->forceFill(['website' => 'https://ironworks.example.com', 'email' => 'hello@ironworks.example.com'])->save();
        $tokens = ReachEmailPersonalization::tokensForAutomation($gym->fresh(), null, null);
        $this->assertSame('https://ironworks.example.com', $tokens['gym_website']);
        $this->assertSame('hello@ironworks.example.com', $tokens['gym_email']);
    }

    #[Test]
    public function a_platform_campaign_with_a_tag_it_cannot_fill_is_not_queued(): void
    {
        Queue::fake();
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
            'is_active' => true,
        ]);
        User::factory()->gymOwner()->create([
            'gym_id' => Gym::factory()->create()->id,
            'email' => 'owner@example.test',
            'email_verified_at' => now(),
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $starters = collect(ReachEmailTemplateLibrary::adminStarterTemplates());
        $campaign = function (string $starterName) use ($starters): ReachEmailCampaign {
            $starter = $starters->firstWhere('name', $starterName);

            return ReachEmailCampaign::query()->withoutGlobalScope('gym')->create([
                'gym_id' => null,
                'name' => $starterName,
                'segment_key' => 'all_gym_owners',
                'subject' => $starter['subject'],
                'html' => $starter['html'],
                'is_marketing' => false,
                'status' => 'draft',
            ]);
        };

        // The preview fills {{feature_name}} with a sample, but there is no
        // value for it per gym owner.
        $feature = $campaign('Feature Announcement');
        $this->actingAs($admin)
            ->post(route('admin.reach.campaigns.queue', $feature->uuid))
            ->assertSessionHasErrors('campaign');

        $this->assertSame('draft', $feature->fresh()->status);
        Queue::assertNothingPushed();
        $this->assertStringContainsString('{{feature_name}}', session('errors')->first('campaign'));

        // A tag the send knows, written with spaces, only needs the spaces
        // taken out. Telling the admin to type real text would be wrong.
        $spaced = $campaign('Platform Announcement');
        $spaced->update(['html' => str_replace('{{owner_first_name}}', '{{ owner_first_name }}', (string) $spaced->html)]);
        $this->actingAs($admin)
            ->post(route('admin.reach.campaigns.queue', $spaced->uuid))
            ->assertSessionHasErrors([
                'campaign' => 'Write {{ owner_first_name }} as {{owner_first_name}}, with no spaces inside the brackets. Then queue the campaign again.',
            ]);
        $this->assertSame('draft', $spaced->fresh()->status);
        Queue::assertNothingPushed();

        $announcement = $campaign('Platform Announcement');
        $this->actingAs($admin)
            ->post(route('admin.reach.campaigns.queue', $announcement->uuid))
            ->assertSessionHasNoErrors();

        Queue::assertPushed(SendReachEmailCampaignRecipientJob::class, 1);
    }

    #[Test]
    public function update_defaults_keeps_the_gyms_own_version_and_its_automation(): void
    {
        $gym = $this->reachGym();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        TenantContext::setCurrentGym($gym->id);
        app(ReachTemplateBootstrapper::class)->ensureForGym($gym, $owner->id);

        $welcome = ReachEmailTemplate::query()->where('name', 'Welcome — New member')->firstOrFail();
        $welcome->update([
            'subject' => 'Welcome to the family',
            'html' => '<p>Our own welcome design</p>',
            'editor_state_json' => ['document' => ['rows' => []]],
            'updated_by_user_id' => $owner->id,
        ]);
        $setting = ReachAutomationSetting::query()->create([
            'automation_key' => 'welcome_new_member',
            'enabled' => true,
            'reach_email_template_id' => $welcome->id,
        ]);
        $untouchedCount = ReachEmailTemplate::query()->count();
        TenantContext::clearCurrentGym();

        $this->actingAs($owner)
            ->post(route('reach.templates.update-starters'))
            ->assertRedirect(route('reach.templates.index'))
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'Your earlier version is kept as a copy: “Welcome — New member (your version)”.')
                && str_contains($message, 'Your automations now send this copy, so members get the same email as before.'));

        TenantContext::setCurrentGym($gym->id);
        $default = collect(ReachEmailTemplateLibrary::starterTemplates())->firstWhere('name', 'Welcome — New member');

        // The starter is back to the default design...
        $this->assertSame($default['html'], $welcome->fresh()->html);

        // ...the gym's own design is kept, and the automation still sends it.
        $copy = ReachEmailTemplate::query()->where('name', 'Welcome — New member (your version)')->firstOrFail();
        $this->assertSame('<p>Our own welcome design</p>', $copy->html);
        $this->assertSame('Welcome to the family', $copy->subject);
        $this->assertSame($copy->id, $setting->fresh()->reach_email_template_id);

        // Starters nobody changed get no copy.
        $this->assertSame($untouchedCount + 1, ReachEmailTemplate::query()->count());
    }

    #[Test]
    public function update_defaults_calls_a_starter_the_gym_never_saved_a_previous_version(): void
    {
        // Opening a starter in the editor stores its design, so after a
        // library update it can hold an older default the gym never edited.
        // Edits made before August 2026 look the same (nobody recorded who
        // saved them), so the design is still kept, just not called "yours".
        $gym = $this->reachGym();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        TenantContext::setCurrentGym($gym->id);
        app(ReachTemplateBootstrapper::class)->ensureForGym($gym, $owner->id);

        $renewal = ReachEmailTemplate::query()->where('name', 'Membership — Renewal successful')->firstOrFail();
        $renewal->update([
            'html' => '<p>An older default design</p>',
            'editor_state_json' => ['document' => ['rows' => []]],
        ]);
        $this->assertNull($renewal->fresh()->updated_by_user_id);
        TenantContext::clearCurrentGym();

        $this->actingAs($owner)
            ->post(route('reach.templates.update-starters'))
            ->assertRedirect(route('reach.templates.index'))
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, '“Membership — Renewal successful (previous version)”')
                && ! str_contains($message, 'your version'));

        TenantContext::setCurrentGym($gym->id);
        $default = collect(ReachEmailTemplateLibrary::starterTemplates())->firstWhere('name', 'Membership — Renewal successful');
        $this->assertSame($default['html'], $renewal->fresh()->html);
        $this->assertSame(
            '<p>An older default design</p>',
            ReachEmailTemplate::query()->where('name', 'Membership — Renewal successful (previous version)')->value('html'),
        );
    }
}
