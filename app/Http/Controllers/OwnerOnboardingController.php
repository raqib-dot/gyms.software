<?php

namespace App\Http\Controllers;

use App\Mail\MembershipActivatedMail;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\MembershipPlan;
use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Models\Setting;
use App\Models\User;
use App\Services\GymBillingSyncService;
use App\Services\GymNodeAutoLaunchService;
use App\Services\GymNodeReadyNotifier;
use App\Services\MailcowProvisioningService;
use App\Services\MembershipPlansPayload;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use App\Services\ServerNodeLaunchConfigService;
use App\Services\SignupPackageAddonSelection;
use App\Services\StripeBillingConfigService;
use App\Services\TenantMigrationService;
use App\Services\TenantProvisioningService;
use App\Services\VultrRegionCatalogService;
use App\Support\Geo\Countries;
use App\Support\Geo\CountryLocales;
use App\Support\LocalBillingSetupNotice;
use App\Support\PlatformSubdomains;
use App\Support\Settings\GymGeneralOptions;
use App\Jobs\LaunchServerNodeJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Stripe\Customer as StripeCustomer;
use Stripe\PaymentMethod as StripePaymentMethod;
use Stripe\Stripe;
use Stripe\Subscription as StripeSubscription;

class OwnerOnboardingController extends Controller
{
    private const REGISTRATION_ADDON_KEYS = [
        PackageAddonConfigService::EXTRA_KIOSK,
        PackageAddonConfigService::POS,
        PackageAddonConfigService::QR_ACCESS,
        PackageAddonConfigService::FINGERPRINT_ACCESS,
        PackageAddonConfigService::RFID_ACCESS,
        PackageAddonConfigService::BRANDED_APP,
        PackageAddonConfigService::TELEPHONE_APP,
    ];

    private const REQUIRED_ONBOARDING_STEPS = [
        'domain_email',
        'address',
        'server',
        'plans',
    ];

    /**
     * The local currency to suggest for a gym's country (what it prices its
     * memberships in — distinct from the platform currency it is billed in),
     * limited to the currencies the settings pages offer.
     *
     * @return array<string, string>
     */
    private static function currencyByCountry(): array
    {
        $offered = GymGeneralOptions::currencyCodes();

        return array_filter(
            CountryLocales::currencyByCountry(),
            static fn (string $currency): bool => in_array($currency, $offered, true)
        );
    }

    private static function suggestedCurrencyForCountry(string $countryCode): string
    {
        return self::currencyByCountry()[Countries::normalizeCode($countryCode)] ?? 'GBP';
    }

    public function show(Request $request, VultrRegionCatalogService $regionCatalog, ServerNodeLaunchConfigService $launchConfig): View|RedirectResponse
    {
        $user = $request->user();
        if (! $user || ! $user->isGymOwner()) {
            return redirect()->route('gym.login');
        }

        if (! $user->isOnboarding()) {
            return redirect()->route('dashboard');
        }

        $gym = Gym::findOrFail((int) $user->gym_id);
        $wizard = $this->wizardState($gym);
        $latestLaunch = $gym->latestNodeLaunch();

        return view('onboarding.wizard', [
            'gym' => $gym,
            'owner' => $user,
            'wizard' => $wizard,
            'stepsCompleted' => $this->completedSteps($wizard),
            'totalSteps' => count(self::REQUIRED_ONBOARDING_STEPS),
            'subdomainBaseDomain' => $this->platformBaseDomain(),
            'suggestedSubdomain' => $this->suggestedSubdomain($gym),
            'planRows' => $this->planRowsForWizard($gym, $wizard),
            'billingPeriods' => MembershipPlansPayload::BILLING_PERIODS,
            'countries' => Countries::all(),
            'serverStep' => $this->serverStepPayload($gym, $wizard, $latestLaunch, $regionCatalog, $launchConfig),
            'serverLaunch' => $this->serverLaunchStatus($latestLaunch),
            'currencySymbol' => $this->currencySymbolFor((string) ($gym->currency ?: 'GBP')),
        ]);
    }

    private function currencySymbolFor(string $code): string
    {
        return CountryLocales::currencySymbol($code);
    }

    /**
     * Live progress of the gym's own server, polled by the wizard while a
     * launch is running (one started by an admin, or a completion retry).
     */
    public function serverStatus(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->isGymOwner()) {
            abort(403);
        }

        $gym = Gym::findOrFail((int) $user->gym_id);
        $wizard = $this->wizardState($gym);
        $latestLaunch = $gym->latestNodeLaunch();

        return response()->json([
            'launch' => $this->serverLaunchStatus($latestLaunch),
            'stepsCompleted' => $this->completedSteps($wizard),
            'totalSteps' => count(self::REQUIRED_ONBOARDING_STEPS),
            'canComplete' => $this->completedSteps($wizard) >= count(self::REQUIRED_ONBOARDING_STEPS),
        ]);
    }

    /**
     * Everything the "server location & time zone" step needs: every Vultr
     * location with coordinates (the page ranks them by distance from the gym's
     * country in the browser, so changing the address re-sorts them), country
     * centres, and the time zones each country observes.
     *
     * @param  array<string, mixed>  $wizard
     * @return array<string, mixed>
     */
    private function serverStepPayload(
        Gym $gym,
        array $wizard,
        ?ServerNodeLaunch $latestLaunch,
        VultrRegionCatalogService $regionCatalog,
        ServerNodeLaunchConfigService $launchConfig,
    ): array {
        $gymCountry = Countries::normalizeCode($gym->country) ?: 'GB';
        $locations = $regionCatalog->sortedByDistanceFromCountry($gymCountry);

        $countryCentres = [];
        $timezonesByCountry = [];
        foreach (Countries::all() as $country) {
            $countryCentres[$country['code']] = [$country['lat'], $country['lng']];
            $timezonesByCountry[$country['code']] = Countries::timezones($country['code']);
        }

        $storedRegion = trim((string) data_get($gym->settings, 'server.vultr_region', ''));
        $selectedRegion = (string) old('vultr_region', $storedRegion);
        if ($selectedRegion === '' && $locations !== []) {
            $selectedRegion = (string) $locations[0]['id'];
        }

        $selectedTimezone = (string) old('timezone', (string) ($gym->timezone ?: ''));
        if ($selectedTimezone === '') {
            $selectedTimezone = Countries::timezones($gymCountry)[0] ?? 'UTC';
        }

        // Until the owner picks a currency here, suggest one from the country.
        $storedCurrency = strtoupper(trim((string) data_get($gym->settings, 'server.currency', '')));
        $selectedCurrency = strtoupper((string) old('currency', $storedCurrency));
        if (! in_array($selectedCurrency, GymGeneralOptions::currencyCodes(), true)) {
            $selectedCurrency = self::suggestedCurrencyForCountry($gymCountry);
        }

        return [
            'gymCountry' => $gymCountry,
            'currencies' => GymGeneralOptions::currencies(),
            'currencyByCountry' => self::currencyByCountry(),
            'currencySymbols' => GymGeneralOptions::currencySymbols(),
            'localeByCountry' => CountryLocales::localeByCountry(),
            'selectedCurrency' => $selectedCurrency,
            'currencyChosen' => $storedCurrency !== '' || old('currency') !== null,
            'locations' => array_map(fn (array $row): array => [
                'id' => (string) $row['id'],
                'city' => (string) $row['city'],
                'country' => (string) $row['country'],
                'countryName' => (string) $row['country_name'],
                'lat' => (float) $row['lat'],
                'lng' => (float) $row['lng'],
            ], $locations),
            'countryCentres' => $countryCentres,
            'timezonesByCountry' => $timezonesByCountry,
            'allTimezones' => \DateTimeZone::listIdentifiers(),
            'selectedRegion' => $selectedRegion,
            'selectedTimezone' => $selectedTimezone,
            'stepCompleted' => (bool) data_get($wizard, 'server.completed', false),
            // Once a server is being built the location is fixed; only the time zone can still change.
            'regionLocked' => $latestLaunch !== null && $latestLaunch->status !== ServerNodeLaunch::STATUS_FAILED,
            'autoLaunchEnabled' => $launchConfig->autoLaunchEnabled(),
            'statusUrl' => route('owner.onboarding.server-status', absolute: false),
        ];
    }

    /**
     * Owner-safe view of a launch: progress and a plain status, none of the
     * infrastructure detail the admin launch page shows.
     *
     * @return array{status: string, inFlight: bool, ready: bool, failed: bool, progress: int, message: string, city: string, region: string}|null
     */
    private function serverLaunchStatus(?ServerNodeLaunch $launch): ?array
    {
        if ($launch === null) {
            return null;
        }

        $request = is_array($launch->request_payload) ? $launch->request_payload : [];
        $regionId = (string) ($request['vultr_region'] ?? '');
        $city = '';
        foreach (VultrRegionCatalogService::shipped() as $row) {
            if ($row['id'] === $regionId) {
                $city = $row['city'].', '.$row['country_name'];
                break;
            }
        }

        $message = match ($launch->status) {
            ServerNodeLaunch::STATUS_SUCCEEDED => 'Your server is ready.',
            ServerNodeLaunch::STATUS_FAILED => 'We hit a problem setting up your server. Finishing onboarding tries again — your gym runs on our shared servers until it is ready.',
            ServerNodeLaunch::STATUS_RUNNING => 'Setting up your server. This usually takes 10 to 20 minutes.',
            default => 'Your server is queued for setup.',
        };

        return [
            'status' => (string) $launch->status,
            'inFlight' => $launch->isInFlight(),
            'ready' => $launch->status === ServerNodeLaunch::STATUS_SUCCEEDED,
            'failed' => $launch->status === ServerNodeLaunch::STATUS_FAILED,
            'progress' => max(0, min(100, (int) $launch->progress_percent)),
            'message' => $message,
            'city' => $city,
            'region' => $regionId,
        ];
    }

    /**
     * The rows the plans step starts with: the gym's plans, or the names it typed
     * into the old free-text summary, or one empty row to fill in.
     *
     * @param  array<string, mixed>  $wizard
     * @return array<int, array{id: int|null, name: string, price: string, billing_period: string}>
     */
    private function planRowsForWizard(Gym $gym, array $wizard): array
    {
        $rows = MembershipPlan::query()
            ->where('gym_id', $gym->id)
            ->orderBy('display_order')
            ->orderBy('id')
            ->get()
            ->map(fn (MembershipPlan $plan): array => [
                'id' => (int) $plan->id,
                'name' => (string) $plan->name,
                'price' => number_format((float) $plan->price, 2, '.', ''),
                'billing_period' => MembershipPlan::normalizeBillingPeriod((string) $plan->billing_period) ?? 'monthly',
            ])
            ->all();

        if ($rows !== []) {
            return $rows;
        }

        // Gyms that reached this step before it created plans typed their plan
        // names into one box. Carry those names over so nothing is retyped.
        $summary = trim((string) data_get($wizard, 'plans.summary', ''));
        if ($summary !== '') {
            $names = collect(preg_split('/[,\r\n]+/', $summary) ?: [])
                ->map(fn (string $name): string => trim($name))
                ->filter()
                ->take(20)
                ->values();

            if ($names->isNotEmpty()) {
                return $names
                    ->map(fn (string $name): array => [
                        'id' => null,
                        'name' => mb_substr($name, 0, 100),
                        'price' => '',
                        'billing_period' => 'monthly',
                    ])
                    ->all();
            }
        }

        return [[
            'id' => null,
            'name' => '',
            'price' => '',
            'billing_period' => 'monthly',
        ]];
    }

    public function storeStep(Request $request, string $step): RedirectResponse
    {
        $user = $request->user();
        if (! $user || ! $user->isGymOwner() || ! $user->isOnboarding()) {
            return redirect()->route('dashboard');
        }

        $gym = Gym::findOrFail((int) $user->gym_id);
        $wizard = $this->wizardState($gym);

        if ($step === 'address') {
            $validated = $request->validate([
                'address_line_1' => ['required', 'string', 'max:255'],
                'address_line_2' => ['nullable', 'string', 'max:255'],
                'city' => ['required', 'string', 'max:120'],
                'county' => ['nullable', 'string', 'max:120'],
                'postcode' => ['required', 'string', 'max:20'],
                'country' => ['required', 'string', 'size:2', 'alpha'],
            ]);

            $validated['country'] = Countries::normalizeCode($validated['country']);
            $gym->update($validated);

            data_set($wizard, 'address.completed', true);
            data_set($wizard, 'address.completed_at', now()->toIso8601String());
        } elseif ($step === 'server') {
            return $this->storeServerStep($request, $gym, $user, $wizard);
        } elseif ($step === 'plans') {
            $validated = $request->validate([
                'plans' => ['required', 'array', 'min:1', 'max:20'],
                'plans.*.id' => ['nullable', 'integer'],
                'plans.*.name' => ['required', 'string', 'max:100'],
                'plans.*.price' => ['required', 'numeric', 'min:0', 'max:99999.99'],
                'plans.*.billing_period' => ['required', Rule::in(array_keys(MembershipPlansPayload::BILLING_PERIODS))],
            ], [
                'plans.required' => 'Add at least one plan.',
                'plans.*.name.required' => 'Give every plan a name.',
                'plans.*.price.required' => 'Give every plan a price.',
            ]);

            $saved = $this->saveOnboardingPlans($gym, $validated['plans']);

            data_set($wizard, 'plans.completed', true);
            data_set($wizard, 'plans.count', $saved);
            data_set($wizard, 'plans.completed_at', now()->toIso8601String());
        } elseif ($step === 'pos') {
            $validated = $request->validate([
                'pos_confirmed' => ['required', 'accepted'],
            ]);

            data_set($wizard, 'pos.completed', (bool) $validated['pos_confirmed']);
            data_set($wizard, 'pos.completed_at', now()->toIso8601String());
        } elseif ($step === 'domain-email') {
            [$wizard, $domainEmailProvisioned, $domainEmailChanged] = $this->completeDomainEmailStepFromExistingProvisioning($gym, $wizard);
            if ($domainEmailProvisioned) {
                if ($domainEmailChanged) {
                    $this->persistWizardState($gym, $wizard);
                }

                return redirect()->route('owner.onboarding.show')
                    ->with('success', 'Onboarding step saved.');
            }

            $validated = $request->validate([
                'subdomain_prefix' => [
                    'required',
                    'string',
                    'max:63',
                    'regex:/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/',
                    Rule::unique('gyms', 'subdomain')->ignore($gym->id),
                    // Routing this name replaces its DNS record, so a server
                    // node's name (or a platform one like mail or api) would
                    // send that server's traffic to this gym.
                    function (string $attribute, mixed $value, \Closure $fail): void {
                        if (is_string($value) && PlatformSubdomains::isReserved($value)) {
                            $fail('That web address is not available. Please choose another.');
                        }
                    },
                ],
                'email_prefix' => [
                    'nullable',
                    'string',
                    'max:60',
                    'regex:/^[A-Za-z0-9]+$/',
                ],
                'catch_all_local_part' => [
                    'nullable',
                    'string',
                    'max:60',
                    'regex:/^[A-Za-z0-9]+$/',
                ],
            ]);

            $subdomain = mb_strtolower(trim((string) $validated['subdomain_prefix']));
            $requestedEmailPrefix = mb_strtolower(trim((string) ($validated['email_prefix'] ?? '')));
            $catchAllLocalPart = mb_strtolower(trim((string) ($validated['catch_all_local_part'] ?? '')));

            // The owner only picks a subdomain. When no prefix is supplied the
            // managed sender address is derived from it, so mail setup never
            // becomes another thing to fill in.
            if ($requestedEmailPrefix !== '' && $this->managedSenderLocalPartExists($requestedEmailPrefix.'gym', (int) $gym->id)) {
                return redirect()->route('owner.onboarding.show')
                    ->withErrors(['email_prefix' => 'That managed email prefix is already in use.'])
                    ->withInput();
            }

            $emailPrefix = $requestedEmailPrefix !== ''
                ? $requestedEmailPrefix
                : $this->availableManagedSenderPrefix($subdomain, (int) $gym->id);

            $gym->update(['subdomain' => $subdomain]);
            $gym = $gym->fresh();

            // A gym still onboarding on the admin node only needs its new
            // hostname routed; provision() would also drop the regional
            // handoff queued at signup (pending_server_node_id).
            $tenantProvisioning = app(TenantProvisioningService::class);
            $cloudflareResult = $gym->server_node_id === null && config('cluster.admin_hosts_tenants')
                ? $tenantProvisioning->syncAdminHostedRouting($gym)
                : $tenantProvisioning->provision($gym, $gym->serverNode);
            if (! ($cloudflareResult['success'] ?? false)) {
                return redirect()->route('owner.onboarding.show')
                    ->with('error', 'Subdomain provisioning failed: '.(string) ($cloudflareResult['message'] ?? 'unknown error'))
                    ->withInput();
            }

            // Mail provisioning is best-effort: a Mailcow outage must not stop an
            // owner from launching. Admins can re-run it from the gym record.
            $mailWarnings = [];

            $mailcowResult = app(MailcowProvisioningService::class)->provisionManagedPlatformSender($gym->fresh(), $emailPrefix);
            if ((string) ($mailcowResult['status'] ?? '') !== 'provisioned') {
                $mailWarnings[] = 'Your sending address is still being set up: '
                    .(string) ($mailcowResult['message'] ?? 'unknown error');
            }

            $gym = $gym->fresh();
            $customDomain = trim((string) ($gym->custom_domain ?? ''), '.');
            $catchAllMailbox = '';
            if ($customDomain !== '') {
                $tenantMailcowResult = app(MailcowProvisioningService::class)
                    ->provisionTenantDomain($gym, $catchAllLocalPart);

                if ((string) ($tenantMailcowResult['status'] ?? '') !== 'provisioned') {
                    $mailWarnings[] = 'The catch-all inbox for '.$customDomain.' is still being set up: '
                        .(string) ($tenantMailcowResult['message'] ?? 'unknown error');
                } else {
                    $catchAllMailbox = (string) ($tenantMailcowResult['reply_mailbox'] ?? data_get($tenantMailcowResult, 'catch_all_alias.goto', ''));
                }

                $gym = $gym->fresh();
            }

            $wizard = $this->wizardState($gym);
            data_set($wizard, 'domain_email.completed', true);
            data_set($wizard, 'domain_email.subdomain', $subdomain);
            data_set($wizard, 'domain_email.hostname', $this->platformHostname($subdomain));
            data_set($wizard, 'domain_email.sender_email', (string) ($mailcowResult['address'] ?? ''));
            if ($catchAllMailbox !== '') {
                data_set($wizard, 'domain_email.catch_all_mailbox', $catchAllMailbox);
            }
            data_set($wizard, 'domain_email.completed_at', now()->toIso8601String());

            if ($mailWarnings !== []) {
                $this->persistWizardState($gym, $wizard);

                return redirect()->route('owner.onboarding.show')
                    ->with('success', 'Onboarding step saved.')
                    ->with('warning', implode(' ', $mailWarnings));
            }
        } else {
            abort(404);
        }

        $this->persistWizardState($gym, $wizard);

        return redirect()->route('owner.onboarding.show')
            ->with('success', 'Onboarding step saved.');
    }

    /**
     * Server location + time zone. Saves the gym's time zone, remembers the
     * chosen Vultr location, and — when the owner has paid and auto-launch is
     * on — queues the gym's own server there.
     *
     * @param  array<string, mixed>  $wizard
     */
    private function storeServerStep(Request $request, Gym $gym, User $user, array $wizard): RedirectResponse
    {
        $regionCatalog = app(VultrRegionCatalogService::class);
        $regionIds = array_map(fn (array $row): string => (string) $row['id'], $regionCatalog->all());

        $request->merge(['currency' => strtoupper(trim((string) $request->input('currency', '')))]);

        $validated = $request->validate([
            'vultr_region' => ['required', 'string', Rule::in($regionIds)],
            'timezone' => ['required', 'string', 'timezone:all'],
            'currency' => ['required', 'string', Rule::in(GymGeneralOptions::currencyCodes())],
        ], [
            'vultr_region.required' => 'Choose a server location.',
            'vultr_region.in' => 'That server location is not available.',
            'timezone.required' => 'Choose a time zone.',
            'timezone.timezone' => 'That time zone is not recognised.',
            'currency.required' => 'Choose a currency.',
            'currency.in' => 'That currency is not available.',
        ]);

        $latestLaunch = $gym->latestNodeLaunch();
        $regionLocked = $latestLaunch !== null && $latestLaunch->status !== ServerNodeLaunch::STATUS_FAILED;

        $storedRegion = trim((string) data_get($gym->settings, 'server.vultr_region', ''));
        $regionId = $regionLocked && $storedRegion !== '' ? $storedRegion : (string) $validated['vultr_region'];
        $region = $regionCatalog->find($regionId);
        if ($region === null) {
            return redirect()->route('owner.onboarding.show')
                ->withErrors(['vultr_region' => 'That server location is not available.'])
                ->withInput();
        }

        $timezone = (string) $validated['timezone'];
        $currency = strtoupper((string) $validated['currency']);

        $gym->update(['timezone' => $timezone, 'currency' => $currency]);
        $gym->refresh();

        // Plans created earlier in the wizard were priced in the old currency.
        MembershipPlan::query()->where('gym_id', $gym->id)->update(['currency' => $currency]);

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'server.vultr_region', $region['id']);
        data_set($settings, 'server.city', $region['city']);
        data_set($settings, 'server.country', $region['country']);
        data_set($settings, 'server.timezone', $timezone);
        data_set($settings, 'server.currency', $currency);
        data_set($settings, 'server.chosen_at', now()->toIso8601String());
        $gym->forceFill(['settings' => $settings])->save();
        $gym = $gym->fresh();

        $wizard = $this->wizardState($gym);
        data_set($wizard, 'server.completed', true);
        data_set($wizard, 'server.vultr_region', $region['id']);
        data_set($wizard, 'server.timezone', $timezone);
        data_set($wizard, 'server.currency', $currency);
        data_set($wizard, 'server.completed_at', now()->toIso8601String());

        $this->persistWizardState($gym, $wizard);

        // The server itself is launched when the owner finishes onboarding.
        return redirect()->route('owner.onboarding.show')
            ->with('success', 'Server location, time zone and currency saved.');
    }

    /**
     * Start (or resume) the gym's own server when onboarding is finished.
     *
     * Returns the launch to wait for, or null when the gym should hand off to
     * a shared node as before (auto-launch off, unpaid, not configured…).
     */
    private function startDedicatedNodeLaunch(Gym $gym, User $user, array &$wizard): ?ServerNodeLaunch
    {
        $latestLaunch = $gym->latestNodeLaunch();

        if ($latestLaunch !== null) {
            if ($latestLaunch->status === ServerNodeLaunch::STATUS_FAILED) {
                // Every step is idempotent, so a retry resumes where it stopped.
                $latestLaunch->update([
                    'status' => ServerNodeLaunch::STATUS_PENDING,
                    'current_step' => null,
                    'progress_percent' => 0,
                    'message' => 'Retry queued from onboarding.',
                    'error_message' => null,
                    'error_context' => null,
                    'started_at' => null,
                    'finished_at' => null,
                    'failed_at' => null,
                ]);
                LaunchServerNodeJob::dispatch((int) $latestLaunch->id)->onQueue('launches');
                data_set($wizard, 'server.launch_result', 'retried');
            }

            return $latestLaunch->fresh();
        }

        $regionId = trim((string) data_get($gym->settings, 'server.vultr_region', ''));
        if ($regionId === '') {
            return null;
        }

        $result = app(GymNodeAutoLaunchService::class)->launchForGym(
            $gym,
            $user,
            $regionId,
            (string) ($gym->timezone ?: ''),
        );
        data_set($wizard, 'server.launch_result', $result['status']);
        data_set($wizard, 'server.launch_id', $result['launch']?->id);

        if ($result['status'] === GymNodeAutoLaunchService::RESULT_NOT_CONFIGURED) {
            Log::warning('Gym finished onboarding without its own server: launch automation is not fully configured.', [
                'gym_id' => $gym->id,
                'reason' => $result['message'],
            ]);
        }

        return $result['launch'];
    }

    public function complete(
        Request $request,
        GymBillingSyncService $billingSync,
        TenantMigrationService $tenantMigration,
        StripeBillingConfigService $stripeBillingConfig,
        PackageAddonBillingService $packageAddonBilling,
    ): RedirectResponse {
        $user = $request->user();
        if (! $user || ! $user->isGymOwner() || ! $user->isOnboarding()) {
            return redirect()->route('dashboard');
        }

        $gym = Gym::findOrFail((int) $user->gym_id);
        $wizard = $this->wizardState($gym);

        $completed = $this->completedSteps($wizard);
        if ($completed < count(self::REQUIRED_ONBOARDING_STEPS)) {
            return redirect()->route('owner.onboarding.show')
                ->with('error', 'Complete all onboarding steps before finishing.');
        }

        // Stripe has stopped this gym's plan while the wizard sat unfinished.
        // Finishing would write a new trial over that, so the owner goes to
        // Billing first, before a server is started for a gym with no plan.
        $storedPlanStatus = (string) $gym->subscription_status;
        if (in_array($storedPlanStatus, ['unpaid', 'incomplete'], true)) {
            return redirect()->route('settings.billing')
                ->with('error', 'We could not take the payment for your plan, so setup cannot be finished yet. Check your plan and payment details on this page, then go back and finish setup.');
        }
        if (in_array($storedPlanStatus, ['cancelled', 'expired'], true)) {
            return redirect()->route('settings.billing')
                ->with('error', 'Your plan has ended, so setup cannot be finished yet. Choose a plan on this page, then go back and finish setup.');
        }

        // The Stripe webhook keeps an existing subscription's state up to
        // date. Once it is past the trial (charged, overdue, set to end) that
        // state stays as it is: a trial written here hid a failed payment
        // and showed a paying gym as on trial.
        $keepsStoredPlanState = trim((string) ($gym->stripe_subscription_id ?? '')) !== ''
            && ! in_array($storedPlanStatus, ['trial', User::ACCOUNT_STATUS_ACTIVE_TRIAL, 'none', ''], true);

        // Finishing onboarding starts the gym's own server (when auto-launch
        // applies). Until that server is ready the gym stays where it is — on
        // this admin node — and is moved over automatically once the launch
        // succeeds, so nothing here waits on Vultr.
        $dedicatedLaunch = null;
        if ($gym->server_node_id === null) {
            $dedicatedLaunch = $this->startDedicatedNodeLaunch($gym, $user, $wizard);
            $this->persistWizardState($gym, $wizard);
            $gym = $gym->fresh();
        }

        $waitingForDedicatedNode = false;
        if ($dedicatedLaunch !== null) {
            if ($dedicatedLaunch->status === ServerNodeLaunch::STATUS_SUCCEEDED && $dedicatedLaunch->server_node_id !== null) {
                // Node already built (e.g. a retried completion): hand off to it now.
                $gym->update(['pending_server_node_id' => $dedicatedLaunch->server_node_id]);
            } else {
                $waitingForDedicatedNode = true;
                $gym->update(['pending_server_node_id' => $dedicatedLaunch->server_node_id]);
            }
            $gym = $gym->fresh();
        } else {
            // The signup password is only kept (encrypted) so the "your node is
            // ready" email can repeat it. No dedicated node means no such
            // email, so stop carrying a reversible password in gym settings.
            GymNodeReadyNotifier::forgetSignupPassword($gym);
            $gym = $gym->fresh();
        }

        $handoffTargetNode = $waitingForDedicatedNode ? null : $gym->pendingServerNode;
        if ($handoffTargetNode && $gym->server_node_id === null) {
            if (! $handoffTargetNode->can_accept_tenants) {
                // The node picked at signup may have filled up or gone
                // unreachable since. Re-pick a default node rather than
                // leaving the owner stuck on "retry in a few minutes".
                $replacementNode = ServerNode::findBestDefaultForTenant($gym->country ?? null);
                if ($replacementNode && (int) $replacementNode->id !== (int) $handoffTargetNode->id) {
                    \Log::info('Onboarding handoff re-picked the regional node', [
                        'gym_id' => $gym->id,
                        'from_node_id' => $handoffTargetNode->id,
                        'to_node_id' => $replacementNode->id,
                    ]);
                    $gym->update(['pending_server_node_id' => $replacementNode->id]);
                    $gym = $gym->fresh();
                    $handoffTargetNode = $gym->pendingServerNode;
                }
            }

            if (! $handoffTargetNode->can_accept_tenants) {
                return redirect()->route('owner.onboarding.show')
                    ->with('error', 'Your target regional node is not available right now. Please retry in a few minutes.');
            }
        }

        $pendingTrialDays = (int) data_get($gym->settings, 'onboarding.pending_trial_days', 14);
        $trialDays = $pendingTrialDays > 0 ? $pendingTrialDays : 14;

        $stripeTrialEndsAt = null;
        if ($user->onboarding_checkout_completed_at !== null) {
            $subscriptionProvisioning = $this->ensureOnboardingStripeSubscription(
                owner: $user,
                gym: $gym,
                trialDays: $trialDays,
                stripeBillingConfig: $stripeBillingConfig,
                packageAddonBilling: $packageAddonBilling,
            );

            if (! ($subscriptionProvisioning['success'] ?? false)) {
                $message = (string) ($subscriptionProvisioning['message'] ?? 'Unable to prepare billing subscription. Please retry.');

                return redirect()->route('owner.onboarding.show')
                    ->with(LocalBillingSetupNotice::flashKey($message), $message);
            }

            $trialEndValue = $subscriptionProvisioning['trial_ends_at'] ?? null;
            if ($trialEndValue instanceof \Illuminate\Support\Carbon) {
                $stripeTrialEndsAt = $trialEndValue;
            }
        }

        $trialEndsAt = $stripeTrialEndsAt ?? now()->addDays($trialDays);

        $planState = $keepsStoredPlanState ? [] : [
            'subscription_status' => User::ACCOUNT_STATUS_ACTIVE_TRIAL,
            'trial_ends_at' => $trialEndsAt,
            'subscription_ends_at' => $trialEndsAt,
        ];

        $gym->update($planState + [
            'is_active' => true,
            'activated_at' => $gym->activated_at ?? now(),
        ]);

        $gym = $gym->fresh();

        // The handoff copies the owner's row to the regional node as it stands,
        // so the owner is marked finished before the move. Marked afterwards,
        // the node's copy stayed in setup and sent the owner back through the
        // wizard there.
        $ownerStateBeforeFinish = $user->only(['account_status', 'onboarding_completed_at', 'is_active']);
        $user->update([
            'account_status' => User::ACCOUNT_STATUS_ACTIVE_TRIAL,
            'onboarding_completed_at' => now(),
            'is_active' => true,
        ]);

        if ($handoffTargetNode && $gym->server_node_id === null) {
            $handoffError = null;
            try {
                $result = $tenantMigration->migrate($gym, $handoffTargetNode);
                if (! ($result['success'] ?? false)) {
                    $handoffError = (string) ($result['message'] ?? 'unknown error');
                }
            } catch (\Throwable $e) {
                $handoffError = $e->getMessage();
            }

            $gym = $gym->fresh();

            if ($handoffError !== null) {
                // A move can fail after the switch-over (the old copy could not
                // be cleared). The gym is then live on the node with the owner
                // finished there, so setup carries on. Any earlier failure puts
                // the owner back in setup so Finish can be pressed again.
                if ((int) $gym->server_node_id !== (int) $handoffTargetNode->id) {
                    $user->update($ownerStateBeforeFinish);

                    return redirect()->route('owner.onboarding.show')
                        ->with('error', 'Regional handoff failed: '.$handoffError.'. Please retry.');
                }

                Log::warning('Onboarding handoff moved the gym but did not finish cleanly.', [
                    'gym_id' => $gym->id,
                    'node_id' => $handoffTargetNode->id,
                    'reason' => $handoffError,
                ]);
            }

            $gym->update(['pending_server_node_id' => null]);
            $gym = $gym->fresh();

            $handoffTargetNode = $gym->serverNode;
        }

        data_set($wizard, 'completed', true);
        data_set($wizard, 'completed_at', now()->toIso8601String());
        $this->persistWizardState($gym, $wizard);

        $owner = $user->fresh();
        $gym = $gym->fresh();

        $this->sendMembershipActivatedEmails(
            request: $request,
            owner: $owner,
            gym: $gym,
            trialDays: $this->trialDaysRemainingForDisplay($trialEndsAt),
            trialEndsAt: $trialEndsAt,
            onTrial: ! $keepsStoredPlanState,
        );

        try {
            $billingSync->syncToAdmin($gym);
        } catch (\Throwable) {
            // Non-fatal for owner UX.
        }

        if ($handoffTargetNode && $handoffTargetNode instanceof ServerNode && ! $handoffTargetNode->is_admin_node) {
            return $this->redirectOwnerToNodeAfterHandoff($request, $owner, $gym, $handoffTargetNode);
        }

        $message = $keepsStoredPlanState
            ? 'Onboarding complete.'
            : 'Onboarding complete. Your trial is now active until '.$trialEndsAt->format('F j, Y').'.';
        if ($waitingForDedicatedNode) {
            $message .= ' Your own server is being set up now — this usually takes 10 to 20 minutes. We will email you the sign-in link when it is ready.';
        }

        return redirect()->route('dashboard')->with('success', $message);
    }

    /**
     * @return array{success: bool, message?: string, trial_ends_at?: \Illuminate\Support\Carbon|null}
     */
    private function ensureOnboardingStripeSubscription(
        User $owner,
        Gym $gym,
        int $trialDays,
        StripeBillingConfigService $stripeBillingConfig,
        PackageAddonBillingService $packageAddonBilling,
    ): array {
        $existingSubscriptionId = trim((string) ($gym->stripe_subscription_id ?? ''));
        if ($existingSubscriptionId !== '') {
            $addonActivation = $this->activateOnboardingPackageAddons($gym, $packageAddonBilling);
            if (! ($addonActivation['success'] ?? false)) {
                return $addonActivation;
            }

            return [
                'success' => true,
                'trial_ends_at' => $gym->subscription_ends_at instanceof \Illuminate\Support\Carbon
                    ? $gym->subscription_ends_at->copy()
                    : null,
            ];
        }

        $selectedPackage = $gym->effectiveGymPackage();
        if (! $selectedPackage instanceof GymPackage) {
            return [
                'success' => false,
                'message' => 'Selected package could not be resolved for recurring billing.',
            ];
        }

        $stripePriceId = $selectedPackage->stripePriceIdFor($gym->resolvedBillingCurrency());
        if ($stripePriceId === '') {
            return [
                'success' => false,
                'message' => 'Selected package is missing Stripe recurring price configuration.',
            ];
        }

        $stripeCustomerId = trim((string) ($gym->stripe_customer_id ?? ''));
        $stripePaymentMethodId = trim((string) ($owner->stripe_payment_method_id ?? ''));

        if ($stripeCustomerId === '' || $stripePaymentMethodId === '') {
            return [
                'success' => false,
                'message' => 'Recurring billing could not be prepared because customer/payment method details are missing.',
            ];
        }

        $stripeConfig = $stripeBillingConfig->resolveConfig();
        if (! (bool) ($stripeConfig['billing_enabled'] ?? false) || trim((string) ($stripeConfig['secret'] ?? '')) === '') {
            return [
                'success' => false,
                'message' => 'Stripe billing is not configured for recurring subscriptions yet.',
            ];
        }

        Stripe::setApiKey((string) $stripeConfig['secret']);

        $subscriptionPayload = [
            'customer' => $stripeCustomerId,
            'default_payment_method' => $stripePaymentMethodId,
            'items' => [[
                'price' => $stripePriceId,
            ]],
            'metadata' => [
                'flow' => 'gym_owner_onboarding',
                'gym_id' => (string) $gym->id,
                // The same on every node, so Stripe's webhook finds this gym after a move.
                'gym_uuid' => (string) $gym->uuid,
                'package_id' => (string) $selectedPackage->id,
            ],
        ];

        if ($trialDays > 0) {
            $subscriptionPayload['trial_period_days'] = $trialDays;
        }

        try {
            $this->prepareStripePaymentMethodForSubscription($stripeCustomerId, $stripePaymentMethodId);

            $subscription = StripeSubscription::create($subscriptionPayload);
        } catch (\Throwable $e) {
            \Log::error('Failed to create recurring Stripe subscription during onboarding completion', [
                'gym_id' => $gym->id,
                'owner_user_id' => $owner->id,
                'customer_id' => $stripeCustomerId,
                'payment_method_id' => $stripePaymentMethodId,
                'price_id' => $stripePriceId,
                'message' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'We could not prepare recurring billing at this time. Please retry in a moment.',
            ];
        }

        $trialEndsAt = \App\Support\Payments\StripeSubscriptionPeriod::currentPeriodEndsAt($subscription);

        $subscriptionStatus = match ((string) ($subscription->status ?? 'trialing')) {
            'active' => 'active',
            default => User::ACCOUNT_STATUS_ACTIVE_TRIAL,
        };

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'onboarding.subscription_provisioned_at', now()->toIso8601String());
        data_set($settings, 'onboarding.subscription_id', (string) ($subscription->id ?? ''));
        data_set($settings, 'onboarding.subscription_status', (string) ($subscription->status ?? 'trialing'));
        data_set($settings, 'onboarding.subscription_price_id', $stripePriceId);

        $gym->update([
            'stripe_subscription_id' => (string) ($subscription->id ?? ''),
            'subscription_status' => $subscriptionStatus,
            'trial_ends_at' => $trialEndsAt,
            'subscription_ends_at' => $trialEndsAt,
            'settings' => $settings,
        ]);

        $addonActivation = $this->activateOnboardingPackageAddons($gym->fresh(), $packageAddonBilling);
        if (! ($addonActivation['success'] ?? false)) {
            return $addonActivation;
        }

        return [
            'success' => true,
            'trial_ends_at' => $trialEndsAt,
        ];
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

    /**
     * @return array{success: bool, message?: string}
     */
    private function activateOnboardingPackageAddons(
        Gym $gym,
        PackageAddonBillingService $packageAddonBilling,
    ): array {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        $storedAddons = $this->storedOnboardingPackageAddons($gym);
        if ($storedAddons === []) {
            return ['success' => true];
        }

        // Leave out picks a later decision overrode (turned off, now in the
        // plan, or already billed), so they are not switched on or charged again.
        $selectedAddons = app(SignupPackageAddonSelection::class)->stillWanted($gym, $storedAddons);

        try {
            if ((string) data_get($settings, 'onboarding.package_addons.status') === 'active') {
                $packageAddonBilling->activateLocalSignupSelections($gym, $selectedAddons);
            } else {
                foreach ($selectedAddons as $addon) {
                    $packageAddonBilling->enable(
                        $gym,
                        (string) $addon['key'],
                        (int) $addon['quantity'],
                    );
                }
            }
        } catch (\Throwable $e) {
            Log::error('Failed to activate onboarding package add-ons', [
                'gym_id' => $gym->id,
                'message' => $e->getMessage(),
            ]);

            $message = 'Selected add-ons could not be activated. Please check the add-on Stripe price configuration and retry.';

            $this->persistOnboardingPackageAddonStatus($gym, 'failed', $message);

            return [
                'success' => false,
                'message' => $message,
            ];
        }

        $this->persistOnboardingPackageAddonStatus($gym, 'active');

        return ['success' => true];
    }

    /**
     * @return array<int, array{key: string, quantity: int}>
     */
    private function storedOnboardingPackageAddons(Gym $gym): array
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        $storedAddons = data_get(
            $settings,
            'onboarding.selected_addons',
            data_get($settings, 'onboarding.initial_payment.selected_addons', [])
        );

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

    private function persistOnboardingPackageAddonStatus(Gym $gym, string $status, ?string $message = null): void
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

    private function redirectOwnerToNodeAfterHandoff(
        Request $request,
        User $owner,
        Gym $gym,
        ServerNode $targetNode
    ): RedirectResponse {
        $targetBaseUrl = rtrim((string) $targetNode->url, '/');
        $legacySsoEnabled = (string) config('cluster.auth_strategy', 'local') === 'legacy_sso';

        if (! $legacySsoEnabled) {
            // The node's own hostname (uk-london-1.gyms.software) is an
            // infrastructure address: it is neither the master host nor a
            // tenant host, so /gym/login is not routed there and 404s. Send the
            // owner to the gym's own host, which Cloudflare points at this node.
            $tenantBaseUrl = $this->tenantBaseUrlForGym($gym);

            if ($tenantBaseUrl === null) {
                Log::warning('Onboarding handoff could not resolve a tenant host for the gym; falling back to the master sign-in page.', [
                    'gym_id' => $gym->id,
                    'node_id' => $targetNode->id,
                ]);
            }

            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($tenantBaseUrl === null) {
                return redirect()->route('gym.login');
            }

            return redirect()->away($tenantBaseUrl.'/gym/login');
        }

        $token = encrypt([
            'proxy_auth' => true,
            'trace_id' => (string) Str::uuid(),
            'token_id' => (string) Str::uuid(),
            'user_uuid' => $owner->uuid,
            'user_email' => $owner->email,
            'user_name' => $owner->name,
            'user_first_name' => $owner->first_name ?? '',
            'user_last_name' => $owner->last_name ?? '',
            'user_role' => $owner->role,
            'user_gym_uuid' => $gym->uuid,
            'user_is_active' => true,
            'issued_at' => now()->timestamp,
            'expires_at' => now()->addMinutes(5)->timestamp,
            'nonce' => Str::random(16),
        ]);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $callbackUrl = $targetBaseUrl.'/auth/cluster/callback?'.http_build_query([
            'token' => $token,
        ]);

        return redirect()->away($callbackUrl);
    }

    /**
     * The public origin a gym's own pages are served from, or null when the gym
     * has no host of its own yet. Mirrors the hosts TenantHostResolver accepts
     * as tenant hosts, so anything returned here can serve /gym/login.
     */
    private function tenantBaseUrlForGym(Gym $gym): ?string
    {
        return $gym->tenantBaseUrl();
    }

    private function trialDaysRemainingForDisplay(\Illuminate\Support\Carbon $trialEndsAt): int
    {
        return max(1, (int) now()->startOfDay()->diffInDays($trialEndsAt->copy()->startOfDay(), false));
    }

    private function sendMembershipActivatedEmails(
        Request $request,
        User $owner,
        Gym $gym,
        int $trialDays,
        \Illuminate\Support\Carbon $trialEndsAt,
        bool $onTrial = true,
    ): void {
        $selectedPackage = $gym->effectiveGymPackage();
        $packageName = trim((string) ($selectedPackage?->name ?? ''));
        if ($packageName === '') {
            $selectedPackageId = (int) data_get($gym->settings, 'onboarding.selected_package_id', 0);
            $packageName = $selectedPackageId > 0 ? ('Package #'.$selectedPackageId) : 'Selected package';
        }

        $details = [
            'package_name' => $packageName,
            'trial_days' => $trialDays,
            'trial_ends_at' => $trialEndsAt->format('F j, Y'),
            'on_trial' => $onTrial,
            'plan_status' => ucfirst(str_replace('_', ' ', (string) $gym->subscription_status)),
            'activated_at' => now()->toIso8601String(),
            'dashboard_url' => $this->buildAbsoluteUrl($request, route('dashboard', absolute: false)),
            'billing_url' => $this->buildAbsoluteUrl($request, route('settings.billing', absolute: false)),
        ];

        $logoUrl = $this->brandLogoUrl($request);

        $ownerEmail = trim((string) $owner->email);
        if (filter_var($ownerEmail, FILTER_VALIDATE_EMAIL)) {
            try {
                Mail::to($ownerEmail)->send(new MembershipActivatedMail(
                    gym: $gym,
                    owner: $owner,
                    recipientType: 'owner',
                    details: $details,
                    logoUrl: $logoUrl,
                ));
            } catch (\Throwable $e) {
                \Log::warning('Failed to send owner membership activated email', [
                    'owner_user_id' => $owner->id,
                    'owner_email' => $ownerEmail,
                    'gym_id' => $gym->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $adminRecipients = User::query()
            ->withoutGlobalScope('gym')
            ->where('role', 'software_admin')
            ->whereNull('deleted_at')
            ->get(['id', 'email', 'first_name', 'last_name', 'name']);

        $seenAdminEmails = [];
        foreach ($adminRecipients as $admin) {
            $adminEmail = trim((string) $admin->email);
            if (! filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            $adminEmailKey = mb_strtolower($adminEmail);
            if (in_array($adminEmailKey, $seenAdminEmails, true)) {
                continue;
            }
            $seenAdminEmails[] = $adminEmailKey;

            try {
                Mail::to($adminEmail)->send(new MembershipActivatedMail(
                    gym: $gym,
                    owner: $owner,
                    recipientType: 'admin',
                    details: $details,
                    logoUrl: $logoUrl,
                ));
            } catch (\Throwable $e) {
                \Log::warning('Failed to send admin membership activated email', [
                    'admin_user_id' => $admin->id,
                    'admin_email' => $adminEmail,
                    'owner_user_id' => $owner->id,
                    'gym_id' => $gym->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }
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

    private function buildAbsoluteUrl(Request $request, string $url): string
    {
        if (str_starts_with($url, 'https://') || str_starts_with($url, 'http://')) {
            return $url;
        }

        return rtrim((string) $request->getSchemeAndHttpHost(), '/').'/'.ltrim($url, '/');
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Turn the plan rows from the wizard into real membership plans.
     *
     * Rows carrying an id update the plan they name, so re-saving the step edits
     * plans instead of stacking up duplicates. Deleting a plan is left to the
     * plans page, where member counts are visible.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return int  How many plans the gym has after saving.
     */
    private function saveOnboardingPlans(Gym $gym, array $rows): int
    {
        $existingById = MembershipPlan::query()
            ->where('gym_id', $gym->id)
            ->get()
            ->keyBy('id');

        $displayOrder = 0;
        $currency = strtoupper(trim((string) ($gym->currency ?: 'GBP')));

        foreach ($rows as $row) {
            $billingPeriod = MembershipPlan::normalizeBillingPeriod((string) ($row['billing_period'] ?? 'monthly')) ?? 'monthly';
            $isPerSession = $billingPeriod === 'per_session';

            $attributes = [
                'gym_id' => $gym->id,
                'name' => trim((string) $row['name']),
                'price' => (float) $row['price'],
                'billing_period' => $billingPeriod,
                'currency' => $currency,
                'display_order' => $displayOrder++,
                // Per-session plans are a single visit, so they never renew.
                // MembershipController::storePlan applies the same rule.
                'auto_renew' => ! $isPerSession,
                'billing_interval' => 1,
                'commitment_type' => $isPerSession
                    ? MembershipPlan::COMMITMENT_ONE_OFF
                    : MembershipPlan::COMMITMENT_ROLLING,
                'minimum_contract_months' => null,
            ];

            $planId = isset($row['id']) ? (int) $row['id'] : 0;
            $existing = $planId > 0 ? $existingById->get($planId) : null;

            if ($existing instanceof MembershipPlan) {
                $existing->update($attributes);

                continue;
            }

            MembershipPlan::create($attributes + [
                'is_active' => true,
                'is_visible' => true,
            ]);
        }

        return MembershipPlan::query()->where('gym_id', $gym->id)->count();
    }

    private function wizardState(Gym $gym): array
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        $wizard = data_get($settings, 'owner_onboarding_wizard', []);

        return is_array($wizard) ? $wizard : [];
    }

    /**
     * @param  array<string, mixed>  $wizard
     */
    private function persistWizardState(Gym $gym, array $wizard): void
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'owner_onboarding_wizard', $wizard);
        $gym->update(['settings' => $settings]);
    }

    /**
     * @param  array<string, mixed>  $wizard
     */
    private function completedSteps(array $wizard): int
    {
        $flags = array_map(
            fn (string $step): bool => (bool) data_get($wizard, $step.'.completed', false),
            self::REQUIRED_ONBOARDING_STEPS,
        );

        return count(array_filter($flags));
    }

    private function platformHostname(string $subdomain): string
    {
        return trim($subdomain, '.').'.'.$this->platformBaseDomain();
    }

    private function platformBaseDomain(): string
    {
        $baseDomain = trim((string) Setting::get('mail.mailcow.inbound.platform_domain', 'gyms.software'), '.');

        return $baseDomain !== '' ? $baseDomain : 'gyms.software';
    }

    /**
     * A starting point for the subdomain field, taken from the gym name and only
     * offered while it is still free.
     */
    private function suggestedSubdomain(Gym $gym): string
    {
        $existing = mb_strtolower(trim((string) $gym->subdomain));
        if ($existing !== '') {
            return $existing;
        }

        $suggestion = mb_substr(trim(Str::slug((string) $gym->name), '-'), 0, 63);
        if ($suggestion === '' || ! preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/', $suggestion)) {
            return '';
        }

        $taken = Gym::query()
            ->where('id', '!=', $gym->id)
            ->whereRaw('LOWER(subdomain) = ?', [$suggestion])
            ->exists();

        return $taken || PlatformSubdomains::isReserved($suggestion) ? '' : $suggestion;
    }

    /**
     * @param  array<string, mixed>  $wizard
     * @return array{0: array<string, mixed>, 1: bool, 2: bool}
     */
    private function completeDomainEmailStepFromExistingProvisioning(Gym $gym, array $wizard): array
    {
        $subdomain = mb_strtolower(trim((string) $gym->subdomain));
        $senderEmail = trim((string) data_get($gym->settings, 'mail.managed_sender.address', ''));

        if (
            $subdomain === ''
            || $senderEmail === ''
            || (string) data_get($gym->settings, 'mail.managed_sender.status', '') !== 'provisioned'
        ) {
            return [$wizard, false, false];
        }

        $customDomain = trim((string) ($gym->custom_domain ?? ''), '.');
        $catchAllMailbox = '';
        if ($customDomain !== '') {
            $catchAllMailbox = trim((string) (
                data_get($gym->settings, 'mailcow.provisioning.reply_mailbox')
                ?: data_get($gym->settings, 'mailcow.provisioning.catch_all_alias.goto', '')
            ));

            if (
                $catchAllMailbox === ''
                || (string) data_get($gym->settings, 'mailcow.provisioning.status', '') !== 'provisioned'
            ) {
                return [$wizard, false, false];
            }
        }

        $before = $wizard;

        data_set($wizard, 'domain_email.completed', true);
        data_set($wizard, 'domain_email.subdomain', $subdomain);
        data_set($wizard, 'domain_email.hostname', $this->platformHostname($subdomain));
        data_set($wizard, 'domain_email.sender_email', $senderEmail);
        if ($catchAllMailbox !== '') {
            data_set($wizard, 'domain_email.catch_all_mailbox', $catchAllMailbox);
        }
        if (trim((string) data_get($wizard, 'domain_email.completed_at', '')) === '') {
            data_set($wizard, 'domain_email.completed_at', now()->toIso8601String());
        }

        return [$wizard, true, $wizard !== $before];
    }

    /**
     * The managed sender prefix derived from a subdomain, suffixed until it is
     * free. Mailcow local parts allow letters and digits only, so hyphens in the
     * subdomain are dropped.
     */
    private function availableManagedSenderPrefix(string $subdomain, int $ignoreGymId): string
    {
        $base = mb_strtolower(preg_replace('/[^A-Za-z0-9]/', '', $subdomain) ?? '');
        $base = mb_substr($base !== '' ? $base : 'gym', 0, 40);

        if (! $this->managedSenderLocalPartExists($base.'gym', $ignoreGymId)) {
            return $base;
        }

        for ($suffix = 2; $suffix <= 99; $suffix++) {
            $candidate = $base.$suffix;
            if (! $this->managedSenderLocalPartExists($candidate.'gym', $ignoreGymId)) {
                return $candidate;
            }
        }

        return $base.Str::lower(Str::random(6));
    }

    private function managedSenderLocalPartExists(string $localPart, int $ignoreGymId): bool
    {
        $needle = mb_strtolower(trim($localPart));
        if ($needle === '') {
            return false;
        }

        return Gym::query()
            ->where('id', '!=', $ignoreGymId)
            ->get(['id', 'settings'])
            ->contains(function (Gym $gym) use ($needle): bool {
                $stored = mb_strtolower(trim((string) data_get($gym->settings, 'mail.managed_sender.local_part', '')));

                return $stored !== '' && $stored === $needle;
            });
    }
}
