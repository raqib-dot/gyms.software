<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use App\Support\Website\WebsiteTemplateRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SettingsWebsiteConfigurationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'admin',
            'app.url' => 'https://gyms.software',
        ]);
    }

    public function test_gym_owner_can_open_website_settings_when_website_feature_is_enabled(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ]);

        $this->actingAs($owner)
            ->get(route('settings.website'))
            ->assertOk();
    }

    public function test_non_entitled_gym_is_redirected_away_from_website_settings(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => false,
        ]);

        $this->actingAs($owner)
            ->get(route('settings.website'))
            ->assertRedirect(route('settings.index'))
            ->assertSessionHas('error');
    }

    public function test_owner_can_persist_template_status_page_toggles_and_light_overrides(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ], [
            'features' => [
                'member_import_enabled' => true,
            ],
        ]);

        $response = $this->actingAs($owner)
            ->put(route('settings.website.update'), [
                'status' => 'published',
                'template_key' => 'combat',
                'pages' => [
                    'home' => ['enabled' => true],
                    'classes' => ['enabled' => true],
                    'memberships' => ['enabled' => false],
                    'contact' => ['enabled' => true],
                ],
                'overrides' => [
                    'hero' => [
                        'heading' => 'Train like it matters',
                        'subheading' => 'Built for beginners and serious fighters.',
                        'cta_label' => 'Book a trial',
                    ],
                ],
            ]);

        $response
            ->assertRedirect(route('settings.website'))
            ->assertSessionHas('success');

        $gym = $owner->fresh()->gym->fresh();

        $this->assertSame('published', data_get($gym->settings, 'website.status'));
        $this->assertSame('combat', data_get($gym->settings, 'website.template_key'));
        $this->assertTrue((bool) data_get($gym->settings, 'website.pages.home.enabled'));
        $this->assertTrue((bool) data_get($gym->settings, 'website.pages.classes.enabled'));
        $this->assertFalse((bool) data_get($gym->settings, 'website.pages.memberships.enabled'));
        $this->assertSame('Train like it matters', data_get($gym->settings, 'website.overrides.hero.heading'));
        $this->assertSame('Book a trial', data_get($gym->settings, 'website.overrides.hero.cta_label'));
        $this->assertTrue((bool) data_get($gym->settings, 'features.member_import_enabled'));
    }

    public function test_invalid_template_key_is_rejected(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ]);

        $this->actingAs($owner)
            ->from(route('settings.website'))
            ->put(route('settings.website.update'), [
                'status' => 'published',
                'template_key' => 'not-a-template',
                'pages' => [
                    'home' => ['enabled' => true],
                ],
            ])
            ->assertRedirect(route('settings.website'))
            ->assertSessionHasErrors(['template_key']);
    }

    public function test_website_settings_page_lists_all_templates_and_configuration_sections(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ]);

        $response = $this->actingAs($owner)->get(route('settings.website'));

        $response->assertOk();
        $response->assertSeeText('Template');
        $response->assertSeeText('Brand');
        $response->assertSeeText('Content');
        $response->assertSeeText('Images');
        $response->assertSeeText('Media studio');
        $response->assertSeeText('Pages');
        $response->assertSeeText('Publish');
        $response->assertSee('enctype="multipart/form-data"', false);
        $response->assertSee('name="brand[primary]"', false);
        $response->assertSee('name="logo[strength][width]"', false);
        $response->assertSee('name="logo[strength][height]"', false);
        $response->assertSee('name="content[home][hero][heading]"', false);
        $response->assertSee('name="content[facilities][hero][heading]"', false);
        $response->assertSee('name="content[classes][hero][heading]"', false);
        $response->assertSee('data-website-media-studio-root="1"', false);
        $response->assertSee('home.hero.primary', false);
        $response->assertSee('home.story.secondary', false);
        $response->assertSee('facilities.hero.primary', false);
        $response->assertSee('facilities.feature.secondary', false);
        $response->assertSee('classes.schedule.support', false);
        $response->assertSee('memberships.feature.secondary', false);
        $response->assertSee('contact.visit.secondary', false);
        $response->assertSee(route('settings.website.media.catalog'), false);
        $response->assertSee(route('settings.website.media.library'), false);
        $response->assertSee(route('settings.website.media.stage'), false);

        foreach (['Strength', 'Boutique', 'Yoga', 'Functional', 'Combat', 'Wellness'] as $template) {
            $response->assertSeeText($template);
        }

        $response->assertSee('/images/website-templates/strength-preview.jpg', false);
        $response->assertSee('/images/website-templates/wellness-preview.jpg', false);
    }

    public function test_strength_template_picker_copy_is_member_facing(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ]);

        $response = $this->actingAs($owner)->get(route('settings.website'));

        $response->assertOk();
        $response->assertSeeText('Serious Training. Real Results.');
        $response->assertSeeText('Strength');
        $response->assertSeeText('Results-driven training');
        $response->assertSeeText('Day pass access');
        $response->assertSeeText('Coach-led consistency');
        $response->assertDontSeeText('Premium strength memberships, day passes, and coaching built for real progress.');
        $response->assertDontSeeText('Strength training, conditioning, and memberships built for real progress.');
        $response->assertDontSeeText('Build strength. Improve conditioning. Start with confidence.');
        $response->assertDontSeeText('Show your classes, memberships, coaching standards');
        $response->assertDontSeeText('A cinema-black template for serious training floors.');
        $response->assertDontSeeText('Monochrome pages, full-bleed training imagery, and direct conversion paths');
    }

    public function test_template_picker_cards_update_selection_reactively_when_clicked(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ]);

        $response = $this->actingAs($owner)->get(route('settings.website'));

        $response->assertOk();
        $response->assertSee('data-template-option="boutique"', false);
        $response->assertSee(':aria-checked="selectedTemplateKey === \'boutique\'"', false);
        $response->assertSee("x-show=\"selectedTemplateKey === 'boutique'\"", false);
        $response->assertSee('data-selected-template-summary="1"', false);
        $response->assertSee('x-text="templateText(\'supporting\'', false);
    }

    public function test_website_editor_only_uses_expressions_the_csp_build_of_alpine_can_run(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ]);

        $html = $this->actingAs($owner)->get(route('settings.website'))->assertOk()->getContent();

        // The CSP has no 'unsafe-eval', so the page runs the CSP build of Alpine. It
        // parses expressions itself, and one it cannot parse stops the editor loading.
        $this->assertStringContainsString('@alpinejs/csp@', $html);
        $this->assertStringContainsString('x-data="websiteMediaStudio"', $html);
        $this->assertStringContainsString('id="website-media-studio-config"', $html);

        preg_match_all('/\s(?:x-[\w:.-]+|:[\w.-]+|@[\w.:-]+)="([^"]*)"/', $html, $matches);
        $this->assertNotEmpty($matches[1]);

        foreach ($matches[1] as $expression) {
            foreach (['`', '?.', '??', '=>', '+=', 'window.', 'document.'] as $unsupported) {
                $this->assertStringNotContainsString($unsupported, $expression, "Alpine's CSP build cannot run: {$expression}");
            }
        }

        // The CSP build refuses to evaluate any directive on an iframe.
        preg_match_all('/<iframe\b[^>]*>/s', $html, $iframes);
        foreach ($iframes[0] as $iframe) {
            $this->assertDoesNotMatchRegularExpression('/\s(?:x-[\w:.-]+|:[\w-]+|@[\w.-]+)=/', $iframe);
        }
    }

    public function test_template_picker_has_mobile_optimized_selection_and_save_controls(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ]);

        $response = $this->actingAs($owner)->get(route('settings.website'));

        $response->assertOk();
        $response->assertSee('data-mobile-template-picker="1"', false);
        $response->assertSee('snap-x', false);
        $response->assertSee('data-mobile-website-save-bar="1"', false);
        $response->assertSee('x-text="templateName()"', false);
        $response->assertSee('Save selection', false);
    }

    public function test_website_settings_page_exposes_safe_html_section_editor(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ]);

        $response = $this->actingAs($owner)->get(route('settings.website'));

        $response->assertOk();
        $response->assertSee('data-safe-html-editor="1"', false);
        $response->assertSee('data-website-visual-editor="1"', false);
        $response->assertSee('data-website-editor-toolbar="1"', false);
        $response->assertSee('data-website-editor-canvas="1"', false);
        $response->assertSee('data-website-editor-inspector="1"', false);
        $response->assertSee('data-website-editor-live-preview="1"', false);
        $response->assertSee('name="page_overrides[home][html]"', false);
        $response->assertSee('name="page_overrides[home][enabled]"', false);
        $response->assertSee('name="page_overrides[home][restore]"', false);
        $response->assertSee('name="page_overrides[facilities][html]"', false);
        $response->assertSee('data-full-page-source="home"', false);
        $response->assertSee('data-full-page-source="facilities"', false);
        $response->assertSee('data-restore-page-defaults="home"', false);
        $response->assertSee('x-effect="syncWebsiteEditorPreview($el)"', false);
        $response->assertSee(str_replace('/', '\\/', route('settings.website.preview', ['page' => 'home'])), false);
        $response->assertSee(str_replace('/', '\\/', route('settings.website.preview', ['page' => 'facilities'])), false);
        $response->assertSee('sandbox=""', false);
        $response->assertDontSee('Locked', false);
        $response->assertDontSee('Protected areas', false);
    }

    public function test_website_editor_preview_route_renders_the_existing_index_page(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ], [
            'website' => [
                'status' => 'draft',
                'template_key' => 'strength',
                'content' => [
                    'home' => [
                        'hero' => [
                            'heading' => 'Canvas loaded index',
                            'subheading' => 'The editor iframe should render the real saved homepage.',
                            'cta_label' => 'Start here',
                        ],
                    ],
                ],
            ],
        ]);

        $response = $this->actingAs($owner)->get(route('settings.website.preview', ['page' => 'home']));

        $response->assertOk();
        $response->assertSee('data-public-shell="tenant-website"', false);
        $response->assertSee('data-page-key="home"', false);
        $response->assertSee('Canvas', false);
        $response->assertSee('loaded index', false);
        $response->assertSeeText('The editor iframe should render the real saved homepage.');
    }

    public function test_website_editor_preview_route_renders_enabled_full_page_override(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ], [
            'website' => [
                'template_key' => 'strength',
                'page_overrides' => [
                    'home' => [
                        'enabled' => true,
                        'html' => '<main class="preview-override"><h1>Preview override home</h1><script>alert(1)</script></main>',
                    ],
                ],
            ],
        ]);

        $response = $this->actingAs($owner)->get(route('settings.website.preview', ['page' => 'home']));

        $response->assertOk();
        $response->assertSee('data-owner-full-page-override="home"', false);
        $response->assertSee('class="preview-override"', false);
        $response->assertSeeText('Preview override home');
        $response->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_default_source_returns_template_html_ignoring_saved_full_page_override(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ], [
            'website' => [
                'template_key' => 'strength',
                'page_overrides' => [
                    'home' => [
                        'enabled' => true,
                        'html' => '<section><h2>Train stronger this week</h2></section>',
                    ],
                ],
            ],
        ]);

        $response = $this->actingAs($owner)->getJson(route('settings.website.default-source', ['page' => 'home']));

        $response->assertOk()
            ->assertJsonPath('template_key', 'strength')
            ->assertJsonPath('page', 'home');

        $html = (string) $response->json('html');

        $this->assertStringContainsString('data-page-key="home"', $html);
        $this->assertStringNotContainsString('Train stronger this week', $html);
        $this->assertStringNotContainsString('data-owner-full-page-override', $html);
    }

    public function test_default_source_uses_requested_template_and_falls_back_for_unknown_keys(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ], [
            'website' => [
                'template_key' => 'strength',
            ],
        ]);

        $otherTemplate = collect(app(WebsiteTemplateRegistry::class)->all())
            ->pluck('key')
            ->first(fn (string $key) => $key !== 'strength');

        $this->actingAs($owner)
            ->getJson(route('settings.website.default-source', ['page' => 'contact', 'template_key' => $otherTemplate]))
            ->assertOk()
            ->assertJsonPath('template_key', $otherTemplate);

        $this->actingAs($owner)
            ->getJson(route('settings.website.default-source', ['page' => 'contact', 'template_key' => 'not-a-template']))
            ->assertOk()
            ->assertJsonPath('template_key', 'strength');
    }

    public function test_default_source_is_forbidden_without_website_feature(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => false,
        ]);

        $this->actingAs($owner)
            ->getJson(route('settings.website.default-source', ['page' => 'home']))
            ->assertForbidden();
    }

    public function test_website_editor_shows_load_template_defaults_button(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ]);

        $this->actingAs($owner)
            ->get(route('settings.website'))
            ->assertOk()
            ->assertSee('data-load-page-defaults="home"', false)
            ->assertSee('Load template defaults');
    }

    public function test_owner_full_page_overrides_are_sanitized_before_storage(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ]);

        $response = $this->actingAs($owner)
            ->put(route('settings.website.update'), [
                'status' => 'published',
                'template_key' => 'strength',
                'pages' => [
                    'home' => ['enabled' => true],
                    'classes' => ['enabled' => true],
                    'memberships' => ['enabled' => true],
                    'contact' => ['enabled' => true],
                ],
                'page_overrides' => [
                    'home' => [
                        'enabled' => true,
                        'html' => '<main class="owner-home" onclick="bad()"><h1>Owner edited homepage</h1><script>alert(1)</script><a href="javascript:alert(1)">Bad link</a><img src="https://example.com/gym.jpg" onerror="bad"></main>',
                    ],
                ],
            ]);

        $response
            ->assertRedirect(route('settings.website'))
            ->assertSessionHas('success');

        $storedHtml = (string) data_get($owner->fresh()->gym->fresh()->settings, 'website.page_overrides.home.html');

        $this->assertTrue((bool) data_get($owner->fresh()->gym->fresh()->settings, 'website.page_overrides.home.enabled'));
        $this->assertStringContainsString('class="owner-home"', $storedHtml);
        $this->assertStringContainsString('<h1>Owner edited homepage</h1>', $storedHtml);
        $this->assertStringContainsString('<img src="https://example.com/gym.jpg"', $storedHtml);
        $this->assertStringNotContainsString('<script', $storedHtml);
        $this->assertStringNotContainsString('onclick', $storedHtml);
        $this->assertStringNotContainsString('javascript:', $storedHtml);
        $this->assertStringNotContainsString('onerror', $storedHtml);
    }

    public function test_template_page_survives_repeated_editor_saves_with_icons_and_runtime(): void
    {
        $owner = $this->createOwnerWithPackage(['website_enabled' => true]);
        $html = $this->actingAs($owner)
            ->getJson(route('settings.website.default-source', ['page' => 'home', 'template_key' => 'strength']))
            ->assertOk()->json('html');
        $html = str_replace('</main>', '<p id="owner-edit">My edited training offer</p></main>', $html);

        for ($save = 0; $save < 2; $save++) {
            $this->actingAs($owner)->put(route('settings.website.update'), [
                'status' => 'published',
                'template_key' => 'strength',
                'page_overrides' => ['home' => ['enabled' => true, 'html' => $html]],
            ])->assertSessionHasNoErrors()->assertRedirect(route('settings.website'));

            $stored = data_get($owner->fresh()->gym->fresh()->settings, 'website.page_overrides.home.html');
            $this->assertStringContainsString('<svg', $stored);
            $this->assertStringContainsString('viewBox="0 0 24 24"', $stored);
            $this->assertStringContainsString('data-strength-hamburger-icon', $stored);
            $this->assertStringNotContainsString('<script', $stored);
            $this->assertStringContainsString('My edited training offer', $stored);

            $html = $this->actingAs($owner)->get(route('settings.website.preview', ['page' => 'home']))
                ->assertOk()->assertSee('data-website-template-runtime', false)
                ->assertSee('My edited training offer')->getContent();
        }
    }

    public function test_reopening_saved_page_uses_the_current_stylesheet_in_the_editor(): void
    {
        $owner = $this->createOwnerWithPackage(['website_enabled' => true], ['website' => ['page_overrides' => ['home' => [
            'enabled' => true,
            'html' => '<!DOCTYPE html><html><head><link rel="stylesheet" href="/build/assets/app-old123.css"></head><body><h1>Keep this edit</h1></body></html>',
        ]]]]);

        $response = $this->actingAs($owner)->get(route('settings.website'))->assertOk();
        $this->assertSame(1, preg_match('#<textarea[^>]*id="page_override_home"[^>]*>(.*?)</textarea>#s', $response->getContent(), $match));
        $source = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertStringNotContainsString('app-old123.css', $source);
        $this->assertStringContainsString(app(\Illuminate\Foundation\Vite::class)->asset('resources/css/app.css'), $source);
        $this->assertStringContainsString('Keep this edit', $source);
    }

    public function test_a_block_saved_in_front_of_the_doctype_goes_inside_the_page_body(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ]);

        $this->actingAs($owner)
            ->put(route('settings.website.update'), [
                'status' => 'published',
                'template_key' => 'strength',
                'page_overrides' => [
                    'home' => [
                        'enabled' => true,
                        'html' => "\n\n<section><h2>Train stronger this week</h2></section>\n<!DOCTYPE html>\n<html lang=\"en\"><head><meta charset=\"utf-8\"><title>Owner gym home</title></head><body class=\"owner-body\"><main><h1>Serious training</h1></main></body></html>",
                    ],
                ],
            ])
            ->assertRedirect(route('settings.website'));

        $storedHtml = (string) data_get($owner->fresh()->gym->fresh()->settings, 'website.page_overrides.home.html');

        $this->assertStringStartsWith('<!DOCTYPE html>', $storedHtml);
        $this->assertMatchesRegularExpression('#<head>.*<title>Owner gym home</title>.*</head>#s', $storedHtml);
        $this->assertMatchesRegularExpression('#<body class="owner-body">\s*<section><h2>Train stronger this week</h2></section>\s*<main>#', $storedHtml);

        $this->actingAs($owner)
            ->get(route('settings.website.preview', ['page' => 'home']))
            ->assertOk()
            ->assertSee('<title>Owner gym home</title>', false)
            ->assertDontSee('Custom website page', false);
    }

    public function test_owner_can_restore_a_full_page_override_to_template_defaults(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ], [
            'website' => [
                'page_overrides' => [
                    'home' => [
                        'enabled' => true,
                        'html' => '<main><h1>Old override</h1></main>',
                    ],
                ],
            ],
        ]);

        $response = $this->actingAs($owner)
            ->put(route('settings.website.update'), [
                'status' => 'published',
                'template_key' => 'strength',
                'pages' => [
                    'home' => ['enabled' => true],
                    'classes' => ['enabled' => true],
                    'memberships' => ['enabled' => true],
                    'contact' => ['enabled' => true],
                ],
                'page_overrides' => [
                    'home' => [
                        'enabled' => true,
                        'restore' => true,
                        'html' => '<main><h1>Should be cleared</h1></main>',
                    ],
                ],
            ]);

        $response
            ->assertRedirect(route('settings.website'))
            ->assertSessionHas('success');

        $gym = $owner->fresh()->gym->fresh();

        $this->assertFalse((bool) data_get($gym->settings, 'website.page_overrides.home.enabled'));
        $this->assertSame('', data_get($gym->settings, 'website.page_overrides.home.html'));
    }

    public function test_disabled_full_page_override_submission_keeps_template_defaults(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ]);

        $response = $this->actingAs($owner)
            ->put(route('settings.website.update'), [
                'status' => 'published',
                'template_key' => 'strength',
                'pages' => [
                    'home' => ['enabled' => true],
                    'classes' => ['enabled' => true],
                    'memberships' => ['enabled' => true],
                    'contact' => ['enabled' => true],
                ],
                'page_overrides' => [
                    'home' => [
                        'enabled' => false,
                        'html' => '<main><h1>Template source from untouched editor</h1></main>',
                    ],
                ],
            ]);

        $response
            ->assertRedirect(route('settings.website'))
            ->assertSessionHas('success');

        $gym = $owner->fresh()->gym->fresh();

        $this->assertFalse((bool) data_get($gym->settings, 'website.page_overrides.home.enabled'));
        $this->assertSame('', data_get($gym->settings, 'website.page_overrides.home.html'));
    }

    public function test_website_settings_saved_html_preview_is_sanitized_for_legacy_content(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ], [
            'website' => [
                'custom_sections' => [
                    'home' => [
                        'enabled' => true,
                        'html' => '<section><h2>Safe legacy offer</h2><p onclick="bad()">Progression plan.</p><script>alert(1)</script></section>',
                    ],
                ],
            ],
        ]);

        $response = $this->actingAs($owner)->get(route('settings.website'));

        $response->assertOk();
        $response->assertSee('<h2>Safe legacy offer</h2>', false);
        $response->assertSee('<p>Progression plan.</p>', false);
        $response->assertDontSee('onclick="bad()"', false);
        $response->assertDontSee('alert(1)', false);
    }

    public function test_owner_custom_html_sections_are_sanitized_before_storage(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ]);

        $response = $this->actingAs($owner)
            ->put(route('settings.website.update'), [
                'status' => 'published',
                'template_key' => 'strength',
                'pages' => [
                    'home' => ['enabled' => true],
                    'classes' => ['enabled' => true],
                    'memberships' => ['enabled' => true],
                    'contact' => ['enabled' => true],
                ],
                'custom_sections' => [
                    'home' => [
                        'enabled' => true,
                        'html' => '<section><h2>Trial week</h2><p onclick="bad()">Train hard.</p><marquee><script>alert(2)</script><strong onclick="bad()">Safe wrapper text</strong></marquee><script>alert(1)</script><a href="javascript:alert(1)">Join</a><img src="https://example.com/photo.jpg" onerror="bad"></section>',
                    ],
                ],
            ]);

        $response
            ->assertRedirect(route('settings.website'))
            ->assertSessionHas('success');

        $storedHtml = (string) data_get($owner->fresh()->gym->fresh()->settings, 'website.custom_sections.home.html');

        $this->assertStringContainsString('<h2>Trial week</h2>', $storedHtml);
        $this->assertStringContainsString('<p>Train hard.</p>', $storedHtml);
        $this->assertStringContainsString('<strong>Safe wrapper text</strong>', $storedHtml);
        $this->assertStringContainsString('<img src="https://example.com/photo.jpg"', $storedHtml);
        $this->assertStringNotContainsString('<script', $storedHtml);
        $this->assertStringNotContainsString('alert(2)', $storedHtml);
        $this->assertStringNotContainsString('onclick', $storedHtml);
        $this->assertStringNotContainsString('javascript:', $storedHtml);
        $this->assertStringNotContainsString('onerror', $storedHtml);
    }

    public function test_owner_can_persist_brand_tokens_page_content_and_page_images(): void
    {
        Storage::fake('public');

        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ]);

        $response = $this->actingAs($owner)
            ->put(route('settings.website.update'), [
                'status' => 'published',
                'template_key' => 'boutique',
                'brand' => [
                    'primary' => '#111111',
                    'secondary' => '#d4af8c',
                    'accent' => '#e87968',
                ],
                'content' => [
                    'home' => [
                        'hero' => [
                            'heading' => 'Private training. Hotel-level polish.',
                            'subheading' => 'A premium member-facing experience for guests and locals.',
                            'cta_label' => 'Explore club access',
                        ],
                    ],
                    'memberships' => [
                        'hero' => [
                            'heading' => 'Club access, not commodity pricing',
                            'subheading' => 'Every membership tier should feel premium.',
                        ],
                    ],
                    'contact' => [
                        'hero' => [
                            'heading' => 'Plan your visit',
                            'subheading' => 'Contact the club concierge for access and training enquiries.',
                        ],
                    ],
                ],
                'images' => [
                    'home' => [
                        'hero' => $this->fakePng('home-hero.png'),
                    ],
                    'memberships' => [
                        'hero' => $this->fakePng('memberships-hero.png'),
                    ],
                    'contact' => [
                        'hero' => $this->fakePng('contact-hero.png'),
                    ],
                ],
            ]);

        $response
            ->assertRedirect(route('settings.website'))
            ->assertSessionHas('success');

        $gym = $owner->fresh()->gym->fresh();

        $this->assertSame('#111111', data_get($gym->settings, 'website.brand.primary'));
        $this->assertSame('#d4af8c', data_get($gym->settings, 'website.brand.secondary'));
        $this->assertSame('#e87968', data_get($gym->settings, 'website.brand.accent'));
        $this->assertSame(
            'Private training. Hotel-level polish.',
            data_get($gym->settings, 'website.content.home.hero.heading')
        );
        $this->assertSame(
            'Club access, not commodity pricing',
            data_get($gym->settings, 'website.content.memberships.hero.heading')
        );

        $homeHeroPath = data_get($gym->settings, 'website.images.home.hero.path');
        $membershipsHeroPath = data_get($gym->settings, 'website.images.memberships.hero.path');
        $contactHeroPath = data_get($gym->settings, 'website.images.contact.hero.path');

        $this->assertIsString($homeHeroPath);
        $this->assertIsString($membershipsHeroPath);
        $this->assertIsString($contactHeroPath);

        Storage::disk('public')->assertExists($homeHeroPath);
        Storage::disk('public')->assertExists($membershipsHeroPath);
        Storage::disk('public')->assertExists($contactHeroPath);
    }

    public function test_owner_can_persist_strength_template_logo_dimensions(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ]);

        $response = $this->actingAs($owner)
            ->put(route('settings.website.update'), [
                'status' => 'published',
                'template_key' => 'strength',
                'logo' => [
                    'strength' => [
                        'width' => 165,
                        'height' => 150,
                    ],
                ],
            ]);

        $response
            ->assertRedirect(route('settings.website'))
            ->assertSessionHas('success');

        $gym = $owner->fresh()->gym->fresh();

        $this->assertSame(165, data_get($gym->settings, 'website.logo.strength.width'));
        $this->assertSame(150, data_get($gym->settings, 'website.logo.strength.height'));
    }

    public function test_classic_website_settings_show_the_header_logo_size_with_a_preview(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ], [
            'website' => [
                'template_key' => 'strength',
                'logo' => [
                    'strength' => [
                        'width' => 165,
                        'height' => 150,
                    ],
                ],
            ],
        ]);
        $gym = $owner->gym;
        $gym->forceFill(['logo_path' => "gyms/{$gym->id}/logo.png"])->save();

        $html = $this->actingAs($owner)
            ->get(route('settings.website.classic'))
            ->assertOk()
            ->assertSee('Header logo size')
            ->assertSee('name="logo[strength][width]" type="number" min="24" max="180" step="1" value="165"', false)
            ->assertSee('name="logo[strength][height]" type="number" min="24" max="150" step="1" value="150"', false)
            ->assertSee('Saved size: 165px wide, up to 150px tall.')
            ->assertSee('data-classic-logo-preview', false)
            ->assertSee('style="width: 165px;"', false)
            ->assertSee('style="max-height: 150px;"', false)
            ->assertSee(e($gym->fresh()->public_logo_url), false)
            ->getContent();

        // At this width the header shows the logo without the gym name.
        $this->assertSame(1, preg_match('/<span data-classic-logo-name[^>]*>/', $html, $nameTag));
        $this->assertMatchesRegularExpression('/\shidden\b/', $nameTag[0]);
    }

    public function test_classic_website_settings_point_to_general_settings_when_the_gym_has_no_logo(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ]);

        $this->actingAs($owner)
            ->get(route('settings.website.classic'))
            ->assertOk()
            ->assertSee('name="logo[strength][width]"', false)
            ->assertDontSee('data-classic-logo-preview', false)
            ->assertSee("You haven't uploaded a logo yet.", false)
            ->assertSee(route('settings.gym'), false);
    }

    public function test_owner_can_set_the_header_logo_size_from_the_classic_settings_page(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ]);

        $this->actingAs($owner)
            ->put(route('settings.website.update'), [
                'ui' => ['return' => 'classic'],
                'status' => 'published',
                'template_key' => 'strength',
                'logo' => [
                    'strength' => [
                        'width' => 120,
                        'height' => 90,
                    ],
                ],
            ])
            ->assertRedirect(route('settings.website.classic'))
            ->assertSessionHas('success');

        $gym = $owner->fresh()->gym->fresh();

        $this->assertSame(120, data_get($gym->settings, 'website.logo.strength.width'));
        $this->assertSame(90, data_get($gym->settings, 'website.logo.strength.height'));
    }

    public function test_strength_template_logo_dimensions_are_bounded(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ]);

        $this->actingAs($owner)
            ->from(route('settings.website'))
            ->put(route('settings.website.update'), [
                'status' => 'published',
                'template_key' => 'strength',
                'logo' => [
                    'strength' => [
                        'width' => 12,
                        'height' => 180,
                    ],
                ],
            ])
            ->assertRedirect(route('settings.website'))
            ->assertSessionHasErrors([
                'logo.strength.width',
                'logo.strength.height',
            ]);
    }

    public function test_owner_can_persist_slot_based_media_assignments_and_promote_staged_uploads(): void
    {
        Storage::fake('public');

        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ]);

        $stageResponse = $this->actingAs($owner)
            ->postJson(route('settings.website.media.stage'), [
                'file' => $this->fakePng('visit-shot.png'),
            ]);

        $token = (string) $stageResponse->json('token');

        $response = $this->actingAs($owner)
            ->put(route('settings.website.update'), [
                'status' => 'published',
                'template_key' => 'strength',
                'media' => [
                    'promote_tokens' => [$token],
                    'assignments' => [
                        'home.hero.primary' => [
                            'source' => 'catalog',
                            'asset_id' => 'strength-gallery-01',
                        ],
                        'contact.hero.primary' => [
                            'source' => 'staged',
                            'token' => $token,
                        ],
                    ],
                ],
            ]);

        $response
            ->assertRedirect(route('settings.website'))
            ->assertSessionHas('success');

        $gym = $owner->fresh()->gym->fresh();
        $library = (array) data_get($gym->settings, 'website.media.library', []);
        $assignments = (array) data_get($gym->settings, 'website.media.assignments', []);

        $this->assertCount(1, $library);
        $this->assertSame('catalog', $assignments['home.hero.primary']['source'] ?? null);
        $this->assertSame('strength-gallery-01', $assignments['home.hero.primary']['asset_id'] ?? null);
        $this->assertSame('library', $assignments['contact.hero.primary']['source'] ?? null);
        $this->assertSame(data_get($library, '0.id'), $assignments['contact.hero.primary']['asset_id'] ?? null);
    }

    public function test_setting_an_image_slot_back_to_the_template_default_removes_the_saved_image(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ], [
            'website' => [
                'template_key' => 'strength',
                'media' => [
                    'assignments' => [
                        'home.hero.primary' => ['source' => 'catalog', 'asset_id' => 'strength-gallery-01'],
                        'contact.hero.primary' => ['source' => 'catalog', 'asset_id' => 'strength-gallery-01'],
                    ],
                ],
            ],
        ]);

        // What the editor posts after "Use default" on the home hero: the
        // cleared slot as 'default', the untouched one as it was.
        $this->actingAs($owner)
            ->put(route('settings.website.update'), [
                'status' => 'published',
                'template_key' => 'strength',
                'media' => [
                    'assignments' => [
                        'home.hero.primary' => ['source' => 'default'],
                        'contact.hero.primary' => ['source' => 'catalog', 'asset_id' => 'strength-gallery-01'],
                    ],
                ],
            ])
            ->assertRedirect(route('settings.website'))
            ->assertSessionHas('success');

        $assignments = (array) data_get($owner->fresh()->gym->fresh()->settings, 'website.media.assignments', []);

        $this->assertArrayNotHasKey('home.hero.primary', $assignments);
        $this->assertSame('strength-gallery-01', $assignments['contact.hero.primary']['asset_id'] ?? null);
    }

    public function test_saving_the_main_editor_keeps_the_hero_copy_set_on_the_classic_page(): void
    {
        $owner = $this->createOwnerWithPackage([
            'website_enabled' => true,
        ], [
            'website' => [
                'template_key' => 'strength',
                'overrides' => [
                    'hero' => [
                        'heading' => 'Train like it matters',
                        'subheading' => 'Open early, open late.',
                        'cta_label' => 'Book a trial',
                    ],
                ],
            ],
        ]);

        // The main editor has no hero override fields.
        $this->actingAs($owner)
            ->put(route('settings.website.update'), [
                'status' => 'published',
                'template_key' => 'strength',
                'brand' => ['primary' => '#112233'],
            ])
            ->assertSessionHas('success');

        $settings = $owner->fresh()->gym->fresh()->settings;
        $this->assertSame('Train like it matters', data_get($settings, 'website.overrides.hero.heading'));
        $this->assertSame('Open early, open late.', data_get($settings, 'website.overrides.hero.subheading'));
        $this->assertSame('Book a trial', data_get($settings, 'website.overrides.hero.cta_label'));

        // The Classic page sends all three, so clearing one there still works.
        $this->actingAs($owner)
            ->put(route('settings.website.update'), [
                'ui' => ['return' => 'classic'],
                'status' => 'published',
                'template_key' => 'strength',
                'overrides' => [
                    'hero' => [
                        'heading' => '',
                        'subheading' => 'Open early, open late.',
                        'cta_label' => 'Book a trial',
                    ],
                ],
            ])
            ->assertRedirect(route('settings.website.classic'));

        $settings = $owner->fresh()->gym->fresh()->settings;
        $this->assertSame('', data_get($settings, 'website.overrides.hero.heading'));
        $this->assertSame('Book a trial', data_get($settings, 'website.overrides.hero.cta_label'));
    }

    /**
     * @param  array<string, bool>  $features
     * @param  array<string, mixed>  $settings
     */
    private function fakePng(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $name,
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true)
        );
    }

    private function createOwnerWithPackage(array $features, array $settings = []): User
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-website-owner',
            'name' => 'Website Owner Package',
            'description' => 'Website package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 29.99,
            'billing_period' => 'monthly',
            'features' => $features,
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'settings' => array_replace_recursive([
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ], $settings),
        ]);

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
    }
}
