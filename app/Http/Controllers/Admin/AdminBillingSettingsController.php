<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Setting;
use App\Models\StripePaymentFailure;
use App\Services\BillingInvoicePdfService;
use App\Services\PackageAddonConfigService;
use App\Services\PlatformMrrService;
use App\Services\StripeBillingConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * JSON endpoints and page payload for the Billing tab of the React
 * System Settings page (Software Admin → Settings → System Settings).
 *
 * Scope: platform billing only — the Stripe subscriptions that
 * Gyms Software charges gym owners. Gym member payments (Stripe Connect,
 * GoCardless) are configured on the Admin → Billing pages and are not
 * touched here. Stripe credentials are shared with the Admin → Billing
 * page — both edit the same `services.stripe.*` settings.
 *
 * Follows the SMS/Email tab convention: every editable control maps to
 * a real runtime capability, metrics come from the gyms, gym_packages
 * and stripe_payment_failures tables on this node, and controls the
 * backend cannot honour are reported honestly in `managed` instead of
 * being rendered as fake toggles.
 */
class AdminBillingSettingsController extends AdminSettingsController
{
    use ReadsScalarQueryInput;

    public const SECTIONS = ['provider', 'invoice'];

    public const LAST_TEST_SETTING = 'billing.stripe.last_test';

    private const METRICS_WINDOW_DAYS = 30;

    private const OVERVIEW_WINDOW_CHOICES = [7, 30, 90];

    /**
     * Subscription statuses that count as "on a package" for the
     * per-package gym counts in the plans table.
     */
    private const SUBSCRIBED_STATUSES = ['active', 'trial', 'active_trial', 'past_due'];

    public const BILLING_EVENT_KEYS = [
        'system.billing_settings_updated',
        'system.billing_connection_tested',
        'system.billing_service_disabled',
        'system.billing_service_enabled',
        'system.billing_failures_cleared',
        'system.billing_settings_reset',
    ];

    /**
     * Setting keys removed by "Reset Billing Settings".
     */
    private const RESETTABLE_SETTING_KEYS = [
        'services.stripe.billing_enabled',
        'services.stripe.key',
        'services.stripe.secret',
        'services.stripe.webhook_secret',
        BillingInvoicePdfService::COMPANY_NAME_KEY,
        BillingInvoicePdfService::BILLING_EMAIL_KEY,
        BillingInvoicePdfService::WEBSITE_KEY,
        self::LAST_TEST_SETTING,
    ];

    public function __construct(
        private readonly StripeBillingConfigService $stripeBillingConfig,
        private readonly PackageAddonConfigService $packageAddonConfig,
    ) {
    }

    /**
     * Full payload for the Billing tab.
     *
     * @return array<string, mixed>
     */
    public function payload(Request $request): array
    {
        return array_merge($this->freshState(), [
            'routes' => [
                'update' => route('admin.settings.billing.update'),
                'testConnection' => route('admin.settings.billing.test-connection'),
                'overview' => route('admin.settings.billing.overview'),
                'service' => route('admin.settings.billing.service'),
                'clearFailures' => route('admin.settings.billing.failures.clear'),
                'reset' => route('admin.settings.billing.reset'),
                'packages' => route('admin.packages.index'),
                'packageCreate' => route('admin.packages.create'),
                'addons' => route('admin.addons.index'),
                'billingPages' => route('admin.billing.payments'),
                'stripePartner' => route('admin.billing.stripe-connect'),
                'payments' => route('admin.billing.payments'),
                'eventsIndex' => url('/super-admin/activity'),
            ],
        ]);
    }

    /**
     * Save one section of the billing settings (JSON).
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $section = $this->scalarInput($request, 'section');
        if (! in_array($section, self::SECTIONS, true)) {
            return response()->json(['message' => 'Unknown settings section.'], 422);
        }

        $error = match ($section) {
            'provider' => $this->saveProvider($request),
            'invoice' => $this->saveInvoice($request),
        };

        if ($error !== null) {
            return $error;
        }

        $this->recordBillingEvent('system.billing_settings_updated', $request, ['section' => $section]);

        return response()->json([
            'message' => match ($section) {
                'provider' => 'Provider settings saved. Run Test Connection to confirm they work.',
                'invoice' => 'Invoice settings saved. New invoice PDFs use these details.',
            },
            'billingTab' => $this->freshState(),
        ]);
    }

    /**
     * Verify the stored Stripe secret key against the Stripe API (JSON).
     */
    public function testConnection(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $result = $this->runConnectionTest();
        Setting::set(self::LAST_TEST_SETTING, $result, 'json');

        $this->recordBillingEvent('system.billing_connection_tested', $request, ['ok' => $result['ok']]);

        return response()->json([
            'message' => $result['message'],
            'ok' => $result['ok'],
            'result' => $result,
            'billingTab' => $this->freshState(),
        ], $result['ok'] ? 200 : 422);
    }

    /**
     * Overview metrics for a different time window (JSON).
     */
    public function overviewMetrics(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $days = (int) $request->query('days', self::METRICS_WINDOW_DAYS);
        if (! in_array($days, self::OVERVIEW_WINDOW_CHOICES, true)) {
            $days = self::METRICS_WINDOW_DAYS;
        }

        return response()->json(['overview' => $this->overview($days)]);
    }

    /**
     * Disable or re-enable platform subscription billing (JSON).
     */
    public function updateService(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'disabled' => 'required|boolean',
            'confirm_text' => 'nullable|string|max:20',
        ]);

        $disabled = (bool) $validated['disabled'];
        if ($disabled && strtoupper(trim((string) ($validated['confirm_text'] ?? ''))) !== 'DISABLE') {
            return response()->json([
                'message' => 'Type DISABLE to confirm switching off platform billing.',
                'errors' => ['confirm_text' => ['Type DISABLE exactly to confirm.']],
            ], 422);
        }

        Setting::set('services.stripe.billing_enabled', ! $disabled, 'boolean');
        config(['services.stripe.billing_enabled' => ! $disabled]);
        $this->finalizeSettingsWrite();

        $this->recordBillingEvent($disabled ? 'system.billing_service_disabled' : 'system.billing_service_enabled', $request);

        return response()->json([
            'message' => $disabled
                ? 'Platform billing is now disabled. Gym owners cannot start or change subscriptions until you enable it again. Existing Stripe subscriptions keep renewing.'
                : 'Platform billing is enabled again.',
            'billingTab' => $this->freshState(),
        ]);
    }

    /**
     * Permanently delete the recorded payment failures (JSON).
     */
    public function clearFailures(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate(['confirm_text' => 'required|string|max:20']);
        if (strtoupper(trim((string) $validated['confirm_text'])) !== 'CLEAR') {
            return response()->json([
                'message' => 'Type CLEAR to confirm deleting the payment failure log.',
                'errors' => ['confirm_text' => ['Type CLEAR exactly to confirm.']],
            ], 422);
        }

        $deleted = StripePaymentFailure::query()->delete();
        $this->recordBillingEvent('system.billing_failures_cleared', $request, ['rows_deleted' => $deleted]);

        return response()->json([
            'message' => number_format($deleted).' payment failure '.Str::plural('record', $deleted).' permanently deleted.',
            'billingTab' => $this->freshState(),
        ]);
    }

    /**
     * Remove every billing setting stored in the database so the values
     * from the server configuration apply again (JSON).
     */
    public function resetSettings(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate(['confirm_text' => 'required|string|max:20']);
        if (strtoupper(trim((string) $validated['confirm_text'])) !== 'RESET') {
            return response()->json([
                'message' => 'Type RESET to confirm resetting the billing settings.',
                'errors' => ['confirm_text' => ['Type RESET exactly to confirm.']],
            ], 422);
        }

        foreach (self::RESETTABLE_SETTING_KEYS as $key) {
            Setting::forget($key);
        }

        $this->finalizeSettingsWrite();
        $this->recordBillingEvent('system.billing_settings_reset', $request);

        $state = $this->freshState();

        // Building the state above re-cached Setting defaults using this
        // request's boot-time config, which still holds the old values.
        // Purge those entries so the next request recomputes them from
        // the server configuration.
        foreach (self::RESETTABLE_SETTING_KEYS as $key) {
            Cache::forget("setting.{$key}");
        }

        return response()->json([
            'message' => 'Billing settings reset. The values from the server configuration apply again from the next request.',
            'billingTab' => $state,
        ]);
    }

    // ------------------------------------------------------------------
    // Section savers
    // ------------------------------------------------------------------

    private function saveProvider(Request $request): ?JsonResponse
    {
        $validated = $request->validate([
            'publishable_key' => 'nullable|string|max:255',
            'secret_key' => 'nullable|string|max:255',
            'secret_key_clear' => 'nullable|boolean',
            'webhook_secret' => 'nullable|string|max:255',
            'webhook_secret_clear' => 'nullable|boolean',
        ]);

        $publishableKey = trim((string) ($validated['publishable_key'] ?? ''));
        if ($publishableKey !== '' && ! str_starts_with($publishableKey, 'pk_')) {
            return response()->json([
                'message' => 'Check the highlighted fields and try again.',
                'errors' => ['publishable_key' => ['A Stripe publishable key starts with pk_.']],
            ], 422);
        }

        $resolved = $this->stripeBillingConfig->resolveConfig();

        $clearSecret = $request->boolean('secret_key_clear');
        $newSecret = $this->resolveSecretInput(
            (string) ($validated['secret_key'] ?? ''),
            (string) ($resolved['secret'] ?? '')
        );
        if (! $clearSecret && $newSecret !== '' && ! str_starts_with($newSecret, 'sk_') && ! str_starts_with($newSecret, 'rk_')) {
            return response()->json([
                'message' => 'Check the highlighted fields and try again.',
                'errors' => ['secret_key' => ['A Stripe secret key starts with sk_ (or rk_ for a restricted key).']],
            ], 422);
        }

        $clearWebhook = $request->boolean('webhook_secret_clear');
        $newWebhookSecret = $this->resolveSecretInput(
            (string) ($validated['webhook_secret'] ?? ''),
            (string) ($resolved['webhook_secret'] ?? '')
        );
        if (! $clearWebhook && $newWebhookSecret !== '' && ! str_starts_with($newWebhookSecret, 'whsec_')) {
            return response()->json([
                'message' => 'Check the highlighted fields and try again.',
                'errors' => ['webhook_secret' => ['A Stripe webhook signing secret starts with whsec_.']],
            ], 422);
        }

        Setting::set('services.stripe.key', $publishableKey);
        Setting::set('services.stripe.secret', $clearSecret ? '' : $newSecret, 'encrypted');
        Setting::set('services.stripe.webhook_secret', $clearWebhook ? '' : $newWebhookSecret, 'encrypted');

        config([
            'services.stripe.key' => $publishableKey,
            'services.stripe.secret' => $clearSecret ? '' : $newSecret,
            'services.stripe.webhook_secret' => $clearWebhook ? '' : $newWebhookSecret,
        ]);

        $this->finalizeSettingsWrite();

        return null;
    }

    private function saveInvoice(Request $request): ?JsonResponse
    {
        $validated = $request->validate([
            'company_name' => 'required|string|max:120',
            'billing_email' => 'required|email|max:255',
            'website' => 'nullable|string|max:120',
        ]);

        Setting::set(BillingInvoicePdfService::COMPANY_NAME_KEY, trim((string) $validated['company_name']));
        Setting::set(BillingInvoicePdfService::BILLING_EMAIL_KEY, trim((string) $validated['billing_email']));
        Setting::set(BillingInvoicePdfService::WEBSITE_KEY, trim((string) ($validated['website'] ?? '')));

        $this->finalizeSettingsWrite();

        return null;
    }

    // ------------------------------------------------------------------
    // Connection test
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function runConnectionTest(): array
    {
        $resolved = $this->stripeBillingConfig->resolveConfig();
        $secret = trim((string) ($resolved['secret'] ?? ''));

        $base = [
            'ok' => false,
            'accountName' => '',
            'mode' => str_starts_with($secret, 'sk_live_') ? 'live' : ($secret !== '' ? 'test' : ''),
            'chargesEnabled' => null,
            'testedAt' => now()->toIso8601String(),
        ];

        if ($secret === '') {
            return $base + ['message' => 'Add the secret key first, then run the test again.'];
        }

        try {
            $response = Http::acceptJson()
                ->timeout(10)
                ->withToken($secret)
                ->get('https://api.stripe.com/v1/account');
        } catch (\Throwable) {
            return $base + ['message' => 'Could not reach the Stripe API. Check the server\'s network connection.'];
        }

        if (! $response->ok()) {
            $detail = trim((string) ($response->json('error.message') ?? ''));

            return $base + [
                'message' => 'Stripe rejected the secret key (HTTP '.$response->status().').'.($detail !== '' ? ' '.$detail : ''),
            ];
        }

        $accountName = trim((string) ($response->json('settings.dashboard.display_name')
            ?? $response->json('business_profile.name')
            ?? ''));
        $chargesEnabled = (bool) $response->json('charges_enabled', false);

        return array_merge($base, [
            'ok' => true,
            'accountName' => $accountName,
            'chargesEnabled' => $chargesEnabled,
            'message' => ($accountName !== ''
                ? "Connected to Stripe account {$accountName}."
                : 'Connected to the Stripe account.')
                .($chargesEnabled ? '' : ' Warning: the account cannot take charges yet — finish the Stripe onboarding.'),
        ]);
    }

    // ------------------------------------------------------------------
    // Payload builders
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function freshState(): array
    {
        return [
            'overview' => $this->overview(self::METRICS_WINDOW_DAYS),
            'overviewWindows' => self::OVERVIEW_WINDOW_CHOICES,
            'provider' => $this->providerSettings(),
            'invoice' => $this->invoiceSettings(),
            'plans' => $this->plansPayload(),
            'addons' => $this->addonsPayload(),
            'health' => $this->healthReport(),
            'activity' => $this->recentActivity(4),
            'revenue' => $this->revenueSummary(),
            'managed' => $this->managedStates(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function overview(int $days): array
    {
        [$status, $statusDetail] = $this->serviceStatus();

        $failures = $this->paymentFailureStats($days);

        return [
            'serviceStatus' => $status,
            'serviceDetail' => $statusDetail,
            'monthlyRevenue' => $this->monthlyRecurringRevenue(),
            'activeSubscriptions' => $this->gymCountByStatuses(['active']),
            'trialGyms' => $this->gymCountByStatuses(['trial', 'active_trial']),
            'pastDueGyms' => $this->gymCountByStatuses(['past_due', 'unpaid']),
            'failedPayments' => $failures['count'],
            'failedPaymentsAmount' => $failures['amounts'],
            'windowDays' => $days,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function serviceStatus(): array
    {
        $resolved = $this->stripeBillingConfig->resolveConfig();

        if (! (bool) ($resolved['billing_enabled'] ?? false)) {
            return ['disabled', 'Platform billing is switched off. Gym owners cannot start or change subscriptions.'];
        }

        if (trim((string) ($resolved['secret'] ?? '')) === '') {
            return ['incomplete', 'Billing is enabled but no Stripe secret key is configured yet.'];
        }

        return ['active', 'Platform billing is enabled.'];
    }

    /**
     * Estimated monthly recurring revenue from gyms with an active
     * subscription, each priced in the currency it is billed in (packages
     * carry a different price per currency). Yearly packages count at one
     * twelfth per month.
     *
     * @return array<int, array{currency: string, monthlyMinor: int, gyms: int}>
     */
    private function monthlyRecurringRevenue(): array
    {
        try {
            $gyms = Gym::query()
                ->where('subscription_status', 'active')
                ->whereNotNull('gym_package_id')
                ->with('gymPackage')
                ->get();
        } catch (\Throwable) {
            return [];
        }

        return array_map(
            static fn (array $bucket): array => [
                'currency' => $bucket['currency'],
                'monthlyMinor' => $bucket['amountMinor'],
                'gyms' => $bucket['gyms'],
            ],
            app(PlatformMrrService::class)->byCurrency($gyms),
        );
    }

    /**
     * @param  array<int, string>  $statuses
     */
    private function gymCountByStatuses(array $statuses): int
    {
        try {
            return Gym::query()->whereIn('subscription_status', $statuses)->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * @return array{count: int, amounts: array<int, array{currency: string, amountMinor: int}>}
     */
    private function paymentFailureStats(int $days): array
    {
        try {
            if (! Schema::hasTable('stripe_payment_failures')) {
                return ['count' => 0, 'amounts' => []];
            }

            $rows = StripePaymentFailure::query()
                ->where('occurred_at', '>=', now()->subDays($days))
                ->selectRaw('currency, COUNT(*) as failures, COALESCE(SUM(amount_due_minor), 0) as amount')
                ->groupBy('currency')
                ->get();

            $amounts = $rows
                ->map(fn ($row): array => [
                    'currency' => strtoupper(trim((string) $row->currency)) ?: 'GBP',
                    'amountMinor' => (int) $row->amount,
                ])
                ->values()
                ->all();

            return [
                'count' => (int) $rows->sum('failures'),
                'amounts' => $amounts,
            ];
        } catch (\Throwable) {
            return ['count' => 0, 'amounts' => []];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function providerSettings(): array
    {
        $resolved = $this->stripeBillingConfig->resolveConfig();

        $lastTest = Setting::get(self::LAST_TEST_SETTING);
        if (is_string($lastTest)) {
            $lastTest = json_decode($lastTest, true);
        }

        $publishableKey = (string) ($resolved['key'] ?? '');

        return [
            'provider' => 'stripe',
            'providers' => [
                ['value' => 'stripe', 'label' => 'Stripe'],
            ],
            'billing_enabled' => (bool) ($resolved['billing_enabled'] ?? false),
            'publishable_key' => $publishableKey,
            'key_mode' => str_starts_with($publishableKey, 'pk_live_') ? 'live' : ($publishableKey !== '' ? 'test' : ''),
            'secret_key_set' => trim((string) ($resolved['secret'] ?? '')) !== '',
            'webhook_secret_set' => trim((string) ($resolved['webhook_secret'] ?? '')) !== '',
            'webhook_endpoint' => route('webhooks.stripe'),
            'lastTest' => is_array($lastTest) ? $lastTest : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceSettings(): array
    {
        return [
            'company_name' => (string) Setting::get(BillingInvoicePdfService::COMPANY_NAME_KEY, BillingInvoicePdfService::COMPANY_NAME_DEFAULT),
            'billing_email' => (string) Setting::get(BillingInvoicePdfService::BILLING_EMAIL_KEY, BillingInvoicePdfService::BILLING_EMAIL_DEFAULT),
            'website' => (string) Setting::get(BillingInvoicePdfService::WEBSITE_KEY, BillingInvoicePdfService::WEBSITE_DEFAULT),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function plansPayload(): array
    {
        try {
            if (! Schema::hasTable('gym_packages')) {
                return [];
            }

            $gymCounts = Gym::query()
                ->whereIn('subscription_status', self::SUBSCRIBED_STATUSES)
                ->whereNotNull('gym_package_id')
                ->selectRaw('gym_package_id, COUNT(*) as aggregate')
                ->groupBy('gym_package_id')
                ->pluck('aggregate', 'gym_package_id');

            return GymPackage::query()
                ->orderBy('display_order')
                ->orderBy('name')
                ->get()
                ->map(fn (GymPackage $package): array => [
                    'id' => (int) $package->id,
                    'name' => (string) $package->name,
                    'code' => (string) $package->code,
                    'billing_period' => strtolower((string) ($package->billing_period ?: 'monthly')),
                    'priceMinor' => (int) round(((float) $package->price) * 100),
                    'currency' => strtoupper((string) ($package->currency ?: 'GBP')),
                    'is_active' => (bool) $package->is_active,
                    'is_public' => (bool) $package->is_public,
                    'has_stripe_price' => trim((string) $package->stripe_price_id) !== '',
                    'gyms' => (int) ($gymCounts[$package->id] ?? 0),
                    'updatedAt' => $package->updated_at?->toIso8601String(),
                    'editUrl' => route('admin.packages.edit', $package),
                ])
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Recurring add-on prices configured for platform subscriptions.
     *
     * @return array<int, array<string, mixed>>
     */
    private function addonsPayload(): array
    {
        $labels = [
            PackageAddonConfigService::EXTRA_KIOSK => 'Extra Kiosk',
            PackageAddonConfigService::POS => 'Point of Sale',
            PackageAddonConfigService::QR_ACCESS => 'QR Access',
            PackageAddonConfigService::FINGERPRINT_ACCESS => 'Fingerprint Access',
            PackageAddonConfigService::RFID_ACCESS => 'RFID Access',
            PackageAddonConfigService::BRANDED_APP => 'Branded App',
        ];

        try {
            $config = $this->packageAddonConfig->resolveConfig();
        } catch (\Throwable) {
            $config = [];
        }

        $addons = [];
        foreach ($labels as $key => $label) {
            $addons[] = [
                'key' => $key,
                'name' => $label,
                'unitAmountMinor' => (int) data_get($config, "{$key}.unit_amount_pence", 0),
                'currency' => 'GBP',
                'has_stripe_price' => trim((string) data_get($config, "{$key}.stripe_price_id", '')) !== '',
            ];
        }

        return $addons;
    }

    /**
     * Health report computed from stored data only — the live Stripe
     * check runs from its own endpoint, never on page load.
     *
     * @return array<string, mixed>
     */
    private function healthReport(): array
    {
        $resolved = $this->stripeBillingConfig->resolveConfig();
        $checks = [];

        $hasCredentials = trim((string) ($resolved['key'] ?? '')) !== ''
            && trim((string) ($resolved['secret'] ?? '')) !== '';
        $checks[] = [
            'key' => 'credentials',
            'label' => 'Stripe credentials',
            'status' => $hasCredentials ? 'pass' : 'fail',
            'detail' => $hasCredentials
                ? 'A publishable key and secret key are configured.'
                : 'The Stripe publishable key or secret key is missing.',
        ];

        $billingEnabled = (bool) ($resolved['billing_enabled'] ?? false);
        $checks[] = [
            'key' => 'service',
            'label' => 'Billing service',
            'status' => $billingEnabled ? 'pass' : 'fail',
            'detail' => $billingEnabled
                ? 'Platform billing is enabled.'
                : 'Platform billing is switched off from the Danger Zone.',
        ];

        $lastTest = Setting::get(self::LAST_TEST_SETTING);
        if (is_string($lastTest)) {
            $lastTest = json_decode($lastTest, true);
        }
        $checks[] = [
            'key' => 'gateway_connection',
            'label' => 'Gateway connection',
            'status' => ! is_array($lastTest) ? 'unknown' : (($lastTest['ok'] ?? false) ? 'pass' : 'fail'),
            'detail' => is_array($lastTest)
                ? (string) ($lastTest['message'] ?? '')
                : 'Not tested yet — run Test Connection.',
        ];

        $webhookSecretSet = trim((string) ($resolved['webhook_secret'] ?? '')) !== '';
        $checks[] = [
            'key' => 'webhooks',
            'label' => 'Webhook signing',
            'status' => $webhookSecretSet ? 'pass' : 'warn',
            'detail' => $webhookSecretSet
                ? 'Stripe webhook events are verified with the signing secret.'
                : 'No webhook signing secret is set — subscription and payment events from Stripe cannot be verified.',
        ];

        $plans = $this->plansPayload();
        $sellablePlans = array_filter($plans, fn (array $plan): bool => $plan['is_active'] && $plan['is_public']);
        $missingPrice = array_filter($sellablePlans, fn (array $plan): bool => ! $plan['has_stripe_price']);
        $checks[] = [
            'key' => 'plan_pricing',
            'label' => 'Package pricing',
            'status' => $sellablePlans === [] ? 'warn' : ($missingPrice === [] ? 'pass' : 'warn'),
            'detail' => $sellablePlans === []
                ? 'No package is both active and public, so gym owners have nothing to subscribe to.'
                : ($missingPrice === []
                    ? 'Every public package has a Stripe price attached.'
                    : count($missingPrice).' public '.Str::plural('package', count($missingPrice)).' have no Stripe price — checkout cannot start for them.'),
        ];

        $activeSubscriptions = $this->gymCountByStatuses(['active']);
        $failures = $this->paymentFailureStats(self::METRICS_WINDOW_DAYS);
        $failureStatus = 'unknown';
        $failureDetail = 'No active subscriptions yet.';
        if ($activeSubscriptions > 0) {
            $rate = $failures['count'] / $activeSubscriptions * 100;
            $failureStatus = $rate < 5 ? 'pass' : ($rate < 15 ? 'warn' : 'fail');
            $failureDetail = $failures['count'] === 0
                ? 'No failed payments in the last '.self::METRICS_WINDOW_DAYS.' days.'
                : $failures['count'].' failed '.Str::plural('payment', $failures['count']).' in the last '.self::METRICS_WINDOW_DAYS.' days across '.$activeSubscriptions.' active '.Str::plural('subscription', $activeSubscriptions).'.';
        }
        $checks[] = [
            'key' => 'payment_failures',
            'label' => 'Payment failures',
            'status' => $failureStatus,
            'detail' => $failureDetail,
        ];

        $pastDue = $this->gymCountByStatuses(['past_due', 'unpaid']);
        $checks[] = [
            'key' => 'past_due',
            'label' => 'Past-due subscriptions',
            'status' => $pastDue === 0 ? 'pass' : ($pastDue <= 2 ? 'warn' : 'fail'),
            'detail' => $pastDue === 0
                ? 'No gym is behind on its subscription.'
                : $pastDue.' '.Str::plural('gym', $pastDue).' '.($pastDue === 1 ? 'is' : 'are').' behind on payment.',
        ];

        // Checks that have not run yet score half credit, so a setup that
        // was never tested cannot show as "Excellent".
        $points = 0.0;
        foreach ($checks as $check) {
            $points += match ($check['status']) {
                'pass' => 1.0,
                'warn', 'unknown' => 0.5,
                default => 0.0,
            };
        }
        $score = count($checks) > 0 ? (int) round($points / count($checks) * 100) : null;

        return [
            'score' => $score,
            'level' => $score === null ? '' : ($score >= 90 ? 'Excellent' : ($score >= 75 ? 'Good' : ($score >= 50 ? 'Fair' : 'Poor'))),
            'checks' => $checks,
            'computedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * Recent payment failures and billing settings events, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    private function recentActivity(int $limit): array
    {
        $items = [];

        try {
            if (Schema::hasTable('stripe_payment_failures')) {
                $items = StripePaymentFailure::query()
                    ->with('gym:id,name')
                    ->latest('occurred_at')
                    ->limit($limit)
                    ->get()
                    ->map(fn (StripePaymentFailure $failure): array => [
                        'id' => 'fail-'.$failure->id,
                        'title' => 'Payment failed',
                        'detail' => trim(
                            (string) ($failure->gym?->name ?? 'Unknown gym')
                            .' — '.$this->formatMinorAmount((int) $failure->amount_due_minor, (string) $failure->currency)
                            .($failure->failure_code ? ' ('.str_replace('_', ' ', (string) $failure->failure_code).')' : '')
                        ),
                        'severity' => 'danger',
                        'createdAt' => ($failure->occurred_at ?? $failure->created_at)?->toIso8601String(),
                    ])
                    ->all();
            }
        } catch (\Throwable) {
            $items = [];
        }

        try {
            if (Schema::hasTable('audit_logs')) {
                $events = AuditLog::withoutGymScope()
                    ->whereIn('event', self::BILLING_EVENT_KEYS)
                    ->latest('created_at')
                    ->limit($limit)
                    ->get()
                    ->map(function (AuditLog $log): array {
                        $meta = AdminSystemSettingsController::SYSTEM_EVENTS[$log->event]
                            ?? ['title' => Str::headline(str_replace('system.', '', (string) $log->event)), 'tone' => 'blue'];

                        return [
                            'id' => 'evt-'.$log->id,
                            'title' => $meta['title'],
                            'detail' => (string) ($log->user?->email ?? ''),
                            'severity' => match ($meta['tone']) {
                                'red' => 'danger',
                                'amber' => 'warning',
                                default => 'ok',
                            },
                            'createdAt' => $log->created_at?->toIso8601String(),
                        ];
                    })
                    ->all();

                $items = array_merge($items, $events);
            }
        } catch (\Throwable) {
            // Activity stays failure-only if the audit table is unavailable.
        }

        usort($items, fn (array $a, array $b): int => strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')));

        return array_slice($items, 0, $limit);
    }

    /**
     * Subscription counts and estimated recurring revenue for the rail.
     *
     * @return array<string, mixed>
     */
    private function revenueSummary(): array
    {
        return [
            'monthlyRevenue' => $this->monthlyRecurringRevenue(),
            'active' => $this->gymCountByStatuses(['active']),
            'trial' => $this->gymCountByStatuses(['trial', 'active_trial']),
            'pastDue' => $this->gymCountByStatuses(['past_due', 'unpaid']),
            'cancelled' => $this->gymCountByStatuses(['cancelled', 'expired']),
        ];
    }

    /**
     * Controls from the reference design that are locked or unsupported.
     *
     * @return array<string, mixed>
     */
    private function managedStates(): array
    {
        return [
            'provider' => [
                'reason' => 'Stripe is the only provider for platform subscriptions. Gym member payments use their own Stripe Connect and GoCardless connections, configured on the Billing pages.',
            ],
            'currency' => [
                'reason' => 'Each package sets its own currency on the Packages page. There is no single platform currency.',
            ],
            'payouts' => [
                'reason' => 'The payout schedule and bank account are managed in the Stripe Dashboard.',
            ],
            'tax' => [
                'reason' => 'Tax on subscription invoices is calculated by Stripe. Configure Stripe Tax and VAT registrations in the Stripe Dashboard.',
            ],
            'receipts' => [
                'reason' => 'Stripe emails payment receipts to gym owners when receipts are switched on in the Stripe Dashboard.',
            ],
            'retries' => [
                'reason' => 'Stripe retries failed subscription payments on its own schedule (Smart Retries). Each failure is recorded on this page as it happens.',
            ],
            'refunds' => [
                'reason' => 'Refunds are issued from the Stripe Dashboard.',
            ],
            'plan_editing' => [
                'reason' => 'Packages are created and edited on the Packages page. This table is read-only.',
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function formatMinorAmount(int $minor, string $currency): string
    {
        $currency = strtoupper(trim($currency)) ?: 'GBP';
        $symbol = match ($currency) {
            'GBP' => '£',
            'USD' => '$',
            'EUR' => '€',
            default => $currency.' ',
        };

        return $symbol.number_format($minor / 100, 2);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function recordBillingEvent(string $event, Request $request, array $context = []): void
    {
        try {
            AuditLog::logCustomEvent($event, null, null, array_merge($context, [
                'actor' => (string) ($request->user()?->email ?? ''),
            ]));
        } catch (\Throwable) {
            // Event recording must never block the underlying admin action.
        }
    }
}
