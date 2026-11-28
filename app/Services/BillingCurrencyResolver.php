<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Support\Billing\PlatformCurrency;
use Illuminate\Http\Request;

/**
 * Which platform currency (any of PlatformCurrency::SUPPORTED) to price
 * packages and add-ons in for the current visitor or gym.
 *
 * Precedence:
 *   1. The gym's locked billing currency (gyms.billing_currency) — set the
 *      moment the gym first pays, because a Stripe customer cannot switch
 *      currency once invoiced.
 *   2. An explicit ?currency= switch on the page, remembered in the session.
 *   3. The session's remembered choice.
 *   4. The gym's own country, then its own currency, once it is on a plan:
 *      a UK gym is quoted in pounds wherever its owner happens to be.
 *   5. The visitor's edge country (Cloudflare CF-IPCountry).
 *   6. USD, the platform's default price list.
 */
class BillingCurrencyResolver
{
    public const SESSION_KEY = 'billing_currency';

    public const QUERY_KEY = 'currency';

    public function __construct(
        private readonly LocaleResolver $localeResolver,
    ) {}

    public function resolve(Request $request, ?Gym $gym = null): string
    {
        $locked = $this->lockedCurrency($gym);
        if ($locked !== null) {
            return $locked;
        }

        $explicit = PlatformCurrency::normalize(
            $this->scalarInput($request->query(self::QUERY_KEY, $request->input(self::QUERY_KEY))),
            null
        );
        if ($explicit !== null) {
            $this->remember($request, $explicit);

            return $explicit;
        }

        if ($request->hasSession()) {
            $remembered = PlatformCurrency::normalize($request->session()->get(self::SESSION_KEY), null);
            if ($remembered !== null) {
                return $remembered;
            }
        }

        $own = $this->gymOwnCurrency($gym);
        if ($own !== null) {
            return $own;
        }

        $country = $this->detectCountry($request);
        if ($country !== null) {
            return PlatformCurrency::forCountry($country);
        }

        return PlatformCurrency::DEFAULT;
    }

    /**
     * resolve(), then drop back to a currency every package in the catalogue
     * is priced in when the resolved one is missing — so a pricing page reads
     * in a single currency rather than mixing symbols. Prefers the default
     * currency, then the catalogue's own base currency. A locked gym keeps
     * its currency regardless.
     *
     * @param  iterable<int, mixed>  $packages
     */
    public function resolveForCatalogue(Request $request, ?Gym $gym, iterable $packages): string
    {
        $currency = $this->resolve($request, $gym);
        if ($this->isLocked($gym)) {
            return $currency;
        }

        $common = null;
        foreach ($packages as $package) {
            if (! $package instanceof GymPackage) {
                continue;
            }

            $available = $package->availableCurrencies();
            $common = $common === null ? $available : array_values(array_intersect($common, $available));
        }

        if ($common === null || in_array($currency, $common, true)) {
            return $currency;
        }

        if (in_array(PlatformCurrency::DEFAULT, $common, true)) {
            return PlatformCurrency::DEFAULT;
        }

        foreach (PlatformCurrency::supported() as $candidate) {
            if (in_array($candidate, $common, true)) {
                return $candidate;
            }
        }

        return $currency;
    }

    /**
     * The currency a gym is already committed to, or null when it may still
     * choose. Only gyms.billing_currency counts: checkout writes it when the
     * gym first pays, and the Stripe subscription sync fills it from the
     * subscription's own currency. It used to be inferred from the package
     * for any gym with a Stripe subscription, which quoted every such gym in
     * USD once the catalogue's base currency moved there.
     */
    public function lockedCurrency(?Gym $gym): ?string
    {
        if (! $gym instanceof Gym) {
            return null;
        }

        return PlatformCurrency::normalize($gym->billing_currency, null);
    }

    /**
     * The currency a gym would be quoted in from what it says about itself:
     * its country first, then the currency it bills its own members in when
     * that is a platform currency. A gym that has not picked a plan yet says
     * nothing — its country is still the signup default — so the visitor's
     * own region decides, as on the public pages.
     */
    public function gymOwnCurrency(?Gym $gym): ?string
    {
        if (! $gym instanceof Gym || $gym->awaitingFirstPackage()) {
            return null;
        }

        return $gym->countryBillingCurrency() ?? PlatformCurrency::normalize($gym->currency, null);
    }

    public function isLocked(?Gym $gym): bool
    {
        return $this->lockedCurrency($gym) !== null;
    }

    public function remember(Request $request, string $currency): void
    {
        $normalized = PlatformCurrency::normalize($currency, null);
        if ($normalized === null || ! $request->hasSession()) {
            return;
        }

        $request->session()->put(self::SESSION_KEY, $normalized);
    }

    /**
     * The visitor's country from the trusted edge header (Cloudflare
     * CF-IPCountry). Accept-Language is deliberately not used: "en-US" is the
     * default browser language far outside America, so it says little about
     * where the gym is.
     */
    public function detectCountry(Request $request): ?string
    {
        return $this->localeResolver->requestCountryCode($request);
    }

    private function scalarInput(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }
}
