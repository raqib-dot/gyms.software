<?php

namespace App\Http\Controllers\Addons;

use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Models\GymPackageAddon;
use App\Models\KioskLink;
use App\Services\BillingCurrencyResolver;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use App\Services\StripeBillingConfigService;
use App\Support\Billing\PackageAddonRows;
use App\Support\Billing\PlatformCurrency;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Shop → Add-ons: every add-on in the catalogue, split into the ones already
 * on the gym's plan (included or billed each period) and the ones the owner
 * can add. The Add, Update and Remove buttons post to the same routes as
 * Settings → Billing, which return here.
 */
class PackageAddonsController extends Controller
{
    public function __construct(
        private readonly PackageAddonConfigService $configService,
        private readonly PackageAddonBillingService $billingService,
        private readonly StripeBillingConfigService $stripeBillingConfig,
        private readonly BillingCurrencyResolver $currencyResolver,
        private readonly PackageAddonRows $rows,
    ) {}

    public function index(Request $request): View
    {
        $gym = $request->user()?->gym;
        abort_unless($gym instanceof Gym, 404);

        $package = $gym->effectiveGymPackage();
        $billingCurrency = PlatformCurrency::normalize($this->currencyResolver->resolve($request, $gym));
        $billingPeriod = $this->billingService->gymBillingPeriod($gym);

        $activePackageAddons = GymPackageAddon::storageReady()
            ? GymPackageAddon::query()
                ->where('gym_id', $gym->id)
                ->where('status', 'active')
                ->where('quantity', '>', 0)
                ->get()
                ->keyBy('key')
            : collect();

        $rows = collect($this->rows->build(
            $package,
            $activePackageAddons,
            $billingCurrency,
            $billingPeriod,
            includeUnavailable: true,
        ));

        $stripeConfig = $this->stripeBillingConfig->resolveConfig();
        $platformBillingEnabled = (bool) (($stripeConfig['billing_enabled'] ?? false) && ($stripeConfig['secret'] ?? '') !== '');

        // What the gym pays for its add-ons each period, at the amounts it
        // bought them at.
        $recurringTotalMinor = $rows
            ->where('active', true)
            ->sum(fn (array $row): int => (int) ($row['paid_unit_amount_minor'] ?? 0) * max(1, (int) $row['quantity']));

        // What the plan gives the gym in terminals, what the extra kiosks add,
        // and how many are in use. Extra kiosks are one pool: each can run a
        // check-in kiosk or a POS terminal, so both totals count them.
        $terminals = [
            'kiosks' => [
                'included' => $gym->includedNonPosKioskLicenseLimit(),
                'extra' => $gym->extraKioskAddonQuantity(),
                'total' => $gym->effectiveNonPosKioskLicenseLimit(),
                'in_use' => $gym->activeNonPosKioskLinksCount(),
            ],
            'pos' => [
                'included' => $gym->includedPosTerminalLicenseLimit(),
                'total' => $gym->kioskLicenseLimit(KioskLink::TYPE_POS),
                'in_use' => $gym->activePosTerminalUsageCount(),
            ],
        ];

        return view('addons.package-addons', [
            'terminals' => $terminals,
            'gym' => $gym,
            'package' => $package,
            'billingCurrency' => $billingCurrency,
            'billingPeriod' => $billingPeriod,
            'platformBillingEnabled' => $platformBillingEnabled,
            'billingSkipped' => $gym->isBillingSkipped(),
            'canManageBilling' => (bool) $request->user()?->canManageGym(),
            'onPlanRows' => $rows->whereIn('availability', ['included', 'active'])->values(),
            'availableRows' => $rows->where('availability', 'available')->values(),
            'unavailableRows' => $rows->where('availability', 'unavailable')->values(),
            'recurringTotalLabel' => PlatformCurrency::formatMinor($recurringTotalMinor, $billingCurrency, true)
                .($billingPeriod === 'yearly' ? '/year' : '/month'),
            'recurringCount' => $rows->where('active', true)->count(),
        ]);
    }
}
