<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

/**
 * The live preview on /settings/website sits in a sandboxed iframe that may
 * not run scripts. Whatever it loads must carry no scripts, or every load
 * logs blocked-script and CORS errors, and content revealed by a script must
 * still be visible.
 */
class WebsiteEditorFramedPreviewTest extends TestCase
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

    public function test_the_settings_page_frames_the_script_free_preview(): void
    {
        $owner = $this->createOwner();

        $html = (string) $this->actingAs($owner)->get(route('settings.website'))->assertOk()->getContent();

        $this->assertSame(1, preg_match('/<iframe[^>]*data-website-editor-live-preview="1"[^>]*>/s', $html, $frame));
        $this->assertStringContainsString('sandbox=""', $frame[0]);
        $this->assertStringContainsString(
            'src="'.e(route('settings.website.preview', ['page' => 'home', 'frame' => 1])).'"',
            $frame[0],
        );
        $this->assertStringContainsString(
            str_replace('/', '\\/', route('settings.website.preview', ['page' => 'classes', 'frame' => 1])),
            $html,
        );
    }

    public function test_the_framed_template_preview_carries_no_scripts(): void
    {
        $owner = $this->createOwner();

        $framed = (string) $this->actingAs($owner)
            ->get(route('settings.website.preview', ['page' => 'home', 'frame' => 1]))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('data-public-shell="tenant-website"', false)
            ->getContent();

        $this->assertDoesNotMatchRegularExpression('/<script\b/i', $framed);
        $this->assertDoesNotMatchRegularExpression('/rel=["\']modulepreload["\']/i', $framed);
        $this->assertStringContainsString('[data-reveal], [data-strength-reveal]', $framed);

        // The sidebar's "Website preview" opens the same page in its own tab,
        // where scripts run, so that one stays whole.
        $this->get(route('settings.website.preview', ['page' => 'home']))
            ->assertOk()
            ->assertSee('<script', false);
    }

    public function test_the_framed_full_page_override_preview_carries_no_scripts(): void
    {
        $owner = $this->createOwner([
            'page_overrides' => [
                'home' => ['enabled' => true, 'html' => '<main><h1 data-reveal>Owner home</h1></main>'],
            ],
        ]);

        $framed = (string) $this->actingAs($owner)
            ->get(route('settings.website.preview', ['page' => 'home', 'frame' => 1]))
            ->assertOk()
            ->assertSee('data-owner-full-page-override="home"', false)
            ->assertSeeText('Owner home')
            ->getContent();

        $this->assertDoesNotMatchRegularExpression('/<script\b/i', $framed);
        $this->assertStringContainsString('[data-reveal], [data-strength-reveal]', $framed);
    }

    /**
     * The preview is only for looking at, but it should show the page as a
     * visitor sees it, without anything flashed into the owner's session.
     */
    public function test_the_preview_never_shows_what_was_flashed_into_the_owners_session(): void
    {
        $owner = $this->createOwner([
            'page_overrides' => [
                'contact' => ['enabled' => true, 'html' => '<main>'
                    .'<form method="POST" action="/en/contact/enquiry">'
                    .'<input type="text" name="full_name">'
                    .'<textarea name="message"></textarea>'
                    .'<button type="submit">Send</button></form></main>'],
            ],
        ]);
        $flashed = $this->flashedOwnerSession();

        // A saved page.
        $this->actingAs($owner)->withSession($flashed)
            ->get(route('settings.website.preview', ['page' => 'contact']))
            ->assertOk()
            ->assertSee('data-owner-full-page-override="contact"', false)
            ->assertDontSee('Qzxflash', false)
            ->assertDontSee('data-saved-page-notice', false);

        // A template page.
        $gym = Gym::query()->findOrFail($owner->gym_id);
        $gym->forceFill(['settings' => array_replace_recursive($gym->settings, [
            'website' => ['page_overrides' => ['contact' => ['enabled' => false]]],
        ])])->save();

        $this->withSession($flashed)
            ->get(route('settings.website.preview', ['page' => 'contact']))
            ->assertOk()
            ->assertSee('name="message"', false)
            ->assertDontSee('Qzxflash', false);
    }

    /**
     * The editor starts from the template HTML in the page_overrides textarea,
     * and the owner can save that as the page every visitor gets. The notice
     * shown after a settings save, and any errors or form input, must not be
     * in it. The settings page itself still shows its own notice.
     */
    public function test_the_editor_copy_of_a_template_page_leaves_out_what_was_flashed_into_the_owners_session(): void
    {
        $owner = $this->createOwner();

        $html = (string) $this->actingAs($owner)
            ->withSession($this->flashedOwnerSession())
            ->get(route('settings.website'))
            ->assertOk()
            ->getContent();

        $this->assertSame(
            1,
            preg_match('/<textarea[^>]*name="page_overrides\[contact\]\[html\]"[^>]*>(.*?)<\/textarea>/s', $html, $textarea),
        );
        $editorSource = html_entity_decode($textarea[1], ENT_QUOTES | ENT_HTML5);

        $this->assertStringContainsString('name="full_name"', $editorSource);
        $this->assertStringNotContainsString('Qzxflash', $editorSource);

        // The owner's own notice still shows on the settings page.
        $this->assertStringContainsString('Flashed notice Qzxflash', str_replace($textarea[0], '', $html));
    }

    /**
     * A notice, an error, a field error and form input, as the owner's session
     * holds them right after a redirect.
     *
     * @return array<string, mixed>
     */
    private function flashedOwnerSession(): array
    {
        return [
            '_old_input' => ['full_name' => 'Typed Name Qzxflash', 'message' => 'Typed message Qzxflash'],
            'success' => 'Flashed notice Qzxflash',
            'error' => 'Flashed error Qzxflash',
            'errors' => (new ViewErrorBag)->put('default', new MessageBag(['full_name' => ['Flashed field error Qzxflash']])),
        ];
    }

    /**
     * @param  array<string, mixed>  $website
     */
    private function createOwner(array $website = []): User
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-website-framed-preview',
            'name' => 'Website Owner Package',
            'description' => 'Website package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 29.99,
            'billing_period' => 'monthly',
            'features' => ['website_enabled' => true],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
                'website' => array_replace_recursive([
                    'status' => 'draft',
                    'template_key' => 'strength',
                ], $website),
            ],
        ]);

        return User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
    }
}
