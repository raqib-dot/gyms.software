<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Models\GymNetwork;
use App\Models\GymPackage;
use App\Services\PackageAddonConfigService;
use App\Support\Billing\PlatformCurrency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as ValidationValidator;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminGymPackageController extends Controller
{
    use ReadsScalarQueryInput;

    private const PACKAGE_DESCRIPTION_FALLBACKS = [
        'basic' => 'Essential tools for small gyms.',
        'starter' => 'For growing gyms getting organised.',
        'growth' => 'More capacity for busier gyms.',
        'scale' => 'Built for expanding fitness businesses.',
        'business' => 'Advanced package for larger gyms.',
        'pro' => 'Maximum capacity for serious operators.',
    ];

    private const GENERIC_PACKAGE_DESCRIPTIONS = [
        '',
        'No description provided.',
        'Flexible tools for your gym.',
        'Starter Package',
        'Growth Package',
        'Pro',
    ];

    protected function authorizeAdmin(Request $request): void
    {
        if (! $request->user()->isSoftwareAdmin()) {
            abort(403, 'Unauthorized access.');
        }
    }

    public function index(Request $request): View|StreamedResponse
    {
        $this->authorizeAdmin($request);

        $perPage = (int) $request->input('per_page', 10);
        if (! in_array($perPage, [10, 20, 50], true)) {
            $perPage = 10;
        }

        $query = $this->filteredPackageQuery($request);

        if ($request->query('export') === 'csv') {
            return $this->exportAdminPackagesCsv($request, $query);
        }

        $packages = $query
            ->orderBy('display_order')
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();

        $adminPackagesPayload = $this->buildAdminPackagesPayload($request, $packages);

        return view('admin.packages.index', compact('adminPackagesPayload'));
    }

    private function buildAdminPackagesPayload(Request $request, mixed $packages): array
    {
        $allPackages = GymPackage::query()
            ->orderBy('display_order')
            ->orderBy('name')
            ->get();

        $assignedCounts = Gym::query()
            ->select('gym_package_id', DB::raw('count(*) as aggregate'))
            ->whereNotNull('gym_package_id')
            ->groupBy('gym_package_id')
            ->pluck('aggregate', 'gym_package_id')
            ->map(fn ($count): int => (int) $count);

        $packageAddonConfig = app(PackageAddonConfigService::class);

        return [
            'meta' => [
                'title' => 'Gym Packages',
                'subtitle' => 'Create and manage subscription packages available to gyms.',
                'count' => $allPackages->count(),
                'generatedAt' => now()->toIso8601String(),
            ],
            'routes' => [
                'index' => route('admin.packages.index', absolute: false),
                'create' => route('admin.packages.create', absolute: false),
                'status' => route('admin.packages.status', absolute: false),
                'pricingRules' => route('admin.addons.index', absolute: false),
            ],
            'filters' => [
                'search' => $this->scalarInput($request, 'search', ''),
                'status' => $this->scalarInput($request, 'status', ''),
                'visibility' => $this->scalarInput($request, 'visibility', ''),
                'billing_interval' => $this->scalarInput($request, 'billing_interval', ''),
                'package_type' => $this->scalarInput($request, 'package_type', ''),
                'per_page' => (int) $packages->perPage(),
            ],
            'stats' => $this->buildAdminPackageStats($allPackages, $assignedCounts),
            'packages' => $packages->getCollection()
                ->map(fn (GymPackage $package): array => $this->formatAdminPackageRow($package, $assignedCounts, $packageAddonConfig))
                ->values()
                ->all(),
            'pagination' => [
                'from' => $packages->firstItem(),
                'to' => $packages->lastItem(),
                'total' => $packages->total(),
                'perPage' => $packages->perPage(),
                'currentPage' => $packages->currentPage(),
                'lastPage' => $packages->lastPage(),
                'prevUrl' => $packages->previousPageUrl(),
                'nextUrl' => $packages->nextPageUrl(),
                'pages' => collect($packages->getUrlRange(1, $packages->lastPage()))
                    ->map(fn (string $url, int $page): array => [
                        'page' => $page,
                        'url' => $url,
                        'current' => $page === $packages->currentPage(),
                    ])
                    ->values()
                    ->all(),
            ],
        ];
    }

    private function buildAdminPackageStats(mixed $packages, mixed $assignedCounts): array
    {
        $total = $packages->count();
        $active = $packages->filter(fn (GymPackage $package): bool => (bool) $package->is_active)->count();
        $draft = max(0, $total - $active);
        $assignedTotal = $assignedCounts->sum();

        return [
            [
                'id' => 'total',
                'label' => 'Total packages',
                'value' => number_format($total),
                'helper' => 'All subscription packages',
                'tone' => 'blue',
                'icon' => 'package',
                'sparkline' => [8, 8, 10, 9, 9, 11, 9, 10],
            ],
            [
                'id' => 'active',
                'label' => 'Active packages',
                'value' => number_format($active),
                'helper' => 'Available to gyms',
                'tone' => 'green',
                'icon' => 'check',
                'sparkline' => [5, 6, 5, 6, 6, 5, 7, 6],
            ],
            [
                'id' => 'draft',
                'label' => 'Draft packages',
                'value' => number_format($draft),
                'helper' => 'Not published yet',
                'tone' => 'orange',
                'icon' => 'draft',
                'sparkline' => [1, 1, 2, 1, 1, 2, 1, 1],
            ],
            [
                'id' => 'assigned',
                'label' => 'Assigned gyms',
                'value' => number_format($assignedTotal),
                'helper' => 'Gyms currently using packages',
                'tone' => 'purple',
                'icon' => 'building',
                'sparkline' => [12, 11, 13, 13, 12, 14, 13, 14],
            ],
        ];
    }

    private function formatAdminPackageRow(GymPackage $package, mixed $assignedCounts, PackageAddonConfigService $packageAddonConfig): array
    {
        $kioskLimit = $packageAddonConfig->packageIncludedNonPosKioskLimit($package);

        return [
            'id' => (string) $package->id,
            'order' => (int) $package->display_order,
            'code' => (string) $package->code,
            'name' => (string) $package->name,
            'description' => $this->packageDescription($package),
            'price' => [
                'currency' => (string) $package->currency,
                'amount' => number_format((float) $package->price, 2),
                'period' => (string) $package->billing_period,
            ],
            // Other-currency prices, e.g. [{currency: 'USD', label: '$149.00'}].
            'otherPrices' => collect($package->additionalPrices())
                ->map(fn (array $entry, string $currency): array => [
                    'currency' => $currency,
                    'label' => PlatformCurrency::format((float) ($entry['price'] ?? 0), $currency),
                    'hasStripePrice' => $entry['stripe_price_id'] !== '',
                ])
                ->values()
                ->all(),
            'billing' => ucfirst((string) $package->billing_period),
            'limits' => [
                ['label' => 'Members', 'value' => $this->formatAdminPackageLimit($package->limit('max_members'))],
                ['label' => 'Email sends', 'value' => $this->formatAdminPackageLimit($package->limit('monthly_email_limit'))],
                ['label' => 'Kiosks', 'value' => $this->formatAdminPackageLimit($kioskLimit, 'Not included')],
            ],
            'status' => (bool) $package->is_active
                ? ['label' => 'Active', 'tone' => 'active']
                : ['label' => 'Draft', 'tone' => 'draft'],
            'visibility' => (bool) $package->is_public
                ? ['label' => 'Public', 'tone' => 'public']
                : ['label' => 'Private', 'tone' => 'private'],
            'assignedGyms' => (int) ($assignedCounts[(int) $package->id] ?? 0),
            'updatedAt' => [
                'label' => $package->updated_at?->format('M j, Y') ?? 'Not updated',
                'detail' => $package->updated_at?->format('h:i A') ?? '',
            ],
            'actions' => [
                'edit' => route('admin.packages.edit', $package, absolute: false),
                'delete' => route('admin.packages.destroy', $package, absolute: false),
            ],
        ];
    }

    private function filteredPackageQuery(Request $request): mixed
    {
        $query = GymPackage::query();

        $search = trim($this->scalarInput($request, 'search', ''));
        if ($search !== '') {
            $query->where(function ($searchQuery) use ($search): void {
                $searchQuery
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $status = $this->scalarInput($request, 'status', '');
        if ($status === 'active') {
            $query->where('is_active', true);
        } elseif (in_array($status, ['draft', 'inactive'], true)) {
            $query->where('is_active', false);
        }

        $visibility = $this->scalarInput($request, 'visibility', '');
        if ($visibility === 'public') {
            $query->where('is_public', true);
        } elseif (in_array($visibility, ['private', 'hidden'], true)) {
            $query->where('is_public', false);
        }

        $billingInterval = $this->scalarInput($request, 'billing_interval', '');
        if (in_array($billingInterval, ['monthly', 'yearly'], true)) {
            $query->where('billing_period', $billingInterval);
        }

        return $query;
    }

    private function exportAdminPackagesCsv(Request $request, mixed $query): StreamedResponse
    {
        $assignedCounts = Gym::query()
            ->select('gym_package_id', DB::raw('count(*) as aggregate'))
            ->whereNotNull('gym_package_id')
            ->groupBy('gym_package_id')
            ->pluck('aggregate', 'gym_package_id')
            ->map(fn ($count): int => (int) $count);

        $packageAddonConfig = app(PackageAddonConfigService::class);
        $filename = 'gym-packages-'.now()->format('Y-m-d-His').'.csv';

        $response = response()->streamDownload(function () use ($request, $query, $assignedCounts, $packageAddonConfig): void {
            $output = fopen('php://output', 'w');

            fputcsv($output, [
                'Code',
                'Package',
                'Price',
                'Billing',
                'Members',
                'Email sends',
                'Kiosks',
                'Status',
                'Visibility',
                'Assigned gyms',
                'Last updated',
            ]);

            $this->sortAdminPackageQuery($query, $request)
                ->chunk(200, function ($packages) use ($output, $assignedCounts, $packageAddonConfig): void {
                    foreach ($packages as $package) {
                        $row = $this->formatAdminPackageRow($package, $assignedCounts, $packageAddonConfig);
                        $limits = collect($row['limits'])->keyBy('label');

                        fputcsv($output, [
                            $row['code'],
                            $row['name'],
                            number_format((float) $package->price, 2, '.', ''),
                            $row['billing'],
                            $limits->get('Members')['value'] ?? '',
                            $limits->get('Email sends')['value'] ?? '',
                            $limits->get('Kiosks')['value'] ?? '',
                            $row['status']['label'],
                            $row['visibility']['label'],
                            $row['assignedGyms'],
                            trim(($row['updatedAt']['label'] ?? '').' '.($row['updatedAt']['detail'] ?? '')),
                        ]);
                    }
                });

            fclose($output);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);

        $response->headers->set('Content-Disposition', 'attachment; filename="'.$filename.'"');

        return $response;
    }

    private function sortAdminPackageQuery(mixed $query, Request $request): mixed
    {
        $direction = $request->query('direction') === 'desc' ? 'desc' : 'asc';

        return match ($this->scalarInput($request, 'sort', 'order')) {
            'code' => $query->orderBy('code', $direction)->orderBy('display_order'),
            'package' => $query->orderBy('name', $direction)->orderBy('display_order'),
            'price' => $query->orderBy('price', $direction)->orderBy('display_order'),
            'billing' => $query->orderBy('billing_period', $direction)->orderBy('display_order'),
            'lastUpdated' => $query->orderBy('updated_at', $direction)->orderBy('display_order'),
            default => $query->orderBy('display_order', $direction)->orderBy('name'),
        };
    }

    private function packageDescription(GymPackage $package): string
    {
        $description = trim((string) $package->description);
        $genericDescriptions = array_map(
            fn (string $value): string => mb_strtolower(trim($value)),
            self::GENERIC_PACKAGE_DESCRIPTIONS
        );
        $genericDescriptions[] = mb_strtolower(trim($package->name.' Package'));

        if ($description !== '' && ! in_array(mb_strtolower($description), $genericDescriptions, true)) {
            return $description;
        }

        $code = mb_strtolower((string) $package->code);
        $name = mb_strtolower((string) $package->name);

        return self::PACKAGE_DESCRIPTION_FALLBACKS[$code]
            ?? self::PACKAGE_DESCRIPTION_FALLBACKS[$name]
            ?? ($description !== '' ? $description : 'No description provided.');
    }

    private function formatAdminPackageLimit(?int $limit, string $zeroLabel = 'Unlimited'): string
    {
        if ($limit === null) {
            return 'Unlimited';
        }

        if ($limit <= 0) {
            return $zeroLabel;
        }

        return number_format($limit);
    }

    public function create(Request $request): View|JsonResponse
    {
        $this->authorizeAdmin($request);

        $adminPackageCreatePayload = $this->buildAdminPackageCreatePayload();

        if ($request->expectsJson()) {
            return response()->json($adminPackageCreatePayload);
        }

        return view('admin.packages.create', compact('adminPackageCreatePayload'));
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $this->validatePackage($request);

        GymPackage::create($validated);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Package created successfully.',
                'redirectUrl' => route('admin.packages.index', absolute: false),
            ], 201);
        }

        return redirect()
            ->route('admin.packages.index')
            ->with('success', 'Package created successfully.');
    }

    /**
     * Initial form state for the React create page. Mirrors the form shape
     * of buildAdminPackageEditPayload() so both pages share one state model.
     */
    private function buildAdminPackageCreatePayload(): array
    {
        $billableGyms = Gym::query()
            ->whereIn('subscription_status', ['active', 'past_due', 'unpaid', 'cancelling'])
            ->count();

        return [
            'meta' => [
                'title' => 'Create Gym Package',
                'subtitle' => 'Set pricing, limits, features and availability for a new gym subscription package.',
            ],
            'routes' => [
                'index' => route('admin.packages.index', absolute: false),
                'store' => route('admin.packages.store', absolute: false),
            ],
            'stats' => [
                'totalGyms' => Gym::query()->count(),
                'billableGyms' => $billableGyms,
            ],
            'form' => [
                'code' => '',
                'name' => '',
                'description' => '',
                'display_order' => 0,
                'currency' => PlatformCurrency::DEFAULT,
                'price' => '0.00',
                'billing_period' => 'monthly',
                'stripe_price_id' => '',
                'annual_price' => '',
                'annual_stripe_price_id' => '',
                'is_active' => true,
                'is_public' => true,
                'features' => [
                    'classes_enabled' => true,
                    'reports_enabled' => true,
                    'reach_enabled' => false,
                    'website_enabled' => false,
                    'kiosk_qr_code' => false,
                    'fingerprint' => false,
                    'kiosk_rfid' => false,
                    'kiosk_signin_register_enabled' => true,
                    'kiosk_signout_enabled' => true,
                    'kiosk_register_enabled' => true,
                    'kiosk_pos_enabled' => true,
                ],
                'limits' => [
                    'max_classes' => 1,
                    'max_trainers' => 1,
                    'kiosk_licenses' => 3,
                    'kiosk_pos_licenses' => 1,
                    'max_members' => null,
                    'monthly_email_limit' => 500,
                    'max_gyms' => 1,
                ],
            ],
        ];
    }

    public function edit(Request $request, GymPackage $package): View|JsonResponse
    {
        $this->authorizeAdmin($request);

        $adminPackageEditPayload = $this->buildAdminPackageEditPayload($package);

        if ($request->expectsJson()) {
            return response()->json($adminPackageEditPayload);
        }

        return view('admin.packages.edit', compact('adminPackageEditPayload', 'package'));
    }

    public function update(Request $request, GymPackage $package): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $this->validatePackage($request, $package);
        $package->update($validated);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Package updated successfully.',
                'payload' => $this->buildAdminPackageEditPayload($package->refresh()),
            ]);
        }

        return redirect()
            ->route('admin.packages.edit', $package)
            ->with('success', 'Package updated successfully.');
    }

    /**
     * Status and visibility changes from the package list (Publish, Make
     * draft, Archive and the selected-rows bar). Only the flags sent change.
     */
    public function updateStatus(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'distinct', 'exists:gym_packages,id'],
            'is_active' => ['required_without:is_public', 'boolean'],
            'is_public' => ['required_without:is_active', 'boolean'],
        ]);

        $changes = [];
        foreach (['is_active', 'is_public'] as $flag) {
            if (array_key_exists($flag, $validated)) {
                $changes[$flag] = (bool) $validated[$flag];
            }
        }

        $packages = GymPackage::query()->whereKey($validated['ids'])->get();
        $packages->each(fn (GymPackage $package) => $package->update($changes));

        $count = $packages->count();

        return response()->json([
            'message' => $count.' '.($count === 1 ? 'package' : 'packages').' updated.',
        ]);
    }

    public function destroy(Request $request, GymPackage $package): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        // Deleting a package does not fail when gyms are on it: the foreign
        // keys are ON DELETE SET NULL, so every gym and network on it silently
        // loses its package and its features. Refuse instead, the same way an
        // add-on that gyms still pay for cannot be deleted.
        // Archived gyms count too. They still hold the package, and restoring
        // one after the package is gone would bring it back with none.
        $gymsOnPackage = Gym::withTrashed()->where('gym_package_id', $package->id)->count();
        $networksOnPackage = GymNetwork::query()->where('gym_package_id', $package->id)->count();

        if ($gymsOnPackage > 0 || $networksOnPackage > 0) {
            $message = $gymsOnPackage > 0
                ? "{$gymsOnPackage} ".($gymsOnPackage === 1 ? 'gym is' : 'gyms are')." on {$package->name}. Move ".($gymsOnPackage === 1 ? 'it' : 'them').' to another package before deleting this one.'
                : "{$networksOnPackage} gym ".($networksOnPackage === 1 ? 'network uses' : 'networks use')." {$package->name}. Move ".($networksOnPackage === 1 ? 'it' : 'them').' to another package before deleting this one.';

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->with('error', $message);
        }

        $package->delete();

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Package deleted successfully.',
                'redirectUrl' => route('admin.packages.index', absolute: false),
            ]);
        }

        return redirect()
            ->route('admin.packages.index')
            ->with('success', 'Package deleted successfully.');
    }

    /**
     * Initial form state for the React edit page. Mirrors the legacy blade
     * form derivations so legacy feature/limit aliases render correctly.
     */
    private function buildAdminPackageEditPayload(GymPackage $package): array
    {
        $features = is_array($package->features) ? $package->features : [];
        $limits = is_array($package->limits) ? $package->limits : [];

        $classesEnabled = (bool) data_get($features, 'classes_enabled');
        $signinRegisterEnabled = (bool) data_get($features, 'kiosk_signin_register_enabled');
        $signoutEnabled = (bool) data_get($features, 'kiosk_signout_enabled');
        $registerEnabled = (bool) data_get($features, 'kiosk_register_enabled');
        $posEnabled = (bool) data_get($features, 'kiosk_pos_enabled');
        $kioskPinIncluded = $signinRegisterEnabled || $signoutEnabled || $registerEnabled;
        $anyPlusIncluded = (bool) (
            data_get($features, 'kiosk_signin_register_plus_enabled')
            || data_get($features, 'kiosk_signout_plus_enabled')
            || data_get($features, 'kiosk_register_plus_enabled')
        );

        $rawMaxClasses = data_get($limits, 'max_classes');
        $rawMaxTrainers = data_get($limits, 'max_trainers');
        $rawSharedKioskLimit = data_get($limits, 'kiosk_licenses');
        $rawPosLicenses = data_get($limits, 'kiosk_pos_licenses');

        $assignedGyms = Gym::query()->where('gym_package_id', $package->id)->count();

        return [
            'meta' => [
                'title' => 'Edit Package',
                'subtitle' => 'Update package details, features and limits.',
            ],
            'routes' => [
                'index' => route('admin.packages.index', absolute: false),
                'update' => route('admin.packages.update', $package, absolute: false),
                'destroy' => route('admin.packages.destroy', $package, absolute: false),
            ],
            'package' => [
                'id' => (string) $package->id,
                'code' => (string) $package->code,
                'name' => (string) $package->name,
                'assignedGyms' => $assignedGyms,
            ],
            'form' => [
                'code' => (string) $package->code,
                'name' => (string) $package->name,
                'description' => (string) $package->description,
                'display_order' => (int) $package->display_order,
                'currency' => (string) ($package->currency ?? PlatformCurrency::DEFAULT),
                'price' => number_format((float) $package->price, 2, '.', ''),
                'billing_period' => (string) ($package->billing_period ?? 'monthly'),
                'stripe_price_id' => (string) $package->stripe_price_id,
                'annual_price' => $package->annual_price !== null ? number_format((float) $package->annual_price, 2, '.', '') : '',
                'annual_stripe_price_id' => (string) ($package->annual_stripe_price_id ?? ''),
                'is_active' => (bool) $package->is_active,
                'is_public' => (bool) ($package->is_public ?? true),
                'features' => [
                    'classes_enabled' => $classesEnabled,
                    'reports_enabled' => (bool) data_get($features, 'reports_enabled'),
                    'reach_enabled' => (bool) data_get($features, 'reach_enabled', data_get($features, 'reach', false)),
                    'website_enabled' => (bool) data_get($features, 'website_enabled', data_get($features, 'website', false)),
                    'kiosk_qr_code' => (bool) (
                        data_get($features, 'kiosk_qr_code')
                        || data_get($features, 'access_qr')
                    ),
                    'fingerprint' => (bool) (
                        data_get($features, 'access_fingerprint')
                        || data_get($features, 'fingerprint_explicit')
                        || data_get($features, 'fingerprint')
                        || $anyPlusIncluded
                    ),
                    'kiosk_rfid' => (bool) (
                        data_get($features, 'kiosk_rfid')
                        || data_get($features, 'access_rfid')
                        || data_get($features, 'rfid_access')
                    ),
                    'kiosk_signin_register_enabled' => $signinRegisterEnabled,
                    'kiosk_signout_enabled' => $signoutEnabled,
                    'kiosk_register_enabled' => $registerEnabled,
                    'kiosk_pos_enabled' => $posEnabled,
                ],
                'limits' => [
                    'max_classes' => $classesEnabled
                        ? (is_numeric($rawMaxClasses) && (int) $rawMaxClasses >= 1 ? (int) $rawMaxClasses : 1)
                        : 0,
                    'max_trainers' => $classesEnabled
                        ? (is_numeric($rawMaxTrainers) && (int) $rawMaxTrainers >= 1 ? (int) $rawMaxTrainers : 1)
                        : 0,
                    'kiosk_licenses' => is_numeric($rawSharedKioskLimit)
                        ? max(0, (int) $rawSharedKioskLimit)
                        : ($kioskPinIncluded ? 1 : 0),
                    'kiosk_pos_licenses' => $posEnabled
                        ? (is_numeric($rawPosLicenses) && (int) $rawPosLicenses >= 1 ? (int) $rawPosLicenses : 1)
                        : 0,
                    'max_members' => $this->normalizeLimit(data_get($limits, 'max_members')),
                    'monthly_email_limit' => $this->normalizeLimit(
                        data_get($limits, 'monthly_email_limit', data_get($limits, 'email_sends_monthly'))
                    ),
                    'max_gyms' => $this->normalizeLimit(data_get($limits, 'max_gyms')),
                ],
            ],
        ];
    }

    private function validatePackage(Request $request, ?GymPackage $existing = null): array
    {
        $validator = Validator::make($request->all(), [
            'code' => [
                'required',
                'string',
                'max:64',
                Rule::unique('gym_packages', 'code')->ignore($existing?->id),
            ],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'is_active' => ['nullable', 'boolean'],
            'is_public' => ['nullable', 'boolean'],
            'currency' => [
                'required',
                'string',
                static function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! PlatformCurrency::isSupported(is_string($value) ? $value : null)) {
                        $fail('The :attribute must be one of the supported platform currencies ('.implode(', ', PlatformCurrency::SUPPORTED).').');
                    }
                },
            ],
            // price and annual_price are decimal(10,2) columns. Without an upper
            // bound a larger number reached MySQL and came back as a 500.
            'price' => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'billing_period' => ['required', 'in:monthly,yearly'],
            'stripe_price_id' => ['nullable', 'string', 'max:255'],
            'annual_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'annual_stripe_price_id' => ['nullable', 'string', 'max:255'],

            // Prices in the other platform currencies, keyed by currency code
            // (prices[GBP][price], prices[GBP][stripe_price_id], plus the annual
            // variant fields). The catalogue publishes an explicit price list in
            // every supported currency, so entries the admin enters here persist;
            // GymPackage::normalizePrices drops unsupported codes and empties.
            'prices' => ['nullable', 'array'],
            'prices.*' => ['nullable', 'array'],
            'prices.*.price' => ['nullable', 'numeric', 'min:0'],
            'prices.*.stripe_price_id' => ['nullable', 'string', 'max:255'],
            'prices.*.annual_price' => ['nullable', 'numeric', 'min:0'],
            'prices.*.annual_stripe_price_id' => ['nullable', 'string', 'max:255'],

            // Feature flags
            'features' => ['nullable', 'array'],
            'features.classes_enabled' => ['nullable', 'boolean'],
            'features.kiosk_signin_register_enabled' => ['nullable', 'boolean'],
            'features.kiosk_signin_register_plus_enabled' => ['nullable', 'boolean'],
            'features.kiosk_signout_enabled' => ['nullable', 'boolean'],
            'features.kiosk_signout_plus_enabled' => ['nullable', 'boolean'],
            'features.kiosk_register_enabled' => ['nullable', 'boolean'],
            'features.kiosk_register_plus_enabled' => ['nullable', 'boolean'],
            'features.kiosk_pos_enabled' => ['nullable', 'boolean'],
            'features.kiosk_qr_code' => ['nullable', 'boolean'],
            'features.fingerprint' => ['nullable', 'boolean'],
            'features.fingerprint_explicit' => ['nullable', 'boolean'],
            'features.fingerprint_plus_derived' => ['nullable', 'boolean'],
            'features.kiosk_rfid' => ['nullable', 'boolean'],
            'features.access_qr' => ['nullable', 'boolean'],
            'features.access_fingerprint' => ['nullable', 'boolean'],
            'features.access_rfid' => ['nullable', 'boolean'],
            'features.rfid_access' => ['nullable', 'boolean'],
            'features.reports_enabled' => ['nullable', 'boolean'],
            'features.reach_enabled' => ['nullable', 'boolean'],
            'features.website_enabled' => ['nullable', 'boolean'],

            // Limits (null/empty means unlimited)
            'limits' => ['nullable', 'array'],
            'limits.max_members' => ['nullable', 'integer', 'min:1'],
            'limits.monthly_email_limit' => ['nullable', 'integer', 'min:1'],
            'limits.max_gyms' => ['nullable', 'integer', 'min:1'],
            'limits.max_classes' => ['nullable', 'integer', 'min:0'],
            'limits.max_trainers' => ['nullable', 'integer', 'min:0'],
            'limits.kiosk_licenses' => ['nullable', 'integer', 'min:0'],
            'limits.kiosk_signin_register_licenses' => ['nullable', 'integer', 'min:0'],
            'limits.kiosk_signin_register_plus_licenses' => ['nullable', 'integer', 'min:0'],
            'limits.kiosk_signout_licenses' => ['nullable', 'integer', 'min:0'],
            'limits.kiosk_signout_plus_licenses' => ['nullable', 'integer', 'min:0'],
            'limits.kiosk_register_licenses' => ['nullable', 'integer', 'min:0'],
            'limits.kiosk_register_plus_licenses' => ['nullable', 'integer', 'min:0'],
            'limits.kiosk_pos_licenses' => ['nullable', 'integer', 'min:0'],

            // Per-terminal mode selections (Standard/PLUS) for auth terminal families.
            'terminal_modes' => ['nullable', 'array'],
            'terminal_modes.signin_register' => ['nullable', 'array'],
            'terminal_modes.signin_register.*' => ['in:standard,plus'],
            'terminal_modes.signout' => ['nullable', 'array'],
            'terminal_modes.signout.*' => ['in:standard,plus'],
            'terminal_modes.register' => ['nullable', 'array'],
            'terminal_modes.register.*' => ['in:standard,plus'],
        ]);

        $posLicenseRules = [
            ['feature' => 'kiosk_pos_enabled', 'limit' => 'kiosk_pos_licenses', 'label' => 'POS terminal'],
        ];

        $validator->after(function (ValidationValidator $validator) use ($request, $posLicenseRules): void {
            $anyNonPosKioskEnabled = $request->boolean('features.kiosk_signin_register_enabled')
                || $request->boolean('features.kiosk_signout_enabled')
                || $request->boolean('features.kiosk_register_enabled');

            if ($anyNonPosKioskEnabled) {
                $sharedKioskLicenseValue = $request->input('limits.kiosk_licenses');

                if ($sharedKioskLicenseValue === null || $sharedKioskLicenseValue === '' || ! is_numeric($sharedKioskLicenseValue) || (int) $sharedKioskLicenseValue < 1) {
                    $validator->errors()->add(
                        'limits.kiosk_licenses',
                        'Shared kiosk plan limit must be at least 1 when any kiosk terminal type is enabled.'
                    );
                }
            }

            foreach ($posLicenseRules as $rule) {
                $featureKey = (string) $rule['feature'];
                $limitKey = (string) $rule['limit'];
                $label = (string) $rule['label'];

                if (! $request->boolean("features.{$featureKey}")) {
                    continue;
                }

                $licenseValue = $request->input("limits.{$limitKey}");

                if ($licenseValue === null || $licenseValue === '' || ! is_numeric($licenseValue) || (int) $licenseValue < 1) {
                    $validator->errors()->add(
                        "limits.{$limitKey}",
                        "{$label} licenses must be at least 1 when the terminal is enabled."
                    );
                }
            }

            if (! $request->boolean('features.classes_enabled')) {
                return;
            }

            $maxClasses = $request->input('limits.max_classes');
            if ($maxClasses === null || $maxClasses === '' || ! is_numeric($maxClasses) || (int) $maxClasses < 1) {
                $validator->errors()->add(
                    'limits.max_classes',
                    'Classes must be at least 1 when Classes & scheduling is enabled.'
                );
            }

            $maxTrainers = $request->input('limits.max_trainers');
            if ($maxTrainers === null || $maxTrainers === '' || ! is_numeric($maxTrainers) || (int) $maxTrainers < 1) {
                $validator->errors()->add(
                    'limits.max_trainers',
                    'Trainers must be at least 1 when Classes & scheduling is enabled.'
                );
            }
        });

        $validated = $validator->validate();

        // Checkbox booleans
        $validated['is_active'] = $request->boolean('is_active');
        $validated['is_public'] = $request->boolean('is_public');

        $validated['currency'] = strtoupper(trim((string) $validated['currency']));

        // Only rewrite `prices` when the request actually carries a price map.
        // A save from a form that does not manage per-currency prices leaves the
        // stored entries (monthly and annual variants) untouched instead of
        // clearing them.
        if (array_key_exists('prices', $validated)) {
            $validated['prices'] = GymPackage::normalizePrices($validated['prices'] ?? [], $validated['currency']);
        }

        if (array_key_exists('annual_price', $validated)) {
            $validated['annual_price'] = is_numeric($validated['annual_price'])
                ? round((float) $validated['annual_price'], 2)
                : null;
        }
        if (array_key_exists('annual_stripe_price_id', $validated)) {
            $validated['annual_stripe_price_id'] = trim((string) $validated['annual_stripe_price_id']) ?: null;
        }

        $features = $validated['features'] ?? [];

        $classesEnabled = (bool) data_get($features, 'classes_enabled', false);
        $signinRegisterEnabled = (bool) data_get($features, 'kiosk_signin_register_enabled', false);
        $signoutEnabled = (bool) data_get($features, 'kiosk_signout_enabled', false);
        $registerEnabled = (bool) data_get($features, 'kiosk_register_enabled', false);
        $kioskPosEnabled = (bool) data_get($features, 'kiosk_pos_enabled', false);
        $reportsEnabled = (bool) data_get($features, 'reports_enabled', false);
        $reachEnabled = (bool) data_get($features, 'reach_enabled', false);
        $websiteEnabled = (bool) data_get($features, 'website_enabled', false);

        $limits = $validated['limits'] ?? [];

        $anyKioskEnabled = $signinRegisterEnabled
            || $signoutEnabled
            || $registerEnabled;

        $sharedNonPosKioskLicenses = $this->normalizeSharedKioskLicenseLimit(
            data_get($limits, 'kiosk_licenses'),
            $anyKioskEnabled
        );

        $signinRegisterLicenses = $this->sharedKioskFamilyLicenseLimit($sharedNonPosKioskLicenses, $signinRegisterEnabled);
        $signoutLicenses = $this->sharedKioskFamilyLicenseLimit($sharedNonPosKioskLicenses, $signoutEnabled);
        $registerLicenses = $this->sharedKioskFamilyLicenseLimit($sharedNonPosKioskLicenses, $registerEnabled);
        $posLicenses = $this->normalizeLicenseLimit(
            data_get($limits, 'kiosk_pos_licenses'),
            $kioskPosEnabled
        );

        $fingerprintExplicit = (bool) (
            data_get($features, 'fingerprint', false)
            || data_get($features, 'fingerprint_explicit', false)
            || data_get($features, 'access_fingerprint', false)
        );

        $terminalModes = $request->input('terminal_modes', []);
        $terminalModes = is_array($terminalModes) ? $terminalModes : [];

        $signinRegisterPlusLicenses = count($this->normalizePlusTerminalSelections(
            data_get($terminalModes, 'signin_register'),
            $signinRegisterLicenses,
            $signinRegisterEnabled
        ));
        $signoutPlusLicenses = count($this->normalizePlusTerminalSelections(
            data_get($terminalModes, 'signout'),
            $signoutLicenses,
            $signoutEnabled
        ));
        $registerPlusLicenses = count($this->normalizePlusTerminalSelections(
            data_get($terminalModes, 'register'),
            $registerLicenses,
            $registerEnabled
        ));

        if ($fingerprintExplicit) {
            $signinRegisterPlusLicenses = $signinRegisterEnabled ? $signinRegisterLicenses : 0;
            $signoutPlusLicenses = $signoutEnabled ? $signoutLicenses : 0;
            $registerPlusLicenses = $registerEnabled ? $registerLicenses : 0;
        }

        $signinRegisterPlusEnabled = $signinRegisterEnabled && $signinRegisterPlusLicenses > 0;
        $signoutPlusEnabled = $signoutEnabled && $signoutPlusLicenses > 0;
        $registerPlusEnabled = $registerEnabled && $registerPlusLicenses > 0;

        $anyPlusEnabled = $signinRegisterPlusEnabled
            || $signoutPlusEnabled
            || $registerPlusEnabled;

        $qrCodeIncluded = (bool) (
            data_get($features, 'kiosk_qr_code', false)
            || data_get($features, 'access_qr', false)
        );
        $fingerprintIncluded = $fingerprintExplicit || $anyPlusEnabled;
        $rfidIncluded = (bool) (
            data_get($features, 'kiosk_rfid', false)
            || data_get($features, 'access_rfid', false)
            || data_get($features, 'rfid_access', false)
        );

        $validated['features'] = [
            // Canonical feature keys.
            'classes_enabled' => $classesEnabled,
            'kiosk_signin_register_enabled' => $signinRegisterEnabled,
            'kiosk_signin_register_plus_enabled' => $signinRegisterPlusEnabled,
            'kiosk_signout_enabled' => $signoutEnabled,
            'kiosk_signout_plus_enabled' => $signoutPlusEnabled,
            'kiosk_register_enabled' => $registerEnabled,
            'kiosk_register_plus_enabled' => $registerPlusEnabled,
            'kiosk_pos_enabled' => $kioskPosEnabled,
            'reports_enabled' => $reportsEnabled,
            'reach_enabled' => $reachEnabled,
            'website_enabled' => $websiteEnabled,

            // Legacy compatibility keys used by existing middleware/routes/UI.
            'classes' => $classesEnabled,
            'epos' => $kioskPosEnabled,
            'kiosk' => $anyKioskEnabled,
            'kiosk_pin' => $anyKioskEnabled,
            'kiosk_qr_code' => $qrCodeIncluded,
            'reports' => $reportsEnabled,
            'reach' => $reachEnabled,
            'fingerprint' => $fingerprintIncluded,
            'fingerprint_explicit' => $fingerprintExplicit,
            'kiosk_rfid' => $rfidIncluded,
            'website' => $websiteEnabled,
        ];

        $maxClasses = $this->normalizeClassesLimit(data_get($limits, 'max_classes'));
        $maxTrainers = $this->normalizeTrainerLimit(data_get($limits, 'max_trainers'));
        $monthlyEmailLimit = $this->normalizeLimit(data_get($limits, 'monthly_email_limit'));

        if (! $classesEnabled) {
            $maxClasses = 0;
            $maxTrainers = 0;
        }

        $validated['limits'] = [
            'max_members' => $this->normalizeLimit(data_get($limits, 'max_members')),
            'monthly_email_limit' => $monthlyEmailLimit,
            'max_gyms' => $this->normalizeLimit(data_get($limits, 'max_gyms')),
            'max_classes' => $maxClasses,

            // Canonical limits.
            'max_trainers' => $maxTrainers,
            'kiosk_licenses' => $sharedNonPosKioskLicenses,
            'kiosk_signin_register_licenses' => $signinRegisterLicenses,
            'kiosk_signin_register_plus_licenses' => $signinRegisterPlusLicenses,
            'kiosk_signout_licenses' => $signoutLicenses,
            'kiosk_signout_plus_licenses' => $signoutPlusLicenses,
            'kiosk_register_licenses' => $registerLicenses,
            'kiosk_register_plus_licenses' => $registerPlusLicenses,
            'kiosk_pos_licenses' => $posLicenses,

            // Legacy limits for existing consumers.
            'max_staff_seats' => $maxTrainers,
            'max_pos_terminals' => $posLicenses,
            'email_sends_monthly' => $monthlyEmailLimit,
        ];

        if (! isset($validated['display_order'])) {
            $validated['display_order'] = 0;
        }

        return $validated;
    }

    private function normalizeLimit($raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (! is_numeric($raw)) {
            return null;
        }

        $value = (int) $raw;
        if ($value <= 0) {
            return null;
        }

        return $value;
    }

    private function normalizeTrainerLimit($raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (! is_numeric($raw)) {
            return null;
        }

        $value = (int) $raw;
        if ($value < 0) {
            return null;
        }

        return $value;
    }

    private function normalizeClassesLimit($raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (! is_numeric($raw)) {
            return null;
        }

        $value = (int) $raw;
        if ($value < 0) {
            return null;
        }

        return $value;
    }

    private function normalizeNullableZeroLimit($raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (! is_numeric($raw)) {
            return null;
        }

        return max(0, (int) $raw);
    }

    private function normalizeSharedKioskLicenseLimit($raw, bool $enabled): ?int
    {
        if (! $enabled) {
            return $this->normalizeNullableZeroLimit($raw);
        }

        if ($raw === null || $raw === '' || ! is_numeric($raw)) {
            return 1;
        }

        return max(1, (int) $raw);
    }

    private function sharedKioskFamilyLicenseLimit(?int $sharedLimit, bool $enabled): int
    {
        if (! $enabled) {
            return 0;
        }

        return max(1, (int) $sharedLimit);
    }

    private function normalizeLicenseLimit($raw, bool $enabled): int
    {
        if (! $enabled) {
            return 0;
        }

        if ($raw === null || $raw === '') {
            return 1;
        }

        if (! is_numeric($raw)) {
            return 1;
        }

        $value = (int) $raw;
        if ($value <= 0) {
            return 1;
        }

        return $value;
    }

    /**
     * @return array<int, int> Sorted terminal slot numbers set to PLUS.
     */
    private function normalizePlusTerminalSelections(mixed $rawModes, int $licenseCount, bool $enabled): array
    {
        if (! $enabled || $licenseCount <= 0 || ! is_array($rawModes)) {
            return [];
        }

        $selected = [];
        for ($slot = 1; $slot <= $licenseCount; $slot++) {
            $mode = (string) data_get($rawModes, (string) $slot, 'standard');
            if ($mode === 'plus') {
                $selected[$slot] = $slot;
            }
        }

        return array_values($selected);
    }
}
