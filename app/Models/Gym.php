<?php

namespace App\Models;

use App\Services\GymDirectorySyncService;
use App\Services\GymPackageCatalogService;
use App\Services\MailcowProvisioningService;
use App\Support\Billing\PlatformCurrency;
use App\Services\Offline\OfflineEntitlements;
use App\Services\Offline\OfflineMode;
use App\Services\PackageAddonConfigService;
use App\Services\StripeTerminalSplashScreenService;
use App\Services\TenantProvisioningService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class Gym extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'uuid',
        'gym_network_id',
        'tenant_database',
        'gym_package_id',
        'server_node_id',
        'pending_server_node_id',
        'name',
        'slug',
        'subdomain',
        'cloudflare_hostname_id',
        'custom_domain',
        'custom_domain_hostname_id',
        'description',
        'email',
        'phone',
        'website',
        'address_line_1',
        'address_line_2',
        'city',
        'county',
        'postcode',
        'country',
        'logo_path',
        'logo_light_path',
        'banner_path',
        'primary_color',
        'secondary_color',
        'settings',
        'kiosk_settings',
        'notification_settings',
        'opening_hours',
        'timezone',
        'currency',
        'billing_currency',
        'locale',
        'subscription_status',
        'trial_ends_at',
        'subscription_ends_at',
        'stripe_customer_id',
        'stripe_subscription_id',
        'mailcast_workspace_id',
        'mailcast_workspace_slug',
        'mailcast_workspace_api_token_encrypted',
        'is_active',
        'activated_at',
        'deactivated_at',
    ];

    /**
     * Kept out of arrays and JSON: a short PIN's hash is quick to guess offline.
     */
    protected $hidden = [
        'kiosk_admin_pin_hash',
    ];

    /**
     * The attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'kiosk_settings' => 'array',
            'notification_settings' => 'array',
            'opening_hours' => 'array',
            'is_active' => 'boolean',
            'trial_ends_at' => 'datetime',
            'subscription_ends_at' => 'datetime',
            'activated_at' => 'datetime',
            'deactivated_at' => 'datetime',
            'kiosk_admin_pin_set_at' => 'datetime',
        ];
    }

    /**
     * Boot the model.
     */
    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Gym $gym) {
            if (empty($gym->uuid)) {
                $gym->uuid = (string) Str::uuid();
            }
            if (empty($gym->slug)) {
                $baseSlug = Str::slug($gym->name);
                // resolveRouteBinding() reads an all-digit value as a gym id, so a
                // slug like "247" would open the gym with that id instead.
                if (ctype_digit($baseSlug)) {
                    $baseSlug = 'gym-'.$baseSlug;
                }
                $slug = $baseSlug;
                $suffix = 2;
                while (static::withTrashed()->where('slug', $slug)->exists()) {
                    $slug = $baseSlug.'-'.$suffix;
                    $suffix++;
                }
                $gym->slug = $slug;
            }

            // Ensure we always have a stable tenant schema name for multi-db setups.
            // This is also used by the cluster tenant migration flow.
            if (empty($gym->tenant_database)) {
                $gym->tenant_database = 'gym_'.str_replace('-', '', (string) $gym->uuid);
            }

            if (empty($gym->subscription_status)) {
                $gym->subscription_status = 'trial';
            }

            if ($gym->subscription_status === 'trial' && $gym->trial_ends_at === null) {
                $gym->trial_ends_at = now()->addMonthNoOverflow();
            }
        });

        // A custom domain that is changed, removed or added back has to serve the
        // gym over HTTPS again before the platform subdomain is sent to it (see
        // CanonicalHostRedirect). It may have been removed because its DNS or
        // certificate broke. Cleared in the same save, so no extra sync runs.
        static::updating(function (Gym $gym): void {
            if (! $gym->isDirty('custom_domain')
                || $gym->isDirty('custom_domain_live_host')
                || ! array_key_exists('custom_domain_live_host', $gym->getAttributes())) {
                return;
            }

            $normalize = static fn (mixed $domain): string => strtolower(trim((string) $domain, " \t\n\r\0\x0B."));
            if ($normalize($gym->getOriginal('custom_domain')) !== $normalize($gym->custom_domain)) {
                $gym->custom_domain_live_host = null;
            }
        });

        // Keep the admin node's gym directory in sync when gyms are created/changed
        // on client nodes.
        static::created(function (Gym $gym): void {
            app(GymDirectorySyncService::class)->syncToAdmin($gym);
            app(MailcowProvisioningService::class)->autoProvisionTenantDomain($gym);
        });

        static::updated(function (Gym $gym): void {
            app(GymDirectorySyncService::class)->syncToAdmin($gym);
            if ($gym->wasChanged('custom_domain')) {
                app(MailcowProvisioningService::class)->autoProvisionTenantDomain($gym);
            }
            // The card readers' idle screens are drawn from the logo.
            if ($gym->wasChanged(['logo_path', 'logo_light_path'])) {
                StripeTerminalSplashScreenService::applyLogoLater($gym);
            }
            // Members are charged in their plan's currency, but the owner sees
            // plan prices in the gym's. General, Localization and Billing
            // settings can all change the gym's currency, so the plans follow
            // it here or a euro gym would keep charging in pounds. Plans that
            // members still pay on in the old currency are not moved (their
            // mandates and cards would be charged in a currency they never
            // agreed to); a warning names them for manual review.
            if ($gym->wasChanged('currency')) {
                try {
                    MembershipPlan::followGymCurrency($gym);
                } catch (\Throwable $e) {
                    Log::warning('Could not move membership plans to the gym currency', [
                        'gym_id' => $gym->id,
                        'currency' => $gym->currency,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
            // The monthly charge for an SMS number is an item on the gym's
            // subscription. Once the gym is off that subscription (it ended,
            // or a new one replaced it) nothing bills the number, so it is
            // switched off until the owner turns it back on.
            if ($gym->wasChanged('stripe_subscription_id')
                && trim((string) $gym->getOriginal('stripe_subscription_id')) !== '') {
                try {
                    GymSmsAddon::switchOffNumberBilledOnOldSubscription($gym);
                } catch (\Throwable $e) {
                    Log::warning('Could not switch off the SMS number after the gym left its subscription', [
                        'gym_id' => $gym->id,
                        'error' => $e->getMessage(),
                    ]);
                }
                // Paid package add-ons are items on that subscription too.
                try {
                    GymPackageAddon::releaseBilledOnOldSubscription($gym);
                    // This instance may already have answered from the old rows.
                    $gym->featureMemo = [];
                    $gym->activePackageAddonMemo = null;
                } catch (\Throwable $e) {
                    Log::warning('Could not release the package add-ons after the gym left its subscription', [
                        'gym_id' => $gym->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        });

        static::deleted(function (Gym $gym): void {
            app(GymDirectorySyncService::class)->syncToAdmin($gym);

            try {
                $result = app(TenantProvisioningService::class)->deleteGymCloudflareRouting($gym);
                if (! ($result['success'] ?? false)) {
                    Log::warning('Cloudflare routing cleanup failed after gym deletion', [
                        'gym_id' => $gym->id,
                        'gym_uuid' => $gym->uuid,
                        'subdomain' => $gym->subdomain,
                        'message' => $result['message'] ?? null,
                    ]);
                }
            } catch (\Throwable $exception) {
                Log::warning('Cloudflare routing cleanup crashed after gym deletion', [
                    'gym_id' => $gym->id,
                    'gym_uuid' => $gym->uuid,
                    'subdomain' => $gym->subdomain,
                    'message' => $exception->getMessage(),
                ]);
            }
        });

        static::restored(function (Gym $gym): void {
            app(GymDirectorySyncService::class)->syncToAdmin($gym);
        });
    }

    public function gymNetwork()
    {
        return $this->belongsTo(GymNetwork::class, 'gym_network_id');
    }

    public function gymPackage(): BelongsTo
    {
        return $this->belongsTo(GymPackage::class);
    }

    public function serverNode(): BelongsTo
    {
        return $this->belongsTo(ServerNode::class);
    }

    public function pendingServerNode(): BelongsTo
    {
        return $this->belongsTo(ServerNode::class, 'pending_server_node_id');
    }

    /**
     * The gym's custom domain once it has served the gym over HTTPS, otherwise
     * an empty string. An admin saves the domain before the owner has added
     * the DNS records, so links in emails and QR codes must stay on the
     * platform subdomain until then. Same rule as TenantHostResolver: the
     * host CanonicalHostRedirect recorded has to match the saved domain.
     */
    public function liveCustomDomain(): string
    {
        $normalize = static fn (mixed $domain): string => strtolower(trim((string) $domain, " \t\n\r\0\x0B."));

        $customDomain = $normalize($this->custom_domain);
        if ($customDomain === '' || ! array_key_exists('custom_domain_live_host', $this->getAttributes())) {
            return '';
        }

        return $normalize($this->custom_domain_live_host) === $customDomain ? $customDomain : '';
    }

    /**
     * The public origin this gym's own pages are served from (custom domain
     * once it is live, else subdomain on the platform base domain), or null
     * when it has no host of its own yet. Mirrors the hosts TenantHostResolver
     * accepts as tenant hosts, so anything returned here can serve /gym/login.
     */
    public function tenantBaseUrl(): ?string
    {
        $normalize = static function (string $value): string {
            $value = trim($value);
            if ($value === '') {
                return '';
            }
            if (str_contains($value, '://')) {
                $host = parse_url($value, PHP_URL_HOST);
                $value = is_string($host) ? $host : '';
            }

            return mb_strtolower(trim($value, "/. \t\n\r\0\x0B"));
        };

        $liveCustomDomain = $normalize($this->liveCustomDomain());
        if ($liveCustomDomain !== '') {
            return 'https://'.$liveCustomDomain;
        }

        $subdomain = $normalize((string) ($this->subdomain ?? ''));
        try {
            $baseDomainSetting = Setting::get('cluster.cloudflare.base_domain', config('cluster.cloudflare.base_domain', ''));
        } catch (\Throwable) {
            $baseDomainSetting = config('cluster.cloudflare.base_domain', '');
        }
        $baseDomain = $normalize((string) ($baseDomainSetting ?? ''));

        if ($subdomain !== '' && $baseDomain !== '') {
            return 'https://'.$subdomain.'.'.$baseDomain;
        }

        // No subdomain to fall back on: the custom domain is the only address
        // this gym has, live or not.
        $customDomain = $normalize((string) ($this->custom_domain ?? ''));
        if ($customDomain !== '') {
            return 'https://'.$customDomain;
        }

        return null;
    }

    /**
     * Launches that provisioned (or are provisioning) this gym's own node.
     */
    public function nodeLaunches(): HasMany
    {
        return $this->hasMany(ServerNodeLaunch::class, 'gym_id');
    }

    /**
     * The most recent dedicated-node launch for this gym, if any.
     */
    public function latestNodeLaunch(): ?ServerNodeLaunch
    {
        return $this->nodeLaunches()->latest('id')->first();
    }

    public function effectiveGymPackage(): ?GymPackage
    {
        // The PC in the gym has no package tables and cannot reach the admin
        // node. It uses what the gym's server last said the package is, and
        // with nothing on record it has none, so kiosk features stay off.
        if (app(OfflineMode::class)->isHub()) {
            return app(OfflineEntitlements::class)->package($this);
        }

        $effectivePackageId = $this->resolveEffectiveGymPackageId();
        $cacheIdRelation = '__effective_gym_package_id';
        $cachePackageRelation = '__effective_gym_package';

        if (
            $this->relationLoaded($cacheIdRelation)
            && $this->relationLoaded($cachePackageRelation)
            && $this->getRelation($cacheIdRelation) === $effectivePackageId
        ) {
            $cached = $this->getRelation($cachePackageRelation);

            return $cached instanceof GymPackage ? $cached : null;
        }

        if ($effectivePackageId === null) {
            $this->setRelation($cacheIdRelation, null);
            $this->setRelation($cachePackageRelation, null);

            return null;
        }

        $isAdminNode = (string) config('cluster.node_role', 'admin') === 'admin';
        $package = null;

        if (! $package) {
            try {
                $package = app(GymPackageCatalogService::class)->findPackageById($effectivePackageId);
            } catch (\Throwable $e) {
                Log::warning('Unable to resolve effective gym package from catalog', [
                    'gym_id' => $this->id,
                    'effective_package_id' => $effectivePackageId,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        if (! $package && $isAdminNode) {
            $gymPackageId = $this->normalizePositiveInt($this->gym_package_id);
            if ($gymPackageId !== null && $gymPackageId === $effectivePackageId) {
                $candidate = $this->relationLoaded('gymPackage')
                    ? $this->getRelation('gymPackage')
                    : $this->gymPackage;

                if ($candidate instanceof GymPackage && (int) $candidate->id === $effectivePackageId) {
                    $package = $candidate;
                }
            }

            if (! $package) {
                $package = GymPackage::query()->find($effectivePackageId);
            }
        }

        $this->setRelation($cacheIdRelation, $effectivePackageId);
        $this->setRelation($cachePackageRelation, $package instanceof GymPackage ? $package : null);

        return $package instanceof GymPackage ? $package : null;
    }

    protected function resolveEffectiveGymPackageId(): ?int
    {
        $settings = is_array($this->settings) ? $this->settings : [];

        $networkPackageIdFromSettings = $this->normalizePositiveInt(
            data_get($settings, 'package_assignment.gym_network_package_id')
        );
        $networkPackageIdFromRelation = $this->gym_network_id
            ? $this->normalizePositiveInt($this->gymNetwork?->gym_package_id)
            : null;
        $gymPackageIdFromSettings = $this->normalizePositiveInt(
            data_get($settings, 'package_assignment.gym_package_id')
        );
        $effectiveFromSettings = $this->normalizePositiveInt(
            data_get($settings, 'package_assignment.effective_package_id')
        );
        $gymPackageIdFromColumn = $this->normalizePositiveInt($this->gym_package_id);

        return $networkPackageIdFromSettings
            ?? $networkPackageIdFromRelation
            ?? $gymPackageIdFromSettings
            ?? $effectiveFromSettings
            ?? $gymPackageIdFromColumn;
    }

    protected function normalizePositiveInt(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $normalized = (int) $value;

        return $normalized > 0 ? $normalized : null;
    }

    /**
     * One kiosk payload asks the same feature questions ten-plus times, and
     * each un-memoized answer re-decodes the settings JSON and re-queries the
     * add-on table. Cleared by refresh(), like the add-on memo below.
     *
     * @var array<string, bool>
     */
    protected array $featureMemo = [];

    public function hasFeature(string $feature): bool
    {
        return $this->featureMemo[$feature] ??= $this->resolveFeature($feature);
    }

    protected function resolveFeature(string $feature): bool
    {
        if (! $this->hasCurrentPlan()) {
            return false;
        }

        $pkg = $this->effectiveGymPackage();
        if (! $pkg) {
            return false;
        }

        $packageAddonConfig = app(PackageAddonConfigService::class);

        // A purchased add-on can unlock any feature it declares, so this is
        // checked before the per-feature rules below rather than inside them.
        if ($this->hasFeatureGrantingAddon($packageAddonConfig, $feature)) {
            return true;
        }

        if (in_array($feature, ['reach', 'reach_enabled'], true)) {
            $packageFeatures = is_array($pkg->features ?? null) ? $pkg->features : [];
            $packageDefinesReach = array_key_exists('reach', $packageFeatures)
                || array_key_exists('reach_enabled', $packageFeatures);

            if ($packageDefinesReach) {
                return $pkg->hasFeature($feature);
            }

            // Transitional fallback so existing gyms do not lose Reach access
            // before their assigned package is updated to define the feature.
            return (bool) $this->getSetting('features.reach_enabled', false);
        }

        $packageFeature = $pkg->hasFeature($feature);

        return match ($feature) {
            'epos', 'kiosk_pos_enabled' => $packageAddonConfig->packageIncludesPos($pkg)
                || $this->hasActivePackageAddon(PackageAddonConfigService::POS)
                || $this->extraKioskAddonQuantity() > 0,
            'kiosk_qr_code' => $packageAddonConfig->packageIncludesAccessMethod($pkg, 'qr')
                || $this->hasActivePackageAddon(PackageAddonConfigService::QR_ACCESS),
            'fingerprint' => $packageAddonConfig->packageIncludesAccessMethod($pkg, 'fingerprint')
                || $this->hasActivePackageAddon(PackageAddonConfigService::FINGERPRINT_ACCESS),
            'kiosk_rfid' => $packageAddonConfig->packageIncludesAccessMethod($pkg, 'rfid')
                || $this->hasActivePackageAddon(PackageAddonConfigService::RFID_ACCESS),
            'kiosk_pin' => $packageFeature
                || $pkg->hasFeature('kiosk')
                || $packageAddonConfig->packageIncludedNonPosKioskLimit($pkg) !== 0,
            default => $packageFeature,
        };
    }

    /**
     * Catalogue add-ons can declare a feature they unlock, so an add-on the gym
     * has bought grants that feature even when the package withholds it.
     */
    protected function hasFeatureGrantingAddon(PackageAddonConfigService $packageAddonConfig, string $feature): bool
    {
        // A hub only has the built-in add-on list, so it goes by what the
        // gym's server said each of the gym's add-ons unlocks.
        $addonKeys = app(OfflineMode::class)->isHub()
            ? app(OfflineEntitlements::class)->addonKeysGrantingFeature($this, $feature)
            : $packageAddonConfig->keysGrantingFeature($feature);

        foreach ($addonKeys as $addonKey) {
            if ($this->hasActivePackageAddon($addonKey)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A gym that signed up and has not picked a plan yet. Its country is
     * still the table default, not something the owner has said, so it does
     * not say what currency to quote.
     */
    public function awaitingFirstPackage(): bool
    {
        return (int) ($this->gym_package_id ?? 0) <= 0
            && in_array(strtolower(trim((string) ($this->subscription_status ?? ''))), ['', 'none'], true);
    }

    /**
     * The country's platform currency for a gym that is past signup, or null.
     */
    public function countryBillingCurrency(): ?string
    {
        if ($this->awaitingFirstPackage()) {
            return null;
        }

        $country = strtoupper(trim((string) ($this->country ?? '')));

        return preg_match('/^[A-Z]{2}$/', $country) ? PlatformCurrency::forCountry($country) : null;
    }

    /**
     * The platform currency this gym is billed in. billing_currency is the
     * answer once the gym has paid. Before that the gym's country decides
     * for a gym on a plan, and only then the package's base currency — which
     * is USD for the whole catalogue, so it must not come before the gym's
     * own country.
     */
    public function resolvedBillingCurrency(): ?string
    {
        // Every step answers in a platform currency. Anything else (a gym that
        // bills its members in JPY, say) is billed in USD.
        $explicit = trim((string) ($this->billing_currency ?? ''));
        if ($explicit !== '') {
            return PlatformCurrency::normalize($explicit);
        }

        $countryCurrency = $this->countryBillingCurrency();
        if ($countryCurrency !== null) {
            return $countryCurrency;
        }

        $packageCurrency = trim((string) ($this->effectiveGymPackage()?->currency ?? ''));
        if ($packageCurrency !== '') {
            return PlatformCurrency::normalize($packageCurrency);
        }

        $legacyCurrency = trim((string) ($this->currency ?? ''));

        return $legacyCurrency !== '' ? PlatformCurrency::normalize($legacyCurrency) : null;
    }

    public function isBilledInGbp(): bool
    {
        return $this->resolvedBillingCurrency() === 'GBP';
    }

    public function hasCurrentPlan(): bool
    {
        $pkg = $this->effectiveGymPackage();
        if (! $pkg) {
            return false;
        }

        $subscriptionStatus = (string) $this->subscription_status;
        if ($subscriptionStatus === 'none') {
            return $this->hasActivePaidSignupTrial();
        }

        if (in_array($subscriptionStatus, ['cancelled', 'expired', 'unpaid', 'incomplete'], true)) {
            return false;
        }

        if ($subscriptionStatus === 'cancelling'
            && $this->subscription_ends_at
            && $this->subscription_ends_at->isPast()) {
            return false;
        }

        if (in_array($subscriptionStatus, ['trial', 'active_trial'], true)
            && $this->trial_ends_at
            && $this->trial_ends_at->isPast()) {
            return false;
        }

        return true;
    }

    public function paidSignupTrialEndsAt(): ?\Illuminate\Support\Carbon
    {
        $settings = is_array($this->settings) ? $this->settings : [];
        if ((string) data_get($settings, 'onboarding.initial_payment.status') !== 'paid') {
            return null;
        }

        $paidAt = data_get($settings, 'onboarding.initial_payment.paid_at')
            ?: data_get($settings, 'onboarding.initial_payment.created_at');
        if (! is_string($paidAt) || trim($paidAt) === '') {
            return null;
        }

        try {
            $trialDays = max(1, (int) data_get($settings, 'onboarding.pending_trial_days', 14));

            return \Illuminate\Support\Carbon::parse($paidAt)->addDays($trialDays);
        } catch (\Throwable) {
            return null;
        }
    }

    private function hasActivePaidSignupTrial(): bool
    {
        $trialEndsAt = $this->paidSignupTrialEndsAt();

        return $trialEndsAt !== null && $trialEndsAt->isFuture();
    }

    public function isNoCurrentPlan(): bool
    {
        return ! $this->hasCurrentPlan();
    }

    /**
     * Whether a Stripe subscription bills this gym for its platform package.
     */
    public function hasPlatformStripeSubscription(): bool
    {
        return trim((string) ($this->stripe_subscription_id ?? '')) !== '';
    }

    /**
     * An admin skipped this gym's platform billing: it is live on its package
     * with nothing charged for it. The skip lasts until Stripe starts billing
     * the package — from then on the gym pays like any other, so it counts
     * towards platform revenue again (see PlatformMrrService).
     */
    public function isBillingSkipped(): bool
    {
        $skipped = data_get($this->settings, 'billing.skipped');

        if (! is_array($skipped) || $skipped === []) {
            return false;
        }

        return ! $this->hasPlatformStripeSubscription();
    }

    /**
     * @return int|null null means unlimited
     */
    public function packageLimit(string $key): ?int
    {
        $pkg = $this->effectiveGymPackage();
        if (! $pkg) {
            return null;
        }

        // When classes come from the Classes add-on rather than the package,
        // the add-on's own caps replace whatever the package says.
        if (in_array($key, ['max_classes', 'max_trainers'], true)
            && ! $pkg->hasFeature('classes')
            && $this->hasActivePackageAddon(PackageAddonConfigService::CLASSES)) {
            return $key === 'max_classes'
                ? PackageAddonConfigService::CLASSES_ADDON_MAX_CLASSES
                : PackageAddonConfigService::CLASSES_ADDON_MAX_TRAINERS;
        }

        return $pkg->limit($key);
    }

    /**
     * How many more members the package allows, or null when it has no cap.
     *
     * A network that shares its members counts every gym in it. The gym
     * scope on User is taken off on purpose: left on, it quietly added "this
     * gym only" to the count, so the member form and the CSV import saw room
     * that the whole network had already used up.
     */
    public function memberSlotsLeft(): ?int
    {
        $maxMembers = $this->packageLimit('max_members');
        if ($maxMembers === null) {
            return null;
        }

        return max(0, $maxMembers - $this->memberCountForLimit());
    }

    /**
     * The members the package's member cap counts: this gym's, or every
     * gym's in a network that shares its members. Anything that shows usage
     * next to the cap reads this, so the figure on screen is the one the cap
     * is checked against.
     */
    public function memberCountForLimit(): int
    {
        $gymIds = [(int) $this->id];
        if ($this->gymNetwork && $this->gymNetwork->share_dataset) {
            $gymIds = $this->gymNetwork->gyms()->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        }

        return User::query()
            ->withoutGlobalScope('gym')
            ->whereIn('gym_id', $gymIds)
            ->where('role', User::ROLE_MEMBER)
            ->count();
    }

    /**
     * All of this gym's active add-ons, keyed by add-on key. Loaded once per
     * instance: the feature checks ask add-on by add-on, and answering each
     * with its own SELECT put twenty near-identical queries on a single kiosk
     * payload request.
     *
     * @var \Illuminate\Support\Collection<string, GymPackageAddon>|null
     */
    protected ?\Illuminate\Support\Collection $activePackageAddonMemo = null;

    public function activePackageAddon(string $key): ?GymPackageAddon
    {
        if (app(OfflineMode::class)->isHub()) {
            // Add-ons are not mirrored. The PC uses the list the gym's
            // server last sent, and none at all before the first one.
            $this->activePackageAddonMemo ??= app(OfflineEntitlements::class)->activeAddons($this);
        } elseif (! GymPackageAddon::storageReady()) {
            return null;
        }

        $this->activePackageAddonMemo ??= $this->packageAddons()
            ->where('status', 'active')
            ->where('quantity', '>', 0)
            ->get()
            ->keyBy('key');

        $addon = $this->activePackageAddonMemo->get($key);

        return $addon instanceof GymPackageAddon ? $addon : null;
    }

    /**
     * Feature and add-on answers are memoized on the instance; a refresh must
     * throw them away along with the attributes.
     *
     * The effective-package cache is different: effectiveGymPackage() keeps it
     * through setRelation() under names that are not real relations, and it
     * can hold a package the gyms table no longer points at — which is the
     * whole point when a package row has gone stale. refresh() reloads every
     * loaded relation by name and would throw on those two, so they are lifted
     * out for the reload and put back after. effectiveGymPackage() checks the
     * cached id against the current one, so a package that has genuinely
     * changed is still re-resolved.
     */
    public function refresh()
    {
        $this->featureMemo = [];
        $this->activePackageAddonMemo = null;

        $effectivePackageCache = array_intersect_key(
            $this->relations,
            array_flip(['__effective_gym_package_id', '__effective_gym_package'])
        );
        unset($this->relations['__effective_gym_package_id'], $this->relations['__effective_gym_package']);

        $refreshed = parent::refresh();

        foreach ($effectivePackageCache as $relation => $value) {
            $this->relations[$relation] = $value;
        }

        return $refreshed;
    }

    public function hasActivePackageAddon(string $key): bool
    {
        return $this->activePackageAddon($key) !== null;
    }

    public function packageAddonQuantity(string $key): int
    {
        return (int) ($this->activePackageAddon($key)?->quantity ?? 0);
    }

    public function allowsKioskLinkType(string $type, string $tier = KioskLink::TIER_STANDARD): bool
    {
        $type = trim($type);
        $tier = trim($tier);

        if (! in_array($tier, KioskLink::validTiers(), true)) {
            return false;
        }

        if ($type === KioskLink::TYPE_POS) {
            return $tier === KioskLink::TIER_STANDARD
                && $this->kioskTierFeatureIsActive($type, KioskLink::TIER_STANDARD);
        }

        if ($type === KioskLink::TYPE_CLASSES) {
            return $this->hasFeature('classes_enabled')
                && $this->nonPosKioskLicensePoolIsActive();
        }

        if (! in_array($type, [
            KioskLink::TYPE_CHECK_IN,
            KioskLink::TYPE_CHECK_OUT,
            KioskLink::TYPE_REGISTRATION,
        ], true)) {
            return false;
        }

        $standardActive = $this->kioskTierFeatureIsActive($type, KioskLink::TIER_STANDARD);
        $plusActive = $this->kioskTierFeatureIsActive($type, KioskLink::TIER_PLUS);

        if ($tier === KioskLink::TIER_PLUS) {
            return $standardActive && $plusActive;
        }

        return $standardActive;
    }

    public function kioskLicenseLimit(string $type, string $tier = KioskLink::TIER_STANDARD): ?int
    {
        $type = trim($type);
        $tier = trim($tier);

        if ($type === KioskLink::TYPE_POS) {
            $included = $this->includedPosTerminalLicenseLimit();
            if ($included === null) {
                return null;
            }
            $nonPosIncluded = $this->includedNonPosKioskLicenseLimit();
            $extraUsedForNonPos = $nonPosIncluded === null ? 0 : max(0, $this->activeNonPosKioskLinksCount() - $nonPosIncluded);

            return $included + max(0, $this->extraKioskAddonQuantity() - $extraUsedForNonPos);
        }

        if ($type === KioskLink::TYPE_CLASSES) {
            return null;
        }

        if (! in_array($type, [
            KioskLink::TYPE_CHECK_IN,
            KioskLink::TYPE_CHECK_OUT,
            KioskLink::TYPE_REGISTRATION,
        ], true)) {
            return null;
        }

        $standardLimitKey = $this->kioskLimitKeyForTypeAndTier($type, KioskLink::TIER_STANDARD);
        if ($standardLimitKey === null) {
            return null;
        }

        $standardLimit = $this->effectiveNonPosKioskLicenseLimit();
        $standardEnabled = $this->kioskTierFeatureIsActive($type, KioskLink::TIER_STANDARD);
        $plusEnabled = $this->kioskTierFeatureIsActive($type, KioskLink::TIER_PLUS);

        if ($tier === KioskLink::TIER_PLUS) {
            if (! $standardEnabled || ! $plusEnabled) {
                return 0;
            }

            $plusLimitKey = $this->kioskLimitKeyForTypeAndTier($type, KioskLink::TIER_PLUS);
            if ($plusLimitKey === null) {
                return 0;
            }

            return $this->packageLimit($plusLimitKey);
        }

        if (! $standardEnabled) {
            return 0;
        }

        return $standardLimit;
    }

    public function activeKioskLinksCount(string $type, string $tier = KioskLink::TIER_STANDARD): int
    {
        $type = trim($type);
        $tier = trim($tier);

        $query = KioskLink::query()
            ->where('gym_id', (int) $this->id)
            ->where('type', $type)
            ->whereNull('revoked_at');

        if (
            $tier === KioskLink::TIER_PLUS
            && in_array($type, [KioskLink::TYPE_CHECK_IN, KioskLink::TYPE_CHECK_OUT, KioskLink::TYPE_REGISTRATION], true)
        ) {
            return $query->get()->filter(fn (KioskLink $link): bool => $link->isPlusEnabled())->count();
        }

        return $query->count();
    }

    public function activePosTerminalUsageCount(?array $gymIds = null): int
    {
        $gymIds ??= [(int) $this->id];
        $gymIds = array_values(array_unique(array_map('intval', $gymIds)));

        if ($gymIds === []) {
            return 0;
        }

        $cardReaderTerminalCount = Terminal::withoutGymScope()
            ->whereIn('gym_id', $gymIds)
            ->where('device_type', 'card_reader')
            ->count();

        $posKioskLicenseCount = KioskLink::withoutGymScope()
            ->whereIn('gym_id', $gymIds)
            ->where('type', KioskLink::TYPE_POS)
            ->whereNull('revoked_at')
            ->count();

        return $cardReaderTerminalCount + $posKioskLicenseCount;
    }

    public function extraKioskAddonQuantity(): int
    {
        return $this->packageAddonQuantity(PackageAddonConfigService::EXTRA_KIOSK);
    }

    public function activeNonPosKioskLinksCount(): int
    {
        return KioskLink::query()
            ->where('gym_id', (int) $this->id)
            ->whereIn('type', [
                KioskLink::TYPE_CHECK_IN,
                KioskLink::TYPE_CHECK_OUT,
                KioskLink::TYPE_REGISTRATION,
                KioskLink::TYPE_CLASSES,
            ])
            ->whereNull('revoked_at')
            ->count();
    }

    public function includedNonPosKioskLicenseLimit(): ?int
    {
        if (! $this->hasCurrentPlan()) {
            return 0;
        }

        return app(PackageAddonConfigService::class)
            ->packageIncludedNonPosKioskLimit($this->effectiveGymPackage());
    }

    public function effectiveNonPosKioskLicenseLimit(): ?int
    {
        $included = $this->includedNonPosKioskLicenseLimit();
        if ($included === null) {
            return null;
        }

        $posIncluded = $this->includedPosTerminalLicenseLimit();
        $extraUsedForPos = $posIncluded === null ? 0 : max(0, $this->activePosTerminalUsageCount() - $posIncluded);

        return $included + max(0, $this->extraKioskAddonQuantity() - $extraUsedForPos);
    }

    /** Capacity before the shared extra-kiosk licences are allocated. */
    public function includedPosTerminalLicenseLimit(): ?int
    {
        if (app(PackageAddonConfigService::class)->packageIncludesPos($this->effectiveGymPackage())) {
            return $this->packageLimit('max_pos_terminals') ?? $this->packageLimit('kiosk_pos_licenses');
        }

        return $this->hasActivePackageAddon(PackageAddonConfigService::POS)
            ? PackageAddonConfigService::POS_ADDON_LICENSE_LIMIT
            : 0;
    }

    public function canIssueKioskLink(string $type, string $tier = KioskLink::TIER_STANDARD): bool
    {
        if (! $this->allowsKioskLinkType($type, $tier)) {
            return false;
        }

        if (in_array($type, [
            KioskLink::TYPE_CHECK_IN,
            KioskLink::TYPE_CHECK_OUT,
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CLASSES,
        ], true)) {
            $effectiveNonPosLimit = $this->effectiveNonPosKioskLicenseLimit();
            if ($effectiveNonPosLimit !== null && $this->activeNonPosKioskLinksCount() >= $effectiveNonPosLimit) {
                return false;
            }
        }

        $limit = $this->kioskLicenseLimit($type, $tier);
        if ($limit === null) {
            return true;
        }

        $used = match (true) {
            $type === KioskLink::TYPE_POS => $this->activePosTerminalUsageCount(),
            in_array($type, [KioskLink::TYPE_CHECK_IN, KioskLink::TYPE_CHECK_OUT, KioskLink::TYPE_REGISTRATION], true) => $this->activeKioskLinksCount($type, KioskLink::TIER_STANDARD),
            default => $this->activeKioskLinksCount($type, $tier),
        };

        if ($used < $limit) {
            return true;
        }

        if (! in_array($type, [
            KioskLink::TYPE_CHECK_IN,
            KioskLink::TYPE_CHECK_OUT,
            KioskLink::TYPE_REGISTRATION,
        ], true)) {
            return false;
        }

        $effectiveNonPosLimit = $this->effectiveNonPosKioskLicenseLimit();
        if ($effectiveNonPosLimit === null) {
            return true;
        }

        return $this->activeNonPosKioskLinksCount() < $effectiveNonPosLimit;
    }

    public function activePosKioskLink(): ?KioskLink
    {
        if (! $this->allowsKioskLinkType(KioskLink::TYPE_POS)) {
            return null;
        }

        return KioskLink::activeForGym((int) $this->id, KioskLink::TYPE_POS);
    }

    public function kioskPlusEnabledForType(string $type): bool
    {
        $type = trim($type);

        return $this->allowsKioskLinkType($type, KioskLink::TIER_PLUS)
            && $this->hasFeature('fingerprint');
    }

    /**
     * Sync active auth terminal links to the effective tier slots configured by
     * the current package. First N active links are PLUS when N PLUS licenses
     * are available for the given type.
     */
    public function syncKioskLinkTiersForType(string $type): void
    {
        if (! KioskLink::supportsLicenseTier()) {
            return;
        }

        $type = trim($type);
        if (! in_array($type, [
            KioskLink::TYPE_CHECK_IN,
            KioskLink::TYPE_CHECK_OUT,
            KioskLink::TYPE_REGISTRATION,
        ], true)) {
            return;
        }

        $activeLinks = KioskLink::query()
            ->where('gym_id', (int) $this->id)
            ->where('type', $type)
            ->whereNull('revoked_at')
            ->orderBy('id')
            ->get();

        if ($activeLinks->isEmpty()) {
            return;
        }

        $plusSlots = 0;
        if ($this->kioskPlusEnabledForType($type)) {
            $plusLimit = $this->kioskLicenseLimit($type, KioskLink::TIER_PLUS);
            $plusSlots = $plusLimit === null
                ? $activeLinks->count()
                : max(0, min((int) $plusLimit, $activeLinks->count()));
        }

        foreach ($activeLinks as $index => $activeLink) {
            $desiredTier = ($index < $plusSlots)
                ? KioskLink::TIER_PLUS
                : KioskLink::TIER_STANDARD;

            $currentTier = (string) ($activeLink->license_tier ?? KioskLink::TIER_STANDARD);
            if ($currentTier === $desiredTier) {
                continue;
            }

            $activeLink->forceFill([
                'license_tier' => $desiredTier,
            ])->save();
        }
    }

    public function syncKioskLinkTiers(): void
    {
        $this->syncKioskLinkTiersForType(KioskLink::TYPE_CHECK_IN);
        $this->syncKioskLinkTiersForType(KioskLink::TYPE_CHECK_OUT);
        $this->syncKioskLinkTiersForType(KioskLink::TYPE_REGISTRATION);
    }

    protected function nonPosKioskLicensePoolIsActive(): bool
    {
        $limit = $this->effectiveNonPosKioskLicenseLimit();

        return $limit === null || $limit > 0;
    }

    protected function kioskTierFeatureIsActive(string $type, string $tier): bool
    {
        if (
            $tier === KioskLink::TIER_STANDARD
            && in_array($type, [
                KioskLink::TYPE_CHECK_IN,
                KioskLink::TYPE_CHECK_OUT,
                KioskLink::TYPE_REGISTRATION,
            ], true)
        ) {
            return $this->nonPosKioskLicensePoolIsActive();
        }

        $featureKey = $this->kioskFeatureKeyForTypeAndTier($type, $tier);
        if ($featureKey === null || ! $this->hasFeature($featureKey)) {
            return false;
        }

        if ($tier === KioskLink::TIER_PLUS) {
            return true;
        }

        if ($type === KioskLink::TYPE_POS) {
            $limit = $this->kioskLicenseLimit($type, $tier);

            return $limit === null || $limit > 0;
        }

        $limitKey = $this->kioskLimitKeyForTypeAndTier($type, $tier);
        if ($limitKey === null) {
            return true;
        }

        $limit = $this->packageLimit($limitKey);

        return $limit === null || $limit > 0;
    }

    protected function kioskFeatureKeyForTypeAndTier(string $type, string $tier): ?string
    {
        return match ($type) {
            KioskLink::TYPE_CHECK_IN => $tier === KioskLink::TIER_PLUS
                ? 'kiosk_signin_register_plus_enabled'
                : 'kiosk_signin_register_enabled',
            KioskLink::TYPE_CHECK_OUT => $tier === KioskLink::TIER_PLUS
                ? 'kiosk_signout_plus_enabled'
                : 'kiosk_signout_enabled',
            KioskLink::TYPE_REGISTRATION => $tier === KioskLink::TIER_PLUS
                ? 'kiosk_register_plus_enabled'
                : 'kiosk_register_enabled',
            KioskLink::TYPE_POS => $tier === KioskLink::TIER_STANDARD
                ? 'kiosk_pos_enabled'
                : null,
            default => null,
        };
    }

    protected function kioskLimitKeyForTypeAndTier(string $type, string $tier): ?string
    {
        return match ($type) {
            KioskLink::TYPE_CHECK_IN => $tier === KioskLink::TIER_PLUS
                ? 'kiosk_signin_register_plus_licenses'
                : 'kiosk_signin_register_licenses',
            KioskLink::TYPE_CHECK_OUT => $tier === KioskLink::TIER_PLUS
                ? 'kiosk_signout_plus_licenses'
                : 'kiosk_signout_licenses',
            KioskLink::TYPE_REGISTRATION => $tier === KioskLink::TIER_PLUS
                ? 'kiosk_register_plus_licenses'
                : 'kiosk_register_licenses',
            KioskLink::TYPE_POS => $tier === KioskLink::TIER_STANDARD
                ? 'kiosk_pos_licenses'
                : null,
            default => null,
        };
    }

    // ==================
    // RELATIONSHIPS
    // ==================

    /**
     * Get all users belonging to this gym.
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Get gym owners.
     */
    public function owners(): HasMany
    {
        return $this->hasMany(User::class)->where('role', 'gym_owner');
    }

    /**
     * Get gym trainers.
     */
    public function trainers(): HasMany
    {
        return $this->hasMany(User::class)->where('role', 'gym_trainer');
    }

    /**
     * Get gym members.
     */
    public function members(): HasMany
    {
        return $this->hasMany(User::class)->where('role', 'member');
    }

    public function shopOrders(): HasMany
    {
        return $this->hasMany(ShopOrder::class);
    }

    /**
     * Get membership plans.
     */
    public function membershipPlans(): HasMany
    {
        return $this->hasMany(MembershipPlan::class);
    }

    public function smsAddon(): HasOne
    {
        return $this->hasOne(GymSmsAddon::class);
    }

    public function packageAddons(): HasMany
    {
        return $this->hasMany(GymPackageAddon::class);
    }

    /**
     * Get memberships.
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * Get gym classes.
     */
    public function gymClasses(): HasMany
    {
        return $this->hasMany(GymClass::class);
    }

    /**
     * Get class schedules.
     */
    public function classSchedules(): HasMany
    {
        return $this->hasMany(ClassSchedule::class);
    }

    /**
     * Get class bookings.
     */
    public function classBookings(): HasMany
    {
        return $this->hasMany(ClassBooking::class);
    }

    /**
     * Get check-ins.
     */
    public function checkIns(): HasMany
    {
        return $this->hasMany(CheckIn::class);
    }

    /**
     * Get product categories.
     */
    public function productCategories(): HasMany
    {
        return $this->hasMany(ProductCategory::class);
    }

    /**
     * Get products.
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * Get transactions.
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * Get payments.
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Get feedback.
     */
    public function feedback(): HasMany
    {
        return $this->hasMany(Feedback::class);
    }

    /**
     * Get support tickets for this gym.
     */
    public function supportTickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class);
    }

    // ==================
    // SCOPES
    // ==================

    /**
     * Scope to active gyms.
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope to gyms with active subscription.
     */
    public function scopeSubscribed($query)
    {
        return $query->where('subscription_status', 'active');
    }

    /**
     * Scope to gyms in trial.
     */
    public function scopeOnTrial($query)
    {
        return $query->whereIn('subscription_status', ['trial', 'active_trial'])
            ->where('trial_ends_at', '>', now());
    }

    // ==================
    // ACCESSORS
    // ==================

    /**
     * Get the full address.
     */
    public function getFullAddressAttribute(): string
    {
        $parts = array_filter([
            $this->address_line_1,
            $this->address_line_2,
            $this->city,
            $this->county,
            $this->postcode,
            $this->country,
        ]);

        return implode(', ', $parts);
    }

    /**
     * Get the logo URL.
     */
    public function getLogoUrlAttribute(): ?string
    {
        return $this->logo_path ? route('gyms.logo', $this) : null;
    }

    /**
     * Get the public logo URL for unauthenticated surfaces.
     */
    public function getPublicLogoUrlAttribute(): ?string
    {
        if (! $this->logo_path) {
            return null;
        }

        $url = route('gyms.logo.public', $this);
        $version = $this->updated_at?->timestamp;

        return $version ? $url.'?v='.$version : $url;
    }

    /**
     * The logo for dark backgrounds: the light version when the gym uploaded
     * one, otherwise its main logo.
     */
    public function getLightLogoUrlAttribute(): ?string
    {
        return $this->logo_light_path ? route('gyms.logo.light', $this) : $this->logo_url;
    }

    /**
     * The logo for dark backgrounds on unauthenticated surfaces, with the
     * same fallback to the main logo.
     */
    public function getPublicLightLogoUrlAttribute(): ?string
    {
        if (! $this->logo_light_path) {
            return $this->public_logo_url;
        }

        $url = route('gyms.logo.light.public', $this);
        $version = $this->updated_at?->timestamp;

        return $version ? $url.'?v='.$version : $url;
    }

    /**
     * Get the banner URL.
     */
    public function getBannerUrlAttribute(): ?string
    {
        return $this->banner_path ? route('gyms.banner', $this) : null;
    }

    /**
     * Check if gym is on trial.
     */
    public function getIsOnTrialAttribute(): bool
    {
        return in_array((string) $this->subscription_status, ['trial', 'active_trial'], true)
            && $this->trial_ends_at
            && $this->trial_ends_at->isFuture();
    }

    /**
     * Check if gym has active subscription.
     */
    public function getHasActiveSubscriptionAttribute(): bool
    {
        return $this->subscription_status === 'active';
    }

    // ==================
    // METHODS
    // ==================

    /**
     * Resolve route model binding.
     *
     * We primarily use `slug` for URLs, but for kiosk/operator workflows it's
     * common to reference gyms by numeric id. Support both so URLs like:
     * - /kiosk/29/register
     * - /kiosk/my-gym-slug/register
     * both work.
     */
    public function resolveRouteBinding($value, $field = null)
    {
        // Prefer numeric id when the value is all digits.
        if (is_string($value) && ctype_digit($value)) {
            $byId = $this->newQuery()->where('id', (int) $value)->first();
            if ($byId) {
                return $byId;
            }
        }

        // Default to slug.
        return $this->newQuery()->where('slug', $value)->first();
    }

    /**
     * Get route key name for route model binding.
     */
    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * Get a setting value.
     */
    public function getSetting(string $key, $default = null)
    {
        return data_get($this->settings, $key, $default);
    }

    /**
     * Whether this gym can take money without the member present: a
     * connected Stripe or GoCardless account. Contracts and "always
     * automatic" plans cannot be sold without one.
     */
    public function takesAutomaticPayments(): bool
    {
        try {
            return GymPaymentConnection::existsForGym((int) $this->id, 'gocardless', 'connected')
                || GymPaymentConnection::existsForGym((int) $this->id, 'stripe', 'connected');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Setting on a client node holding the uuids of the gyms the admin node
     * says this node hosts. Every heartbeat (cluster:heartbeat) refreshes it.
     */
    public const HOSTED_GYM_UUIDS_SETTING = 'cluster.hosted_gym_uuids';

    /**
     * Gyms this node is responsible for. A gym moved to a dedicated node
     * keeps a copy of its rows on the admin node until a purge runs, so
     * money-moving sweeps (billing, reminders) must not run for it twice.
     */
    public function scopeHostedOnThisNode($query)
    {
        $cluster = app(\App\Services\ClusterContext::class);
        $node = self::currentServerNodeRow();

        if ($cluster->role() === 'client') {
            // A client node that cannot tell which node it is charges nobody.
            if (! $node) {
                return $query->whereRaw('1 = 0');
            }

            // A gym moved to another node leaves its rows here still marked
            // as ours: a client node's gym rows always point at itself, and
            // the move only changes the admin node's records. Billing that
            // copy charged the members a second time, every period, through
            // the same card and Direct Debit accounts. So only the gyms the
            // admin node last said are on this node count. Until it has said
            // (a node that has not had a heartbeat answer yet), none do. A gym
            // left out here is not skipped quietly: activeGymsNotBilledHere
            // names it in the heartbeat and in the nightly billing log.
            return $query
                ->where('server_node_id', (int) $node->id)
                ->whereIn($query->qualifyColumn('uuid'), self::hostedGymUuidsFromAdmin() ?? []);
        }

        return $query->where(function ($inner) use ($node): void {
            $inner->whereNull('server_node_id');
            if ($node) {
                $inner->orWhere('server_node_id', (int) $node->id);
            }
        });
    }

    /**
     * This node's own row in the server node registry, or null when it
     * cannot tell which node it is.
     */
    private static function currentServerNodeRow(): ?ServerNode
    {
        $nodeUuid = trim((string) app(\App\Services\ClusterContext::class)->nodeId());
        if ($nodeUuid === '') {
            return null;
        }

        try {
            return ServerNode::query()->where('uuid', $nodeUuid)->first();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Active gyms on this client node that hostedOnThisNode leaves out, so
     * nothing here charges their members. After a move that is right: the
     * copy left behind must not bill. But the admin node's host record can
     * also be wrong (an old failed move, or a node registered again under a
     * new id), and then the node that really runs the gym stops billing it
     * without a word. The heartbeat reports these to the admin node and
     * nightly billing logs them, so that case is seen.
     *
     * 'not_listed': the admin node does not list the gym for this node.
     * 'not_marked_here': it does, but this node's gym row points at another
     * node (or this node cannot tell which node it is).
     *
     * Null when it cannot be told: not a client node, or the admin node has
     * not listed this node's gyms yet (nightly billing logs that for the
     * whole node).
     *
     * @return list<array{id: int, uuid: string, name: string, reason: string}>|null
     */
    public static function activeGymsNotBilledHere(): ?array
    {
        if (app(\App\Services\ClusterContext::class)->role() !== 'client') {
            return null;
        }

        $listed = self::hostedGymUuidsFromAdmin();
        if ($listed === null) {
            return null;
        }

        $listed = array_flip($listed);
        $node = self::currentServerNodeRow();
        $notBilled = [];

        $gyms = self::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'uuid', 'name', 'server_node_id']);

        foreach ($gyms as $gym) {
            $uuid = trim((string) $gym->uuid);
            $isListed = $uuid !== '' && isset($listed[$uuid]);
            $isMarkedHere = $node !== null && (int) $gym->server_node_id === (int) $node->id;

            if ($isListed && $isMarkedHere) {
                continue;
            }

            $notBilled[] = [
                'id' => (int) $gym->id,
                'uuid' => $uuid,
                'name' => (string) $gym->name,
                'reason' => $isListed ? 'not_marked_here' : 'not_listed',
            ];
        }

        return $notBilled;
    }

    /**
     * The uuids of the gyms the admin node last said this client node
     * hosts, or null when it has not said yet.
     *
     * @return list<string>|null
     */
    public static function hostedGymUuidsFromAdmin(): ?array
    {
        try {
            $stored = Setting::get(self::HOSTED_GYM_UUIDS_SETTING);
        } catch (\Throwable) {
            return null;
        }

        if (! is_array($stored)) {
            return null;
        }

        return array_values(array_filter($stored, fn ($uuid): bool => is_string($uuid) && $uuid !== ''));
    }

    /**
     * Keep the admin node's list of the gyms this client node hosts. The
     * heartbeat brings it every minute, so it is only written when it has
     * changed.
     *
     * @param  array<int, mixed>  $uuids
     */
    public static function rememberHostedGymUuidsFromAdmin(array $uuids): void
    {
        $clean = collect($uuids)
            ->filter(fn ($uuid): bool => is_string($uuid) && trim($uuid) !== '')
            ->map(fn (string $uuid): string => trim($uuid))
            ->unique()
            ->sort()
            ->values()
            ->all();

        if (self::hostedGymUuidsFromAdmin() === $clean) {
            return;
        }

        Setting::set(self::HOSTED_GYM_UUIDS_SETTING, $clean, 'json');
    }

    /**
     * Set a setting value.
     */
    public function setSetting(string $key, $value): void
    {
        $settings = $this->settings ?? [];
        data_set($settings, $key, $value);
        $this->settings = $settings;
        $this->save();
    }

    /**
     * Activate the gym.
     */
    public function activate(): void
    {
        $this->update([
            'is_active' => true,
            'activated_at' => now(),
            'deactivated_at' => null,
        ]);
    }

    /**
     * Deactivate the gym.
     */
    public function deactivate(): void
    {
        $this->update([
            'is_active' => false,
            'deactivated_at' => now(),
        ]);
    }

    public function mailcastWorkspaceApiToken(): ?string
    {
        $encrypted = trim((string) ($this->mailcast_workspace_api_token_encrypted ?? ''));
        if ($encrypted === '') {
            return null;
        }

        try {
            $decrypted = Crypt::decryptString($encrypted);
        } catch (\Throwable) {
            return null;
        }

        $decrypted = trim($decrypted);

        return $decrypted !== '' ? $decrypted : null;
    }

    public function setMailcastWorkspaceApiToken(?string $token): void
    {
        $token = is_string($token) ? trim($token) : '';

        $this->mailcast_workspace_api_token_encrypted = $token !== ''
            ? Crypt::encryptString($token)
            : null;
    }

    public function hasMailcastWorkspace(): bool
    {
        return trim((string) ($this->mailcast_workspace_id ?? '')) !== ''
            || trim((string) ($this->mailcast_workspace_slug ?? '')) !== ''
            || $this->mailcastWorkspaceApiToken() !== null;
    }
}
