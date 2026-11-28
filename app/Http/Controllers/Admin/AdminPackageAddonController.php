<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\GymPackageAddon;
use App\Models\PackageAddon;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Services\PackageAddonConfigService;
use App\Services\ServerConnector;
use App\Support\Billing\PlatformCurrency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AdminPackageAddonController extends Controller
{
    /**
     * Display the add-on catalogue.
     */
    public function index(Request $request, PackageAddonConfigService $packageAddonConfig): View
    {
        $this->authorizeAdmin($request);

        $addons = $this->addonRows($packageAddonConfig);

        return view('admin.addons.index', [
            'addons' => $addons,
            'adminAddonsPayload' => $this->buildAdminAddonsPayload($addons),
        ]);
    }

    public function create(Request $request, PackageAddonConfigService $packageAddonConfig): View
    {
        $this->authorizeAdmin($request);

        return view('admin.addons.create', [
            'adminAddonCreatePayload' => $this->buildAddonFormPayload($packageAddonConfig, null),
        ]);
    }

    public function edit(Request $request, PackageAddon $addon, PackageAddonConfigService $packageAddonConfig): View
    {
        $this->authorizeAdmin($request);

        return view('admin.addons.create', [
            'adminAddonCreatePayload' => $this->buildAddonFormPayload($packageAddonConfig, $addon),
        ]);
    }

    public function store(Request $request, PackageAddonConfigService $packageAddonConfig): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $this->normalizeKeyOnRequest($request);
        $validated = $request->validate($this->addonValidationRules(null));

        $addon = PackageAddon::query()->create([
            ...$this->addonAttributes($validated),
            'key' => (string) $validated['key'],
            'is_system' => false,
        ]);

        $this->forgetCachedConfig($packageAddonConfig);

        return $this->addonWriteResponse(
            $request,
            $packageAddonConfig,
            "{$addon->label} added.",
        );
    }

    public function updateAddon(
        Request $request,
        PackageAddon $addon,
        PackageAddonConfigService $packageAddonConfig
    ): RedirectResponse|JsonResponse {
        $this->authorizeAdmin($request);

        $this->normalizeKeyOnRequest($request);
        $validated = $request->validate($this->addonValidationRules($addon));
        $attributes = $this->addonAttributes($validated);

        // Shipped add-ons are wired into billing and entitlement code by key.
        if (! $addon->is_system) {
            $newKey = (string) $validated['key'];

            // Each gym's add-on row and its Stripe item are found by this key.
            // Renaming it under gyms that have it took away the feature they
            // pay for, and the owner could no longer switch it off, so Stripe
            // kept charging. Once any gym has it, the key stays.
            if ($newKey !== (string) $addon->key) {
                if ($this->addonKeyInUse((string) $addon->key)) {
                    throw ValidationException::withMessages([
                        'key' => $this->keyLockedMessage(),
                    ]);
                }

                $clientNodeUsage = $this->clientNodeAddonUsage((string) $addon->key);
                if ($clientNodeUsage['in_use']) {
                    throw ValidationException::withMessages([
                        'key' => $this->keyLockedMessage(),
                    ]);
                }

                if ($clientNodeUsage['unchecked'] !== []) {
                    throw ValidationException::withMessages([
                        'key' => 'The key was not changed. '.$this->uncheckedNodesMessage($clientNodeUsage['unchecked'], 'gyms that have this add-on'),
                    ]);
                }
            }

            $attributes['key'] = $newKey;
        }

        $addon->fill($attributes)->save();

        $this->forgetCachedConfig($packageAddonConfig);

        return $this->addonWriteResponse(
            $request,
            $packageAddonConfig,
            "{$addon->label} updated.",
        );
    }

    public function destroy(
        Request $request,
        PackageAddon $addon,
        PackageAddonConfigService $packageAddonConfig
    ): RedirectResponse|JsonResponse {
        $this->authorizeAdmin($request);

        if ($addon->is_system) {
            return $this->addonWriteResponse(
                $request,
                $packageAddonConfig,
                "{$addon->label} is a built-in add-on and cannot be deleted. Switch it off instead.",
                success: false,
            );
        }

        $clientNodeUsage = $this->clientNodeAddonUsage((string) $addon->key);
        $gymsUsingAddon = (int) ($this->activeAddonUsageCounts()->get($addon->key) ?? 0) + $clientNodeUsage['active_gyms'];
        if ($gymsUsingAddon > 0) {
            $label = $gymsUsingAddon === 1 ? 'gym is' : 'gyms are';

            return $this->addonWriteResponse(
                $request,
                $packageAddonConfig,
                "{$gymsUsingAddon} {$label} still paying for {$addon->label}. Switch it off to stop new sign-ups, then delete it once nobody is on it.",
                success: false,
            );
        }

        if ($clientNodeUsage['unchecked'] !== []) {
            return $this->addonWriteResponse(
                $request,
                $packageAddonConfig,
                "{$addon->label} was not deleted. ".$this->uncheckedNodesMessage($clientNodeUsage['unchecked'], 'gyms still paying for it'),
                success: false,
            );
        }

        $label = $addon->label;
        $addon->delete();

        $this->forgetCachedConfig($packageAddonConfig);

        return $this->addonWriteResponse(
            $request,
            $packageAddonConfig,
            "{$label} deleted.",
        );
    }

    /**
     * Bulk-save Stripe price IDs and amounts from the catalogue table.
     */
    public function update(Request $request, PackageAddonConfigService $packageAddonConfig): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $definitions = $packageAddonConfig->definitions();
        $validated = $request->validate($this->priceValidationRules($definitions));

        foreach (array_keys($definitions) as $key) {
            $stripeField = $this->stripeFieldName($key);
            $amountField = $this->amountFieldName($key);
            $annualStripeField = $this->annualStripeFieldName($key);
            $annualAmountField = $this->annualAmountFieldName($key);

            if (! array_key_exists($stripeField, $validated) && ! array_key_exists($amountField, $validated)
                && ! array_key_exists($annualStripeField, $validated) && ! array_key_exists($annualAmountField, $validated)) {
                continue;
            }

            $annualAmountRaw = $validated[$annualAmountField] ?? null;

            PackageAddon::query()
                ->where('key', $key)
                ->update([
                    'stripe_price_id' => trim((string) ($validated[$stripeField] ?? '')),
                    'annual_stripe_price_id' => trim((string) ($validated[$annualStripeField] ?? '')),
                    'unit_amount_pence' => max(0, (int) ($validated[$amountField] ?? 0)),
                    // An empty annual amount means "no annual price".
                    'annual_unit_amount_pence' => $annualAmountRaw === null || $annualAmountRaw === ''
                        ? null
                        : max(0, (int) $annualAmountRaw),
                ]);

            // Legacy mirrors still read by nodes that have not migrated yet.
            Setting::set("services.package_addons.{$key}.stripe_price_id", trim((string) ($validated[$stripeField] ?? '')));
            Setting::set("services.package_addons.{$key}.annual_stripe_price_id", trim((string) ($validated[$annualStripeField] ?? '')));
            Setting::set("services.package_addons.{$key}.unit_amount_pence", max(0, (int) ($validated[$amountField] ?? 0)), 'integer');
            Setting::set(
                "services.package_addons.{$key}.annual_unit_amount_pence",
                $annualAmountRaw === null || $annualAmountRaw === '' ? '' : max(0, (int) $annualAmountRaw),
                $annualAmountRaw === null || $annualAmountRaw === '' ? 'string' : 'integer'
            );
        }

        $this->forgetCachedConfig($packageAddonConfig);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Package add-on Stripe settings updated successfully.',
                'addons' => $this->addonRows($packageAddonConfig),
                'savedAt' => now()->toIso8601String(),
            ]);
        }

        return redirect()
            ->route('admin.addons.index')
            ->with('success', 'Package add-on Stripe settings updated successfully.');
    }

    protected function authorizeAdmin(Request $request): void
    {
        if (! $request->user()->isSoftwareAdmin()) {
            abort(403, 'Unauthorized access.');
        }
    }

    private function addonWriteResponse(
        Request $request,
        PackageAddonConfigService $packageAddonConfig,
        string $message,
        bool $success = true,
    ): RedirectResponse|JsonResponse {
        if ($request->expectsJson()) {
            return response()->json([
                'success' => $success,
                'message' => $message,
                'addons' => $this->addonRows($packageAddonConfig),
                'savedAt' => now()->toIso8601String(),
            ], $success ? 200 : 422);
        }

        return redirect()
            ->route('admin.addons.index')
            ->with($success ? 'success' : 'error', $message);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function addonAttributes(array $validated): array
    {
        return [
            'label' => trim((string) $validated['label']),
            'description' => trim((string) ($validated['description'] ?? '')),
            'stripe_price_id' => trim((string) ($validated['stripe_price_id'] ?? '')),
            'annual_stripe_price_id' => trim((string) ($validated['annual_stripe_price_id'] ?? '')),
            'unit_amount_pence' => max(0, (int) $validated['unit_amount_pence']),
            'annual_unit_amount_pence' => ($validated['annual_unit_amount_pence'] ?? null) === null || $validated['annual_unit_amount_pence'] === ''
                ? null
                : max(0, (int) $validated['annual_unit_amount_pence']),
            'currency' => PlatformCurrency::DEFAULT,
            'price_suffix' => trim((string) ($validated['price_suffix'] ?? '/month')) ?: '/month',
            // Prices in the other platform currencies (monthly and annual).
            'prices' => PackageAddon::normalizePrices($validated['prices'] ?? [], PlatformCurrency::DEFAULT),
            'category' => trim((string) ($validated['category'] ?? 'General')) ?: 'General',
            'category_tone' => (string) ($validated['category_tone'] ?? 'blue'),
            'icon' => (string) ($validated['icon'] ?? 'addon'),
            'grants_feature' => trim((string) ($validated['grants_feature'] ?? '')) ?: null,
            'quantity_mode' => (string) ($validated['quantity_mode'] ?? PackageAddon::QUANTITY_FIXED),
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'sort_order' => max(0, (int) ($validated['sort_order'] ?? 0)),
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function addonValidationRules(?PackageAddon $addon): array
    {
        $keyRules = ['required', 'string', 'max:80', 'regex:/^[a-z0-9_]+$/'];
        $keyRules[] = Rule::unique('package_addons', 'key')->ignore($addon?->id);

        return [
            'key' => $keyRules,
            'label' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'stripe_price_id' => ['nullable', 'string', 'max:255'],
            'annual_stripe_price_id' => ['nullable', 'string', 'max:255'],
            'unit_amount_pence' => ['required', 'integer', 'min:0', 'max:100000000'],
            'annual_unit_amount_pence' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'prices' => ['nullable', 'array'],
            'prices.*' => ['nullable', 'array'],
            'prices.*.unit_amount_minor' => ['nullable', 'integer', 'min:0'],
            'prices.*.stripe_price_id' => ['nullable', 'string', 'max:255'],
            'prices.*.annual_unit_amount_minor' => ['nullable', 'integer', 'min:0'],
            'prices.*.annual_stripe_price_id' => ['nullable', 'string', 'max:255'],
            'price_suffix' => ['nullable', 'string', 'max:40'],
            'category' => ['nullable', 'string', 'max:60'],
            'category_tone' => ['nullable', 'string', Rule::in($this->categoryTones())],
            'icon' => ['nullable', 'string', Rule::in($this->icons())],
            'grants_feature' => ['nullable', 'string', 'max:80', 'regex:/^[a-z0-9_]+$/'],
            'quantity_mode' => ['nullable', 'string', Rule::in([PackageAddon::QUANTITY_FIXED, PackageAddon::QUANTITY_VARIABLE])],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $definitions
     * @return array<string, array<int, string>>
     */
    private function priceValidationRules(array $definitions): array
    {
        $rules = [];

        foreach (array_keys($definitions) as $key) {
            $rules[$this->stripeFieldName($key)] = ['nullable', 'string', 'max:255'];
            $rules[$this->annualStripeFieldName($key)] = ['nullable', 'string', 'max:255'];
            // 'sometimes' so a partial save does not demand a value for every
            // add-on in the catalogue; update() skips keys that were not sent.
            $rules[$this->amountFieldName($key)] = ['sometimes', 'required', 'integer', 'min:0', 'max:100000000'];
            $rules[$this->annualAmountFieldName($key)] = ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'];
        }

        return $rules;
    }

    /**
     * Slugify before validation so a typed name like "Towel Service" is
     * accepted rather than rejected by the key format rule.
     */
    private function normalizeKeyOnRequest(Request $request): void
    {
        $key = $request->input('key');
        if (is_string($key) && trim($key) !== '') {
            $request->merge(['key' => $this->normalizeKey($key)]);
        }
    }

    private function normalizeKey(string $key): string
    {
        return Str::of($key)->lower()->replaceMatches('/[^a-z0-9]+/', '_')->trim('_')->value();
    }

    private function stripeFieldName(string $key): string
    {
        return "{$key}_stripe_price_id";
    }

    private function amountFieldName(string $key): string
    {
        return "{$key}_unit_amount_pence";
    }

    private function annualStripeFieldName(string $key): string
    {
        return "{$key}_annual_stripe_price_id";
    }

    private function annualAmountFieldName(string $key): string
    {
        return "{$key}_annual_unit_amount_pence";
    }

    /**
     * @return array<int, string>
     */
    private function categoryTones(): array
    {
        return ['blue', 'purple', 'green', 'pink', 'amber', 'slate'];
    }

    /**
     * @return array<int, string>
     */
    private function icons(): array
    {
        return ['kiosk', 'pos', 'qr', 'fingerprint', 'rfid', 'mobile', 'globe', 'addon'];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function addonRows(PackageAddonConfigService $packageAddonConfig): array
    {
        $rows = [];
        $usedByCounts = $this->activeAddonUsageCounts();
        $ids = $this->catalogueIdsByKey();

        foreach ($packageAddonConfig->definitions() as $key => $definition) {
            $stripePriceId = (string) $definition['stripe_price_id'];
            $amount = (int) $definition['unit_amount_pence'];
            $annualAmount = isset($definition['annual_unit_amount_pence']) && is_numeric($definition['annual_unit_amount_pence'])
                ? (int) $definition['annual_unit_amount_pence']
                : null;
            $id = $ids[$key] ?? null;

            $rows[] = [
                ...$definition,
                'id' => $id,
                'stripe_field' => $this->stripeFieldName($key),
                'amount_field' => $this->amountFieldName($key),
                'annual_stripe_field' => $this->annualStripeFieldName($key),
                'annual_amount_field' => $this->annualAmountFieldName($key),
                'default_amount' => $amount,
                'suffix' => (string) $definition['price_suffix'],
                'amount_pence' => $amount,
                'annual_amount_pence' => $annualAmount,
                'other_prices' => collect((array) ($definition['prices'] ?? []))
                    ->map(fn (array $entry, string $currency): array => [
                        'currency' => $currency,
                        'label' => PlatformCurrency::formatMinor((int) ($entry['unit_amount_minor'] ?? 0), $currency, true),
                        'annual_label' => isset($entry['annual_unit_amount_minor']) && is_numeric($entry['annual_unit_amount_minor'])
                            ? PlatformCurrency::formatMinor((int) $entry['annual_unit_amount_minor'], $currency, true)
                            : null,
                        'has_stripe_price' => trim((string) ($entry['stripe_price_id'] ?? '')) !== '',
                        'has_annual_stripe_price' => trim((string) ($entry['annual_stripe_price_id'] ?? '')) !== '',
                    ])
                    ->values()
                    ->all(),
                'usage_count' => $usedByCounts->has($key) ? (int) $usedByCounts->get($key) : null,
                'is_configured' => filled($stripePriceId) && $amount > 0,
                'edit_url' => $id !== null ? route('admin.addons.edit', $id, absolute: false) : null,
                'update_url' => $id !== null ? route('admin.addons.update-addon', $id, absolute: false) : null,
                'delete_url' => $id !== null ? route('admin.addons.destroy', $id, absolute: false) : null,
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, int>
     */
    private function catalogueIdsByKey(): array
    {
        if (! PackageAddon::storageReady()) {
            return [];
        }

        try {
            return PackageAddon::query()->pluck('id', 'key')->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAddonFormPayload(PackageAddonConfigService $packageAddonConfig, ?PackageAddon $addon): array
    {
        $isEdit = $addon instanceof PackageAddon;
        $keyInUse = $isEdit && ! $addon->is_system && $this->addonKeyInUse((string) $addon->key);

        return [
            'meta' => [
                'title' => $isEdit ? "Edit {$addon->label}" : 'Create Add-on',
                'subtitle' => $isEdit
                    ? 'Changes apply to every gym on this add-on from their next invoice.'
                    : 'Add-ons appear on gym owners\' billing pages once they have a Stripe price.',
                'isEdit' => $isEdit,
            ],
            'routes' => [
                'index' => route('admin.addons.index', absolute: false),
                'submit' => $isEdit
                    ? route('admin.addons.update-addon', $addon->id, absolute: false)
                    : route('admin.addons.store', absolute: false),
            ],
            'method' => $isEdit ? 'PUT' : 'POST',
            'csrfToken' => csrf_token(),
            'features' => [
                'canCreateDynamicAddons' => true,
                'canEditKey' => ! $isEdit || (! $addon->is_system && ! $keyInUse),
                'keyLockedReason' => $isEdit && ! $addon->is_system && $keyInUse
                    ? $this->keyLockedMessage()
                    : null,
            ],
            'options' => [
                'categoryTones' => $this->categoryTones(),
                'icons' => $this->icons(),
                'quantityModes' => [
                    ['value' => PackageAddon::QUANTITY_FIXED, 'label' => 'One per gym'],
                    ['value' => PackageAddon::QUANTITY_VARIABLE, 'label' => 'Gym chooses how many'],
                ],
                'grantableFeatures' => $this->grantableFeatures(),
            ],
            'addon' => [
                'id' => $addon?->id,
                'key' => (string) ($addon->key ?? ''),
                'label' => (string) ($addon->label ?? ''),
                'description' => (string) ($addon->description ?? ''),
                'stripe_price_id' => (string) ($addon->stripe_price_id ?? ''),
                'annual_stripe_price_id' => (string) ($addon->annual_stripe_price_id ?? ''),
                'unit_amount_pence' => (int) ($addon->unit_amount_pence ?? 0),
                'annual_unit_amount_pence' => $addon !== null && $addon->annual_unit_amount_pence !== null
                    ? (int) $addon->annual_unit_amount_pence
                    : null,
                'currency' => PlatformCurrency::DEFAULT,
                'prices' => $this->pricesFormPayload($addon),
                'price_suffix' => (string) ($addon->price_suffix ?? '/month'),
                'category' => (string) ($addon->category ?? 'General'),
                'category_tone' => (string) ($addon->category_tone ?? 'blue'),
                'icon' => (string) ($addon->icon ?? 'addon'),
                'grants_feature' => (string) ($addon->grants_feature ?? ''),
                'quantity_mode' => (string) ($addon->quantity_mode ?? PackageAddon::QUANTITY_FIXED),
                'is_active' => (bool) ($addon->is_active ?? true),
                'is_system' => (bool) ($addon->is_system ?? false),
                'sort_order' => (int) ($addon->sort_order ?? $this->nextSortOrder($packageAddonConfig)),
            ],
            'validationErrors' => session('errors')
                ? session('errors')->getBag('default')->toArray()
                : [],
        ];
    }

    /**
     * The other-currency price rows the form edits: one per platform currency
     * other than the add-on's base currency, blank when not yet configured.
     * Each row carries the monthly and annual (yearly) variants.
     *
     * @return array<int, array{currency: string, symbol: string, unit_amount_minor: int|null, stripe_price_id: string, annual_unit_amount_minor: int|null, annual_stripe_price_id: string}>
     */
    private function pricesFormPayload(?PackageAddon $addon): array
    {
        $baseCurrency = strtoupper(trim((string) ($addon->currency ?? ''))) ?: PlatformCurrency::DEFAULT;
        $configured = PackageAddon::normalizePrices($addon?->prices ?? [], $baseCurrency);
        $rows = [];

        foreach (PlatformCurrency::supported() as $currency) {
            if ($currency === $baseCurrency) {
                continue;
            }

            $entry = $configured[$currency] ?? null;
            $rows[] = [
                'currency' => $currency,
                'symbol' => PlatformCurrency::symbol($currency),
                'unit_amount_minor' => $entry !== null ? (int) $entry['unit_amount_minor'] : null,
                'stripe_price_id' => $entry !== null ? (string) $entry['stripe_price_id'] : '',
                'annual_unit_amount_minor' => $entry !== null && $entry['annual_unit_amount_minor'] !== null
                    ? (int) $entry['annual_unit_amount_minor']
                    : null,
                'annual_stripe_price_id' => $entry !== null ? (string) $entry['annual_stripe_price_id'] : '',
            ];
        }

        return $rows;
    }

    private function nextSortOrder(PackageAddonConfigService $packageAddonConfig): int
    {
        $orders = array_map(
            static fn (array $definition): int => (int) $definition['sort_order'],
            $packageAddonConfig->definitions()
        );

        return $orders === [] ? 10 : max($orders) + 10;
    }

    /**
     * Package feature keys an add-on can unlock. Sourced from the feature flags
     * packages already understand, so the dropdown cannot offer a dead key.
     *
     * @return array<int, array{value: string, label: string}>
     */
    private function grantableFeatures(): array
    {
        return [
            ['value' => '', 'label' => 'None — the add-on only appears on the invoice'],
            ['value' => 'website', 'label' => 'Website (public site, membership sign-up, enquiries)'],
            ['value' => 'reach', 'label' => 'Reach (email and SMS marketing)'],
            ['value' => 'shop', 'label' => 'Shop'],
            ['value' => 'classes', 'label' => 'Classes'],
            ['value' => 'reports', 'label' => 'Reports'],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $addons
     * @return array<string, mixed>
     */
    private function buildAdminAddonsPayload(array $addons): array
    {
        $addonsCollection = collect($addons);
        $hasUsageStats = $addonsCollection->contains(fn (array $addon): bool => $addon['usage_count'] !== null);
        $monthlyRevenuePence = $hasUsageStats
            ? $addonsCollection->sum(fn (array $addon): int => (int) ($addon['unit_amount_pence'] ?? 0) * max(0, (int) ($addon['usage_count'] ?? 0)))
            : null;

        return [
            'meta' => [
                'title' => 'Package Add-ons',
                'subtitle' => 'Manage the add-on catalogue, Stripe Price IDs and monthly amounts.',
                'count' => count($addons),
                'generatedAt' => now()->toIso8601String(),
                'lastSavedLabel' => session('success') ? 'Saved just now' : 'Last saved just now',
                'success' => session('success'),
                'error' => session('error'),
                'hasErrors' => session()->has('errors'),
            ],
            'routes' => [
                'index' => route('admin.addons.index', absolute: false),
                'update' => route('admin.addons.update', absolute: false),
                'store' => route('admin.addons.store', absolute: false),
                'packages' => route('admin.packages.index', absolute: false),
                'billing' => route('admin.settings.index', ['tab' => 'billing'], false),
                'create' => route('admin.addons.create', absolute: false),
            ],
            'updateUrl' => route('admin.addons.update', absolute: false),
            'createUrl' => route('admin.addons.create', absolute: false),
            'csrfToken' => csrf_token(),
            'method' => 'PUT',
            'validationErrors' => session('errors')
                ? session('errors')->getBag('default')->toArray()
                : [],
            'features' => [
                'canCreateDynamicAddons' => true,
                'canEditEligibilityRules' => false,
                'canSyncStripe' => false,
                'hasUsageStats' => $hasUsageStats,
                'hasStripeEvents' => false,
            ],
            'stats' => [
                'monthlyRevenuePence' => $monthlyRevenuePence,
                'attachRate' => null,
            ],
            'stripeStatus' => $this->stripeStatus(),
            'addons' => $addons,
            'sideRail' => [
                'bundles' => [],
                'eligibilityRules' => $this->eligibilityRuleSummary($addons),
                'events' => [],
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $addons
     * @return array<int, array{key: string, label: string}>
     */
    private function eligibilityRuleSummary(array $addons): array
    {
        $labels = [
            PackageAddon::RULE_EXTRA_KIOSK => 'Additional kiosks can be added to any paid package.',
            PackageAddon::RULE_POS => 'POS is only available on Basic and Starter packages.',
            PackageAddon::RULE_ACCESS_QR => 'QR access is offered to packages that do not already include it.',
            PackageAddon::RULE_ACCESS_FINGERPRINT => 'Fingerprint access is offered to packages that do not already include it.',
            PackageAddon::RULE_ACCESS_RFID => 'RFID access is offered to packages that do not already include it.',
            PackageAddon::RULE_PAID_PACKAGE => 'Offered on any paid package that does not already include the feature.',
        ];

        $seen = [];
        $summary = [];

        foreach ($addons as $addon) {
            $rule = (string) ($addon['eligibility_rule'] ?? PackageAddon::RULE_PAID_PACKAGE);
            if (isset($seen[$rule]) || ! isset($labels[$rule])) {
                continue;
            }

            $seen[$rule] = true;
            $summary[] = ['key' => $rule, 'label' => $labels[$rule]];
        }

        return $summary;
    }

    private function forgetCachedConfig(PackageAddonConfigService $packageAddonConfig): void
    {
        // The add-on prices are mirrored into settings, so forget those keys.
        // Not Cache::flush(): the same store holds signup codes, login
        // throttles and kiosk PIN lockouts.
        Setting::clearCache();
        $packageAddonConfig->flush();
    }

    /**
     * @return array<string, mixed>
     */
    private function stripeStatus(): array
    {
        $billingEnabled = $this->settingBool(
            'services.stripe.billing_enabled',
            (bool) config('services.stripe.billing_enabled', false)
        );
        $publishableKey = $this->settingString('services.stripe.key', (string) config('services.stripe.key', ''));
        $secretKey = $this->settingString('services.stripe.secret', (string) config('services.stripe.secret', ''));

        return [
            'billingEnabled' => $billingEnabled,
            'publishableKeyConfigured' => filled($publishableKey),
            'secretKeyConfigured' => filled($secretKey),
            'connected' => $billingEnabled && filled($publishableKey) && filled($secretKey),
            'lastSyncedAt' => null,
        ];
    }

    /**
     * @return \Illuminate\Support\Collection<string, int>
     */
    private function activeAddonUsageCounts(): Collection
    {
        if (! GymPackageAddon::storageReady(false)) {
            return collect();
        }

        return GymPackageAddon::query()
            ->select('key')
            ->selectRaw('count(distinct gym_id) as aggregate')
            ->where('status', 'active')
            ->where('quantity', '>', 0)
            ->groupBy('key')
            ->pluck('aggregate', 'key')
            ->map(fn ($count): int => (int) $count);
    }

    /**
     * Whether any gym has a row for this add-on. A switched-off row counts
     * too: it is reserved before Stripe is asked to add the item, and the
     * gym turns the add-on back on through it.
     */
    private function addonKeyInUse(string $key): bool
    {
        if ($key === '' || ! GymPackageAddon::storageReady(false)) {
            return false;
        }

        return GymPackageAddon::query()->where('key', $key)->exists();
    }

    /**
     * A gym's add-on rows live on the node that hosts the gym and are never
     * copied here, so each client node is asked what its gyms have. A node
     * that does not answer is listed in "unchecked": deleting or re-keying
     * an add-on its gyms pay for would leave Stripe charging for something
     * the catalogue no longer has.
     *
     * @return array{active_gyms: int, in_use: bool, unchecked: array<int, string>}
     */
    private function clientNodeAddonUsage(string $key): array
    {
        $usage = ['active_gyms' => 0, 'in_use' => false, 'unchecked' => []];

        if ($key === '' || (string) config('cluster.node_role', 'admin') !== 'admin') {
            return $usage;
        }

        // A node in maintenance or offline still counts while gyms are on it.
        $nodes = ServerNode::query()
            ->where('is_admin_node', false)
            ->where(fn ($query) => $query->where('status', 'active')->orWhereHas('gyms'))
            ->orderBy('name')
            ->get();

        foreach ($nodes as $node) {
            try {
                $response = app(ServerConnector::class)
                    ->getFromNode($node, '/api/internal/billing/package-addons/usage');
                $reported = $response->successful() && (bool) $response->json('success')
                    ? $response->json('usage')
                    : null;
            } catch (\Throwable) {
                $reported = null;
            }

            if (! is_array($reported)) {
                $usage['unchecked'][] = (string) $node->name;

                continue;
            }

            $row = is_array($reported[$key] ?? null) ? $reported[$key] : [];
            $usage['active_gyms'] += max(0, (int) ($row['active_gyms'] ?? 0));
            $usage['in_use'] = $usage['in_use'] || (int) ($row['gyms'] ?? 0) > 0;
        }

        return $usage;
    }

    /**
     * @param  array<int, string>  $nodeNames
     */
    private function uncheckedNodesMessage(array $nodeNames, string $lookingFor): string
    {
        $names = collect($nodeNames)->join(', ', ' and ');
        $servers = count($nodeNames) === 1 ? 'that server is' : 'those servers are';

        return "{$names} could not be checked for {$lookingFor}. Try again when {$servers} back online.";
    }

    private function keyLockedMessage(): string
    {
        return 'Gyms have used this add-on, so its key cannot change. You can still change its name.';
    }

    private function settingString(string $key, string $fallback = ''): string
    {
        try {
            if (Setting::query()->where('key', $key)->exists()) {
                return trim((string) Setting::get($key, $fallback));
            }
        } catch (\Throwable) {
            return trim($fallback);
        }

        return trim($fallback);
    }

    private function settingBool(string $key, bool $fallback = false): bool
    {
        try {
            if (Setting::query()->where('key', $key)->exists()) {
                return (bool) Setting::get($key, $fallback);
            }
        } catch (\Throwable) {
            return $fallback;
        }

        return $fallback;
    }
}
