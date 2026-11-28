<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Models\GymSmsAddon;
use App\Models\GymSmsAlphaSenderRegistration;
use App\Models\SmsCreditLedger;
use App\Models\SmsDestinationRate;
use App\Models\SmsMessage;
use App\Models\SmsNumberChargeConfig;
use App\Models\SmsTopupProduct;
use App\Services\SmsAlphaSenderCatalog;
use App\Services\SmsBillingService;
use App\Services\TwilioConfigService;
use App\Services\TwilioService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminSmsPackagesController extends Controller
{
    use ReadsScalarQueryInput;

    /**
     * Twilio message statuses that have reached a final outcome. Anything
     * outside these two lists (queued, sending, accepted) is still in flight
     * and is excluded from the delivery-rate denominator.
     */
    private const DELIVERED_STATUSES = ['delivered', 'sent'];

    private const FAILED_STATUSES = ['undelivered', 'failed'];

    private const METRICS_CACHE_KEY = 'admin.sms-packages.metrics';

    private const METRICS_CACHE_TTL = 900;

    protected function authorizeAdmin(Request $request): void
    {
        if (!$request->user()?->isSoftwareAdmin()) {
            abort(403, 'Unauthorized access.');
        }
    }

    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        $smsPackagesPayload = [
            'meta' => [
                'title' => 'SMS Packages',
                'subtitle' => 'Top-up packages gyms can buy, and how much SMS credit they are using.',
            ],
            'routes' => $this->payloadRoutes(),
            'metrics' => $this->metrics(),
            'list' => $this->listPayload($request),
        ];

        return view('admin.sms-packages.index', compact('smsPackagesPayload'));
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json(['list' => $this->listPayload($request)]);
    }

    public function state(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json(['metrics' => $this->metrics()]);
    }

    public function export(Request $request): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $products = SmsTopupProduct::query()->orderBy('display_order')->orderBy('id')->get();
        $ukRate = $this->ukRatePence();

        return response()->streamDownload(function () use ($products, $ukRate): void {
            $handle = fopen('php://output', 'wb');
            fputcsv($handle, ['Name', 'Credit (GBP)', 'Price (GBP)', 'Estimated UK sends', 'Stripe price ID', 'Status', 'Display order', 'Created']);

            foreach ($products as $product) {
                fputcsv($handle, [
                    $product->name,
                    number_format((int) $product->credit_amount_pence / 100, 2, '.', ''),
                    number_format((int) $product->price_pence / 100, 2, '.', ''),
                    $ukRate ? intdiv((int) $product->credit_amount_pence, $ukRate) : '',
                    (string) $product->stripe_price_id,
                    $product->is_active ? 'Active' : 'Inactive',
                    (int) $product->display_order,
                    optional($product->created_at)->toDateTimeString(),
                ]);
            }

            fclose($handle);
        }, 'sms-topup-packages.csv', ['Content-Type' => 'text/csv']);
    }

    public function productsStore(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $this->validateProduct($request);

        $product = SmsTopupProduct::query()->create($validated);
        $this->forgetMetrics();

        return response()->json([
            'message' => 'Top-up package created.',
            'product' => $this->formatRow($product, $this->ukRatePence()),
        ], 201);
    }

    public function productsUpdate(Request $request, SmsTopupProduct $product): JsonResponse
    {
        $this->authorizeAdmin($request);

        $product->update($this->validateProduct($request, $product));
        $this->forgetMetrics();

        return response()->json([
            'message' => 'Top-up package saved.',
            'product' => $this->formatRow($product->fresh(), $this->ukRatePence()),
        ]);
    }

    public function productsStatus(Request $request, SmsTopupProduct $product): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'action' => ['required', Rule::in(['activate', 'deactivate'])],
        ]);

        $activating = $validated['action'] === 'activate';

        if ($activating && trim((string) $product->stripe_price_id) === '') {
            return response()->json([
                'message' => 'Add a Stripe price ID before activating this package — gyms cannot check out without one.',
                'errors' => ['stripe_price_id' => ['A Stripe price ID is required to activate a package.']],
            ], 422);
        }

        $product->forceFill(['is_active' => $activating])->save();
        $this->forgetMetrics();

        return response()->json([
            'message' => $activating ? 'Package activated.' : 'Package deactivated.',
            'product' => $this->formatRow($product->fresh(), $this->ukRatePence()),
        ]);
    }

    public function productsDestroy(Request $request, SmsTopupProduct $product): JsonResponse
    {
        $this->authorizeAdmin($request);

        if ($product->is_active) {
            return response()->json([
                'message' => 'Deactivate the package before deleting it.',
            ], 422);
        }

        $request->validate([
            'confirm_name' => ['required', 'string', Rule::in([$product->name])],
        ], [
            'confirm_name.in' => 'The name you typed does not match this package.',
        ]);

        $product->delete();
        $this->forgetMetrics();

        return response()->json(['message' => 'Package deleted.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateProduct(Request $request, ?SmsTopupProduct $product = null): array
    {
        $validated = $request->validate([
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('sms_topup_products', 'name')->ignore($product?->id),
            ],
            'credit_amount_pence' => ['required', 'integer', 'min:1', 'max:100000000'],
            'price_pence' => ['required', 'integer', 'min:1', 'max:100000000'],
            'stripe_price_id' => ['nullable', 'string', 'max:255'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $stripePriceId = trim((string) ($validated['stripe_price_id'] ?? '')) ?: null;
        $isActive = $request->boolean('is_active', $product?->is_active ?? false);

        if ($isActive && $stripePriceId === null) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'stripe_price_id' => 'A Stripe price ID is required to activate a package.',
            ]);
        }

        return [
            'name' => (string) $validated['name'],
            'credit_amount_pence' => (int) $validated['credit_amount_pence'],
            'price_pence' => (int) $validated['price_pence'],
            'stripe_price_id' => $stripePriceId,
            'display_order' => (int) ($validated['display_order'] ?? 0),
            'is_active' => $isActive,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function payloadRoutes(): array
    {
        return [
            'data' => route('admin.sms-packages.data'),
            'state' => route('admin.sms-packages.state'),
            'export' => route('admin.sms-packages.export'),
            'store' => route('admin.sms-packages.products.store'),
            'update' => route('admin.sms-packages.products.update', ['product' => '__ID__']),
            'destroy' => route('admin.sms-packages.products.destroy', ['product' => '__ID__']),
            'status' => route('admin.sms-packages.products.status', ['product' => '__ID__']),
            'charges' => route('admin.sms-packages.charges.index'),
            'rates' => route('admin.sms-packages.rates.index'),
            'provisioning' => route('admin.sms-packages.provisioning'),
            'alphaCountries' => route('admin.sms-packages.alpha-sender.countries'),
            'alphaRegistrations' => route('admin.sms-packages.alpha-sender.registrations'),
            'smsSettings' => route('admin.settings.index', ['tab' => 'sms']),
        ];
    }

    /**
     * The current UK per-segment rate in pence, used to turn a credit balance
     * into an estimated send count. Null when no GB rate has been imported.
     */
    private function ukRatePence(): ?int
    {
        $rate = SmsDestinationRate::query()
            ->where('iso_code', 'GB')
            ->value('rate_pence_per_segment');

        return $rate > 0 ? (int) $rate : null;
    }

    private function forgetMetrics(): void
    {
        Cache::forget(self::METRICS_CACHE_KEY);
    }

    /**
     * @return array<string, mixed>
     */
    private function metrics(): array
    {
        return Cache::remember(
            self::METRICS_CACHE_KEY,
            self::METRICS_CACHE_TTL,
            fn (): array => $this->buildMetrics(),
        );
    }

    /**
     * Every figure here comes from real records. Usage tables live on the
     * tenant storage connection, so each aggregate is guarded — an
     * unreachable table yields null and the card renders "Not available"
     * rather than a zero that reads like a real measurement.
     *
     * @return array<string, mixed>
     */
    private function buildMetrics(): array
    {
        $total = SmsTopupProduct::query()->count();
        $active = SmsTopupProduct::query()->where('is_active', true)->count();

        $windowStart = now()->subDays(30);
        $previousStart = now()->subDays(60);

        return [
            'generatedAt' => now()->toIso8601String(),
            'ukRatePence' => $this->ukRatePence(),
            'packages' => [
                'total' => $total,
                'active' => $active,
                'inactive' => $total - $active,
                'unlinked' => SmsTopupProduct::query()
                    ->where(fn ($query) => $query->whereNull('stripe_price_id')->orWhere('stripe_price_id', ''))
                    ->count(),
            ],
            'credit' => $this->guarded(fn (): array => [
                'balancePence' => (int) GymSmsAddon::query()->sum('credit_balance_pence'),
                'gyms' => GymSmsAddon::query()->where('credit_balance_pence', '>', 0)->count(),
            ]),
            'sent' => $this->guarded(function () use ($windowStart, $previousStart): array {
                $current = SmsMessage::query()
                    ->where('direction', 'outbound')
                    ->where('created_at', '>=', $windowStart)
                    ->count();
                $previous = SmsMessage::query()
                    ->where('direction', 'outbound')
                    ->whereBetween('created_at', [$previousStart, $windowStart])
                    ->count();

                return [
                    'last30d' => $current,
                    'previous30d' => $previous,
                    'changePercent' => $previous > 0
                        ? round((($current - $previous) / $previous) * 100, 1)
                        : null,
                ];
            }),
            'delivery' => $this->guarded(function () use ($windowStart): array {
                $base = SmsMessage::query()
                    ->where('direction', 'outbound')
                    ->where('created_at', '>=', $windowStart);

                $delivered = (clone $base)->whereIn('twilio_status', self::DELIVERED_STATUSES)->count();
                $failed = (clone $base)->whereIn('twilio_status', self::FAILED_STATUSES)->count();
                $settled = $delivered + $failed;

                return [
                    'delivered' => $delivered,
                    'failed' => $failed,
                    'percent' => $settled > 0 ? round(($delivered / $settled) * 100, 1) : null,
                ];
            }),
            'topups' => $this->guarded(function () use ($windowStart): array {
                $query = SmsCreditLedger::query()
                    ->where('type', 'topup')
                    ->where('created_at', '>=', $windowStart);

                return [
                    'pence' => (int) (clone $query)->sum('amount_pence'),
                    'count' => (clone $query)->count(),
                ];
            }),
        ];
    }

    /**
     * @param  callable():array<string, mixed>  $resolver
     * @return array<string, mixed>|null
     */
    private function guarded(callable $resolver): ?array
    {
        try {
            return $resolver();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function listPayload(Request $request): array
    {
        $status = $this->scalarInput($request, 'status', '');
        $search = trim($this->scalarInput($request, 'search', ''));
        $sort = $this->scalarInput($request, 'sort', 'order');
        $direction = strtolower($this->scalarInput($request, 'direction', 'asc')) === 'desc' ? 'desc' : 'asc';
        $perPage = min(100, max(5, (int) $request->query('per_page', 15)));

        $sortColumns = [
            'name' => 'name',
            'credit' => 'credit_amount_pence',
            'price' => 'price_pence',
            'order' => 'display_order',
            'created' => 'created_at',
        ];
        $sortColumn = $sortColumns[$sort] ?? 'display_order';

        $query = SmsTopupProduct::query();

        if ($status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        } elseif ($status === 'unlinked') {
            $query->where(fn ($inner) => $inner->whereNull('stripe_price_id')->orWhere('stripe_price_id', ''));
        }

        if ($search !== '') {
            $query->where(fn ($inner) => $inner
                ->where('name', 'like', "%{$search}%")
                ->orWhere('stripe_price_id', 'like', "%{$search}%"));
        }

        $paginator = $query
            ->orderBy($sortColumn, $direction)
            ->orderBy('id')
            ->paginate($perPage, ['*'], 'page', max(1, (int) $request->query('page', 1)));

        $ukRate = $this->ukRatePence();
        $allCount = SmsTopupProduct::query()->count();
        $activeCount = SmsTopupProduct::query()->where('is_active', true)->count();

        return [
            'rows' => $paginator->getCollection()
                ->map(fn (SmsTopupProduct $product): array => $this->formatRow($product, $ukRate))
                ->all(),
            'filters' => [
                'status' => $status,
                'search' => $search,
                'sort' => $sort,
                'direction' => $direction,
                'perPage' => $perPage,
            ],
            'statusCounts' => [
                'all' => $allCount,
                'active' => $activeCount,
                'inactive' => $allCount - $activeCount,
                'unlinked' => SmsTopupProduct::query()
                    ->where(fn ($inner) => $inner->whereNull('stripe_price_id')->orWhere('stripe_price_id', ''))
                    ->count(),
            ],
            'pagination' => [
                'currentPage' => $paginator->currentPage(),
                'lastPage' => $paginator->lastPage(),
                'perPage' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'ukRatePence' => $ukRate,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatRow(SmsTopupProduct $product, ?int $ukRatePence): array
    {
        $creditPence = (int) $product->credit_amount_pence;
        $pricePence = (int) $product->price_pence;
        $stripePriceId = trim((string) $product->stripe_price_id);

        return [
            'id' => $product->id,
            'name' => $product->name,
            'creditPence' => $creditPence,
            'credit' => round($creditPence / 100, 2),
            'pricePence' => $pricePence,
            'price' => round($pricePence / 100, 2),
            'stripePriceId' => $stripePriceId !== '' ? $stripePriceId : null,
            'displayOrder' => (int) $product->display_order,
            'isActive' => (bool) $product->is_active,
            'status' => $product->is_active ? 'active' : 'inactive',
            'estimatedUkSends' => $ukRatePence ? intdiv($creditPence, $ukRatePence) : null,
            'creditPerPound' => $pricePence > 0 ? round($creditPence / $pricePence, 2) : null,
            'createdAt' => optional($product->created_at)->toIso8601String(),
        ];
    }

    public function chargesIndex(Request $request): View
    {
        $this->authorizeAdmin($request);

        return view('admin.sms-packages.number-charges', [
            'configs' => SmsNumberChargeConfig::query()->orderBy('country_iso')->orderBy('number_type')->get(),
            'rates' => SmsDestinationRate::query()->orderBy('country_name')->get(['iso_code', 'country_name']),
        ]);
    }

    public function chargesStore(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'country_iso' => ['required', 'string', 'size:2'],
            'number_type' => ['required', Rule::in(['local', 'mobile', 'toll_free'])],
            'monthly_charge_pence' => ['required', 'integer', 'min:1', 'max:100000000'],
            'stripe_price_id' => ['nullable', 'string', 'max:255'],
            'is_visible' => ['nullable', 'boolean'],
        ]);

        SmsNumberChargeConfig::query()->updateOrCreate(
            [
                'country_iso' => strtoupper((string) $validated['country_iso']),
                'number_type' => (string) $validated['number_type'],
            ],
            [
                'monthly_charge_pence' => (int) $validated['monthly_charge_pence'],
                'stripe_price_id' => trim((string) ($validated['stripe_price_id'] ?? '')) ?: null,
                'is_visible' => $request->boolean('is_visible', true),
            ],
        );

        return redirect()
            ->route('admin.sms-packages.charges.index')
            ->with('success', 'SMS number charge saved.');
    }

    public function chargesUpdate(Request $request, SmsNumberChargeConfig $config): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'monthly_charge_pence' => ['sometimes', 'required', 'integer', 'min:1', 'max:100000000'],
            'stripe_price_id' => ['nullable', 'string', 'max:255'],
            'is_visible' => ['nullable', 'boolean'],
        ]);

        $config->fill($validated);
        if ($request->has('stripe_price_id')) {
            $config->stripe_price_id = trim((string) $request->input('stripe_price_id', '')) ?: null;
        }
        if ($request->has('is_visible')) {
            $config->is_visible = $request->boolean('is_visible');
        }
        $config->save();

        return redirect()
            ->route('admin.sms-packages.charges.index')
            ->with('success', 'SMS number charge updated.');
    }

    public function ratesIndex(Request $request): View
    {
        $this->authorizeAdmin($request);

        return view('admin.sms-packages.destination-rates', [
            'rates' => SmsDestinationRate::query()->orderBy('country_name')->paginate(100),
        ]);
    }

    public function ratesUpdate(Request $request, SmsDestinationRate $rate): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $rate->update([
            'is_active' => (bool) $validated['is_active'],
        ]);

        return redirect()
            ->route('admin.sms-packages.rates.index')
            ->with('success', 'Destination rate updated.');
    }

    public function provisioning(Request $request): View
    {
        $this->authorizeAdmin($request);

        return view('admin.sms-packages.provisioning-issues', [
            'issues' => GymSmsAddon::query()
                ->whereIn('provisioning_status', ['stripe_paid_twilio_pending', 'failed'])
                ->orderByDesc('updated_at')
                ->get(),
            'gyms' => Gym::query()->get()->keyBy('id'),
        ]);
    }

    public function retryProvision(Request $request, Gym $gym, TwilioService $twilioService): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $addon = GymSmsAddon::query()->where('gym_id', $gym->id)->first();
        if (!$addon instanceof GymSmsAddon) {
            return redirect()
                ->route('admin.sms-packages.provisioning')
                ->with('error', 'No SMS addon record was found for that gym.');
        }

        $selectedNumber = trim((string) $addon->twilio_phone_number);
        if ($selectedNumber === '') {
            return redirect()
                ->route('admin.sms-packages.provisioning')
                ->with('error', 'The pending addon does not have a selected phone number to retry.');
        }

        try {
            $purchase = $twilioService->purchaseNumber($selectedNumber, $this->twilioCallbackConfig($gym));
        } catch (\Throwable $e) {
            $addon->forceFill([
                'status' => 'inactive',
                'provisioning_status' => 'failed',
            ])->save();

            report($e);

            return redirect()
                ->route('admin.sms-packages.provisioning')
                ->with('error', 'Twilio provisioning retry failed. The addon has been marked as failed for further review.');
        }

        $addon->forceFill([
            'status' => 'active',
            'provisioning_status' => 'complete',
            'twilio_phone_number' => (string) ($purchase->phoneNumber ?? $selectedNumber),
            'twilio_phone_number_sid' => (string) ($purchase->sid ?? ''),
            'twilio_messaging_service_sid' => (string) ($purchase->messagingServiceSid ?? ''),
        ])->save();

        return redirect()
            ->route('admin.sms-packages.provisioning')
            ->with('success', 'SMS provisioning retried successfully.');
    }

    /**
     * Give up on a number order that cannot be finished: take the monthly
     * charge off the gym's subscription and clear the order, so the owner
     * can choose another number. Without this the charge ran until someone
     * deleted it by hand in Stripe.
     */
    public function cancelProvision(Request $request, Gym $gym, SmsBillingService $smsBillingService): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $addon = GymSmsAddon::query()->where('gym_id', $gym->id)->first();
        if (!$addon instanceof GymSmsAddon
            || !in_array($addon->provisioning_status, ['stripe_paid_twilio_pending', 'failed'], true)) {
            return redirect()
                ->route('admin.sms-packages.provisioning')
                ->with('error', 'That gym has no unfinished number order to cancel.');
        }

        try {
            $smsBillingService->removeNumberSubscriptionItem($addon);
        } catch (\Throwable $e) {
            report($e);

            return redirect()
                ->route('admin.sms-packages.provisioning')
                ->with('error', 'Stripe did not remove the monthly number charge, so the order has not been cancelled. Try again, or delete the charge in Stripe first.');
        }

        $addon->forceFill([
            'status' => 'inactive',
            'provisioning_status' => 'none',
            'twilio_phone_number' => null,
            'number_country_iso' => null,
            'number_type' => null,
            'stripe_subscription_item_id' => null,
            'monthly_charge_amount_pence' => null,
        ])->save();

        return redirect()
            ->route('admin.sms-packages.provisioning')
            ->with('success', 'Order cancelled and the monthly number charge removed. The gym can now choose another number.');
    }

    public function alphaSenderCountries(Request $request, SmsAlphaSenderCatalog $catalog): View
    {
        $this->authorizeAdmin($request);

        return view('admin.sms-packages.alpha-sender-countries', [
            'countries' => $catalog->all()->sortBy('country_name')->values(),
        ]);
    }

    public function alphaSenderRegistrations(Request $request): View
    {
        $this->authorizeAdmin($request);

        return view('admin.sms-packages.alpha-sender-registrations', [
            'registrations' => GymSmsAlphaSenderRegistration::query()
                ->with('addon.gym')
                ->orderByRaw("FIELD(status, 'requested', 'pending', 'approved', 'paused', 'rejected')")
                ->orderBy('country_iso')
                ->get(),
        ]);
    }

    public function updateAlphaSenderRegistration(Request $request, GymSmsAlphaSenderRegistration $registration, TwilioService $twilioService): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['required', Rule::in(['pending', 'approved', 'rejected', 'paused'])],
            'admin_notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $addon = $registration->addon;
        if (!$addon instanceof GymSmsAddon) {
            return redirect()
                ->route('admin.sms-packages.alpha-sender.registrations')
                ->with('error', 'The related SMS addon could not be found.');
        }

        $updates = [
            'status' => (string) $validated['status'],
            'admin_notes' => trim((string) ($validated['admin_notes'] ?? '')) ?: null,
            'reviewed_at' => now(),
        ];

        if ((string) $validated['status'] === 'approved') {
            try {
                $updates['twilio_destination_alpha_sender_sid'] = $twilioService->upsertDestinationAlphaSender(
                    (string) $addon->twilio_messaging_service_sid,
                    (string) $registration->sender_id,
                    (string) $registration->country_iso,
                );
            } catch (\Throwable $e) {
                report($e);

                return redirect()
                    ->route('admin.sms-packages.alpha-sender.registrations')
                    ->with('error', 'Twilio could not attach the destination alpha sender for that country.');
            }

            $updates['approved_at'] = now();
        } else {
            $updates['approved_at'] = null;
        }

        $registration->update($updates);

        $this->refreshAddonAlphaSenderStatus($addon);

        return redirect()
            ->route('admin.sms-packages.alpha-sender.registrations')
            ->with('success', 'Alpha sender registration updated.');
    }

    /**
     * @return array<string, string>
     */
    private function twilioCallbackConfig(Gym $gym): array
    {
        $resolvedConfig = app(TwilioConfigService::class)->resolveConfig();
        $baseUrl = rtrim((string) ($resolvedConfig['webhook_base_url'] ?? ''), '/');
        if ($baseUrl === '') {
            $baseUrl = rtrim(url('/'), '/');
        }

        return [
            'friendly_name' => $gym->name . ' SMS',
            'messaging_service_name' => $gym->name . ' SMS',
            'sms_url' => $baseUrl . route('webhooks.twilio.inbound', [], false),
            'status_callback' => $baseUrl . route('webhooks.twilio.status', [], false),
        ];
    }

    private function refreshAddonAlphaSenderStatus(GymSmsAddon $addon): void
    {
        if (trim((string) $addon->alpha_sender_id) === '') {
            $addon->forceFill(['alpha_sender_status' => 'not_configured'])->save();

            return;
        }

        $hasPending = $addon->alphaSenderRegistrations()
            ->whereIn('status', ['requested', 'pending'])
            ->exists();

        $addon->forceFill([
            'alpha_sender_status' => $hasPending ? 'pending_review' : 'ready',
        ])->save();
    }
}
