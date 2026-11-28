<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\PushEmailPackageAllowancesJob;
use App\Models\AuditLog;
use App\Models\EmailLog;
use App\Models\EmailPackage;
use App\Models\EmailPackageAssignment;
use App\Models\Gym;
use App\Models\GymEmailUsageCounter;
use App\Models\Setting;
use App\Services\EmailPackageAllowanceSyncService;
use App\Services\GymEmailLimitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Software Admin → Email Packages.
 *
 * An email package is a priced monthly outbound-email allowance a gym can be
 * assigned. A current assignment replaces the gym's SaaS-package baseline
 * limit (GymPackage limits.monthly_email_limit) inside GymEmailLimitService,
 * which enforces the quota at send time and counts one outbound recipient
 * email once per message id into gym_email_usage_counters.
 *
 * Metrics on this page come from real records only:
 *  - Emails sent (30d): email_logs rows accepted for delivery (one per
 *    recipient, envelope rows excluded) in the rolling 30-day log window.
 *  - Month totals and utilization: gym_email_usage_counters — the same
 *    counter the limit service enforces against.
 *  - Monthly Package Revenue: an estimate summed from the prices of current
 *    paid assignments. There is no local settled-payments table for platform
 *    billing (Stripe is queried live elsewhere), so this page never claims
 *    settled revenue.
 */
class AdminEmailPackageController extends Controller
{
    use ReadsScalarQueryInput;

    /** Above this many gyms on other servers, their allowances go through the queue. */
    private const INLINE_ALLOWANCE_PUSH_LIMIT = 10;

    /**
     * Audit events recorded by this page, with display metadata for the
     * Recent Activity card.
     *
     * @var array<string, array{title: string, tone: string}>
     */
    public const EMAIL_PACKAGE_EVENTS = [
        'system.email_package_created' => ['title' => 'Package created', 'tone' => 'green'],
        'system.email_package_updated' => ['title' => 'Package updated', 'tone' => 'blue'],
        'system.email_package_status_changed' => ['title' => 'Package status changed', 'tone' => 'amber'],
        'system.email_package_default_changed' => ['title' => 'Default package changed', 'tone' => 'blue'],
        'system.email_package_duplicated' => ['title' => 'Package duplicated', 'tone' => 'blue'],
        'system.email_package_deleted' => ['title' => 'Draft package deleted', 'tone' => 'red'],
        'system.email_package_assigned' => ['title' => 'Package assigned to gym', 'tone' => 'green'],
        'system.email_package_assignment_cancelled' => ['title' => 'Assignment cancelled', 'tone' => 'amber'],
        'system.email_package_trial_expired' => ['title' => 'Trial assignment expired', 'tone' => 'amber'],
        'system.email_packages_exported' => ['title' => 'Packages exported', 'tone' => 'blue'],
        'system.email_package_test_sent' => ['title' => 'Test email sent', 'tone' => 'blue'],
    ];

    private const SORTABLE = [
        'name' => 'name',
        'limit' => 'monthly_email_limit',
        'price' => 'price',
        'status' => 'status',
        'created' => 'created_at',
    ];

    protected function authorizeAdmin(Request $request): void
    {
        if (! $request->user()->isSoftwareAdmin()) {
            abort(403, 'Unauthorized access.');
        }
    }

    // ------------------------------------------------------------------
    // Page + read endpoints
    // ------------------------------------------------------------------

    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        $emailPackagesPayload = array_merge($this->freshState(), [
            'list' => $this->listPayload($request),
            'chart' => $this->chartPayload('30d'),
            'meta' => [
                'title' => 'Email Packages',
                'subtitle' => 'Create, manage and monitor email packages used across the platform',
                'generatedAt' => now()->toIso8601String(),
                'currentPeriod' => now()->format('F Y'),
            ],
            'currentUserEmail' => $request->user()->email,
            'routes' => [
                'data' => route('admin.email-packages.data', absolute: false),
                'state' => route('admin.email-packages.state', absolute: false),
                'chart' => route('admin.email-packages.chart', absolute: false),
                'store' => route('admin.email-packages.store', absolute: false),
                'update' => route('admin.email-packages.update', ['package' => '__ID__'], absolute: false),
                'destroy' => route('admin.email-packages.destroy', ['package' => '__ID__'], absolute: false),
                'duplicate' => route('admin.email-packages.duplicate', ['package' => '__ID__'], absolute: false),
                'status' => route('admin.email-packages.status', ['package' => '__ID__'], absolute: false),
                'default' => route('admin.email-packages.default', ['package' => '__ID__'], absolute: false),
                'assignments' => route('admin.email-packages.assignments', ['package' => '__ID__'], absolute: false),
                'assign' => route('admin.email-packages.assign', ['package' => '__ID__'], absolute: false),
                'cancelAssignment' => route('admin.email-packages.assignments.cancel', ['assignment' => '__ID__'], absolute: false),
                'gymSearch' => route('admin.email-packages.gym-search', absolute: false),
                'export' => route('admin.email-packages.export', absolute: false),
                'testEmail' => route('admin.email-packages.test-email', absolute: false),
                'emailHistory' => route('admin.mail-history.index', absolute: false),
                'emailSettings' => route('admin.settings.index', ['tab' => 'email'], absolute: false),
            ],
        ]);

        return view('admin.email-packages.index', compact('emailPackagesPayload'));
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json(['list' => $this->listPayload($request)]);
    }

    public function state(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json($this->freshState());
    }

    public function chart(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $range = $this->scalarInput($request, 'range', '30d');
        if (! in_array($range, ['7d', '30d', '6m'], true)) {
            $range = '30d';
        }

        return response()->json(['chart' => $this->chartPayload($range)]);
    }

    // ------------------------------------------------------------------
    // Package CRUD
    // ------------------------------------------------------------------

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $this->validatePackage($request);

        $package = null;
        DB::transaction(function () use ($request, $validated, &$package): void {
            $package = EmailPackage::query()->create(array_merge($validated, [
                'created_by_user_id' => $request->user()->id,
            ]));

            $this->applyDefaultFlag($package, (bool) ($validated['is_default'] ?? false));
        });

        $this->recordEvent($request, 'system.email_package_created', [
            'package' => $package->name,
            'slug' => $package->slug,
            'limit' => $package->monthly_email_limit,
            'price' => (string) $package->price,
        ]);

        return response()->json([
            'message' => "\"{$package->name}\" created.",
            'package' => $this->formatRow($package->fresh(), $this->assignmentAggregates()),
        ]);
    }

    public function update(Request $request, EmailPackage $package): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $this->validatePackage($request, $package);

        $before = $package->only(['name', 'slug', 'monthly_email_limit', 'price', 'currency', 'billing_period', 'status', 'trial_days']);

        DB::transaction(function () use ($package, $validated): void {
            $package->fill($validated)->save();
            $this->applyDefaultFlag($package, (bool) ($validated['is_default'] ?? false));
        });

        $this->recordEvent($request, 'system.email_package_updated', [
            'package' => $package->name,
            'before' => $before,
            'after' => $package->only(array_keys($before)),
        ]);

        // Gyms on client nodes hold a copy of their package's limit and status.
        $allowanceChanged = (string) $before['status'] !== (string) $package->status
            || $before['monthly_email_limit'] !== $package->monthly_email_limit
            || (string) $before['name'] !== (string) $package->name;
        $syncNote = $allowanceChanged ? $this->pushAllowanceToHostingNodes($this->currentlyAssignedGyms($package)) : '';

        return response()->json([
            'message' => "\"{$package->name}\" updated.".$syncNote,
            'package' => $this->formatRow($package->fresh(), $this->assignmentAggregates()),
        ]);
    }

    public function destroy(Request $request, EmailPackage $package): JsonResponse
    {
        $this->authorizeAdmin($request);

        if ($package->status !== EmailPackage::STATUS_DRAFT) {
            return response()->json([
                'message' => 'Only draft packages can be deleted. Archive this package instead.',
            ], 422);
        }

        if ($package->assignments()->exists()) {
            return response()->json([
                'message' => 'This package still has gym assignments and cannot be deleted.',
            ], 422);
        }

        $typed = trim($this->scalarInput($request, 'confirm_name'));
        if ($typed !== $package->name) {
            return response()->json([
                'message' => 'Type the package name exactly to confirm deletion.',
                'errors' => ['confirm_name' => ['Type the package name exactly to confirm deletion.']],
            ], 422);
        }

        $name = $package->name;
        $package->delete();

        $this->recordEvent($request, 'system.email_package_deleted', ['package' => $name]);

        return response()->json(['message' => "Draft \"{$name}\" deleted."]);
    }

    public function duplicate(Request $request, EmailPackage $package): JsonResponse
    {
        $this->authorizeAdmin($request);

        $copy = $package->replicate([
            'is_default',
            'created_by_user_id',
        ]);
        $copy->name = $this->uniqueName($package->name);
        $copy->slug = $this->uniqueSlug($package->slug);
        $copy->status = EmailPackage::STATUS_DRAFT;
        $copy->is_default = false;
        $copy->stripe_price_id = null;
        $copy->created_by_user_id = $request->user()->id;
        $copy->save();

        $this->recordEvent($request, 'system.email_package_duplicated', [
            'source' => $package->name,
            'copy' => $copy->name,
        ]);

        return response()->json([
            'message' => "\"{$package->name}\" duplicated as a draft.",
            'package' => $this->formatRow($copy, $this->assignmentAggregates()),
        ]);
    }

    public function updateStatus(Request $request, EmailPackage $package): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'action' => ['required', Rule::in(['activate', 'deactivate', 'archive', 'legacy'])],
        ]);

        $target = match ($validated['action']) {
            'activate' => EmailPackage::STATUS_ACTIVE,
            'deactivate' => EmailPackage::STATUS_INACTIVE,
            'archive' => EmailPackage::STATUS_ARCHIVED,
            'legacy' => EmailPackage::STATUS_LEGACY,
        };

        if ($package->status === $target) {
            return response()->json(['message' => 'The package is already in that state.'], 422);
        }

        $affected = $package->currentAssignments()->count();
        $previous = $package->status;

        DB::transaction(function () use ($package, $target): void {
            $package->status = $target;
            if ($target !== EmailPackage::STATUS_ACTIVE) {
                $package->is_default = false;
            }
            $package->save();
        });

        $this->recordEvent($request, 'system.email_package_status_changed', [
            'package' => $package->name,
            'from' => $previous,
            'to' => $target,
            'current_assignments' => $affected,
        ]);

        $note = $affected > 0 && ! $package->isEnforceable()
            ? " {$affected} assigned gym(s) fall back to their SaaS-package email limit."
            : '';
        $note .= $affected > 0 ? $this->pushAllowanceToHostingNodes($this->currentlyAssignedGyms($package)) : '';

        return response()->json([
            'message' => "\"{$package->name}\" is now {$target}.{$note}",
            'package' => $this->formatRow($package->fresh(), $this->assignmentAggregates()),
        ]);
    }

    public function makeDefault(Request $request, EmailPackage $package): JsonResponse
    {
        $this->authorizeAdmin($request);

        if ($package->status !== EmailPackage::STATUS_ACTIVE) {
            return response()->json(['message' => 'Only an active package can be the default.'], 422);
        }

        DB::transaction(function () use ($package): void {
            $this->applyDefaultFlag($package, true);
        });

        $this->recordEvent($request, 'system.email_package_default_changed', ['package' => $package->name]);

        return response()->json([
            'message' => "\"{$package->name}\" is now the default package.",
            'package' => $this->formatRow($package->fresh(), $this->assignmentAggregates()),
        ]);
    }

    // ------------------------------------------------------------------
    // Assignments
    // ------------------------------------------------------------------

    public function assignments(Request $request, EmailPackage $package): JsonResponse
    {
        $this->authorizeAdmin($request);

        $usage = $this->currentMonthUsageByGym();

        $rows = $package->assignments()
            ->with('gym:id,name,subscription_status')
            ->orderByDesc('assigned_at')
            ->limit(200)
            ->get()
            ->map(fn (EmailPackageAssignment $assignment): array => [
                'id' => $assignment->id,
                'gymId' => $assignment->gym_id,
                'gymName' => $assignment->gym?->name ?? "Gym #{$assignment->gym_id}",
                'gymSubscription' => $assignment->gym?->subscription_status,
                'status' => $assignment->status,
                'current' => $assignment->isCurrent(),
                'assignedAt' => $assignment->assigned_at?->toIso8601String(),
                'trialEndsAt' => $assignment->trial_ends_at?->toIso8601String(),
                'cancelledAt' => $assignment->cancelled_at?->toIso8601String(),
                'usedThisMonth' => (int) ($usage[$assignment->gym_id] ?? 0),
                'limit' => $package->monthly_email_limit,
            ])
            ->values();

        return response()->json(['assignments' => $rows]);
    }

    public function assign(Request $request, EmailPackage $package): JsonResponse
    {
        $this->authorizeAdmin($request);

        if (! $package->isAssignable()) {
            return response()->json(['message' => 'Only active or trial packages can be assigned.'], 422);
        }

        $validated = $request->validate([
            'gym_id' => ['required', 'integer', Rule::exists('gyms', 'id')],
        ]);

        $asTrial = $package->status === EmailPackage::STATUS_TRIAL;
        if ($asTrial && ! $package->trial_days) {
            return response()->json(['message' => 'This trial package has no trial length configured.'], 422);
        }

        $gym = Gym::query()->findOrFail((int) $validated['gym_id']);

        $assignment = null;
        DB::transaction(function () use ($request, $package, $gym, $asTrial, &$assignment): void {
            $assignment = EmailPackageAssignment::query()->lockForUpdate()->firstOrNew(['gym_id' => $gym->id]);

            // A gym gets one trial of a given trial package. Re-assigning the
            // same trial package after cancellation or expiry is rejected.
            if ($asTrial
                && $assignment->exists
                && (int) $assignment->email_package_id === (int) $package->id
                && ! $assignment->isCurrent()) {
                abort(response()->json([
                    'message' => "\"{$gym->name}\" has already used a trial of this package.",
                ], 422));
            }

            $assignment->fill([
                'email_package_id' => $package->id,
                'status' => $asTrial ? EmailPackageAssignment::STATUS_TRIAL : EmailPackageAssignment::STATUS_ACTIVE,
                'trial_ends_at' => $asTrial ? now()->addDays((int) $package->trial_days) : null,
                'assigned_at' => now(),
                'cancelled_at' => null,
                'assigned_by_user_id' => $request->user()->id,
            ])->save();
        });

        $this->recordEvent($request, 'system.email_package_assigned', [
            'package' => $package->name,
            'gym' => $gym->name,
            'gym_id' => $gym->id,
            'status' => $assignment->status,
            'trial_ends_at' => $assignment->trial_ends_at?->toIso8601String(),
        ], $gym->id);

        return response()->json([
            'message' => "\"{$package->name}\" assigned to {$gym->name}.".$this->pushAllowanceToHostingNodes([$gym]),
        ]);
    }

    public function cancelAssignment(Request $request, EmailPackageAssignment $assignment): JsonResponse
    {
        $this->authorizeAdmin($request);

        if ($assignment->status === EmailPackageAssignment::STATUS_CANCELLED) {
            return response()->json(['message' => 'This assignment is already cancelled.'], 422);
        }

        $assignment->forceFill([
            'status' => EmailPackageAssignment::STATUS_CANCELLED,
            'cancelled_at' => now(),
        ])->save();

        $gymName = $assignment->gym?->name ?? "Gym #{$assignment->gym_id}";
        $packageName = $assignment->emailPackage?->name ?? 'Email package';

        $this->recordEvent($request, 'system.email_package_assignment_cancelled', [
            'package' => $packageName,
            'gym' => $gymName,
            'gym_id' => $assignment->gym_id,
        ], $assignment->gym_id);

        $gym = $assignment->gym;

        return response()->json([
            'message' => "Assignment for {$gymName} cancelled. The gym falls back to its SaaS-package email limit."
                .($gym instanceof Gym ? $this->pushAllowanceToHostingNodes([$gym]) : ''),
        ]);
    }

    /**
     * Gyms whose assignment to this package is current.
     *
     * @return \Illuminate\Support\Collection<int, Gym>
     */
    private function currentlyAssignedGyms(EmailPackage $package)
    {
        return $package->currentAssignments()
            ->with('gym.serverNode')
            ->get()
            ->map(fn (EmailPackageAssignment $assignment): ?Gym => $assignment->gym)
            ->filter()
            ->values();
    }

    /**
     * Send each gym's allowance to the node that hosts it. The gym sends its
     * mail from there and the limit is enforced there, so an assignment kept
     * only on this node did nothing for it. Returns a note for the admin when
     * a node did not get it, or an empty string.
     *
     * @param  iterable<int, Gym>  $gyms
     */
    private function pushAllowanceToHostingNodes(iterable $gyms): string
    {
        $allowances = app(EmailPackageAllowanceSyncService::class);

        $remote = [];
        foreach ($gyms as $gym) {
            if ($allowances->hostingClientNode($gym) !== null) {
                $remote[] = $gym;
            }
        }

        if ($remote === []) {
            return '';
        }

        // Many gyms: one call per node would hold up this request, so the
        // queue sends them.
        if (count($remote) > self::INLINE_ALLOWANCE_PUSH_LIMIT) {
            PushEmailPackageAllowancesJob::dispatch(array_map(static fn (Gym $gym): int => (int) $gym->id, $remote));

            return ' '.count($remote).' of these gyms send email from their own server. The change is being sent to those servers now.';
        }

        $queued = [];
        $missed = [];
        foreach ($remote as $gym) {
            $result = $allowances->pushForGym($gym);
            $label = "{$gym->name} (".($result['node'] ?? $gym->serverNode?->name ?? 'its server').')';

            if ($result['status'] === EmailPackageAllowanceSyncService::STATUS_QUEUED) {
                $queued[] = $label;
            } elseif ($result['status'] === EmailPackageAllowanceSyncService::STATUS_FAILED) {
                $missed[] = $label;
            }
        }

        $note = '';
        if ($queued !== []) {
            $note .= ' The server that sends email for '.implode(', ', $queued)
                .' did not take the change yet, so the old email limit still applies there. It is sent again automatically.';
        }

        if ($missed !== []) {
            $note .= ' This has not reached the server that sends email for '.implode(', ', $missed)
                .', so the old email limit still applies there. Saving the gym on its edit page sends it again.';
        }

        return $note;
    }

    public function gymSearch(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $term = trim($this->scalarInput($request, 'q', ''));

        $assignments = EmailPackageAssignment::query()
            ->with('emailPackage:id,name')
            ->get(['id', 'gym_id', 'email_package_id', 'status', 'trial_ends_at'])
            ->keyBy('gym_id');

        $gyms = Gym::query()
            ->select(['id', 'name', 'subscription_status'])
            ->when($term !== '', fn ($query) => $query->where('name', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%'))
            ->orderBy('name')
            ->limit(12)
            ->get()
            ->map(function (Gym $gym) use ($assignments): array {
                $assignment = $assignments->get($gym->id);

                return [
                    'id' => $gym->id,
                    'name' => $gym->name,
                    'subscription' => $gym->subscription_status,
                    'currentPackage' => $assignment && $assignment->isCurrent() ? $assignment->emailPackage?->name : null,
                ];
            })
            ->values();

        return response()->json(['gyms' => $gyms]);
    }

    // ------------------------------------------------------------------
    // Export + test email
    // ------------------------------------------------------------------

    public function export(Request $request): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $aggregates = $this->assignmentAggregates();
        $filename = 'email-packages-'.now()->format('Y-m-d-His').'.csv';

        $this->recordEvent($request, 'system.email_packages_exported', [
            'count' => EmailPackage::query()->count(),
        ]);

        $response = response()->streamDownload(function () use ($aggregates): void {
            $output = fopen('php://output', 'w');

            fputcsv($output, [
                'Slug', 'Package', 'Monthly email limit', 'Price', 'Currency', 'Billing',
                'Status', 'Default', 'Trial days', 'Assigned gyms', 'Used this month', 'Created',
            ]);

            EmailPackage::query()
                ->orderBy('display_order')
                ->orderBy('name')
                ->chunk(200, function ($packages) use ($output, $aggregates): void {
                    foreach ($packages as $package) {
                        $row = $this->formatRow($package, $aggregates);

                        fputcsv($output, [
                            $package->slug,
                            $package->name,
                            $package->monthly_email_limit ?? 'Unlimited',
                            number_format((float) $package->price, 2, '.', ''),
                            $package->currency,
                            $package->billing_period,
                            $package->status,
                            $package->is_default ? 'yes' : 'no',
                            $package->trial_days ?? '',
                            $row['assignedGyms'],
                            $row['usedThisMonth'],
                            $package->created_at?->toDateString(),
                        ]);
                    }
                });

            fclose($output);
        }, $filename, ['Content-Type' => 'text/csv']);

        return $response;
    }

    public function testEmail(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $user = $request->user();
        $mailer = (string) Setting::get('mail.platform_mailer', config('mail.default'));

        try {
            Mail::raw(
                "This is a test email from the Gyms Software Email Packages page.\n\n"
                ."Triggered by: {$user->email}\n"
                .'Sent at: '.now()->toDayDateTimeString()."\n\n"
                .'No gym quota was consumed by this message.',
                function ($message) use ($user): void {
                    $message->to($user->email, $user->name ?? $user->email)
                        ->subject('[Test] Gyms Software platform email test');
                }
            );
        } catch (\Throwable $exception) {
            return response()->json([
                'message' => 'Test email failed: '.$exception->getMessage(),
            ], 422);
        }

        $this->recordEvent($request, 'system.email_package_test_sent', [
            'recipient' => $user->email,
            'mailer' => $mailer,
        ]);

        $captured = in_array($mailer, ['log', 'array'], true);

        return response()->json([
            'message' => $captured
                ? "Test email captured by the \"{$mailer}\" mailer (not delivered)."
                : "Test email sent to {$user->email}.",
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
            'metrics' => $this->metricsPayload(),
            'topPackages' => $this->topPackagesPayload(),
            'providers' => $this->providersPayload(),
            'activity' => $this->activityPayload(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listPayload(Request $request): array
    {
        $perPage = (int) $request->input('per_page', 10);
        if (! in_array($perPage, [10, 25, 50, 100], true)) {
            $perPage = 10;
        }

        $status = $this->scalarInput($request, 'status', '');
        $search = trim($this->scalarInput($request, 'search', ''));
        $quota = $this->scalarInput($request, 'quota', '');
        $billing = $this->scalarInput($request, 'billing', '');
        $assigned = $this->scalarInput($request, 'assigned', '');
        $sort = $this->scalarInput($request, 'sort', 'order');
        $direction = strtolower($this->scalarInput($request, 'direction', 'asc')) === 'desc' ? 'desc' : 'asc';

        $aggregates = $this->assignmentAggregates();

        $query = EmailPackage::query();

        if (in_array($status, EmailPackage::STATUSES, true)) {
            $query->where('status', $status);
        }

        if ($search !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
            $query->where(function ($inner) use ($like): void {
                $inner->where('name', 'like', $like)
                    ->orWhere('slug', 'like', $like)
                    ->orWhere('description', 'like', $like);
            });
        }

        if ($quota === 'finite') {
            $query->whereNotNull('monthly_email_limit');
        } elseif ($quota === 'unlimited') {
            $query->whereNull('monthly_email_limit');
        }

        if (in_array($billing, ['monthly', 'yearly'], true)) {
            $query->where('billing_period', $billing);
        }

        if ($assigned === 'yes') {
            $query->whereHas('assignments', fn ($inner) => $inner->current());
        } elseif ($assigned === 'no') {
            $query->whereDoesntHave('assignments', fn ($inner) => $inner->current());
        }

        if ($sort === 'order' || ! isset(self::SORTABLE[$sort])) {
            $query->orderBy('display_order')->orderBy('name');
        } else {
            $query->orderBy(self::SORTABLE[$sort], $direction)->orderBy('name');
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', max(1, (int) $request->input('page', 1)));

        $statusCounts = EmailPackage::query()
            ->select('status', DB::raw('count(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn ($count): int => (int) $count);

        return [
            'rows' => collect($paginator->items())
                ->map(fn (EmailPackage $package): array => $this->formatRow($package, $aggregates))
                ->values()
                ->all(),
            'pagination' => [
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
                'total' => $paginator->total(),
                'perPage' => $paginator->perPage(),
                'currentPage' => $paginator->currentPage(),
                'lastPage' => $paginator->lastPage(),
            ],
            'statusCounts' => array_merge(
                ['all' => $statusCounts->sum()],
                $statusCounts->all()
            ),
            'filters' => [
                'status' => $status,
                'search' => $search,
                'quota' => $quota,
                'billing' => $billing,
                'assigned' => $assigned,
                'sort' => $sort,
                'direction' => $direction,
                'perPage' => $perPage,
            ],
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, array{current:int, total:int, used:int}>  $aggregates
     * @return array<string, mixed>
     */
    private function formatRow(EmailPackage $package, $aggregates): array
    {
        $aggregate = $aggregates->get($package->id, ['current' => 0, 'total' => 0, 'used' => 0]);
        $used = (int) $aggregate['used'];
        $limit = $package->monthly_email_limit;
        $allocated = $limit !== null ? $limit * max(1, (int) $aggregate['current']) : null;

        return [
            'id' => $package->id,
            'slug' => $package->slug,
            'name' => $package->name,
            'description' => $package->description,
            'monthlyEmailLimit' => $limit,
            'unlimited' => $limit === null,
            'price' => (string) $package->price,
            'currency' => $package->currency,
            'billingPeriod' => $package->billing_period,
            'stripePriceId' => $package->stripe_price_id,
            'status' => $package->status,
            'isDefault' => (bool) $package->is_default,
            'trialDays' => $package->trial_days,
            'displayOrder' => (int) $package->display_order,
            'assignedGyms' => (int) $aggregate['current'],
            'everAssigned' => (int) $aggregate['total'],
            'usedThisMonth' => $used,
            'utilization' => $allocated !== null && $allocated > 0 && (int) $aggregate['current'] > 0
                ? round(min(100, ($used / $allocated) * 100), 1)
                : null,
            'deletable' => $package->status === EmailPackage::STATUS_DRAFT && (int) $aggregate['total'] === 0,
            'createdAt' => $package->created_at?->toIso8601String(),
            'updatedAt' => $package->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Per-package assignment + current-month usage aggregates:
     * current assignment count, all-time assignment rows, and the summed
     * current-month counter for currently assigned gyms.
     *
     * @return \Illuminate\Support\Collection<int, array{current:int, total:int, used:int}>
     */
    private function assignmentAggregates()
    {
        $totals = EmailPackageAssignment::query()
            ->select('email_package_id', DB::raw('count(*) as aggregate'))
            ->groupBy('email_package_id')
            ->pluck('aggregate', 'email_package_id');

        $current = EmailPackageAssignment::query()
            ->current()
            ->select('email_package_id', DB::raw('count(*) as aggregate'))
            ->groupBy('email_package_id')
            ->pluck('aggregate', 'email_package_id');

        $used = EmailPackageAssignment::query()
            ->current()
            ->join('gym_email_usage_counters', function ($join): void {
                $join->on('gym_email_usage_counters.gym_id', '=', 'email_package_assignments.gym_id')
                    ->where('gym_email_usage_counters.period_start', now()->startOfMonth()->toDateString());
            })
            ->select('email_package_assignments.email_package_id', DB::raw('sum(gym_email_usage_counters.total_sent) as aggregate'))
            ->groupBy('email_package_assignments.email_package_id')
            ->pluck('aggregate', 'email_package_assignments.email_package_id');

        return collect($totals->keys())
            ->merge($current->keys())
            ->merge($used->keys())
            ->unique()
            ->mapWithKeys(fn ($packageId) => [(int) $packageId => [
                'current' => (int) ($current[$packageId] ?? 0),
                'total' => (int) ($totals[$packageId] ?? 0),
                'used' => (int) ($used[$packageId] ?? 0),
            ]]);
    }

    /**
     * @return array<int, int>
     */
    private function currentMonthUsageByGym(): array
    {
        return GymEmailUsageCounter::query()
            ->where('period_start', now()->startOfMonth()->toDateString())
            ->pluck('total_sent', 'gym_id')
            ->map(fn ($sent): int => (int) $sent)
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function metricsPayload(): array
    {
        $statusCounts = EmailPackage::query()
            ->select('status', DB::raw('count(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn ($count): int => (int) $count);

        // Emails sent (30d): one email_logs row per outbound recipient that
        // the mailer accepted (pending and failed rows excluded; envelope
        // duplicates excluded). The log table itself is a rolling 30-day
        // window, so no previous-30d comparison exists — the trend line uses
        // the monthly counters instead.
        $sent30d = EmailLog::query()
            ->where('created_at', '>=', now()->subDays(30))
            ->whereNotIn('status', ['pending', 'failed'])
            ->where(function ($query): void {
                $query->whereNull('recipient_type')->orWhere('recipient_type', '!=', 'envelope');
            })
            ->count();

        $thisMonth = (int) GymEmailUsageCounter::query()
            ->where('period_start', now()->startOfMonth()->toDateString())
            ->sum('total_sent');

        $lastMonth = (int) GymEmailUsageCounter::query()
            ->where('period_start', now()->subMonthNoOverflow()->startOfMonth()->toDateString())
            ->sum('total_sent');

        $currentAssignments = EmailPackageAssignment::query()->current()->count();
        $assigned30d = EmailPackageAssignment::query()
            ->current()
            ->where('assigned_at', '>=', now()->subDays(30))
            ->count();

        // Utilization: current-month usage of gyms on finite packages versus
        // the allowance those packages grant them. Unlimited packages have no
        // finite denominator and are excluded.
        $finite = EmailPackageAssignment::query()
            ->current()
            ->join('email_packages', 'email_packages.id', '=', 'email_package_assignments.email_package_id')
            ->whereIn('email_packages.status', EmailPackage::ENFORCEABLE_STATUSES)
            ->whereNotNull('email_packages.monthly_email_limit')
            ->leftJoin('gym_email_usage_counters', function ($join): void {
                $join->on('gym_email_usage_counters.gym_id', '=', 'email_package_assignments.gym_id')
                    ->where('gym_email_usage_counters.period_start', now()->startOfMonth()->toDateString());
            })
            ->selectRaw('sum(email_packages.monthly_email_limit) as allocated, sum(coalesce(gym_email_usage_counters.total_sent, 0)) as used')
            ->first();

        $allocated = (int) ($finite->allocated ?? 0);
        $utilization = $allocated > 0 ? round(((int) $finite->used / $allocated) * 100, 1) : null;

        // Monthly Package Revenue: estimated recurring revenue from current
        // paid (non-trial) assignments. Not settled billing data — there is
        // no local settled-payments table for platform subscriptions.
        $revenueRows = EmailPackageAssignment::query()
            ->current()
            ->where('email_package_assignments.status', EmailPackageAssignment::STATUS_ACTIVE)
            ->join('email_packages', 'email_packages.id', '=', 'email_package_assignments.email_package_id')
            ->select(['email_packages.price', 'email_packages.currency', 'email_packages.billing_period'])
            ->get();

        $revenueByCurrency = [];
        foreach ($revenueRows as $row) {
            $monthly = $row->billing_period === 'yearly' ? ((float) $row->price) / 12 : (float) $row->price;
            $revenueByCurrency[$row->currency] = ($revenueByCurrency[$row->currency] ?? 0) + $monthly;
        }
        arsort($revenueByCurrency);
        $primaryCurrency = array_key_first($revenueByCurrency) ?? 'GBP';

        return [
            'packages' => [
                'total' => $statusCounts->sum(),
                'active' => $statusCounts->get(EmailPackage::STATUS_ACTIVE, 0),
                'trial' => $statusCounts->get(EmailPackage::STATUS_TRIAL, 0),
                'inactive' => $statusCounts->get(EmailPackage::STATUS_INACTIVE, 0)
                    + $statusCounts->get(EmailPackage::STATUS_LEGACY, 0)
                    + $statusCounts->get(EmailPackage::STATUS_ARCHIVED, 0),
                'draft' => $statusCounts->get(EmailPackage::STATUS_DRAFT, 0),
            ],
            'emails' => [
                'sent30d' => $sent30d,
                'thisMonth' => $thisMonth,
                'lastMonth' => $lastMonth,
            ],
            'assignedGyms' => [
                'current' => $currentAssignments,
                'newLast30d' => $assigned30d,
            ],
            'utilization' => [
                'percent' => $utilization,
                'allocated' => $allocated,
                'used' => (int) ($finite->used ?? 0),
            ],
            'revenue' => [
                'monthlyEstimate' => round($revenueByCurrency[$primaryCurrency] ?? 0, 2),
                'currency' => $primaryCurrency,
                'otherCurrencies' => max(0, count($revenueByCurrency) - 1),
                'payingAssignments' => $revenueRows->count(),
            ],
        ];
    }

    /**
     * Top packages by current-month send volume of their assigned gyms.
     * Finite packages report utilization; unlimited packages report their
     * share of the month's total volume instead of a fake percentage.
     *
     * @return array<int, array<string, mixed>>
     */
    private function topPackagesPayload(): array
    {
        $aggregates = $this->assignmentAggregates();
        $packages = EmailPackage::query()
            ->whereIn('status', EmailPackage::ENFORCEABLE_STATUSES)
            ->get()
            ->filter(fn (EmailPackage $package): bool => ($aggregates->get($package->id)['current'] ?? 0) > 0);

        $totalUsed = max(1, $packages->sum(fn (EmailPackage $package): int => (int) ($aggregates->get($package->id)['used'] ?? 0)));

        return $packages
            ->map(function (EmailPackage $package) use ($aggregates, $totalUsed): array {
                $aggregate = $aggregates->get($package->id);
                $used = (int) $aggregate['used'];
                $allocated = $package->monthly_email_limit !== null
                    ? $package->monthly_email_limit * max(1, (int) $aggregate['current'])
                    : null;

                return [
                    'id' => $package->id,
                    'name' => $package->name,
                    'usedThisMonth' => $used,
                    'assignedGyms' => (int) $aggregate['current'],
                    'unlimited' => $allocated === null,
                    'percent' => $allocated !== null && $allocated > 0
                        ? round(min(100, ($used / $allocated) * 100), 1)
                        : round(($used / $totalUsed) * 100, 1),
                    'percentKind' => $allocated !== null ? 'utilization' : 'share',
                ];
            })
            ->sortByDesc('usedThisMonth')
            ->take(4)
            ->values()
            ->all();
    }

    /**
     * Configured mail providers. Every package sends through the single
     * platform mailer — packages do not carry their own provider or
     * credentials; those stay in the Email settings tab.
     *
     * @return array<string, mixed>
     */
    private function providersPayload(): array
    {
        $labels = [
            'mailcow' => 'Mailcow SMTP',
            'smtp' => 'Server SMTP (.env)',
            'sendmail' => 'Sendmail',
            'postmark' => 'Postmark API',
            'resend' => 'Resend API',
            'log' => 'Log only (testing)',
            'array' => 'In-memory (testing)',
        ];

        $activeMailer = (string) Setting::get('mail.platform_mailer', config('mail.default'));

        $rows = [];
        foreach ($labels as $mailer => $label) {
            $config = (array) config("mail.mailers.{$mailer}");
            if ($config === [] && ! in_array($mailer, ['log', 'array'], true)) {
                continue;
            }

            $isActive = $mailer === $activeMailer;
            $transport = (string) ($config['transport'] ?? $mailer);

            if (in_array($mailer, ['log', 'array'], true)) {
                if (! $isActive) {
                    continue;
                }
                $status = 'test';
                $statusLabel = 'Captured, not delivered';
            } elseif ($transport === 'smtp' && trim((string) ($config['host'] ?? '')) === '') {
                $status = 'not_configured';
                $statusLabel = 'Not configured';
            } elseif ($mailer === 'postmark' && trim((string) config('services.postmark.token', '')) === '') {
                $status = 'not_configured';
                $statusLabel = 'Not configured';
            } elseif ($mailer === 'resend' && trim((string) config('services.resend.key', '')) === '') {
                $status = 'not_configured';
                $statusLabel = 'Not configured';
            } else {
                $status = $isActive ? 'active' : 'configured';
                $statusLabel = $isActive ? 'Active' : 'Configured';
            }

            $rows[] = [
                'id' => $mailer,
                'label' => $label,
                'active' => $isActive,
                'status' => $status,
                'statusLabel' => $isActive && $status !== 'test' ? 'Active' : $statusLabel,
            ];
        }

        usort($rows, fn (array $a, array $b): int => [$b['active'], $a['label']] <=> [$a['active'], $b['label']]);

        return [
            'activeMailer' => $activeMailer,
            'rows' => array_slice($rows, 0, 5),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function activityPayload(): array
    {
        return AuditLog::withoutGymScope()
            ->whereIn('event', array_keys(self::EMAIL_PACKAGE_EVENTS))
            ->latest()
            ->limit(5)
            ->get()
            ->map(function (AuditLog $log): array {
                $meta = self::EMAIL_PACKAGE_EVENTS[$log->event] ?? ['title' => ucfirst((string) $log->event), 'tone' => 'blue'];
                $values = is_array($log->new_values) ? $log->new_values : [];

                $context = collect([
                    $values['package'] ?? null,
                    $values['gym'] ?? null,
                    isset($values['from'], $values['to']) ? "{$values['from']} → {$values['to']}" : null,
                    $values['recipient'] ?? null,
                ])->filter()->implode(' · ');

                return [
                    'id' => $log->id,
                    'event' => $log->event,
                    'title' => $meta['title'],
                    'tone' => $meta['tone'],
                    'context' => $context !== '' ? $context : null,
                    'actor' => $values['actor'] ?? null,
                    'at' => $log->created_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function chartPayload(string $range): array
    {
        if ($range === '6m') {
            // Monthly totals from the same counters the limit service
            // enforces against; email_logs only keeps a 30-day window.
            $start = now()->subMonthsNoOverflow(5)->startOfMonth();

            $sums = GymEmailUsageCounter::query()
                ->where('period_start', '>=', $start->toDateString())
                ->select('period_start', DB::raw('sum(total_sent) as aggregate'))
                ->groupBy('period_start')
                ->pluck('aggregate', 'period_start');

            $points = [];
            for ($cursor = $start->copy(); $cursor->lessThanOrEqualTo(now()->startOfMonth()); $cursor->addMonthNoOverflow()) {
                $key = $cursor->toDateString();
                $points[] = [
                    'label' => $cursor->format('M Y'),
                    'value' => (int) ($sums[$key] ?? 0),
                ];
            }

            return [
                'range' => $range,
                'unit' => 'month',
                'sourceLabel' => 'Monthly usage counters',
                'points' => $points,
                'total' => array_sum(array_column($points, 'value')),
            ];
        }

        $days = $range === '7d' ? 7 : 30;
        $start = now()->subDays($days - 1)->startOfDay();

        $counts = EmailLog::query()
            ->where('created_at', '>=', $start)
            ->whereNotIn('status', ['pending', 'failed'])
            ->where(function ($query): void {
                $query->whereNull('recipient_type')->orWhere('recipient_type', '!=', 'envelope');
            })
            ->selectRaw('date(created_at) as day, count(*) as aggregate')
            ->groupBy('day')
            ->pluck('aggregate', 'day');

        $points = [];
        for ($cursor = $start->copy(); $cursor->lessThanOrEqualTo(now()); $cursor->addDay()) {
            $key = $cursor->toDateString();
            $points[] = [
                'label' => $cursor->format('M j'),
                'value' => (int) ($counts[$key] ?? 0),
            ];
        }

        return [
            'range' => $range,
            'unit' => 'day',
            'sourceLabel' => 'Email history (one row per recipient)',
            'points' => $points,
            'total' => array_sum(array_column($points, 'value')),
        ];
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function validatePackage(Request $request, ?EmailPackage $package = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'slug' => [
                'required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9-]*$/',
                Rule::unique('email_packages', 'slug')->ignore($package?->id),
            ],
            'description' => ['nullable', 'string', 'max:255'],
            'quota_type' => ['required', Rule::in(['finite', 'unlimited'])],
            'monthly_email_limit' => ['nullable', 'integer', 'min:1', 'max:100000000', 'required_if:quota_type,finite'],
            'price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
            'billing_period' => ['required', Rule::in(['monthly', 'yearly'])],
            'status' => ['required', Rule::in([
                EmailPackage::STATUS_DRAFT,
                EmailPackage::STATUS_ACTIVE,
                EmailPackage::STATUS_TRIAL,
                EmailPackage::STATUS_INACTIVE,
            ])],
            'trial_days' => ['nullable', 'integer', 'min:1', 'max:365', 'required_if:status,trial'],
            'is_default' => ['sometimes', 'boolean'],
            'display_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'stripe_price_id' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9_\-]+$/'],
        ], [
            'monthly_email_limit.required_if' => 'Enter the monthly email allowance, or mark the package unlimited.',
            'trial_days.required_if' => 'Trial packages need a trial length in days.',
        ]);

        $validated['currency'] = strtoupper($validated['currency']);
        $validated['monthly_email_limit'] = $validated['quota_type'] === 'unlimited'
            ? null
            : (int) $validated['monthly_email_limit'];
        unset($validated['quota_type']);

        if ($validated['status'] !== EmailPackage::STATUS_TRIAL) {
            $validated['trial_days'] = $validated['trial_days'] ?? null;
        }

        return $validated;
    }

    private function applyDefaultFlag(EmailPackage $package, bool $isDefault): void
    {
        if ($isDefault && $package->status === EmailPackage::STATUS_ACTIVE) {
            EmailPackage::query()
                ->whereKeyNot($package->id)
                ->where('is_default', true)
                ->update(['is_default' => false]);
            $package->forceFill(['is_default' => true])->save();

            return;
        }

        if (! $isDefault && $package->is_default) {
            $package->forceFill(['is_default' => false])->save();
        }
    }

    private function uniqueSlug(string $base): string
    {
        $candidate = Str::limit($base, 55, '').'-copy';
        $suffix = 1;

        while (EmailPackage::query()->where('slug', $candidate)->exists()) {
            $suffix++;
            $candidate = Str::limit($base, 50, '')."-copy-{$suffix}";
        }

        return $candidate;
    }

    private function uniqueName(string $base): string
    {
        $candidate = "{$base} (Copy)";
        $suffix = 1;

        while (EmailPackage::query()->where('name', $candidate)->exists()) {
            $suffix++;
            $candidate = "{$base} (Copy {$suffix})";
        }

        return Str::limit($candidate, 100, '');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function recordEvent(Request $request, string $event, array $data = [], ?int $gymId = null): void
    {
        try {
            AuditLog::logCustomEvent(
                $event,
                null,
                $gymId,
                array_merge($data, ['actor' => $request->user()?->email]),
            );
        } catch (\Throwable) {
            // Auditing must never block the action itself.
        }
    }
}
