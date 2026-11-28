<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Mail\GymOwnerRegistrationOtpMail;
use App\Models\Gym;
use App\Models\GymInvitation;
use App\Models\GymPackage;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\BillingCurrencyResolver;
use App\Services\GymBillingSyncService;
use App\Services\GymNodeReadyNotifier;
use App\Services\GymPackageCatalogService;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use App\Services\ReachMailcastSetupService;
use App\Services\RegistrationPackagePickerPayload;
use App\Services\SignupAvailabilityService;
use App\Services\StripeBillingConfigService;
use App\Support\Billing\OnboardingCommitmentFee;
use App\Support\Billing\PlatformCurrency;
use App\Support\EmailConsent;
use App\Support\LocalBillingSetupNotice;
use App\Support\Payments\StripeSubscriptionPeriod;
use Illuminate\Auth\Events\Registered;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Illuminate\View\View;
use Stripe\Checkout\Session as StripeCheckoutSession;
use Stripe\Customer as StripeCustomer;
use Stripe\PaymentIntent as StripePaymentIntent;
use Stripe\PaymentMethod as StripePaymentMethod;
use Stripe\Stripe;
use Stripe\Subscription as StripeSubscription;

class RegistrationWizardController extends Controller
{
    private const OTP_TTL_SECONDS = 600;

    private const OTP_MAX_ATTEMPTS = 5;

    private const OTP_RESEND_COOLDOWN_SECONDS = 60;

    private const OTP_WINDOW_LIMIT = 6;

    private const OTP_WINDOW_SECONDS = 3600;

    /**
     * Codes one IP may have sent in an hour, whatever addresses it types.
     * The limits above include the email, which a script can change on every
     * request, so on their own they let one IP mail any number of inboxes.
     */
    private const OTP_IP_HOURLY_LIMIT = 10;

    /**
     * Codes one inbox may be sent in an hour, from every IP together.
     */
    private const OTP_EMAIL_HOURLY_LIMIT = 10;

    private const ONBOARDING_TRIAL_DAYS = 14;

    private const REGISTRATION_ADDON_KEYS = [
        PackageAddonConfigService::EXTRA_KIOSK,
        PackageAddonConfigService::POS,
        PackageAddonConfigService::CUSTOM_WEBSITE,
        PackageAddonConfigService::QR_ACCESS,
        PackageAddonConfigService::FINGERPRINT_ACCESS,
        PackageAddonConfigService::RFID_ACCESS,
        PackageAddonConfigService::BRANDED_APP,
        PackageAddonConfigService::TELEPHONE_APP,
    ];

    public function create(Request $request): View
    {
        $this->rememberRequestedPackage($request);

        return view('auth.register', [
            'wizardState' => [
                'locked_email' => (string) $request->session()->get('registration_wizard.locked_email', ''),
                'verified_email' => (string) $request->session()->get('registration_wizard.verified_email', ''),
                // Consent given when the code was sent. The page re-ticks the boxes
                // after a reload so Resend does not fail on a hidden, unticked box.
                'transactional_consent' => (bool) $request->session()->get('registration_wizard.transactional_consent', false),
                'marketing_consent' => (bool) $request->session()->get('registration_wizard.marketing_consent', false),
                'invited_email' => (string) (GymInvitation::usableFromSession($request)?->email ?? ''),
            ],
        ]);
    }

    /**
     * The link in an Admin -> Gyms -> Invite gym email. Remembers the
     * invitation in the session, which lets its address through the wizard
     * even while signups are closed (EnsureSignupsOpen).
     */
    public function acceptInvitation(Request $request, string $token, SignupAvailabilityService $signups): RedirectResponse|Response
    {
        $invitation = GymInvitation::findUsableByToken($token);

        if (! $invitation) {
            if ($signups->isOpen()) {
                return redirect()->route('register');
            }

            return response()->view('registration-closed', [
                'heading' => 'This invitation has expired or was already used',
                'message' => 'Ask us to send you a new one.',
            ], 410);
        }

        $request->session()->put(GymInvitation::SESSION_KEY, $invitation->id);

        return redirect()->route('register');
    }

    public function sendOtp(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'transactional_consent' => ['accepted'],
            'marketing_consent' => ['nullable', 'boolean'],
        ]);

        $email = $this->normalizeEmail((string) $validated['email']);

        if ($email === '') {
            return $this->jsonOrBackError($request, 'Please enter a valid email address.');
        }

        // An address that already belongs to a gym owner gets a code like any
        // other. Saying "already registered" here, before anything proves the
        // sender owns the inbox, let anyone test which emails are our
        // customers. verifyOtp says it once the code is right.

        // Sending to a different address moves the session's lock to it (below),
        // so an owner who mistyped their email can correct it. Refusing here
        // left them stuck until the session expired, and protected nothing: a
        // fresh session could send to any address anyway. verifyOtp still only
        // accepts the address this session last sent a code to.

        $cooldownKey = $this->otpCooldownKey($email, $request->ip());
        if (RateLimiter::tooManyAttempts($cooldownKey, 1)) {
            $seconds = max(1, RateLimiter::availableIn($cooldownKey));

            return $this->jsonOrBackError(
                $request,
                "Please wait {$seconds} seconds before requesting a new code.",
                429
            );
        }

        $windowKey = $this->otpWindowKey($email, $request->ip());
        if (RateLimiter::tooManyAttempts($windowKey, self::OTP_WINDOW_LIMIT)) {
            $seconds = max(1, RateLimiter::availableIn($windowKey));

            return $this->jsonOrBackError(
                $request,
                'Too many verification requests. Please try again later.',
                429,
                ['retry_after' => $seconds]
            );
        }

        $ipKey = $this->otpIpWindowKey($request->ip());
        $emailKey = $this->otpEmailWindowKey($email);
        foreach ([[$ipKey, self::OTP_IP_HOURLY_LIMIT], [$emailKey, self::OTP_EMAIL_HOURLY_LIMIT]] as [$key, $limit]) {
            if (RateLimiter::tooManyAttempts($key, $limit)) {
                return $this->jsonOrBackError(
                    $request,
                    'Too many verification requests. Please try again later.',
                    429,
                    ['retry_after' => max(1, RateLimiter::availableIn($key))]
                );
            }
        }

        $otpCode = app()->environment('testing')
            ? '123456'
            : (string) random_int(100000, 999999);

        $expiresAt = now()->addSeconds(self::OTP_TTL_SECONDS)->getTimestamp();
        Cache::put($this->otpCacheKey($email), [
            'email' => $email,
            'otp_hash' => Hash::make($otpCode),
            'attempts' => 0,
            'verified' => false,
            'expires_at' => $expiresAt,
        ], self::OTP_TTL_SECONDS);

        RateLimiter::hit($cooldownKey, self::OTP_RESEND_COOLDOWN_SECONDS);
        RateLimiter::hit($windowKey, self::OTP_WINDOW_SECONDS);
        RateLimiter::hit($ipKey, self::OTP_WINDOW_SECONDS);
        RateLimiter::hit($emailKey, self::OTP_WINDOW_SECONDS);

        // Moving to a new address abandons the old one, so its code must stop
        // working too. The code is stored per email, not per session, so left
        // alone it could still be used from another browser for 10 minutes.
        $previousEmail = $this->normalizeEmail((string) $request->session()->get('registration_wizard.locked_email', ''));
        if ($previousEmail !== '' && $previousEmail !== $email) {
            Cache::forget($this->otpCacheKey($previousEmail));
        }

        $request->session()->put('registration_wizard.locked_email', $email);
        $request->session()->put('registration_wizard.transactional_consent', true);
        $request->session()->put('registration_wizard.marketing_consent', (bool) ($validated['marketing_consent'] ?? false));
        $request->session()->forget('registration_wizard.verified_email');
        $request->session()->forget('registration_wizard.verified_at');

        Mail::to($email)->send(new GymOwnerRegistrationOtpMail(
            otpCode: $otpCode,
            expiresInMinutes: (int) ceil(self::OTP_TTL_SECONDS / 60),
            brandLogoUrl: $this->brandLogoUrl($request),
        ));

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Verification code sent.',
                'expires_in' => self::OTP_TTL_SECONDS,
                'locked_email' => $email,
            ]);
        }

        return back()->with('status', 'Verification code sent. Check your email.');
    }

    public function verifyOtp(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'otp_code' => ['required', 'digits:6'],
        ]);

        $email = $this->normalizeEmail((string) $validated['email']);
        $lockedEmail = $this->normalizeEmail((string) $request->session()->get('registration_wizard.locked_email', ''));

        if ($lockedEmail !== '' && $lockedEmail !== $email) {
            return $this->jsonOrBackError($request, "Email is locked to {$lockedEmail}.", 422);
        }

        $otpState = Cache::get($this->otpCacheKey($email));
        if (! is_array($otpState)) {
            return $this->jsonOrBackError($request, 'Verification code has expired. Request a new code.', 422);
        }

        if ($this->otpExpirySeconds($otpState) <= 0) {
            Cache::forget($this->otpCacheKey($email));

            return $this->jsonOrBackError($request, 'Verification code has expired. Request a new code.', 422);
        }

        $attempts = (int) ($otpState['attempts'] ?? 0);
        if ($attempts >= self::OTP_MAX_ATTEMPTS) {
            Cache::forget($this->otpCacheKey($email));

            return $this->jsonOrBackError($request, 'Too many failed attempts. Request a new code.', 429);
        }

        $otpHash = (string) ($otpState['otp_hash'] ?? '');
        if ($otpHash === '' || ! Hash::check((string) $validated['otp_code'], $otpHash)) {
            $otpState['attempts'] = $attempts + 1;
            Cache::put($this->otpCacheKey($email), $otpState, max(1, $this->otpExpirySeconds($otpState)));

            return $this->jsonOrBackError($request, 'Invalid verification code.', 422, [
                'attempts_remaining' => max(0, self::OTP_MAX_ATTEMPTS - (int) $otpState['attempts']),
            ]);
        }

        // The code proves this person owns the inbox, so only now is it safe
        // to say the address already has an account.
        if ($this->gymOwnerExistsForEmail($email)) {
            Cache::forget($this->otpCacheKey($email));
            $request->session()->forget([
                'registration_wizard.locked_email',
                'registration_wizard.verified_email',
                'registration_wizard.verified_at',
            ]);

            $redirectUrl = route('password.request', ['email' => $email, 'surface' => 'gym'], false);

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'redirect_url' => $redirectUrl,
                    'message' => 'This email is already registered. Please use forgot password.',
                ], 409);
            }

            return redirect()->to($redirectUrl);
        }

        // An address that is already verified still needs its code. The state
        // is shared by every session, so skipping the check let any browser
        // that sent the address with six random digits claim it and sign up
        // as that owner.
        if ((bool) ($otpState['verified'] ?? false) === true) {
            $request->session()->put('registration_wizard.locked_email', $email);
            $request->session()->put('registration_wizard.verified_email', $email);
            $request->session()->put('registration_wizard.verified_at', now()->toIso8601String());

            return $this->jsonOrBackSuccess($request, 'Email already verified.');
        }

        $otpState['verified'] = true;
        $otpState['verified_at'] = now()->toIso8601String();
        Cache::put($this->otpCacheKey($email), $otpState, max(1, $this->otpExpirySeconds($otpState)));

        $request->session()->put('registration_wizard.locked_email', $email);
        $request->session()->put('registration_wizard.verified_email', $email);
        $request->session()->put('registration_wizard.verified_at', now()->toIso8601String());

        return $this->jsonOrBackSuccess($request, 'Email verified successfully.');
    }

    public function storeDetails(Request $request): RedirectResponse
    {
        $verifiedEmail = $this->normalizeEmail((string) $request->session()->get('registration_wizard.verified_email', ''));
        if ($verifiedEmail === '') {
            return redirect()->route('register')
                ->withErrors(['email' => 'Verify your email with OTP before continuing.']);
        }

        // A double-click sends this form twice with one session. Both
        // requests passed the "already registered" check before either had
        // saved (emails are not unique in users), which made two gyms and
        // two owners on one email. One request at a time per email.
        $lock = Cache::lock('registration-details:'.hash('sha256', $verifiedEmail), 60);
        try {
            $lock->block(20);
        } catch (LockTimeoutException) {
            return redirect()->route('register')
                ->withErrors(['email' => 'We are still creating your account. Please wait a moment, then sign in.']);
        }

        try {
            return $this->createOwnerAccount($request, $verifiedEmail);
        } finally {
            $lock->release();
        }
    }

    private function createOwnerAccount(Request $request, string $verifiedEmail): RedirectResponse
    {
        $validated = $request->validate([
            'gym_name' => ['required', 'string', 'max:255'],
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $transactionalConsent = (bool) $request->session()->get('registration_wizard.transactional_consent', false);
        if (! $transactionalConsent) {
            return redirect()->route('register')
                ->withErrors(['transactional_consent' => 'Please accept essential account emails before continuing.']);
        }

        $requestedPackageKey = trim((string) $request->session()->get('registration_wizard.package_id', ''));

        if ($this->gymOwnerExistsForEmail($verifiedEmail)) {
            // The second click of a double-click gets here once the first has
            // made the account. It carries the same verified email and the
            // same password, so carry on as that owner rather than sending
            // them to reset a password they have only just chosen.
            $sameSignup = $this->unpaidOwnerWithPassword($verifiedEmail, (string) $validated['password']);
            if ($sameSignup instanceof User) {
                Auth::login($sameSignup);
                $request->session()->regenerate();
                $request->session()->forget('registration_wizard');

                return redirect()->route('register.packages.show', $requestedPackageKey !== '' ? [
                    'package' => $requestedPackageKey,
                ] : []);
            }

            return redirect()->route('password.request', ['email' => $verifiedEmail, 'surface' => 'gym'])
                ->with('info', 'This email is already registered. Please sign in or reset your password.');
        }

        $verifiedAt = $request->session()->get('registration_wizard.verified_at');
        $verifiedAt = is_string($verifiedAt) ? Carbon::parse($verifiedAt) : now();

        // Gym and owner are one unit: a failure creating the owner must not
        // leave an ownerless gym (and a taken email) behind.
        [$gym, $user] = DB::transaction(function () use ($validated, $verifiedEmail, $verifiedAt, $transactionalConsent, $request): array {
            $gym = Gym::create([
                'name' => $validated['gym_name'],
                'email' => $verifiedEmail,
                'slug' => Str::slug($validated['gym_name']).'-'.Str::lower(Str::random(8)),
                'gym_package_id' => null,
                'subscription_status' => 'none',
                'trial_ends_at' => null,
                'is_active' => false,
                'activated_at' => null,
                'pending_server_node_id' => ServerNode::findBestDefaultForTenant()?->id,
            ]);

            // The password the owner chose is emailed to them once their own server
            // is live, then forgotten. Held encrypted, never in plain text.
            GymNodeReadyNotifier::rememberSignupPassword($gym, (string) $validated['password']);

            $user = User::create([
                'gym_id' => $gym->id,
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'],
                'name' => trim($validated['first_name'].' '.$validated['last_name']),
                'email' => $verifiedEmail,
                'password' => Hash::make($validated['password']),
                'role' => 'gym_owner',
                'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
                'is_active' => false,
                'approved_at' => null,
                'approved_by' => null,
                'email_verified_at' => $verifiedAt,
                'registration_email_otp_verified_at' => $verifiedAt,
                'notification_preferences' => EmailConsent::mergePreferences(
                    existing: [],
                    transactional: $transactionalConsent,
                    marketing: (bool) $request->session()->get('registration_wizard.marketing_consent', false),
                    source: 'gym_signup',
                ),
            ]);

            return [$gym, $user];
        });

        $this->markInvitationAccepted($request, $verifiedEmail, $gym);

        $mailcastSetup = app(ReachMailcastSetupService::class)
            ->provisionForGym($gym, (int) $user->id);
        $mailcastWarnings = array_values(array_filter((array) ($mailcastSetup['warnings'] ?? [])));
        if ($mailcastWarnings !== []) {
            $request->session()->flash('warning', implode(' ', $mailcastWarnings));
        }

        event(new Registered($user));

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->forget('registration_wizard');

        return redirect()->route('register.packages.show', $requestedPackageKey !== '' ? [
            'package' => $requestedPackageKey,
        ] : []);
    }

    public function showPackages(
        Request $request,
        GymPackageCatalogService $packageCatalog,
        StripeBillingConfigService $stripeBillingConfig,
        BillingCurrencyResolver $billingCurrencyResolver,
        RegistrationPackagePickerPayload $pickerPayload,
    ): View|RedirectResponse {
        $user = $request->user();

        if (! $user || ! $user->isGymOwner()) {
            return redirect()->route('gym.login');
        }

        if ($user->hasCompletedOnboardingCheckout()) {
            return redirect()->route('register.awaiting-approval');
        }

        $packages = collect();
        try {
            $packages = $packageCatalog->publicPackages()
                ->sortBy(fn ($package) => (float) ($package->price ?? 0))
                ->values();
        } catch (\Throwable $e) {
            \Log::error('Failed to load packages for registration wizard', [
                'user_id' => $user->id,
                'message' => $e->getMessage(),
            ]);
        }

        // A gym that has already paid keeps its currency; otherwise the
        // visitor's choice/region is used, dropping back to the default when
        // the catalogue is not priced in it so the whole page reads in one.
        $billingCurrency = $billingCurrencyResolver->resolveForCatalogue($request, $user->gym, $packages);
        $packages = $packages
            ->sortBy(fn ($package) => $package->priceAmountFor($billingCurrency))
            ->values();

        $requestedPackage = $this->requestedPackageFromPackages(
            $packages,
            $this->rememberRequestedPackage($request)
        );
        if ($requestedPackage) {
            $request->session()->put('registration_wizard.package_id', (string) $requestedPackage->id);
        }

        $stripeConfig = $stripeBillingConfig->resolveConfig();
        $platformBillingEnabled = (bool) ($stripeConfig['billing_enabled'] && $stripeConfig['secret'] !== '');
        $billingCurrencyLocked = $billingCurrencyResolver->isLocked($user->gym);

        return view('auth.register-packages', [
            'gym' => $user->gym,
            'owner' => $user,
            'packages' => $packages,
            'requestedPackageId' => $requestedPackage?->id,
            'platformBillingEnabled' => $platformBillingEnabled,
            'billingCurrency' => $billingCurrency,
            'billingCurrencyLocked' => $billingCurrencyLocked,
            'billingCurrencyOptions' => PlatformCurrency::options(),
            'picker' => $pickerPayload->build(
                $packages,
                $billingCurrency,
                $billingCurrencyLocked,
                $requestedPackage?->id !== null ? (int) $requestedPackage->id : null,
                $platformBillingEnabled,
                self::ONBOARDING_TRIAL_DAYS,
            ),
        ]);
    }

    public function startPackageCheckout(
        Request $request,
        GymPackageCatalogService $packageCatalog,
        StripeBillingConfigService $stripeBillingConfig,
        PackageAddonConfigService $packageAddonConfig,
        BillingCurrencyResolver $billingCurrencyResolver,
    ): RedirectResponse {
        $user = $request->user();
        if (! $user || ! $user->isGymOwner()) {
            abort(403);
        }

        if ($user->hasCompletedOnboardingCheckout()) {
            return redirect()->route('register.awaiting-approval');
        }

        $validated = $request->validate([
            'package_id' => ['required', 'integer', 'min:1'],
            'billing_period' => ['nullable', 'in:monthly,yearly'],
            'addons' => ['nullable', 'array'],
            'addons.*' => ['required', 'string', Rule::in(self::REGISTRATION_ADDON_KEYS)],
            // The quantity field posts whether or not its add-on is ticked, so
            // 0 is a normal value for an add-on that was left alone. A ticked
            // add-on is never billed for fewer than one (registrationAddonQuantity),
            // and only extra kiosks are billed for more than one.
            'addon_quantities' => ['nullable', 'array'],
            'addon_quantities.*' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $billingPeriod = ($validated['billing_period'] ?? 'monthly') === 'yearly' ? 'yearly' : 'monthly';

        try {
            $package = $packageCatalog->findPublicPackageById((int) $validated['package_id']);
        } catch (\Throwable) {
            $package = null;
        }

        if (! $package || ! $package->is_public || ! $package->is_active) {
            return back()->with('error', 'Please select a valid package to continue.');
        }

        // A package that is billed yearly to begin with has one price, per
        // year, whatever the form posts. Its add-ons must be the yearly ones
        // too: one subscription cannot bill the plan yearly and an add-on
        // monthly.
        if (strtolower(trim((string) $package->billing_period)) === 'yearly') {
            $billingPeriod = 'yearly';
        }

        $gym = $user->gym;
        if (! $gym) {
            return back()->with('error', 'No gym profile found for this account.');
        }

        // The currency the owner saw prices in (same rule as the packages
        // page). Once the first payment goes through the gym is locked to it —
        // Stripe customers can't change currency after they've been invoiced.
        try {
            $cataloguePackages = $packageCatalog->publicPackages();
        } catch (\Throwable) {
            $cataloguePackages = collect([$package]);
        }
        $requestedCurrency = $billingCurrencyResolver->resolveForCatalogue($request, $gym, $cataloguePackages);
        $packagePricing = $package->priceForPeriod($requestedCurrency, $billingPeriod);
        if ($packagePricing === null) {
            return back()->with('error', 'This package does not have an annual price yet. Please choose monthly billing.');
        }

        $packageCurrency = $packagePricing['currency'];
        if ($billingCurrencyResolver->isLocked($gym) && $packageCurrency !== $requestedCurrency) {
            return back()->with('error', sprintf(
                'This package is not available in %s, the currency your account is billed in. Please choose another package or contact support.',
                $requestedCurrency
            ));
        }

        // The success callback subscribes the gym to this currency's recurring
        // price. Without one the owner would pay the commitment fee and then
        // have nowhere to go, so refuse before Stripe is involved at all.
        if (trim((string) ($packagePricing['stripe_price_id'] ?? '')) === '') {
            \Log::warning('Registration checkout blocked: package has no Stripe price in the checkout currency', [
                'user_id' => $user->id,
                'gym_id' => $gym->id,
                'package_id' => $package->id,
                'currency' => $packageCurrency,
            ]);

            return back()->with('error', sprintf(
                'This package cannot be bought in %s yet. Please choose another package or contact support.',
                $packageCurrency
            ));
        }

        $addonSelection = $this->selectedRegistrationAddons($request, $package, $packageAddonConfig, $packageCurrency, $billingPeriod);
        if (is_string($addonSelection['error'] ?? null) && $addonSelection['error'] !== '') {
            return back()
                ->withInput()
                ->with('error', $addonSelection['error']);
        }

        $selectedAddons = $addonSelection['addons'];
        $addonSelectionHash = $this->registrationAddonSelectionHash($selectedAddons);

        $stripeConfig = $stripeBillingConfig->resolveConfig();
        if (! (bool) ($stripeConfig['billing_enabled'] ?? false) || (string) ($stripeConfig['secret'] ?? '') === '') {
            return back()->with('error', 'Billing is not configured yet. Please contact support.');
        }

        Stripe::setApiKey((string) $stripeConfig['secret']);

        $customerId = $this->getOrCreateStripeCustomer($gym, $user);
        $successUrl = $this->buildAbsoluteUrl($request, route('register.packages.success', absolute: false));
        $successUrl .= (str_contains($successUrl, '?') ? '&' : '?').'session_id={CHECKOUT_SESSION_ID}';
        $cancelUrl = $this->buildAbsoluteUrl($request, route('register.packages.show', absolute: false));

        // The commitment fee is taken once. When an earlier checkout for this
        // gym was paid but the return page never finished (tab closed, or it
        // failed), finish that one instead of charging again, with the plan
        // and add-ons picked now. The fee is the same whatever the plan, and
        // when the plan that was paid for can no longer be set up (removed,
        // or its price taken away) picking another is the owner's only way
        // through. Keeping the paid choices sent them back into the same
        // failure every time.
        $paidCheckout = $this->paidRegistrationCheckoutSession($gym, $user, $customerId);
        if ($paidCheckout === null) {
            return back()->with('error', 'We could not check for an earlier payment. Please try again in a moment.');
        }

        if ($paidCheckout !== []) {
            // Once recurring billing exists, Stripe already bills the plan and
            // add-ons it was made with, and the return page finishes with
            // those. A new pick would not change the bill, so it is not kept.
            if (trim((string) ($gym->stripe_subscription_id ?? '')) === '') {
                // The fee went through in this currency and Stripe now bills
                // the customer only in it, so the plan has to be priced in it too.
                $paidCurrency = $paidCheckout['currency'];
                if ($paidCurrency !== $packageCurrency) {
                    return back()->with('error', sprintf(
                        'You already paid in %1$s. Please choose your package with prices in %1$s.',
                        $paidCurrency
                    ));
                }

                $paidCheckoutSettings = is_array($gym->settings) ? $gym->settings : [];
                data_set($paidCheckoutSettings, 'onboarding.initial_payment.paid_checkout_choice', [
                    'session_id' => $paidCheckout['id'],
                    'package_id' => (int) $package->id,
                    'billing_period' => $billingPeriod,
                    'currency' => $packageCurrency,
                    'selected_addons' => $selectedAddons,
                    'chosen_at' => now()->toIso8601String(),
                ]);
                $gym->update(['settings' => $paidCheckoutSettings]);
            }

            return redirect()->to(route('register.packages.success', [
                'session_id' => $paidCheckout['id'],
            ], false));
        }

        $settings = is_array($gym->settings) ? $gym->settings : [];
        $pendingCheckoutSessionId = trim((string) data_get($settings, 'onboarding.initial_payment.checkout_session_id', ''));
        $pendingCheckoutPackageId = (int) data_get($settings, 'onboarding.initial_payment.package_id', 0);
        $pendingCheckoutAddonHash = trim((string) data_get($settings, 'onboarding.initial_payment.addon_selection_hash', ''));
        $pendingCheckoutCurrency = strtoupper(trim((string) data_get($settings, 'onboarding.initial_payment.currency', '')));
        $pendingCheckoutBillingPeriod = strtolower(trim((string) data_get($settings, 'onboarding.initial_payment.billing_period', 'monthly'))) ?: 'monthly';

        if (
            $pendingCheckoutSessionId !== ''
            && $pendingCheckoutPackageId === (int) $package->id
            && $pendingCheckoutAddonHash === $addonSelectionHash
            && $pendingCheckoutCurrency === $packageCurrency
            && $pendingCheckoutBillingPeriod === $billingPeriod
        ) {
            try {
                $pendingCheckout = StripeCheckoutSession::retrieve([
                    'id' => $pendingCheckoutSessionId,
                    'expand' => ['payment_intent.latest_charge'],
                ]);
                $pendingStatus = (string) ($pendingCheckout->status ?? '');
                $pendingUrl = trim((string) ($pendingCheckout->url ?? ''));

                if ($pendingStatus === 'open' && $pendingUrl !== '') {
                    return redirect($pendingUrl);
                }

                // Only a fee that is still paid finishes the signup. A
                // refunded one is refused by the return page, which sends the
                // owner back here, so they would go round in a circle; they
                // pay in a new checkout instead.
                if (
                    $pendingStatus === 'complete'
                    && (string) ($pendingCheckout->payment_status ?? '') === 'paid'
                    && ! $this->registrationCheckoutRefunded($pendingCheckout)
                ) {
                    return redirect()->to(route('register.packages.success', [
                        'session_id' => $pendingCheckoutSessionId,
                    ], false));
                }
            } catch (\Throwable $e) {
                \Log::warning('Unable to reuse pending onboarding checkout session', [
                    'user_id' => $user->id,
                    'gym_id' => $gym->id,
                    'pending_checkout_session_id' => $pendingCheckoutSessionId,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $packageSymbol = PlatformCurrency::symbol($packageCurrency);
        $packagePrice = number_format($packagePricing['price'], 2);
        $projectedFirstChargeDate = now()->addDays(15)->format('F j, Y');
        // The commitment fee is charged in the billing currency the owner is
        // checking out in — AED and INR have their own price points.
        $initialPaymentMinor = $this->onboardingInitialPaymentMinor($packageCurrency);
        $initialPaymentDisplay = OnboardingCommitmentFee::display($packageCurrency);

        $checkoutPayload = [
            'customer' => $customerId,
            'payment_method_types' => ['card'],
            'mode' => 'payment',
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => strtolower($packageCurrency),
                    'unit_amount' => $initialPaymentMinor,
                    'product_data' => [
                        'name' => 'Gyms Software onboarding commitment payment',
                        'description' => sprintf(
                            '%s%s charged today. 14-day trial still applies to %s.',
                            $packageSymbol,
                            $initialPaymentDisplay,
                            (string) ($package->name ?? 'your selected plan')
                        ),
                    ],
                ],
            ]],
            'invoice_creation' => [
                'enabled' => true,
                'invoice_data' => [
                    'description' => sprintf(
                        'Launch trial commitment payment (%s %s)',
                        $packageCurrency,
                        $initialPaymentDisplay
                    ),
                    'footer' => 'Paid today to unlock the 14-day gyms.software launch trial. Recurring package and add-on billing starts after the trial unless cancelled.',
                    'metadata' => [
                        'flow' => 'gym_owner_registration_initial_charge',
                        'gym_id' => (string) $gym->id,
                        'user_id' => (string) $user->id,
                        'package_id' => (string) $package->id,
                        'package_name' => (string) ($package->name ?? ''),
                        'package_currency' => $packageCurrency,
                        'package_price' => $packagePrice,
                        'initial_payment_minor' => (string) $initialPaymentMinor,
                    ],
                ],
            ],
            'payment_intent_data' => [
                'setup_future_usage' => 'off_session',
                'metadata' => [
                    'flow' => 'gym_owner_registration_initial_charge',
                    'gym_id' => (string) $gym->id,
                    'user_id' => (string) $user->id,
                    'package_id' => (string) $package->id,
                    'package_name' => (string) ($package->name ?? ''),
                    'package_currency' => $packageCurrency,
                    'package_price' => $packagePrice,
                ],
            ],
            'metadata' => [
                'flow' => 'gym_owner_registration',
                'gym_id' => (string) $gym->id,
                'user_id' => (string) $user->id,
                'package_id' => (string) $package->id,
                'package_name' => (string) ($package->name ?? ''),
                'package_currency' => $packageCurrency,
                'package_price' => $packagePrice,
                'billing_period' => $billingPeriod,
                'projected_first_charge_date' => $projectedFirstChargeDate,
                'initial_payment_minor' => (string) $initialPaymentMinor,
            ],
        ];

        if ($selectedAddons !== []) {
            data_set($checkoutPayload, 'metadata.selected_addons', $this->registrationAddonMetadata($selectedAddons));
        }

        try {
            $checkoutSession = StripeCheckoutSession::create($checkoutPayload);
        } catch (\Throwable $e) {
            \Log::error('Failed to create onboarding payment checkout session', [
                'user_id' => $user->id,
                'gym_id' => $gym->id,
                'package_id' => $package->id,
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);

            return back()->with('error', 'Unable to open secure checkout right now. Please try again.');
        }

        data_set($settings, 'onboarding.initial_payment.status', 'pending');
        data_set($settings, 'onboarding.initial_payment.checkout_session_id', (string) ($checkoutSession->id ?? ''));
        data_set($settings, 'onboarding.initial_payment.package_id', (int) $package->id);
        data_set($settings, 'onboarding.initial_payment.package_name', (string) ($package->name ?? ''));
        data_set($settings, 'onboarding.initial_payment.package_code', (string) ($package->code ?? ''));
        data_set($settings, 'onboarding.initial_payment.package_description', (string) ($package->description ?? ''));
        data_set($settings, 'onboarding.initial_payment.package_price', $packagePrice);
        data_set($settings, 'onboarding.initial_payment.package_currency', $packageCurrency);
        data_set($settings, 'onboarding.initial_payment.billing_period', $billingPeriod);
        data_set($settings, 'onboarding.initial_payment.package_billing_period', $billingPeriod === 'yearly' ? 'yearly' : (string) ($package->billing_period ?: 'monthly'));
        data_set($settings, 'onboarding.package_snapshot', $this->registrationPackageSnapshot($package, $packageCurrency));
        data_set($settings, 'onboarding.initial_payment.selected_addons', $selectedAddons);
        data_set($settings, 'onboarding.initial_payment.addon_selection_hash', $addonSelectionHash);
        data_set($settings, 'onboarding.initial_payment.amount', $initialPaymentDisplay);
        data_set($settings, 'onboarding.initial_payment.currency', $packageCurrency);
        data_set($settings, 'onboarding.initial_payment.created_at', now()->toIso8601String());
        $gym->update(['settings' => $settings]);

        return redirect((string) $checkoutSession->url);
    }

    public function packageCheckoutSuccess(
        Request $request,
        StripeBillingConfigService $stripeBillingConfig,
        GymPackageCatalogService $packageCatalog,
        PackageAddonBillingService $packageAddonBilling,
        PackageAddonConfigService $packageAddonConfig,
        GymBillingSyncService $billingSync,
    ): View|RedirectResponse {
        $user = $request->user();
        if (! $user || ! $user->isGymOwner()) {
            return redirect()->route('gym.login');
        }

        // A reload while this page was still talking to Stripe ran a second
        // copy that also found no subscription on the gym and made another,
        // so the owner would be billed twice when the trial ends. One copy
        // per gym at a time; the waiting one then sees what the first saved.
        $lock = Cache::lock('registration-checkout-success:'.(int) ($user->gym_id ?? 0), 120);
        try {
            $lock->block(30);
        } catch (LockTimeoutException) {
            return redirect()->route('register.packages.show')
                ->with('error', 'We are still confirming your payment. Please wait a moment, then refresh this page.');
        }

        try {
            $user->refresh();

            return $this->completePackageCheckout(
                $request,
                $user,
                $stripeBillingConfig,
                $packageCatalog,
                $packageAddonBilling,
                $packageAddonConfig,
                $billingSync,
            );
        } finally {
            $lock->release();
        }
    }

    private function completePackageCheckout(
        Request $request,
        User $user,
        StripeBillingConfigService $stripeBillingConfig,
        GymPackageCatalogService $packageCatalog,
        PackageAddonBillingService $packageAddonBilling,
        PackageAddonConfigService $packageAddonConfig,
        GymBillingSyncService $billingSync,
    ): View|RedirectResponse {
        if ($user->hasCompletedOnboardingCheckout()) {
            return view('auth.register-awaiting-approval');
        }

        $sessionId = (string) $request->query('session_id', '');
        if ($sessionId === '') {
            return $this->failRegistrationCallback(
                owner: $user,
                message: 'Invalid checkout session.',
                details: [
                    'session_id' => $sessionId,
                    'reason' => 'missing_session_id',
                ],
            );
        }

        $stripeConfig = $stripeBillingConfig->resolveConfig();
        $stripeSecret = (string) ($stripeConfig['secret'] ?? '');
        if ($stripeSecret === '') {
            return $this->failRegistrationCallback(
                owner: $user,
                message: 'Billing is not configured yet.',
                details: [
                    'session_id' => $sessionId,
                    'reason' => 'missing_stripe_secret',
                ],
            );
        }

        Stripe::setApiKey($stripeSecret);

        try {
            // The id goes inside the array: stripe-php reads a second argument
            // as request options and drops "expand" from it without a word.
            $session = StripeCheckoutSession::retrieve([
                'id' => $sessionId,
                'expand' => ['payment_intent', 'customer', 'payment_intent.payment_method', 'payment_intent.latest_charge', 'invoice'],
            ]);
        } catch (\Throwable $e) {
            \Log::error('Failed to verify onboarding checkout session', [
                'user_id' => $user->id,
                'session_id' => $sessionId,
                'message' => $e->getMessage(),
            ]);

            return $this->failRegistrationCallback(
                owner: $user,
                message: 'Could not verify your checkout. Please try again.',
                details: [
                    'session_id' => $sessionId,
                    'reason' => 'session_retrieve_failed',
                    'error' => $e->getMessage(),
                ],
            );
        }

        $checkoutStatus = (string) ($session->status ?? '');
        $paymentStatus = (string) ($session->payment_status ?? '');
        $packageName = (string) ($session->metadata->package_name ?? '');
        $packageCurrency = $this->registrationCheckoutCurrency($session);

        if ($checkoutStatus !== '' && $checkoutStatus !== 'complete') {
            return $this->failRegistrationCallback(
                owner: $user,
                message: 'Checkout is not complete yet. Please finish secure payment in Stripe.',
                details: [
                    'session_id' => $sessionId,
                    'checkout_status' => $checkoutStatus,
                    'payment_status' => $paymentStatus,
                    'package_name' => $packageName,
                    'reason' => 'checkout_not_complete',
                ],
            );
        }

        if ($paymentStatus !== 'paid') {
            return $this->failRegistrationCallback(
                owner: $user,
                message: 'The initial payment was not confirmed. Please complete payment to continue.',
                details: [
                    'session_id' => $sessionId,
                    'checkout_status' => $checkoutStatus,
                    'payment_status' => $paymentStatus,
                    'package_name' => $packageName,
                    'reason' => 'payment_not_confirmed',
                ],
            );
        }

        // Stripe still calls a checkout "paid" after its payment was fully
        // refunded. The fee was given back, so it no longer pays for the
        // signup; the packages page then opens a new checkout (a refunded
        // one is skipped there too).
        if ($this->registrationCheckoutRefunded($session)) {
            return $this->failRegistrationCallback(
                owner: $user,
                message: 'This payment was refunded. Please choose your package and pay again to continue.',
                details: [
                    'session_id' => $sessionId,
                    'checkout_status' => $checkoutStatus,
                    'payment_status' => $paymentStatus,
                    'package_name' => $packageName,
                    'reason' => 'payment_refunded',
                ],
            );
        }

        $metaUserId = (int) ($session->metadata->user_id ?? 0);
        $metaGymId = (int) ($session->metadata->gym_id ?? 0);
        $packageId = (int) ($session->metadata->package_id ?? 0);
        if ($metaUserId !== (int) $user->id || $metaGymId !== (int) ($user->gym_id ?? 0) || $packageId <= 0) {
            return $this->failRegistrationCallback(
                owner: $user,
                message: 'Checkout metadata did not match your account.',
                details: [
                    'session_id' => $sessionId,
                    'checkout_status' => $checkoutStatus,
                    'payment_status' => $paymentStatus,
                    'package_name' => $packageName,
                    'package_id' => $packageId,
                    'reason' => 'metadata_mismatch',
                ],
            );
        }

        $customerId = (string) data_get($session, 'customer.id', data_get($session, 'customer', ''));
        $paymentIntentId = (string) data_get($session, 'payment_intent.id', data_get($session, 'payment_intent', ''));
        $paymentMethodId = (string) data_get($session, 'payment_intent.payment_method.id', data_get($session, 'payment_intent.payment_method', ''));
        $initialStripeInvoiceId = (string) data_get($session, 'invoice.id', data_get($session, 'invoice', ''));
        $initialStripeInvoiceNumber = (string) data_get($session, 'invoice.number', '');
        $initialStripeInvoiceStatus = (string) data_get($session, 'invoice.status', '');
        $initialStripeInvoicePdfUrl = (string) data_get($session, 'invoice.invoice_pdf', '');
        $initialStripeInvoiceHostedUrl = (string) data_get($session, 'invoice.hosted_invoice_url', '');

        if ($paymentMethodId === '' && $paymentIntentId !== '') {
            try {
                $paymentIntent = StripePaymentIntent::retrieve([
                    'id' => $paymentIntentId,
                    'expand' => ['payment_method'],
                ]);
                $paymentMethodId = (string) data_get($paymentIntent, 'payment_method.id', data_get($paymentIntent, 'payment_method', ''));
            } catch (\Throwable $e) {
                \Log::warning('Unable to resolve payment intent payment method during registration callback', [
                    'user_id' => $user->id,
                    'session_id' => $sessionId,
                    'payment_intent_id' => $paymentIntentId,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        if ($paymentMethodId === '' && $customerId !== '') {
            try {
                $stripeCustomer = StripeCustomer::retrieve([
                    'id' => $customerId,
                    'expand' => ['invoice_settings.default_payment_method'],
                ]);
                $paymentMethodId = (string) data_get(
                    $stripeCustomer,
                    'invoice_settings.default_payment_method.id',
                    data_get($stripeCustomer, 'invoice_settings.default_payment_method', '')
                );
            } catch (\Throwable $e) {
                \Log::warning('Unable to resolve customer default payment method during registration callback', [
                    'user_id' => $user->id,
                    'session_id' => $sessionId,
                    'customer_id' => $customerId,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        if ($customerId === '' || $paymentMethodId === '') {
            \Log::warning('Registration checkout callback missing billing identifiers', [
                'user_id' => $user->id,
                'gym_id' => $user->gym_id,
                'session_id' => $sessionId,
                'checkout_status' => $checkoutStatus,
                'payment_status' => $paymentStatus,
                'customer_id_present' => $customerId !== '',
                'payment_intent_id' => $paymentIntentId,
                'payment_method_id_present' => $paymentMethodId !== '',
            ]);

            return $this->failRegistrationCallback(
                owner: $user,
                message: 'Payment method could not be confirmed. Please try again.',
                details: [
                    'session_id' => $sessionId,
                    'checkout_status' => $checkoutStatus,
                    'payment_status' => $paymentStatus,
                    'package_name' => $packageName,
                    'package_id' => $packageId,
                    'stripe_customer_id' => $customerId,
                    'payment_intent_id' => $paymentIntentId,
                    'payment_method_id' => $paymentMethodId,
                    'reason' => 'missing_customer_or_payment_method',
                ],
            );
        }

        try {
            $this->prepareStripePaymentMethodForSubscription($customerId, $paymentMethodId);
        } catch (\Throwable $e) {
            \Log::warning('Unable to save onboarding checkout card as customer default payment method', [
                'user_id' => $user->id,
                'gym_id' => $user->gym_id,
                'session_id' => $sessionId,
                'customer_id' => $customerId,
                'payment_method_id' => $paymentMethodId,
                'message' => $e->getMessage(),
            ]);

            return $this->failRegistrationCallback(
                owner: $user,
                // Paying again brings the owner back to this same checkout
                // (the fee is never taken twice), so "try checkout again"
                // alone would loop when the card can never be saved.
                message: 'Your payment went through, but we could not save your card for your plan. Please try again in a few minutes, or contact support if this keeps happening.',
                details: [
                    'session_id' => $sessionId,
                    'checkout_status' => $checkoutStatus,
                    'payment_status' => $paymentStatus,
                    'package_name' => $packageName,
                    'package_id' => $packageId,
                    'stripe_customer_id' => $customerId,
                    'payment_intent_id' => $paymentIntentId,
                    'payment_method_id' => $paymentMethodId,
                    'reason' => 'payment_method_prepare_failed',
                    'error' => $e->getMessage(),
                ],
            );
        }

        $gym = $user->gym;
        if (! $gym) {
            return $this->failRegistrationCallback(
                owner: $user,
                message: 'Gym profile was not found.',
                details: [
                    'session_id' => $sessionId,
                    'checkout_status' => $checkoutStatus,
                    'payment_status' => $paymentStatus,
                    'package_name' => $packageName,
                    'package_id' => $packageId,
                    'stripe_customer_id' => $customerId,
                    'payment_intent_id' => $paymentIntentId,
                    'payment_method_id' => $paymentMethodId,
                    'reason' => 'gym_missing',
                ],
            );
        }

        // Which plan, period and add-ons the gym gets, first match wins:
        // 1. Recurring billing already exists (an earlier try made it, then
        //    failed later on). Stripe bills what it was made with, so the gym
        //    gets exactly that, whatever was paid for or picked since.
        // 2. The owner came back after paying and chose again (see
        //    startPackageCheckout), so that choice replaces the checkout's.
        // 3. The choices on the checkout that was paid (further down).
        $onboardingSettings = is_array($gym->settings) ? $gym->settings : [];
        $existingSubscriptionId = trim((string) ($gym->stripe_subscription_id ?? ''));
        $subscriptionChoice = data_get($onboardingSettings, 'onboarding.subscription_choice');
        $useSubscriptionChoice = $existingSubscriptionId !== ''
            && is_array($subscriptionChoice)
            && (string) ($subscriptionChoice['subscription_id'] ?? '') === $existingSubscriptionId
            && (int) ($subscriptionChoice['package_id'] ?? 0) > 0;
        $choiceAfterPayment = data_get($onboardingSettings, 'onboarding.initial_payment.paid_checkout_choice');
        $useChoiceAfterPayment = $existingSubscriptionId === ''
            && is_array($choiceAfterPayment)
            && (string) ($choiceAfterPayment['session_id'] ?? '') === $sessionId
            && strtoupper(trim((string) ($choiceAfterPayment['currency'] ?? ''))) === $packageCurrency
            && (int) ($choiceAfterPayment['package_id'] ?? 0) > 0;
        $choiceMade = match (true) {
            $useSubscriptionChoice => $subscriptionChoice,
            $useChoiceAfterPayment => $choiceAfterPayment,
            default => null,
        };
        if ($choiceMade !== null) {
            $packageId = (int) $choiceMade['package_id'];
        }

        $package = $this->resolveRegistrationPackageForSubscription($packageCatalog, $packageId);
        if (! $package instanceof GymPackage) {
            return $this->failRegistrationCallback(
                owner: $user,
                message: 'The package you chose is no longer available. Please choose another package. You will not pay the signup fee again.',
                details: [
                    'session_id' => $sessionId,
                    'checkout_status' => $checkoutStatus,
                    'payment_status' => $paymentStatus,
                    'package_name' => $packageName,
                    'package_id' => $packageId,
                    'stripe_customer_id' => $customerId,
                    'payment_intent_id' => $paymentIntentId,
                    'payment_method_id' => $paymentMethodId,
                    'reason' => 'package_missing_for_subscription',
                ],
            );
        }

        // Otherwise the recurring subscription follows the choices on the
        // checkout that was paid. Gym settings hold whichever checkout was
        // opened last, so an owner who opened a second one and went back to
        // pay the first was billed for choices they never paid on. Checkouts
        // made before the period was stored on them fall back to the settings.
        $paidBillingPeriod = strtolower(trim((string) data_get($session, 'metadata.billing_period', '')));
        $choicesFromPaidCheckout = $paidBillingPeriod !== '';
        $billingPeriod = strtolower(trim((string) match (true) {
            $choiceMade !== null => $choiceMade['billing_period'] ?? 'monthly',
            $choicesFromPaidCheckout => $paidBillingPeriod,
            default => data_get($onboardingSettings, 'onboarding.initial_payment.billing_period', 'monthly'),
        })) === 'yearly'
            ? 'yearly'
            : 'monthly';
        $packagePricing = $package->priceForPeriod($packageCurrency, $billingPeriod);
        $stripePriceId = ($packagePricing !== null && $packagePricing['currency'] === $packageCurrency)
            ? $packagePricing['stripe_price_id']
            : '';
        if ($stripePriceId === '') {
            return $this->failRegistrationCallback(
                owner: $user,
                message: 'The package you chose cannot be set up right now. Please choose another package. You will not pay the signup fee again.',
                details: [
                    'session_id' => $sessionId,
                    'checkout_status' => $checkoutStatus,
                    'payment_status' => $paymentStatus,
                    'package_name' => $packageName,
                    'package_id' => $packageId,
                    'package_currency' => $packageCurrency,
                    'stripe_customer_id' => $customerId,
                    'payment_intent_id' => $paymentIntentId,
                    'payment_method_id' => $paymentMethodId,
                    'reason' => 'package_missing_stripe_price',
                ],
            );
        }

        // The initial payment just went through in this currency, so the gym
        // is billed in it from now on.
        if (PlatformCurrency::normalize($gym->billing_currency, null) !== $packageCurrency) {
            $gym->forceFill(['billing_currency' => $packageCurrency])->save();
        }

        try {
            $package = $this->ensureLocalPackageSnapshot($package);
        } catch (\Throwable $e) {
            \Log::error('Failed to mirror registration package before subscription provisioning', [
                'user_id' => $user->id,
                'gym_id' => $gym->id,
                'package_id' => $packageId,
                'message' => $e->getMessage(),
            ]);

            return $this->failRegistrationCallback(
                owner: $user,
                message: 'Unable to prepare selected package for recurring billing.',
                details: [
                    'session_id' => $sessionId,
                    'checkout_status' => $checkoutStatus,
                    'payment_status' => $paymentStatus,
                    'package_name' => $packageName,
                    'package_id' => $packageId,
                    'stripe_customer_id' => $customerId,
                    'payment_intent_id' => $paymentIntentId,
                    'payment_method_id' => $paymentMethodId,
                    'reason' => 'package_mirror_failed',
                    'error' => $e->getMessage(),
                ],
            );
        }

        $settings = is_array($gym->settings) ? $gym->settings : [];
        $selectedAddons = match (true) {
            $choiceMade !== null => $this->storedRegistrationAddons($choiceMade['selected_addons'] ?? []),
            $choicesFromPaidCheckout => $this->registrationAddonsFromMetadata((string) data_get($session, 'metadata.selected_addons', '')),
            default => $this->storedRegistrationAddons(data_get($settings, 'onboarding.initial_payment.selected_addons', [])),
        };

        $subscriptionProvisioning = $this->ensureRegistrationStripeSubscription(
            gym: $gym,
            package: $package,
            stripeCustomerId: $customerId,
            stripePaymentMethodId: $paymentMethodId,
            selectedAddons: $selectedAddons,
            packageAddonConfig: $packageAddonConfig,
            currency: $packageCurrency,
            billingPeriod: $billingPeriod,
        );

        if (! ($subscriptionProvisioning['success'] ?? false)) {
            return $this->failRegistrationCallback(
                owner: $user,
                message: (string) ($subscriptionProvisioning['message'] ?? 'Recurring billing could not be prepared. Please retry.'),
                details: [
                    'session_id' => $sessionId,
                    'checkout_status' => $checkoutStatus,
                    'payment_status' => $paymentStatus,
                    'package_name' => $packageName,
                    'package_id' => $packageId,
                    'stripe_customer_id' => $customerId,
                    'payment_intent_id' => $paymentIntentId,
                    'payment_method_id' => $paymentMethodId,
                    'reason' => 'subscription_provisioning_failed',
                    'error' => (string) ($subscriptionProvisioning['error'] ?? ''),
                ],
            );
        }

        $subscriptionId = (string) ($subscriptionProvisioning['subscription_id'] ?? '');
        $subscriptionStatus = (string) ($subscriptionProvisioning['subscription_status'] ?? User::ACCOUNT_STATUS_ACTIVE_TRIAL);
        $trialEndsAt = $subscriptionProvisioning['trial_ends_at'] instanceof Carbon
            ? $subscriptionProvisioning['trial_ends_at']
            : now()->addDays(self::ONBOARDING_TRIAL_DAYS);

        data_set($settings, 'onboarding.selected_package_id', $packageId);
        data_set($settings, 'onboarding.package_snapshot', $this->registrationPackageSnapshot($package, $packageCurrency));
        data_set($settings, 'onboarding.selected_addons', $selectedAddons);
        data_set($settings, 'onboarding.card_vaulted_at', now()->toIso8601String());
        data_set($settings, 'onboarding.pending_trial_days', self::ONBOARDING_TRIAL_DAYS);
        data_set($settings, 'onboarding.subscription_provisioned_at', now()->toIso8601String());
        data_set($settings, 'onboarding.subscription_id', $subscriptionId);
        data_set($settings, 'onboarding.subscription_status', $subscriptionStatus);
        data_set($settings, 'onboarding.subscription_price_id', $stripePriceId);
        // Saved with the subscription id, so a later try (after something
        // below fails) gives the gym what Stripe bills. See $choiceMade.
        data_set($settings, 'onboarding.subscription_choice', [
            'subscription_id' => $subscriptionId,
            'package_id' => $packageId,
            'billing_period' => $billingPeriod,
            'currency' => $packageCurrency,
            'selected_addons' => $selectedAddons,
        ]);
        // Used up: the choice now lives in subscription_choice.
        data_forget($settings, 'onboarding.initial_payment.paid_checkout_choice');
        data_set($settings, 'onboarding.initial_payment.status', 'paid');
        data_set($settings, 'onboarding.initial_payment.checkout_session_id', $sessionId);
        data_set($settings, 'onboarding.initial_payment.selected_addons', $selectedAddons);
        data_set($settings, 'onboarding.initial_payment.addon_selection_hash', $this->registrationAddonSelectionHash($selectedAddons));
        data_set($settings, 'onboarding.initial_payment.package_id', $packageId);
        data_set($settings, 'onboarding.initial_payment.package_name', (string) ($package->name ?? $packageName));
        data_set($settings, 'onboarding.initial_payment.package_code', (string) ($package->code ?? ''));
        data_set($settings, 'onboarding.initial_payment.package_description', (string) ($package->description ?? ''));
        data_set($settings, 'onboarding.initial_payment.package_price', number_format($packagePricing['price'], 2, '.', ''));
        data_set($settings, 'onboarding.initial_payment.package_currency', $packageCurrency);
        data_set($settings, 'onboarding.initial_payment.billing_period', $billingPeriod);
        data_set($settings, 'onboarding.initial_payment.package_billing_period', $billingPeriod === 'yearly' ? 'yearly' : (string) ($package->billing_period ?: 'monthly'));
        data_set($settings, 'onboarding.initial_payment.payment_intent_id', $paymentIntentId);
        data_set($settings, 'onboarding.initial_payment.payment_method_id', $paymentMethodId);
        data_set($settings, 'onboarding.initial_payment.amount', number_format($this->onboardingInitialPaymentMinor($packageCurrency) / 100, 2, '.', ''));
        data_set($settings, 'onboarding.initial_payment.currency', $packageCurrency);
        data_set($settings, 'onboarding.initial_payment.paid_at', now()->toIso8601String());
        if ($initialStripeInvoiceId !== '') {
            data_set($settings, 'onboarding.initial_payment.stripe_invoice_id', $initialStripeInvoiceId);
        }
        if ($initialStripeInvoiceNumber !== '') {
            data_set($settings, 'onboarding.initial_payment.stripe_invoice_number', $initialStripeInvoiceNumber);
        }
        if ($initialStripeInvoiceStatus !== '') {
            data_set($settings, 'onboarding.initial_payment.stripe_invoice_status', $initialStripeInvoiceStatus);
        }
        if ($initialStripeInvoicePdfUrl !== '') {
            data_set($settings, 'onboarding.initial_payment.stripe_invoice_pdf_url', $initialStripeInvoicePdfUrl);
        }
        if ($initialStripeInvoiceHostedUrl !== '') {
            data_set($settings, 'onboarding.initial_payment.stripe_invoice_hosted_url', $initialStripeInvoiceHostedUrl);
        }

        $gym->update([
            'gym_package_id' => $packageId,
            'stripe_customer_id' => $customerId,
            'stripe_subscription_id' => $subscriptionId,
            'settings' => $settings,
            'subscription_status' => $subscriptionStatus,
            'trial_ends_at' => $trialEndsAt,
            'subscription_ends_at' => $trialEndsAt,
        ]);

        $gym = $gym->fresh();

        $addonActivation = $this->activateRegistrationPackageAddons(
            $gym,
            $selectedAddons,
            $packageAddonBilling,
            (bool) ($subscriptionProvisioning['embedded_addons'] ?? false),
            (array) ($subscriptionProvisioning['subscription_addon_items'] ?? []),
        );
        if (! ($addonActivation['success'] ?? false)) {
            return $this->failRegistrationCallback(
                owner: $user,
                message: (string) ($addonActivation['message'] ?? 'Selected add-ons could not be activated.'),
                details: [
                    'session_id' => $sessionId,
                    'checkout_status' => $checkoutStatus,
                    'payment_status' => $paymentStatus,
                    'package_name' => $packageName,
                    'package_id' => $packageId,
                    'stripe_customer_id' => $customerId,
                    'payment_intent_id' => $paymentIntentId,
                    'payment_method_id' => $paymentMethodId,
                    'stripe_subscription_id' => $subscriptionId,
                    'reason' => 'package_addon_activation_failed',
                    'error' => (string) ($addonActivation['error'] ?? ''),
                ],
            );
        }

        // A confirmed payment is the only gate on this flow: the owner goes
        // straight into onboarding rather than waiting for an admin to approve.
        $user->update([
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'onboarding_checkout_completed_at' => now(),
            'approved_at' => $user->approved_at ?? now(),
            'stripe_setup_intent_id' => null,
            'stripe_payment_method_id' => $paymentMethodId,
            'is_active' => true,
        ]);

        try {
            $billingSync->syncToAdmin($gym->fresh());
        } catch (\Throwable) {
            // Non-fatal for the registration callback.
        }

        return redirect()->route('owner.onboarding.show')
            ->with('success', 'Payment confirmed. Set up your gym to start your '.self::ONBOARDING_TRIAL_DAYS.'-day trial.');
    }

    public function awaitingApproval(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        if (! $user || ! $user->isGymOwner()) {
            return redirect()->route('gym.login');
        }

        if (! $user->isPreOnboarding()) {
            return redirect()->route('dashboard');
        }

        return view('auth.register-awaiting-approval');
    }

    private function rememberRequestedPackage(Request $request): string
    {
        $packageKey = $this->requestedPackageKey($request);
        if ($packageKey !== '') {
            $request->session()->put('registration_wizard.package_id', $packageKey);

            return $packageKey;
        }

        return trim((string) $request->session()->get('registration_wizard.package_id', ''));
    }

    private function requestedPackageKey(Request $request): string
    {
        $package = $request->query('package', $request->input('package'));
        if (! is_scalar($package)) {
            return '';
        }

        $packageKey = trim((string) $package);
        if ($packageKey === '') {
            return '';
        }

        return mb_substr(preg_replace('/[^A-Za-z0-9_-]/', '', $packageKey) ?? '', 0, 80);
    }

    private function requestedPackageFromPackages(mixed $packages, string $packageKey): ?GymPackage
    {
        $packageKey = trim($packageKey);
        if ($packageKey === '') {
            return null;
        }

        $normalizedKey = Str::lower($packageKey);

        return collect($packages)->first(function ($package) use ($normalizedKey, $packageKey): bool {
            if (! $package instanceof GymPackage) {
                return false;
            }

            $id = trim((string) $package->id);
            $code = Str::lower(trim((string) ($package->code ?? '')));
            $nameSlug = Str::lower(Str::slug((string) ($package->name ?? '')));
            $codeSlug = Str::lower(Str::slug($code));

            return $id === $packageKey
                || ($code !== '' && $code === $normalizedKey)
                || ($codeSlug !== '' && $codeSlug === $normalizedKey)
                || ($nameSlug !== '' && $nameSlug === $normalizedKey);
        });
    }

    /**
     * @return array{addons: array<int, array{key: string, quantity: int}>, error: string|null}
     */
    private function selectedRegistrationAddons(
        Request $request,
        GymPackage $package,
        PackageAddonConfigService $packageAddonConfig,
        ?string $currency = null,
        string $billingPeriod = 'monthly',
    ): array {
        $requestedAddons = $request->input('addons', []);
        if (! is_array($requestedAddons) || $requestedAddons === []) {
            return ['addons' => [], 'error' => null];
        }

        $billingPeriod = PackageAddonConfigService::normalizePeriod($billingPeriod);

        $selected = [];
        foreach ($requestedAddons as $addonKey) {
            $addonKey = trim((string) $addonKey);
            if (! in_array($addonKey, self::REGISTRATION_ADDON_KEYS, true)) {
                continue;
            }

            if (! $this->registrationAddonAvailableForPackage($packageAddonConfig, $package, $addonKey)) {
                return [
                    'addons' => [],
                    'error' => 'The add-on "'.$this->registrationAddonLabel($addonKey).'" is not available on this package.',
                ];
            }

            // The add-on's Stripe price must match the signup's billing period:
            // a yearly subscription can only carry yearly add-on prices.
            if (trim($packageAddonConfig->configuredStripePriceId($addonKey, $currency, $billingPeriod)) === '') {
                return [
                    'addons' => [],
                    'error' => match (true) {
                        $currency !== null && ! $packageAddonConfig->hasPriceFor($addonKey, $currency)
                            => 'The add-on "'.$this->registrationAddonLabel($addonKey).'" is not available in '.$currency.' yet.',
                        $billingPeriod === 'yearly' && ! $packageAddonConfig->hasPriceFor($addonKey, $currency, 'yearly')
                            => 'The add-on "'.$this->registrationAddonLabel($addonKey).'" has no yearly price yet. '
                                .(strtolower(trim((string) $package->billing_period)) === 'yearly'
                                    ? 'It cannot be added to a package that is billed yearly.'
                                    : 'Switch to monthly billing to add it.'),
                        default => 'The add-on "'.$this->registrationAddonLabel($addonKey).'" cannot be bought yet. Please contact support.',
                    },
                ];
            }

            $selected[$addonKey] = [
                'key' => $addonKey,
                'quantity' => $this->registrationAddonQuantity($request, $addonKey),
            ];
        }

        return [
            'addons' => array_values($selected),
            'error' => null,
        ];
    }

    /**
     * The onboarding commitment fee in minor units for the billing currency.
     */
    private function onboardingInitialPaymentMinor(?string $currency): int
    {
        return OnboardingCommitmentFee::minor($currency);
    }

    private function registrationAddonAvailableForPackage(
        PackageAddonConfigService $packageAddonConfig,
        GymPackage $package,
        string $addonKey,
    ): bool {
        // The page only lists add-ons that are switched on in the catalogue,
        // so one that has been switched off is not sold from a stale page.
        if (! isset($packageAddonConfig->activeDefinitions()[$addonKey])) {
            return false;
        }

        return match ($addonKey) {
            PackageAddonConfigService::EXTRA_KIOSK => $packageAddonConfig->packageCanBuyExtraKiosk($package),
            PackageAddonConfigService::POS => $packageAddonConfig->packageCanBuyPos($package),
            PackageAddonConfigService::QR_ACCESS => $packageAddonConfig->packageCanBuyAccessMethod($package, 'qr'),
            PackageAddonConfigService::FINGERPRINT_ACCESS => $packageAddonConfig->packageCanBuyAccessMethod($package, 'fingerprint'),
            PackageAddonConfigService::RFID_ACCESS => $packageAddonConfig->packageCanBuyAccessMethod($package, 'rfid'),
            PackageAddonConfigService::BRANDED_APP => $packageAddonConfig->packageCanBuyBrandedApp($package),
            PackageAddonConfigService::TELEPHONE_APP => $packageAddonConfig->packageCanBuyBrandedApp($package),
            // Anything without its own rule above (the custom website) is
            // sold on the catalogue's eligibility rule.
            default => $packageAddonConfig->packageCanBuy($package, $addonKey),
        };
    }

    private function registrationAddonQuantity(Request $request, string $addonKey): int
    {
        if ($addonKey !== PackageAddonConfigService::EXTRA_KIOSK) {
            return 1;
        }

        return max(1, min(999, (int) $request->input("addon_quantities.{$addonKey}", 1)));
    }

    /**
     * The add-on's name as the catalogue has it, so an error names the add-on
     * the way the page did. The fixed names below only cover a catalogue row
     * that is missing or has no label.
     */
    private function registrationAddonLabel(string $addonKey): string
    {
        try {
            $label = trim((string) (app(PackageAddonConfigService::class)->definition($addonKey)['label'] ?? ''));
        } catch (\Throwable) {
            $label = '';
        }

        // normalizeDefinition() falls back to the key itself for a blank label.
        if ($label !== '' && $label !== $addonKey) {
            return $label;
        }

        return match ($addonKey) {
            PackageAddonConfigService::EXTRA_KIOSK => 'Additional Kiosks',
            PackageAddonConfigService::POS => 'POS Add-on',
            PackageAddonConfigService::CUSTOM_WEBSITE => 'Custom Website',
            PackageAddonConfigService::QR_ACCESS => 'QR Access',
            PackageAddonConfigService::FINGERPRINT_ACCESS => 'Fingerprint Access',
            PackageAddonConfigService::RFID_ACCESS => 'RFID Access',
            PackageAddonConfigService::BRANDED_APP => 'Custom App (Android + iOS + Web)',
            PackageAddonConfigService::TELEPHONE_APP => 'Telephone Management App',
            default => 'Selected add-on',
        };
    }

    /**
     * @return array<int, array{key: string, quantity: int}>
     */
    private function storedRegistrationAddons(mixed $storedAddons): array
    {
        if (! is_array($storedAddons)) {
            return [];
        }

        $selected = [];
        foreach ($storedAddons as $storedAddon) {
            $addonKey = is_array($storedAddon)
                ? trim((string) ($storedAddon['key'] ?? ''))
                : trim((string) $storedAddon);

            if (! in_array($addonKey, self::REGISTRATION_ADDON_KEYS, true)) {
                continue;
            }

            $quantity = is_array($storedAddon)
                ? (int) ($storedAddon['quantity'] ?? 1)
                : 1;

            $selected[$addonKey] = [
                'key' => $addonKey,
                'quantity' => $addonKey === PackageAddonConfigService::EXTRA_KIOSK
                    ? max(1, min(999, $quantity))
                    : 1,
            ];
        }

        return array_values($selected);
    }

    /**
     * Reads the "key:quantity,key:quantity" list a checkout carries (see
     * registrationAddonMetadata), through the same checks as stored choices.
     *
     * @return array<int, array{key: string, quantity: int}>
     */
    private function registrationAddonsFromMetadata(string $metadata): array
    {
        $addons = [];
        foreach (explode(',', $metadata) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }

            [$key, $quantity] = array_pad(explode(':', $entry, 2), 2, '1');
            $addons[] = ['key' => trim($key), 'quantity' => (int) $quantity];
        }

        return $this->storedRegistrationAddons($addons);
    }

    /**
     * @param  array<int, array{key: string, quantity: int}>  $selectedAddons
     */
    private function registrationAddonSelectionHash(array $selectedAddons): string
    {
        return hash('sha256', (string) json_encode($selectedAddons));
    }

    /**
     * @param  array<int, array{key: string, quantity: int}>  $selectedAddons
     */
    private function registrationAddonMetadata(array $selectedAddons): string
    {
        return implode(',', array_map(
            fn (array $addon): string => $addon['key'].':'.$addon['quantity'],
            $selectedAddons
        ));
    }

    /**
     * @return array{name: string, code: string, description: string, currency: string, price: string, billing_period: string}
     */
    private function registrationPackageSnapshot(GymPackage $package, ?string $currency = null): array
    {
        $pricing = $package->priceFor($currency);

        return [
            'name' => (string) ($package->name ?? ''),
            'code' => (string) ($package->code ?? ''),
            'description' => (string) ($package->description ?? ''),
            'currency' => $pricing['currency'],
            'price' => number_format($pricing['price'], 2, '.', ''),
            'billing_period' => (string) ($package->billing_period ?: 'monthly'),
        ];
    }

    /**
     * The invitation that let this signup through is spent once its gym
     * exists, so the link cannot open the wizard a second time.
     */
    private function markInvitationAccepted(Request $request, string $email, Gym $gym): void
    {
        $invitation = GymInvitation::usableFromSession($request);
        $request->session()->forget(GymInvitation::SESSION_KEY);

        if ($invitation && $invitation->matchesEmail($email)) {
            $invitation->forceFill([
                'accepted_at' => now(),
                'accepted_gym_id' => $gym->id,
            ])->save();
        }
    }

    private function gymOwnerExistsForEmail(string $email): bool
    {
        return User::query()
            ->where('role', 'gym_owner')
            ->where('email', $email)
            ->whereNull('deleted_at')
            ->exists();
    }

    /**
     * The owner this signup form already created: not yet paid, and the
     * password just typed matches. Anyone else on the email keeps the
     * "already registered" answer.
     */
    private function unpaidOwnerWithPassword(string $email, string $password): ?User
    {
        $owner = User::query()
            ->where('role', 'gym_owner')
            ->where('email', $email)
            ->whereNull('deleted_at')
            ->where('account_status', User::ACCOUNT_STATUS_PRE_ONBOARDING)
            ->whereNull('onboarding_checkout_completed_at')
            ->orderByDesc('id')
            ->first();

        if (! $owner instanceof User || ! Hash::check($password, (string) $owner->getAuthPassword())) {
            return null;
        }

        return $owner;
    }

    private function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private function otpCacheKey(string $email): string
    {
        return 'registration:gym_owner:otp:'.hash('sha256', $email);
    }

    private function otpCooldownKey(string $email, ?string $ip): string
    {
        return 'registration:gym_owner:otp:cooldown:'.hash('sha256', $email.'|'.($ip ?? 'unknown'));
    }

    private function otpWindowKey(string $email, ?string $ip): string
    {
        return 'registration:gym_owner:otp:window:'.hash('sha256', $email.'|'.($ip ?? 'unknown'));
    }

    private function otpIpWindowKey(?string $ip): string
    {
        return 'registration:gym_owner:otp:ip:'.hash('sha256', $ip ?? 'unknown');
    }

    private function otpEmailWindowKey(string $email): string
    {
        return 'registration:gym_owner:otp:email:'.hash('sha256', $email);
    }

    /**
     * @param  array<string, mixed>  $otpState
     */
    private function otpExpirySeconds(array $otpState): int
    {
        $expiresAt = (int) ($otpState['expires_at'] ?? now()->getTimestamp());

        return max(0, $expiresAt - now()->getTimestamp());
    }

    private function brandLogoUrl(Request $request): string
    {
        $logoPath = 'images/logo-black.png';
        $versionSuffix = '';
        $logoAbsolutePath = public_path($logoPath);

        if (is_file($logoAbsolutePath)) {
            $modifiedAt = @filemtime($logoAbsolutePath);
            if (is_int($modifiedAt) && $modifiedAt > 0) {
                $versionSuffix = '?v='.$modifiedAt;
            }
        }

        $host = rtrim((string) $request->getSchemeAndHttpHost(), '/');
        if ($host !== '') {
            return $host.'/'.ltrim($logoPath, '/').$versionSuffix;
        }

        return rtrim((string) config('app.url'), '/').'/'.ltrim($logoPath, '/').$versionSuffix;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function failRegistrationCallback(
        User $owner,
        string $message,
        array $details = [],
    ): RedirectResponse {
        \Log::warning('Registration checkout callback failed', array_merge($details, [
            'owner_user_id' => $owner->id,
            'gym_id' => $owner->gym_id,
            'user_message' => $message,
        ]));

        return redirect()->route('register.packages.show')
            ->with(LocalBillingSetupNotice::flashKey($message), $message);
    }

    private function jsonOrBackError(
        Request $request,
        string $message,
        int $status = 422,
        array $extra = [],
    ): JsonResponse|RedirectResponse {
        if ($request->expectsJson()) {
            return response()->json(array_merge([
                'success' => false,
                'message' => $message,
            ], $extra), $status);
        }

        return back()->withErrors(['email' => $message]);
    }

    private function jsonOrBackSuccess(Request $request, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
            ]);
        }

        return back()->with('status', $message);
    }

    private function resolveRegistrationPackageForSubscription(
        GymPackageCatalogService $packageCatalog,
        int $packageId,
    ): ?GymPackage {
        if ($packageId <= 0) {
            return null;
        }

        try {
            $package = $packageCatalog->findPublicPackageById($packageId);
            if ($package instanceof GymPackage) {
                return $package;
            }
        } catch (\Throwable $e) {
            \Log::warning('Unable to resolve registration package from catalog during checkout callback', [
                'package_id' => $packageId,
                'message' => $e->getMessage(),
            ]);
        }

        return GymPackage::query()->find($packageId);
    }

    private function ensureLocalPackageSnapshot(GymPackage $package): GymPackage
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

    /**
     * @return array{success: bool, message?: string, error?: string, subscription_id?: string, subscription_status?: string, trial_ends_at?: Carbon}
     */
    private function ensureRegistrationStripeSubscription(
        Gym $gym,
        GymPackage $package,
        string $stripeCustomerId,
        string $stripePaymentMethodId,
        array $selectedAddons = [],
        ?PackageAddonConfigService $packageAddonConfig = null,
        ?string $currency = null,
        string $billingPeriod = 'monthly',
    ): array {
        $existingSubscriptionId = trim((string) ($gym->stripe_subscription_id ?? ''));
        if ($existingSubscriptionId !== '') {
            return [
                'success' => true,
                'subscription_id' => $existingSubscriptionId,
                'subscription_status' => (string) ($gym->subscription_status ?: User::ACCOUNT_STATUS_ACTIVE_TRIAL),
                'trial_ends_at' => $gym->subscription_ends_at instanceof Carbon
                    ? $gym->subscription_ends_at->copy()
                    : ($gym->trial_ends_at instanceof Carbon ? $gym->trial_ends_at->copy() : now()->addDays(self::ONBOARDING_TRIAL_DAYS)),
            ];
        }

        $packagePricing = $package->priceForPeriod($currency, $billingPeriod);
        if ($packagePricing === null) {
            return [
                'success' => false,
                'message' => 'Selected package does not have an annual price configured.',
            ];
        }
        $currency = $packagePricing['currency'];
        $stripePriceId = $packagePricing['stripe_price_id'];
        if ($stripePriceId === '') {
            return [
                'success' => false,
                'message' => 'Selected package is missing Stripe recurring price configuration.',
            ];
        }

        $subscriptionItems = [[
            'price' => $stripePriceId,
        ]];

        foreach ($selectedAddons as $addon) {
            $addonKey = (string) ($addon['key'] ?? '');
            $addonPriceId = trim((string) ($packageAddonConfig?->configuredStripePriceId($addonKey, $currency, $billingPeriod) ?? ''));
            if ($addonPriceId === '') {
                return [
                    'success' => false,
                    'message' => $this->registrationAddonLabel($addonKey).' is missing its Stripe price configuration.',
                ];
            }

            $subscriptionItems[] = [
                'price' => $addonPriceId,
                'quantity' => max(1, (int) ($addon['quantity'] ?? 1)),
                'metadata' => [
                    'gym_id' => (string) $gym->id,
                    'addon' => $addonKey,
                ],
            ];
        }

        try {
            $subscription = StripeSubscription::create([
                'customer' => $stripeCustomerId,
                'default_payment_method' => $stripePaymentMethodId,
                'items' => $subscriptionItems,
                'trial_period_days' => self::ONBOARDING_TRIAL_DAYS,
                'metadata' => [
                    'flow' => 'gym_owner_registration',
                    'gym_id' => (string) $gym->id,
                    // The same on every node, so Stripe's webhook finds this gym after a move.
                    'gym_uuid' => (string) $gym->uuid,
                    'package_id' => (string) $package->id,
                ],
            ]);
        } catch (\Throwable $e) {
            \Log::error('Failed to create recurring Stripe subscription during registration checkout callback', [
                'gym_id' => $gym->id,
                'customer_id' => $stripeCustomerId,
                'payment_method_id' => $stripePaymentMethodId,
                'price_id' => $stripePriceId,
                'currency' => $currency,
                'message' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'We could not prepare recurring billing at this time. Please retry in a moment.',
                'error' => $e->getMessage(),
            ];
        }

        $trialEndsAt = StripeSubscriptionPeriod::currentPeriodEndsAt($subscription)
            ?? now()->addDays(self::ONBOARDING_TRIAL_DAYS);

        return [
            'success' => true,
            'subscription_id' => (string) ($subscription->id ?? ''),
            'subscription_status' => $this->mapRegistrationSubscriptionStatus((string) ($subscription->status ?? 'trialing')),
            'trial_ends_at' => $trialEndsAt,
            'embedded_addons' => $selectedAddons !== [],
            'subscription_addon_items' => $this->subscriptionAddonItemIdsByKey($subscription, $selectedAddons, $packageAddonConfig, $currency, $billingPeriod),
        ];
    }

    /**
     * @param  array<int, array{key: string, quantity: int}>  $selectedAddons
     * @return array<string, string>
     */
    private function subscriptionAddonItemIdsByKey(
        object $subscription,
        array $selectedAddons,
        ?PackageAddonConfigService $packageAddonConfig,
        ?string $currency = null,
        string $billingPeriod = 'monthly',
    ): array {
        if ($selectedAddons === []) {
            return [];
        }

        $selectedKeys = collect($selectedAddons)
            ->mapWithKeys(fn (array $addon): array => [(string) $addon['key'] => true])
            ->all();
        $priceIdsByKey = collect($selectedAddons)
            ->mapWithKeys(fn (array $addon): array => [
                (string) $addon['key'] => trim((string) ($packageAddonConfig?->configuredStripePriceId((string) $addon['key'], $currency, $billingPeriod) ?? '')),
            ])
            ->filter()
            ->all();
        $itemIds = [];

        foreach ((array) data_get($subscription, 'items.data', []) as $item) {
            $itemId = trim((string) data_get($item, 'id', ''));
            if ($itemId === '') {
                continue;
            }

            $itemAddon = trim((string) data_get($item, 'metadata.addon', ''));
            if ($itemAddon !== '' && isset($selectedKeys[$itemAddon])) {
                $itemIds[$itemAddon] = $itemId;
                continue;
            }

            $itemPriceId = trim((string) data_get($item, 'price.id', data_get($item, 'price', '')));
            foreach ($priceIdsByKey as $addonKey => $priceId) {
                if ($itemPriceId === $priceId) {
                    $itemIds[(string) $addonKey] = $itemId;
                    break;
                }
            }
        }

        return $itemIds;
    }

    private function prepareStripePaymentMethodForSubscription(string $stripeCustomerId, string $stripePaymentMethodId): void
    {
        $paymentMethod = StripePaymentMethod::retrieve($stripePaymentMethodId);
        $attachedCustomerId = $this->stripeObjectId(data_get($paymentMethod, 'customer'));

        if ($attachedCustomerId === '') {
            $paymentMethod = $paymentMethod->attach([
                'customer' => $stripeCustomerId,
            ]);

            $attachedCustomerId = $this->stripeObjectId(data_get($paymentMethod, 'customer'));
        }

        if ($attachedCustomerId !== '' && $attachedCustomerId !== $stripeCustomerId) {
            throw new \RuntimeException('Stored Stripe payment method belongs to a different customer.');
        }

        StripeCustomer::update($stripeCustomerId, [
            'invoice_settings' => [
                'default_payment_method' => $stripePaymentMethodId,
            ],
        ]);
    }

    private function stripeObjectId(mixed $value): string
    {
        if (is_object($value)) {
            return trim((string) ($value->id ?? ''));
        }

        return trim((string) $value);
    }

    private function mapRegistrationSubscriptionStatus(string $stripeStatus): string
    {
        return match ($stripeStatus) {
            'active' => 'active',
            'past_due' => 'past_due',
            default => User::ACCOUNT_STATUS_ACTIVE_TRIAL,
        };
    }

    /**
     * @param  array<int, array{key: string, quantity: int}>  $selectedAddons
     * @return array{success: bool, message?: string, error?: string}
     */
    private function activateRegistrationPackageAddons(
        Gym $gym,
        array $selectedAddons,
        PackageAddonBillingService $packageAddonBilling,
        bool $activateLocallyOnly = false,
        array $subscriptionItemIdsByKey = [],
    ): array {
        if ($selectedAddons === []) {
            return ['success' => true];
        }

        try {
            foreach ($selectedAddons as $addon) {
                if ($activateLocallyOnly) {
                    $packageAddonBilling->activateLocalSignupSelection(
                        $gym,
                        (string) $addon['key'],
                        (int) $addon['quantity'],
                        (string) ($subscriptionItemIdsByKey[(string) $addon['key']] ?? ''),
                    );
                } else {
                    $packageAddonBilling->enable(
                        $gym,
                        (string) $addon['key'],
                        (int) $addon['quantity'],
                    );
                }
            }
        } catch (\Throwable $e) {
            \Log::error('Failed to activate registration package add-ons during checkout callback', [
                'gym_id' => $gym->id,
                'message' => $e->getMessage(),
            ]);

            $message = 'Selected add-ons could not be activated. Please check the add-on Stripe price configuration and retry.';
            $this->persistRegistrationPackageAddonStatus($gym, 'failed', $message);

            return [
                'success' => false,
                'message' => $message,
                'error' => $e->getMessage(),
            ];
        }

        $this->persistRegistrationPackageAddonStatus($gym, 'active');

        return ['success' => true];
    }

    private function persistRegistrationPackageAddonStatus(Gym $gym, string $status, ?string $message = null): void
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'onboarding.package_addons.status', $status);
        data_set($settings, 'onboarding.package_addons.updated_at', now()->toIso8601String());

        if ($message === null) {
            data_forget($settings, 'onboarding.package_addons.message');
            data_set($settings, 'onboarding.package_addons.activated_at', now()->toIso8601String());
        } else {
            data_set($settings, 'onboarding.package_addons.message', $message);
        }

        $gym->forceFill(['settings' => $settings])->save();
    }

    /**
     * The newest signup checkout this owner paid for this gym. Every signup
     * checkout is made on the gym's own Stripe customer, so its completed
     * sessions are the full list, even ones the gym settings no longer name.
     *
     * @return array{id: string, currency: string}|array{}|null the paid session and the currency its fee was taken in, [] when none was paid, null when Stripe could not be asked
     */
    private function paidRegistrationCheckoutSession(Gym $gym, User $owner, string $customerId): ?array
    {
        if (trim($customerId) === '') {
            return [];
        }

        try {
            // The charge comes with each session so a refund can be seen
            // (see registrationCheckoutRefunded) without asking per session.
            $sessions = StripeCheckoutSession::all([
                'customer' => $customerId,
                'status' => 'complete',
                'limit' => 20,
                'expand' => ['data.payment_intent.latest_charge'],
            ]);
        } catch (\Throwable $e) {
            \Log::warning('Unable to look for an earlier paid onboarding checkout', [
                'gym_id' => $gym->id,
                'user_id' => $owner->id,
                'customer_id' => $customerId,
                'message' => $e->getMessage(),
            ]);

            return null;
        }

        foreach ((array) data_get($sessions, 'data', []) as $session) {
            // The return page refuses a session made for another owner, so
            // only this owner's are worth sending them back to.
            if ((string) data_get($session, 'payment_status', '') === 'paid'
                && (string) data_get($session, 'metadata.flow', '') === 'gym_owner_registration'
                && (string) data_get($session, 'metadata.gym_id', '') === (string) $gym->id
                && (string) data_get($session, 'metadata.user_id', '') === (string) $owner->id) {
                $sessionId = trim((string) data_get($session, 'id', ''));
                if ($sessionId === '') {
                    continue;
                }

                // A refunded fee was given back, so that checkout no longer
                // pays for the signup and the owner pays in a new one. The
                // return page refuses it too, so sending them there would
                // only bounce them back here.
                if ($this->registrationCheckoutRefunded($session)) {
                    continue;
                }

                return [
                    'id' => $sessionId,
                    'currency' => $this->registrationCheckoutCurrency($session),
                ];
            }
        }

        return [];
    }

    /**
     * Stripe keeps a checkout's payment_status at "paid" after a refund. Only
     * a full refund counts: a partly refunded fee was still paid.
     */
    private function registrationCheckoutRefunded(mixed $session): bool
    {
        return data_get($session, 'payment_intent.latest_charge.refunded') === true;
    }

    /**
     * The currency a signup checkout's fee was taken in. A checkout from
     * before it was stored on them counts as the default currency, as the
     * return page has always read it. The packages page and the return page
     * must read it the same way, or a choice made after paying is saved by
     * one and refused by the other.
     */
    private function registrationCheckoutCurrency(mixed $session): string
    {
        $currency = trim((string) data_get($session, 'metadata.package_currency', ''));
        if ($currency === '') {
            return PlatformCurrency::DEFAULT;
        }

        return PlatformCurrency::normalize($currency, null) ?? strtoupper($currency);
    }

    private function getOrCreateStripeCustomer(Gym $gym, User $owner): string
    {
        if (is_string($gym->stripe_customer_id) && trim($gym->stripe_customer_id) !== '') {
            return (string) $gym->stripe_customer_id;
        }

        $customer = StripeCustomer::create([
            'email' => $owner->email,
            'name' => $gym->name ?: $owner->full_name,
            'metadata' => [
                'gym_id' => (string) $gym->id,
                'owner_user_id' => (string) $owner->id,
            ],
        ]);

        $gym->update([
            'stripe_customer_id' => (string) $customer->id,
        ]);

        return (string) $customer->id;
    }

    private function buildAbsoluteUrl(Request $request, string $url): string
    {
        if (Str::startsWith($url, ['https://', 'http://'])) {
            return $url;
        }

        return rtrim((string) $request->getSchemeAndHttpHost(), '/').'/'.ltrim($url, '/');
    }
}
