<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Models\GymPackageAddon;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use App\Services\SignupSubscriptionProvisioningService;
use App\Support\LocalBillingSetupNotice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class PackageAddonController extends Controller
{
    public function enable(
        Request $request,
        string $addonKey,
        PackageAddonBillingService $billingService,
        PackageAddonConfigService $configService,
        SignupSubscriptionProvisioningService $signupSubscriptionProvisioning,
    ): RedirectResponse {
        $gym = $this->authorizedGym($request);
        $addonKey = $this->validatedAddonKey($configService, $addonKey);
        $quantity = $this->validatedQuantity($configService, $request, $addonKey);

        if (! $configService->packageCanBuy($gym->effectiveGymPackage(), $addonKey)) {
            return back()->with('error', 'This add-on is not available for your current package.');
        }

        if (! $this->hasConfiguredStripePrice($configService, $addonKey)) {
            $message = 'This add-on is missing its Stripe price configuration.';

            return back()->with(LocalBillingSetupNotice::flashKey($message), $message);
        }

        $subscriptionResult = $this->ensureSignupSubscription($request, $gym, $signupSubscriptionProvisioning);
        $gym = $subscriptionResult['gym'] ?? null;
        if (! $gym instanceof Gym) {
            $message = $subscriptionResult['message'] ?? $this->defaultProvisioningFailureMessage();

            return back()->with(LocalBillingSetupNotice::flashKey($message), $message);
        }

        try {
            $billingService->enable($gym, $addonKey, $quantity);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $message = $this->userFacingError($e);

            return back()->with(LocalBillingSetupNotice::flashKey($message), $message);
        } catch (\Throwable $e) {
            $this->logUnexpectedFailure('enable', $gym, $addonKey, $e);

            return back()->with('error', $this->currencyMismatchError($e) ?? 'Unable to enable this add-on right now. Please try again.');
        }

        return back()->with('success', 'Add-on enabled successfully.');
    }

    public function update(
        Request $request,
        string $addonKey,
        PackageAddonBillingService $billingService,
        PackageAddonConfigService $configService,
        SignupSubscriptionProvisioningService $signupSubscriptionProvisioning,
    ): RedirectResponse {
        $gym = $this->authorizedGym($request);
        $addonKey = $this->validatedAddonKey($configService, $addonKey);
        $quantity = $this->validatedQuantity($configService, $request, $addonKey);

        if (! $configService->packageCanBuy($gym->effectiveGymPackage(), $addonKey)) {
            // A gym still billed for an add-on its plan no longer sells may pay
            // for fewer, never more. Without this it could only turn it off.
            $activeQuantity = $this->activeQuantity($gym, $addonKey);
            if ($activeQuantity === null) {
                return back()->with('error', 'This add-on is not available for your current package.');
            }

            if ($quantity >= $activeQuantity) {
                return back()->with('error', 'This add-on is no longer sold on your plan. You can lower the number or turn it off.');
            }

            // Keep the price the gym bought it at. The normal update sends the
            // current catalogue price, which could raise what the gym pays.
            try {
                $billingService->lowerQuantity($gym, $addonKey, $quantity);
            } catch (\InvalidArgumentException|\RuntimeException $e) {
                $message = $this->userFacingError($e);

                return back()->with(LocalBillingSetupNotice::flashKey($message), $message);
            } catch (\Throwable $e) {
                $this->logUnexpectedFailure('lower', $gym, $addonKey, $e);

                return back()->with('error', 'Unable to update this add-on right now. Please try again.');
            }

            return back()->with('success', 'Add-on updated successfully.');
        }

        if (! $this->hasConfiguredStripePrice($configService, $addonKey)) {
            $message = 'This add-on is missing its Stripe price configuration.';

            return back()->with(LocalBillingSetupNotice::flashKey($message), $message);
        }

        $subscriptionResult = $this->ensureSignupSubscription($request, $gym, $signupSubscriptionProvisioning);
        $gym = $subscriptionResult['gym'] ?? null;
        if (! $gym instanceof Gym) {
            $message = $subscriptionResult['message'] ?? $this->defaultProvisioningFailureMessage();

            return back()->with(LocalBillingSetupNotice::flashKey($message), $message);
        }

        try {
            $billingService->updateQuantity($gym, $addonKey, $quantity);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $message = $this->userFacingError($e);

            return back()->with(LocalBillingSetupNotice::flashKey($message), $message);
        } catch (\Throwable $e) {
            $this->logUnexpectedFailure('update', $gym, $addonKey, $e);

            return back()->with('error', $this->currencyMismatchError($e) ?? 'Unable to update this add-on right now. Please try again.');
        }

        return back()->with('success', 'Add-on updated successfully.');
    }

    public function disable(
        Request $request,
        string $addonKey,
        PackageAddonBillingService $billingService,
        PackageAddonConfigService $configService,
    ): RedirectResponse {
        $gym = $this->authorizedGym($request);
        $addonKey = $this->validatedAddonKey($configService, $addonKey);

        try {
            $billingService->disable($gym, $addonKey);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return back()->with('error', $this->userFacingError($e));
        } catch (\Throwable $e) {
            $this->logUnexpectedFailure('disable', $gym, $addonKey, $e);

            return back()->with('error', 'Unable to disable this add-on right now. Please try again.');
        }

        return back()->with('success', 'Add-on disabled successfully.');
    }

    private function authorizedGym(Request $request): Gym
    {
        if (! $request->user()?->canManageGym()) {
            abort(403);
        }

        return Gym::findOrFail($request->user()->gym_id);
    }

    private function validatedAddonKey(PackageAddonConfigService $configService, string $addonKey): string
    {
        validator(['addonKey' => $addonKey], [
            'addonKey' => ['required', 'string', Rule::in($configService->keys())],
        ])->validate();

        return $addonKey;
    }

    private function validatedQuantity(PackageAddonConfigService $configService, Request $request, string $addonKey): int
    {
        if (! $configService->usesVariableQuantity($addonKey)) {
            return 1;
        }

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:999'],
        ]);

        return (int) $validated['quantity'];
    }

    /**
     * How many of this add-on the gym is billed for now, or null when it has
     * none active.
     */
    private function activeQuantity(Gym $gym, string $addonKey): ?int
    {
        if (! GymPackageAddon::storageReady()) {
            return null;
        }

        $addon = GymPackageAddon::query()
            ->where('gym_id', $gym->id)
            ->where('key', $addonKey)
            ->first();

        return $addon instanceof GymPackageAddon && $addon->isActive()
            ? (int) $addon->quantity
            : null;
    }

    private function hasConfiguredStripePrice(PackageAddonConfigService $configService, string $addonKey): bool
    {
        return trim($configService->configuredStripePriceId($addonKey)) !== '';
    }

    /**
     * @return array{gym: Gym|null, message?: string}
     */
    private function ensureSignupSubscription(
        Request $request,
        Gym $gym,
        SignupSubscriptionProvisioningService $signupSubscriptionProvisioning,
    ): array {
        // Add-ons are billed as lines on the platform subscription. This gym's
        // billing is skipped, so there is no subscription to put them on, and
        // starting one would also start charging for the package.
        if ($gym->isBillingSkipped()) {
            return [
                'gym' => null,
                'message' => 'Billing is paused for your gym, so you cannot buy add-ons yet. Contact support to start your subscription.',
            ];
        }

        if (! empty($gym->stripe_subscription_id)) {
            if ($gym->paidSignupTrialEndsAt()?->isFuture()) {
                $alignment = $signupSubscriptionProvisioning->alignExistingSignupSubscriptionPackage($gym);
                if (! ($alignment['success'] ?? false)) {
                    Log::warning('Unable to align existing signup subscription before add-on change', [
                        'gym_id' => $gym->id,
                        'message' => (string) ($alignment['message'] ?? 'unknown error'),
                        'error' => (string) ($alignment['error'] ?? ''),
                    ]);

                    return [
                        'gym' => null,
                        'message' => $this->userFacingProvisioningError((string) ($alignment['message'] ?? '')),
                    ];
                }

                return ['gym' => $gym->fresh() ?? $gym];
            }

            return ['gym' => $gym];
        }

        if (! $gym->paidSignupTrialEndsAt()?->isFuture()) {
            return ['gym' => $gym];
        }

        $provisioning = $signupSubscriptionProvisioning->ensureForPaidSignup(
            gym: $gym,
            owner: $request->user(),
            package: $gym->effectiveGymPackage(),
            activateSelectedAddons: false,
        );

        if (! ($provisioning['success'] ?? false)) {
            Log::warning('Unable to self-heal missing signup subscription before add-on change', [
                'gym_id' => $gym->id,
                'message' => (string) ($provisioning['message'] ?? 'unknown error'),
                'error' => (string) ($provisioning['error'] ?? ''),
            ]);

            return [
                'gym' => null,
                'message' => $this->userFacingProvisioningError((string) ($provisioning['message'] ?? '')),
            ];
        }

        return ['gym' => $gym->fresh()];
    }

    private function userFacingProvisioningError(string $message): string
    {
        $message = trim($message);

        return $message !== '' ? $message : $this->defaultProvisioningFailureMessage();
    }

    private function defaultProvisioningFailureMessage(): string
    {
        return 'Your signup payment is confirmed, but recurring billing could not be prepared. Please try again.';
    }

    private function logUnexpectedFailure(string $operation, Gym $gym, string $addonKey, \Throwable $e): void
    {
        Log::warning('Package add-on operation failed', [
            'gym_id' => $gym->id,
            'addon_key' => $addonKey,
            'operation' => $operation,
            'exception_class' => $e::class,
            'message' => $this->sanitizeLogMessage($e->getMessage()),
        ]);
    }

    private function sanitizeLogMessage(string $message): string
    {
        $patterns = [
            '/\bsk_(?:live|test)_[A-Za-z0-9_]+\b/',
            '/\bpk_(?:live|test)_[A-Za-z0-9_]+\b/',
            '/\bwhsec_[A-Za-z0-9_]+\b/',
        ];

        return preg_replace($patterns, '[redacted]', $message) ?? '[unavailable]';
    }

    /**
     * Stripe will not add a price in one currency to a subscription billed in
     * another. That happens to a gym whose subscription started in one
     * currency while the Shop now prices it in another, and retrying cannot
     * fix it, so say what is wrong instead of "please try again".
     */
    private function currencyMismatchError(\Throwable $e): ?string
    {
        if (! $e instanceof \Stripe\Exception\InvalidRequestException
            || ! preg_match('/only supports `([a-z]{3})`.*expected currency: `([a-z]{3})`/i', $e->getMessage(), $m)) {
            return null;
        }

        $addonCurrency = strtoupper($m[1]);
        $planCurrency = strtoupper($m[2]);

        return "Your plan is billed in {$planCurrency}, and this add-on is priced in {$addonCurrency}. "
            ."Contact support to move your plan to {$addonCurrency}.";
    }

    private function userFacingError(\Throwable $e): string
    {
        return match ($e->getMessage()) {
            'Stripe billing is not configured.' => 'Stripe billing is not configured yet.',
            'Gym does not have an active Stripe subscription.' => 'Your gym needs an active Stripe subscription before add-ons can be changed.',
            default => str_contains($e->getMessage(), 'not connected to Stripe')
                ? 'This add-on is missing its Stripe price configuration.'
                : 'Unable to change this add-on right now. Please try again.',
        };
    }
}
