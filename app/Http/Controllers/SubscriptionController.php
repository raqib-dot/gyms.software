<?php

namespace App\Http\Controllers;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Services\BillingCurrencyResolver;
use App\Services\GymBillingSyncService;
use App\Services\GymPackageCatalogService;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use App\Services\SignupSubscriptionProvisioningService;
use App\Services\SkipBillingService;
use App\Services\StripeBillingConfigService;
use App\Services\StripeSubscriptionLinkResetService;
use App\Support\Billing\PlatformCurrency;
use App\Support\Billing\PlatformTrialUsage;
use App\Support\LocalBillingSetupNotice;
use App\Support\Payments\StripeSubscriptionPeriod;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Stripe\BillingPortal\Session as StripeBillingPortalSession;
use Stripe\Checkout\Session as StripeCheckoutSession;
use Stripe\Customer as StripeCustomer;
use Stripe\Stripe;
use Stripe\Subscription as StripeSubscription;

class SubscriptionController extends Controller
{
    public function __construct()
    {
        // Initialize Stripe with platform API key from config (safe under config caching).
        $secret = (string) config('services.stripe.secret', '');
        if ($secret !== '') {
            Stripe::setApiKey($secret);
        }
    }

    /**
     * Create a Stripe Checkout session for subscribing to a package.
     */
    public function checkout(
        Request $request,
        GymPackageCatalogService $packageCatalog,
        StripeBillingConfigService $stripeBillingConfig,
        GymBillingSyncService $billingSync,
        PackageAddonBillingService $packageAddonBilling,
        StripeSubscriptionLinkResetService $stripeLinkReset,
        BillingCurrencyResolver $billingCurrencyResolver,
    ): RedirectResponse {
        if (! $request->user() || ! $request->user()->canManageGym()) {
            abort(403);
        }

        $stripeConfig = $stripeBillingConfig->resolveConfig();

        if (! $stripeConfig['billing_enabled']) {
            $message = 'Stripe billing is not enabled. Please contact the administrator.';

            return back()->with($this->billingSetupFlashKey($request, $message), $message);
        }

        if ($stripeConfig['secret'] === '') {
            $message = 'Stripe billing is not configured. Please contact the administrator.';

            return back()->with($this->billingSetupFlashKey($request, $message), $message);
        }

        Stripe::setApiKey($stripeConfig['secret']);

        $validated = $request->validate([
            'package_id' => ['required', 'integer', 'min:1'],
            'billing_period' => ['nullable', 'in:monthly,yearly'],
        ]);

        $gym = Gym::findOrFail($request->user()->gym_id);

        try {
            $package = $packageCatalog->findPublicPackageById((int) $validated['package_id']);
        } catch (\RuntimeException $e) {
            \Log::error('Package catalog lookup failed during checkout', [
                'gym_id' => $gym->id,
                'requested_package_id' => (int) $validated['package_id'],
                'message' => $e->getMessage(),
            ]);

            return back()->with('error', 'Unable to load packages from Gyms Software right now. Please try again.');
        }

        if (! $package) {
            return back()->with('error', 'This package is not available for purchase.');
        }

        $isTrialPackage = strtolower((string) ($package->code ?? '')) === 'trial';
        // trial_used_at outlives the trial: ending the trial subscription
        // clears the other three, which let a gym buy the trial every month.
        $trialCheckoutEligible = $isTrialPackage
            && empty($gym->stripe_subscription_id)
            && $gym->trial_ends_at === null
            && $gym->subscription_status !== 'trial'
            && ! PlatformTrialUsage::hasUsed($gym);

        if ($isTrialPackage && ! $trialCheckoutEligible) {
            return back()->with('error', 'The £0.99 trial is only available once per gym. Please choose a paid plan.');
        }

        // Network package overrides gym package; switching should happen at the network level.
        if ($gym->gymNetwork && $gym->gymNetwork->gym_package_id) {
            return back()->with('error', 'This gym is part of a network plan. Please contact support to change your network package.');
        }

        if (! $package->is_active || ! $package->is_public) {
            return back()->with('error', 'This package is not available for purchase.');
        }

        // Price the package in the currency this gym is billed in and the
        // billing period the owner picked on the plan switch. A gym that has
        // paid before is locked to that currency (Stripe customers cannot
        // switch), so a package with no price in it cannot be bought.
        $billingCurrency = $billingCurrencyResolver->resolve($request, $gym);
        $billingPeriod = ($validated['billing_period'] ?? 'monthly') === 'yearly' ? 'yearly' : 'monthly';
        $packagePricing = $package->priceForPeriod($billingCurrency, $billingPeriod);
        if ($packagePricing === null) {
            return back()->with('error', 'This package does not have an annual price yet. Please choose monthly billing.');
        }

        // Add-ons carry annual prices alongside monthly ones, so a yearly plan
        // can carry yearly add-on subscription items (Stripe requires every
        // item on a subscription to share the same interval). Switching an
        // existing subscription re-prices the add-on items in the same update.

        if ($billingCurrencyResolver->isLocked($gym) && $packagePricing['currency'] !== $billingCurrency) {
            return back()->with('error', "This package is not available in {$billingCurrency}, the currency your account is billed in. Please contact support.");
        }
        $billingCurrency = $packagePricing['currency'];
        $stripePriceId = $packagePricing['stripe_price_id'];

        if ($stripePriceId === '') {
            $message = 'This package is not configured for Stripe billing. Please contact the administrator.';

            return back()->with($this->billingSetupFlashKey($request, $message), $message);
        }

        // Avoid no-op switches. A gym on the same package may still be moving
        // between monthly and annual billing, so with a live subscription the
        // real comparison happens against the Stripe subscription item's price.
        // A plan that has ended is not one the gym is on: its settings can
        // still name the package, and the gym must be able to buy it again.
        $effective = $gym->effectiveGymPackage();
        if ($effective && (int) $effective->id === (int) $package->id && empty($gym->stripe_subscription_id) && $gym->hasCurrentPlan()) {
            return back()->with('info', 'You are already on this plan.');
        }

        // Basic downgrade safety checks.
        $usageError = $this->validatePackageChangeAgainstUsage($gym, $package);
        if ($usageError !== null) {
            return back()->with('error', $usageError);
        }

        try {
            $package = $this->ensureLocalPackageSnapshot($package);
        } catch (\Throwable $e) {
            \Log::error('Failed to mirror package snapshot locally during checkout', [
                'gym_id' => $gym->id,
                'package_id' => (int) $package->id,
                'message' => $e->getMessage(),
            ]);

            return back()->with('error', 'Unable to prepare selected package for checkout. Please try again.');
        }

        // If the gym already has a Stripe subscription, update it in place (upgrade/downgrade)
        // rather than creating a second subscription via Checkout. A link the current Stripe
        // keys cannot bill is dropped first, so this checkout starts a new subscription
        // instead of failing against a subscription that no longer exists.
        if (! empty($gym->stripe_subscription_id)) {
            $gym = $stripeLinkReset->resetIfUnusable($gym, $stripeConfig)['gym'];

            if (! empty($gym->stripe_subscription_id)) {
                return $this->switchExistingSubscriptionToPackage($gym, $package, $billingSync, $packageAddonBilling, $billingCurrency, $stripePriceId, $billingPeriod);
            }
        }

        // The gym is billed in this currency from now on.
        if (PlatformCurrency::normalize($gym->billing_currency, null) !== $billingCurrency) {
            $gym->forceFill(['billing_currency' => $billingCurrency])->save();
        }

        // Get or create Stripe customer
        $stripeCustomerId = $this->getOrCreateStripeCustomer($gym, $request->user());

        // Create Checkout Session
        try {
            $subscriptionData = [
                'metadata' => [
                    'gym_id' => $gym->id,
                    // Gym ids differ between nodes; the uuid is the same on
                    // all of them. The webhook writes only to the gym that
                    // has it, on the node that hosts that gym.
                    'gym_uuid' => (string) $gym->uuid,
                    'package_id' => $package->id,
                    'currency' => $billingCurrency,
                    'billing_period' => $billingPeriod,
                ],
            ];

            $checkoutSession = StripeCheckoutSession::create([
                'customer' => $stripeCustomerId,
                'payment_method_types' => ['card'],
                'line_items' => [[
                    'price' => $stripePriceId,
                    'quantity' => 1,
                ]],
                'mode' => 'subscription',
                'success_url' => route('settings.billing.success').'?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => route('settings.billing.cancel'),
                'metadata' => [
                    'gym_id' => $gym->id,
                    'gym_uuid' => (string) $gym->uuid,
                    'package_id' => $package->id,
                    'currency' => $billingCurrency,
                    'billing_period' => $billingPeriod,
                ],
                'subscription_data' => $subscriptionData,
            ]);

            return redirect($checkoutSession->url);
        } catch (\Stripe\Exception\ApiErrorException $e) {
            $ref = (string) Str::uuid();

            \Log::error('Stripe Checkout error', [
                'ref' => $ref,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'stripe_code' => $e->getStripeCode(),
                'http_status' => $e->getHttpStatus(),
                'request_id' => $e->getRequestId(),
                'gym_id' => $gym->id,
                'package_id' => $package->id,
                'stripe_price_id' => $stripePriceId,
                'currency' => $billingCurrency,
            ]);

            return back()->with('error', "Failed to create checkout session. Please try again. (Ref: {$ref})");
        } catch (\Throwable $e) {
            $ref = (string) Str::uuid();

            \Log::error('Stripe Checkout error (non-Stripe exception)', [
                'ref' => $ref,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'gym_id' => $gym->id,
                'package_id' => $package->id,
            ]);

            return back()->with('error', "Failed to create checkout session. Please try again. (Ref: {$ref})");
        }
    }

    /**
     * Handle successful checkout.
     */
    public function success(
        Request $request,
        StripeBillingConfigService $stripeBillingConfig,
        GymBillingSyncService $billingSync,
        SkipBillingService $skipBilling,
    ): View|RedirectResponse {
        $sessionId = $request->query('session_id');

        if (! is_string($sessionId) || $sessionId === '') {
            return redirect()->route('settings.billing')->with('error', 'Invalid checkout session.');
        }

        $stripeConfig = $stripeBillingConfig->resolveConfig();
        if ($stripeConfig['secret'] === '') {
            $message = 'Stripe billing is not configured. Please contact the administrator.';

            return redirect()->route('settings.billing')
                ->with($this->billingSetupFlashKey($request, $message), $message);
        }

        Stripe::setApiKey($stripeConfig['secret']);

        try {
            // The id goes inside the array: stripe-php reads a second argument
            // as request options and drops "expand" from it without a word.
            $session = StripeCheckoutSession::retrieve([
                'id' => $sessionId,
                'expand' => ['subscription', 'customer'],
            ]);

            $gymId = $session->metadata->gym_id ?? null;
            $packageId = $session->metadata->package_id ?? null;

            if (! $gymId) {
                return redirect()->route('settings.billing')->with('error', 'Invalid checkout session metadata.');
            }

            // Only the gym that started this checkout can finish it here.
            $user = $request->user();
            if (! $user || (int) $user->gym_id !== (int) $gymId) {
                return redirect()->route('settings.billing')->with('error', 'This checkout is not for your gym.');
            }

            $gym = Gym::find($gymId);
            if (! $gym) {
                return redirect()->route('settings.billing')->with('error', 'Gym not found.');
            }

            // The session id is in the Stripe checkout address, so this page
            // can be opened without paying. Only a finished, paid checkout
            // with a subscription that is still running gives the plan.
            if (! $this->checkoutSessionIsPaid($session)) {
                \Log::warning('Billing success page opened for a checkout that was not paid', [
                    'gym_id' => $gym->id,
                    'session_id' => $sessionId,
                    'status' => (string) ($session->status ?? ''),
                    'payment_status' => (string) ($session->payment_status ?? ''),
                    'subscription_status' => (string) data_get($session, 'subscription.status', ''),
                ]);

                return redirect()->route('settings.billing')->with('error', 'This checkout has not been paid, or has already ended, so your plan has not changed. If you paid, please contact support.');
            }

            $selectedPackage = is_numeric($packageId)
                ? GymPackage::query()->find((int) $packageId)
                : null;
            $isTrialPackage = strtolower((string) ($selectedPackage->code ?? '')) === 'trial';

            // An old success link opened again after the plan was changed in
            // place (same subscription, new package) would put the old
            // package back, or set a paid plan to end as if it were the trial.
            if (! $this->checkoutStillMatchesSubscription($session, $packageId, $isTrialPackage)) {
                \Log::warning('Billing success page opened for a checkout the subscription has moved on from', [
                    'gym_id' => $gym->id,
                    'session_id' => $sessionId,
                    'session_package_id' => $packageId,
                    'subscription_package_id' => data_get($session, 'subscription.metadata.package_id'),
                ]);

                return redirect()->route('settings.billing')->with('error', 'This checkout link is out of date, so your plan has not changed.');
            }
            $subscriptionId = $session->subscription->id ?? $session->subscription ?? null;

            // Update gym with subscription info
            $endsAt = StripeSubscriptionPeriod::currentPeriodEndsAt($session->subscription ?? null);

            $updates = [
                'stripe_customer_id' => $session->customer->id ?? $session->customer,
                'stripe_subscription_id' => $session->subscription->id ?? $session->subscription,
                'gym_package_id' => is_numeric($packageId) ? (int) $packageId : null,
                'subscription_ends_at' => $endsAt, // Webhook will keep this accurate.
            ];

            if ($selectedPackage instanceof GymPackage) {
                $this->syncPackageAssignmentSettings($gym, $selectedPackage, $updates);
            }

            // Record the billing period this subscription runs on so add-on
            // billing resolves the matching monthly/annual add-on prices.
            $checkoutBillingPeriod = strtolower(trim((string) ($session->metadata->billing_period ?? '')));
            if (in_array($checkoutBillingPeriod, ['monthly', 'yearly'], true)) {
                $settings = is_array($updates['settings'] ?? null)
                    ? $updates['settings']
                    : (is_array($gym->settings) ? $gym->settings : []);
                data_set($settings, 'billing.billing_period', $checkoutBillingPeriod);
                $updates['settings'] = $settings;
            }

            if ($isTrialPackage) {
                if (! empty($subscriptionId)) {
                    // Mark trial subscriptions as non-renewing so the £0.99 trial cannot repeat in month 2.
                    StripeSubscription::update($subscriptionId, [
                        'cancel_at_period_end' => true,
                    ]);
                }

                $updates['subscription_status'] = 'trial';
                $updates['trial_ends_at'] = $endsAt;

                // Checkout reads this to sell the trial once per gym. The
                // fields above are cleared when the trial ends; this is not.
                PlatformTrialUsage::markUsed($gym, $updates);
            } else {
                $updates['subscription_status'] = 'active';
            }

            $gym->update($updates);

            // The gym is paying on Stripe now, so a skip on its billing is
            // over and it counts towards platform revenue again.
            if (! empty($subscriptionId)) {
                $skipBilling->endForStripeBilling($gym, (string) $subscriptionId);
            }

            $billingSync->syncToAdmin($gym->fresh());

            return redirect()->route('settings.billing')->with('success', 'Subscription activated successfully!');
        } catch (\Exception $e) {
            \Log::error('Stripe Checkout success handler error', [
                'error' => $e->getMessage(),
                'session_id' => $sessionId,
            ]);

            return redirect()->route('settings.billing')->with('error', 'Failed to verify checkout session. Please contact support if your payment was processed.');
        }
    }

    /**
     * A subscription Checkout the gym finished and paid for, whose
     * subscription has not already ended.
     */
    private function checkoutSessionIsPaid(object $session): bool
    {
        if ((string) ($session->status ?? '') !== 'complete') {
            return false;
        }

        // "no_payment_required" is a paid-for plan too: a coupon that covers
        // the first invoice. "unpaid" is refused because checkout() only
        // offers cards, which settle before the owner comes back. If a
        // delayed payment method (such as Bacs or SEPA) is ever added there,
        // this page must show "payment pending" for "unpaid" instead of a
        // refusal, and leave activation to the webhook.
        if (! in_array((string) ($session->payment_status ?? ''), ['paid', 'no_payment_required'], true)) {
            return false;
        }

        $subscription = $session->subscription ?? null;
        $subscriptionId = is_object($subscription) ? (string) ($subscription->id ?? '') : (string) $subscription;
        if (trim($subscriptionId) === '') {
            return false;
        }

        // An old success link opened again after the subscription ended.
        $subscriptionStatus = is_object($subscription) ? strtolower((string) ($subscription->status ?? '')) : '';

        return ! in_array($subscriptionStatus, ['canceled', 'cancelled', 'incomplete', 'incomplete_expired', 'unpaid'], true);
    }

    /**
     * Whether the checkout's subscription is still on the package this
     * checkout sold. A plan switch keeps the subscription id but changes its
     * package metadata and price, so an older checkout for it must not be
     * applied again.
     */
    private function checkoutStillMatchesSubscription(object $session, mixed $packageId, bool $isTrialPackage): bool
    {
        $subscription = $session->subscription ?? null;
        if (! is_object($subscription)) {
            // Not expanded: nothing to compare against, so change nothing.
            return false;
        }

        $subscriptionPackageId = data_get($subscription, 'metadata.package_id');
        if (! blank($subscriptionPackageId) && (string) (int) $subscriptionPackageId !== (string) (int) $packageId) {
            return false;
        }

        $pricedPackageIds = PlatformTrialUsage::pricedPackageIds($subscription);
        if ($pricedPackageIds !== [] && is_numeric($packageId) && ! in_array((int) $packageId, $pricedPackageIds, true)) {
            return false;
        }

        // The trial branch tells Stripe to end the subscription, so it must
        // not be billed at a paid plan's price.
        return ! $isTrialPackage || ! PlatformTrialUsage::isPricedOnPaidPackage($subscription);
    }

    /**
     * Handle cancelled checkout.
     */
    public function cancel(): RedirectResponse
    {
        return redirect()->route('settings.billing')->with('info', 'Checkout was cancelled. No changes were made to your subscription.');
    }

    /**
     * Redirect to Stripe Billing Portal for managing subscription.
     */
    public function portal(
        Request $request,
        StripeBillingConfigService $stripeBillingConfig,
        SignupSubscriptionProvisioningService $signupSubscriptionProvisioning,
        StripeSubscriptionLinkResetService $stripeLinkReset,
    ): RedirectResponse
    {
        // The Stripe portal can change or cancel the gym's subscription, so
        // it takes the same check as checkout and cancel.
        if (! $request->user() || ! $request->user()->canManageGym()) {
            abort(403);
        }

        $stripeConfig = $stripeBillingConfig->resolveConfig();

        if (! $stripeConfig['billing_enabled']) {
            $message = 'Stripe billing is not enabled.';

            return back()->with($this->billingSetupFlashKey($request, $message), $message);
        }

        if ($stripeConfig['secret'] === '') {
            $message = 'Stripe billing is not configured.';

            return back()->with($this->billingSetupFlashKey($request, $message), $message);
        }

        Stripe::setApiKey($stripeConfig['secret']);

        $gym = Gym::findOrFail($request->user()->gym_id);

        if ($stripeLinkReset->resetIfUnusable($gym, $stripeConfig)['reset']) {
            return back()->with('error', 'Your subscription is no longer active in Stripe. Please choose a plan to subscribe again.');
        }

        if (empty($gym->stripe_customer_id)) {
            return back()->with('error', 'No billing account found. Please subscribe to a plan first.');
        }

        if (! empty($gym->stripe_subscription_id) && $gym->paidSignupTrialEndsAt()?->isFuture()) {
            $alignment = $signupSubscriptionProvisioning->alignExistingSignupSubscriptionPackage($gym);
            if (! ($alignment['success'] ?? false)) {
                $message = (string) ($alignment['message'] ?? 'Unable to prepare Stripe billing portal. Please try again.');

                return back()->with($this->billingSetupFlashKey($request, $message), $message);
            }

            $gym = $gym->fresh() ?? $gym;
        }

        try {
            $portalSession = StripeBillingPortalSession::create([
                'customer' => $gym->stripe_customer_id,
                'return_url' => route('settings.billing'),
            ]);

            return redirect($portalSession->url);
        } catch (\Exception $e) {
            \Log::error('Stripe Portal error', [
                'error' => $e->getMessage(),
                'gym_id' => $gym->id,
            ]);

            return back()->with('error', 'Failed to access billing portal. Please try again.');
        }
    }

    /**
     * Cancel the current subscription.
     */
    public function cancelSubscription(
        Request $request,
        StripeBillingConfigService $stripeBillingConfig,
        GymBillingSyncService $billingSync,
        StripeSubscriptionLinkResetService $stripeLinkReset,
    ): RedirectResponse {
        if (! $request->user() || ! $request->user()->canManageGym()) {
            abort(403);
        }

        $stripeConfig = $stripeBillingConfig->resolveConfig();

        if (! $stripeConfig['billing_enabled']) {
            $message = 'Stripe billing is not enabled.';

            return back()->with($this->billingSetupFlashKey($request, $message), $message);
        }

        if ($stripeConfig['secret'] === '') {
            $message = 'Stripe billing is not configured.';

            return back()->with($this->billingSetupFlashKey($request, $message), $message);
        }

        Stripe::setApiKey($stripeConfig['secret']);

        $gym = Gym::findOrFail($request->user()->gym_id);

        if ($stripeLinkReset->resetIfUnusable($gym, $stripeConfig)['reset']) {
            return back()->with('error', 'Your subscription is no longer active in Stripe, so there is nothing to cancel. Your billing link has been reset.');
        }

        if (empty($gym->stripe_subscription_id)) {
            return back()->with('error', 'No active subscription found.');
        }

        if ($gym->subscription_status === 'cancelling') {
            return back()->with('info', 'Your subscription is already scheduled to cancel at period end.');
        }

        try {
            // Cancel at period end (user keeps access until the end of the billing cycle)
            $subscription = StripeSubscription::update($gym->stripe_subscription_id, [
                'cancel_at_period_end' => true,
            ]);

            $updates = [
                'subscription_status' => 'cancelling',
            ];

            $periodEndsAt = StripeSubscriptionPeriod::currentPeriodEndsAt($subscription);
            if ($periodEndsAt !== null) {
                $updates['subscription_ends_at'] = $periodEndsAt;
            }

            $gym->update($updates);

            $billingSync->syncToAdmin($gym->fresh());

            return back()->with('success', 'Subscription will be cancelled at the end of the current billing period.');
        } catch (\Exception $e) {
            \Log::error('Stripe Cancel error', [
                'error' => $e->getMessage(),
                'gym_id' => $gym->id,
            ]);

            return back()->with('error', 'Failed to cancel subscription. Please try again or contact support.');
        }
    }

    /**
     * Resume a cancelled subscription (if still within billing period).
     */
    public function resumeSubscription(
        Request $request,
        StripeBillingConfigService $stripeBillingConfig,
        GymBillingSyncService $billingSync,
        StripeSubscriptionLinkResetService $stripeLinkReset,
    ): RedirectResponse {
        if (! $request->user() || ! $request->user()->canManageGym()) {
            abort(403);
        }

        $stripeConfig = $stripeBillingConfig->resolveConfig();

        if (! $stripeConfig['billing_enabled']) {
            $message = 'Stripe billing is not enabled.';

            return back()->with($this->billingSetupFlashKey($request, $message), $message);
        }

        if ($stripeConfig['secret'] === '') {
            $message = 'Stripe billing is not configured.';

            return back()->with($this->billingSetupFlashKey($request, $message), $message);
        }

        Stripe::setApiKey($stripeConfig['secret']);

        $gym = Gym::findOrFail($request->user()->gym_id);

        if ($stripeLinkReset->resetIfUnusable($gym, $stripeConfig)['reset']) {
            return back()->with('error', 'Your subscription is no longer active in Stripe. Please choose a plan to subscribe again.');
        }

        if (empty($gym->stripe_subscription_id)) {
            return back()->with('error', 'No subscription found to resume.');
        }

        try {
            // The £0.99 trial is set to end after its month on purpose.
            // Resuming it would renew it at the trial price every month.
            // Stripe decides what this subscription is: gyms created by an
            // admin start on the trial package here while paying for a real
            // plan. When Stripe cannot show it either way, the local package
            // decides, so a trial is never turned back on by mistake.
            $current = StripeSubscription::retrieve($gym->stripe_subscription_id);
            $evidence = PlatformTrialUsage::trialEvidence($current);
            $unclear = $evidence === PlatformTrialUsage::EVIDENCE_UNKNOWN && PlatformTrialUsage::isTrialPackageId($gym->gym_package_id);
            if ($unclear) {
                // This can be a gym that pays for a real plan on a custom
                // price. Support checks it in Stripe and resumes it by hand.
                \Log::warning('Resume refused: Stripe does not show whether this subscription is the trial, and the gym is on the trial package here', [
                    'gym_id' => $gym->id,
                    'gym_name' => (string) $gym->name,
                    'subscription_id' => (string) $gym->stripe_subscription_id,
                    'price_ids' => collect(data_get($current, 'items.data', []))
                        ->map(static function ($item): string {
                            $price = data_get($item, 'price');

                            return is_string($price) ? $price : (string) data_get($price, 'id', '');
                        })
                        ->filter()
                        ->values()
                        ->all(),
                ]);
            }
            if ($evidence === PlatformTrialUsage::EVIDENCE_TRIAL || $unclear) {
                return back()->with('error', 'The trial ends after one month and cannot be resumed. To keep going, choose a paid plan.');
            }

            $subscription = StripeSubscription::update($gym->stripe_subscription_id, [
                'cancel_at_period_end' => false,
            ]);

            $gym->update([
                'subscription_status' => 'active',
            ]);

            $billingSync->syncToAdmin($gym->fresh());

            return back()->with('success', 'Subscription has been resumed.');
        } catch (\Exception $e) {
            \Log::error('Stripe Resume error', [
                'error' => $e->getMessage(),
                'gym_id' => $gym->id,
            ]);

            return back()->with('error', 'Failed to resume subscription. Please try again.');
        }
    }

    /**
     * Get or create a Stripe customer for the gym.
     */
    protected function getOrCreateStripeCustomer(Gym $gym, $user): string
    {
        if ($gym->stripe_customer_id) {
            return $gym->stripe_customer_id;
        }

        $customer = StripeCustomer::create([
            'email' => $gym->email ?? $user->email,
            'name' => $gym->name,
            'metadata' => [
                'gym_id' => $gym->id,
                'gym_name' => $gym->name,
            ],
        ]);

        $gym->update(['stripe_customer_id' => $customer->id]);

        return $customer->id;
    }

    protected function ensureLocalPackageSnapshot(GymPackage $package): GymPackage
    {
        $packageId = (int) $package->id;
        if ($packageId <= 0) {
            throw new \RuntimeException('Cannot mirror package without a valid id.');
        }

        $localPackage = GymPackage::query()->find($packageId) ?? new GymPackage;

        $localPackage->forceFill([
            'id' => $packageId,
            'code' => (string) $package->code,
            'name' => (string) $package->name,
            'description' => (string) $package->description,
            'display_order' => (int) ($package->display_order ?? 0),
            'is_active' => (bool) $package->is_active,
            'is_public' => (bool) $package->is_public,
            'currency' => (string) ($package->currency ?: 'GBP'),
            'price' => (float) $package->price,
            'billing_period' => (string) ($package->billing_period ?: 'monthly'),
            'stripe_price_id' => (string) ($package->stripe_price_id ?? ''),
            'annual_price' => $package->annual_price !== null ? (float) $package->annual_price : null,
            'annual_stripe_price_id' => (string) ($package->annual_stripe_price_id ?? '') ?: null,
            'prices' => $package->additionalPrices(),
            'features' => is_array($package->features) ? $package->features : [],
            'limits' => is_array($package->limits) ? $package->limits : [],
        ]);

        $localPackage->save();

        return $localPackage;
    }

    protected function validatePackageChangeAgainstUsage(Gym $gym, GymPackage $package): ?string
    {
        // Note: this is intentionally conservative. It prevents plan changes that would
        // immediately put the gym into an obviously invalid state.

        $maxMembers = $package->limit('max_members');
        if ($maxMembers !== null) {
            $memberCount = \App\Models\User::query()
                ->where('gym_id', $gym->id)
                ->where('role', 'member')
                ->count();

            if ($memberCount > $maxMembers) {
                return "This plan allows up to {$maxMembers} members, but you currently have {$memberCount}.";
            }
        }

        // If the target plan does not include classes but the gym keeps the
        // Classes add-on, the add-on's caps apply instead of the plan's.
        $classesViaAddon = ! $package->hasFeature('classes')
            && $gym->hasActivePackageAddon(PackageAddonConfigService::CLASSES);

        $maxTrainers = $classesViaAddon
            ? PackageAddonConfigService::CLASSES_ADDON_MAX_TRAINERS
            : $package->limit('max_trainers');
        if ($maxTrainers !== null) {
            $trainerCount = \App\Models\User::query()
                ->where('gym_id', $gym->id)
                ->where('role', 'gym_trainer')
                ->count();

            if ($trainerCount > $maxTrainers) {
                return $classesViaAddon
                    ? "The Classes add-on allows up to {$maxTrainers} trainer account(s), but you currently have {$trainerCount}."
                    : "This plan allows up to {$maxTrainers} trainer account(s), but you currently have {$trainerCount}.";
            }
        }

        $maxClasses = $classesViaAddon
            ? PackageAddonConfigService::CLASSES_ADDON_MAX_CLASSES
            : $package->limit('max_classes');
        if ($maxClasses !== null) {
            $classCount = $gym->gymClasses()->count();
            if ($classCount > $maxClasses) {
                return $classesViaAddon
                    ? "The Classes add-on allows up to {$maxClasses} class types, but you currently have {$classCount}."
                    : "This plan allows up to {$maxClasses} class types, but you currently have {$classCount}.";
            }
        }

        $packageAddonConfig = app(PackageAddonConfigService::class);
        $includedPos = $packageAddonConfig->packageIncludesPos($package)
            ? ($package->limit('max_pos_terminals') ?? $package->limit('kiosk_pos_licenses'))
            : ($gym->hasActivePackageAddon(PackageAddonConfigService::POS)
                ? PackageAddonConfigService::POS_ADDON_LICENSE_LIMIT : 0);

        if ($includedPos !== null) {
            // Extra kiosk licences are shared between check-in kiosks and POS terminals, so
            // the ones the target plan's check-in allowance does not cover can carry POS.
            $includedNonPos = $packageAddonConfig->packageIncludedNonPosKioskLimit($package);
            $extraUsedForNonPos = $includedNonPos === null
                ? 0 : max(0, $gym->activeNonPosKioskLinksCount() - $includedNonPos);
            $maxPosLicenses = $includedPos + max(0, $gym->extraKioskAddonQuantity() - $extraUsedForNonPos);
            $terminalCount = $gym->activePosTerminalUsageCount();

            if ($terminalCount > 0 && $maxPosLicenses === 0) {
                return 'This plan requires the POS add-on to keep using POS terminals. Enable the POS add-on or revoke POS terminals before switching.';
            }

            if ($terminalCount > $maxPosLicenses) {
                return "This plan allows up to {$maxPosLicenses} POS kiosk licence(s), but you currently have {$terminalCount} terminal(s).";
            }
        }

        return null;
    }

    protected function switchExistingSubscriptionToPackage(
        Gym $gym,
        GymPackage $package,
        GymBillingSyncService $billingSync,
        PackageAddonBillingService $packageAddonBilling,
        ?string $currency = null,
        ?string $stripePriceId = null,
        ?string $billingPeriod = null,
    ): RedirectResponse {
        // Callers that resolved a specific price (e.g. the annual variant)
        // pass it in; otherwise fall back to the base price for the currency.
        $stripePriceId = trim((string) $stripePriceId) !== ''
            ? $stripePriceId
            : $package->stripePriceIdFor($currency ?? $gym->resolvedBillingCurrency());
        $billingPeriod = PackageAddonConfigService::normalizePeriod((string) ($billingPeriod ?? 'monthly'));

        // A period switch re-prices the active add-on items to the matching
        // (monthly/annual) add-on prices in the same Stripe update, because a
        // subscription cannot mix intervals. Refuse up front when an active
        // add-on has no configured price for this currency and period. When
        // the period is unchanged the add-on items stay exactly as they are.
        $addonPeriodItems = [];
        if ($packageAddonBilling->gymBillingPeriod($gym) !== $billingPeriod) {
            try {
                $addonPeriodItems = $packageAddonBilling->periodSwitchItems($gym, $billingPeriod);
            } catch (\Throwable $e) {
                return back()->with('error', $e->getMessage());
            }
        }

        try {
            $subscription = StripeSubscription::retrieve($gym->stripe_subscription_id, [
                'expand' => ['items'],
            ]);

            $itemId = $this->resolveBaseSubscriptionItemId($subscription, $gym);
            if (! $itemId) {
                return back()->with('error', 'Unable to change plan: subscription item not found. Please contact support.');
            }

            // Already billing on this exact price (package AND period): a
            // "switch" would only reset the billing cycle and charge again.
            $currentItem = collect(data_get($subscription, 'items.data', []))
                ->first(fn ($item) => (string) data_get($item, 'id') === $itemId);
            if ((string) data_get($currentItem, 'price.id') === $stripePriceId) {
                return back()->with('info', 'You are already on this plan.');
            }

            // A gym that prepaid a year has months of paid time left, so Stripe
            // credits the unused part against the new invoice (any surplus stays
            // on the customer balance for later invoices). The Stripe item's own
            // interval counts too, for gyms with no period recorded locally.
            // Only an active subscription counts as paid: Stripe credits unused
            // time whether or not the period's invoice was paid, so a past_due,
            // unpaid, incomplete or trialing gym would be credited for a year
            // it never paid for.
            $paidYearly = (string) ($subscription->status ?? '') === 'active'
                && ((string) data_get($currentItem, 'price.recurring.interval') === 'year'
                    || $packageAddonBilling->gymBillingPeriod($gym) === 'yearly');

            $updatePayload = [
                'cancel_at_period_end' => false,
                'cancel_at' => null,
                // Switch plans immediately and start a fresh cycle now. Monthly gyms
                // skip prorated credits/charges; yearly gyms get the credit above.
                'proration_behavior' => $paidYearly ? 'create_prorations' : 'none',
                'billing_cycle_anchor' => 'now',
                // If immediate payment cannot be collected, fail the switch instead of silently deferring.
                'payment_behavior' => 'error_if_incomplete',
                'items' => [
                    [
                        'id' => $itemId,
                        'price' => $stripePriceId,
                    ],
                    // Active add-ons move onto the matching monthly/annual
                    // add-on prices in the same update, so the subscription
                    // never mixes billing intervals.
                    ...array_map(
                        static fn (array $addonItem): array => [
                            'id' => $addonItem['item_id'],
                            'price' => $addonItem['price'],
                            'quantity' => $addonItem['quantity'],
                        ],
                        $addonPeriodItems
                    ),
                ],
                'metadata' => [
                    'gym_id' => $gym->id,
                    // Adds the uuid to subscriptions made before it was set.
                    'gym_uuid' => (string) $gym->uuid,
                    'package_id' => $package->id,
                    'billing_period' => $billingPeriod,
                ],
            ];

            // Trial subscriptions must end immediately when upgrading to a paid package.
            if (($subscription->status ?? null) === 'trialing') {
                $updatePayload['trial_end'] = 'now';
            }

            $updated = StripeSubscription::update($gym->stripe_subscription_id, $updatePayload);

            // Defensive retry: ensure period-end cancellation has actually been removed.
            if (($updated->cancel_at_period_end ?? false) === true) {
                $updated = StripeSubscription::update($gym->stripe_subscription_id, [
                    'cancel_at_period_end' => false,
                    'cancel_at' => null,
                ]);
            }

            $updates = [
                'gym_package_id' => $package->id,
                'subscription_status' => 'active',
                'trial_ends_at' => null,
            ];
            $this->syncPackageAssignmentSettings($gym, $package, $updates);

            // Record the billing period the subscription now runs on, so
            // add-on billing resolves the matching monthly/annual prices.
            $settings = is_array($updates['settings'] ?? null)
                ? $updates['settings']
                : (is_array($gym->settings) ? $gym->settings : []);
            data_set($settings, 'billing.billing_period', $billingPeriod);
            $updates['settings'] = $settings;

            $periodEndsAt = StripeSubscriptionPeriod::currentPeriodEndsAt($updated);
            if ($periodEndsAt !== null) {
                $updates['subscription_ends_at'] = $periodEndsAt;
            }

            $gym->update($updates);

            if ($addonPeriodItems !== []) {
                try {
                    $packageAddonBilling->finalizePeriodSwitch($gym->fresh(), $addonPeriodItems, $billingPeriod);
                } catch (\Throwable $e) {
                    \Log::error('Failed to record add-on billing period switch locally', [
                        'exception' => get_class($e),
                        'message' => $e->getMessage(),
                        'gym_id' => $gym->id,
                        'package_id' => $package->id,
                        'billing_period' => $billingPeriod,
                    ]);
                }
            }

            try {
                $packageAddonBilling->removeAddonsIncludedByPackage($gym->fresh(), $package);
            } catch (\Throwable $e) {
                $ref = (string) Str::uuid();

                \Log::error('Package add-on cleanup failed after plan switch', [
                    'ref' => $ref,
                    'exception' => get_class($e),
                    'message' => $e->getMessage(),
                    'gym_id' => $gym->id,
                    'package_id' => $package->id,
                ]);

                try {
                    $billingSync->syncToAdmin($gym->fresh());
                } catch (\Throwable $syncException) {
                    \Log::error('Billing sync failed after package add-on cleanup failure', [
                        'ref' => $ref,
                        'exception' => get_class($syncException),
                        'message' => $syncException->getMessage(),
                        'gym_id' => $gym->id,
                        'package_id' => $package->id,
                    ]);
                }

                return back()->with('error', "Your plan was updated, but we could not finish billing cleanup. Please contact support before making another billing change. (Ref: {$ref})");
            }

            $billingSync->syncToAdmin($gym->fresh());

            return back()->with('success', 'Plan updated successfully.');
        } catch (\Stripe\Exception\ApiErrorException $e) {
            $ref = (string) Str::uuid();

            \Log::error('Stripe subscription update error', [
                'ref' => $ref,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'stripe_code' => $e->getStripeCode(),
                'http_status' => $e->getHttpStatus(),
                'request_id' => $e->getRequestId(),
                'gym_id' => $gym->id,
                'package_id' => $package->id,
                'stripe_price_id' => $stripePriceId,
            ]);

            return back()->with('error', "Failed to update your plan. Please try again. (Ref: {$ref})");
        } catch (\Throwable $e) {
            $ref = (string) Str::uuid();

            \Log::error('Stripe subscription update error (non-Stripe exception)', [
                'ref' => $ref,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'gym_id' => $gym->id,
                'package_id' => $package->id,
            ]);

            return back()->with('error', "Failed to update your plan. Please try again. (Ref: {$ref})");
        }
    }

    protected function resolveBaseSubscriptionItemId(object $subscription, Gym $gym): ?string
    {
        $items = $subscription->items->data ?? [];
        if (! is_iterable($items)) {
            return null;
        }

        $currentPackage = $gym->effectiveGymPackage();
        $knownAddonItemIds = $this->knownAddonSubscriptionItemIds($gym);
        $fallbackItemId = null;

        foreach ($items as $item) {
            $itemId = trim((string) data_get($item, 'id', ''));
            if ($itemId === '') {
                continue;
            }

            if (isset($knownAddonItemIds[$itemId]) || trim((string) data_get($item, 'metadata.addon', '')) !== '') {
                continue;
            }

            $priceId = trim((string) data_get($item, 'price.id', data_get($item, 'price', '')));
            if ($currentPackage instanceof GymPackage && $currentPackage->matchesStripePriceId($priceId)) {
                return $itemId;
            }

            $metadataPackageId = data_get($item, 'metadata.package_id');
            if ($currentPackage instanceof GymPackage && is_numeric($metadataPackageId) && (int) $metadataPackageId === (int) $currentPackage->id) {
                return $itemId;
            }

            $fallbackItemId ??= $itemId;
        }

        return $fallbackItemId;
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    protected function syncPackageAssignmentSettings(Gym $gym, GymPackage $package, array &$updates): void
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'package_assignment.gym_package_id', (int) $package->id);
        data_set($settings, 'package_assignment.gym_network_package_id', null);
        data_set($settings, 'package_assignment.effective_package_id', (int) $package->id);

        $updates['settings'] = $settings;
    }

    private function billingSetupFlashKey(Request $request, string $message): string
    {
        return LocalBillingSetupNotice::flashKey($message);
    }

    /**
     * @return array<string, true>
     */
    protected function knownAddonSubscriptionItemIds(Gym $gym): array
    {
        $ids = [];

        if (! GymPackageAddon::storageReady()) {
            return $ids;
        }

        GymPackageAddon::query()
            ->where('gym_id', $gym->id)
            ->whereNotNull('stripe_subscription_item_id')
            ->pluck('stripe_subscription_item_id')
            ->each(function (mixed $itemId) use (&$ids): void {
                $itemId = trim((string) $itemId);
                if ($itemId !== '') {
                    $ids[$itemId] = true;
                }
            });

        return $ids;
    }
}
