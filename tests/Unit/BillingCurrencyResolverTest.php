<?php

namespace Tests\Unit;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Services\BillingCurrencyResolver;
use App\Support\Billing\PlatformCurrency;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BillingCurrencyResolverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'security.proxy.trust_cloudflare_headers' => true,
        ]);
    }

    private function request(array $query = [], array $headers = [], bool $withSession = true): Request
    {
        // CF-IPCountry only counts on a request from a Cloudflare edge.
        $request = Request::create('/plans', 'GET', $query, [], [], ['REMOTE_ADDR' => '172.68.10.11']);
        // Symfony seeds a default "en-us" Accept-Language; start from a blank slate.
        $request->headers->remove('Accept-Language');
        $request->server->remove('HTTP_ACCEPT_LANGUAGE');
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        if ($withSession) {
            $session = new Store('test', new ArraySessionHandler(120));
            $session->start();
            $request->setLaravelSession($session);
        }

        return $request;
    }

    private function resolver(): BillingCurrencyResolver
    {
        return app(BillingCurrencyResolver::class);
    }

    #[Test]
    public function it_defaults_to_the_platform_currency_when_nothing_is_known(): void
    {
        $this->assertSame(PlatformCurrency::DEFAULT, $this->resolver()->resolve($this->request()));
    }

    #[Test]
    public function it_uses_the_edge_country_to_pick_usd_gbp_or_eur(): void
    {
        $this->assertSame('USD', $this->resolver()->resolve($this->request([], ['CF-IPCountry' => 'US'])));
        $this->assertSame('GBP', $this->resolver()->resolve($this->request([], ['CF-IPCountry' => 'GB'])));
        $this->assertSame('EUR', $this->resolver()->resolve($this->request([], ['CF-IPCountry' => 'DE'])));
        $this->assertSame('USD', $this->resolver()->resolve($this->request([], ['CF-IPCountry' => 'JP'])));
    }

    #[Test]
    public function it_ignores_the_accept_language_region(): void
    {
        // "en-US" is the default browser language well outside America.
        // No country header, so both fall through to the platform default.
        $this->assertSame(PlatformCurrency::DEFAULT, $this->resolver()->resolve($this->request([], ['Accept-Language' => 'en-US,en;q=0.9'])));
        $this->assertSame(PlatformCurrency::DEFAULT, $this->resolver()->resolve($this->request([], ['Accept-Language' => 'fr-FR,fr;q=0.8'])));
    }

    #[Test]
    public function an_explicit_switch_wins_and_is_remembered_in_the_session(): void
    {
        $request = $this->request(['currency' => 'eur'], ['CF-IPCountry' => 'US']);

        $this->assertSame('EUR', $this->resolver()->resolve($request));
        $this->assertSame('EUR', $request->session()->get(BillingCurrencyResolver::SESSION_KEY));

        // A later request on the same session keeps the choice over the region.
        $next = $this->request([], ['CF-IPCountry' => 'US']);
        $next->session()->put(BillingCurrencyResolver::SESSION_KEY, 'EUR');
        $this->assertSame('EUR', $this->resolver()->resolve($next));

        // Unsupported codes are ignored.
        $this->assertSame('USD', $this->resolver()->resolve($this->request(['currency' => 'JPY'], ['CF-IPCountry' => 'US'])));
    }

    #[Test]
    public function a_gym_that_has_paid_is_locked_to_its_billing_currency(): void
    {
        $gym = new Gym;
        $gym->forceFill(['billing_currency' => 'USD']);

        $this->assertTrue($this->resolver()->isLocked($gym));
        $this->assertSame('USD', $this->resolver()->resolve($this->request(['currency' => 'EUR'], ['CF-IPCountry' => 'DE']), $gym));

        $fresh = new Gym;
        $this->assertFalse($this->resolver()->isLocked($fresh));
        $this->assertSame('EUR', $this->resolver()->resolve($this->request([], ['CF-IPCountry' => 'DE']), $fresh));
    }

    #[Test]
    public function a_gym_is_quoted_in_its_own_countrys_currency_before_the_visitor_is_looked_at(): void
    {
        $ukGym = new Gym;
        $ukGym->forceFill(['country' => 'GB', 'currency' => 'GBP', 'gym_package_id' => 3, 'subscription_status' => 'active']);

        $this->assertFalse($this->resolver()->isLocked($ukGym));
        $this->assertSame('GBP', $this->resolver()->resolve($this->request([], ['CF-IPCountry' => 'US']), $ukGym));

        // The owner's own switch on the page still wins, and is remembered.
        $this->assertSame('EUR', $this->resolver()->resolve($this->request(['currency' => 'EUR']), $ukGym));
        $request = $this->request([], ['CF-IPCountry' => 'US']);
        $request->session()->put(BillingCurrencyResolver::SESSION_KEY, 'USD');
        $this->assertSame('USD', $this->resolver()->resolve($request, $ukGym));

        // No country: the currency the gym bills its own members in, when it
        // is a platform currency.
        $noCountry = new Gym;
        $noCountry->forceFill(['currency' => 'EUR', 'gym_package_id' => 3, 'subscription_status' => 'active']);
        $this->assertSame('EUR', $this->resolver()->resolve($this->request([], ['CF-IPCountry' => 'US']), $noCountry));

        $exotic = new Gym;
        $exotic->forceFill(['currency' => 'PKR', 'gym_package_id' => 3, 'subscription_status' => 'active']);
        $this->assertSame('USD', $this->resolver()->resolve($this->request([], ['CF-IPCountry' => 'US']), $exotic));

        // Fresh from signup the country is only the table default, so the
        // visitor's region decides until the gym is on a plan.
        $signingUp = new Gym;
        $signingUp->forceFill(['country' => 'GB', 'currency' => 'GBP', 'gym_package_id' => null, 'subscription_status' => 'none']);
        $this->assertSame('USD', $this->resolver()->resolve($this->request([], ['CF-IPCountry' => 'US']), $signingUp));
        $this->assertSame('EUR', $this->resolver()->resolve($this->request([], ['CF-IPCountry' => 'DE']), $signingUp));
    }

    #[Test]
    public function a_stripe_subscription_without_a_written_billing_currency_does_not_lock_the_gym_to_the_package_currency(): void
    {
        // Every package is based in USD, so inferring the lock from the
        // package quoted a UK gym with a subscription in dollars.
        $gym = new Gym;
        $gym->forceFill([
            'country' => 'GB',
            'currency' => 'GBP',
            'gym_package_id' => 3,
            'stripe_customer_id' => 'cus_x',
            'stripe_subscription_id' => 'sub_x',
            'subscription_status' => 'active',
        ]);

        $this->assertFalse($this->resolver()->isLocked($gym));
        $this->assertSame('GBP', $this->resolver()->resolve($this->request(), $gym));
        $this->assertSame('GBP', $gym->resolvedBillingCurrency());

        $gym->forceFill(['billing_currency' => 'USD']);
        $this->assertTrue($this->resolver()->isLocked($gym));
        $this->assertSame('USD', $this->resolver()->resolve($this->request(), $gym));
        $this->assertSame('USD', $gym->resolvedBillingCurrency());
    }

    #[Test]
    public function a_gym_outside_the_platform_currencies_is_billed_in_usd(): void
    {
        $gym = new Gym;
        $gym->forceFill([
            'country' => 'JP',
            'currency' => 'JPY',
            'gym_package_id' => 3,
            'subscription_status' => 'active',
        ]);

        $this->assertSame('USD', $gym->resolvedBillingCurrency());
        $this->assertSame('USD', $this->resolver()->resolve($this->request(), $gym));

        // Before a plan, the gym's member currency is the last fallback.
        $gym->forceFill(['country' => 'GB', 'gym_package_id' => null, 'subscription_status' => null]);
        $this->assertSame('USD', $gym->resolvedBillingCurrency());

        // A billing currency the platform has no price list in is not kept.
        $gym->forceFill(['billing_currency' => 'CHF']);
        $this->assertSame('USD', $gym->resolvedBillingCurrency());
        $this->assertFalse($this->resolver()->isLocked($gym));
    }

    #[Test]
    public function catalogue_resolution_drops_back_to_gbp_when_a_package_is_not_priced_in_the_currency(): void
    {
        $priced = new GymPackage;
        $priced->forceFill(['currency' => 'GBP', 'price' => 49, 'prices' => ['USD' => ['price' => 59, 'stripe_price_id' => 'p']]]);
        $unpriced = new GymPackage;
        $unpriced->forceFill(['currency' => 'GBP', 'price' => 149, 'prices' => []]);

        $request = $this->request([], ['CF-IPCountry' => 'US']);

        $this->assertSame('USD', $this->resolver()->resolveForCatalogue($request, null, [$priced]));
        $this->assertSame('GBP', $this->resolver()->resolveForCatalogue($request, null, [$priced, $unpriced]));

        // A locked gym keeps its currency regardless of the catalogue.
        $gym = new Gym;
        $gym->forceFill(['billing_currency' => 'USD']);
        $this->assertSame('USD', $this->resolver()->resolveForCatalogue($request, $gym, [$unpriced]));

        // A catalogue whose packages are USD-based (no GBP entry at all) reads
        // in USD, whatever the visitor's region — the switcher must highlight
        // the currency the prices are actually shown in.
        $usdBased = new GymPackage;
        $usdBased->forceFill(['currency' => 'USD', 'price' => 49, 'prices' => []]);
        $ukVisitor = $this->request([], ['CF-IPCountry' => 'GB']);
        $this->assertSame('USD', $this->resolver()->resolveForCatalogue($ukVisitor, null, [$usdBased]));

        // …but a EUR entry every package shares wins for a European visitor.
        $usdWithEur = new GymPackage;
        $usdWithEur->forceFill(['currency' => 'USD', 'price' => 49, 'prices' => ['EUR' => ['price' => 45, 'stripe_price_id' => 'e']]]);
        $euVisitor = $this->request([], ['CF-IPCountry' => 'DE']);
        $this->assertSame('EUR', $this->resolver()->resolveForCatalogue($euVisitor, null, [$usdWithEur]));
        $this->assertSame('USD', $this->resolver()->resolveForCatalogue($euVisitor, null, [$usdWithEur, $usdBased]));
    }
}
