<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\ReachAutomationSetting;
use App\Models\ReachEmailCampaign;
use App\Models\ReachEmailTemplate;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use App\Services\MailcastService;
use App\Services\ReachEmailTemplateLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class MailcastIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_self_signup_provisions_mailcast_workspace_and_preloads_reach_templates(): void
    {
        Notification::fake();

        config()->set('services.mailcast.enabled', true);
        config()->set('services.mailcast.base_url', 'https://mailcast.example.test');
        config()->set('services.mailcast.api_token', 'platform-token');
        config()->set('services.mailcast.timeout', 15);

        Http::fake([
            'https://mailcast.example.test/api/platform/workspaces' => Http::response([
                'workspace' => [
                    'id' => 'ws_signup_123',
                    'slug' => 'signup-gym',
                    'api_token' => 'workspace-token-signup',
                ],
            ], 200),
            'https://mailcast.example.test/api/editor/auth/token' => Http::response([
                'access_token' => 'editor-token-signup',
                'expires_in' => 3600,
            ], 200),
            'https://mailcast.example.test/api/editor/templates/import-html' => Http::response([
                'design' => [
                    'type' => 'doc',
                    'version' => 1,
                ],
            ], 200),
        ]);

        $response = $this->withSession([
            'registration_wizard.verified_email' => 'alice.owner@example.test',
            'registration_wizard.verified_at' => now()->toIso8601String(),
            'registration_wizard.transactional_consent' => true,
        ])->post(route('register.details'), [
            'first_name' => 'Alice',
            'last_name' => 'Owner',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'gym_name' => 'Mailcast Signup Gym',
        ]);

        $response->assertRedirect(route('register.packages.show'));

        $gym = Gym::query()
            ->where('name', 'Mailcast Signup Gym')
            ->firstOrFail();

        $gym->refresh();

        $this->assertSame('ws_signup_123', $gym->mailcast_workspace_id);
        $this->assertSame('signup-gym', $gym->mailcast_workspace_slug);
        $this->assertSame('workspace-token-signup', $gym->mailcastWorkspaceApiToken());

        $expectedTemplateCount = collect([
            ...ReachEmailTemplateLibrary::starterTemplates(),
            ...ReachEmailTemplateLibrary::gymAutomationTemplates(),
        ])->pluck('name')->unique()->count();

        $templates = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gym->id)
            ->get();

        $this->assertCount($expectedTemplateCount, $templates);
        $this->assertTrue($templates->every(function (ReachEmailTemplate $template): bool {
            return data_get($template->editor_state_json, 'provider') === 'mailcast'
                && is_array(data_get($template->editor_state_json, 'design'));
        }));

        $expectedAutomationCount = collect(ReachEmailTemplateLibrary::gymAutomationTemplates())
            ->pluck('automation_key')
            ->unique()
            ->count();

        $this->assertSame(
            $expectedAutomationCount,
            ReachAutomationSetting::query()
                ->withoutGlobalScope('gym')
                ->where('gym_id', $gym->id)
                ->count()
        );

        Http::assertSent(function (HttpRequest $request) use ($gym): bool {
            return $request->url() === 'https://mailcast.example.test/api/platform/workspaces'
                && data_get($request->headers(), 'Authorization.0') === 'Bearer platform-token'
                && data_get($request->data(), 'create_or_get') === true
                && data_get($request->data(), 'external_key') === 'gym_' . $gym->uuid;
        });

        Http::assertSent(function (HttpRequest $request): bool {
            return $request->url() === 'https://mailcast.example.test/api/editor/auth/token'
                && data_get($request->data(), 'api_token') === 'workspace-token-signup';
        });
    }

    public function test_self_signup_provisions_mailcast_workspace_without_workspace_token_and_uses_platform_token_for_editor_auth(): void
    {
        Notification::fake();

        config()->set('services.mailcast.enabled', true);
        config()->set('services.mailcast.base_url', 'https://mailcast.example.test');
        config()->set('services.mailcast.api_token', 'platform-token');
        config()->set('services.mailcast.timeout', 15);

        Http::fake([
            'https://mailcast.example.test/api/platform/workspaces' => Http::response([
                'workspace' => [
                    'id' => 'ws_signup_notoken',
                    'slug' => 'signup-gym-notoken',
                    'plan' => 'growth',
                ],
                'limits' => [
                    'plan' => 'growth',
                    'limit' => 25,
                    'used' => 8,
                    'remaining' => 17,
                ],
            ], 201),
            'https://mailcast.example.test/api/editor/auth/token' => Http::response([
                'access_token' => 'editor-token-signup',
                'expires_in' => 3600,
            ], 200),
            'https://mailcast.example.test/api/editor/templates/import-html' => Http::response([
                'design' => [
                    'type' => 'doc',
                    'version' => 1,
                ],
            ], 200),
        ]);

        $response = $this->withSession([
            'registration_wizard.verified_email' => 'alice.notoken@example.test',
            'registration_wizard.verified_at' => now()->toIso8601String(),
            'registration_wizard.transactional_consent' => true,
        ])->post(route('register.details'), [
            'first_name' => 'Alice',
            'last_name' => 'Owner',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'gym_name' => 'Mailcast Signup Gym No Token',
        ]);

        $response->assertRedirect(route('register.packages.show'));

        $gym = Gym::query()
            ->where('name', 'Mailcast Signup Gym No Token')
            ->firstOrFail();

        $gym->refresh();

        $this->assertSame('ws_signup_notoken', $gym->mailcast_workspace_id);
        $this->assertSame('signup-gym-notoken', $gym->mailcast_workspace_slug);
        $this->assertNull($gym->mailcastWorkspaceApiToken());

        Http::assertSent(function (HttpRequest $request) use ($gym): bool {
            return $request->url() === 'https://mailcast.example.test/api/editor/auth/token'
                && data_get($request->data(), 'api_token') === 'platform-token'
                && data_get($request->data(), 'workspace_id') === 'ws_signup_notoken'
                && data_get($request->data(), 'workspace_slug') === 'signup-gym-notoken';
        });
    }

    public function test_owner_opens_reach_template_in_local_editor_without_mailcast(): void
    {
        Http::fake();

        $package = $this->createReachEnabledPackage('local-editor-edit');

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $template = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->create([
                'gym_id' => $gym->id,
                'name' => 'Welcome back',
                'subject' => 'Welcome back to {{gym_name}}',
                'editor_state_json' => null,
                'html' => '<!doctype html><html><body><h1>Hello {{member_first_name}}</h1></body></html>',
                'created_by_user_id' => $owner->id,
            ]);

        $response = $this->actingAs($owner)
            ->get(route('reach.templates.edit', $template));

        $response->assertOk();
        $response->assertSee('reach-editor-props', false);
        $response->assertSee('mc-editor-root', false);
        $response->assertSee($template->uuid, false);
        $response->assertDontSee('mailcast-editor', false);
        $response->assertDontSee('embed.js', false);

        Http::assertNothingSent();
    }

    public function test_gym_editor_endpoint_imports_and_saves_designs_for_own_templates_only(): void
    {
        Http::fake();

        $package = $this->createReachEnabledPackage('local-editor-scope');

        $gym = Gym::factory()->create(['gym_package_id' => $package->id]);
        $otherGym = Gym::factory()->create(['gym_package_id' => $package->id]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $ownTemplate = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->create([
                'gym_id' => $gym->id,
                'name' => 'Own template',
                'subject' => 'Own subject',
                'editor_state_json' => null,
                'html' => '<!doctype html><html><body><h1>Own body</h1></body></html>',
                'created_by_user_id' => $owner->id,
            ]);

        $foreignTemplate = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->create([
                'gym_id' => $otherGym->id,
                'name' => 'Foreign template',
                'subject' => 'Foreign subject',
                'editor_state_json' => null,
                'html' => '<!doctype html><html><body><h1>Foreign body</h1></body></html>',
                'created_by_user_id' => null,
            ]);

        // Own template: loads and imports the html into a design locally.
        $response = $this->actingAs($owner)
            ->getJson(route('reach.editor.templates.show', $ownTemplate));

        $response->assertOk();
        $response->assertJsonPath('id', $ownTemplate->uuid);
        $this->assertNotEmpty($response->json('design.body.rows'));

        $ownTemplate->refresh();
        $this->assertSame('local', data_get($ownTemplate->editor_state_json, 'provider'));

        // Another gym's template is invisible through the editor endpoints.
        $this->actingAs($owner)
            ->getJson(route('reach.editor.templates.show', $foreignTemplate->uuid))
            ->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_owner_can_save_reach_template_locally(): void
    {
        $package = $this->createReachEnabledPackage('mailcast-local-save');

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $template = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->create([
                'gym_id' => $gym->id,
                'name' => 'Welcome back',
                'subject' => 'Original subject',
                'editor_state_json' => [
                    'provider' => 'mailcast',
                    'design' => ['id' => 'design-old'],
                ],
                'html' => '<!doctype html><html><body><p>Original</p></body></html>',
                'created_by_user_id' => $owner->id,
            ]);

        $response = $this->actingAs($owner)->put(route('reach.templates.update', $template), [
            'name' => 'Updated welcome',
            'subject' => 'Updated subject',
            'editor_state_json' => json_encode([
                'provider' => 'mailcast',
                'design' => [
                    'id' => 'design-local-owner',
                    'type' => 'doc',
                ],
            ], JSON_THROW_ON_ERROR),
            'html' => '<!doctype html><html><body><p>Updated owner HTML</p></body></html>',
        ]);

        $response->assertRedirect(route('reach.templates.edit', $template));
        $response->assertSessionHas('success', 'Template saved.');

        $template->refresh();

        $this->assertSame('Updated welcome', $template->name);
        $this->assertSame('Updated subject', $template->subject);
        $this->assertSame('<!doctype html><html><body><p>Updated owner HTML</p></body></html>', $template->html);
        $this->assertSame('mailcast', data_get($template->editor_state_json, 'provider'));
        $this->assertSame('design-local-owner', data_get($template->editor_state_json, 'design.id'));
    }

    public function test_owner_campaign_pages_use_local_editor_and_update_renders_html(): void
    {
        Http::fake();

        $package = $this->createReachEnabledPackage('local-editor-campaigns');
        $gym = Gym::factory()->create(['gym_package_id' => $package->id]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $campaign = ReachEmailCampaign::query()
            ->withoutGlobalScope('gym')
            ->create([
                'gym_id' => $gym->id,
                'name' => 'Member campaign',
                'segment_key' => 'all_members',
                'subject' => 'Hello members',
                'editor_state_json' => null,
                'html' => '<!doctype html><html><body><p>Old body</p></body></html>',
                'replies_enabled' => true,
                'is_marketing' => false,
                'status' => 'draft',
                'created_by_user_id' => $owner->id,
            ]);

        $this->actingAs($owner)
            ->get(route('reach.campaigns.create'))
            ->assertOk()
            ->assertSee('reach-editor-props', false)
            ->assertSee('"mode":"embedded"', false)
            ->assertDontSee('grapesjs', false);

        $this->actingAs($owner)
            ->get(route('reach.campaigns.edit', $campaign))
            ->assertOk()
            ->assertSee('reach-editor-props', false)
            ->assertSee('"mode":"embedded"', false)
            ->assertDontSee('grapesjs', false);

        $design = [
            'schemaVersion' => '1.0',
            'body' => [
                'id' => 'body',
                'values' => [
                    'backgroundColor' => '#f4f4f4',
                    'contentWidth' => '600px',
                    'fontFamily' => 'Arial, sans-serif',
                    'linkColor' => '#3b82f6',
                    'preheaderText' => '',
                    'direction' => 'ltr',
                ],
                'rows' => [
                    [
                        'id' => 'row1',
                        'cells' => [12],
                        'values' => ['padding' => '10px'],
                        'columns' => [
                            [
                                'id' => 'col1',
                                'values' => [],
                                'blocks' => [
                                    [
                                        'id' => 'blk1',
                                        'type' => 'text',
                                        'values' => ['html' => '<p>New member body for {{member_first_name}}</p>'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $response = $this->actingAs($owner)->put(route('reach.campaigns.update', $campaign), [
            'name' => 'Member campaign',
            'segment_key' => 'all_members',
            'subject' => 'Hello members v2',
            'editor_state_json' => json_encode(['provider' => 'local', 'design' => $design], JSON_THROW_ON_ERROR),
            'html' => '',
        ]);

        $response->assertRedirect(route('reach.campaigns.edit', $campaign));

        $campaign->refresh();

        $this->assertSame('Hello members v2', $campaign->subject);
        $this->assertSame('local', data_get($campaign->editor_state_json, 'provider'));
        $this->assertStringContainsString('New member body for {{member_first_name}}', (string) $campaign->html);

        Http::assertNothingSent();
    }

    public function test_gym_editor_loads_when_mailcast_integration_is_unavailable(): void
    {
        Setting::set('services.mailcast.enabled', false, 'boolean');
        Setting::set('services.mailcast.base_url', 'https://mailcast.example.test');
        Setting::set('services.mailcast.api_token', '', 'encrypted');
        Setting::set('services.mailcast.timeout', 15, 'integer');

        $package = $this->createReachEnabledPackage('mailcast-unavailable');

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $template = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->create([
                'gym_id' => $gym->id,
                'name' => 'Local editor template',
                'subject' => 'Subject',
                'editor_state_json' => null,
                'html' => '<!doctype html><html><body><p>Hello</p></body></html>',
                'created_by_user_id' => $owner->id,
            ]);

        $response = $this->actingAs($owner)
            ->get(route('reach.templates.edit', $template));

        $response->assertOk();
        $response->assertSee('reach-editor-props', false);
        $response->assertSessionMissing('warning');
    }

    public function test_software_admin_opens_platform_template_in_local_editor_without_mailcast(): void
    {
        Http::fake();

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $template = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->create([
                'gym_id' => null,
                'name' => 'Platform welcome',
                'subject' => 'Welcome to {{platform_name}}',
                'editor_state_json' => null,
                'html' => '<!doctype html><html><body><p>Hello {{owner_first_name}}</p></body></html>',
                'created_by_user_id' => $admin->id,
            ]);

        $response = $this->actingAs($admin)
            ->get(route('admin.reach.templates.edit', $template->uuid));

        $response->assertOk();
        $response->assertSee('reach-editor-props', false);
        $response->assertSee('mc-editor-root', false);
        $response->assertSee($template->uuid, false);
        $response->assertSee('apiBase', false);
        $response->assertDontSee('mailcast-editor', false);
        $response->assertDontSee('embed.js', false);

        Http::assertNothingSent();
    }

    public function test_local_editor_endpoint_returns_stored_design_for_platform_template(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $design = [
            'schemaVersion' => '1.0',
            'body' => [
                'id' => 'body',
                'values' => ['backgroundColor' => '#ffffff'],
                'rows' => [],
            ],
        ];

        $template = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->create([
                'gym_id' => null,
                'name' => 'Platform welcome',
                'subject' => 'Welcome',
                'editor_state_json' => [
                    'provider' => 'mailcast',
                    'design' => $design,
                ],
                'html' => '<!doctype html><html><body><p>Hello</p></body></html>',
                'created_by_user_id' => $admin->id,
            ]);

        $response = $this->actingAs($admin)
            ->getJson(route('admin.reach.editor.templates.show', $template->uuid));

        $response->assertOk();
        $response->assertJsonPath('id', $template->uuid);
        $response->assertJsonPath('name', 'Platform welcome');
        $response->assertJsonPath('subject', 'Welcome');
        $response->assertJsonPath('design.schemaVersion', '1.0');
    }

    public function test_local_editor_endpoint_imports_html_into_design_when_design_is_missing(): void
    {
        Http::fake();

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $template = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->create([
                'gym_id' => null,
                'name' => 'Platform welcome',
                'subject' => 'Welcome to {{platform_name}}',
                'editor_state_json' => null,
                'html' => '<!doctype html><html><body><h1>Welcome aboard</h1><p>Hello {{owner_first_name}}</p><a href="{{billing_url}}">Billing</a></body></html>',
                'created_by_user_id' => $admin->id,
            ]);

        $response = $this->actingAs($admin)
            ->getJson(route('admin.reach.editor.templates.show', $template->uuid));

        $response->assertOk();
        $response->assertJsonPath('id', $template->uuid);

        $design = $response->json('design');
        $this->assertIsArray($design);
        $this->assertNotEmpty($design['body']['rows'] ?? []);

        $template->refresh();

        $this->assertSame('local', data_get($template->editor_state_json, 'provider'));
        $this->assertNotEmpty(data_get($template->editor_state_json, 'design.body.rows'));

        Http::assertNothingSent();
    }

    public function test_local_editor_endpoint_saves_design_and_rerenders_html(): void
    {
        Http::fake();

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $template = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->create([
                'gym_id' => null,
                'name' => 'Platform welcome',
                'subject' => 'Original subject',
                'editor_state_json' => null,
                'html' => '<!doctype html><html><body><p>Original</p></body></html>',
                'created_by_user_id' => $admin->id,
            ]);

        $design = [
            'schemaVersion' => '1.0',
            'body' => [
                'id' => 'body',
                'values' => [
                    'backgroundColor' => '#f4f4f4',
                    'contentWidth' => '600px',
                    'fontFamily' => 'Arial, sans-serif',
                    'linkColor' => '#3b82f6',
                    'preheaderText' => '',
                    'direction' => 'ltr',
                ],
                'rows' => [
                    [
                        'id' => 'row1',
                        'cells' => [12],
                        'values' => ['padding' => '10px'],
                        'columns' => [
                            [
                                'id' => 'col1',
                                'values' => [],
                                'blocks' => [
                                    [
                                        'id' => 'blk1',
                                        'type' => 'text',
                                        'values' => ['html' => '<p>Updated body copy for {{owner_first_name}}</p>'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $response = $this->actingAs($admin)
            ->putJson(route('admin.reach.editor.templates.update', $template->uuid), [
                'design' => $design,
                'name' => 'Updated platform welcome',
                'subject' => 'Updated subject',
            ]);

        $response->assertOk();
        $response->assertJsonPath('id', $template->uuid);

        $template->refresh();

        $this->assertSame('Updated platform welcome', $template->name);
        $this->assertSame('Updated subject', $template->subject);
        $this->assertSame('local', data_get($template->editor_state_json, 'provider'));
        $this->assertStringContainsString('Updated body copy for {{owner_first_name}}', (string) $template->html);
        $this->assertStringContainsString('<!doctype html>', strtolower((string) $template->html));

        Http::assertNothingSent();
    }

    public function test_platform_default_definition_matches_legacy_name_variants(): void
    {
        $legacyDashName = "Automation \u{2014} Registration OTP";
        $mojibakeName = json_decode('"Automation \u00e2\u20ac\u201d Registration OTP"');

        $legacyDashDefinition = ReachEmailTemplateLibrary::defaultDefinitionForTemplateScope(null, $legacyDashName);
        $mojibakeDefinition = ReachEmailTemplateLibrary::defaultDefinitionForTemplateScope(null, (string) $mojibakeName);

        $this->assertSame('Automation - Registration OTP', $legacyDashDefinition['name'] ?? null);
        $this->assertSame('Automation - Registration OTP', $mojibakeDefinition['name'] ?? null);
    }

    public function test_software_admin_can_save_platform_template_locally(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $template = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->create([
                'gym_id' => null,
                'name' => 'Platform welcome',
                'subject' => 'Original platform subject',
                'editor_state_json' => [
                    'provider' => 'mailcast',
                    'design' => ['id' => 'design-platform-old'],
                ],
                'html' => '<!doctype html><html><body><p>Original platform</p></body></html>',
                'created_by_user_id' => $admin->id,
            ]);

        $response = $this->actingAs($admin)->put(route('admin.reach.templates.update', $template), [
            'name' => 'Updated platform welcome',
            'subject' => 'Updated platform subject',
            'editor_state_json' => json_encode([
                'provider' => 'mailcast',
                'design' => [
                    'id' => 'design-platform-local',
                    'type' => 'doc',
                ],
            ], JSON_THROW_ON_ERROR),
            'html' => '<!doctype html><html><body><p>Updated platform HTML</p></body></html>',
        ]);

        $response->assertRedirect(route('admin.reach.templates.edit', $template));
        $response->assertSessionHas('success', 'Template saved.');

        $template->refresh();

        $this->assertSame('Updated platform welcome', $template->name);
        $this->assertSame('Updated platform subject', $template->subject);
        $this->assertSame('<!doctype html><html><body><p>Updated platform HTML</p></body></html>', $template->html);
        $this->assertSame('mailcast', data_get($template->editor_state_json, 'provider'));
        $this->assertSame('design-platform-local', data_get($template->editor_state_json, 'design.id'));
    }

    public function test_admin_template_index_renames_legacy_platform_template_names_and_refreshes_default_html(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $legacyName = json_decode('"Automation \u00e2\u20ac\u201d Registration OTP"');
        $definition = collect(ReachEmailTemplateLibrary::adminAutomationTemplates())
            ->firstWhere('automation_key', 'registration_otp');

        $this->assertIsArray($definition);

        $template = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->create([
                'gym_id' => null,
                'name' => (string) $legacyName,
                'subject' => 'Legacy subject',
                'editor_state_json' => [
                    'provider' => 'mailcast',
                    'design' => [
                        'id' => 'legacy-registration-otp',
                    ],
                ],
                'html' => '<!doctype html><html><head><style>.wrap { padding: 24px 12px; }.card { max-width: 640px; }.btn { display: inline-block; }</style></head><body><div class="wrap"><div class="card"><a class="btn" href="{{signup_form_url}}">Continue</a></div></div></body></html>',
                'created_by_user_id' => $admin->id,
            ]);

        $this->actingAs($admin)
            ->get(route('admin.reach.templates.index'))
            ->assertOk();

        $template->refresh();

        $this->assertSame($definition['name'], $template->name);
        $this->assertSame($definition['subject'], $template->subject);
        $this->assertSame($definition['html'], $template->html);
        $this->assertNull($template->editor_state_json);
    }

    public function test_admin_create_page_loads_local_editor_with_starter_design(): void
    {
        Http::fake();

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $response = $this->actingAs($admin)
            ->get(route('admin.reach.templates.create'));

        $response->assertOk();
        $response->assertSee('reach-editor-props', false);
        $response->assertSee('mc-editor-root', false);
        $response->assertSee('initialDesign', false);
        $response->assertDontSee('mailcast-editor', false);
        $response->assertDontSee('embed.js', false);

        Http::assertNothingSent();
    }

    public function test_local_editor_endpoint_creates_platform_template_and_returns_edit_url(): void
    {
        Http::fake();

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $design = [
            'schemaVersion' => '1.0',
            'body' => [
                'id' => 'body',
                'values' => [
                    'backgroundColor' => '#f4f4f4',
                    'contentWidth' => '600px',
                    'fontFamily' => 'Arial, sans-serif',
                    'linkColor' => '#3b82f6',
                    'preheaderText' => '',
                    'direction' => 'ltr',
                ],
                'rows' => [
                    [
                        'id' => 'row1',
                        'cells' => [12],
                        'values' => ['padding' => '10px'],
                        'columns' => [
                            [
                                'id' => 'col1',
                                'values' => [],
                                'blocks' => [
                                    [
                                        'id' => 'blk1',
                                        'type' => 'text',
                                        'values' => ['html' => '<p>Fresh template body</p>'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $response = $this->actingAs($admin)
            ->postJson(route('admin.reach.editor.templates.store'), [
                'design' => $design,
                'name' => 'Brand new platform template',
                'subject' => 'Brand new subject',
            ]);

        $response->assertCreated();

        $template = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->where('name', 'Brand new platform template')
            ->firstOrFail();

        $response->assertJsonPath('id', $template->uuid);
        $response->assertJsonPath('edit_url', route('admin.reach.templates.edit', $template));

        $this->assertSame('Brand new subject', $template->subject);
        $this->assertSame('local', data_get($template->editor_state_json, 'provider'));
        $this->assertStringContainsString('Fresh template body', (string) $template->html);
        $this->assertSame($admin->id, $template->created_by_user_id);

        Http::assertNothingSent();
    }

    public function test_admin_template_editor_loads_when_mailcast_integration_is_unavailable(): void
    {
        Setting::set('services.mailcast.enabled', false, 'boolean');
        Setting::set('services.mailcast.base_url', 'https://mailcast.example.test');
        Setting::set('services.mailcast.api_token', '', 'encrypted');
        Setting::set('services.mailcast.timeout', 15, 'integer');

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $template = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->create([
                'gym_id' => null,
                'name' => 'Platform local editor template',
                'subject' => 'Subject',
                'editor_state_json' => null,
                'html' => '<!doctype html><html><body><p>Hello</p></body></html>',
                'created_by_user_id' => $admin->id,
            ]);

        $response = $this->actingAs($admin)
            ->get(route('admin.reach.templates.edit', $template->uuid));

        $response->assertOk();
        $response->assertSee('reach-editor-props', false);
        $response->assertSessionMissing('warning');
    }

    public function test_software_admin_starts_new_platform_campaign_from_a_template_in_local_editor(): void
    {
        Http::fake();

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $template = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->create([
                'gym_id' => null,
                'name' => 'Campaign template',
                'subject' => 'Hello {{owner_first_name}}',
                'editor_state_json' => null,
                'html' => '<!doctype html><html><body><h1>Hello {{owner_first_name}}</h1></body></html>',
                'created_by_user_id' => $admin->id,
            ]);

        $response = $this->actingAs($admin)
            ->get(route('admin.reach.campaigns.create', ['template' => $template->uuid]));

        $response->assertOk();
        $response->assertSee('reach-editor-props', false);
        $response->assertSee('mc-editor-root', false);
        $response->assertSee('"mode":"embedded"', false);
        $response->assertSee('initialDesign', false);
        $response->assertDontSee('mailcast-editor', false);
        $response->assertDontSee('embed.js', false);

        Http::assertNothingSent();
    }

    public function test_software_admin_opens_platform_campaign_in_local_editor(): void
    {
        Http::fake();

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $campaign = ReachEmailCampaign::query()
            ->withoutGlobalScope('gym')
            ->create([
                'gym_id' => null,
                'name' => 'Platform campaign',
                'segment_key' => 'all_gym_owners',
                'subject' => 'Platform update',
                'editor_state_json' => null,
                'html' => '<!doctype html><html><body><h1>Hello {{owner_first_name}}</h1></body></html>',
                'replies_enabled' => true,
                'is_marketing' => false,
                'status' => 'draft',
                'created_by_user_id' => $admin->id,
            ]);

        $response = $this->actingAs($admin)
            ->get(route('admin.reach.campaigns.edit', $campaign->uuid));

        $response->assertOk();
        $response->assertSee('reach-editor-props', false);
        $response->assertSee('"mode":"embedded"', false);
        $response->assertDontSee('mailcast-editor', false);
        $response->assertDontSee('embed.js', false);

        Http::assertNothingSent();
    }

    public function test_campaign_update_renders_html_from_submitted_local_design(): void
    {
        Http::fake();

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $campaign = ReachEmailCampaign::query()
            ->withoutGlobalScope('gym')
            ->create([
                'gym_id' => null,
                'name' => 'Platform campaign',
                'segment_key' => 'all_gym_owners',
                'subject' => 'Platform update',
                'editor_state_json' => null,
                'html' => '<!doctype html><html><body><p>Old body</p></body></html>',
                'replies_enabled' => true,
                'is_marketing' => false,
                'status' => 'draft',
                'created_by_user_id' => $admin->id,
            ]);

        $design = [
            'schemaVersion' => '1.0',
            'body' => [
                'id' => 'body',
                'values' => [
                    'backgroundColor' => '#f4f4f4',
                    'contentWidth' => '600px',
                    'fontFamily' => 'Arial, sans-serif',
                    'linkColor' => '#3b82f6',
                    'preheaderText' => '',
                    'direction' => 'ltr',
                ],
                'rows' => [
                    [
                        'id' => 'row1',
                        'cells' => [12],
                        'values' => ['padding' => '10px'],
                        'columns' => [
                            [
                                'id' => 'col1',
                                'values' => [],
                                'blocks' => [
                                    [
                                        'id' => 'blk1',
                                        'type' => 'text',
                                        'values' => ['html' => '<p>New campaign body for {{owner_first_name}}</p>'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $response = $this->actingAs($admin)->put(route('admin.reach.campaigns.update', $campaign->uuid), [
            'name' => 'Platform campaign',
            'segment_key' => 'all_gym_owners',
            'subject' => 'Platform update v2',
            'editor_state_json' => json_encode(['provider' => 'local', 'design' => $design], JSON_THROW_ON_ERROR),
            'html' => '',
        ]);

        $response->assertRedirect(route('admin.reach.campaigns.edit', $campaign->uuid));
        $response->assertSessionHas('success', 'Campaign saved.');

        $campaign->refresh();

        $this->assertSame('Platform update v2', $campaign->subject);
        $this->assertSame('local', data_get($campaign->editor_state_json, 'provider'));
        $this->assertStringContainsString('New campaign body for {{owner_first_name}}', (string) $campaign->html);

        Http::assertNothingSent();
    }

    public function test_client_node_can_pull_mailcast_platform_settings_from_admin_when_local_config_is_missing(): void
    {
        config()->set('cluster.node_role', 'client');

        $adminNode = ServerNode::query()->create([
            'name' => 'Admin Node',
            'url' => 'https://admin-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $clientNode = ServerNode::query()->create([
            'name' => 'Client Node',
            'url' => 'https://client-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('client-token'),
            'api_token_encrypted' => encrypt('client-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        config()->set('cluster.node_id', (string) $clientNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);

        Http::fake([
            'https://admin-node.example.test/api/internal/config/mailcast*' => Http::response([
                'success' => true,
                'settings' => [
                    'services.mailcast.enabled' => '1',
                    'services.mailcast.base_url' => 'https://mailcast.example.test',
                    'services.mailcast.api_token' => 'pulled-platform-token',
                    'services.mailcast.timeout' => '20',
                ],
            ], 200),
        ]);

        $service = $this->app->make(MailcastService::class);

        $this->assertTrue($service->isConfigured());
        $this->assertTrue($service->isEnabled());
        $this->assertSame('https://mailcast.example.test/build/editor/embed.js', $service->scriptUrl());
        $this->assertTrue((bool) Setting::get('services.mailcast.enabled'));
        $this->assertSame('https://mailcast.example.test', Setting::get('services.mailcast.base_url'));
        $this->assertSame('pulled-platform-token', Setting::get('services.mailcast.api_token'));
        $this->assertSame(20, Setting::get('services.mailcast.timeout'));

        Http::assertSent(function (HttpRequest $request): bool {
            // The signed cluster connector appends nonce query parameters
            // (__cn/cn) to every request, so match on the URL prefix.
            return str_starts_with($request->url(), 'https://admin-node.example.test/api/internal/config/mailcast');
        });
    }

    private function createReachEnabledPackage(string $code): GymPackage
    {
        return GymPackage::query()->create([
            'code' => $code,
            'name' => ucfirst(str_replace('-', ' ', $code)),
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'reach_enabled' => true,
                'reach' => true,
            ],
        ]);
    }
}
