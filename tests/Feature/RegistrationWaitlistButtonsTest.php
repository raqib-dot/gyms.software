<?php

namespace Tests\Feature;

use App\Services\SignupAvailabilityService;
use App\Support\Billing\OnboardingCommitmentFee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * While signups are closed, the marketing site's signup buttons open the
 * "Notify me when registration is open" form (resources/js/app.js) instead
 * of showing the closed message as text that does nothing.
 */
class RegistrationWaitlistButtonsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->signupState(true);
    }

    #[Test]
    public function a_closed_signup_button_opens_the_waitlist_form_and_carries_the_closed_message(): void
    {
        $this->signupState(false, 'Notify me when registration is open');

        $html = Blade::render('<x-signup-cta href="/register?package=7" class="mk-btn mk-btn-secondary pr-tier-cta" waitlist-class="pr-tier-cta">Start Trial</x-signup-cta>');

        // Without JavaScript the button is a link to the contact page.
        $this->assertStringContainsString('href="'.route('contact.localized', ['locale' => 'en']).'"', $html);
        $this->assertStringContainsString('class="registration-waitlist-button pr-tier-cta"', $html);
        $this->assertStringContainsString('data-registration-waitlist aria-haspopup="dialog"', $html);
        $this->assertStringContainsString('<span>Notify me when registration is open</span>', $html);
    }

    #[Test]
    public function closed_buttons_use_the_homepage_style_instead_of_the_callers_style(): void
    {
        $this->signupState(false, 'Registration returns soon');

        $html = Blade::render('<x-signup-cta class="mk-mega-cta">Book a demo</x-signup-cta>');

        $this->assertStringContainsString('class="registration-waitlist-button"', $html);
        $this->assertStringContainsString('<span>Registration returns soon</span>', $html);
        $this->assertStringNotContainsString('class="mk-mega-cta"', $html);
    }

    #[Test]
    public function the_closed_message_is_escaped(): void
    {
        $message = 'Back soon </a><script>alert("waitlist")</script> & ready';
        $this->signupState(false, $message);

        $html = Blade::render('<x-signup-cta class="mk-btn">Start Trial</x-signup-cta>');

        $this->assertStringContainsString(e($message), $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    #[Test]
    public function open_signups_keep_the_signup_link(): void
    {
        $html = Blade::render('<x-signup-cta href="/register?package=7" class="mk-btn mk-btn-secondary" waitlist-class="mk-btn mk-btn-primary">Start Trial</x-signup-cta>');

        $this->assertSame('<a href="/register?package=7" class="mk-btn mk-btn-secondary">Start Trial</a>', trim($html));
    }

    #[Test]
    public function every_trial_button_on_the_pricing_page_opens_the_waitlist_form_while_signups_are_closed(): void
    {
        $this->signupState(false, 'Notify me when registration is open');

        $html = view('plans', ['publicMarketingPackages' => collect()])->render();

        $this->assertStringContainsString('class="registration-waitlist-button pr-tier-cta"', $html);
        $this->assertStringContainsString('class="registration-waitlist-button"', $html);
        // Every plan's button takes the primary style, not only the popular plan's.
        $this->assertStringNotContainsString('mk-btn-secondary pr-tier-cta" data-registration-waitlist', $html);
        $this->assertSame(1, substr_count($html, 'id="registration-waitlist-props"'));
    }

    #[Test]
    public function the_navigation_brings_the_waitlist_form_settings_to_every_marketing_page(): void
    {
        app()->setLocale('fr');

        $html = view('marketing.partials.navigation')->render();

        $this->assertSame(1, preg_match('/<script id="registration-waitlist-props"[^>]*>(.*?)<\/script>/s', $html, $match));
        $settings = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('/fr/registration-waitlist', $settings['submitUrl']);
        $this->assertArrayHasKey('csrf', $settings);
        // Turnstile never runs in tests, so the form must not wait for a widget.
        $this->assertSame(['enabled' => false, 'sitekey' => ''], $settings['turnstile']);
    }

    #[Test]
    public function the_closed_register_message_page_opens_its_own_waitlist_form(): void
    {
        $html = view('registration-closed', ['message' => 'Notify me when registration is open'])->render();

        $this->assertStringContainsString('class="registration-waitlist-button"', $html);
        $this->assertStringContainsString('data-registration-waitlist aria-haspopup="dialog"', $html);
        $this->assertStringContainsString('<span>Notify me when registration is open</span>', $html);
        $this->assertSame(1, substr_count($html, 'id="registration-waitlist-props"'));
        // The translation JSON also contains this phrase as a key and value.
        $visibleHtml = preg_replace('/<script\b[^>]*>.*?<\/script>/s', '', $html);
        $this->assertSame(1, substr_count($visibleHtml, 'Notify me when registration is open'));
        $this->assertStringNotContainsString('#registration-waitlist', $html);
    }

    #[Test]
    public function the_message_page_keeps_custom_closure_copy_separate_from_the_notify_button(): void
    {
        $html = view('registration-closed', ['message' => 'Back soon <script>alert(1)</script>'])->render();

        $this->assertStringContainsString('Back soon &lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('<span>Notify me when registration is open</span>', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
    }

    #[Test]
    public function the_solution_fallback_uses_a_working_waitlist_button_when_signups_are_closed(): void
    {
        $this->signupState(false, 'Notify me when registration is open');

        $html = view('marketing.fitness', ['errors' => new \Illuminate\Support\ViewErrorBag])->render();

        $this->assertStringNotContainsString('<p class="ig-closed"', $html);
        $this->assertMatchesRegularExpression('/id="start-trial"[^>]*>\s*<a[^>]*class="registration-waitlist-button"[^>]*data-registration-waitlist/s', $html);
    }

    #[Test]
    public function the_features_trial_tile_starts_registration_while_signups_are_open(): void
    {
        $tile = $this->featuresTrialTile();

        $this->assertStringContainsString('href="'.route('register').'"', $tile);
        $this->assertStringNotContainsString('data-registration-waitlist', $tile);
        // The trial is priced per currency, the same way checkout charges it.
        $this->assertStringContainsString(e(OnboardingCommitmentFee::label(null)), $tile);
        $this->assertStringContainsString('for 14 days', $tile);
        $this->assertStringContainsString('<span class="fx-trial-action">Start trial</span>', $tile);
    }

    #[Test]
    public function the_features_trial_tile_opens_the_waitlist_form_while_signups_are_closed(): void
    {
        $this->signupState(false, 'Notify me when registration is open');

        $tile = $this->featuresTrialTile();

        $this->assertStringContainsString('href="'.route('contact.localized', ['locale' => 'en']).'"', $tile);
        $this->assertStringContainsString('data-registration-waitlist aria-haspopup="dialog"', $tile);
        $this->assertStringNotContainsString(route('register'), $tile);
        // The price stays on the tile; the closed message takes the place of "Start trial".
        $this->assertStringContainsString(e(OnboardingCommitmentFee::label(null)), $tile);
        $this->assertStringContainsString('<span class="fx-trial-action">Notify me when registration is open</span>', $tile);
        $this->assertStringNotContainsString('Start trial', $tile);
    }

    private function featuresTrialTile(): string
    {
        $html = view('marketing.features', ['errors' => new \Illuminate\Support\ViewErrorBag])->render();

        $this->assertSame(1, preg_match('/<a[^>]*class="fx-menu-tile fx-trial-tile"[^>]*>.*?<\/a>/s', $html, $tile));

        return $tile[0];
    }

    private function signupState(bool $open, string $message = 'Registration will reopen soon'): void
    {
        app()->instance(SignupAvailabilityService::class, new class($open, $message) extends SignupAvailabilityService
        {
            public function __construct(private bool $open, private string $message) {}

            public function isOpen(): bool
            {
                return $this->open;
            }

            public function closedMessage(): string
            {
                return $this->message;
            }
        });
    }
}
