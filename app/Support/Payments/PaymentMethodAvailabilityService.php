<?php

namespace App\Support\Payments;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\StripeTerminalReader;
use App\Services\GoCardlessPartnerService;
use App\Services\StripeConnectedAccountService;
use App\Services\StripePartnerService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

class PaymentMethodAvailabilityService
{
    /**
     * @var array<int, ?string>
     */
    private array $stripeReadinessIssuesByGym = [];

    /**
     * One availability chain asks for the GoCardless connection up to five
     * times (reason → healthy → handoff → healthy again, plus the enabled
     * probe), and each un-memoized ask was its own SELECT. Same lifetime as
     * the Stripe memo above.
     *
     * @var array<int, GymPaymentConnection|null>
     */
    private array $gocardlessConnectionByGym = [];

    /**
     * @var array<int, bool>
     */
    private array $gocardlessProviderExistsByGym = [];

    /**
     * @return array<string, mixed>
     */
    public function forGym(Gym $gym): array
    {
        return [
            'providers' => [
                'gocardless' => [
                    'enabled' => $this->providerEnabled($gym, 'gocardless'),
                    'healthy' => $this->gocardlessHealthy($gym),
                ],
                'stripe' => [
                    'enabled' => $this->providerEnabled($gym, 'stripe'),
                    'healthy' => $this->stripeHealthy($gym),
                ],
                'paypal' => [
                    'enabled' => $this->providerEnabled($gym, 'paypal'),
                    'healthy' => $this->paypalHealthy($gym),
                ],
            ],
        ];
    }

    /**
     * @return array<string, array{available: bool, reason: ?string}>
     */
    public function forSurface(Gym $gym, string $surface): array
    {
        $methods = ['gocardless', 'stripe', 'card_present', 'stripe_reader', 'paypal', 'pay_at_reception'];
        $resolved = [];

        foreach ($methods as $method) {
            $resolved[$method] = [
                'available' => $this->methodIsAvailable($gym, $surface, $method),
                'reason' => $this->reasonUnavailable($gym, $surface, $method),
            ];
        }

        return $resolved;
    }

    public function methodIsAvailable(Gym $gym, string $surface, string $method): bool
    {
        return $this->reasonUnavailable($gym, $surface, $method) === null;
    }

    public function reasonUnavailable(Gym $gym, string $surface, string $method): ?string
    {
        if (!in_array($surface, PaymentSurface::all(), true)) {
            return 'Unsupported payment surface.';
        }

        return match ($method) {
            'gocardless' => $this->gocardlessReason($gym, $surface),
            'stripe' => $this->stripeReason($gym, $surface),
            'card_present' => $this->cardPresentReason($gym, $surface),
            'stripe_reader' => $this->stripeReaderReason($gym, $surface),
            'paypal' => $this->paypalReason($gym, $surface),
            'pay_at_reception' => $this->payAtReceptionReason($gym, $surface),
            default => 'Unsupported payment method.',
        };
    }

    private function stripeReason(Gym $gym, string $surface): ?string
    {
        if (
            $surface !== PaymentSurface::PUBLIC_WEBSITE
            && $surface !== PaymentSurface::MEMBER_PORTAL
        ) {
            return 'Stripe customer-not-present checkout is not offered on this surface.';
        }

        if (!$this->providerEnabled($gym, 'stripe')) {
            return 'Stripe is disabled in Gym Settings > Integrations.';
        }

        $stripeReadinessIssue = $this->stripeReadinessIssue($gym);
        if ($stripeReadinessIssue !== null) {
            return $stripeReadinessIssue;
        }

        return in_array('stripe', $this->surfaceMethods($gym, $surface), true)
            ? null
            : 'Stripe is not enabled for this payment surface.';
    }

    private function gocardlessReason(Gym $gym, string $surface): ?string
    {
        if ($surface === PaymentSurface::KIOSK_REGISTRATION) {
            return 'GoCardless is offered by phone handoff only on kiosk registration terminals.';
        }

        if ($surface === PaymentSurface::KIOSK_RENEWAL) {
            return 'GoCardless is not offered on kiosk renewal terminals.';
        }

        if (!$this->providerEnabled($gym, 'gocardless')) {
            return 'GoCardless is disabled in Gym Settings > Integrations.';
        }

        $connection = $this->gocardlessConnection($gym);
        if (!$connection) {
            return 'GoCardless is not connected for this gym.';
        }

        $verificationStatus = $this->gocardlessVerificationStatus($connection);
        if ($verificationStatus === 'action_required') {
            return 'GoCardless account setup is incomplete. Complete verification in Gym Settings > Integrations.';
        }
        if ($verificationStatus === 'in_review') {
            return 'GoCardless account verification is in review. Payments will be available once verification is approved.';
        }
        if ($verificationStatus === 'unknown') {
            return 'GoCardless account verification status is pending. Finish setup in GoCardless before taking payments.';
        }

        if (!$this->gocardlessHealthy($gym)) {
            return 'GoCardless is not connected for this gym.';
        }

        $allowed = match ($surface) {
            PaymentSurface::PUBLIC_WEBSITE,
            PaymentSurface::MEMBER_PORTAL => in_array('gocardless', $this->surfaceMethods($gym, $surface), true),
            PaymentSurface::KIOSK_REGISTRATION_HANDOFF => $this->kioskGoCardlessHandoffEnabled($gym),
            default => false,
        };

        return $allowed ? null : 'GoCardless is not enabled for this payment surface.';
    }

    private function cardPresentReason(Gym $gym, string $surface): ?string
    {
        if (
            $surface !== PaymentSurface::KIOSK_REGISTRATION
            && $surface !== PaymentSurface::KIOSK_RENEWAL
            && $surface !== PaymentSurface::POS
        ) {
            return 'Customer-present card payments are not supported on this surface.';
        }

        if (!$this->providerEnabled($gym, 'stripe')) {
            return 'Stripe is disabled in Gym Settings > Integrations.';
        }

        $stripeReadinessIssue = $this->stripeReadinessIssue($gym);
        if ($stripeReadinessIssue !== null) {
            return $stripeReadinessIssue;
        }

        if ($surface === PaymentSurface::KIOSK_REGISTRATION || $surface === PaymentSurface::KIOSK_RENEWAL) {
            return in_array('card_present', $this->surfaceMethods($gym, $surface), true)
                ? null
                : 'Card payments are disabled for this kiosk terminal.';
        }

        return null;
    }

    /**
     * Whether this gym could take a payment on a card reader at all.
     *
     * Deliberately not the same question as "can this terminal": which reader a
     * given kiosk pushes to is per-licence, and lives on the kiosk link. This
     * only answers whether the gym has Stripe working and owns a reader, which
     * is what decides whether the option is worth showing anywhere.
     *
     * There is no per-surface on/off switch to check. A reader is physically in
     * one room, so registering one and assigning it to a terminal is the whole
     * of the gym's intent — a second toggle would only be a way to break it.
     */
    private function stripeReaderReason(Gym $gym, string $surface): ?string
    {
        if (
            $surface !== PaymentSurface::KIOSK_REGISTRATION
            && $surface !== PaymentSurface::KIOSK_RENEWAL
            && $surface !== PaymentSurface::POS
        ) {
            return 'Card readers only take payments at a terminal in the gym.';
        }

        if (!$this->providerEnabled($gym, 'stripe')) {
            return 'Stripe is disabled in Gym Settings > Integrations.';
        }

        $stripeReadinessIssue = $this->stripeReadinessIssue($gym);
        if ($stripeReadinessIssue !== null) {
            return $stripeReadinessIssue;
        }

        return $this->gymHasCardReader($gym)
            ? null
            : 'No card reader has been registered for this gym yet.';
    }

    /**
     * The table is missing on nodes that have not run the reader migration yet,
     * and a gym with no readers is the same answer as a gym on an older node.
     */
    private function gymHasCardReader(Gym $gym): bool
    {
        if (!Schema::hasTable('stripe_terminal_readers')) {
            return false;
        }

        return StripeTerminalReader::query()
            ->where('gym_id', (int) $gym->id)
            ->whereNull('archived_at')
            ->exists();
    }

    private function paypalReason(Gym $gym, string $surface): ?string
    {
        if ($surface === PaymentSurface::KIOSK_REGISTRATION || $surface === PaymentSurface::KIOSK_REGISTRATION_HANDOFF) {
            return 'PayPal is not offered on kiosk registration terminals.';
        }

        if ($surface === PaymentSurface::KIOSK_RENEWAL) {
            return 'PayPal is not offered on kiosk terminals.';
        }

        if (!$this->providerEnabled($gym, 'paypal')) {
            return 'PayPal is disabled in Gym Settings > Integrations.';
        }

        if (!$this->paypalHealthy($gym)) {
            return 'PayPal credentials are incomplete for this gym.';
        }

        // PayPal has no per-surface switch. The saved surface lists only ever
        // hold Stripe and GoCardless, so looking for PayPal in them took it
        // off the website and member portal as soon as a list was saved.
        return $surface === PaymentSurface::PUBLIC_WEBSITE || $surface === PaymentSurface::MEMBER_PORTAL
            ? null
            : 'PayPal is not enabled for this payment surface.';
    }

    private function payAtReceptionReason(Gym $gym, string $surface): ?string
    {
        if ($surface !== PaymentSurface::KIOSK_REGISTRATION && $surface !== PaymentSurface::KIOSK_RENEWAL) {
            return 'Pay at reception is only valid on kiosk terminals.';
        }

        return $this->registrationPayAtReceptionEnabled($gym)
            ? null
            : 'Pay at reception is disabled for this kiosk terminal.';
    }

    /**
     * @return array<int, string>
     */
    private function surfaceMethods(Gym $gym, string $surface): array
    {
        $normalized = data_get($gym->settings, 'payments.surfaces.' . $surface . '.methods');
        if (is_array($normalized)) {
            return array_values(array_map(static fn (mixed $method): string => (string) $method, $normalized));
        }

        return match ($surface) {
            PaymentSurface::KIOSK_REGISTRATION,
            PaymentSurface::KIOSK_RENEWAL => $this->legacyKioskRegistrationMethods($gym),
            PaymentSurface::PUBLIC_WEBSITE,
            PaymentSurface::MEMBER_PORTAL => $this->legacyRemoteSurfaceMethods($gym),
            default => [],
        };
    }

    /**
     * @return array<int, string>
     */
    private function legacyKioskRegistrationMethods(Gym $gym): array
    {
        $methods = data_get($gym->kiosk_settings, 'registration_payment_methods', ['stripe', 'paypal']);
        $methods = is_array($methods) ? $methods : [];

        $normalized = [];
        foreach ($methods as $method) {
            $value = (string) $method;
            if ($value === 'stripe') {
                $normalized[] = 'card_present';
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * What the website and member portal offer while no method list has been
     * saved for them. Public so the first save of a list can start from this
     * and not drop a provider that was being offered.
     *
     * @return array<int, string>
     */
    public function legacyRemoteSurfaceMethods(Gym $gym): array
    {
        $methods = [];

        if ($this->providerEnabled($gym, 'gocardless')) {
            $methods[] = 'gocardless';
        }

        if ($this->providerEnabled($gym, 'stripe')) {
            $methods[] = 'stripe';
        }

        if ($this->providerEnabled($gym, 'paypal')) {
            $methods[] = 'paypal';
        }

        return $methods;
    }

    private function registrationPayAtReceptionEnabled(Gym $gym): bool
    {
        return (bool) data_get($gym->settings, 'payments.surfaces.kiosk_registration.pay_at_reception',
            data_get($gym->kiosk_settings, 'registration_pay_at_reception', true)
        );
    }

    private function kioskGoCardlessHandoffEnabled(Gym $gym): bool
    {
        $normalized = data_get($gym->settings, 'payments.surfaces.kiosk_registration.phone_handoff.gocardless');
        if ($normalized !== null) {
            return (bool) $normalized;
        }

        return $this->providerEnabled($gym, 'gocardless') && $this->gocardlessHealthy($gym);
    }

    private function providerEnabled(Gym $gym, string $provider): bool
    {
        // PayPal's switch on Integrations used to store only
        // integrations.paypal.enabled, so a gym that switched it off there
        // after saving Member Payments still has the flag below set to true.
        // Off in either place means off.
        if ($provider === 'paypal') {
            $integrationFlag = data_get($gym->settings, 'integrations.paypal.enabled');
            if ($integrationFlag !== null && ! (bool) $integrationFlag) {
                return false;
            }
        }

        $normalized = data_get($gym->settings, 'payments.providers.' . $provider . '.enabled');
        if ($normalized !== null) {
            return (bool) $normalized;
        }

        return match ($provider) {
            'gocardless' => $this->gocardlessProviderExistsByGym[(int) $gym->id]
                ??= GymPaymentConnection::existsForGym($gym->id, 'gocardless'),
            'stripe' => (bool) $gym->getSetting('integrations.stripe.enabled', true),
            'paypal' => (bool) $gym->getSetting('integrations.paypal.enabled', true),
            default => false,
        };
    }

    private function gocardlessHealthy(Gym $gym): bool
    {
        $connection = $this->gocardlessConnection($gym);
        if (!$connection) {
            return false;
        }

        $verificationStatus = $this->gocardlessVerificationStatus($connection);

        return $verificationStatus === 'successful';
    }

    private function gocardlessConnection(Gym $gym): ?GymPaymentConnection
    {
        $gymId = (int) $gym->id;
        if (! array_key_exists($gymId, $this->gocardlessConnectionByGym)) {
            $this->gocardlessConnectionByGym[$gymId] = GymPaymentConnection::findForGym($gymId, 'gocardless', 'connected', latest: true);
        }

        return $this->gocardlessConnectionByGym[$gymId];
    }

    private function gocardlessVerificationStatus(GymPaymentConnection $connection): string
    {
        $metadata = is_array($connection->metadata) ? $connection->metadata : [];
        $status = strtolower(trim((string) data_get($metadata, GoCardlessPartnerService::CONNECTION_METADATA_VERIFICATION_STATUS, '')));
        $customPaymentPagesEnabled = $this->normalizeNullableBoolean(
            data_get($metadata, GoCardlessPartnerService::CONNECTION_METADATA_CUSTOM_PAYMENT_PAGES_ENABLED)
        );
        $schemeIdentifierTotal = $this->normalizeNullableInt(
            data_get($metadata, GoCardlessPartnerService::CONNECTION_METADATA_SCHEME_IDENTIFIER_TOTAL)
        );
        $activeSchemeIdentifierCount = $this->normalizeNullableInt(
            data_get($metadata, GoCardlessPartnerService::CONNECTION_METADATA_ACTIVE_SCHEME_IDENTIFIER_COUNT)
        );

        if ($status === 'successful' && $customPaymentPagesEnabled === false) {
            return 'action_required';
        }

        if ($status === 'successful' && $schemeIdentifierTotal !== null && $activeSchemeIdentifierCount !== null && $activeSchemeIdentifierCount <= 0) {
            return 'action_required';
        }

        return in_array($status, ['action_required', 'in_review', 'successful'], true)
            ? $status
            : 'unknown';
    }

    private function normalizeNullableBoolean(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['true', '1', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($normalized, ['false', '0', 'no', 'off'], true)) {
                return false;
            }
        }

        return null;
    }

    private function normalizeNullableInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return (int) $value;
        }

        if (is_string($value) && trim($value) !== '' && is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }

    private function stripeHealthy(Gym $gym): bool
    {
        return $this->stripeReadinessIssue($gym) === null;
    }

    private function paypalHealthy(Gym $gym): bool
    {
        return trim((string) $gym->getSetting('integrations.paypal.client_id', '')) !== ''
            && trim((string) $gym->getSetting('integrations.paypal.secret', '')) !== '';
    }

    private function stripeReadinessIssue(Gym $gym): ?string
    {
        $gymId = (int) $gym->id;
        if (array_key_exists($gymId, $this->stripeReadinessIssuesByGym)) {
            return $this->stripeReadinessIssuesByGym[$gymId];
        }

        $connection = GymPaymentConnection::findForGym($gym->id, 'stripe', 'connected', latest: true);
        if (!$connection) {
            return $this->stripeReadinessIssuesByGym[$gymId] =
                'Stripe checkout is unavailable. Connect Stripe in Gym Settings > Integrations and complete account setup.';
        }

        // An account the platform created for the gym is charged with the
        // platform key and a Stripe-Account header, so it has no access token
        // and must not be judged for missing one.
        $platformManaged = StripeConnectedAccountService::isPlatformManaged($connection);
        $providerAccountId = trim((string) ($connection->provider_account_id ?? ''));
        $accessToken = trim((string) ($connection->access_token ?? ''));
        if ($providerAccountId === '' || (! $platformManaged && $accessToken === '')) {
            return $this->stripeReadinessIssuesByGym[$gymId] =
                'Stripe checkout is unavailable. Connect Stripe in Gym Settings > Integrations and complete account setup.';
        }

        $metadata = is_array($connection->metadata) ? $connection->metadata : [];
        if ($this->stripeCapabilityMetadataMissing($metadata) && $this->mayAttemptStripeCapabilityRefresh($gymId)) {
            try {
                $connection = app(StripePartnerService::class)->refreshConnectionVerificationStatus($connection);
                $metadata = is_array($connection->metadata) ? $connection->metadata : [];
            } catch (Throwable) {
                // Keep existing metadata; readiness check below will treat missing capability state as unavailable.
            }

            if ($this->stripeCapabilityMetadataMissing($metadata)) {
                // The attempt produced no capability state (transient failure
                // or a payload without the fields). Card payment stays refused
                // until state arrives, so keep only a short backoff — a member
                // retrying a card payment must not eat a five-minute refusal
                // because someone else's render hit a network blip.
                $this->shortenStripeCapabilityRefreshBackoff($gymId);
            }
        }

        // A revoked link keeps its last healthy capability snapshot, so check
        // the revocation stamp before trusting details_submitted and friends.
        if (is_array(data_get($metadata, 'access_revoked'))) {
            return $this->stripeReadinessIssuesByGym[$gymId] =
                'Stripe checkout is unavailable. The Stripe connection no longer works — reconnect Stripe in Gym Settings > Integrations.';
        }

        $detailsSubmitted = $this->normalizeNullableBoolean(data_get($metadata, 'details_submitted'));
        $chargesEnabled = $this->normalizeNullableBoolean(data_get($metadata, 'charges_enabled'));
        $payoutsEnabled = $this->normalizeNullableBoolean(data_get($metadata, 'payouts_enabled'));
        $requirementsCurrentlyDue = data_get($metadata, 'requirements.currently_due');
        $disabledReason = trim((string) data_get($metadata, 'requirements.disabled_reason', ''));
        $hasRequirementsDue = is_array($requirementsCurrentlyDue) && $requirementsCurrentlyDue !== [];

        // Payouts are what moves money out of Stripe to a bank account. An
        // OAuth-connected gym runs its own Stripe and expects both to work, so
        // a stalled payout capability there means setup is unfinished. On a
        // platform-created account the balance is also what pays the gym's
        // platform subscription, so takings are useful before a bank account
        // is verified — charging is the only capability that has to be live.
        $payoutsBlocked = ! $platformManaged && $payoutsEnabled !== true;

        if (
            $detailsSubmitted !== true
            || $chargesEnabled !== true
            || $payoutsBlocked
            || $hasRequirementsDue
            || $disabledReason !== ''
        ) {
            return $this->stripeReadinessIssuesByGym[$gymId] =
                'Stripe checkout is unavailable. Connect Stripe in Gym Settings > Integrations and complete account setup.';
        }

        return $this->stripeReadinessIssuesByGym[$gymId] = null;
    }

    /**
     * The capability refresh is a blocking Stripe HTTP call with a 12-second
     * timeout (run twice on its fallback path), and a connection whose stored
     * metadata never gains the capability fields would re-trigger it on every
     * render that asks about card payments — kiosk screens included. Allow
     * one attempt per gym per five minutes, across requests; in between,
     * readiness is judged on the persisted metadata alone.
     */
    private function mayAttemptStripeCapabilityRefresh(int $gymId): bool
    {
        try {
            return Cache::add("stripe:capability-refresh-attempt:{$gymId}", 1, 300);
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Replaces the five-minute attempt stamp with a thirty-second one after a
     * refresh that yielded no capability state, so the next render retries
     * soon instead of refusing card payment for the full window.
     */
    private function shortenStripeCapabilityRefreshBackoff(int $gymId): void
    {
        try {
            Cache::put("stripe:capability-refresh-attempt:{$gymId}", 1, 30);
        } catch (Throwable) {
            // The gate fails open anyway when the store is down.
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function stripeCapabilityMetadataMissing(array $metadata): bool
    {
        return $this->normalizeNullableBoolean(data_get($metadata, 'details_submitted')) === null
            || $this->normalizeNullableBoolean(data_get($metadata, 'charges_enabled')) === null
            || $this->normalizeNullableBoolean(data_get($metadata, 'payouts_enabled')) === null
            || !is_array(data_get($metadata, 'requirements'));
    }
}
