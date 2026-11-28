<?php

namespace App\Providers;

use App\Mail\Transport\ClusterRelayTransport;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\Channels\BrandedMailChannel;
use App\Services\BillingCurrencyResolver;
use App\Services\GoCardlessService;
use App\Services\PackageAddonConfigService;
use App\Services\ServerConnector;
use App\Services\TenantContext;
use App\Services\TideService;
use App\Support\Billing\PlatformCurrency;
use App\Support\ContactFormThrottle;
use App\Support\CspNonce;
use App\Support\DateSafeValidator;
use App\Support\GoogleAnalyticsTag;
use App\Support\TenantHostContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Factory as ValidationFactory;

/**
 * AppServiceProvider
 *
 * Integrates TenantServiceProvider functionality for multi-tenant gym management.
 * Handles service bindings, tenant context management, and application configuration.
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(MailChannel::class, BrandedMailChannel::class);
        $this->app->scoped(CspNonce::class, static fn (): CspNonce => new CspNonce);
        $this->app->scoped(GoogleAnalyticsTag::class, static fn (): GoogleAnalyticsTag => new GoogleAnalyticsTag);

        $this->registerPaymentServices();
        $this->registerTenantServices();
    }

    /**
     * Register payment service providers.
     */
    protected function registerPaymentServices(): void
    {
        // Always bind the service; it self-detects whether the SDK/config is available.
        // Returning null breaks places that type-hint GoCardlessService (e.g. jobs/tests).
        $this->app->singleton(GoCardlessService::class, function () {
            return new GoCardlessService;
        });

        // Bind TideService - always return instance but it handles unconfigured state gracefully
        $this->app->bind(TideService::class, function ($app) {
            return new TideService;
        });

        $this->app->scoped(PackageAddonConfigService::class, function ($app) {
            return new PackageAddonConfigService(
                serverConnector: $app->make(ServerConnector::class),
            );
        });
    }

    /**
     * Register tenant-related services (TenantServiceProvider functionality).
     *
     * This replaces the need for a dedicated TenantServiceProvider by integrating
     * all tenant context management directly into AppServiceProvider.
     */
    protected function registerTenantServices(): void
    {
        // Bind a singleton for the current gym model (not just ID)
        $this->app->scoped('current_gym_model', function ($app) {
            $gymId = $app->has('current_gym') ? $app->make('current_gym') : null;

            if ($gymId === null) {
                $hostContext = $app->bound(TenantHostContext::class)
                    ? $app->make(TenantHostContext::class)
                    : null;

                if ($hostContext instanceof TenantHostContext && $hostContext->gym instanceof Gym) {
                    return $hostContext->gym;
                }

                // Try to get from authenticated user
                $user = Auth::user();
                if ($user && isset($user->gym_id)) {
                    $gymId = $user->gym_id;
                }
            }

            return $gymId ? Gym::find($gymId) : null;
        });

        // Helper binding to check if tenant context is available
        $this->app->bind('has_tenant_context', function ($app) {
            if ($app->bound(TenantHostContext::class)) {
                $hostContext = $app->make(TenantHostContext::class);
                if ($hostContext instanceof TenantHostContext && $hostContext->gym instanceof Gym) {
                    return true;
                }
            }

            return $app->has('current_gym') || (Auth::check() && Auth::user()->gym_id);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Blade::directive('cspNonce', static fn (): string => '<?php echo \'nonce="\'.e(app(\\App\\Support\\CspNonce::class)->value()).\'"\'; ?>'
        );

        $this->bootClusterMailRelayTransport();
        $this->bootClusterMailRelayDefault();
        $this->bootDatabaseSettings();
        $this->bootLocalizationRuntime();
        $this->bootContactRateLimiter();
        $this->bootBrowserApiRateLimiter();
        $this->bootReachTestSendRateLimiter();
        $this->bootTenantContextForQueues();
        $this->bootTrialOfferViewData();
        $this->bootClusterUserSyncObserver();
        $this->bootSecurityRuntime();
        $this->bootDateSafeValidator();
    }

    /**
     * Build every validator as DateSafeValidator, so a before/after date rule
     * refuses a value Carbon cannot read instead of answering 500.
     */
    protected function bootDateSafeValidator(): void
    {
        $this->callAfterResolving('validator', static function (ValidationFactory $factory): void {
            $factory->resolver(static fn ($translator, array $data, array $rules, array $messages, array $attributes): DateSafeValidator => new DateSafeValidator($translator, $data, $rules, $messages, $attributes));
        });
    }

    /**
     * Wire the runtime security controls managed from Software Admin →
     * System Settings → Security. Reads are wrapped so a missing settings
     * table (fresh install, mid-migration) falls back to current behaviour.
     */
    protected function bootSecurityRuntime(): void
    {
        // Password policy applies wherever Password::defaults() is used
        // (registration, resets, profile password changes).
        \Illuminate\Validation\Rules\Password::defaults(function () {
            try {
                $rule = \Illuminate\Validation\Rules\Password::min(
                    max(8, (int) Setting::get('security.password.min_length', 8))
                );

                $requireUpper = filter_var(Setting::get('security.password.require_uppercase', false), FILTER_VALIDATE_BOOLEAN);
                $requireLower = filter_var(Setting::get('security.password.require_lowercase', false), FILTER_VALIDATE_BOOLEAN);
                if ($requireUpper && $requireLower) {
                    $rule = $rule->mixedCase();
                } elseif ($requireUpper) {
                    $rule = $rule->rules(['regex:/[A-Z]/']);
                } elseif ($requireLower) {
                    $rule = $rule->rules(['regex:/[a-z]/']);
                }

                if (filter_var(Setting::get('security.password.require_numbers', false), FILTER_VALIDATE_BOOLEAN)) {
                    $rule = $rule->numbers();
                }

                if (filter_var(Setting::get('security.password.require_symbols', false), FILTER_VALIDATE_BOOLEAN)) {
                    $rule = $rule->symbols();
                }

                if (filter_var(Setting::get('security.password.uncompromised', false), FILTER_VALIDATE_BOOLEAN)) {
                    $rule = $rule->uncompromised();
                }

                return $rule;
            } catch (\Throwable) {
                return \Illuminate\Validation\Rules\Password::min(8);
            }
        });

        // Idle session timeout (minutes). The default must match the one the
        // settings page uses — Setting::get() caches the default under the
        // key, so a mismatched default here would poison later reads.
        try {
            if (Schema::hasTable('settings')) {
                $idleTimeout = (int) Setting::get(
                    'security.session.idle_timeout_minutes',
                    (int) config('session.lifetime', 120)
                );
                if ($idleTimeout >= 5 && $idleTimeout <= 10080) {
                    Config::set('session.lifetime', $idleTimeout);
                }
            }
        } catch (\Throwable) {
            // Keep the environment-configured lifetime.
        }

        // Force-password-reset-on-first-login for newly created staff and
        // admin accounts (members keep their kiosk/portal flows untouched).
        User::creating(function (User $user): void {
            try {
                if (! filter_var(Setting::get('security.password.force_reset_on_first_login', false), FILTER_VALIDATE_BOOLEAN)) {
                    return;
                }

                if ($user->role === User::ROLE_MEMBER || $user->isDirty('must_change_password')) {
                    return;
                }

                $user->must_change_password = true;
            } catch (\Throwable) {
                // Never block user creation on a settings failure.
            }
        });

        // Opt-in security alert when a user's role changes.
        User::updated(function (User $user): void {
            try {
                if (! $user->wasChanged('role')) {
                    return;
                }

                app(\App\Services\SecurityAlertService::class)->dispatchRoleChange(
                    'User role changed: '.$user->email,
                    [
                        'user' => (string) $user->email,
                        'previous_role' => (string) $user->getOriginal('role'),
                        'new_role' => (string) $user->role,
                        'changed_by' => (string) (Auth::user()?->email ?? 'system'),
                    ]
                );
            } catch (\Throwable) {
                // Alerts must never block the role change itself.
            }
        });
    }

    /**
     * Register custom cluster relay mail transport.
     */
    protected function bootClusterMailRelayTransport(): void
    {
        Mail::extend('cluster_relay', function (array $config = []) {
            $timeout = (int) ($config['timeout'] ?? 60);

            return new ClusterRelayTransport(
                serverConnector: app(ServerConnector::class),
                timeoutSeconds: max(5, $timeout),
            );
        });
    }

    /**
     * Force all email delivery on client nodes through the admin relay transport.
     */
    protected function bootClusterMailRelayDefault(): void
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return;
        }

        if (! array_key_exists('cluster_relay', (array) config('mail.mailers', []))) {
            return;
        }

        Config::set('mail.default', 'cluster_relay');
        Config::set('mail.driver', null);
    }

    /**
     * Register contact form rate limiting to reduce bot spam.
     */
    protected function bootContactRateLimiter(): void
    {
        RateLimiter::for('contact-form', function (Request $request) {
            // This runs before validation, so the email may not be a string.
            $email = $request->input('email');
            $email = is_string($email) ? strtolower(trim($email)) : '';

            $respond = function (Request $request, array $headers) {
                // Throttling can run before SetRequestLocale, so resolve this
                // request explicitly rather than using the application default.
                $localeResolver = app(\App\Services\LocaleResolver::class);
                // The unprefixed gym website form has no locale in its URL, so
                // use the page it was sent from before the usual guess.
                $locale = ContactFormThrottle::pageLocale($request) ?? $localeResolver->resolve($request);
                $copy = (array) __('contact-page.text', [], $locale);
                $source = 'Too many messages. Please wait a few minutes and try again.';
                $message = $copy[$source] ?? $source;

                // The contact form posts with fetch, so it needs a JSON body
                // it can read rather than a redirect it cannot.
                if ($request->expectsJson()) {
                    return response()->json(['message' => $message], 429, $headers);
                }

                return redirect()
                    ->route('contact.localized', ['locale' => $localeResolver->toUrlSegment($locale)])
                    ->with('error', $message)
                    ->withHeaders($headers);
            };

            // Each accepted submission sends an acknowledgement to whatever
            // address was typed in. The per-minute bucket includes the email
            // so one person resending is told to slow down, but that key is
            // request-body data and a script can rotate it, so the hourly
            // floor is keyed on the IP alone. Both count only accepted
            // messages (ContactFormThrottle): a submission refused for a
            // missing field or a failed security check sent nothing, and the
            // sender has to be able to fix it and send again at once. The
            // third limit counts every attempt, so a script hammering the form
            // with bad data is still stopped. Each limit is namespaced:
            // Laravel hashes the limiter name plus the key, so two limits
            // sharing a key would count every request twice.
            $accepted = static fn (): bool => ContactFormThrottle::wasAccepted($request);

            return [
                Limit::perMinute(1)
                    ->by('contact:submit:'.($email !== '' ? $email.'|'.$request->ip() : $request->ip()))
                    ->after($accepted)
                    ->response($respond),
                Limit::perHour(10)
                    ->by('contact:ip:'.$request->ip())
                    ->after($accepted)
                    ->response($respond),
                Limit::perMinute(10)
                    ->by('contact:attempt:'.$request->ip())
                    ->response($respond),
            ];
        });

        // The homepage "Notify me when registration is open" form. Sending the
        // same address again opens nothing new, so three a minute lets someone
        // fix a rejected name and resend. Each new address does get an
        // acknowledgement email, so the hourly floor is keyed on the IP alone,
        // as above. The form posts with fetch, so both limits answer in JSON.
        RateLimiter::for('registration-waitlist', function (Request $request) {
            $email = $request->input('email');
            $email = is_string($email) ? strtolower(trim($email)) : '';
            $respond = static fn (string $message) => static fn (Request $request, array $headers) => response()->json(['message' => $message], 429, $headers);

            return [
                Limit::perMinute(3)
                    ->by('waitlist:submit:'.($email !== '' ? $email.'|'.$request->ip() : $request->ip()))
                    ->response($respond('Too many attempts. Please wait a minute and try again.')),
                Limit::perHour(10)
                    ->by('waitlist:ip:'.$request->ip())
                    ->response($respond('Too many attempts from this connection. Please try again later.')),
            ];
        });
    }

    private function bootBrowserApiRateLimiter(): void
    {
        RateLimiter::for('browser-api', function (Request $request) {
            $identity = $request->user()?->getAuthIdentifier();
            $key = $identity !== null ? 'user:'.$identity : 'ip:'.$request->ip();

            // Managed from Software Admin → System Settings → Security.
            try {
                if (! filter_var(Setting::get('security.api.rate_limit_enabled', true), FILTER_VALIDATE_BOOLEAN)) {
                    return Limit::none();
                }

                $perMinute = (int) Setting::get('security.api.rate_limit_per_minute', 120);

                return Limit::perMinute(max(10, min(1000, $perMinute)))->by($key);
            } catch (\Throwable) {
                return Limit::perMinute(120)->by($key);
            }
        });
    }

    /**
     * A Reach template test send goes out at once to whatever address is
     * typed in. Cap it per gym so an owner's session cannot be scripted into
     * mailing strangers. Each limit is namespaced, as for the contact form.
     */
    private function bootReachTestSendRateLimiter(): void
    {
        RateLimiter::for('reach-test-send', function (Request $request) {
            $user = $request->user();
            $key = $user?->gym_id !== null
                ? 'gym:'.$user->gym_id
                : ($user !== null ? 'user:'.$user->getAuthIdentifier() : 'ip:'.$request->ip());

            $respond = static fn (string $message) => static function (Request $request, array $headers) use ($message) {
                // The editor posts in the background and reads a JSON message;
                // the plain form route goes back to the template page.
                if ($request->expectsJson()) {
                    return response()->json(['message' => $message], 429, $headers);
                }

                return redirect()
                    ->route('reach.templates.edit', $request->route('template'))
                    ->with('error', $message)
                    ->withHeaders($headers);
            };

            return [
                Limit::perMinute(10)
                    ->by('reach-test:minute:'.$key)
                    ->response($respond('Too many test emails. Wait a minute and try again.')),
                Limit::perHour(60)
                    ->by('reach-test:hour:'.$key)
                    ->response($respond('Too many test emails in the last hour. Try again later.')),
            ];
        });
    }

    /**
     * Provide trial offer pricing to public-facing views without hardcoding amounts.
     *
     * The trial package is identified by code=trial in gym_packages.
     */
    protected function bootTrialOfferViewData(): void
    {
        View::composer([
            'welcome',
            'plans',
            'marketing.features',
            'marketing.features.membership-management-software',
            'marketing.features.cloud-access-control',
            'auth.*',
            'settings.billing',
        ], function ($view) {
            $trialPackage = null;
            $trialPriceLabel = null;
            $publicPackages = collect();
            $pricingCurrency = PlatformCurrency::DEFAULT;

            try {
                if (Schema::hasTable('gym_packages')) {
                    $publicPackages = GymPackage::query()
                        ->active()
                        ->where('is_public', true)
                        ->orderBy('display_order')
                        ->orderBy('name')
                        ->get();

                    $trialPackage = $publicPackages->first(
                        fn (GymPackage $package): bool => strtolower((string) $package->code) === 'trial'
                    );

                    // Public pages price packages and add-ons in the visitor's
                    // platform currency: USD for America, GBP for Britain, EUR
                    // for Europe (see PlatformCurrency::forCountry).
                    $pricingCurrency = app(BillingCurrencyResolver::class)->resolveForCatalogue(
                        request(),
                        auth()->user()?->gym,
                        $publicPackages->reject(
                            fn (GymPackage $package): bool => strtolower((string) $package->code) === 'trial'
                        ),
                    );

                    if ($trialPackage) {
                        $trialPricing = $trialPackage->priceFor($pricingCurrency);
                        $trialPriceLabel = PlatformCurrency::format($trialPricing['price'], $trialPricing['currency']);
                    }
                }
            } catch (\Throwable) {
                // If DB is unavailable/migrating, fall back to nulls.
                $trialPackage = null;
                $trialPriceLabel = null;
                $publicPackages = collect();
                $pricingCurrency = PlatformCurrency::DEFAULT;
            }

            $view->with('trialPackage', $trialPackage);
            $view->with('trialPriceLabel', $trialPriceLabel);
            $view->with('pricingCurrency', $pricingCurrency);
            $view->with('pricingCurrencySymbol', PlatformCurrency::symbol($pricingCurrency));
            $view->with('pricingCurrencyOptions', PlatformCurrency::options());

            if (in_array($view->getName(), ['welcome', 'plans'], true)
                && ! array_key_exists('publicMarketingPackages', $view->getData())) {
                $view->with('publicMarketingPackages', $publicPackages);
            }
        });
    }

    /**
     * Apply the locale registry managed from Software Admin → System
     * Settings → Localization to the runtime localization config, so the
     * language switcher, locale resolver and profile selectors all react
     * to added, deactivated and default languages.
     */
    protected function bootLocalizationRuntime(): void
    {
        try {
            if (! app()->hasBeenBootstrapped() || ! \Schema::hasTable('settings')) {
                return;
            }

            $base = array_values(array_map('strval', (array) config('localization.supported_locales', ['en'])));
            Config::set('localization.builtin_locales', $base);

            $labels = (array) config('localization.locale_labels', []);
            $flags = (array) config('localization.locale_flags', []);

            $extra = Setting::get('localization.extra_locales', []);
            $extra = is_array($extra) ? $extra : [];
            foreach ($extra as $code => $meta) {
                $code = (string) $code;
                if ($code === '' || ! is_array($meta)) {
                    continue;
                }

                if (! in_array($code, $base, true)) {
                    $base[] = $code;
                }
                $labels[$code] = (string) ($meta['label'] ?? $code);
                $flags[$code] = (string) ($meta['flag'] ?? '🏳️');
            }

            $default = trim((string) (Setting::get('localization.default_locale', '') ?? ''));
            if ($default === '' || ! in_array($default, $base, true)) {
                $default = (string) config('localization.fallback_locale', 'en');
            }

            $disabled = Setting::get('localization.disabled_locales', []);
            $disabled = is_array($disabled) ? array_map('strval', $disabled) : [];
            $active = array_values(array_filter(
                $base,
                fn (string $code): bool => $code === 'en' || $code === $default || ! in_array($code, $disabled, true)
            ));

            Config::set('localization.supported_locales', $active);
            Config::set('localization.locale_labels', $labels);
            Config::set('localization.locale_flags', $flags);
            Config::set('localization.fallback_locale', $default);
        } catch (\Throwable) {
            // Settings unavailable (fresh install, mid-migration) — keep the
            // static config/localization.php values.
        }
    }

    /**
     * Override config values with database settings if they exist.
     */
    protected function bootDatabaseSettings(): void
    {
        try {
            if (app()->hasBeenBootstrapped() && \Schema::hasTable('settings')) {
                if ($appName = Setting::get('app_name')) {
                    Config::set('app.name', $appName);
                }

                if ($mailFrom = Setting::get('mail_from_address')) {
                    Config::set('mail.from.address', $mailFrom);
                }

                if ($mailFromName = Setting::get('mail_from_name')) {
                    Config::set('mail.from.name', $mailFromName);
                }

                // Global reply-to and bounce (return-path) addresses, managed
                // from System Settings → Email. The mail manager applies
                // mail.reply_to / mail.return_path to every outgoing message.
                $replyTo = $this->settingString('mail.reply_to.address');
                if ($replyTo !== '') {
                    Config::set('mail.reply_to', ['address' => $replyTo, 'name' => null]);
                }

                $returnPath = $this->settingString('mail.return_path.address');
                if ($returnPath !== '' && $this->settingBool('mail.return_path.enabled')) {
                    Config::set('mail.return_path', ['address' => $returnPath, 'name' => null]);
                }

                Config::set('services.stripe.billing_enabled', $this->settingBool(
                    'services.stripe.billing_enabled',
                    (bool) config('services.stripe.billing_enabled', false)
                ));
                Config::set('services.stripe.key', $this->settingString(
                    'services.stripe.key',
                    (string) config('services.stripe.key', '')
                ));
                Config::set('services.stripe.secret', $this->settingString(
                    'services.stripe.secret',
                    (string) config('services.stripe.secret', '')
                ));
                Config::set('services.stripe.webhook_secret', $this->settingString(
                    'services.stripe.webhook_secret',
                    (string) config('services.stripe.webhook_secret', '')
                ));
                Config::set('services.twilio.account_sid', $this->settingString(
                    'services.twilio.account_sid',
                    (string) config('services.twilio.account_sid', '')
                ));
                Config::set('services.twilio.auth_token', $this->settingString(
                    'services.twilio.auth_token',
                    (string) config('services.twilio.auth_token', '')
                ));
                Config::set('services.twilio.webhook_base_url', $this->settingString(
                    'services.twilio.webhook_base_url',
                    (string) config('services.twilio.webhook_base_url', '')
                ));
                Config::set('services.twilio.platform_sender', $this->settingString(
                    'services.twilio.platform_sender',
                    (string) config('services.twilio.platform_sender', '')
                ));
                Config::set('services.twilio.platform_messaging_service_sid', $this->settingString(
                    'services.twilio.platform_messaging_service_sid',
                    (string) config('services.twilio.platform_messaging_service_sid', '')
                ));

                Config::set('mail.mailers.mailcow.host', $this->settingString(
                    'mail.mailers.mailcow.host',
                    (string) config('mail.mailers.mailcow.host', '')
                ));
                Config::set('mail.mailers.mailcow.port', $this->settingInt(
                    'mail.mailers.mailcow.port',
                    (int) config('mail.mailers.mailcow.port', 587)
                ));
                Config::set('mail.mailers.mailcow.username', $this->settingString(
                    'mail.mailers.mailcow.username',
                    (string) config('mail.mailers.mailcow.username', '')
                ));
                Config::set('mail.mailers.mailcow.password', $this->settingString(
                    'mail.mailers.mailcow.password',
                    (string) config('mail.mailers.mailcow.password', '')
                ));
                Config::set('mail.mailers.mailcow.scheme', $this->settingString(
                    'mail.mailers.mailcow.scheme',
                    (string) config('mail.mailers.mailcow.scheme', 'smtp')
                ));
                Config::set('mail.mailers.mailcow.timeout', $this->settingInt(
                    'mail.mailers.mailcow.timeout',
                    (int) config('mail.mailers.mailcow.timeout', 60)
                ));
                Config::set('mail.mailers.mailcow.local_domain', $this->settingString(
                    'mail.mailers.mailcow.local_domain',
                    (string) config('mail.mailers.mailcow.local_domain', '')
                ));

                $platformMailer = $this->normalizeConfiguredMailer($this->settingString(
                    'mail.platform_mailer',
                    (string) config('mail.mailers.cluster_relay.admin_mailer', config('mail.default', 'log'))
                ));

                if ($platformMailer !== '') {
                    Config::set('mail.mailers.cluster_relay.admin_mailer', $platformMailer);

                    if ((string) config('cluster.node_role', 'admin') === 'admin') {
                        Config::set('mail.default', $platformMailer);
                        Config::set('mail.driver', null);
                    }
                }

                // The platform's cut of Stripe payments, set on the admin
                // node and copied to every client node, where the charges
                // are made.
                Config::set('services.stripe_accounts.application_fee_enabled', $this->settingBool(
                    'services.stripe_accounts.application_fee_enabled',
                    (bool) config('services.stripe_accounts.application_fee_enabled', false)
                ));
                Config::set('services.stripe_accounts.application_fee_percent', $this->settingFloat(
                    'services.stripe_accounts.application_fee_percent',
                    (float) config('services.stripe_accounts.application_fee_percent', 0)
                ));
                Config::set('services.stripe_accounts.application_fee_fixed_minor', $this->settingInt(
                    'services.stripe_accounts.application_fee_fixed_minor',
                    (int) config('services.stripe_accounts.application_fee_fixed_minor', 0)
                ));
                Config::set('services.stripe_accounts.application_fee_max_minor', $this->settingInt(
                    'services.stripe_accounts.application_fee_max_minor',
                    (int) config('services.stripe_accounts.application_fee_max_minor', 0)
                ));
                Config::set('services.stripe_accounts.application_fee_own_accounts', $this->settingBool(
                    'services.stripe_accounts.application_fee_own_accounts',
                    (bool) config('services.stripe_accounts.application_fee_own_accounts', false)
                ));

                Config::set('services.gocardless.partner_client_id', $this->settingString(
                    'services.gocardless.partner_client_id',
                    (string) config('services.gocardless.partner_client_id', '')
                ));
                Config::set('services.gocardless.partner_client_secret', $this->settingString(
                    'services.gocardless.partner_client_secret',
                    (string) config('services.gocardless.partner_client_secret', '')
                ));
                Config::set('services.gocardless.partner_scope', $this->settingString(
                    'services.gocardless.partner_scope',
                    (string) config('services.gocardless.partner_scope', 'read_write')
                ));
                Config::set('services.gocardless.webhook_secret', $this->settingString(
                    'services.gocardless.webhook_secret',
                    (string) config('services.gocardless.webhook_secret', '')
                ));
                Config::set('services.gocardless.webhook_secret_sandbox', $this->settingString(
                    'services.gocardless.webhook_secret_sandbox',
                    (string) config('services.gocardless.webhook_secret_sandbox', '')
                ));
                Config::set('services.gocardless.webhook_secret_live', $this->settingString(
                    'services.gocardless.webhook_secret_live',
                    (string) config('services.gocardless.webhook_secret_live', '')
                ));
                Config::set('services.gocardless.authorize_base_sandbox', $this->settingString(
                    'services.gocardless.authorize_base_sandbox',
                    (string) config('services.gocardless.authorize_base_sandbox', 'https://connect-sandbox.gocardless.com/oauth/authorize')
                ));
                Config::set('services.gocardless.authorize_base_live', $this->settingString(
                    'services.gocardless.authorize_base_live',
                    (string) config('services.gocardless.authorize_base_live', 'https://connect.gocardless.com/oauth/authorize')
                ));
                Config::set('services.gocardless.access_token_url_sandbox', $this->settingString(
                    'services.gocardless.access_token_url_sandbox',
                    (string) config('services.gocardless.access_token_url_sandbox', 'https://connect-sandbox.gocardless.com/oauth/access_token')
                ));
                Config::set('services.gocardless.access_token_url_live', $this->settingString(
                    'services.gocardless.access_token_url_live',
                    (string) config('services.gocardless.access_token_url_live', 'https://connect.gocardless.com/oauth/access_token')
                ));
                Config::set('services.gocardless.app_fees_enabled', $this->settingString(
                    'services.gocardless.app_fees_enabled',
                    (string) config('services.gocardless.app_fees_enabled', '0')
                ));
                Config::set('services.gocardless.app_fee_percent', $this->settingString(
                    'services.gocardless.app_fee_percent',
                    (string) config('services.gocardless.app_fee_percent', '0')
                ));
                Config::set('services.gocardless.app_fee_fixed_minor', $this->settingString(
                    'services.gocardless.app_fee_fixed_minor',
                    (string) config('services.gocardless.app_fee_fixed_minor', '0')
                ));
                Config::set('services.gocardless.app_fee_max_minor', $this->settingString(
                    'services.gocardless.app_fee_max_minor',
                    (string) config('services.gocardless.app_fee_max_minor', '0')
                ));
                Config::set('services.gocardless.success_plus_enabled', $this->settingString(
                    'services.gocardless.success_plus_enabled',
                    (string) config('services.gocardless.success_plus_enabled', '0')
                ));
                Config::set('services.gocardless.protect_plus_enabled', $this->settingString(
                    'services.gocardless.protect_plus_enabled',
                    (string) config('services.gocardless.protect_plus_enabled', '0')
                ));
                Config::set('services.gocardless.protect_plus_mandate_verify', $this->settingString(
                    'services.gocardless.protect_plus_mandate_verify',
                    (string) config('services.gocardless.protect_plus_mandate_verify', 'recommended')
                ));
                Config::set('services.gocardless.outbound_payments_enabled', $this->settingString(
                    'services.gocardless.outbound_payments_enabled',
                    (string) config('services.gocardless.outbound_payments_enabled', '0')
                ));
            }
        } catch (\Exception $e) {
            // Settings table doesn't exist yet (during migration)
        }
    }

    private function settingString(string $key, string $fallback = ''): string
    {
        try {
            if (Setting::query()->where('key', $key)->exists()) {
                return trim((string) Setting::get($key, ''));
            }
        } catch (\Throwable) {
            // Fall back to static config.
        }

        return trim($fallback);
    }

    private function settingFloat(string $key, float $fallback = 0.0): float
    {
        try {
            if (Setting::query()->where('key', $key)->exists()) {
                return (float) Setting::get($key, $fallback);
            }
        } catch (\Throwable) {
            // Fall back to static config.
        }

        return $fallback;
    }

    private function settingInt(string $key, int $fallback = 0): int
    {
        try {
            if (Setting::query()->where('key', $key)->exists()) {
                return (int) Setting::get($key, $fallback);
            }
        } catch (\Throwable) {
            // Fall back to static config.
        }

        return $fallback;
    }

    private function settingBool(string $key, bool $fallback = false): bool
    {
        try {
            if (Setting::query()->where('key', $key)->exists()) {
                return (bool) Setting::get($key, $fallback);
            }
        } catch (\Throwable) {
            // Fall back to static config.
        }

        return $fallback;
    }

    private function normalizeConfiguredMailer(string $mailer): string
    {
        $candidate = trim($mailer);
        $mailers = (array) config('mail.mailers', []);

        if ($candidate !== '' && isset($mailers[$candidate]) && $candidate !== 'cluster_relay') {
            return $candidate;
        }

        foreach (['mailcow', 'smtp', 'sendmail', 'postmark', 'resend', 'log', 'array'] as $fallback) {
            if (isset($mailers[$fallback])) {
                return $fallback;
            }
        }

        return '';
    }

    /**
     * Ensure tenant context is preserved in queue jobs.
     *
     * When jobs are dispatched, they should carry the tenant context with them.
     * This ensures that models using BelongsToGym trait work correctly in queued jobs.
     */
    protected function bootTenantContextForQueues(): void
    {
        Queue::createPayloadUsing(function (): array {
            $gymId = self::currentGymId();

            return $gymId !== null ? ['gym_id' => $gymId] : [];
        });

        // When a job is being processed, restore tenant context if it was stored
        Queue::before(function (JobProcessing $event) {
            $payload = $event->job->payload();

            // Check if gym_id was stored in job payload
            if (isset($payload['gym_id'])) {
                TenantContext::setCurrentGym((int) $payload['gym_id']);

                return;
            }

            // A queue worker is one long-lived process, and the container does not
            // forget current_gym between jobs. Without this, a job that carries no
            // gym (ProcessBilling, the dormancy sweep) runs inside whatever gym the
            // previous job used, and the gym scope hides every other gym's rows.
            // A sync job runs inside the caller's own request, so leave that alone.
            if (! $event->job instanceof \Illuminate\Queue\Jobs\SyncJob) {
                TenantContext::clearCurrentGym();
            }
        });
    }

    protected function bootClusterUserSyncObserver(): void
    {
        // The admin node stays a control plane: it never mirrors a gym's
        // members. It does keep a copy of each gym owner, which platform
        // campaigns read for the owner's marketing choice, so the observer
        // sends gym owner changes made on a client node (and nothing on the
        // admin node or for any other role).
        User::observe(\App\Observers\UserClusterSyncObserver::class);
    }

    /**
     * Get the current gym ID from tenant context.
     */
    public static function currentGymId(): ?int
    {
        if (app()->has('current_gym')) {
            $gym = app('current_gym');

            return is_object($gym) ? $gym->id : (is_numeric($gym) ? (int) $gym : null);
        }

        $user = Auth::user();
        if ($user && isset($user->gym_id)) {
            return $user->gym_id;
        }

        return null;
    }

    /**
     * Get the current gym model from tenant context.
     */
    public static function currentGym(): ?Gym
    {
        return app('current_gym_model');
    }

    /**
     * Check if tenant context is available.
     */
    public static function hasTenantContext(): bool
    {
        return app('has_tenant_context');
    }
}
