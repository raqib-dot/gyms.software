<?php

namespace Tests\Feature;

use App\Models\GymPackage;
use App\Services\SignupAvailabilityService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HomepageReactPayloadTest extends TestCase
{
    #[Test]
    public function react_payload_preserves_catalog_text_without_allowing_script_breakout(): void
    {
        $description = '</script><script>alert("catalog")</script> & gym tools';
        $package = new GymPackage();
        $package->forceFill([
            'id' => 123, 'code' => 'growth', 'name' => 'Growth & Studio',
            'description' => $description, 'is_active' => true, 'is_public' => true,
            'currency' => 'GBP', 'price' => 1234.50, 'billing_period' => 'monthly',
            'features' => ['classes' => true, 'kiosk' => true, 'reports' => true],
            'limits' => ['max_members' => 2500, 'max_gyms' => null, 'max_classes' => 20],
        ]);

        $html = view('welcome', ['publicMarketingPackages' => collect([$package])])->render();
        $payload = $this->payload($html);

        $this->assertCount(1, $payload['packages']);
        $this->assertSame($description, $payload['packages'][0]['description']);
        $this->assertSame('£1,234.50', $payload['packages'][0]['priceLabel']);
        $this->assertSame(route('register', ['package' => 123]), $payload['packages'][0]['signupUrl']);
        $this->assertSame('2,500 members', $payload['packages'][0]['features'][0]['value']);
        $this->assertSame('Unlimited gyms', $payload['packages'][0]['features'][1]['value']);
        $this->assertStringNotContainsString($description, $html);
    }

    #[Test]
    public function react_payload_keeps_signup_closure_and_locale_aware_destinations(): void
    {
        app()->setLocale('fr');
        app()->instance(SignupAvailabilityService::class, new class extends SignupAvailabilityService {
            public function isOpen(): bool
            {
                return false;
            }

            public function closedMessage(): string
            {
                return 'Registration returns soon';
            }
        });

        $html = view('welcome', ['publicMarketingPackages' => collect()])->render();
        $payload = $this->payload($html);

        $this->assertFalse($payload['signup']['open']);
        $this->assertSame('Registration returns soon', $payload['signup']['closedMessage']);
        $this->assertSame([], $payload['packages']);
        $this->assertStringEndsWith('/fr/contact', $payload['urls']['contact']);
        $this->assertStringEndsWith('/fr/pricing', $payload['urls']['pricing']);
        $this->assertStringEndsWith('/fr/privacy', $payload['urls']['privacy']);
        // The fallback's trial button opens the waitlist form, labelled with the message.
        $this->assertStringContainsString(
            '<span>Registration returns soon</span>',
            $html,
        );
        $this->assertStringContainsString('href="'.route('privacy.localized', ['locale' => 'fr']).'"', $html);
        $this->assertStringContainsString('href="'.route('terms.localized', ['locale' => 'fr']).'"', $html);
    }

    #[Test]
    public function yearly_quotes_use_the_backend_annual_price_in_the_displayed_currency(): void
    {
        foreach ([
            [100, 900, 'GBP', [], '75', '£75', '£900', 25],
            [12.99, 140.29, 'GBP', [], '11.69', '£11.69', '£140.29', 10],
            [100, 1200, 'GBP', [], '100', '£100', '£1,200', 0],
            [100, 1500, 'GBP', [], '125', '£125', '£1,500', 0],
            [100, 900, 'USD', ['USD' => ['price' => 50, 'annual_price' => 480]], '40', '$40', '$480', 20],
            [100, 900, 'EUR', [], '75', '£75', '£900', 25],
        ] as [$monthly, $annual, $currency, $prices, $price, $priceLabel, $totalLabel, $savingsPercent]) {
            $package = new GymPackage();
            $package->forceFill([
                'id' => 321, 'code' => 'starter', 'name' => 'Starter',
                'is_active' => true, 'is_public' => true, 'currency' => 'GBP',
                'price' => $monthly, 'annual_price' => $annual, 'prices' => $prices, 'billing_period' => 'monthly',
                'features' => [], 'limits' => [],
            ]);

            $payload = $this->payload(view('welcome', [
                'publicMarketingPackages' => collect([$package]),
                'pricingCurrency' => $currency,
            ])->render());

            $this->assertSame([
                'price' => $price, 'priceLabel' => $priceLabel, 'totalLabel' => $totalLabel,
                'savingsPercent' => $savingsPercent,
            ], $payload['packages'][0]['yearly'] ?? null);
        }
    }

    #[Test]
    public function yearly_quotes_do_not_invent_missing_prices_or_mix_currencies(): void
    {
        foreach ([
            ['annual_price' => null],
            ['annual_price' => 0],
            ['annual_price' => -1],
            ['annual_price' => null, 'annual_stripe_price_id' => 'price_annual_without_amount'],
            ['annual_price' => 900, 'prices' => ['USD' => ['price' => 50]]],
        ] as $attributes) {
            $package = new GymPackage();
            $package->forceFill(array_merge([
                'id' => 321, 'code' => 'starter', 'name' => 'Starter',
                'is_active' => true, 'is_public' => true, 'currency' => 'GBP',
                'price' => 100, 'billing_period' => 'monthly', 'features' => [], 'limits' => [],
            ], $attributes));
            $payload = $this->payload(view('welcome', [
                'publicMarketingPackages' => collect([$package]), 'pricingCurrency' => 'USD',
            ])->render());

            $this->assertNull($payload['packages'][0]['yearly']);
        }
    }

    #[Test]
    public function notify_me_opens_the_registration_waitlist_form_instead_of_sign_up(): void
    {
        app()->setLocale('fr');

        $html = view('welcome', ['publicMarketingPackages' => collect()])->render();

        // The navigation brings the form's settings to every marketing page.
        $this->assertSame(1, preg_match('/<script id="registration-waitlist-props"[^>]*>(.*?)<\/script>/s', $html, $match));
        $waitlist = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringEndsWith('/fr/registration-waitlist', $waitlist['submitUrl']);
        // Turnstile never runs in tests, so the form must not wait for a widget.
        $this->assertSame(['enabled' => false, 'sitekey' => ''], $waitlist['turnstile']);
        // The waitlist form needs JavaScript, so the server-rendered button is a
        // link to the contact page rather than to sign-up.
        $this->assertStringContainsString(
            '<a href="'.route('contact.localized', ['locale' => 'fr']).'" class="registration-waitlist-button" data-registration-waitlist aria-haspopup="dialog">',
            $html,
        );
    }

    #[Test]
    public function the_trial_copy_quotes_the_fee_checkout_charges_in_the_page_currency(): void
    {
        // The shipped catalogue has no package coded "trial"; the fee is not a package.
        foreach (['USD' => '$13.99', 'GBP' => '£9.99', 'INR' => '₹1,299'] as $currency => $fee) {
            $payload = $this->payload($this->renderHomeIn($currency, collect([
                $this->catalogPackage('basic', 68, ['GBP' => ['price' => 50], 'INR' => ['price' => 6500]]),
            ])));

            $this->assertStringStartsWith($fee.' for 14 days.', $payload['trialDescription'], $currency);
            $this->assertSame(\App\Support\Billing\OnboardingCommitmentFee::label($currency), $fee);
        }
    }

    #[Test]
    public function book_live_demo_goes_to_the_contact_page_not_the_paid_signup(): void
    {
        $html = view('welcome', ['publicMarketingPackages' => collect()])->render();

        $this->assertSame(1, preg_match('/<a href="([^"]+)" class="hp-button hp-button-white">Book live demo<\/a>/', $html, $match));
        $this->assertSame(route('contact.localized', ['locale' => 'en']), $match[1]);
    }

    #[Test]
    public function search_engines_get_the_real_price_range_in_the_currency_it_is_labelled_with(): void
    {
        $packages = collect([
            $this->catalogPackage('basic', 68, ['GBP' => ['price' => 50]]),
            $this->catalogPackage('scale', 337, ['GBP' => ['price' => 250]]),
            $this->catalogPackage('pro', 567, ['GBP' => ['price' => 420]]),
        ]);

        $gbp = $this->softwareOffer($this->renderHomeIn('GBP', $packages));
        $this->assertSame(['GBP', '50', '420', 3], [$gbp['priceCurrency'], $gbp['lowPrice'], $gbp['highPrice'], $gbp['offerCount']]);

        $usd = $this->softwareOffer($this->renderHomeIn('USD', $packages));
        $this->assertSame(['USD', '68', '567', 3], [$usd['priceCurrency'], $usd['lowPrice'], $usd['highPrice'], $usd['offerCount']]);

        // No INR prices: publish no range rather than dollar amounts under INR.
        $inr = $this->softwareOffer($this->renderHomeIn('INR', $packages));
        $this->assertNull($inr);
    }

    /**
     * The page reads its currency from the request (the view composer
     * overwrites a passed-in value), as a visitor choosing it would.
     */
    private function renderHomeIn(string $currency, $packages): string
    {
        $this->app['request']->query->set('currency', $currency);

        try {
            return view('welcome', ['publicMarketingPackages' => $packages])->render();
        } finally {
            $this->app['request']->query->remove('currency');
        }
    }

    private function catalogPackage(string $code, float $usd, array $prices): GymPackage
    {
        $package = new GymPackage();
        $package->forceFill([
            'id' => crc32($code) % 1000, 'code' => $code, 'name' => ucfirst($code),
            'is_active' => true, 'is_public' => true, 'currency' => 'USD',
            'price' => $usd, 'prices' => $prices, 'billing_period' => 'monthly',
            'features' => [], 'limits' => [],
        ]);

        return $package;
    }

    private function softwareOffer(string $html): ?array
    {
        preg_match_all('/<script[^>]*type="application\/ld\+json"[^>]*>(.*?)<\/script>/s', $html, $matches);
        foreach ($matches[1] as $json) {
            $entries = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            foreach (array_is_list($entries) ? $entries : [$entries] as $entry) {
                if (($entry['@type'] ?? null) === 'SoftwareApplication') {
                    return $entry['offers'] ?? null;
                }
            }
        }

        $this->fail('No SoftwareApplication structured data on the homepage.');
    }

    private function payload(string $html): array
    {
        $this->assertSame(1, preg_match('/<script id="marketing-home-props"[^>]*>(.*?)<\/script>/s', $html, $match));

        return json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
