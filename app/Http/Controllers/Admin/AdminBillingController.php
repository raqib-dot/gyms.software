<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\StripePaymentFailure;
use App\Services\ClusterSyncJobService;
use App\Services\GoCardlessAdvancedFeaturesService;
use App\Services\GoCardlessPartnerService;
use App\Services\GoCardlessService;
use App\Services\PlatformMrrService;
use App\Services\ServerConnector;
use App\Services\StripeApplicationFeeService;
use App\Services\StripeBillingConfigService;
use App\Services\StripeConnectedAccountService;
use App\Services\StripeConnectStaleResetService;
use App\Services\StripePartnerService;
use App\Support\CsvCell;
use App\Support\Payments\StripeSubscriptionPeriod;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\View\View;
use RuntimeException;
use Stripe\Customer as StripeCustomer;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Stripe\Invoice as StripeInvoice;
use Stripe\PaymentMethod as StripePaymentMethod;
use Stripe\Stripe;
use Stripe\Subscription as StripeSubscription;

class AdminBillingController extends Controller
{
    use ReadsScalarQueryInput;

    /**
     * @var array<int, array{node_uuid: string, node_name: string, node_url: string, message: string}>
     */
    protected array $goCardlessConnectionFetchErrors = [];

    /**
     * @var array<int, array{node_uuid: string, node_name: string, node_url: string, message: string}>
     */
    protected array $stripeConnectionFetchErrors = [];

    public function __construct(
        protected GoCardlessPartnerService $goCardlessPartnerService,
        protected StripePartnerService $stripePartnerService,
        protected ClusterSyncJobService $clusterSyncJobs,
        protected GoCardlessAdvancedFeaturesService $goCardlessAdvancedFeatures,
        protected ServerConnector $serverConnector,
    ) {}

    /**
     * Ensure user is a software admin.
     */
    protected function authorizeAdmin(Request $request): void
    {
        if (! $request->user()->isSoftwareAdmin()) {
            abort(403, 'Unauthorized access.');
        }
    }

    /**
     * Enforce that platform partner-billing administration runs on the admin runtime only.
     */
    protected function authorizeAdminRuntimeNode(): void
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            abort(409, 'This action is only available on the admin node runtime.');
        }
    }

    /**
     * Display the Platform Billing dashboard (React island).
     */
    public function payments(Request $request, StripeBillingConfigService $stripeBillingConfig): View
    {
        $this->authorizeAdmin($request);

        $platformBillingPayload = $this->buildPlatformBillingData($stripeBillingConfig);

        return view('admin.billing.payments', compact('platformBillingPayload'));
    }

    /**
     * Download the current subscription list as CSV.
     */
    public function exportPayments(Request $request, StripeBillingConfigService $stripeBillingConfig): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $data = $this->buildPlatformBillingData($stripeBillingConfig);
        $rows = $data['subscriptions'] ?? [];
        $failures = $data['failedPayments'] ?? [];

        return response()->streamDownload(function () use ($rows, $failures): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Type', 'Gym', 'Plan', 'Status', 'Renewal Date', 'Next Payment Date', 'Amount', 'Currency', 'Payment Method', 'Failure']);

            foreach ($rows as $row) {
                // Gym names are typed in at signup.
                fputcsv($out, CsvCell::row([
                    'subscription',
                    $row['gymName'],
                    $row['planName'],
                    $row['status'],
                    $row['renewalDate'] ?? '',
                    $row['nextPaymentDate'] ?? '',
                    is_int($row['amountDueMinor'] ?? null) ? number_format($row['amountDueMinor'] / 100, 2, '.', '') : '',
                    $row['currency'],
                    $row['paymentMethod']['label'] ?? trim(strtoupper((string) ($row['paymentMethod']['brand'] ?? '')).' '.($row['paymentMethod']['last4'] ?? '')),
                    '',
                ]));
            }

            foreach ($failures as $failure) {
                fputcsv($out, CsvCell::row([
                    'failed_payment',
                    $failure['gymName'],
                    '',
                    'failed',
                    '',
                    $failure['occurredAt'] ?? '',
                    is_int($failure['amountMinor'] ?? null) ? number_format($failure['amountMinor'] / 100, 2, '.', '') : '',
                    $failure['currency'],
                    $failure['paymentMethod'] ?? '',
                    trim(($failure['failureCode'] ?? '').' '.($failure['failureMessage'] ?? '')),
                ]));
            }

            fclose($out);
        }, 'platform-billing-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * Retry payment collection on recently failed Stripe invoices.
     */
    public function retryFailedPayments(Request $request, StripeBillingConfigService $stripeBillingConfig): JsonResponse
    {
        $this->authorizeAdmin($request);

        $stripeConfig = $stripeBillingConfig->resolveConfig();
        $stripeReady = (bool) ($stripeConfig['billing_enabled'] ?? false)
            && trim((string) ($stripeConfig['secret'] ?? '')) !== '';

        if (! $stripeReady) {
            return response()->json(['message' => 'Stripe billing is not configured.'], 422);
        }

        Stripe::setApiKey((string) $stripeConfig['secret']);

        // Ten invoices a request, so a long list cannot time out. The page
        // keeps calling with `after` until `remaining` is 0. Each invoice is
        // placed by its first failure row: a retry that fails again adds a
        // new row, which must not move the invoice back in front of the cursor.
        $after = max(0, (int) $this->scalarInput($request, 'after'));

        $pending = StripePaymentFailure::query()
            ->where('occurred_at', '>=', now()->subDays(30))
            ->whereNotNull('stripe_invoice_id')
            ->groupBy('stripe_invoice_id')
            ->selectRaw('stripe_invoice_id, MIN(id) as first_id')
            ->havingRaw('MIN(id) > ?', [$after])
            ->orderBy('first_id')
            ->toBase()
            ->get()
            ->filter(fn ($row): bool => trim((string) $row->stripe_invoice_id) !== '')
            ->values();

        $batch = $pending->take(10);
        $invoiceIds = $batch->pluck('stripe_invoice_id');

        $results = [];
        $paid = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($invoiceIds as $invoiceId) {
            try {
                $invoice = StripeInvoice::retrieve((string) $invoiceId);

                if ((string) ($invoice->status ?? '') !== 'open') {
                    $skipped++;
                    $results[] = ['invoice' => $invoiceId, 'outcome' => 'skipped', 'detail' => 'Invoice status is '.(string) ($invoice->status ?? 'unknown').'.'];

                    continue;
                }

                $invoice->pay();
                $paid++;
                $results[] = ['invoice' => $invoiceId, 'outcome' => 'paid', 'detail' => 'Payment collected.'];
            } catch (\Throwable $e) {
                $failed++;
                $results[] = ['invoice' => $invoiceId, 'outcome' => 'failed', 'detail' => $e->getMessage()];
            }
        }

        return response()->json([
            'attempted' => $invoiceIds->count(),
            'paid' => $paid,
            'skipped' => $skipped,
            'failed' => $failed,
            'remaining' => $pending->count() - $batch->count(),
            'next_after' => (int) ($batch->last()->first_id ?? $after),
            'results' => $results,
        ]);
    }

    /**
     * Assemble the Platform Billing payload from the local database and the Stripe API.
     *
     * @return array<string, mixed>
     */
    protected function buildPlatformBillingData(StripeBillingConfigService $stripeBillingConfig): array
    {
        $stripeConfig = $stripeBillingConfig->resolveConfig();
        $stripeReady = (bool) ($stripeConfig['billing_enabled'] ?? false)
            && trim((string) ($stripeConfig['secret'] ?? '')) !== '';

        $fetchErrors = [];
        $subscriptionRows = [];

        if ($stripeReady) {
            Stripe::setApiKey((string) $stripeConfig['secret']);
            $subscriptionRows = $this->fetchStripeSubscriptionRows($fetchErrors);
        }

        [$invoiceRows, $revenueSeries, $paidInvoiceCount] = $stripeReady
            ? $this->fetchStripeInvoiceData($fetchErrors)
            : [[], null, 0];

        $mrr = $this->platformMrrEstimate();
        $statusBreakdown = $this->subscriptionStatusBreakdown();
        $failures = $this->recentPaymentFailures();

        $dueSoonRows = array_values(array_filter($subscriptionRows, fn (array $row): bool => $row['isDueSoon'] && ! $row['isPastDue']));
        $pastDueRows = array_values(array_filter($subscriptionRows, fn (array $row): bool => $row['isPastDue']));

        // Stripe reports each subscription's amount in its own currency; keep
        // the buckets apart and headline the largest one.
        $dueByCurrency = static function (array $rows): array {
            $buckets = [];
            foreach ($rows as $row) {
                if (! is_int($row['amountDueMinor'] ?? null)) {
                    continue;
                }
                $code = strtoupper(trim((string) ($row['currency'] ?? ''))) ?: 'GBP';
                $buckets[$code] ??= ['currency' => $code, 'amountMinor' => 0, 'count' => 0];
                $buckets[$code]['amountMinor'] += $row['amountDueMinor'];
                $buckets[$code]['count']++;
            }
            $buckets = array_values($buckets);
            usort($buckets, static fn (array $a, array $b): int => $b['amountMinor'] <=> $a['amountMinor']);

            return $buckets;
        };

        $dueSoonBuckets = $dueByCurrency($dueSoonRows);
        $pastDueBuckets = $dueByCurrency($pastDueRows);

        $currency = $mrr['currency'] ?? 'GBP';
        $failures7 = count(array_filter(
            $failures['rows'],
            static fn (array $row): bool => ($row['occurredAtTs'] ?? 0) >= now()->subDays(7)->timestamp,
        ));

        $successRate = null;
        if ($stripeReady && $paidInvoiceCount + $failures['count30d'] > 0) {
            $successRate = round($paidInvoiceCount / ($paidInvoiceCount + $failures['count30d']) * 100, 1);
        }

        $health = $this->platformBillingHealth(
            $stripeReady,
            $fetchErrors,
            count($pastDueRows) ?: $statusBreakdown['pastDueCount'],
            $failures7,
            $successRate,
            $failures['lastEventAt'],
            trim((string) ($stripeConfig['webhook_secret'] ?? '')) !== '',
        );

        $planNames = array_values(array_unique(array_filter(array_map(
            static fn (array $row): string => (string) $row['planName'],
            $subscriptionRows,
        ), static fn (string $name): bool => $name !== '' && $name !== 'Not set')));
        sort($planNames);

        return [
            'stripeReady' => $stripeReady,
            'fetchErrors' => array_slice($fetchErrors, 0, 8),
            'generatedAt' => now()->toIso8601String(),
            'currency' => $currency,
            'metrics' => [
                'mrr' => $mrr,
                'activeSubscriptions' => $statusBreakdown['activeCard'],
                'amountDue14d' => [
                    'amountMinor' => $dueSoonBuckets[0]['amountMinor'] ?? 0,
                    'count' => count($dueSoonRows),
                    'currency' => $dueSoonBuckets[0]['currency'] ?? $currency,
                    'byCurrency' => $dueSoonBuckets,
                ],
                'pastDue' => [
                    'amountMinor' => $pastDueBuckets[0]['amountMinor'] ?? 0,
                    'count' => count($pastDueRows),
                    'currency' => $pastDueBuckets[0]['currency'] ?? $currency,
                    'byCurrency' => $pastDueBuckets,
                ],
                'failures7d' => [
                    'count' => $failures7,
                    'bars' => $failures['dailyBars'],
                ],
            ],
            'statusBreakdown' => $statusBreakdown['donut'],
            'revenueSeries' => $revenueSeries,
            'topPlans' => $mrr['topPlans'],
            'subscriptions' => $subscriptionRows,
            'failedPayments' => $failures['rows'],
            'invoices' => $invoiceRows,
            'health' => $health,
            'planNames' => $planNames,
            'routes' => [
                'export' => route('admin.billing.payments.export'),
                'retryFailures' => route('admin.billing.payments.retry-failures'),
                'billingSettings' => route('admin.settings.index', ['tab' => 'billing']),
                'stripeDashboard' => 'https://dashboard.stripe.com',
                'stripeInvoiceCreate' => 'https://dashboard.stripe.com/invoices/create',
                'stripeWebhookEvents' => 'https://dashboard.stripe.com/workbench/webhooks',
            ],
        ];
    }

    /**
     * Live Stripe subscription rows for every gym with a linked subscription.
     *
     * @param  array<int, string>  $fetchErrors
     * @return array<int, array<string, mixed>>
     */
    protected function fetchStripeSubscriptionRows(array &$fetchErrors): array
    {
        $gyms = Gym::query()
            ->whereNotNull('stripe_subscription_id')
            ->with('gymPackage:id,name,price,currency,billing_period')
            ->orderBy('name')
            ->get([
                'id',
                'name',
                'slug',
                'subdomain',
                'custom_domain',
                'gym_package_id',
                'subscription_status',
                'stripe_customer_id',
                'stripe_subscription_id',
                'subscription_ends_at',
            ]);

        $rows = [];

        foreach ($gyms as $gym) {
            $subscriptionId = trim((string) ($gym->stripe_subscription_id ?? ''));
            if ($subscriptionId === '') {
                continue;
            }

            try {
                $subscription = StripeSubscription::retrieve($subscriptionId, [
                    'expand' => ['default_payment_method'],
                ]);
            } catch (\Throwable $e) {
                $fetchErrors[] = $gym->name.': '.$e->getMessage();

                continue;
            }

            $customerId = trim((string) ($subscription->customer ?? $gym->stripe_customer_id ?? ''));
            $customer = null;
            if ($customerId !== '') {
                try {
                    $customer = StripeCustomer::retrieve($customerId, [
                        'expand' => ['invoice_settings.default_payment_method'],
                    ]);
                } catch (\Throwable) {
                    $fetchErrors[] = $gym->name.': unable to retrieve customer ['.$customerId.']';
                }
            }

            $renewalDate = StripeSubscriptionPeriod::currentPeriodEndsAt($subscription);
            if ($renewalDate === null && $gym->subscription_ends_at instanceof \DateTimeInterface) {
                $renewalDate = Carbon::instance(\DateTimeImmutable::createFromInterface($gym->subscription_ends_at));
            }

            $nextPaymentDate = $renewalDate;
            $nextAmountMinor = null;
            $nextAmountCurrency = null;

            if ($customerId !== '') {
                try {
                    $upcomingInvoice = StripeInvoice::createPreview([
                        'customer' => $customerId,
                        'subscription' => $subscriptionId,
                    ]);

                    if (is_numeric($upcomingInvoice->amount_due ?? null)) {
                        $nextAmountMinor = (int) $upcomingInvoice->amount_due;
                    } elseif (is_numeric($upcomingInvoice->amount_remaining ?? null)) {
                        $nextAmountMinor = (int) $upcomingInvoice->amount_remaining;
                    } elseif (is_numeric($upcomingInvoice->total ?? null)) {
                        $nextAmountMinor = (int) $upcomingInvoice->total;
                    }

                    $nextAmountCurrency = strtoupper((string) ($upcomingInvoice->currency ?? ''));

                    $nextPaymentTimestamp = null;
                    if (isset($upcomingInvoice->next_payment_attempt) && is_numeric($upcomingInvoice->next_payment_attempt)) {
                        $nextPaymentTimestamp = (int) $upcomingInvoice->next_payment_attempt;
                    } elseif (isset($upcomingInvoice->due_date) && is_numeric($upcomingInvoice->due_date)) {
                        $nextPaymentTimestamp = (int) $upcomingInvoice->due_date;
                    }

                    if (is_int($nextPaymentTimestamp)) {
                        $nextPaymentDate = Carbon::createFromTimestamp($nextPaymentTimestamp, date_default_timezone_get());
                    }
                } catch (\Throwable $e) {
                    $fetchErrors[] = $gym->name.': unable to preview next invoice: '.$e->getMessage();
                }
            }

            $status = trim((string) ($subscription->status ?? $gym->subscription_status ?? 'unknown')) ?: 'unknown';
            $isPastDue = in_array($status, ['past_due', 'unpaid'], true);
            $isDueSoon = $nextPaymentDate instanceof Carbon
                && $nextPaymentDate->lessThanOrEqualTo(now()->addDays(14)->endOfDay());

            $rows[] = [
                'gymId' => $gym->getKey(),
                'gymName' => $gym->name,
                'gymDomain' => trim((string) ($gym->custom_domain ?: $gym->subdomain ?: '')) ?: null,
                'gymUrl' => route('admin.gyms.show', $gym->slug ?: $gym->getKey()),
                'planName' => optional($gym->gymPackage)->name ?: 'Not set',
                'billingPeriod' => optional($gym->gymPackage)->billing_period,
                'status' => $status,
                'renewalDate' => $renewalDate?->toDateString(),
                'nextPaymentDate' => $nextPaymentDate?->toDateString(),
                'daysUntilDue' => $nextPaymentDate instanceof Carbon
                    ? (int) round(now()->startOfDay()->diffInDays($nextPaymentDate->copy()->startOfDay(), false))
                    : null,
                'amountDueMinor' => $nextAmountMinor,
                'currency' => $nextAmountCurrency ?: strtoupper((string) (optional($gym->gymPackage)->currency ?: 'GBP')),
                'paymentMethod' => $this->describePaymentMethod(
                    data_get($subscription, 'default_payment_method'),
                    data_get($customer, 'invoice_settings.default_payment_method'),
                ),
                'isDueSoon' => $isDueSoon,
                'isPastDue' => $isPastDue,
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            $rank = static fn (array $row): int => $row['isPastDue'] ? 0 : ($row['isDueSoon'] ? 1 : 2);

            return [$rank($a), $a['nextPaymentDate'] ?? '9999', $a['gymName']]
                <=> [$rank($b), $b['nextPaymentDate'] ?? '9999', $b['gymName']];
        });

        return $rows;
    }

    /**
     * Recent Stripe invoices: rows for the Invoices tab, a 30-day paid-revenue
     * series, and the paid count used for the success rate.
     *
     * @param  array<int, string>  $fetchErrors
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, mixed>|null, 2: int}
     */
    protected function fetchStripeInvoiceData(array &$fetchErrors): array
    {
        $windowStart = now()->subDays(30)->startOfDay();

        $invoices = [];
        try {
            $params = [
                'limit' => 100,
                'created' => ['gte' => $windowStart->timestamp],
            ];

            $page = StripeInvoice::all($params);
            $pages = 0;
            while (true) {
                foreach ($page->data as $invoice) {
                    $invoices[] = $invoice;
                }
                if (! $page->has_more || ++$pages >= 3) {
                    break;
                }
                $params['starting_after'] = end($page->data)->id;
                $page = StripeInvoice::all($params);
            }
        } catch (\Throwable $e) {
            $fetchErrors[] = 'Unable to list Stripe invoices: '.$e->getMessage();

            return [[], null, 0];
        }

        $gymsByCustomer = Gym::query()
            ->whereNotNull('stripe_customer_id')
            ->pluck('name', 'stripe_customer_id');

        $dates = [];
        for ($i = 29; $i >= 0; $i--) {
            $dates[] = now()->subDays($i)->toDateString();
        }

        // One daily map per invoice currency — paid amounts in different
        // currencies must not be added together.
        $dailyByCurrency = [];
        $rows = [];
        $paidCount = 0;

        foreach ($invoices as $invoice) {
            $createdAt = is_numeric($invoice->created ?? null)
                ? Carbon::createFromTimestamp((int) $invoice->created, date_default_timezone_get())
                : null;
            $customerId = trim((string) ($invoice->customer ?? ''));
            $status = (string) ($invoice->status ?? 'unknown');

            if ($status === 'paid') {
                $paidCount++;
                $paidDay = $createdAt?->toDateString();
                if ($paidDay !== null && in_array($paidDay, $dates, true)) {
                    $code = strtoupper((string) ($invoice->currency ?? '')) ?: 'GBP';
                    $dailyByCurrency[$code] ??= array_fill_keys($dates, 0);
                    $dailyByCurrency[$code][$paidDay] += (int) ($invoice->amount_paid ?? 0);
                }
            }

            $rows[] = [
                'id' => (string) $invoice->id,
                'number' => (string) ($invoice->number ?? $invoice->id),
                'gymName' => $gymsByCustomer[$customerId] ?? ((string) ($invoice->customer_name ?? $invoice->customer_email ?? 'Unknown customer')),
                'status' => $status,
                'amountMinor' => (int) ($invoice->total ?? $invoice->amount_due ?? 0),
                'amountPaidMinor' => (int) ($invoice->amount_paid ?? 0),
                'currency' => strtoupper((string) ($invoice->currency ?? 'GBP')),
                'createdAt' => $createdAt?->toDateString(),
                'hostedUrl' => (string) ($invoice->hosted_invoice_url ?? ''),
                'pdfUrl' => (string) ($invoice->invoice_pdf ?? ''),
            ];
        }

        usort($rows, static fn (array $a, array $b): int => ($b['createdAt'] ?? '') <=> ($a['createdAt'] ?? ''));

        // Chart the currency that collected the most; the rest are listed
        // alongside the chart rather than mixed into it.
        $currencyTotals = array_map('array_sum', $dailyByCurrency);
        arsort($currencyTotals);
        $currency = array_key_first($currencyTotals);
        $daily = $currency !== null ? $dailyByCurrency[$currency] : array_fill_keys($dates, 0);

        $revenueSeries = [
            'days' => array_map(
                static fn (string $date, int $amount): array => ['date' => $date, 'amountMinor' => $amount],
                array_keys($daily),
                array_values($daily),
            ),
            'totalMinor' => array_sum($daily),
            'currency' => $currency ?: 'GBP',
            'byCurrency' => array_map(
                static fn (string $code, int $total): array => ['currency' => $code, 'amountMinor' => $total],
                array_keys($currencyTotals),
                array_values($currencyTotals),
            ),
            'paidInvoices' => $paidCount,
        ];

        return [array_slice($rows, 0, 50), $revenueSeries, $paidCount];
    }

    /**
     * Estimated MRR from active gyms, each priced in the currency it is billed
     * in (yearly packages counted at one twelfth), with a 30-day trend derived
     * from gym signup dates, plus the top plans breakdown.
     *
     * Package price lists differ per currency, so nothing is summed across
     * currencies: the headline figure covers the currency holding the most
     * revenue, and `byCurrency` carries every bucket for the UI to list.
     *
     * Gyms on skipped billing pay nothing yet, so they are left out of every
     * figure here and counted separately as `skippedGyms`.
     *
     * @return array<string, mixed>
     */
    protected function platformMrrEstimate(): array
    {
        try {
            $gyms = Gym::query()
                ->where('subscription_status', 'active')
                ->whereNotNull('gym_package_id')
                ->with('gymPackage')
                ->get();
        } catch (\Throwable) {
            $gyms = collect();
        }

        $mrrService = app(PlatformMrrService::class);

        $perGym = [];
        $skippedGyms = 0;
        foreach ($gyms as $gym) {
            if ($gym->isBillingSkipped()) {
                $skippedGyms++;
            }

            $monthly = $mrrService->gymMonthlyMinor($gym);
            if ($monthly === null) {
                continue;
            }

            $perGym[] = [
                'currency' => $monthly['currency'],
                'minor' => $monthly['minor'],
                'plan' => (string) (($gym->gymPackage ?: $gym->effectiveGymPackage())?->name ?? 'Unknown plan'),
                'createdAt' => $gym->created_at,
            ];
        }

        $byCurrency = $mrrService->byCurrency($gyms);
        $currency = $byCurrency[0]['currency'] ?? 'GBP';

        $dominantRows = array_values(array_filter(
            $perGym,
            static fn (array $row): bool => $row['currency'] === $currency,
        ));

        $totalMinor = 0;
        $recentMinor = 0;
        $byPlan = [];
        $cutoff = now()->subDays(30);

        foreach ($dominantRows as $row) {
            $totalMinor += $row['minor'];
            if ($row['createdAt'] !== null && $row['createdAt']->greaterThanOrEqualTo($cutoff)) {
                $recentMinor += $row['minor'];
            }

            $byPlan[$row['plan']] ??= ['name' => $row['plan'], 'monthlyMinor' => 0, 'gyms' => 0];
            $byPlan[$row['plan']]['monthlyMinor'] += $row['minor'];
            $byPlan[$row['plan']]['gyms']++;
        }

        $topPlans = array_values($byPlan);
        usort($topPlans, static fn (array $a, array $b): int => $b['monthlyMinor'] <=> $a['monthlyMinor']);
        $topPlans = array_slice($topPlans, 0, 5);
        foreach ($topPlans as &$plan) {
            $plan['sharePct'] = $totalMinor > 0 ? round($plan['monthlyMinor'] / $totalMinor * 100, 1) : 0.0;
            $plan['currency'] = $currency;
        }
        unset($plan);

        $baseMinor = $totalMinor - $recentMinor;

        // Cumulative estimated MRR over the last 30 days, stepped by signup date
        // of the currently active gyms (churned gyms are no longer counted).
        $spark = [];
        for ($i = 30; $i >= 0; $i -= 3) {
            $pointDate = now()->subDays($i)->endOfDay();
            $value = $baseMinor;
            foreach ($dominantRows as $row) {
                if ($row['createdAt'] !== null
                    && $row['createdAt']->greaterThanOrEqualTo($cutoff)
                    && $row['createdAt']->lessThanOrEqualTo($pointDate)) {
                    $value += $row['minor'];
                }
            }
            $spark[] = ['date' => $pointDate->toDateString(), 'value' => $value];
        }

        return [
            'amountMinor' => $totalMinor,
            'currency' => $currency,
            'gyms' => count($dominantRows),
            'skippedGyms' => $skippedGyms,
            'byCurrency' => $byCurrency,
            'isEstimated' => true,
            'deltaPct' => $baseMinor > 0 ? round($recentMinor / $baseMinor * 100, 1) : null,
            'spark' => $spark,
            'topPlans' => $topPlans,
        ];
    }

    /**
     * Subscription status counts for the donut and the Active Subscriptions card.
     *
     * @return array{donut: array<string, mixed>, activeCard: array<string, mixed>, pastDueCount: int}
     */
    protected function subscriptionStatusBreakdown(): array
    {
        try {
            $counts = Gym::query()
                ->whereNotNull('subscription_status')
                ->selectRaw('subscription_status, COUNT(*) as total')
                ->groupBy('subscription_status')
                ->pluck('total', 'subscription_status')
                ->map(static fn ($value): int => (int) $value)
                ->all();
        } catch (\Throwable) {
            $counts = [];
        }

        $active = $counts['active'] ?? 0;
        $trialing = ($counts['trial'] ?? 0) + ($counts['active_trial'] ?? 0) + ($counts['trialing'] ?? 0);
        $pastDue = ($counts['past_due'] ?? 0) + ($counts['unpaid'] ?? 0);
        $canceled = ($counts['cancelled'] ?? 0) + ($counts['canceled'] ?? 0) + ($counts['expired'] ?? 0);
        $total = $active + $trialing + $pastDue + $canceled;

        $pct = static fn (int $count): float => $total > 0 ? round($count / $total * 100, 1) : 0.0;

        // Live (active + trialing) gyms by signup date over the last 30 days.
        $spark = [];
        $deltaPct = null;
        try {
            $liveGymDates = Gym::query()
                ->whereIn('subscription_status', ['active', 'trial', 'active_trial', 'trialing'])
                ->pluck('created_at');

            $cutoff = now()->subDays(30);
            $base = $liveGymDates->filter(fn ($date) => $date === null || $date->lessThan($cutoff))->count();
            $recent = $liveGymDates->count() - $base;
            $deltaPct = $base > 0 ? round($recent / $base * 100, 1) : null;

            for ($i = 30; $i >= 0; $i -= 3) {
                $pointDate = now()->subDays($i)->endOfDay();
                $spark[] = [
                    'date' => $pointDate->toDateString(),
                    'value' => $liveGymDates->filter(
                        fn ($date): bool => $date === null || $date->lessThanOrEqualTo($pointDate),
                    )->count(),
                ];
            }
        } catch (\Throwable) {
            $spark = [];
        }

        return [
            'donut' => [
                'total' => $total,
                'segments' => [
                    ['key' => 'active', 'label' => 'Active', 'count' => $active, 'pct' => $pct($active)],
                    ['key' => 'trialing', 'label' => 'Trialing', 'count' => $trialing, 'pct' => $pct($trialing)],
                    ['key' => 'past_due', 'label' => 'Past Due', 'count' => $pastDue, 'pct' => $pct($pastDue)],
                    ['key' => 'canceled', 'label' => 'Canceled', 'count' => $canceled, 'pct' => $pct($canceled)],
                ],
            ],
            'activeCard' => [
                'count' => $active + $trialing,
                'deltaPct' => $deltaPct,
                'spark' => $spark,
            ],
            'pastDueCount' => $pastDue,
        ];
    }

    /**
     * Failed Stripe payments from the local webhook log.
     *
     * @return array{rows: array<int, array<string, mixed>>, count30d: int, dailyBars: array<int, array<string, mixed>>, lastEventAt: string|null}
     */
    protected function recentPaymentFailures(): array
    {
        try {
            $failures = StripePaymentFailure::query()
                ->with(['gym:id,name,slug'])
                ->orderByDesc('occurred_at')
                ->limit(50)
                ->get();
        } catch (\Throwable) {
            $failures = collect();
        }

        $rows = $failures->map(fn (StripePaymentFailure $failure): array => [
            'id' => $failure->getKey(),
            'gymName' => $failure->gym?->name ?? 'Unknown gym',
            'gymUrl' => $failure->gym !== null
                ? route('admin.gyms.show', $failure->gym->slug ?: $failure->gym->getKey())
                : null,
            'invoiceId' => $failure->stripe_invoice_id,
            'amountMinor' => is_numeric($failure->amount_due_minor) ? (int) $failure->amount_due_minor : null,
            'currency' => strtoupper(trim((string) ($failure->currency ?? ''))) ?: 'GBP',
            'failureCode' => $failure->failure_code,
            'failureMessage' => $failure->failure_message,
            'paymentMethod' => $failure->payment_method_reference,
            'occurredAt' => $failure->occurred_at?->toIso8601String(),
            'occurredAtTs' => $failure->occurred_at?->timestamp,
        ])->values()->all();

        $bars = [];
        for ($i = 6; $i >= 0; $i--) {
            $day = now()->subDays($i)->toDateString();
            $bars[] = [
                'date' => $day,
                'count' => count(array_filter(
                    $rows,
                    static fn (array $row): bool => is_string($row['occurredAt']) && str_starts_with($row['occurredAt'], $day),
                )),
            ];
        }

        $count30d = count(array_filter(
            $rows,
            static fn (array $row): bool => ($row['occurredAtTs'] ?? 0) >= now()->subDays(30)->timestamp,
        ));

        return [
            'rows' => $rows,
            'count30d' => $count30d,
            'dailyBars' => $bars,
            'lastEventAt' => $rows[0]['occurredAt'] ?? null,
        ];
    }

    /**
     * Billing health checks and a derived 0-100 score.
     *
     * @param  array<int, string>  $fetchErrors
     * @return array<string, mixed>
     */
    protected function platformBillingHealth(
        bool $stripeReady,
        array $fetchErrors,
        int $pastDueCount,
        int $failures7,
        ?float $successRate,
        ?string $lastWebhookEventAt,
        bool $webhookSecretConfigured,
    ): array {
        $score = 100;
        if (! $stripeReady) {
            $score -= 40;
        }
        if ($fetchErrors !== []) {
            $score -= min(10, count($fetchErrors) * 2);
        }
        $score -= min(20, $pastDueCount * 5);
        $score -= min(20, $failures7 * 3);
        if ($successRate !== null && $successRate < 100) {
            $score -= min(10, (int) round((100 - $successRate) / 2));
        }
        $score = max(0, min(100, $score));

        $checks = [
            [
                'key' => 'stripe',
                'label' => 'Stripe connection',
                'ok' => $stripeReady && $fetchErrors === [],
                'detail' => $stripeReady
                    ? ($fetchErrors === [] ? 'Connected' : count($fetchErrors).' fetch error(s)')
                    : 'Not configured',
            ],
            [
                'key' => 'webhook',
                'label' => 'Webhook endpoint',
                'ok' => $webhookSecretConfigured,
                'detail' => $webhookSecretConfigured
                    ? ($lastWebhookEventAt !== null
                        ? 'Last event '.Carbon::parse($lastWebhookEventAt)->diffForHumans()
                        : 'Configured, no events captured yet')
                    : 'Signing secret missing',
            ],
            [
                'key' => 'successRate',
                'label' => 'Payment success rate',
                'ok' => $successRate === null || $successRate >= 95,
                'detail' => $successRate !== null
                    ? number_format($successRate, 1).'% (30 days)'
                    : 'No invoice data yet',
            ],
            [
                'key' => 'pastDue',
                'label' => 'Past due subscriptions',
                'ok' => $pastDueCount === 0,
                'detail' => $pastDueCount === 0 ? 'None' : $pastDueCount.' past due',
            ],
        ];

        return [
            'score' => $score,
            'grade' => $score >= 90 ? 'Excellent' : ($score >= 75 ? 'Good' : ($score >= 50 ? 'Needs attention' : 'At risk')),
            'checks' => $checks,
        ];
    }

    /**
     * Structured card details from the first usable Stripe payment method candidate.
     *
     * @return array<string, mixed>
     */
    protected function describePaymentMethod(mixed ...$candidates): array
    {
        foreach ($candidates as $candidate) {
            if (is_object($candidate) && (string) data_get($candidate, 'type') === 'card') {
                $last4 = trim((string) data_get($candidate, 'card.last4', ''));
                if ($last4 !== '') {
                    return [
                        'kind' => 'card',
                        'brand' => strtolower((string) data_get($candidate, 'card.brand', 'card')),
                        'last4' => $last4,
                        'expMonth' => (int) data_get($candidate, 'card.exp_month', 0) ?: null,
                        'expYear' => (int) data_get($candidate, 'card.exp_year', 0) ?: null,
                    ];
                }
            }
        }

        $label = $this->formatPaymentMethodReference(...$candidates);

        return [
            'kind' => $label === 'Unavailable' ? 'none' : 'other',
            'label' => $label,
        ];
    }

    public function stripeConnect(Request $request): View
    {
        $this->authorizeAdmin($request);
        $this->authorizeAdminRuntimeNode();

        $stripeConnectPayload = $this->buildStripeConnectPagePayload();

        return view('admin.billing.stripe-connect', compact('stripeConnectPayload'));
    }

    public function stripeConnectData(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $this->authorizeAdminRuntimeNode();

        return response()->json($this->buildStripeConnectPagePayload());
    }

    /**
     * Full JSON payload for the React Stripe Partner Overview page.
     *
     * @return array<string, mixed>
     */
    protected function buildStripeConnectPagePayload(): array
    {
        $partner = $this->buildStripePartnerConfiguration();
        $rows = $this->buildStripeConnectionRows();
        $serializedRows = $rows
            ->map(fn (array $row): array => $this->serializeStripeConnectionRow($row))
            ->values()
            ->all();

        return [
            'csrf' => csrf_token(),
            'urls' => [
                'data' => route('admin.billing.stripe-connect.data'),
                'update' => route('admin.billing.stripe-connect.update'),
                'applicationFee' => route('admin.billing.stripe-connect.application-fee.update'),
                'test' => route('admin.billing.stripe-connect.test'),
                'disconnect' => route('admin.billing.stripe-connect.disconnect-gym'),
                'resetStale' => route('admin.billing.stripe-connect.reset-stale'),
                'reconnectEmail' => route('admin.billing.stripe-connect.reconnect-email'),
                'billing' => route('admin.billing.payments'),
                'events' => url('/super-admin/activity'),
            ],
            'partner' => $this->serializeStripePartnerForPayload($partner),
            'applicationFee' => app(StripeApplicationFeeService::class)->currentSettings(),
            'stats' => $this->buildStripeConnectStats($serializedRows),
            'connections' => $serializedRows,
            'remoteErrors' => array_values($this->stripeConnectionFetchErrors),
            'funnel' => $this->buildStripeConnectFunnel($serializedRows),
            'webhookHealth' => $this->buildStripeWebhookHealth(),
            'recentEvents' => $this->buildStripeRecentPartnerEvents(),
            'generatedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $partner
     * @return array<string, mixed>
     */
    protected function serializeStripePartnerForPayload(array $partner): array
    {
        $values = (array) ($partner['values'] ?? []);

        return [
            'enabled' => ((string) ($values['enabled'] ?? '0')) === '1',
            'values' => [
                'partner_client_id' => (string) ($values['partner_client_id'] ?? ''),
                'partner_scope' => (string) ($values['partner_scope'] ?? 'read_write'),
                'authorize_base_sandbox' => (string) ($values['authorize_base_sandbox'] ?? ''),
                'authorize_base_live' => (string) ($values['authorize_base_live'] ?? ''),
                'token_url_sandbox' => (string) ($values['token_url_sandbox'] ?? ''),
                'token_url_live' => (string) ($values['token_url_live'] ?? ''),
            ],
            // Secret material stays server-side; the page only needs to know
            // whether each one is set.
            'secrets' => [
                'partner_client_secret' => trim((string) ($values['partner_client_secret'] ?? '')) !== '',
                'webhook_secret_sandbox' => trim((string) ($values['webhook_secret_sandbox'] ?? '')) !== '',
                'webhook_secret_live' => trim((string) ($values['webhook_secret_live'] ?? '')) !== '',
            ],
            'registration' => [
                'homepage_url' => (string) ($partner['homepage_url'] ?? ''),
                'oauth_redirect_url' => (string) ($partner['oauth_redirect_url'] ?? ''),
                'oauth_redirect_urls' => array_values((array) ($partner['oauth_redirect_urls'] ?? [])),
                'webhook_url' => (string) ($partner['webhook_url'] ?? ''),
                'post_onboarding_url' => (string) ($partner['post_onboarding_url'] ?? ''),
            ],
            'checks' => array_values((array) ($partner['checks'] ?? [])),
            'isReady' => (bool) ($partner['is_ready'] ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function serializeStripeConnectionRow(array $row): array
    {
        /** @var Gym|null $gym */
        $gym = $row['gym'] ?? null;
        $connection = $row['connection'] ?? null;
        $owner = $row['owner'] ?? null;
        $verification = is_array($row['verification'] ?? null) ? $row['verification'] : [];
        $metadata = is_array($connection?->metadata) ? $connection->metadata : [];
        $gymUuid = trim((string) ($row['gym_uuid'] ?? ($gym->uuid ?? '')));

        $lastSyncAt = trim((string) data_get($metadata, 'last_capability_sync_at', ''));
        if ($lastSyncAt === '') {
            $lastSyncAt = $connection?->last_verified_at?->toIso8601String() ?? '';
        }

        return [
            'gymUuid' => $gymUuid,
            'gymName' => (string) ($gym->name ?? 'Unknown gym'),
            'gymSlug' => (string) ($gym->slug ?? ''),
            'gymUrl' => ($gym instanceof Gym && $gym->exists && $gym->id)
                ? route('admin.gyms.show', $gym)
                : null,
            'nodeName' => trim((string) ($row['source_node_name'] ?? '')) !== ''
                ? trim((string) $row['source_node_name'])
                : 'Admin node',
            'nodeUrl' => trim((string) ($row['source_node_url'] ?? '')),
            'sourceNodeUuid' => trim((string) ($row['source_node_uuid'] ?? '')),
            'isRemote' => ($row['source'] ?? 'local') === 'remote',
            'ownerName' => trim((string) ($owner->name ?? '')),
            'ownerEmail' => trim((string) ($owner->email ?? '')),
            'connectionStatus' => (string) ($connection->status ?? 'unknown'),
            'environment' => (string) ($connection->environment ?? ''),
            'accountId' => trim((string) ($connection->provider_account_id ?? '')),
            'connectedAt' => $connection?->connected_at?->toIso8601String(),
            'lastVerifiedAt' => $connection?->last_verified_at?->toIso8601String(),
            'lastSyncAt' => $lastSyncAt !== '' ? $lastSyncAt : null,
            'verification' => [
                'status' => (string) ($verification['status'] ?? 'unknown'),
                'badgeLabel' => (string) ($verification['badge_label'] ?? 'Unknown'),
                'ready' => (bool) ($verification['is_ready_for_payments'] ?? false),
                'message' => $verification['message'] ?? null,
                'onboardingUrl' => $verification['onboarding_url'] ?? null,
            ],
            'chargesEnabled' => is_bool(data_get($metadata, 'charges_enabled'))
                ? data_get($metadata, 'charges_enabled')
                : null,
            'payoutsEnabled' => is_bool(data_get($metadata, 'payouts_enabled'))
                ? data_get($metadata, 'payouts_enabled')
                : null,
            'detailsSubmitted' => is_bool(data_get($metadata, 'details_submitted'))
                ? data_get($metadata, 'details_submitted')
                : null,
            'issues' => array_values((array) ($row['issues'] ?? [])),
            'status' => (string) ($row['status'] ?? 'attention'),
            'canDisconnect' => $gymUuid !== '' && (string) ($connection->status ?? '') === 'connected',
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    protected function buildStripeConnectStats(array $rows): array
    {
        $tracked = count($rows);
        $healthy = count(array_filter($rows, fn (array $row): bool => $row['status'] === 'healthy'));
        $attention = count(array_filter($rows, fn (array $row): bool => $row['status'] === 'attention'));
        $connected = count(array_filter($rows, fn (array $row): bool => $row['connectionStatus'] === 'connected'));

        $lastSyncAt = collect($rows)
            ->map(fn (array $row): ?string => $row['lastSyncAt'] ?? null)
            ->filter()
            ->sortDesc()
            ->first();

        $oauthWindowStart = now()->subDays(30);
        $oauthLogs = AuditLog::query()
            ->where('event', 'stripe_connect_oauth')
            ->where('created_at', '>=', $oauthWindowStart)
            ->orderByDesc('created_at')
            ->limit(2000)
            ->get();

        $oauthSucceeded = 0;
        $oauthFailed = 0;
        $oauthStarted = 0;
        foreach ($oauthLogs as $log) {
            match (trim((string) data_get($log->new_values, 'phase', ''))) {
                'succeeded' => $oauthSucceeded++,
                'failed' => $oauthFailed++,
                'started' => $oauthStarted++,
                default => null,
            };
        }

        $oauthCompleted = $oauthSucceeded + $oauthFailed;

        return [
            'trackedGyms' => $tracked,
            'healthyGyms' => $healthy,
            'healthyPct' => $tracked > 0 ? round($healthy / $tracked * 100, 1) : null,
            'attentionGyms' => $attention,
            'attentionPct' => $tracked > 0 ? round($attention / $tracked * 100, 1) : null,
            'connectedGyms' => $connected,
            'oauth' => [
                'successRate' => $oauthCompleted > 0 ? round($oauthSucceeded / $oauthCompleted * 100, 1) : null,
                'succeeded' => $oauthSucceeded,
                'failed' => $oauthFailed,
                'started' => $oauthStarted,
                'windowDays' => 30,
            ],
            'lastSyncAt' => $lastSyncAt,
        ];
    }

    /**
     * Onboarding progression counted from the aggregated connection rows.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    protected function buildStripeConnectFunnel(array $rows): array
    {
        $tracked = count($rows);
        $connected = count(array_filter($rows, fn (array $row): bool => $row['connectionStatus'] === 'connected'));
        $details = count(array_filter($rows, fn (array $row): bool => $row['detailsSubmitted'] === true));
        $charges = count(array_filter($rows, fn (array $row): bool => $row['chargesEnabled'] === true));
        $payouts = count(array_filter($rows, fn (array $row): bool => $row['payoutsEnabled'] === true));

        $step = fn (string $key, string $label, int $count): array => [
            'key' => $key,
            'label' => $label,
            'count' => $count,
            'pct' => $tracked > 0 ? round($count / $tracked * 100, 1) : null,
        ];

        return [
            'basis' => $tracked,
            'steps' => [
                $step('tracked', 'Connection Tracked', $tracked),
                $step('connected', 'Account Connected', $connected),
                $step('details_submitted', 'Details Submitted', $details),
                $step('charges_enabled', 'Charges Enabled', $charges),
                $step('payouts_enabled', 'Payouts Enabled', $payouts),
            ],
        ];
    }

    /**
     * Webhook delivery health from stripe_webhook audit records on this node.
     *
     * @return array<string, mixed>
     */
    protected function buildStripeWebhookHealth(): array
    {
        $windowStart = now()->subDays(7);
        $logs = AuditLog::query()
            ->where('event', 'stripe_webhook')
            ->where('created_at', '>=', $windowStart)
            ->orderByDesc('created_at')
            ->limit(2000)
            ->get();

        $total = $logs->count();
        $failed = $logs
            ->filter(fn (AuditLog $log): bool => (int) data_get($log->new_values, 'response_status', 0) >= 400)
            ->count();

        $durations = $logs
            ->map(fn (AuditLog $log): int => (int) data_get($log->new_values, 'duration_ms', 0))
            ->filter(fn (int $duration): bool => $duration > 0);

        return [
            'status' => $total === 0 ? 'no_data' : ($failed === 0 ? 'healthy' : 'attention'),
            'total' => $total,
            'failed' => $failed,
            'successRate' => $total > 0 ? round(($total - $failed) / $total * 100, 2) : null,
            'avgResponseMs' => $durations->isNotEmpty() ? (int) round($durations->avg()) : null,
            'lastDeliveredAt' => $logs->first()?->created_at?->toIso8601String(),
            'windowDays' => 7,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function buildStripeRecentPartnerEvents(): array
    {
        return AuditLog::query()
            ->whereIn('event', ['stripe_connect_oauth', 'stripe_webhook', 'stripe_connect_admin'])
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(function (AuditLog $log): array {
                $payload = is_array($log->new_values) ? $log->new_values : [];
                $gymName = trim((string) data_get($payload, 'gym_name', ''));

                [$type, $title, $detail] = match ((string) $log->event) {
                    'stripe_connect_oauth' => match (trim((string) data_get($payload, 'phase', ''))) {
                        'succeeded' => ['connected', 'Account connected', $gymName],
                        'failed' => ['failed', 'OAuth connect failed', $gymName !== '' ? $gymName : trim((string) data_get($payload, 'message', ''))],
                        default => ['started', 'OAuth connect started', $gymName],
                    },
                    'stripe_connect_admin' => match (trim((string) data_get($payload, 'action', ''))) {
                        'stale_reset' => ['disconnected', 'Stale connection reset', $gymName],
                        'reconnect_email' => ['started', 'Reconnect email sent', $gymName],
                        default => ['disconnected', 'Account disconnected', $gymName],
                    },
                    default => ((int) data_get($payload, 'response_status', 0)) < 400
                        ? ['webhook', 'Webhook delivered', trim((string) data_get($payload, 'event_type', ''))]
                        : ['failed', 'Webhook rejected', trim((string) data_get($payload, 'verification_status', ''))],
                };

                return [
                    'id' => (int) $log->id,
                    'type' => $type,
                    'title' => $title,
                    'detail' => $detail !== '' ? $detail : null,
                    'occurredAt' => $log->created_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();
    }

    public function updateStripeConnect(Request $request): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);
        $this->authorizeAdminRuntimeNode();

        $validated = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'partner_client_id' => ['nullable', 'string', 'max:255'],
            'partner_client_secret' => ['nullable', 'string', 'max:255'],
            'partner_scope' => ['nullable', 'string', 'max:120'],
            'authorize_base_sandbox' => ['nullable', 'url', 'max:255'],
            'authorize_base_live' => ['nullable', 'url', 'max:255'],
            'token_url_sandbox' => ['nullable', 'url', 'max:255'],
            'token_url_live' => ['nullable', 'url', 'max:255'],
            'webhook_secret_sandbox' => ['nullable', 'string', 'max:1024'],
            'webhook_secret_live' => ['nullable', 'string', 'max:1024'],
        ]);

        $currentSettings = $this->stripePartnerService->currentPartnerSettings();

        // Secret fields keep their stored value when the request omits them
        // (the page never receives secrets, so "untouched" must not clear).
        $secretValue = function (string $field) use ($request, $validated, $currentSettings): string {
            if (! $request->has($field)) {
                return (string) ($currentSettings['services.stripe_connect.' . $field] ?? '');
            }

            return trim((string) ($validated[$field] ?? ''));
        };

        $settingsUpdates = [
            'services.stripe_connect.enabled' => $request->boolean('enabled') ? '1' : '0',
            'services.stripe_connect.partner_client_id' => trim((string) ($validated['partner_client_id'] ?? '')),
            'services.stripe_connect.partner_client_secret' => $secretValue('partner_client_secret'),
            'services.stripe_connect.partner_scope' => trim((string) ($validated['partner_scope'] ?? 'read_write')),
            'services.stripe_connect.authorize_base_sandbox' => trim((string) ($validated['authorize_base_sandbox'] ?? '')),
            'services.stripe_connect.authorize_base_live' => trim((string) ($validated['authorize_base_live'] ?? '')),
            'services.stripe_connect.token_url_sandbox' => trim((string) ($validated['token_url_sandbox'] ?? '')),
            'services.stripe_connect.token_url_live' => trim((string) ($validated['token_url_live'] ?? '')),
            'services.stripe_connect.webhook_secret_sandbox' => $secretValue('webhook_secret_sandbox'),
            'services.stripe_connect.webhook_secret_live' => $secretValue('webhook_secret_live'),
        ];

        foreach ($settingsUpdates as $key => $value) {
            $type = in_array($key, StripePartnerService::ENCRYPTED_PARTNER_SETTING_KEYS, true)
                ? 'encrypted'
                : 'string';
            Setting::set($key, $value, $type);
        }

        config($settingsUpdates);

        $syncSummary = $this->syncStripePartnerSettingsToClientNodes($settingsUpdates);

        // Only the settings' own cache keys. A full flush also wiped signup
        // codes, login throttles and kiosk PIN lockouts in the same store.
        Setting::clearCache();
        $this->clearConfigCacheFile();

        $success = 'Stripe Connect partner settings updated successfully.';
        $warning = null;

        if (($syncSummary['attempted'] ?? 0) > 0 && ($syncSummary['failed'] ?? 0) > 0) {
            $warning = 'Partner settings were saved, but sync to some child nodes failed: '.implode(', ', $syncSummary['failed_nodes'] ?? []);
        }

        if (($syncSummary['attempted'] ?? 0) > 0 && ($syncSummary['failed'] ?? 0) === 0) {
            $success .= ' Synced to all child nodes.';
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $success,
                'warning' => $warning,
                'partner' => $this->serializeStripePartnerForPayload($this->buildStripePartnerConfiguration()),
            ]);
        }

        $redirect = redirect()
            ->route('admin.billing.stripe-connect')
            ->with('success', $success);

        if (is_string($warning) && $warning !== '') {
            $redirect->with('warning', $warning);
        }

        return $redirect;
    }

    /**
     * The platform's cut of Stripe payments taken on gyms' accounts. Saved
     * here and copied to every client node, as the charges are made there.
     */
    public function updateStripeApplicationFee(Request $request, StripeApplicationFeeService $applicationFees): JsonResponse
    {
        $this->authorizeAdmin($request);
        $this->authorizeAdminRuntimeNode();

        $validated = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'percent' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'fixed_minor' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'max_minor' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'own_accounts' => ['nullable', 'boolean'],
        ]);

        $current = $applicationFees->currentSettings();

        $feeSettings = $applicationFees->settingsForStorage(
            enabled: $request->has('enabled') ? $request->boolean('enabled') : $current['enabled'],
            percent: $request->has('percent') ? (float) ($validated['percent'] ?? 0) : $current['percent'],
            fixedMinor: $request->has('fixed_minor') ? (int) ($validated['fixed_minor'] ?? 0) : $current['fixedMinor'],
            maxMinor: $request->has('max_minor') ? (int) ($validated['max_minor'] ?? 0) : $current['maxMinor'],
            ownAccounts: $request->has('own_accounts') ? $request->boolean('own_accounts') : $current['ownAccounts'],
        );

        foreach ($feeSettings as $key => $value) {
            Setting::set($key, $value, 'string');
        }

        config($feeSettings);

        // Client nodes clear any partner setting the sync leaves out, so the
        // fee travels with the full partner settings rather than alone.
        $syncSummary = $this->syncStripePartnerSettingsToClientNodes(
            $this->stripePartnerService->currentPartnerSettings() + $feeSettings
        );

        // Only the settings' own cache keys. A full flush also wiped signup
        // codes, login throttles and kiosk PIN lockouts in the same store.
        Setting::clearCache();
        $this->clearConfigCacheFile();

        $success = 'Platform fee saved.';
        $warning = null;

        if (($syncSummary['attempted'] ?? 0) > 0 && ($syncSummary['failed'] ?? 0) > 0) {
            $warning = 'The platform fee was saved, but could not be copied to some client nodes: '.implode(', ', $syncSummary['failed_nodes'] ?? []);
        }

        if (($syncSummary['attempted'] ?? 0) > 0 && ($syncSummary['failed'] ?? 0) === 0) {
            $success .= ' Copied to every client node.';
        }

        return response()->json([
            'success' => true,
            'message' => $success,
            'warning' => $warning,
            'applicationFee' => $applicationFees->currentSettings(),
        ]);
    }

    public function testStripeConnect(Request $request): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);
        $this->authorizeAdminRuntimeNode();

        $validated = $request->validate([
            'environment' => ['nullable', 'in:sandbox,live'],
            'probe' => ['nullable', 'in:oauth,platform,redirects'],
        ]);

        $environment = strtolower(trim((string) ($validated['environment'] ?? 'sandbox'))) === 'live'
            ? 'live'
            : 'sandbox';

        $probe = strtolower(trim((string) ($validated['probe'] ?? 'oauth')));

        $result = match ($probe) {
            'platform' => $this->testStripePlatformApi($environment),
            'redirects' => $this->validateStripeRedirectUris($environment),
            default => $this->testStripeOauthEndpoints($environment),
        };

        if ($request->expectsJson()) {
            return response()->json($result, $result['success'] ? 200 : 422);
        }

        return redirect()
            ->route('admin.billing.stripe-connect')
            ->with($result['success'] ? 'success' : 'error', $result['message']);
    }

    public function disconnectGymStripeConnect(Request $request): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);
        $this->authorizeAdminRuntimeNode();

        $validated = $request->validate([
            'gym_uuid' => ['required', 'uuid'],
            'source_node_uuid' => ['nullable', 'uuid'],
        ]);

        $result = $this->performGymStripeDisconnect($validated);

        if ($request->expectsJson()) {
            return response()->json($result, $result['success'] ? 200 : 422);
        }

        return redirect()
            ->route('admin.billing.stripe-connect')
            ->with($result['success'] ? 'success' : 'error', $result['message']);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{success: bool, message: string}
     */
    protected function performGymStripeDisconnect(array $validated): array
    {
        $gym = Gym::query()->where('uuid', (string) $validated['gym_uuid'])->first();
        if (! $gym) {
            return ['success' => false, 'message' => 'Stripe disconnect failed: gym was not found in the admin directory.'];
        }

        try {
            $requestedSourceNodeUuid = trim((string) ($validated['source_node_uuid'] ?? ''));
            $hostNode = $gym->serverNode;

            if ($requestedSourceNodeUuid !== '') {
                $hostNodeUuid = $hostNode ? trim((string) $hostNode->uuid) : '';

                if ($hostNodeUuid === '' || ! hash_equals($hostNodeUuid, $requestedSourceNodeUuid)) {
                    return ['success' => false, 'message' => 'Stripe disconnect blocked: gym node assignment mismatch. Fix the gym hosting node assignment, then retry.'];
                }
            }

            if ($hostNode && ! (bool) $hostNode->is_admin_node) {
                $response = $this->serverConnector
                    ->toNode($hostNode)
                    ->timeout(20)
                    ->post('/api/internal/billing/stripe-connect/disconnect', [
                        'gym_uuid' => (string) $gym->uuid,
                    ]);

                if (! $response->successful() || ! (bool) $response->json('success')) {
                    $message = trim((string) ($response->json('message') ?? ''));
                    if ($message === '') {
                        $message = 'Remote node returned HTTP '.$response->status().'.';
                    }

                    return ['success' => false, 'message' => 'Stripe disconnect failed on hosting node: '.$message];
                }

                if (GymPaymentConnection::storageReady()) {
                    GymPaymentConnection::query()
                        ->where('gym_id', $gym->id)
                        ->where('provider', 'stripe')
                        ->update([
                            'status' => 'disconnected',
                            'access_token' => null,
                            'refresh_token' => null,
                            'token_expires_at' => null,
                            'last_sync_at' => null,
                        ]);
                }
            } else {
                $this->stripePartnerService->disconnect($gym);
            }
        } catch (RuntimeException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Stripe disconnect failed: '.$e->getMessage()];
        }

        $this->recordStripeAdminAudit($gym, 'disconnect');

        return ['success' => true, 'message' => 'Stripe disconnected for '.$gym->name.'.'];
    }

    /**
     * Sweep every node for Stripe Connect links the current keys can no longer
     * use and disconnect them, so those gyms can run the connect flow again.
     *
     * Used after the platform Stripe keys or the partner sandbox change: the
     * stored connected accounts and tokens then belong to the old platform.
     * With dry_run the sweep only reports what would be reset.
     */
    public function resetStaleStripeConnect(Request $request, StripeConnectStaleResetService $staleResetService): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);
        $this->authorizeAdminRuntimeNode();

        $dryRun = $request->boolean('dry_run');
        $rows = [];
        $nodeErrors = [];
        $checked = 0;
        /** @var array<int, Gym> $gymsToEmail */
        $gymsToEmail = [];

        $local = $staleResetService->sweep(null, $dryRun, skipGymsAssignedToClientNodes: true);
        $checked += $local['checked'];

        foreach ($local['rows'] as $row) {
            $rows[] = $this->serializeStaleStripeResetRow($row, 'Admin node');

            if (! $dryRun) {
                $gym = Gym::query()->find((int) $row['gym_id']);
                if ($gym) {
                    $this->recordStripeAdminAudit($gym, 'stale_reset');
                    $gymsToEmail[$gym->id] = $gym;
                }
            }
        }

        $nodes = ServerNode::query()
            ->where('is_admin_node', false)
            ->where('status', 'active')
            ->orderBy('name')
            ->get();

        foreach ($nodes as $node) {
            try {
                $response = $this->serverConnector
                    ->toNode($node)
                    ->timeout(60)
                    ->post('/api/internal/billing/stripe-connect/reset-stale', [
                        'dry_run' => $dryRun,
                    ]);
            } catch (\Throwable $e) {
                $this->recordStripeConnectionFetchError($node, 'Connection failed: '.mb_substr($e->getMessage(), 0, 240));
                $nodeErrors = array_values($this->stripeConnectionFetchErrors);

                continue;
            }

            if (! $response->successful() || ! (bool) $response->json('success')) {
                $this->recordStripeConnectionFetchError($node, $this->extractStripeConnectionFetchErrorMessage($response));
                $nodeErrors = array_values($this->stripeConnectionFetchErrors);

                continue;
            }

            $checked += (int) $response->json('checked', 0);
            $remoteRows = $response->json('rows');
            if (! is_array($remoteRows)) {
                continue;
            }

            foreach ($remoteRows as $remoteRow) {
                if (! is_array($remoteRow)) {
                    continue;
                }

                $rows[] = $this->serializeStaleStripeResetRow($remoteRow, (string) $node->name);

                if ($dryRun) {
                    continue;
                }

                $gymUuid = trim((string) ($remoteRow['gym_uuid'] ?? ''));
                $gym = $gymUuid !== '' ? Gym::query()->where('uuid', $gymUuid)->first() : null;
                if (! $gym) {
                    continue;
                }

                // Flip the admin-local shadow row so the overview agrees with the hosting node.
                if (GymPaymentConnection::storageReady()) {
                    GymPaymentConnection::query()
                        ->where('gym_id', $gym->id)
                        ->where('provider', 'stripe')
                        ->update([
                            'status' => 'disconnected',
                            'access_token' => null,
                            'refresh_token' => null,
                            'token_expires_at' => null,
                            'last_sync_at' => null,
                        ]);
                }

                $this->recordStripeAdminAudit($gym, 'stale_reset');
                $gymsToEmail[$gym->id] = $gym;
            }
        }

        $ownersEmailed = 0;
        $emailFailures = 0;
        foreach ($gymsToEmail as $gymToEmail) {
            $sent = $this->emailGymOwnersToReconnectStripe($gymToEmail);
            if ($sent === null) {
                $emailFailures++;
            } else {
                $ownersEmailed += $sent;
            }
        }

        $stale = count($rows);
        $gymsWord = $checked === 1 ? 'connected gym' : 'connected gyms';

        if ($checked === 0) {
            $message = 'No connected Stripe accounts to check.';
        } elseif ($stale === 0) {
            $message = $checked === 1
                ? 'The connected gym can still be reached with the current Stripe keys. Nothing to reset.'
                : "All {$checked} connected gyms can still be reached with the current Stripe keys. Nothing to reset.";
        } elseif ($dryRun) {
            $message = "{$stale} of {$checked} {$gymsWord} cannot be reached with the current Stripe keys.";
        } else {
            $message = "Disconnected {$stale} of {$checked} {$gymsWord}. Those gyms can now connect Stripe again from their integration settings.";
            if ($ownersEmailed > 0) {
                $message .= ' Emailed '.$ownersEmailed.' gym owner'.($ownersEmailed === 1 ? '' : 's').' a reconnect link.';
            }
            if ($emailFailures > 0) {
                $message .= ' '.$emailFailures.' reconnect email'.($emailFailures === 1 ? '' : 's').' could not be sent — check the platform mail settings.';
            }
        }

        $result = [
            'success' => true,
            'message' => $message,
            'dryRun' => $dryRun,
            'checked' => $checked,
            'stale' => $stale,
            'ownersEmailed' => $ownersEmailed,
            'rows' => $rows,
            'nodeErrors' => $nodeErrors,
        ];

        if ($request->expectsJson()) {
            return response()->json($result);
        }

        return redirect()
            ->route('admin.billing.stripe-connect')
            ->with('success', $message);
    }

    /**
     * Email one gym's owner(s) a prompt to run the Stripe Connect flow again.
     * Sent automatically after a stale reset and on demand from the overview.
     */
    public function sendStripeReconnectEmail(Request $request): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);
        $this->authorizeAdminRuntimeNode();

        $validated = $request->validate([
            'gym_uuid' => ['required', 'uuid'],
        ]);

        $gym = Gym::query()->where('uuid', (string) $validated['gym_uuid'])->first();

        if (! $gym) {
            $result = ['success' => false, 'message' => 'Reconnect email not sent: gym was not found in the admin directory.'];
        } elseif ($this->gymHasConnectedStripeShadow($gym)) {
            $result = ['success' => false, 'message' => 'Reconnect email not sent: '.$gym->name.' already has a connected Stripe account.'];
        } else {
            $sent = $this->emailGymOwnersToReconnectStripe($gym);

            $result = match (true) {
                $sent === null => ['success' => false, 'message' => 'Reconnect email could not be sent — check the platform mail settings.'],
                $sent === 0 => ['success' => false, 'message' => 'Reconnect email not sent: '.$gym->name.' has no gym owner user with an email address.'],
                default => ['success' => true, 'message' => 'Reconnect email sent to '.$sent.' owner'.($sent === 1 ? '' : 's').' of '.$gym->name.'.'],
            };
        }

        if ($request->expectsJson()) {
            return response()->json($result, $result['success'] ? 200 : 422);
        }

        return redirect()
            ->route('admin.billing.stripe-connect')
            ->with($result['success'] ? 'success' : 'error', $result['message']);
    }

    protected function gymHasConnectedStripeShadow(Gym $gym): bool
    {
        if (! GymPaymentConnection::storageReady()) {
            return false;
        }

        return GymPaymentConnection::query()
            ->where('gym_id', $gym->id)
            ->where('provider', 'stripe')
            ->where('status', 'connected')
            ->exists();
    }

    /**
     * @return int|null  Owners notified, or null when sending failed outright.
     */
    protected function emailGymOwnersToReconnectStripe(Gym $gym): ?int
    {
        try {
            $owners = $gym->owners()
                ->get()
                ->filter(fn ($owner): bool => trim((string) $owner->email) !== '')
                ->values();

            if ($owners->isEmpty()) {
                return 0;
            }

            \Illuminate\Support\Facades\Notification::send($owners, new \App\Notifications\StripeReconnectRequiredNotification($gym));
            $this->recordStripeAdminAudit($gym, 'reconnect_email');

            return $owners->count();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to send Stripe reconnect email', [
                'gym_id' => $gym->id,
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{gymUuid: string, gymName: string, accountId: string, reason: string, description: string, nodeName: string}
     */
    protected function serializeStaleStripeResetRow(array $row, string $nodeName): array
    {
        return [
            'gymUuid' => trim((string) ($row['gym_uuid'] ?? '')),
            'gymName' => trim((string) ($row['gym_name'] ?? '')) !== '' ? trim((string) $row['gym_name']) : 'Unknown gym',
            'accountId' => trim((string) ($row['account_id'] ?? '')),
            'reason' => trim((string) ($row['reason'] ?? '')),
            'description' => trim((string) ($row['description'] ?? '')),
            'nodeName' => $nodeName,
        ];
    }

    /**
     * Record an admin-initiated Stripe Connect action for the recent
     * partner events feed.
     */
    protected function recordStripeAdminAudit(Gym $gym, string $action): void
    {
        try {
            AuditLog::query()->create([
                'gym_id' => $gym->exists ? $gym->id : null,
                'user_id' => auth()->id(),
                'auditable_type' => 'App\\Models\\System',
                'auditable_id' => 0,
                'event' => 'stripe_connect_admin',
                'old_values' => null,
                'new_values' => [
                    'action' => $action,
                    'gym_uuid' => (string) $gym->uuid,
                    'gym_name' => (string) $gym->name,
                ],
                'ip_address' => request()->ip(),
                'user_agent' => (string) request()->userAgent(),
                'url' => request()->fullUrl(),
                'notes' => 'Stripe Connect admin '.$action,
            ]);
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::warning('Failed to persist Stripe Connect admin audit record', [
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Check every generated redirect URI against Stripe's authorize endpoint.
     *
     * Stripe has no API for writing the redirect allow-list — it is pasted into the
     * dashboard by hand. But /oauth/authorize rejects an unregistered redirect_uri
     * with invalid_redirect_uri, so we can at least report which node URLs are still
     * missing instead of waiting for a gym owner to hit a broken connect button.
     *
     * @return array{success: bool, message: string, results: array<int, array{uri: string, status: string, detail: string}>}
     */
    protected function validateStripeRedirectUris(string $environment): array
    {
        $status = $this->stripePartnerService->configurationStatus();
        $values = (array) ($status['values'] ?? []);
        $missingFields = $this->missingStripeFieldsForEnvironment($values, $environment);

        if ($missingFields !== []) {
            return [
                'success' => false,
                'message' => 'URI check failed: missing '.implode(', ', $missingFields).'.',
                'results' => [],
            ];
        }

        $candidates = $this->buildStripeOauthRedirectUrls();

        if ($candidates === []) {
            return [
                'success' => false,
                'message' => 'URI check failed: no node URLs are in the server registry, so there is nothing to check.',
                'results' => [],
            ];
        }

        $authorizeBase = $environment === 'live'
            ? trim((string) ($values['authorize_base_live'] ?? ''))
            : trim((string) ($values['authorize_base_sandbox'] ?? ''));
        $clientId = trim((string) ($values['partner_client_id'] ?? ''));
        $scope = trim((string) ($values['partner_scope'] ?? 'read_write'));

        if ($scope === '') {
            $scope = 'read_write';
        }

        $results = [];

        foreach ($candidates as $uri) {
            $authorizeUrl = rtrim($authorizeBase, '/').'?'.http_build_query([
                'response_type' => 'code',
                'client_id' => $clientId,
                'scope' => $scope,
                'state' => Str::random(32),
                'redirect_uri' => $uri,
            ], '', '&', PHP_QUERY_RFC3986);

            try {
                // /oauth/authorize 302s to /oauth/v2/authorize, and only that second
                // endpoint validates the redirect_uri, so the redirect must be followed.
                $response = Http::acceptJson()
                    ->timeout(12)
                    ->get($authorizeUrl);
            } catch (\Throwable $e) {
                $results[] = [
                    'uri' => $uri,
                    'status' => 'unknown',
                    'detail' => 'Could not reach Stripe to check this one.',
                ];

                continue;
            }

            // Stripe nests the reason under error.message here; the flat error string
            // in the OAuth docs is only used by the token endpoint.
            $rawError = $response->json('error');
            $errorMessage = trim((string) (
                $response->json('error.message')
                ?? $response->json('error_description')
                ?? (is_string($rawError) ? $rawError : '')
            ));

            if (stripos($errorMessage, 'oauth is disabled') !== false) {
                // Every URI gets the same answer in this state, so stop here
                // and report the one thing that actually needs fixing.
                return [
                    'success' => false,
                    'message' => 'URI check failed: Standard OAuth is switched off for this Connect integration. '
                        .'Enable it in the Stripe dashboard under Settings → Connect → Onboarding options → OAuth, then retry.',
                    'results' => [],
                ];
            }

            if ($response->successful()) {
                $results[] = [
                    'uri' => $uri,
                    'status' => 'registered',
                    'detail' => 'Stripe accepted this URI.',
                ];

                continue;
            }

            if ($response->status() === 400 && stripos($errorMessage, 'redirect') !== false) {
                $results[] = [
                    'uri' => $uri,
                    'status' => 'missing',
                    'detail' => 'Stripe rejected this URI: '.$errorMessage,
                ];

                continue;
            }

            // Anything else is deliberately not treated as a pass. A wrong green tick
            // is worse than "not checked" — it hides a redirect list that needs fixing.
            $results[] = [
                'uri' => $uri,
                'status' => 'unknown',
                'detail' => $errorMessage !== ''
                    ? 'Stripe answered HTTP '.$response->status().': '.$errorMessage
                    : 'Stripe answered HTTP '.$response->status().' with no reason given.',
            ];
        }

        $total = count($results);
        $missingCount = count(array_filter($results, static fn (array $row): bool => $row['status'] === 'missing'));
        $unknownCount = count(array_filter($results, static fn (array $row): bool => $row['status'] === 'unknown'));
        $mode = strtoupper($environment);

        if ($missingCount > 0) {
            return [
                'success' => false,
                'message' => $missingCount.' of '.$total.' redirect URIs are not in Stripe ('.$mode.' mode). '
                    .'Copy the redirects and paste them into Connect → Onboarding options → OAuth.',
                'results' => $results,
            ];
        }

        if ($unknownCount > 0) {
            return [
                'success' => false,
                'message' => $unknownCount.' of '.$total.' redirect URIs could not be checked ('.$mode.' mode). '
                    .'Retry, and check that this server can reach Stripe.',
                'results' => $results,
            ];
        }

        return [
            'success' => true,
            'message' => 'All '.$total.' redirect URIs are registered with Stripe ('.$mode.' mode).',
            'results' => $results,
        ];
    }

    /**
     * @return array{success: bool, message: string}
     */
    protected function testStripeOauthEndpoints(string $environment): array
    {
        $status = $this->stripePartnerService->configurationStatus();
        $values = (array) ($status['values'] ?? []);
        $missing = $this->missingStripeFieldsForEnvironment($values, $environment);

        if ($missing !== []) {
            return ['success' => false, 'message' => 'Stripe OAuth test failed: missing '.implode(', ', $missing).'.'];
        }

        $redirectUri = route('settings.integrations.stripe.connect.callback');
        $state = Str::random(32);

        try {
            $authorizationUrl = $this->stripePartnerService->buildAuthorizationUrl($redirectUri, $state, $environment);
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Stripe OAuth test failed: unable to build the '.strtoupper($environment).' authorize URL. '.trim((string) $e->getMessage())];
        }

        $authorizationParts = parse_url($authorizationUrl);
        $authorizationHost = strtolower(trim((string) ($authorizationParts['host'] ?? '')));
        $authorizationScheme = strtolower(trim((string) ($authorizationParts['scheme'] ?? '')));

        if ($authorizationHost === '' || ! in_array($authorizationScheme, ['http', 'https'], true)) {
            return ['success' => false, 'message' => 'Stripe OAuth test failed: authorize endpoint URL is invalid for '.strtoupper($environment).' mode.'];
        }

        // Actually call the authorize endpoint: a freshly created Stripe account
        // ships with Standard OAuth switched off, and only this endpoint reports
        // it. The token endpoint answers normally in that state, so without this
        // check the test passes while every gym's Connect button fails.
        try {
            $authorizeResponse = Http::acceptJson()
                ->timeout(12)
                ->get($authorizationUrl);

            $authorizeError = trim((string) (
                $authorizeResponse->json('error.message')
                ?? $authorizeResponse->json('error_description')
                ?? ''
            ));

            if (stripos($authorizeError, 'oauth is disabled') !== false) {
                return [
                    'success' => false,
                    'message' => 'Stripe OAuth test failed: Standard OAuth is switched off for this Connect integration. '
                        .'Enable it in the Stripe dashboard under Settings → Connect → Onboarding options → OAuth, then retry.',
                ];
            }
        } catch (\Throwable) {
            // The token-endpoint check below reports connectivity problems.
        }

        $tokenUrl = $environment === 'live'
            ? trim((string) ($values['token_url_live'] ?? ''))
            : trim((string) ($values['token_url_sandbox'] ?? ''));

        try {
            $tokenResponse = Http::asForm()
                ->acceptJson()
                ->timeout(12)
                ->withOptions(['allow_redirects' => false])
                ->post($tokenUrl, [
                    'grant_type' => 'authorization_code',
                    'code' => 'stripe_partner_connectivity_test',
                    'redirect_uri' => $redirectUri,
                    'client_id' => trim((string) ($values['partner_client_id'] ?? '')),
                    'client_secret' => trim((string) ($values['partner_client_secret'] ?? '')),
                ]);
        } catch (\Throwable $e) {
            $details = trim((string) $e->getMessage());

            return ['success' => false, 'message' => 'Stripe OAuth test failed: unable to reach the '.strtoupper($environment).' token endpoint.'.($details !== '' ? ' '.$details : '')];
        }

        $passedMessage = 'Stripe OAuth test passed in '.strtoupper($environment).' mode. Authorization URL is valid and token endpoint is reachable.';

        if ($tokenResponse->successful()) {
            return ['success' => true, 'message' => $passedMessage];
        }

        $errorCode = strtolower(trim((string) (
            $tokenResponse->json('error')
            ?? $tokenResponse->json('error.type')
            ?? ''
        )));

        $errorMessage = trim((string) (
            $tokenResponse->json('error_description')
            ?? $tokenResponse->json('error.message')
            ?? ''
        ));

        if ($tokenResponse->status() === 400 && in_array($errorCode, ['invalid_grant', 'invalid_request'], true)) {
            return ['success' => true, 'message' => $passedMessage];
        }

        if (
            in_array($tokenResponse->status(), [401, 403], true)
            || $errorCode === 'invalid_client'
        ) {
            return ['success' => false, 'message' => 'Stripe OAuth test failed: credentials were rejected for '.strtoupper($environment).' mode.'];
        }

        $suffix = $errorMessage !== '' ? ' '.$errorMessage : '';

        return ['success' => false, 'message' => 'Stripe OAuth test failed: token endpoint returned HTTP '.$tokenResponse->status().'.'.$suffix];
    }

    /**
     * @return array{success: bool, message: string}
     */
    protected function testStripePlatformApi(string $environment): array
    {
        $secret = trim((string) config('services.stripe.secret', ''));
        if ($secret === '') {
            return ['success' => false, 'message' => 'Stripe API test failed: platform Stripe secret key is not configured on this admin node.'];
        }

        $keyMode = str_starts_with($secret, 'sk_live_')
            ? 'live'
            : (str_starts_with($secret, 'sk_test_') ? 'sandbox' : 'unknown');

        if ($keyMode !== 'unknown' && $keyMode !== $environment) {
            return ['success' => false, 'message' => 'Stripe API test failed: selected mode is '.strtoupper($environment).' but platform key appears to be '.strtoupper($keyMode).'.'];
        }

        try {
            $response = Http::acceptJson()
                ->timeout(12)
                ->withBasicAuth($secret, '')
                ->get('https://api.stripe.com/v1/account');
        } catch (\Throwable) {
            return ['success' => false, 'message' => 'Stripe API test failed: unable to reach Stripe API.'];
        }

        if (! $response->ok()) {
            $errorMessage = trim((string) (
                $response->json('error.message')
                ?? $response->json('error')
                ?? ''
            ));
            $suffix = $errorMessage !== '' ? ' '.$errorMessage : '';

            return ['success' => false, 'message' => 'Stripe API test failed: HTTP '.$response->status().'.'.$suffix];
        }

        $accountId = trim((string) ($response->json('id') ?? ''));
        $chargesEnabled = (bool) $response->json('charges_enabled', false);
        $payoutsEnabled = (bool) $response->json('payouts_enabled', false);

        $accountSuffix = $accountId !== '' ? ' for account '.$accountId : '';

        return [
            'success' => true,
            'message' => 'Stripe API test passed in '
                .strtoupper($environment)
                .' mode'
                .$accountSuffix
                .'. Charges: '
                .($chargesEnabled ? 'enabled' : 'disabled')
                .'. Payouts: '
                .($payoutsEnabled ? 'enabled' : 'disabled')
                .'.',
        ];
    }

    /**
     * Display the GoCardless partner overview page for the admin node,
     * including advanced product-flow settings and outbound operations.
     */
    public function gocardless(Request $request): View
    {
        $this->authorizeAdmin($request);

        $gocardlessPayload = $this->buildGoCardlessPagePayload(
            $request->boolean('refresh_partner_token_state')
        );

        return view('admin.billing.gocardless', compact('gocardlessPayload'));
    }

    public function gocardlessData(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json($this->buildGoCardlessPagePayload(
            $request->boolean('refresh_partner_token_state')
        ));
    }

    /**
     * Full JSON payload for the React GoCardless Partner Overview page.
     *
     * @return array<string, mixed>
     */
    protected function buildGoCardlessPagePayload(bool $refreshPartnerTokenState = false): array
    {
        $partner = $this->buildGoCardlessPartnerConfiguration();
        $advanced = $this->goCardlessAdvancedFeatures->currentSettings();
        $rows = $this->buildGoCardlessConnectionRows($refreshPartnerTokenState);
        $serializedRows = $rows
            ->map(fn (array $row): array => $this->serializeGoCardlessConnectionRow($row))
            ->values()
            ->all();
        $webhookHealth = $this->serializeGoCardlessWebhookHealth();
        $outboundGyms = $this->buildGoCardlessOutboundGymOptions($rows);

        return [
            'csrf' => csrf_token(),
            'urls' => [
                'data' => route('admin.billing.gocardless.data'),
                'update' => route('admin.billing.gocardless.update'),
                'test' => route('admin.billing.gocardless.test'),
                'disconnect' => route('admin.billing.gocardless.disconnect-gym'),
                'outboundCreate' => route('admin.billing.gocardless.outbound.create'),
                'outboundApprove' => route('admin.billing.gocardless.outbound.approve'),
                'outboundCancel' => route('admin.billing.gocardless.outbound.cancel'),
                'webhooks' => route('admin.billing.gocardless.webhooks'),
                'billing' => route('admin.billing.payments'),
            ],
            'partner' => $this->serializeGoCardlessPartnerForPayload($partner),
            'advanced' => [
                'appFeesEnabled' => (bool) ($advanced['app_fees_enabled'] ?? false),
                'appFeePercent' => (float) ($advanced['app_fee_percent'] ?? 0),
                'appFeeFixedMinor' => (int) ($advanced['app_fee_fixed_minor'] ?? 0),
                'appFeeMaxMinor' => (int) ($advanced['app_fee_max_minor'] ?? 0),
                'successPlusEnabled' => (bool) ($advanced['success_plus_enabled'] ?? false),
                'protectPlusEnabled' => (bool) ($advanced['protect_plus_enabled'] ?? false),
                'protectPlusMandateVerify' => (string) ($advanced['protect_plus_mandate_verify'] ?? 'recommended'),
                'outboundPaymentsEnabled' => (bool) ($advanced['outbound_payments_enabled'] ?? false),
            ],
            'audit' => $this->buildGoCardlessImplementationAudit($partner, $advanced),
            'stats' => $this->buildGoCardlessStats($serializedRows, $webhookHealth),
            'connections' => $serializedRows,
            'refreshedPartnerTokenState' => $refreshPartnerTokenState,
            'remoteErrors' => array_values($this->goCardlessConnectionFetchErrors),
            'webhookHealth' => $webhookHealth,
            'recentWebhookEvents' => $this->buildGoCardlessRecentWebhookEvents(),
            'recentActivity' => $this->buildGoCardlessRecentPartnerActivity(),
            'outbound' => [
                'enabled' => (bool) ($advanced['outbound_payments_enabled'] ?? false),
                'connectedGyms' => $outboundGyms['gyms'],
                'otherNodeGymCount' => $outboundGyms['otherNodeCount'],
                'operations' => $this->buildGoCardlessOutboundOperationRows()
                    ->map(fn (array $operation): array => [
                        'id' => (int) $operation['id'],
                        'occurredAt' => $operation['created_at']?->toIso8601String(),
                        'action' => (string) $operation['action'],
                        'mode' => (string) $operation['mode'],
                        'outboundPaymentId' => (string) $operation['outbound_payment_id'],
                        'status' => (string) $operation['status'],
                        'amountMinor' => (int) $operation['amount_minor'],
                        'currency' => (string) $operation['currency'],
                        'description' => (string) $operation['description'],
                        'gymName' => (string) ($operation['gym']?->name ?? ''),
                    ])
                    ->values()
                    ->all(),
            ],
            'generatedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * Connected gyms for the outbound console's gym pickers. The console calls
     * GoCardless with the connection stored on this node, so only gyms hosted
     * on the admin node are listed; the rest are counted.
     *
     * @param  \Illuminate\Support\Collection<int, array<string, mixed>>  $rows
     * @return array{gyms: array<int, array<string, mixed>>, otherNodeCount: int}
     */
    protected function buildGoCardlessOutboundGymOptions(Collection $rows): array
    {
        $clientNodeIds = ServerNode::query()
            ->where('is_admin_node', false)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $gyms = [];
        $otherNodeCount = 0;

        foreach ($rows as $row) {
            $gym = $row['gym'] ?? null;
            $connection = $row['connection'] ?? null;

            if (! $gym instanceof Gym || (string) ($connection->status ?? '') !== 'connected') {
                continue;
            }

            if (
                ($row['source'] ?? 'local') === 'remote'
                || in_array((int) $gym->server_node_id, $clientNodeIds, true)
            ) {
                $otherNodeCount++;

                continue;
            }

            if (! $gym->exists || ! $gym->id) {
                continue;
            }

            $gyms[] = [
                'id' => (int) $gym->id,
                'name' => (string) ($gym->name ?? 'Unknown gym'),
                'environment' => (string) ($connection->environment ?? ''),
            ];
        }

        return ['gyms' => $gyms, 'otherNodeCount' => $otherNodeCount];
    }

    /**
     * Why the outbound console cannot act for this gym, or null when it can.
     * A gym hosted on a client node keeps its GoCardless connection there, and
     * any row left on the admin node for it is out of date.
     */
    protected function goCardlessOutboundHostingRefusal(Gym $gym): ?string
    {
        $hostNode = $gym->serverNode;

        if (! $hostNode || (bool) $hostNode->is_admin_node) {
            return null;
        }

        return $gym->name.' is hosted on '.$hostNode->name.'. This console only works for gyms hosted on the admin node. Nothing was sent to GoCardless.';
    }

    /**
     * @param  array<string, mixed>  $partner
     * @return array<string, mixed>
     */
    protected function serializeGoCardlessPartnerForPayload(array $partner): array
    {
        $values = (array) ($partner['values'] ?? []);

        return [
            'values' => [
                'partner_client_id' => (string) ($values['partner_client_id'] ?? ''),
                'partner_scope' => trim((string) ($values['partner_scope'] ?? '')) !== ''
                    ? trim((string) $values['partner_scope'])
                    : 'read_write',
                'authorize_base_sandbox' => (string) ($values['authorize_base_sandbox'] ?? ''),
                'authorize_base_live' => (string) ($values['authorize_base_live'] ?? ''),
                'access_token_url_sandbox' => (string) ($values['access_token_url_sandbox'] ?? ''),
                'access_token_url_live' => (string) ($values['access_token_url_live'] ?? ''),
            ],
            // Secret material stays server-side; the page only needs to know
            // whether each one is set.
            'secrets' => [
                'partner_client_secret' => trim((string) ($values['partner_client_secret'] ?? '')) !== '',
                'webhook_secret' => trim((string) ($values['webhook_secret'] ?? '')) !== '',
                'webhook_secret_sandbox' => trim((string) ($values['webhook_secret_sandbox'] ?? '')) !== '',
                'webhook_secret_live' => trim((string) ($values['webhook_secret_live'] ?? '')) !== '',
            ],
            'registration' => [
                'homepage_url' => (string) ($partner['homepage_url'] ?? ''),
                'oauth_redirect_url' => (string) ($partner['oauth_redirect_url'] ?? ''),
                'oauth_redirect_urls' => array_values((array) ($partner['oauth_redirect_urls'] ?? [])),
                'webhook_url' => (string) ($partner['webhook_url'] ?? ''),
                'post_onboarding_url' => (string) ($partner['post_onboarding_url'] ?? ''),
                'billing_return_url' => (string) ($partner['billing_return_url'] ?? ''),
            ],
            'checks' => array_values((array) ($partner['checks'] ?? [])),
            'isReady' => (bool) ($partner['is_ready'] ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function serializeGoCardlessConnectionRow(array $row): array
    {
        /** @var Gym|null $gym */
        $gym = $row['gym'] ?? null;
        $connection = $row['connection'] ?? null;
        $owner = $row['owner'] ?? null;
        $partnerToken = is_array($row['partner_token'] ?? null) ? $row['partner_token'] : [];
        $gymUuid = trim((string) ($row['gym_uuid'] ?? ($gym->uuid ?? '')));
        $gymPersisted = $gym instanceof Gym && $gym->exists && $gym->id;

        return [
            'gymUuid' => $gymUuid,
            'gymId' => $gymPersisted ? (int) $gym->id : null,
            'gymName' => (string) ($gym->name ?? 'Unknown gym'),
            'gymSlug' => (string) ($gym->slug ?? ''),
            'gymUrl' => $gymPersisted ? route('admin.gyms.show', $gym) : null,
            'nodeName' => trim((string) ($row['source_node_name'] ?? '')) !== ''
                ? trim((string) $row['source_node_name'])
                : 'Admin node',
            'nodeUrl' => trim((string) ($row['source_node_url'] ?? '')),
            'sourceNodeUuid' => trim((string) ($row['source_node_uuid'] ?? '')),
            'isRemote' => ($row['source'] ?? 'local') === 'remote',
            'ownerName' => trim((string) ($owner->name ?? '')),
            'ownerEmail' => trim((string) ($owner->email ?? '')),
            'connectionStatus' => (string) ($connection->status ?? 'unknown'),
            'environment' => (string) ($connection->environment ?? ''),
            'accountId' => trim((string) ($connection->provider_account_id ?? '')),
            'organisationId' => trim((string) ($connection->provider_organisation_id ?? '')),
            'creditorId' => trim((string) ($connection->provider_creditor_id ?? '')),
            'connectedAt' => $connection?->connected_at?->toIso8601String(),
            'lastVerifiedAt' => $connection?->last_verified_at?->toIso8601String(),
            'tokenExpiresAt' => $connection?->token_expires_at?->toIso8601String(),
            'partnerToken' => [
                'status' => (string) ($partnerToken['status'] ?? 'unknown'),
                'label' => (string) ($partnerToken['label'] ?? 'Unknown'),
                'details' => (string) ($partnerToken['details'] ?? ''),
                'organisationId' => trim((string) ($partnerToken['organisation_id'] ?? '')),
            ],
            'issues' => array_values((array) ($row['issues'] ?? [])),
            'status' => (string) ($row['status'] ?? 'attention'),
            'canDisconnect' => $gymUuid !== '' && (string) ($connection->status ?? '') === 'connected',
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $webhookHealth
     * @return array<string, mixed>
     */
    protected function buildGoCardlessStats(array $rows, array $webhookHealth): array
    {
        $tracked = count($rows);
        $healthy = count(array_filter($rows, fn (array $row): bool => $row['status'] === 'healthy'));
        $attention = count(array_filter($rows, fn (array $row): bool => $row['status'] === 'attention'));
        $connected = count(array_filter($rows, fn (array $row): bool => $row['connectionStatus'] === 'connected'));

        $environments = collect($rows)
            ->filter(fn (array $row): bool => $row['connectionStatus'] === 'connected')
            ->map(fn (array $row): string => strtolower(trim((string) $row['environment'])))
            ->filter()
            ->unique()
            ->values();

        $environment = match (true) {
            $environments->isEmpty() => null,
            $environments->count() > 1 => 'mixed',
            default => $environments->first(),
        };

        $lastVerifiedAt = collect($rows)
            ->map(fn (array $row): ?string => $row['lastVerifiedAt'] ?? null)
            ->filter()
            ->sortDesc()
            ->first();

        return [
            'trackedGyms' => $tracked,
            'healthyGyms' => $healthy,
            'healthyPct' => $tracked > 0 ? round($healthy / $tracked * 100, 1) : null,
            'attentionGyms' => $attention,
            'attentionPct' => $tracked > 0 ? round($attention / $tracked * 100, 1) : null,
            'connectedGyms' => $connected,
            'connectedPct' => $tracked > 0 ? round($connected / $tracked * 100, 1) : null,
            'environment' => $environment,
            'lastVerifiedAt' => $lastVerifiedAt,
            'lastWebhookAt' => $webhookHealth['lastDeliveredAt'] ?? null,
        ];
    }

    /**
     * GoCardless webhook delivery health from gocardless_webhook audit
     * records on this node (24h window).
     *
     * @return array<string, mixed>
     */
    protected function serializeGoCardlessWebhookHealth(): array
    {
        $summary = $this->buildGoCardlessWebhookDiagnosticsSummary();

        $total = (int) ($summary['last_24h_total'] ?? 0);
        $verified = (int) ($summary['last_24h_verified'] ?? 0);
        $failed = $total - $verified;

        $recentLogs = AuditLog::query()
            ->where('event', 'gocardless_webhook')
            ->orderByDesc('created_at')
            ->limit(200)
            ->get();

        $durations = $recentLogs
            ->map(fn (AuditLog $log): int => (int) data_get($log->new_values, 'duration_ms', 0))
            ->filter(fn (int $duration): bool => $duration > 0);

        return [
            'status' => $total === 0 ? 'no_data' : ($failed === 0 ? 'healthy' : 'attention'),
            'total' => $total,
            'verified' => $verified,
            'invalidSignatures' => (int) ($summary['last_24h_invalid_signature'] ?? 0),
            'processingFailed' => (int) ($summary['last_24h_processing_failed'] ?? 0),
            'missingSecret' => (int) ($summary['last_24h_missing_secret'] ?? 0),
            'otherErrors' => (int) ($summary['last_24h_other_errors'] ?? 0),
            'successRate' => $total > 0 ? round($verified / $total * 100, 2) : null,
            'avgResponseMs' => $durations->isNotEmpty() ? (int) round($durations->avg()) : null,
            'lastDeliveredAt' => $recentLogs->first()?->created_at?->toIso8601String(),
            'lastVerifiedAt' => ($summary['latest_verified_at'] ?? null)?->toIso8601String(),
            'windowHours' => 24,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function buildGoCardlessRecentWebhookEvents(): array
    {
        return AuditLog::query()
            ->where('event', 'gocardless_webhook')
            ->orderByDesc('created_at')
            ->limit(6)
            ->get()
            ->map(function (AuditLog $log): array {
                $payload = is_array($log->new_values) ? $log->new_values : [];
                $eventTypes = array_values(array_filter(
                    array_map(static fn ($type): string => trim((string) $type), (array) data_get($payload, 'event_types', [])),
                    static fn (string $type): bool => $type !== ''
                ));

                return [
                    'id' => (int) $log->id,
                    'eventTypes' => $eventTypes,
                    'verificationStatus' => trim((string) data_get($payload, 'verification_status', 'error')),
                    'responseStatus' => (int) data_get($payload, 'response_status', 0),
                    'durationMs' => (int) data_get($payload, 'duration_ms', 0) > 0
                        ? (int) data_get($payload, 'duration_ms')
                        : null,
                    'occurredAt' => $log->created_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function buildGoCardlessRecentPartnerActivity(): array
    {
        return AuditLog::query()
            ->whereIn('event', ['gocardless_connect_oauth', 'gocardless_connect_admin', 'gocardless_outbound_payment'])
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(function (AuditLog $log): array {
                $payload = is_array($log->new_values) ? $log->new_values : [];
                $gymName = trim((string) data_get($payload, 'gym_name', ''));

                [$type, $title, $detail] = match ((string) $log->event) {
                    'gocardless_connect_oauth' => match (trim((string) data_get($payload, 'phase', ''))) {
                        'succeeded' => ['connected', 'Gym connected via OAuth', $gymName],
                        'failed' => ['failed', 'OAuth connect failed', $gymName !== '' ? $gymName : trim((string) data_get($payload, 'message', ''))],
                        default => ['started', 'OAuth connect started', $gymName],
                    },
                    'gocardless_connect_admin' => match (trim((string) data_get($payload, 'action', ''))) {
                        'settings_updated' => ['settings', 'Partner settings updated', ''],
                        default => ['disconnected', 'Gym disconnected', $gymName],
                    },
                    default => [
                        'outbound',
                        'Outbound payment '.(trim((string) data_get($payload, 'action', '')) ?: 'action'),
                        trim((string) data_get($payload, 'outbound_payment_id', '')),
                    ],
                };

                return [
                    'id' => (int) $log->id,
                    'type' => $type,
                    'title' => $title,
                    'detail' => $detail !== '' ? $detail : null,
                    'occurredAt' => $log->created_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Record an admin-initiated GoCardless action for the recent partner
     * activity feed.
     */
    protected function recordGoCardlessAdminAudit(?Gym $gym, string $action, array $extra = []): void
    {
        try {
            AuditLog::query()->create([
                'gym_id' => ($gym && $gym->exists) ? $gym->id : null,
                'user_id' => auth()->id(),
                'auditable_type' => 'App\\Models\\System',
                'auditable_id' => 0,
                'event' => 'gocardless_connect_admin',
                'old_values' => null,
                'new_values' => array_merge([
                    'action' => $action,
                    'gym_uuid' => (string) ($gym->uuid ?? ''),
                    'gym_name' => (string) ($gym->name ?? ''),
                ], $extra),
                'ip_address' => request()->ip(),
                'user_agent' => (string) request()->userAgent(),
                'url' => request()->fullUrl(),
                'notes' => 'GoCardless admin '.$action,
            ]);
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::warning('Failed to persist GoCardless admin audit record', [
                'error' => $exception->getMessage(),
            ]);
        }
    }

    public function disconnectGymGoCardless(Request $request): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'gym_uuid' => ['required', 'uuid'],
            'source_node_uuid' => ['nullable', 'uuid'],
        ]);

        $result = $this->performGymGoCardlessDisconnect($validated);

        if ($request->expectsJson()) {
            return response()->json($result, $result['success'] ? 200 : 422);
        }

        return redirect()
            ->route('admin.billing.gocardless')
            ->with($result['success'] ? 'success' : 'error', $result['message']);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{success: bool, message: string}
     */
    protected function performGymGoCardlessDisconnect(array $validated): array
    {
        $gym = Gym::query()->where('uuid', (string) $validated['gym_uuid'])->first();
        if (! $gym) {
            return ['success' => false, 'message' => 'GoCardless disconnect failed: gym was not found in the admin directory.'];
        }

        try {
            $requestedSourceNodeUuid = trim((string) ($validated['source_node_uuid'] ?? ''));
            $hostNode = $gym->serverNode;

            if ($requestedSourceNodeUuid !== '') {
                $hostNodeUuid = $hostNode ? trim((string) $hostNode->uuid) : '';

                if ($hostNodeUuid === '' || ! hash_equals($hostNodeUuid, $requestedSourceNodeUuid)) {
                    return ['success' => false, 'message' => 'GoCardless disconnect blocked: gym node assignment mismatch. Fix the gym hosting node assignment, then retry.'];
                }
            }

            if ($hostNode && ! (bool) $hostNode->is_admin_node) {
                $response = $this->serverConnector
                    ->toNode($hostNode)
                    ->timeout(20)
                    ->post('/api/internal/billing/gocardless/disconnect', [
                        'gym_uuid' => (string) $gym->uuid,
                    ]);

                if (! $response->successful() || ! (bool) $response->json('success')) {
                    $message = trim((string) ($response->json('message') ?? ''));
                    if ($message === '') {
                        $message = 'Remote node returned HTTP '.$response->status().'.';
                    }

                    return ['success' => false, 'message' => 'GoCardless disconnect failed on hosting node: '.$message];
                }

                if (GymPaymentConnection::storageReady()) {
                    GymPaymentConnection::query()
                        ->where('gym_id', $gym->id)
                        ->where('provider', 'gocardless')
                        ->update([
                            'status' => 'disconnected',
                            'access_token' => null,
                            'refresh_token' => null,
                            'token_expires_at' => null,
                            'last_sync_at' => null,
                        ]);
                }
            } else {
                $this->goCardlessPartnerService->disconnect($gym);
            }
        } catch (RuntimeException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'GoCardless disconnect failed: '.$e->getMessage()];
        }

        $this->recordGoCardlessAdminAudit($gym, 'disconnect');

        return ['success' => true, 'message' => 'GoCardless disconnected for '.$gym->name.'.'];
    }

    public function updateGoCardless(Request $request): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'partner_client_id' => ['nullable', 'string', 'max:255'],
            'partner_client_secret' => ['nullable', 'string', 'max:255'],
            'partner_scope' => ['nullable', 'string', 'max:120'],
            'webhook_secret' => ['nullable', 'string', 'max:1024'],
            'webhook_secret_sandbox' => ['nullable', 'string', 'max:1024'],
            'webhook_secret_live' => ['nullable', 'string', 'max:1024'],
            'authorize_base_sandbox' => ['nullable', 'url', 'max:255'],
            'authorize_base_live' => ['nullable', 'url', 'max:255'],
            'access_token_url_sandbox' => ['nullable', 'url', 'max:255'],
            'access_token_url_live' => ['nullable', 'url', 'max:255'],
            'app_fees_enabled' => ['nullable', 'boolean'],
            'app_fee_percent' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'app_fee_fixed_minor' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'app_fee_max_minor' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'success_plus_enabled' => ['nullable', 'boolean'],
            'protect_plus_enabled' => ['nullable', 'boolean'],
            'protect_plus_mandate_verify' => ['nullable', 'in:minimum,recommended,when_available,always'],
            'outbound_payments_enabled' => ['nullable', 'boolean'],
        ]);

        $currentValues = (array) ($this->goCardlessPartnerService->configurationStatus()['values'] ?? []);
        $currentAdvanced = $this->goCardlessAdvancedFeatures->currentSettings();

        // A field the request omits keeps its stored value (the React page
        // never receives secrets, so "untouched" must not clear them).
        $stringValue = fn (string $field, string $fallback = ''): string => $request->has($field)
            ? trim((string) ($validated[$field] ?? ''))
            : trim((string) ($currentValues[$field] ?? $fallback));

        $boolValue = fn (string $field): string => $request->has($field)
            ? ($request->boolean($field) ? '1' : '0')
            : ((bool) ($currentAdvanced[$field] ?? false) ? '1' : '0');

        $scope = $stringValue('partner_scope', 'read_write');
        $mandateVerify = strtolower(trim($request->has('protect_plus_mandate_verify')
            ? (string) ($validated['protect_plus_mandate_verify'] ?? 'recommended')
            : (string) ($currentAdvanced['protect_plus_mandate_verify'] ?? 'recommended')));
        if (!in_array($mandateVerify, GoCardlessAdvancedFeaturesService::MANDATE_VERIFY_LEVELS, true)) {
            $mandateVerify = 'recommended';
        }

        $settingsUpdates = [
            'services.gocardless.partner_client_id' => $stringValue('partner_client_id'),
            'services.gocardless.partner_client_secret' => $stringValue('partner_client_secret'),
            'services.gocardless.partner_scope' => $scope !== '' ? $scope : 'read_write',
            'services.gocardless.webhook_secret' => $stringValue('webhook_secret'),
            'services.gocardless.webhook_secret_sandbox' => $stringValue('webhook_secret_sandbox'),
            'services.gocardless.webhook_secret_live' => $stringValue('webhook_secret_live'),
            'services.gocardless.authorize_base_sandbox' => $stringValue('authorize_base_sandbox'),
            'services.gocardless.authorize_base_live' => $stringValue('authorize_base_live'),
            'services.gocardless.access_token_url_sandbox' => $stringValue('access_token_url_sandbox'),
            'services.gocardless.access_token_url_live' => $stringValue('access_token_url_live'),
            'services.gocardless.app_fees_enabled' => $boolValue('app_fees_enabled'),
            'services.gocardless.app_fee_percent' => (string) max(0, min(50, (float) ($request->has('app_fee_percent')
                ? ($validated['app_fee_percent'] ?? 0)
                : ($currentAdvanced['app_fee_percent'] ?? 0)))),
            'services.gocardless.app_fee_fixed_minor' => (string) max(0, (int) ($request->has('app_fee_fixed_minor')
                ? ($validated['app_fee_fixed_minor'] ?? 0)
                : ($currentAdvanced['app_fee_fixed_minor'] ?? 0))),
            'services.gocardless.app_fee_max_minor' => (string) max(0, (int) ($request->has('app_fee_max_minor')
                ? ($validated['app_fee_max_minor'] ?? 0)
                : ($currentAdvanced['app_fee_max_minor'] ?? 0))),
            'services.gocardless.success_plus_enabled' => $boolValue('success_plus_enabled'),
            'services.gocardless.protect_plus_enabled' => $boolValue('protect_plus_enabled'),
            'services.gocardless.protect_plus_mandate_verify' => $mandateVerify,
            'services.gocardless.outbound_payments_enabled' => $boolValue('outbound_payments_enabled'),
        ];

        foreach ($settingsUpdates as $key => $value) {
            $type = in_array($key, [
                'services.gocardless.partner_client_secret',
                'services.gocardless.webhook_secret',
                'services.gocardless.webhook_secret_sandbox',
                'services.gocardless.webhook_secret_live',
            ], true) ? 'encrypted' : 'string';

            Setting::set($key, $value, $type);
        }

        config([
            'services.gocardless.partner_client_id' => $settingsUpdates['services.gocardless.partner_client_id'],
            'services.gocardless.partner_client_secret' => $settingsUpdates['services.gocardless.partner_client_secret'],
            'services.gocardless.partner_scope' => $settingsUpdates['services.gocardless.partner_scope'],
            'services.gocardless.webhook_secret' => $settingsUpdates['services.gocardless.webhook_secret'],
            'services.gocardless.webhook_secret_sandbox' => $settingsUpdates['services.gocardless.webhook_secret_sandbox'],
            'services.gocardless.webhook_secret_live' => $settingsUpdates['services.gocardless.webhook_secret_live'],
            'services.gocardless.authorize_base_sandbox' => $settingsUpdates['services.gocardless.authorize_base_sandbox'],
            'services.gocardless.authorize_base_live' => $settingsUpdates['services.gocardless.authorize_base_live'],
            'services.gocardless.access_token_url_sandbox' => $settingsUpdates['services.gocardless.access_token_url_sandbox'],
            'services.gocardless.access_token_url_live' => $settingsUpdates['services.gocardless.access_token_url_live'],
            'services.gocardless.app_fees_enabled' => $settingsUpdates['services.gocardless.app_fees_enabled'],
            'services.gocardless.app_fee_percent' => $settingsUpdates['services.gocardless.app_fee_percent'],
            'services.gocardless.app_fee_fixed_minor' => $settingsUpdates['services.gocardless.app_fee_fixed_minor'],
            'services.gocardless.app_fee_max_minor' => $settingsUpdates['services.gocardless.app_fee_max_minor'],
            'services.gocardless.success_plus_enabled' => $settingsUpdates['services.gocardless.success_plus_enabled'],
            'services.gocardless.protect_plus_enabled' => $settingsUpdates['services.gocardless.protect_plus_enabled'],
            'services.gocardless.protect_plus_mandate_verify' => $settingsUpdates['services.gocardless.protect_plus_mandate_verify'],
            'services.gocardless.outbound_payments_enabled' => $settingsUpdates['services.gocardless.outbound_payments_enabled'],
        ]);

        $syncSummary = $this->syncGoCardlessPartnerSettingsToClientNodes($settingsUpdates);

        // Only the settings' own cache keys. A full flush also wiped signup
        // codes, login throttles and kiosk PIN lockouts in the same store.
        Setting::clearCache();
        $this->clearConfigCacheFile();

        $this->recordGoCardlessAdminAudit(null, 'settings_updated');

        $success = 'GoCardless partner settings updated successfully.';
        $warning = null;

        if (($syncSummary['attempted'] ?? 0) > 0 && ($syncSummary['failed'] ?? 0) > 0) {
            $warning = 'Partner settings were saved, but sync to some child nodes failed: '.implode(', ', $syncSummary['failed_nodes'] ?? []);
        }

        if (($syncSummary['attempted'] ?? 0) > 0 && ($syncSummary['failed'] ?? 0) === 0) {
            $success .= ' Synced to all child nodes.';
        }

        if ($request->expectsJson()) {
            $advanced = $this->goCardlessAdvancedFeatures->currentSettings();

            return response()->json([
                'success' => true,
                'message' => $success,
                'warning' => $warning,
                'partner' => $this->serializeGoCardlessPartnerForPayload($this->buildGoCardlessPartnerConfiguration()),
                'advanced' => [
                    'appFeesEnabled' => (bool) ($advanced['app_fees_enabled'] ?? false),
                    'appFeePercent' => (float) ($advanced['app_fee_percent'] ?? 0),
                    'appFeeFixedMinor' => (int) ($advanced['app_fee_fixed_minor'] ?? 0),
                    'appFeeMaxMinor' => (int) ($advanced['app_fee_max_minor'] ?? 0),
                    'successPlusEnabled' => (bool) ($advanced['success_plus_enabled'] ?? false),
                    'protectPlusEnabled' => (bool) ($advanced['protect_plus_enabled'] ?? false),
                    'protectPlusMandateVerify' => (string) ($advanced['protect_plus_mandate_verify'] ?? 'recommended'),
                    'outboundPaymentsEnabled' => (bool) ($advanced['outbound_payments_enabled'] ?? false),
                ],
            ]);
        }

        $redirect = redirect()
            ->route('admin.billing.gocardless')
            ->with('success', $success);

        if (is_string($warning) && $warning !== '') {
            $redirect->with('warning', $warning);
        }

        return $redirect;
    }

    public function testGoCardless(Request $request): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'environment' => ['nullable', 'in:sandbox,live'],
        ]);

        $environment = (string) ($validated['environment'] ?? 'sandbox');
        $result = $this->runGoCardlessPartnerTest($environment);

        if ($request->expectsJson()) {
            return response()->json($result, $result['success'] ? 200 : 422);
        }

        return redirect()
            ->route('admin.billing.gocardless')
            ->with($result['success'] ? 'success' : 'error', $result['message']);
    }

    /**
     * @return array{success: bool, message: string}
     */
    protected function runGoCardlessPartnerTest(string $environment): array
    {
        $status = $this->goCardlessPartnerService->configurationStatus();
        $values = (array) ($status['values'] ?? []);
        $missing = $this->missingGoCardlessFieldsForEnvironment($values, $environment);

        if ($missing !== []) {
            return ['success' => false, 'message' => 'GoCardless partner test failed: missing '.implode(', ', $missing).'.'];
        }

        $redirectUri = route('settings.integrations.gocardless.connect.callback');
        $state = Str::random(32);

        try {
            $authorizationUrl = $this->goCardlessPartnerService->buildAuthorizationUrl($redirectUri, $state, $environment);
            $authorizeResponse = Http::timeout(12)
                ->withOptions(['allow_redirects' => false])
                ->get($authorizationUrl);
        } catch (\Throwable) {
            return ['success' => false, 'message' => 'GoCardless partner test failed: unable to reach the '.strtoupper($environment).' authorize endpoint.'];
        }

        if ($authorizeResponse->status() === 404 || $authorizeResponse->serverError()) {
            return ['success' => false, 'message' => 'GoCardless partner test failed: authorize endpoint returned HTTP '.$authorizeResponse->status().'.'];
        }

        $tokenUrl = $environment === 'live'
            ? trim((string) ($values['access_token_url_live'] ?? ''))
            : trim((string) ($values['access_token_url_sandbox'] ?? ''));

        try {
            $tokenResponse = Http::asForm()
                ->acceptJson()
                ->timeout(12)
                ->withOptions(['allow_redirects' => false])
                ->post($tokenUrl, [
                    'grant_type' => 'authorization_code',
                    'code' => 'gocardless_partner_connectivity_test',
                    'redirect_uri' => $redirectUri,
                    'client_id' => trim((string) ($values['partner_client_id'] ?? '')),
                    'client_secret' => trim((string) ($values['partner_client_secret'] ?? '')),
                ]);
        } catch (\Throwable) {
            return ['success' => false, 'message' => 'GoCardless partner test failed: unable to reach the '.strtoupper($environment).' token endpoint.'];
        }

        $passedMessage = 'GoCardless partner test passed in '.strtoupper($environment).' mode.';

        if ($tokenResponse->successful()) {
            return ['success' => true, 'message' => $passedMessage];
        }

        $errorCode = strtolower(trim((string) ($tokenResponse->json('error') ?? '')));
        $errorMessage = trim((string) (
            $tokenResponse->json('error_description')
            ?? $tokenResponse->json('error.message')
            ?? $tokenResponse->json('errors.0.message')
            ?? ''
        ));

        if ($tokenResponse->status() === 400 && in_array($errorCode, ['invalid_grant', 'invalid_request'], true)) {
            return ['success' => true, 'message' => $passedMessage];
        }

        if ($errorCode === 'unauthorized_client') {
            $suffix = $errorMessage !== '' ? ' '.$errorMessage : '';

            return ['success' => false, 'message' => 'GoCardless partner test failed: OAuth app is not authorised for '.strtoupper($environment).' Partner Connect.'.$suffix];
        }

        if (
            in_array($tokenResponse->status(), [401, 403], true)
            || $errorCode === 'invalid_client'
        ) {
            return ['success' => false, 'message' => 'GoCardless partner test failed: credentials were rejected for '.strtoupper($environment).' mode.'];
        }

        $suffix = $errorMessage !== '' ? ' '.$errorMessage : '';

        return ['success' => false, 'message' => 'GoCardless partner test failed: token endpoint returned HTTP '.$tokenResponse->status().'.'.$suffix];
    }

    public function createGoCardlessOutboundPayment(Request $request, GoCardlessService $goCardlessService): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        if (! $this->goCardlessAdvancedFeatures->isOutboundPaymentsEnabled()) {
            return $this->goCardlessOutboundResponse($request, false, 'Outbound Payments are disabled in platform settings.');
        }

        $validated = $request->validate([
            'gym_id' => ['required', 'integer', 'exists:gyms,id'],
            'mode' => ['required', 'in:withdrawal,recipient'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000'],
            'description' => ['required', 'string', 'max:140'],
            'recipient_bank_account_id' => ['nullable', 'string', 'max:32'],
            'execution_date' => ['nullable', 'date'],
            'reference' => ['nullable', 'string', 'max:18'],
        ]);

        $gym = Gym::query()->findOrFail((int) $validated['gym_id']);

        if (($refusal = $this->goCardlessOutboundHostingRefusal($gym)) !== null) {
            return $this->goCardlessOutboundResponse($request, false, $refusal);
        }

        $mode = (string) $validated['mode'];
        $recipientBankAccountId = trim((string) ($validated['recipient_bank_account_id'] ?? ''));

        if ($mode === 'recipient' && $recipientBankAccountId === '') {
            return $this->goCardlessOutboundResponse($request, false, 'Recipient bank account ID is required for recipient outbound payments.');
        }

        $commonOptions = array_filter([
            'execution_date' => $validated['execution_date'] ?? null,
            'reference' => trim((string) ($validated['reference'] ?? '')),
            'metadata' => [
                'trigger' => 'admin_billing_ui',
            ],
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        try {
            $result = $mode === 'withdrawal'
                ? $goCardlessService->createWithdrawalOutboundPayment(
                    $gym,
                    (int) $validated['amount_minor'],
                    trim((string) $validated['description']),
                    $commonOptions,
                )
                : $goCardlessService->createOutboundPayment(
                    $gym,
                    (int) $validated['amount_minor'],
                    trim((string) $validated['description']),
                    $recipientBankAccountId,
                    $commonOptions,
                );
        } catch (\Throwable $e) {
            return $this->goCardlessOutboundResponse($request, false, 'Outbound payment creation failed: '.$e->getMessage());
        }

        AuditLog::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $request->user()->id,
            'auditable_type' => Gym::class,
            'auditable_id' => $gym->id,
            'event' => 'gocardless_outbound_payment',
            'new_values' => [
                'action' => 'create',
                'mode' => $mode,
                'outbound_payment_id' => (string) data_get($result, 'id', ''),
                'status' => (string) data_get($result, 'status', ''),
                'amount_minor' => (int) ($validated['amount_minor'] ?? 0),
                'currency' => (string) data_get($result, 'currency', 'GBP'),
                'description' => trim((string) ($validated['description'] ?? '')),
                'result' => $result,
            ],
            'notes' => 'GoCardless outbound payment created from admin billing console',
        ]);

        return $this->goCardlessOutboundResponse($request, true, 'Outbound payment created: '.(string) data_get($result, 'id', 'unknown id'));
    }

    public function approveGoCardlessOutboundPayment(Request $request, GoCardlessService $goCardlessService): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'gym_id' => ['required', 'integer', 'exists:gyms,id'],
            'outbound_payment_id' => ['required', 'string', 'max:40'],
        ]);

        $gym = Gym::query()->findOrFail((int) $validated['gym_id']);

        if (($refusal = $this->goCardlessOutboundHostingRefusal($gym)) !== null) {
            return $this->goCardlessOutboundResponse($request, false, $refusal);
        }

        $outboundPaymentId = trim((string) $validated['outbound_payment_id']);

        try {
            $result = $goCardlessService->approveOutboundPayment($gym, $outboundPaymentId);
        } catch (\Throwable $e) {
            return $this->goCardlessOutboundResponse($request, false, 'Outbound payment approval failed: '.$e->getMessage());
        }

        AuditLog::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $request->user()->id,
            'auditable_type' => Gym::class,
            'auditable_id' => $gym->id,
            'event' => 'gocardless_outbound_payment',
            'new_values' => [
                'action' => 'approve',
                'outbound_payment_id' => $outboundPaymentId,
                'status' => (string) data_get($result, 'status', ''),
                'result' => $result,
            ],
            'notes' => 'GoCardless outbound payment approved from admin billing console',
        ]);

        return $this->goCardlessOutboundResponse($request, true, 'Outbound payment approved: '.$outboundPaymentId);
    }

    public function cancelGoCardlessOutboundPayment(Request $request, GoCardlessService $goCardlessService): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'gym_id' => ['required', 'integer', 'exists:gyms,id'],
            'outbound_payment_id' => ['required', 'string', 'max:40'],
        ]);

        $gym = Gym::query()->findOrFail((int) $validated['gym_id']);

        if (($refusal = $this->goCardlessOutboundHostingRefusal($gym)) !== null) {
            return $this->goCardlessOutboundResponse($request, false, $refusal);
        }

        $outboundPaymentId = trim((string) $validated['outbound_payment_id']);

        try {
            $result = $goCardlessService->cancelOutboundPayment($gym, $outboundPaymentId);
        } catch (\Throwable $e) {
            return $this->goCardlessOutboundResponse($request, false, 'Outbound payment cancel failed: '.$e->getMessage());
        }

        AuditLog::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $request->user()->id,
            'auditable_type' => Gym::class,
            'auditable_id' => $gym->id,
            'event' => 'gocardless_outbound_payment',
            'new_values' => [
                'action' => 'cancel',
                'outbound_payment_id' => $outboundPaymentId,
                'status' => (string) data_get($result, 'status', ''),
                'result' => $result,
            ],
            'notes' => 'GoCardless outbound payment cancelled from admin billing console',
        ]);

        return $this->goCardlessOutboundResponse($request, true, 'Outbound payment cancelled: '.$outboundPaymentId);
    }

    /**
     * Shared JSON/redirect response for the outbound payment console actions.
     */
    protected function goCardlessOutboundResponse(Request $request, bool $success, string $message): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json([
                'success' => $success,
                'message' => $message,
            ], $success ? 200 : 422);
        }

        return redirect()
            ->route('admin.billing.gocardless')
            ->with($success ? 'success' : 'error', $message);
    }

    public function gocardlessWebhooks(Request $request): View|JsonResponse|StreamedResponse
    {
        $this->authorizeAdmin($request);

        $filters = $this->parseGoCardlessWebhookLogFilters($request);
        [$rows, $meta] = $this->buildGoCardlessWebhookLogRows($filters);

        if ($request->query('export') === 'csv') {
            return $this->exportGoCardlessWebhookLogsCsv($rows);
        }

        $payload = $this->buildGoCardlessWebhookDiagnosticsPagePayload($filters, $rows, $meta);

        if ($request->expectsJson()) {
            return response()->json($payload);
        }

        return view('admin.billing.gocardless-webhooks', ['webhooksPayload' => $payload]);
    }

    /**
     * @return array{hours: int, environment: string, status: string, eventType: string}
     */
    protected function parseGoCardlessWebhookLogFilters(Request $request): array
    {
        $hours = (int) $request->query('hours', 24);
        if (! in_array($hours, [1, 24, 168, 720, 0], true)) {
            $hours = 24;
        }

        $environment = trim($this->scalarInput($request, 'environment', ''));
        if (! in_array($environment, ['sandbox', 'live', 'unknown'], true)) {
            $environment = '';
        }

        $status = trim($this->scalarInput($request, 'status', ''));
        if (! in_array($status, ['verified', 'invalid_signature', 'processing_failed', 'missing_secret', 'error'], true)) {
            $status = '';
        }

        return [
            'hours' => $hours,
            'environment' => $environment,
            'status' => $status,
            'eventType' => trim($this->scalarInput($request, 'event_type', '')),
        ];
    }

    /**
     * Fetch, filter and serialize webhook delivery rows. Environment, status
     * and event types live inside the JSON audit payload, so filtering happens
     * in PHP over a capped window (whereJsonContains is unavailable on SQLite).
     *
     * @param  array{hours: int, environment: string, status: string, eventType: string}  $filters
     * @return array{0: Collection<int, array<string, mixed>>, 1: array{totalMatching: int, truncated: bool, eventTypes: array<int, string>}}
     */
    protected function buildGoCardlessWebhookLogRows(array $filters): array
    {
        $query = AuditLog::query()
            ->where('event', 'gocardless_webhook')
            ->orderByDesc('created_at');

        if ($filters['hours'] > 0) {
            $query->where('created_at', '>=', now()->subHours($filters['hours']));
        }

        $fetched = $query
            ->limit(500)
            ->get()
            ->map(fn (AuditLog $log): array => $this->formatGoCardlessWebhookLogRow($log));

        $eventTypes = $fetched
            ->flatMap(fn (array $row): array => $row['eventTypes'])
            ->unique()
            ->sort()
            ->values()
            ->all();

        $matching = $fetched
            ->filter(function (array $row) use ($filters): bool {
                if ($filters['environment'] !== '' && $row['environmentHint'] !== $filters['environment']) {
                    return false;
                }
                if ($filters['status'] !== '' && $row['verificationStatus'] !== $filters['status']) {
                    return false;
                }
                if ($filters['eventType'] !== '' && ! in_array($filters['eventType'], $row['eventTypes'], true)) {
                    return false;
                }

                return true;
            })
            ->values();

        return [$matching, [
            'totalMatching' => $matching->count(),
            'truncated' => $fetched->count() >= 500,
            'eventTypes' => $eventTypes,
        ]];
    }

    /**
     * @param  array{hours: int, environment: string, status: string, eventType: string}  $filters
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array{totalMatching: int, truncated: bool, eventTypes: array<int, string>}  $meta
     * @return array<string, mixed>
     */
    protected function buildGoCardlessWebhookDiagnosticsPagePayload(array $filters, Collection $rows, array $meta): array
    {
        return [
            'csrf' => csrf_token(),
            'urls' => [
                'data' => route('admin.billing.gocardless.webhooks'),
                'overview' => route('admin.billing.gocardless'),
                'billing' => route('admin.billing.payments'),
                'endpoint' => route('webhooks.gocardless'),
                'webhooksGuide' => 'https://developer.gocardless.com/getting-started/api/staying-up-to-date-with-webhooks/',
            ],
            'health' => $this->serializeGoCardlessWebhookHealth(),
            'filters' => $filters,
            'filterOptions' => [
                'eventTypes' => $meta['eventTypes'],
            ],
            'logs' => $rows->take(200)->values()->all(),
            'totalMatching' => $meta['totalMatching'],
            'displayLimit' => 200,
            'truncated' => $meta['truncated'],
            'eventTypeGroups' => $this->buildGoCardlessWebhookEventTypeGroups(),
            'secret' => $this->buildGoCardlessWebhookSecretStatus(),
            'generatedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * Counts of received event types over the last 24 hours, grouped by
     * GoCardless resource prefix (payments.*, mandates.*, ...).
     *
     * @return array<int, array{key: string, count: int}>
     */
    protected function buildGoCardlessWebhookEventTypeGroups(): array
    {
        $counts = ['payments' => 0, 'mandates' => 0, 'payouts' => 0, 'subscriptions' => 0, 'other' => 0];

        AuditLog::query()
            ->where('event', 'gocardless_webhook')
            ->where('created_at', '>=', now()->subDay())
            ->orderByDesc('created_at')
            ->limit(400)
            ->get()
            ->each(function (AuditLog $log) use (&$counts): void {
                foreach ((array) data_get($log->new_values, 'event_types', []) as $type) {
                    $type = trim((string) $type);
                    if ($type === '') {
                        continue;
                    }

                    $group = explode('.', $type)[0];
                    $counts[array_key_exists($group, $counts) ? $group : 'other']++;
                }
            });

        $groups = [
            ['key' => 'payments.*', 'count' => $counts['payments']],
            ['key' => 'mandates.*', 'count' => $counts['mandates']],
            ['key' => 'payouts.*', 'count' => $counts['payouts']],
            ['key' => 'subscriptions.*', 'count' => $counts['subscriptions']],
        ];

        if ($counts['other'] > 0) {
            $groups[] = ['key' => 'other', 'count' => $counts['other']];
        }

        return $groups;
    }

    /**
     * Webhook signing secret state for the diagnostics page. Only booleans and
     * the last-updated timestamp leave the server; secret values never do.
     *
     * @return array<string, mixed>
     */
    protected function buildGoCardlessWebhookSecretStatus(): array
    {
        $values = (array) ($this->goCardlessPartnerService->configurationStatus()['values'] ?? []);

        $keys = [
            'default' => trim((string) ($values['webhook_secret'] ?? '')) !== '',
            'sandbox' => trim((string) ($values['webhook_secret_sandbox'] ?? '')) !== '',
            'live' => trim((string) ($values['webhook_secret_live'] ?? '')) !== '',
        ];

        $lastUpdatedRaw = Setting::query()
            ->whereIn('key', [
                'services.gocardless.webhook_secret',
                'services.gocardless.webhook_secret_sandbox',
                'services.gocardless.webhook_secret_live',
            ])
            ->max('updated_at');

        return [
            'configured' => in_array(true, $keys, true),
            'keys' => $keys,
            'lastUpdatedAt' => $lastUpdatedRaw !== null ? Carbon::parse($lastUpdatedRaw)->toIso8601String() : null,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    protected function exportGoCardlessWebhookLogsCsv(Collection $rows): StreamedResponse
    {
        $filename = 'gocardless-webhook-deliveries-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Time', 'Status', 'Environment', 'Response status', 'Response message', 'Origin', 'User agent', 'Events', 'Event types', 'Webhook ID', 'Payload bytes']);

            foreach ($rows as $row) {
                // Origin and user agent come from whoever called the webhook.
                fputcsv($out, CsvCell::row([
                    $row['occurredAt'],
                    $row['verificationStatus'],
                    $row['environmentHint'],
                    $row['responseStatus'],
                    $row['responseMessage'],
                    $row['origin'],
                    $row['userAgent'],
                    $row['eventsCount'],
                    implode(' ', $row['eventTypes']),
                    $row['webhookId'],
                    $row['payloadBytes'],
                ]));
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * Remove the cached config file (same effect as artisan config:clear).
     */
    protected function clearConfigCacheFile(): void
    {
        $configCachePath = app()->getCachedConfigPath();

        if (File::exists($configCachePath)) {
            File::delete($configCachePath);
        }
    }

    protected function formatPaymentMethodReference(mixed ...$paymentMethodCandidates): string
    {
        foreach ($paymentMethodCandidates as $candidate) {
            if (is_string($candidate)) {
                $candidate = trim($candidate);
                if ($candidate !== '') {
                    try {
                        $resolved = StripePaymentMethod::retrieve($candidate);

                        return $this->formatPaymentMethodReference($resolved);
                    } catch (\Throwable) {
                        return $candidate;
                    }
                }

                continue;
            }

            if (is_object($candidate)) {
                $type = trim((string) data_get($candidate, 'type', ''));
                if ($type === 'card') {
                    $brand = strtoupper((string) data_get($candidate, 'card.brand', 'CARD'));
                    $last4 = trim((string) data_get($candidate, 'card.last4', ''));
                    if ($last4 !== '') {
                        return $brand.' **** '.$last4;
                    }

                    return $brand;
                }

                $id = trim((string) data_get($candidate, 'id', ''));
                if ($id !== '') {
                    return $id;
                }
            }
        }

        return 'Unavailable';
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildGoCardlessWebhookDiagnosticsSummary(): array
    {
        $windowStartedAt = now()->subDay();

        $recentLogs = AuditLog::query()
            ->where('event', 'gocardless_webhook')
            ->where('created_at', '>=', $windowStartedAt)
            ->orderByDesc('created_at')
            ->limit(400)
            ->get();

        $latestLogs = AuditLog::query()
            ->where('event', 'gocardless_webhook')
            ->orderByDesc('created_at')
            ->limit(400)
            ->get();

        $verificationStatusCounts = [
            'verified' => 0,
            'invalid_signature' => 0,
            'processing_failed' => 0,
            'missing_secret' => 0,
            'error' => 0,
        ];

        foreach ($recentLogs as $log) {
            $status = trim((string) data_get($log->new_values, 'verification_status', ''));
            if ($status === '' || ! array_key_exists($status, $verificationStatusCounts)) {
                $verificationStatusCounts['error']++;

                continue;
            }

            $verificationStatusCounts[$status]++;
        }

        $latestVerified = $latestLogs->first(
            fn (AuditLog $log): bool => trim((string) data_get($log->new_values, 'verification_status', '')) === 'verified'
        );

        $topEventTypes = collect();
        foreach ($recentLogs as $log) {
            $eventTypes = data_get($log->new_values, 'event_types', []);
            if (! is_array($eventTypes)) {
                continue;
            }

            foreach ($eventTypes as $type) {
                $normalized = trim((string) $type);
                if ($normalized !== '') {
                    $topEventTypes->push($normalized);
                }
            }
        }

        $topEventTypes = $topEventTypes
            ->countBy()
            ->sortDesc()
            ->take(6)
            ->all();

        return [
            'window_started_at' => $windowStartedAt,
            'last_24h_total' => $recentLogs->count(),
            'last_24h_verified' => $verificationStatusCounts['verified'],
            'last_24h_invalid_signature' => $verificationStatusCounts['invalid_signature'],
            'last_24h_processing_failed' => $verificationStatusCounts['processing_failed'],
            'last_24h_missing_secret' => $verificationStatusCounts['missing_secret'],
            'last_24h_other_errors' => $verificationStatusCounts['error'],
            'latest_verified_at' => $latestVerified?->created_at,
            'top_event_types' => $topEventTypes,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatGoCardlessWebhookLogRow(AuditLog $log): array
    {
        $payload = is_array($log->new_values) ? $log->new_values : [];

        $eventTypes = data_get($payload, 'event_types', []);
        if (! is_array($eventTypes)) {
            $eventTypes = [];
        }

        $status = trim((string) data_get($payload, 'verification_status', ''));
        $environment = trim((string) data_get($payload, 'environment_hint', ''));

        return [
            'id' => (int) $log->id,
            'occurredAt' => $log->created_at?->toIso8601String(),
            'verificationStatus' => $status !== '' ? $status : 'error',
            'environmentHint' => $environment !== '' ? $environment : 'unknown',
            'origin' => trim((string) data_get($payload, 'origin', '')),
            'userAgent' => trim((string) data_get($payload, 'user_agent', '')),
            'responseStatus' => (int) data_get($payload, 'response_status', 0),
            'responseMessage' => trim((string) data_get($payload, 'response_message', '')),
            'error' => trim((string) data_get($payload, 'error', '')),
            'matchedSecretKey' => trim((string) data_get($payload, 'matched_secret_key', '')),
            'webhookId' => trim((string) data_get($payload, 'webhook_id', '')),
            'eventsCount' => (int) data_get($payload, 'events_count', 0),
            'eventIds' => array_values(array_filter(
                array_map(static fn ($eventId): string => trim((string) $eventId), (array) data_get($payload, 'event_ids', [])),
                static fn (string $eventId): bool => $eventId !== ''
            )),
            'eventTypes' => array_values(array_filter(
                array_map(static fn ($type): string => trim((string) $type), $eventTypes),
                static fn (string $type): bool => $type !== ''
            )),
            'payloadSha256' => trim((string) data_get($payload, 'payload_sha256', '')),
            'payloadBytes' => (int) data_get($payload, 'payload_bytes', 0),
            'signaturePresent' => (bool) data_get($payload, 'signature_present', false),
            'signatureFingerprint' => trim((string) data_get($payload, 'signature_fingerprint', '')),
            'payloadPreview' => trim((string) data_get($payload, 'payload_preview', '')),
            'durationMs' => (int) data_get($payload, 'duration_ms', 0) > 0 ? (int) data_get($payload, 'duration_ms') : null,
            'diagnostics' => is_array(data_get($payload, 'diagnostics')) ? data_get($payload, 'diagnostics') : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildStripePartnerConfiguration(): array
    {
        $status = $this->stripePartnerService->configurationStatus();
        $values = (array) ($status['values'] ?? []);
        $enabled = ((string) ($values['enabled'] ?? '0')) === '1';
        $clientId = trim((string) ($values['partner_client_id'] ?? ''));
        $clientSecret = trim((string) ($values['partner_client_secret'] ?? ''));
        $authorizeSandbox = trim((string) ($values['authorize_base_sandbox'] ?? ''));
        $authorizeLive = trim((string) ($values['authorize_base_live'] ?? ''));
        $tokenSandbox = trim((string) ($values['token_url_sandbox'] ?? ''));
        $tokenLive = trim((string) ($values['token_url_live'] ?? ''));
        $webhookSecretSandbox = trim((string) ($values['webhook_secret_sandbox'] ?? ''));
        $webhookSecretLive = trim((string) ($values['webhook_secret_live'] ?? ''));
        $webhookConfigured = collect([$webhookSecretSandbox, $webhookSecretLive])
            ->contains(fn (mixed $value): bool => trim((string) $value) !== '');

        $checks = [
            [
                'label' => 'Stripe Connect enabled',
                'configured' => $enabled,
            ],
            [
                'label' => 'Partner OAuth client ID',
                'configured' => $clientId !== '',
            ],
            [
                'label' => 'Partner OAuth client secret',
                'configured' => $clientSecret !== '',
            ],
            [
                'label' => 'Webhook signing secret(s)',
                'configured' => $webhookConfigured,
            ],
            [
                'label' => 'Sandbox authorize endpoint',
                'configured' => $authorizeSandbox !== '',
            ],
            [
                'label' => 'Live authorize endpoint',
                'configured' => $authorizeLive !== '',
            ],
            [
                'label' => 'Sandbox token endpoint',
                'configured' => $tokenSandbox !== '',
            ],
            [
                'label' => 'Live token endpoint',
                'configured' => $tokenLive !== '',
            ],
        ];

        return [
            'checks' => $checks,
            'is_ready' => collect($checks)->every(fn (array $check): bool => (bool) $check['configured']),
            'scope' => trim((string) ($values['partner_scope'] ?? 'read_write')),
            'homepage_url' => url('/'),
            'oauth_redirect_url' => route('settings.integrations.stripe.connect.callback'),
            'oauth_redirect_urls' => $this->buildStripeOauthRedirectUrls(),
            'post_onboarding_url' => route('settings.integrations'),
            'webhook_url' => route('webhooks.stripe'),
            // Account changes arrive as v2 events, which Stripe delivers to
            // its own destination with its own signing secret.
            'account_event_url' => route('webhooks.stripe.account-events'),
            'values' => $values,
        ];
    }

    /**
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    protected function buildStripeConnectionRows(): Collection
    {
        $this->stripeConnectionFetchErrors = [];
        $rowsByGymUuid = [];

        foreach ($this->buildLocalStripeConnectionRows() as $row) {
            $gymUuid = trim((string) ($row['gym_uuid'] ?? data_get($row, 'gym.uuid', '')));
            if ($gymUuid === '') {
                continue;
            }

            $rowsByGymUuid[$gymUuid] = $row;
        }

        foreach ($this->fetchRemoteStripeConnectionRows() as $remoteRow) {
            $gymUuid = trim((string) ($remoteRow['gym_uuid'] ?? ''));
            if ($gymUuid === '') {
                continue;
            }

            $existing = $rowsByGymUuid[$gymUuid] ?? null;
            if (! is_array($existing)) {
                $rowsByGymUuid[$gymUuid] = $remoteRow;

                continue;
            }

            /** @var Gym|null $existingGym */
            $existingGym = data_get($existing, 'gym');
            $existingAssignedNodeId = $existingGym instanceof Gym && is_numeric($existingGym->server_node_id)
                ? (int) $existingGym->server_node_id
                : null;
            $remoteSourceNodeId = is_numeric($remoteRow['source_node_id'] ?? null)
                ? (int) $remoteRow['source_node_id']
                : null;

            if ($remoteSourceNodeId !== null && $existingAssignedNodeId !== $remoteSourceNodeId) {
                $issues = is_array($remoteRow['issues'] ?? null) ? $remoteRow['issues'] : [];
                $mismatchMessage = $existingAssignedNodeId === null
                    ? 'Gym node assignment mismatch: gym is not assigned to this source node in admin.'
                    : 'Gym node assignment mismatch: admin assignment points to a different node.';
                if (! in_array($mismatchMessage, $issues, true)) {
                    $issues[] = $mismatchMessage;
                }
                $remoteRow['issues'] = $issues;
                $remoteRow['status'] = 'attention';
            }

            // Always trust the hosting node summary over admin-local shadow data.
            $rowsByGymUuid[$gymUuid] = $remoteRow;
        }

        return collect(array_values($rowsByGymUuid))
            ->sortBy(fn (array $row): string => mb_strtolower(trim((string) data_get($row, 'gym.name', ''))))
            ->values();
    }

    /**
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    protected function buildLocalStripeConnectionRows(): Collection
    {
        if (! GymPaymentConnection::storageReady()) {
            return collect();
        }

        $connections = GymPaymentConnection::query()
            ->where('provider', 'stripe')
            ->get()
            ->keyBy('gym_id');

        return Gym::query()
            ->with(['owners' => fn ($query) => $query->select('id', 'gym_id', 'name', 'email')])
            ->orderBy('name')
            ->get(['id', 'uuid', 'name', 'slug', 'settings', 'server_node_id', 'subscription_status', 'is_active'])
            ->map(function (Gym $gym) use ($connections): ?array {
                $connection = $connections->get($gym->id);
                if (! $connection) {
                    return null;
                }

                if ($connection->status === 'connected') {
                    $connection = $this->stripePartnerService->refreshConnectionVerificationStatus($connection);
                }

                $verification = $this->stripePartnerService->connectionVerificationSummary($connection);
                $issues = [];

                if ($connection->status !== 'connected') {
                    $issues[] = 'Connection not active';
                }

                // An account the platform created is charged with the platform
                // key, so it has no token and is not missing one.
                if (
                    ! StripeConnectedAccountService::isPlatformManaged($connection)
                    && trim((string) $connection->access_token) === ''
                ) {
                    $issues[] = 'Missing access token';
                }

                if (trim((string) $connection->provider_account_id) === '') {
                    $issues[] = 'Missing connected account ID';
                }

                if (! $connection->last_verified_at) {
                    $issues[] = 'Never verified';
                }

                $verificationMessage = trim((string) ($verification['message'] ?? ''));
                if ($verificationMessage !== '' && ! (bool) ($verification['is_ready_for_payments'] ?? false)) {
                    $issues[] = $verificationMessage;
                }

                $status = $issues === []
                    && $connection->status === 'connected'
                    && (bool) ($verification['is_ready_for_payments'] ?? false)
                    ? 'healthy'
                    : 'attention';

                return [
                    'gym_uuid' => (string) $gym->uuid,
                    'gym' => $gym,
                    'owner' => $gym->owners->first(),
                    'connection' => $connection,
                    'verification' => $verification,
                    'issues' => $issues,
                    'status' => $status,
                    'source_node_uuid' => null,
                    'source_node_name' => null,
                    'source_node_url' => null,
                    'source' => 'local',
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    protected function fetchRemoteStripeConnectionRows(): Collection
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return collect();
        }

        $nodes = ServerNode::query()
            ->where('is_admin_node', false)
            ->where('status', 'active')
            ->orderBy('name')
            ->get();

        if ($nodes->isEmpty()) {
            return collect();
        }

        $rows = [];

        // All nodes are asked at once and each is tried once, so a node that
        // hangs holds the page for one timeout and no longer.
        $responses = $this->serverConnector->getFromNodes(
            $nodes,
            '/api/internal/billing/stripe-connect/connections-summary',
            timeoutSeconds: 25,
            retryAttempts: 0,
        );

        foreach ($nodes as $node) {
            $response = $responses[$node->id];

            if ($response instanceof \Throwable) {
                $this->recordStripeConnectionFetchError(
                    $node,
                    'Connection failed: '.mb_substr($response->getMessage(), 0, 240)
                );

                continue;
            }

            if (! $response->successful() || ! (bool) $response->json('success')) {
                $this->recordStripeConnectionFetchError(
                    $node,
                    $this->extractStripeConnectionFetchErrorMessage($response)
                );

                continue;
            }

            $payloadRows = $response->json('rows');
            if (! is_array($payloadRows)) {
                continue;
            }

            foreach ($payloadRows as $payloadRow) {
                if (! is_array($payloadRow)) {
                    continue;
                }

                $normalized = $this->normalizeRemoteStripeConnectionRow($payloadRow, $node);
                if ($normalized !== null) {
                    $rows[] = $normalized;
                }
            }
        }

        return collect($rows);
    }

    protected function recordStripeConnectionFetchError(ServerNode $node, string $message): void
    {
        $message = trim($message);
        if ($message === '') {
            $message = 'Unable to fetch Stripe Connect connection summary from this node.';
        }

        $this->stripeConnectionFetchErrors[] = [
            'node_uuid' => (string) $node->uuid,
            'node_name' => (string) $node->name,
            'node_url' => (string) $node->url,
            'message' => $message,
        ];
    }

    protected function extractStripeConnectionFetchErrorMessage(\Illuminate\Http\Client\Response $response): string
    {
        $message = trim((string) (
            $response->json('message')
            ?? $response->json('error.message')
            ?? $response->json('errors.0.message')
            ?? ''
        ));

        if ($message !== '') {
            return $message;
        }

        $body = trim((string) $response->body());
        if ($body !== '') {
            return 'HTTP '.$response->status().': '.mb_substr($body, 0, 240);
        }

        return 'HTTP '.$response->status().': remote node returned an empty response.';
    }

    /**
     * @param  array<string, mixed>  $payloadRow
     * @return array<string, mixed>|null
     */
    protected function normalizeRemoteStripeConnectionRow(array $payloadRow, ServerNode $node): ?array
    {
        $gymUuid = trim((string) ($payloadRow['gym_uuid'] ?? ''));
        if ($gymUuid === '') {
            return null;
        }

        $gym = Gym::query()
            ->with(['owners' => fn ($query) => $query->select('id', 'gym_id', 'name', 'email')])
            ->where('uuid', $gymUuid)
            ->first();

        if (! $gym) {
            $gym = new Gym;
            $gym->uuid = $gymUuid;
            $gym->name = trim((string) ($payloadRow['gym_name'] ?? 'Unknown gym'));
            $gym->slug = trim((string) ($payloadRow['gym_slug'] ?? ''));
            $gym->server_node_id = (int) $node->id;
        }

        $connection = $this->connectionModelFromSummaryPayload((array) ($payloadRow['connection'] ?? []));
        $owner = $gym->exists
            ? $gym->owners->first()
            : $this->ownerObjectFromSummaryPayload((array) ($payloadRow['owner'] ?? []));

        $verification = is_array($payloadRow['verification'] ?? null) ? $payloadRow['verification'] : [
            'status' => 'unknown',
            'badge_label' => 'Unknown',
            'is_ready_for_payments' => false,
            'message' => 'No verification state returned by host node.',
            'onboarding_url' => null,
        ];

        return [
            'gym_uuid' => $gymUuid,
            'gym' => $gym,
            'owner' => $owner,
            'connection' => $connection,
            'verification' => $verification,
            'issues' => array_values(array_filter(
                array_map(static fn (mixed $issue): string => trim((string) $issue), (array) ($payloadRow['issues'] ?? [])),
                static fn (string $issue): bool => $issue !== ''
            )),
            'status' => in_array((string) ($payloadRow['status'] ?? ''), ['healthy', 'attention'], true)
                ? (string) $payloadRow['status']
                : 'attention',
            'source_node_id' => (int) $node->id,
            'source_node_uuid' => (string) $node->uuid,
            'source_node_name' => (string) $node->name,
            'source_node_url' => (string) $node->url,
            'source' => 'remote',
        ];
    }

    /**
     * @param  array<string, string>  $settings
     * @return array{attempted:int, failed:int, failed_nodes:array<int, string>}
     */
    protected function syncStripePartnerSettingsToClientNodes(array $settings): array
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return [
                'attempted' => 0,
                'failed' => 0,
                'failed_nodes' => [],
            ];
        }

        $nodes = ServerNode::query()
            ->where('is_admin_node', false)
            ->get();

        if ($nodes->isEmpty()) {
            return [
                'attempted' => 0,
                'failed' => 0,
                'failed_nodes' => [],
            ];
        }

        $failedNodes = [];

        foreach ($nodes as $node) {
            $dispatch = $this->clusterSyncJobs->dispatchToNodeOrQueue(
                node: $node,
                eventType: 'platform_stripe_connect_settings_sync',
                endpoint: '/api/internal/config/stripe-connect/sync',
                payload: [
                    'settings' => $settings,
                ],
                direction: 'admin_to_client',
                timeoutSeconds: 20,
                queueOnFailure: false,
                auditPayload: [
                    'settings' => $this->redactedStripeConnectSettings($settings),
                ],
                persistDelivered: false,
            );

            if (($dispatch['success'] ?? false) === true) {
                continue;
            }

            $failedNodes[] = $this->labelNode($node);
        }

        $failedNodes = array_values(array_unique($failedNodes));

        return [
            'attempted' => $nodes->count(),
            'failed' => count($failedNodes),
            'failed_nodes' => $failedNodes,
        ];
    }

    /**
     * @param  array<string, string>  $settings
     * @return array<string, string>
     */
    protected function redactedStripeConnectSettings(array $settings): array
    {
        $redacted = $settings;

        foreach ([
            'services.stripe_connect.partner_client_secret',
            'services.stripe_connect.webhook_secret_sandbox',
            'services.stripe_connect.webhook_secret_live',
        ] as $key) {
            if (array_key_exists($key, $redacted) && trim((string) $redacted[$key]) !== '') {
                $redacted[$key] = '[REDACTED]';
            }
        }

        return $redacted;
    }

    /**
     * @return array<int, string>
     */
    protected function buildStripeOauthRedirectUrls(): array
    {
        $callbackPath = route('settings.integrations.stripe.connect.callback', [], false);
        $candidates = [];

        foreach (ServerNode::query()->whereNotNull('url')->pluck('url')->all() as $url) {
            $candidates[] = is_string($url) ? $url : '';
        }

        $urls = [];
        foreach ($candidates as $candidate) {
            $origin = $this->originFromUrl($candidate);
            if ($origin === null) {
                continue;
            }

            $urls[] = rtrim($origin, '/').$callbackPath;
        }

        return array_values(array_unique($urls));
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildGoCardlessPartnerConfiguration(): array
    {
        $status = $this->goCardlessPartnerService->configurationStatus();
        $values = $status['values'];
        $clientId = $values['partner_client_id'];
        $clientSecret = $values['partner_client_secret'];
        $webhookSecret = $values['webhook_secret'];
        $webhookSecretSandbox = $values['webhook_secret_sandbox'] ?? '';
        $webhookSecretLive = $values['webhook_secret_live'] ?? '';
        $authorizeSandbox = $values['authorize_base_sandbox'];
        $authorizeLive = $values['authorize_base_live'];
        $tokenSandbox = $values['access_token_url_sandbox'];
        $tokenLive = $values['access_token_url_live'];
        $webhookConfigured = collect([$webhookSecret, $webhookSecretSandbox, $webhookSecretLive])
            ->contains(fn (mixed $value): bool => trim((string) $value) !== '');

        $checks = [
            [
                'label' => 'Partner OAuth client ID',
                'configured' => $clientId !== '',
            ],
            [
                'label' => 'Partner OAuth client secret',
                'configured' => $clientSecret !== '',
            ],
            [
                'label' => 'Webhook signing secret(s)',
                'configured' => $webhookConfigured,
            ],
            [
                'label' => 'Sandbox authorize endpoint',
                'configured' => $authorizeSandbox !== '',
            ],
            [
                'label' => 'Live authorize endpoint',
                'configured' => $authorizeLive !== '',
            ],
            [
                'label' => 'Sandbox token endpoint',
                'configured' => $tokenSandbox !== '',
            ],
            [
                'label' => 'Live token endpoint',
                'configured' => $tokenLive !== '',
            ],
        ];

        $oauthRedirectUrls = $this->buildGoCardlessOauthRedirectUrls();

        return [
            'checks' => $checks,
            'is_ready' => collect($checks)->every(fn (array $check): bool => (bool) $check['configured']),
            'scope' => $values['partner_scope'],
            'homepage_url' => url('/'),
            'oauth_redirect_url' => route('settings.integrations.gocardless.connect.callback'),
            'oauth_redirect_urls' => $oauthRedirectUrls,
            'post_onboarding_url' => route('settings.integrations'),
            'webhook_url' => route('webhooks.gocardless'),
            'billing_return_url' => route('billing.gocardless.return'),
            'values' => $values,
        ];
    }

    /**
     * @param  array<string, string>  $values
     * @return array<int, string>
     */
    protected function missingStripeFieldsForEnvironment(array $values, string $environment): array
    {
        $required = [
            'enabled' => 'Stripe Connect enabled',
            'partner_client_id' => 'Partner OAuth client ID',
            'partner_client_secret' => 'Partner OAuth client secret',
        ];

        if ($environment === 'live') {
            $required['authorize_base_live'] = 'Live authorize endpoint';
            $required['token_url_live'] = 'Live token endpoint';
        } else {
            $required['authorize_base_sandbox'] = 'Sandbox authorize endpoint';
            $required['token_url_sandbox'] = 'Sandbox token endpoint';
        }

        return collect($required)
            ->filter(function (string $label, string $key) use ($values): bool {
                $value = trim((string) ($values[$key] ?? ''));

                if ($key === 'enabled') {
                    return $value !== '1';
                }

                return $value === '';
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<string, string>  $values
     * @return array<int, string>
     */
    protected function missingGoCardlessFieldsForEnvironment(array $values, string $environment): array
    {
        $required = [
            'partner_client_id' => 'Partner OAuth client ID',
            'partner_client_secret' => 'Partner OAuth client secret',
        ];

        if ($environment === 'live') {
            $required['authorize_base_live'] = 'Live authorize endpoint';
            $required['access_token_url_live'] = 'Live token endpoint';
        } else {
            $required['authorize_base_sandbox'] = 'Sandbox authorize endpoint';
            $required['access_token_url_sandbox'] = 'Sandbox token endpoint';
        }

        return collect($required)
            ->filter(fn (string $label, string $key): bool => trim((string) ($values[$key] ?? '')) === '')
            ->values()
            ->all();
    }

    /**
     * @param  array<string, string>  $settings
     * @return array{attempted:int, failed:int, failed_nodes:array<int, string>}
     */
    protected function syncGoCardlessPartnerSettingsToClientNodes(array $settings): array
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return [
                'attempted' => 0,
                'failed' => 0,
                'failed_nodes' => [],
            ];
        }

        $nodes = ServerNode::query()
            ->where('is_admin_node', false)
            ->get();

        if ($nodes->isEmpty()) {
            return [
                'attempted' => 0,
                'failed' => 0,
                'failed_nodes' => [],
            ];
        }

        $failedNodes = [];

        foreach ($nodes as $node) {
            $dispatch = $this->clusterSyncJobs->dispatchToNodeOrQueue(
                node: $node,
                eventType: 'platform_gocardless_settings_sync',
                endpoint: '/api/internal/config/gocardless/sync',
                payload: [
                    'settings' => $settings,
                ],
                direction: 'admin_to_client',
                timeoutSeconds: 20,
                queueOnFailure: false,
                auditPayload: [
                    'settings' => $this->redactedGoCardlessSettings($settings),
                ],
                persistDelivered: false,
            );

            if (($dispatch['success'] ?? false) === true) {
                continue;
            }

            $failedNodes[] = $this->labelNode($node);
        }

        $failedNodes = array_values(array_unique($failedNodes));

        return [
            'attempted' => $nodes->count(),
            'failed' => count($failedNodes),
            'failed_nodes' => $failedNodes,
        ];
    }

    /**
     * @param  array<string, string>  $settings
     * @return array<string, string>
     */
    protected function redactedGoCardlessSettings(array $settings): array
    {
        $redacted = $settings;

        foreach ([
            'services.gocardless.partner_client_secret',
            'services.gocardless.webhook_secret',
            'services.gocardless.webhook_secret_sandbox',
            'services.gocardless.webhook_secret_live',
        ] as $key) {
            if (array_key_exists($key, $redacted) && trim((string) $redacted[$key]) !== '') {
                $redacted[$key] = '[REDACTED]';
            }
        }

        return $redacted;
    }

    protected function labelNode(ServerNode $node): string
    {
        $name = trim((string) $node->name);
        if ($name !== '') {
            return $name;
        }

        $url = trim((string) $node->url);
        if ($url !== '') {
            return $url;
        }

        return (string) ($node->uuid ?: ('node#'.$node->id));
    }

    /**
     * @return array<int, string>
     */
    protected function buildGoCardlessOauthRedirectUrls(): array
    {
        $callbackPath = route('settings.integrations.gocardless.connect.callback', [], false);
        $candidates = [];

        foreach (ServerNode::query()->whereNotNull('url')->pluck('url')->all() as $url) {
            $candidates[] = is_string($url) ? $url : '';
        }

        $urls = [];
        foreach ($candidates as $candidate) {
            $origin = $this->originFromUrl($candidate);
            if ($origin === null) {
                continue;
            }

            $urls[] = rtrim($origin, '/').$callbackPath;
        }

        return array_values(array_unique($urls));
    }

    protected function originFromUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower(trim((string) ($parts['scheme'] ?? '')));
        $host = strtolower(trim((string) ($parts['host'] ?? '')));
        if ($scheme === '' || $host === '') {
            return null;
        }

        $origin = $scheme.'://'.$host;

        if (isset($parts['port']) && is_numeric($parts['port'])) {
            $origin .= ':'.(int) $parts['port'];
        }

        return $origin;
    }

    /**
     * @param  array<string, mixed>  $partner
     * @param  array<string, mixed>  $advanced
     * @return array<int, array<string, string>>
     */
    protected function buildGoCardlessImplementationAudit(array $partner, array $advanced): array
    {
        $webhookConfigured = collect($partner['checks'] ?? [])
            ->firstWhere('label', 'Webhook signing secret(s)');
        $webhookReady = (bool) ($webhookConfigured['configured'] ?? false);
        $appFeesEnabled = (bool) ($advanced['app_fees_enabled'] ?? false);
        $appFeePercent = max(0.0, (float) ($advanced['app_fee_percent'] ?? 0));
        $appFeeFixedMinor = max(0, (int) ($advanced['app_fee_fixed_minor'] ?? 0));
        $appFeeConfigured = $appFeePercent > 0 || $appFeeFixedMinor > 0;
        $successPlusEnabled = (bool) ($advanced['success_plus_enabled'] ?? false);
        $protectPlusEnabled = (bool) ($advanced['protect_plus_enabled'] ?? false);
        $protectPlusVerify = strtolower(trim((string) ($advanced['protect_plus_mandate_verify'] ?? 'recommended')));
        if (! in_array($protectPlusVerify, ['minimum', 'recommended'], true)) {
            $protectPlusVerify = 'recommended';
        }
        $outboundEnabled = (bool) ($advanced['outbound_payments_enabled'] ?? false);

        return [
            [
                'label' => 'Partner OAuth connect flow',
                'status' => $partner['is_ready'] ? 'implemented' : 'partial',
                'note' => 'Platform partner credentials exist in server config and gyms connect their own GoCardless account via OAuth.',
            ],
            [
                'label' => 'Hosted Billing Requests',
                'status' => 'implemented',
                'note' => 'Customer-facing billing uses hosted Billing Requests and Billing Request Flows rather than custom bank-detail capture.',
            ],
            [
                'label' => 'Open Banking + Direct Debit mandate setup',
                'status' => 'implemented',
                'note' => 'Amount-due journeys create both payment_request and mandate_request so the first payment and mandate setup happen in one hosted flow.',
            ],
            [
                'label' => 'Webhook reconciliation',
                'status' => $webhookReady ? 'implemented' : 'partial',
                'note' => 'Payment confirmed and mandate/subscription state updates are wired, but a missing webhook secret will block signature verification.',
            ],
            [
                'label' => 'Refund capabilities',
                'status' => 'implemented',
                'note' => 'Owner and gym-admin users can process GoCardless refunds from Finance > GoCardless or directly from each payment in Finance > Payments. Provider refund IDs are saved on the original payment and each refund is added as a dedicated ledger entry.',
            ],
            [
                'label' => 'App fees',
                'status' => 'implemented',
                'state' => $appFeesEnabled ? 'active' : 'disabled',
                'note' => $appFeesEnabled
                    ? (
                        $appFeeConfigured
                            ? 'App fees are wired into payment/subscription creation. Current defaults: '
                                .($appFeePercent > 0 ? rtrim(rtrim(number_format($appFeePercent, 2, '.', ''), '0'), '.').'% ' : '')
                                .($appFeeFixedMinor > 0 ? ('+ '.$appFeeFixedMinor.' minor units') : '')
                            : 'App fee flow is enabled, but both percentage and fixed app fee defaults are zero.'
                    )
                    : 'App fee flow is implemented but currently disabled in platform settings.',
            ],
            [
                'label' => 'Success+',
                'status' => 'implemented',
                'state' => $successPlusEnabled ? 'active' : 'disabled',
                'note' => $successPlusEnabled
                    ? 'Success+ retry preference is enabled (retry_if_possible=true) on GoCardless payment/subscription creation.'
                    : 'Success+ support is implemented but currently disabled in platform settings.',
            ],
            [
                'label' => 'Protect+',
                'status' => 'implemented',
                'state' => $protectPlusEnabled ? 'active' : 'disabled',
                'note' => $protectPlusEnabled
                    ? 'Protect+ verified mandate preference is enabled using mandate_request.verify='.$protectPlusVerify.' on hosted billing requests.'
                    : 'Protect+ support is implemented but currently disabled in platform settings.',
            ],
            [
                'label' => 'Outbound Payments',
                'status' => 'implemented',
                'state' => $outboundEnabled ? 'active' : 'disabled',
                'note' => $outboundEnabled
                    ? 'Outbound Payments are enabled with create/approve/cancel actions in this admin console, using each gym’s connected GoCardless account.'
                    : 'Outbound Payments API actions are implemented in this admin console but currently disabled in platform settings.',
            ],
        ];
    }

    /**
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    protected function buildGoCardlessOutboundOperationRows(): Collection
    {
        $logs = AuditLog::query()
            ->where('event', 'gocardless_outbound_payment')
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        if ($logs->isEmpty()) {
            return collect();
        }

        $gymIds = $logs
            ->pluck('gym_id')
            ->filter(static fn (mixed $id): bool => is_numeric($id))
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        $gyms = Gym::query()
            ->whereIn('id', $gymIds)
            ->get(['id', 'name', 'slug'])
            ->keyBy('id');

        return $logs->map(function (AuditLog $log) use ($gyms): array {
            $payload = is_array($log->new_values) ? $log->new_values : [];
            $gymId = is_numeric($log->gym_id) ? (int) $log->gym_id : null;

            return [
                'id' => $log->id,
                'created_at' => $log->created_at,
                'action' => trim((string) data_get($payload, 'action', '')),
                'mode' => trim((string) data_get($payload, 'mode', '')),
                'outbound_payment_id' => trim((string) data_get($payload, 'outbound_payment_id', '')),
                'status' => trim((string) data_get($payload, 'status', '')),
                'amount_minor' => (int) data_get($payload, 'amount_minor', 0),
                'currency' => trim((string) data_get($payload, 'currency', 'GBP')),
                'description' => trim((string) data_get($payload, 'description', '')),
                'gym' => $gymId !== null ? $gyms->get($gymId) : null,
            ];
        })->values();
    }

    /**
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    protected function buildGoCardlessConnectionRows(bool $refreshPartnerTokenState = false): Collection
    {
        $this->goCardlessConnectionFetchErrors = [];
        $rowsByGymUuid = [];

        foreach ($this->buildLocalGoCardlessConnectionRows($refreshPartnerTokenState) as $row) {
            $gymUuid = trim((string) ($row['gym_uuid'] ?? data_get($row, 'gym.uuid', '')));
            if ($gymUuid === '') {
                continue;
            }

            $rowsByGymUuid[$gymUuid] = $row;
        }

        foreach ($this->fetchRemoteGoCardlessConnectionRows($refreshPartnerTokenState) as $remoteRow) {
            $gymUuid = trim((string) ($remoteRow['gym_uuid'] ?? ''));
            if ($gymUuid === '') {
                continue;
            }

            $existing = $rowsByGymUuid[$gymUuid] ?? null;
            if (! is_array($existing)) {
                $rowsByGymUuid[$gymUuid] = $remoteRow;

                continue;
            }

            /** @var Gym|null $existingGym */
            $existingGym = data_get($existing, 'gym');
            $existingAssignedNodeId = $existingGym instanceof Gym && is_numeric($existingGym->server_node_id)
                ? (int) $existingGym->server_node_id
                : null;
            $remoteSourceNodeId = is_numeric($remoteRow['source_node_id'] ?? null)
                ? (int) $remoteRow['source_node_id']
                : null;

            if ($remoteSourceNodeId !== null && $existingAssignedNodeId !== $remoteSourceNodeId) {
                $issues = is_array($remoteRow['issues'] ?? null) ? $remoteRow['issues'] : [];
                $mismatchMessage = $existingAssignedNodeId === null
                    ? 'Gym node assignment mismatch: gym is not assigned to this source node in admin.'
                    : 'Gym node assignment mismatch: admin assignment points to a different node.';
                if (! in_array($mismatchMessage, $issues, true)) {
                    $issues[] = $mismatchMessage;
                }
                $remoteRow['issues'] = $issues;
                $remoteRow['status'] = 'attention';
            }

            // Always trust the hosting node summary over admin-local shadow data.
            $rowsByGymUuid[$gymUuid] = $remoteRow;
        }

        $rows = array_values($rowsByGymUuid);
        $connectedCreditorCounts = [];

        foreach ($rows as $row) {
            $connection = $row['connection'] ?? null;
            if (! $connection instanceof GymPaymentConnection) {
                continue;
            }

            if ((string) $connection->status !== 'connected') {
                continue;
            }

            $creditorId = trim((string) ($connection->provider_creditor_id ?? ''));
            if ($creditorId === '') {
                continue;
            }

            $connectedCreditorCounts[$creditorId] = (int) ($connectedCreditorCounts[$creditorId] ?? 0) + 1;
        }

        foreach ($rows as $index => $row) {
            $connection = $row['connection'] ?? null;
            if (! $connection instanceof GymPaymentConnection) {
                continue;
            }

            if ((string) $connection->status !== 'connected') {
                continue;
            }

            $creditorId = trim((string) ($connection->provider_creditor_id ?? ''));
            if ($creditorId === '' || (int) ($connectedCreditorCounts[$creditorId] ?? 0) <= 1) {
                continue;
            }

            $issues = is_array($row['issues'] ?? null) ? $row['issues'] : [];
            if (! in_array('Creditor linked to multiple gyms', $issues, true)) {
                $issues[] = 'Creditor linked to multiple gyms';
            }

            $row['issues'] = $issues;
            $row['status'] = 'attention';
            $rows[$index] = $row;
        }

        return collect($rows)
            ->sortBy(fn (array $row): string => mb_strtolower(trim((string) data_get($row, 'gym.name', ''))))
            ->values();
    }

    /**
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    protected function buildLocalGoCardlessConnectionRows(bool $refreshPartnerTokenState = false): Collection
    {
        if (! GymPaymentConnection::storageReady()) {
            return collect();
        }

        $connections = GymPaymentConnection::query()
            ->where('provider', 'gocardless')
            ->get()
            ->keyBy('gym_id');

        return Gym::query()
            ->with(['owners' => fn ($query) => $query->select('id', 'gym_id', 'name', 'email')])
            ->orderBy('name')
            ->get(['id', 'uuid', 'name', 'slug', 'settings', 'server_node_id', 'subscription_status', 'is_active'])
            ->map(function (Gym $gym) use ($connections, $refreshPartnerTokenState): ?array {
                $connection = $connections->get($gym->id);
                $partnerToken = $this->buildGoCardlessPartnerTokenState($connection, $refreshPartnerTokenState);

                if (! $connection) {
                    return null;
                }

                $issues = [];

                if ($connection->status !== 'connected') {
                    $issues[] = 'Connection not active';
                }

                if (trim((string) $connection->access_token) === '') {
                    $issues[] = 'Missing access token';
                }

                if (! $connection->provider_creditor_id) {
                    $issues[] = 'Missing creditor ID';
                }

                if (! $connection->provider_organisation_id) {
                    $issues[] = 'Missing organisation ID';
                }

                if ($connection->token_expires_at && $connection->token_expires_at->isPast()) {
                    $issues[] = 'Token expired';
                }

                if (! $connection->last_verified_at) {
                    $issues[] = 'Never verified';
                }

                if (($partnerToken['status'] ?? '') === 'inactive' && $connection->status === 'connected') {
                    $issues[] = 'Partner token inactive';
                }

                if (($partnerToken['status'] ?? '') === 'error') {
                    $issues[] = 'Partner token check failed';
                }

                $partnerOrganisationId = trim((string) ($partnerToken['organisation_id'] ?? ''));
                $localOrganisationId = trim((string) ($connection->provider_organisation_id ?? ''));

                if (
                    $partnerOrganisationId !== ''
                    && $localOrganisationId !== ''
                    && ! hash_equals($localOrganisationId, $partnerOrganisationId)
                ) {
                    $issues[] = 'Organisation mismatch with partner token';
                }

                $status = $issues === [] && $connection->status === 'connected'
                    ? 'healthy'
                    : 'attention';

                return [
                    'gym_uuid' => (string) $gym->uuid,
                    'gym' => $gym,
                    'owner' => $gym->owners->first(),
                    'connection' => $connection,
                    'legacy_token_present' => false,
                    'partner_token' => $partnerToken,
                    'issues' => $issues,
                    'status' => $status,
                    'source_node_uuid' => null,
                    'source_node_name' => null,
                    'source_node_url' => null,
                    'source' => 'local',
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    protected function fetchRemoteGoCardlessConnectionRows(bool $refreshPartnerTokenState = false): Collection
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return collect();
        }

        $nodes = ServerNode::query()
            ->where('is_admin_node', false)
            ->where('status', 'active')
            ->orderBy('name')
            ->get();

        if ($nodes->isEmpty()) {
            return collect();
        }

        $rows = [];

        // All nodes are asked at once and each is tried once, so a node that
        // hangs holds the page for one timeout and no longer.
        $responses = $this->serverConnector->getFromNodes(
            $nodes,
            '/api/internal/billing/gocardless/connections-summary',
            ['refresh_partner_token_state' => $refreshPartnerTokenState ? '1' : '0'],
            timeoutSeconds: 25,
            retryAttempts: 0,
        );

        foreach ($nodes as $node) {
            $response = $responses[$node->id];

            if ($response instanceof \Throwable) {
                $this->recordGoCardlessConnectionFetchError(
                    $node,
                    'Connection failed: '.mb_substr($response->getMessage(), 0, 240)
                );

                continue;
            }

            if (! $response->successful() || ! (bool) $response->json('success')) {
                $this->recordGoCardlessConnectionFetchError(
                    $node,
                    $this->extractGoCardlessConnectionFetchErrorMessage($response)
                );

                continue;
            }

            $payloadRows = $response->json('rows');
            if (! is_array($payloadRows)) {
                continue;
            }

            foreach ($payloadRows as $payloadRow) {
                if (! is_array($payloadRow)) {
                    continue;
                }

                $normalized = $this->normalizeRemoteGoCardlessConnectionRow($payloadRow, $node);
                if ($normalized !== null) {
                    $rows[] = $normalized;
                }
            }
        }

        return collect($rows);
    }

    protected function recordGoCardlessConnectionFetchError(ServerNode $node, string $message): void
    {
        $message = trim($message);
        if ($message === '') {
            $message = 'Unable to fetch GoCardless connection summary from this node.';
        }

        $this->goCardlessConnectionFetchErrors[] = [
            'node_uuid' => (string) $node->uuid,
            'node_name' => (string) $node->name,
            'node_url' => (string) $node->url,
            'message' => $message,
        ];
    }

    protected function extractGoCardlessConnectionFetchErrorMessage(\Illuminate\Http\Client\Response $response): string
    {
        $message = trim((string) (
            $response->json('message')
            ?? $response->json('error.message')
            ?? $response->json('errors.0.message')
            ?? ''
        ));

        if ($message !== '') {
            return $message;
        }

        $body = trim((string) $response->body());
        if ($body !== '') {
            return 'HTTP '.$response->status().': '.mb_substr($body, 0, 240);
        }

        return 'HTTP '.$response->status().': remote node returned an empty response.';
    }

    /**
     * @param  array<string, mixed>  $payloadRow
     * @return array<string, mixed>|null
     */
    protected function normalizeRemoteGoCardlessConnectionRow(array $payloadRow, ServerNode $node): ?array
    {
        $gymUuid = trim((string) ($payloadRow['gym_uuid'] ?? ''));
        if ($gymUuid === '') {
            return null;
        }

        $gym = Gym::query()
            ->with(['owners' => fn ($query) => $query->select('id', 'gym_id', 'name', 'email')])
            ->where('uuid', $gymUuid)
            ->first();

        if (! $gym) {
            $gym = new Gym;
            $gym->uuid = $gymUuid;
            $gym->name = trim((string) ($payloadRow['gym_name'] ?? 'Unknown gym'));
            $gym->slug = trim((string) ($payloadRow['gym_slug'] ?? ''));
            $gym->server_node_id = (int) $node->id;
        }

        $connection = $this->connectionModelFromSummaryPayload((array) ($payloadRow['connection'] ?? []));
        $owner = $gym->exists
            ? $gym->owners->first()
            : $this->ownerObjectFromSummaryPayload((array) ($payloadRow['owner'] ?? []));

        return [
            'gym_uuid' => $gymUuid,
            'gym' => $gym,
            'owner' => $owner,
            'connection' => $connection,
            'legacy_token_present' => (bool) ($payloadRow['legacy_token_present'] ?? false),
            'partner_token' => is_array($payloadRow['partner_token'] ?? null) ? $payloadRow['partner_token'] : [
                'status' => 'unknown',
                'label' => 'Unknown',
                'details' => 'No partner token state returned by host node.',
                'organisation_id' => null,
            ],
            'issues' => array_values(array_filter(
                array_map(static fn (mixed $issue): string => trim((string) $issue), (array) ($payloadRow['issues'] ?? [])),
                static fn (string $issue): bool => $issue !== ''
            )),
            'status' => in_array((string) ($payloadRow['status'] ?? ''), ['healthy', 'attention'], true)
                ? (string) $payloadRow['status']
                : 'attention',
            'source_node_id' => (int) $node->id,
            'source_node_uuid' => (string) $node->uuid,
            'source_node_name' => (string) $node->name,
            'source_node_url' => (string) $node->url,
            'source' => 'remote',
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function connectionModelFromSummaryPayload(array $payload): ?GymPaymentConnection
    {
        if ($payload === []) {
            return null;
        }

        $connection = new GymPaymentConnection;
        $connection->provider = trim((string) ($payload['provider'] ?? 'gocardless'));
        $connection->environment = trim((string) ($payload['environment'] ?? 'sandbox'));
        $connection->status = trim((string) ($payload['status'] ?? 'disconnected'));
        $connection->provider_account_id = trim((string) ($payload['provider_account_id'] ?? '')) ?: null;
        $connection->provider_organisation_id = trim((string) ($payload['provider_organisation_id'] ?? '')) ?: null;
        $connection->provider_creditor_id = trim((string) ($payload['provider_creditor_id'] ?? '')) ?: null;
        $connection->metadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];

        $tokenExpiresAt = trim((string) ($payload['token_expires_at'] ?? ''));
        $connectedAt = trim((string) ($payload['connected_at'] ?? ''));
        $lastVerifiedAt = trim((string) ($payload['last_verified_at'] ?? ''));

        $connection->token_expires_at = $tokenExpiresAt !== '' ? Carbon::parse($tokenExpiresAt) : null;
        $connection->connected_at = $connectedAt !== '' ? Carbon::parse($connectedAt) : null;
        $connection->last_verified_at = $lastVerifiedAt !== '' ? Carbon::parse($lastVerifiedAt) : null;

        return $connection;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function ownerObjectFromSummaryPayload(array $payload): ?object
    {
        $name = trim((string) ($payload['name'] ?? ''));
        $email = trim((string) ($payload['email'] ?? ''));

        if ($name === '' && $email === '') {
            return null;
        }

        return (object) [
            'name' => $name,
            'email' => $email,
        ];
    }

    /**
     * @return array{
     *     status: string,
     *     label: string,
     *     details: string,
     *     organisation_id: ?string
     * }
     */
    protected function buildGoCardlessPartnerTokenState(?GymPaymentConnection $connection, bool $refreshPartnerTokenState): array
    {
        if (! $connection) {
            return [
                'status' => 'not_available',
                'label' => 'N/A',
                'details' => 'No local OAuth connection record.',
                'organisation_id' => null,
            ];
        }

        if (trim((string) $connection->access_token) === '') {
            return [
                'status' => 'not_stored',
                'label' => 'Not stored',
                'details' => 'Access token is not stored locally for this row.',
                'organisation_id' => null,
            ];
        }

        if (! $refreshPartnerTokenState) {
            return [
                'status' => 'not_checked',
                'label' => 'Not checked',
                'details' => 'Click "Refresh partner token status" to query GoCardless.',
                'organisation_id' => null,
            ];
        }

        $inspection = $this->goCardlessPartnerService->inspectConnectionAccessToken($connection);
        $organisationId = trim((string) ($inspection['organisation_id'] ?? ''));
        $error = trim((string) ($inspection['error'] ?? ''));
        $active = $inspection['active'] ?? null;

        if ($error !== '') {
            return [
                'status' => 'error',
                'label' => 'Check failed',
                'details' => $error,
                'organisation_id' => null,
            ];
        }

        if ($active === true) {
            return [
                'status' => 'active',
                'label' => 'Active',
                'details' => $organisationId !== '' ? ('Organisation: '.$organisationId) : 'Token is active in GoCardless.',
                'organisation_id' => $organisationId !== '' ? $organisationId : null,
            ];
        }

        if ($active === false) {
            return [
                'status' => 'inactive',
                'label' => 'Inactive',
                'details' => 'Token is no longer active in GoCardless.',
                'organisation_id' => $organisationId !== '' ? $organisationId : null,
            ];
        }

        return [
            'status' => 'unknown',
            'label' => 'Unknown',
            'details' => 'GoCardless did not return a definitive token state.',
            'organisation_id' => $organisationId !== '' ? $organisationId : null,
        ];
    }
}
