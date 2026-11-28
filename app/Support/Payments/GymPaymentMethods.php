<?php

namespace App\Support\Payments;

use App\Models\Gym;
use App\Models\GymPaymentConnection;

/**
 * The three ways a gym can take money: Stripe, GoCardless and cash at the till.
 *
 * Two screens switch these on and off — Settings → Integrations → Payments and
 * the Finance → Payments ledger — so the reading and the writing live here and
 * both screens agree about what is on.
 */
class GymPaymentMethods
{
    public const STRIPE = 'stripe';

    public const GOCARDLESS = 'gocardless';

    public const CASH = 'cash_at_reception';

    /** @var array<int, string> */
    public const KEYS = [self::STRIPE, self::GOCARDLESS, self::CASH];

    public function __construct(
        private readonly PaymentProviderCountryEligibility $eligibility,
    ) {}

    /**
     * What each method is called and what turning it on actually does.
     *
     * @var array<string, array{label: string, description: string, provider: string|null}>
     */
    private const DEFINITIONS = [
        self::STRIPE => [
            'label' => 'Stripe',
            'description' => 'Card payments for online checkout and customer-present terminal flows.',
            'provider' => 'stripe',
        ],
        self::GOCARDLESS => [
            'label' => 'GoCardless',
            'description' => 'Direct Debit for memberships and phone handoff setup.',
            'provider' => 'gocardless',
        ],
        self::CASH => [
            'label' => 'Cash at reception',
            'description' => 'Let members register now and pay at the counter before their membership activates.',
            'provider' => 'manual',
        ],
    ];

    /**
     * Whether each method is on right now, and whether it could be.
     *
     * @return array<int, array<string, mixed>>
     */
    public function describe(Gym $gym): array
    {
        $countryCode = $this->eligibility->normalizeCountryCode($gym->country);
        $enabled = $this->enabledMap($gym);

        $supported = [
            self::STRIPE => $this->eligibility->stripeSupported($gym->country),
            self::GOCARDLESS => $this->eligibility->goCardlessSupported($gym->country),
            self::CASH => true,
        ];

        $rows = [];

        foreach (self::KEYS as $key) {
            $definition = self::DEFINITIONS[$key];

            $rows[] = [
                'key' => $key,
                'label' => $definition['label'],
                'description' => $definition['description'],
                'provider' => $definition['provider'],
                'supported' => $supported[$key],
                'enabled' => $supported[$key] && $enabled[$key],
                'unsupported_reason' => $supported[$key] ? null : $this->unsupportedReason($key, $countryCode),
            ];
        }

        return $rows;
    }

    /**
     * The on/off state on its own, keyed by method.
     *
     * @return array<string, bool>
     */
    public function enabledMap(Gym $gym): array
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];

        return [
            self::STRIPE => $this->providerEnabled($gym, $settings, 'stripe'),
            self::GOCARDLESS => $this->providerEnabled($gym, $settings, 'gocardless'),
            self::CASH => (bool) data_get($settings, 'payments.surfaces.kiosk_registration.pay_at_reception', true),
        ];
    }

    /**
     * Connecting a provider stores no on/off flag, and checkout
     * (PaymentMethodAvailabilityService) treats a connected provider with no
     * flag as on. It has to read as on here too: apply() writes back whatever
     * this returns, so reading it as off would switch a working provider off
     * on the next save.
     *
     * @param  array<string, mixed>  $settings
     */
    private function providerEnabled(Gym $gym, array $settings, string $provider): bool
    {
        $stored = data_get(
            $settings,
            'payments.providers.'.$provider.'.enabled',
            data_get($settings, 'integrations.'.$provider.'.enabled')
        );

        if ($stored !== null) {
            return (bool) $stored;
        }

        return GymPaymentConnection::existsForGym((int) $gym->id, $provider);
    }

    /**
     * Reasons the given selection cannot be saved, e.g. a provider that does not
     * operate in the country on the gym record.
     *
     * @param  array<int, string>  $methods
     * @return array<int, string>
     */
    public function validate(Gym $gym, array $methods): array
    {
        $errors = [];

        if (in_array(self::STRIPE, $methods, true) && ! $this->eligibility->stripeSupported($gym->country)) {
            $errors[] = 'Stripe is not available for the gym country saved on this account.';
        }

        if (in_array(self::GOCARDLESS, $methods, true) && ! $this->eligibility->goCardlessSupported($gym->country)) {
            $errors[] = 'GoCardless is not available for the gym country saved on this account.';
        }

        return $errors;
    }

    /**
     * Save the selection.
     *
     * Cash stays on when neither provider is on, so a gym is never left with no
     * way at all to take a payment.
     *
     * @param  array<int, string>  $methods
     * @return array<string, bool> the state that was actually written
     */
    public function apply(Gym $gym, array $methods): array
    {
        $stripe = in_array(self::STRIPE, $methods, true);
        $goCardless = in_array(self::GOCARDLESS, $methods, true);
        $cash = in_array(self::CASH, $methods, true) || (! $stripe && ! $goCardless);

        $remoteMethods = array_values(array_filter([
            $stripe ? 'stripe' : null,
            $goCardless ? 'gocardless' : null,
        ]));

        $kioskRegistrationMethods = array_values(array_filter([
            $stripe ? 'card_present' : null,
            $goCardless ? 'gocardless_handoff' : null,
        ]));

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'integrations.stripe.enabled', $stripe);
        data_set($settings, 'integrations.gocardless.enabled', $goCardless);
        data_set($settings, 'payments.providers.stripe.enabled', $stripe);
        data_set($settings, 'payments.providers.gocardless.enabled', $goCardless);
        data_set($settings, 'payments.surfaces.public_website.methods', $remoteMethods);
        data_set($settings, 'payments.surfaces.member_portal.methods', $remoteMethods);
        data_set($settings, 'payments.surfaces.kiosk_registration.methods', $kioskRegistrationMethods);
        data_set($settings, 'payments.surfaces.kiosk_registration.phone_handoff.gocardless', $goCardless);
        data_set($settings, 'payments.surfaces.kiosk_registration.pay_at_reception', $cash);

        $gym->forceFill(['settings' => $settings])->save();

        return [
            self::STRIPE => $stripe,
            self::GOCARDLESS => $goCardless,
            self::CASH => $cash,
        ];
    }

    /**
     * Turn one method on or off, leaving the other two as they are.
     *
     * @return array<string, bool>
     */
    public function toggle(Gym $gym, string $method, bool $enabled): array
    {
        $current = $this->enabledMap($gym);
        $current[$method] = $enabled;

        return $this->apply($gym, array_keys(array_filter($current)));
    }

    /**
     * Switch a provider on because the gym has just connected it.
     *
     * apply() writes all three methods, so a save made before the provider was
     * connected stored it as off and left it out of every surface list. The
     * owner never chose that, and connecting stores no flag of its own, so
     * without this the provider stays off behind a "connected" message.
     *
     * A provider that already reads as on is left alone, so a gym that
     * connects before any save gets nothing written here.
     */
    public function switchOnAfterConnecting(Gym $gym, string $method): void
    {
        if ($this->enabledMap($gym)[$method] ?? true) {
            return;
        }

        if ($this->validate($gym, [$method]) !== []) {
            return;
        }

        $this->toggle($gym, $method, true);
    }

    /**
     * Normalise a submitted list down to keys this class knows.
     *
     * @param  array<int, mixed>  $methods
     * @return array<int, string>
     */
    public function normalize(array $methods): array
    {
        $normalized = array_map(
            static fn ($value): string => strtolower(trim((string) $value)),
            $methods
        );

        return array_values(array_intersect(self::KEYS, array_unique($normalized)));
    }

    private function unsupportedReason(string $key, ?string $countryCode): ?string
    {
        $label = self::DEFINITIONS[$key]['label'];

        return $countryCode === null
            ? sprintf('Add a country to the gym address before enabling %s.', $label)
            : sprintf('%s is not available for the gym country saved on this account.', $label);
    }
}
