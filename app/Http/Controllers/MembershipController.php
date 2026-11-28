<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\Terminal;
use App\Models\User;
use App\Services\GoCardlessBillingService;
use App\Services\MembershipPlansPayload;
use App\Services\MembershipBillingStateService;
use App\Services\MembershipRenewalChargeService;
use App\Services\MembershipRenewalPreferenceService;
use App\Services\MembershipService;
use App\Services\MembershipStripeCardPayload;
use App\Services\TenantContext;
use App\Services\TransactionService;
use App\Exceptions\MembershipException;
use App\Exceptions\MemberBillingStillActiveException;
use App\Services\MemberDeletionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Carbon\Carbon;

class MembershipController extends Controller
{
    /**
     * The most a plan's price or joining fee can hold. The columns are
     * decimal(10,2), so a bigger number reached MySQL and came back as a 500.
     */
    public const MAX_PLAN_AMOUNT = '99999999.99';

    public function __construct(
        protected MembershipService $membershipService,
        protected GoCardlessBillingService $goCardlessBillingService,
        protected TransactionService $transactionService
    ) {}

    /**
     * Display a plan-centric memberships page.
     */
    public function index(Request $request, MembershipPlansPayload $payload): View
    {
        $plansPayload = $payload->build($request->user(), $request->query());

        return view('memberships.plans', compact('plansPayload'));
    }

    /**
     * Alias endpoint for direct staff access to /gym/memberships/plans.
     */
    public function plans(Request $request, MembershipPlansPayload $payload): View
    {
        return $this->index($request, $payload);
    }

    /**
     * JSON slice behind the plan search, the filters and the sort dropdown.
     */
    public function plansData(Request $request, MembershipPlansPayload $payload): JsonResponse
    {
        return response()->json($payload->board($request->user(), $request->query()));
    }

    /**
     * Store a new membership plan.
     */
    public function storePlan(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'price' => ['required', 'numeric', 'min:0', 'max:'.self::MAX_PLAN_AMOUNT],
            'joining_fee' => ['nullable', 'numeric', 'min:0', 'max:'.self::MAX_PLAN_AMOUNT],
            'billing_period' => ['required', 'in:daily,weekly,monthly,quarterly,bi_annual,biannual,semi_annual,semiannual,six_month,six_monthly,six_months,6_month,6_months,yearly,annual,per_session,session'],
            'billing_interval' => ['nullable', 'integer', 'min:1', 'max:12'],
            'duration_days' => ['nullable', 'integer', 'min:1', 'max:36500'],
            'auto_renew' => ['boolean'],
            'commitment_type' => ['nullable', 'in:rolling,contract,one_off'],
            'minimum_contract_months' => ['nullable', 'integer', 'min:1', 'max:60'],
            'contract_end_behaviour' => ['nullable', 'in:end,roll_monthly'],
            'renewal_collection' => ['nullable', 'in:member_choice,automatic,at_gym'],
            'allows_linked_gym_access' => ['boolean'],
            'linked_gym_access_gym_ids' => ['nullable', 'array'],
            'linked_gym_access_gym_ids.*' => ['integer', 'exists:gyms,id'],
            'has_class_access' => ['boolean'],
            'class_bookings_per_period' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'visit_limit_per_period' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'max_access_per_day' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'has_trainer_access' => ['boolean'],
            'trainer_sessions_per_period' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'has_epos_discount' => ['boolean'],
            'epos_discount_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'has_24_7_access' => ['boolean'],
            'is_featured' => ['boolean'],
            'is_active' => ['boolean'],
            'is_visible' => ['boolean'],
            'audience' => ['nullable', 'in:anyone,women,men'],
        ]);

        $hasEposDiscount = $request->boolean('has_epos_discount');
        $validated['has_epos_discount'] = $hasEposDiscount;
        $validated['epos_discount_percentage'] = $hasEposDiscount
            ? (float) ($validated['epos_discount_percentage'] ?? 0)
            : 0.0;
        $validated['joining_fee'] = (float) ($validated['joining_fee'] ?? 0);
        // A gym that charges women and men differently sells a plan for each.
        // A plan the gym does not mark that way is sold to anyone.
        $validated['audience'] = MembershipPlan::normalizeAudience($validated['audience'] ?? null);
        $validated['commitment_type'] = MembershipPlan::normalizeCommitmentType(
            (string) ($validated['commitment_type'] ?? MembershipPlan::COMMITMENT_ROLLING)
        );
        $validated['minimum_contract_months'] = $validated['commitment_type'] === MembershipPlan::COMMITMENT_CONTRACT
            ? max(1, (int) ($validated['minimum_contract_months'] ?? 12))
            : null;

        $validated['billing_period'] = MembershipPlan::normalizeBillingPeriod((string) ($validated['billing_period'] ?? 'monthly')) ?? 'monthly';

        if (($validated['billing_period'] ?? null) === 'per_session') {
            $validated['auto_renew'] = false;
            $validated['billing_interval'] = 1;
            // Per-session plans are treated as same-day access windows.
            $validated['duration_days'] = null;
            $validated['commitment_type'] = MembershipPlan::COMMITMENT_ONE_OFF;
            $validated['minimum_contract_months'] = null;
        } elseif (($validated['commitment_type'] ?? null) === MembershipPlan::COMMITMENT_ONE_OFF) {
            // One-off commitment is only valid for per-session plans.
            $validated['commitment_type'] = MembershipPlan::COMMITMENT_ROLLING;
        }

        $validated = $this->applyPlanCollectionRules($validated, $validated['commitment_type']);
        $this->assertGymCanCollectPlan($request->user()->gym, $validated);

        $validated['gym_id'] = $request->user()->gym_id;
        // Priced in the gym's own currency, the one the Plans page shows the
        // price in. Every charge reads the plan's currency, so a fixed 'GBP'
        // here billed a euro or dollar gym's members in pounds.
        $validated['currency'] = MembershipPlan::currencyForGym($request->user()->gym);

        $validated['allows_linked_gym_access'] = $request->boolean('allows_linked_gym_access');
        $validated['linked_gym_access_gym_ids'] = null;

        if ($validated['allows_linked_gym_access']) {
            $gym = Gym::query()->findOrFail((int) $validated['gym_id']);
            $linkedIds = $gym->gymNetwork
                ? $gym->gymNetwork->gyms()->pluck('id')->all()
                : [$gym->id];
            $linkedIds = array_values(array_unique(array_map('intval', $linkedIds)));

            $requested = $request->input('linked_gym_access_gym_ids', []);
            $requested = is_array($requested) ? $requested : [];
            $requested = array_values(array_unique(array_map('intval', $requested)));

            // Default behavior: if enabled but no subset selected, treat as "all linked gyms".
            $allowed = $requested ? array_values(array_intersect($requested, $linkedIds)) : $linkedIds;

            // Always include the home gym.
            if (!in_array($gym->id, $allowed, true)) {
                $allowed[] = $gym->id;
            }

            sort($allowed);
            $validated['linked_gym_access_gym_ids'] = $allowed;
        }

        // New plans should appear at the end by default.
        $validated['display_order'] = (MembershipPlan::where('gym_id', $validated['gym_id'])->max('display_order') ?? -1) + 1;

        $plan = MembershipPlan::create($validated);

        AuditLog::logCreated($plan, 'Plan created');

        return $this->planResponse($request, 'Membership plan created successfully.');
    }

    /**
     * Copy a plan, so a gym can start a new tier from one that already works.
     *
     * The copy keeps every setting apart from the name and goes out inactive:
     * it should not appear on the website or be sellable until it has been
     * checked over.
     */
    public function duplicatePlan(Request $request, MembershipPlan $plan): RedirectResponse|JsonResponse
    {
        if ($plan->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        $copy = $plan->replicate([
            'uuid',
            'slug',
            'current_member_count',
            'created_at',
            'updated_at',
            'deleted_at',
        ]);

        $copy->name = $this->copyName($plan);
        // A new plan, priced in the gym's currency like any other. A plan
        // kept in an old currency after the gym changed keeps it only while
        // members still pay on it in that currency; the copy has no members.
        $copy->currency = MembershipPlan::currencyForGym($request->user()->gym);
        $copy->current_member_count = 0;
        $copy->is_active = false;
        $copy->is_visible = false;
        $copy->is_featured = false;
        $copy->display_order = (MembershipPlan::where('gym_id', $plan->gym_id)->max('display_order') ?? -1) + 1;
        $copy->save();

        AuditLog::logCreated($copy, 'Copied from '.$plan->name);

        return $this->planResponse($request, $copy->name.' created. It is inactive until you switch it on.');
    }

    /**
     * A name for a copied plan that no other plan at the gym is using.
     */
    private function copyName(MembershipPlan $plan): string
    {
        $base = Str::limit(trim((string) $plan->name).' (copy)', 100, '');
        $name = $base;
        $suffix = 2;

        while (MembershipPlan::where('gym_id', $plan->gym_id)->where('name', $name)->exists()) {
            $name = Str::limit($base, 96, '').' '.$suffix;
            $suffix++;
        }

        return $name;
    }

    /**
     * Answer a plan action the way the caller asked for it: JSON for the React
     * page, a flashed redirect for a plain form post.
     */
    private function planResponse(Request $request, string $message): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['tone' => 'success', 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    /**
     * Update a membership plan.
     */
    public function updatePlan(Request $request, MembershipPlan $plan): RedirectResponse|JsonResponse
    {
        // Verify plan belongs to user's gym
        if ($plan->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'price' => ['required', 'numeric', 'min:0', 'max:'.self::MAX_PLAN_AMOUNT],
            'joining_fee' => ['nullable', 'numeric', 'min:0', 'max:'.self::MAX_PLAN_AMOUNT],
            'billing_period' => ['required', 'in:daily,weekly,monthly,quarterly,bi_annual,biannual,semi_annual,semiannual,six_month,six_monthly,six_months,6_month,6_months,yearly,annual,per_session,session'],
            'billing_interval' => ['nullable', 'integer', 'min:1', 'max:12'],
            'duration_days' => ['nullable', 'integer', 'min:1', 'max:36500'],
            'auto_renew' => ['boolean'],
            'commitment_type' => ['nullable', 'in:rolling,contract,one_off'],
            'minimum_contract_months' => ['nullable', 'integer', 'min:1', 'max:60'],
            'contract_end_behaviour' => ['nullable', 'in:end,roll_monthly'],
            'renewal_collection' => ['nullable', 'in:member_choice,automatic,at_gym'],
            'allows_linked_gym_access' => ['boolean'],
            'linked_gym_access_gym_ids' => ['nullable', 'array'],
            'linked_gym_access_gym_ids.*' => ['integer', 'exists:gyms,id'],
            'has_class_access' => ['boolean'],
            'class_bookings_per_period' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'visit_limit_per_period' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'max_access_per_day' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'has_trainer_access' => ['boolean'],
            'trainer_sessions_per_period' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'has_epos_discount' => ['boolean'],
            'epos_discount_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'has_24_7_access' => ['boolean'],
            'is_featured' => ['boolean'],
            'is_active' => ['boolean'],
            'is_visible' => ['boolean'],
            'audience' => ['nullable', 'in:anyone,women,men'],
        ]);

        $hasEposDiscount = $request->boolean('has_epos_discount');
        $validated['has_epos_discount'] = $hasEposDiscount;
        $validated['epos_discount_percentage'] = $hasEposDiscount
            ? (float) ($validated['epos_discount_percentage'] ?? 0)
            : 0.0;

        if ($request->has('joining_fee')) {
            $validated['joining_fee'] = (float) ($validated['joining_fee'] ?? 0);
        }

        // With linked access off the page still sends an empty gym list. Store
        // null, as storePlan does, so a plain save or Activate/Deactivate does
        // not turn a null list into "[]" and show up as a change in the audit.
        if ($request->has('allows_linked_gym_access') && !$request->boolean('allows_linked_gym_access')) {
            $validated['linked_gym_access_gym_ids'] = null;
        }

        // The edit form posts every field, so a plan left unmarked goes back to
        // being sold to anyone.
        $validated['audience'] = MembershipPlan::normalizeAudience($validated['audience'] ?? null);

        $validated['billing_period'] = MembershipPlan::normalizeBillingPeriod((string) ($validated['billing_period'] ?? 'monthly')) ?? 'monthly';

        $effectiveCommitmentType = MembershipPlan::normalizeCommitmentType((string) $plan->commitment_type);
        if ($request->has('commitment_type')) {
            $validated['commitment_type'] = MembershipPlan::normalizeCommitmentType(
                (string) ($validated['commitment_type'] ?? MembershipPlan::COMMITMENT_ROLLING)
            );
            $effectiveCommitmentType = $validated['commitment_type'];
        }

        if (($validated['billing_period'] ?? null) === 'per_session') {
            $effectiveCommitmentType = MembershipPlan::COMMITMENT_ONE_OFF;
            $validated['commitment_type'] = MembershipPlan::COMMITMENT_ONE_OFF;
            $validated['minimum_contract_months'] = null;
        } elseif ($effectiveCommitmentType === MembershipPlan::COMMITMENT_ONE_OFF) {
            // One-off commitment is only valid for per-session plans.
            $effectiveCommitmentType = MembershipPlan::COMMITMENT_ROLLING;
            $validated['commitment_type'] = MembershipPlan::COMMITMENT_ROLLING;
            $validated['minimum_contract_months'] = null;
        } elseif ($effectiveCommitmentType === MembershipPlan::COMMITMENT_CONTRACT) {
            if (
                $request->has('minimum_contract_months')
                || $request->has('commitment_type')
                || !array_key_exists('minimum_contract_months', $validated)
            ) {
                $validated['minimum_contract_months'] = max(
                    1,
                    (int) ($validated['minimum_contract_months'] ?? $plan->minimum_contract_months ?? 12)
                );
            }
        } elseif ($request->has('minimum_contract_months') || $request->has('commitment_type')) {
            $validated['minimum_contract_months'] = null;
        }

        if (($validated['billing_period'] ?? null) === 'per_session') {
            $validated['auto_renew'] = false;
            $validated['billing_interval'] = 1;
            // Per-session plans are treated as same-day access windows.
            $validated['duration_days'] = null;
        }

        $validated = $this->applyPlanCollectionRules($validated, $effectiveCommitmentType);
        $this->assertGymCanCollectPlan($request->user()->gym, $validated, $plan);

        if (
            $effectiveCommitmentType === MembershipPlan::COMMITMENT_CONTRACT
            && ! $plan->isContract()
            && $plan->hasCurrentMembers()
        ) {
            throw ValidationException::withMessages([
                'commitment_type' => 'This plan has members on it, and a contract would hold them to a term they did not agree to. Copy the plan and make the copy a contract.',
            ]);
        }

        $original = $plan->getOriginal();
        $plan->update($validated);
        $this->auditPlanChanges($plan, $original);

        return $this->planResponse($request, 'Membership plan updated successfully.');
    }

    /**
     * Switch a plan on or off, and change nothing else about it.
     *
     * The Activate/Deactivate button used to save the plan's whole form from
     * the page as it was when it loaded, which put back a price or any other
     * setting changed elsewhere since.
     */
    public function setPlanActive(Request $request, MembershipPlan $plan): RedirectResponse|JsonResponse
    {
        if ($plan->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $original = $plan->getOriginal();
        $plan->update(['is_active' => (bool) $validated['is_active']]);
        $this->auditPlanChanges($plan, $original);

        return $this->planResponse($request, $plan->name.($plan->is_active ? ' is now active.' : ' is now inactive.'));
    }

    /**
     * How a plan is collected follows from what kind of plan it is. Contracts
     * always renew by themselves; a rolling plan is either always automatic,
     * always paid at the gym, or left to the member; one-off plans are neither.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    /**
     * A contract, or a rolling plan that is always charged automatically, is
     * taken without the member present. A gym with neither Stripe nor
     * GoCardless connected cannot make such a plan; one it already has is
     * left editable, but cannot be sold until a provider is connected.
     *
     * @param  array<string, mixed>  $validated
     */
    private function assertGymCanCollectPlan(?Gym $gym, array $validated, ?MembershipPlan $existing = null): void
    {
        if ($gym && $gym->takesAutomaticPayments()) {
            return;
        }

        $commitment = (string) ($validated['commitment_type'] ?? $existing?->commitment_type ?? MembershipPlan::COMMITMENT_ROLLING);
        $collection = (string) ($validated['renewal_collection'] ?? $existing?->renewal_collection ?? MembershipPlan::RENEWAL_COLLECTION_MEMBER_CHOICE);

        if ($commitment === MembershipPlan::COMMITMENT_CONTRACT && ! $existing?->isContract()) {
            throw ValidationException::withMessages([
                'commitment_type' => 'Contracts are paid by card or Direct Debit. Connect Stripe or GoCardless in Settings > Integrations, then try again.',
            ]);
        }

        if (
            $commitment !== MembershipPlan::COMMITMENT_CONTRACT
            && $commitment !== MembershipPlan::COMMITMENT_ONE_OFF
            && $collection === MembershipPlan::RENEWAL_COLLECTION_AUTOMATIC
            && (! $existing || ! $existing->forcesAutomaticRenewal())
        ) {
            throw ValidationException::withMessages([
                'renewal_collection' => 'Automatic payments need Stripe or GoCardless. Connect one in Settings > Integrations, or choose another way to pay.',
            ]);
        }
    }

    private function applyPlanCollectionRules(array $validated, string $commitmentType): array
    {
        if ($commitmentType === MembershipPlan::COMMITMENT_ONE_OFF) {
            $validated['contract_end_behaviour'] = MembershipPlan::CONTRACT_END_ROLL_MONTHLY;
            $validated['renewal_collection'] = MembershipPlan::RENEWAL_COLLECTION_AT_GYM;
            $validated['auto_renew'] = false;

            return $validated;
        }

        if ($commitmentType === MembershipPlan::COMMITMENT_CONTRACT) {
            $validated['contract_end_behaviour'] = MembershipPlan::normalizeContractEndBehaviour(
                (string) ($validated['contract_end_behaviour'] ?? MembershipPlan::CONTRACT_END_ROLL_MONTHLY)
            );
            $validated['renewal_collection'] = MembershipPlan::RENEWAL_COLLECTION_AUTOMATIC;
            $validated['auto_renew'] = true;

            return $validated;
        }

        $validated['contract_end_behaviour'] = MembershipPlan::CONTRACT_END_ROLL_MONTHLY;
        $collection = MembershipPlan::normalizeRenewalCollection(
            (string) ($validated['renewal_collection'] ?? MembershipPlan::RENEWAL_COLLECTION_MEMBER_CHOICE)
        );
        $validated['renewal_collection'] = $collection;

        if ($collection === MembershipPlan::RENEWAL_COLLECTION_AUTOMATIC) {
            $validated['auto_renew'] = true;
        } elseif ($collection === MembershipPlan::RENEWAL_COLLECTION_AT_GYM) {
            $validated['auto_renew'] = false;
        }

        return $validated;
    }

    /**
     * Record what actually moved on a plan, so the change history on the plans
     * page can name the field rather than just say "edited".
     *
     * @param  array<string, mixed>  $original
     */
    private function auditPlanChanges(MembershipPlan $plan, array $original, ?string $notes = null): void
    {
        $changed = $plan->getChanges();
        unset($changed['updated_at']);

        if ($changed === []) {
            return;
        }

        AuditLog::log(
            $plan,
            AuditLog::EVENT_UPDATED,
            array_intersect_key($original, $changed),
            $changed,
            $notes
        );
    }

    /**
     * Reorder a membership plan (move up/down) by updating display_order.
     */
    public function reorderPlan(Request $request, MembershipPlan $plan): RedirectResponse|JsonResponse
    {
        if ($plan->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        $validated = $request->validate([
            'direction' => ['required', 'in:up,down'],
        ]);

        $gymId = $request->user()->gym_id;
        $planIds = MembershipPlan::where('gym_id', $gymId)
            ->orderBy('display_order')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $currentIndex = array_search($plan->id, $planIds, true);
        if ($currentIndex === false) {
            return $this->planResponse($request, 'Membership plan order unchanged.');
        }

        if ($validated['direction'] === 'up') {
            if ($currentIndex === 0) {
                return $this->planResponse($request, 'Membership plan order unchanged.');
            }
            $tmp = $planIds[$currentIndex - 1];
            $planIds[$currentIndex - 1] = $planIds[$currentIndex];
            $planIds[$currentIndex] = $tmp;
        } else {
            if ($currentIndex >= count($planIds) - 1) {
                return $this->planResponse($request, 'Membership plan order unchanged.');
            }
            $tmp = $planIds[$currentIndex + 1];
            $planIds[$currentIndex + 1] = $planIds[$currentIndex];
            $planIds[$currentIndex] = $tmp;
        }

        DB::transaction(function () use ($planIds) {
            foreach ($planIds as $displayOrder => $id) {
                MembershipPlan::where('id', $id)->update([
                    'display_order' => $displayOrder,
                ]);
            }
        });

        return $this->planResponse($request, 'Membership plan order updated.');
    }

    /**
     * Show a specific membership.
     */
    public function show(Request $request, Membership $membership): View
    {
        // Verify membership belongs to user's gym
        if ($membership->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        TenantContext::applyGymTimezoneByGymId((int) $membership->gym_id);

        $membership->load([
            'user',
            'membershipPlan',
            'payments' => fn($q) => $q->latest()->limit(10),
            'checkIns' => fn($q) => $q->orderByDesc('checked_in_at')->limit(10),
        ]);

        $membershipShowPayload = $this->membershipShowPayload($request, $membership);

        return view('memberships.show', compact('membershipShowPayload'));
    }

    /**
     * Everything the React membership detail page needs, in one JSON blob.
     */
    private function membershipShowPayload(Request $request, Membership $membership): array
    {
        $viewer = $request->user();
        $canManageMembers = $viewer->can('manage-members');
        // Payment records, the payment pages and the plans page are for staff
        // who see the money. A coach opens this page but gets none of them.
        $canViewFinance = $viewer->can('view-finance');
        $gym = $viewer->gym;
        $symbol = $this->currencySymbol((string) ($membership->currency ?: $gym->currency ?: 'GBP'));
        $plan = $membership->membershipPlan;
        $member = $membership->user;

        $price = (float) ($membership->price_paid ?? $plan?->price ?? 0);
        $cyclePhrase = $plan ? $this->planCyclePhrase($plan) : 'monthly';
        $cycleLabel = ucfirst($cyclePhrase);
        $renewalDate = $membership->renewal_date;
        $daysLeft = $membership->renewal_days_left;
        $usesGoCardless = filled($membership->gocardless_subscription_id) || filled($membership->gocardless_mandate_id);

        $statusMeta = match ($membership->status) {
            Membership::STATUS_ACTIVE => ['label' => 'Active', 'tone' => 'green', 'note' => 'Membership is active'],
            Membership::STATUS_PAUSED => ['label' => 'Paused', 'tone' => 'amber', 'note' => 'Membership is paused'],
            Membership::STATUS_CANCELLED => ['label' => 'Cancelled', 'tone' => 'red', 'note' => 'Membership is cancelled'],
            Membership::STATUS_EXPIRED => ['label' => 'Expired', 'tone' => 'gray', 'note' => 'Membership has expired'],
            Membership::STATUS_AWAITING_RECEPTION_PAYMENT => ['label' => 'Awaiting Payment', 'tone' => 'blue', 'note' => 'Waiting on reception payment'],
            default => ['label' => ucfirst(str_replace('_', ' ', (string) $membership->status)), 'tone' => 'blue', 'note' => 'Membership is pending'],
        };

        // Past its resume date and still paused: the member has another
        // active membership, and resuming this one would bill them for both.
        if ($membership->isPaused()
            && $membership->pause_resume_date !== null
            && $membership->pause_resume_date->copy()->startOfDay()->lte(today())
            && $this->membershipService->resumeBlockedByAnotherMembership($membership)) {
            $statusMeta['note'] = 'Not resumed: the member has another active membership. Cancel one of them, then resume this one.';
        }

        $terminalNames = Terminal::where('gym_id', $membership->gym_id)
            ->whereIn('id', $membership->checkIns->pluck('terminal_id')->filter()->unique())
            ->pluck('name', 'id');

        $paymentStatusTones = [
            'completed' => 'green',
            'paid' => 'green',
            'pending' => 'amber',
            'processing' => 'amber',
            'failed' => 'red',
            'refunded' => 'gray',
        ];

        $payments = ! $canViewFinance ? collect() : $membership->payments->map(fn (Payment $payment) => [
            'id' => $payment->id,
            'dateLabel' => optional($payment->processed_at ?? $payment->created_at)->format('M j, Y H:i'),
            'reference' => (string) ($payment->payment_reference ?: $payment->transaction_id ?: '—'),
            'amountLabel' => $symbol.number_format((float) $payment->amount, 2),
            'methodLabel' => ucwords(str_replace('_', ' ', (string) ($payment->payment_method ?: '—'))),
            'providerLabel' => $payment->payment_provider ? ucfirst((string) $payment->payment_provider) : '—',
            'statusLabel' => ucfirst((string) $payment->status),
            'statusTone' => $paymentStatusTones[strtolower((string) $payment->status)] ?? 'gray',
            'url' => route('payments.show', $payment),
        ])->values();

        $checkIns = $membership->checkIns->map(fn (CheckIn $checkIn) => [
            'id' => $checkIn->id,
            'dateLabel' => optional($checkIn->checked_in_at ?? $checkIn->created_at)->format('M j, Y'),
            'inLabel' => $checkIn->checked_in_at?->format('g:i A') ?? '—',
            'outLabel' => $checkIn->checked_out_at?->format('g:i A') ?? '—',
            'terminalLabel' => $terminalNames[$checkIn->terminal_id] ?? ($checkIn->location ?: 'Front desk'),
            'methodLabel' => match (strtolower((string) $checkIn->check_in_method)) {
                'qr_code' => 'QR code',
                'pin' => 'PIN',
                default => ucwords(str_replace('_', ' ', (string) ($checkIn->check_in_method ?: 'Manual'))),
            },
        ])->values();

        $planFeatures = [];
        if ($plan) {
            $planFeatures = [
                ['label' => 'Class Access', 'enabled' => (bool) $plan->has_class_access],
                ['label' => 'Personal Training', 'enabled' => (bool) $plan->has_trainer_access],
                ['label' => '24/7 Access', 'enabled' => (bool) $plan->has_24_7_access],
            ];
            foreach (collect($plan->features ?? [])->filter(fn ($f) => is_string($f) && trim($f) !== '')->take(6) as $feature) {
                $planFeatures[] = ['label' => trim($feature), 'enabled' => true];
            }
        }

        $minimumEndDate = $membership->minimumContractEndDate();
        $cardPayload = app(MembershipStripeCardPayload::class);

        return [
            'membership' => [
                'number' => (string) $membership->membership_number,
                'status' => (string) $membership->status,
                'statusLabel' => $statusMeta['label'],
                'statusTone' => $statusMeta['tone'],
                'statusNote' => $statusMeta['note'],
                'startDateLabel' => $membership->start_date?->format('M j, Y'),
                'renewalHeading' => $membership->auto_renew ? 'Renewal Date' : 'Ends On',
                'renewalDateLabel' => $renewalDate?->format('M j, Y'),
                'daysLeft' => $daysLeft,
                'priceLabel' => $symbol.number_format($price, 2),
                'cycleLabel' => $cycleLabel,
                'billedLabel' => 'Billed '.$cyclePhrase,
                'paymentMethodLabel' => $membership->payment_method_display ?? '—',
                'autoRenew' => (bool) $membership->auto_renew,
                'notes' => (string) ($membership->notes ?? ''),
                'notesUpdatedLabel' => $membership->updated_at?->format('M j, Y g:i A'),
                'pausedAtLabel' => $membership->paused_at?->format('M j, Y'),
                'pauseResumeDateLabel' => $membership->pause_resume_date?->format('M j, Y'),
                'cancelledAtLabel' => $membership->cancelled_at?->format('M j, Y'),
                'cancellationReason' => (string) ($membership->cancellation_reason ?? ''),
                'contractNoticeDateLabel' => $minimumEndDate?->format('M j, Y'),
                'renewalMode' => $membership->renewalMode(),
                'renewalModeLabel' => $membership->auto_renew
                    ? 'Automatic'.($membership->payment_method_display ? ' ('.$membership->payment_method_display.')' : '')
                    : 'Pay at the gym',
                'renewalSourceLabel' => app(MembershipRenewalPreferenceService::class)->sourceLabel($membership),
                'isContract' => (bool) $plan?->isContract(),
                'contractEndsLabel' => $minimumEndDate?->format('M j, Y'),
                'contractThen' => $plan?->isContract()
                    ? ($plan->endsAfterContract() ? 'then ends' : 'then month to month')
                    : null,
                'pastDue' => $membership->isPastDue() ? [
                    'sinceLabel' => $membership->past_due_since?->format('M j, Y'),
                    'reason' => (string) ($membership->last_payment_failure_reason ?? ''),
                    'amountLabel' => $symbol.number_format($price, 2),
                ] : null,
                'needsPaymentMethod' => $membership->needsPaymentMethod(),
            ],
            // The card on record, straight away; the page then asks Stripe for the rest.
            'stripeCard' => [
                'stored' => $cardPayload->stored($membership),
                'liveUrl' => $cardPayload->hasStripeRecord($membership)
                    ? route('memberships.stripe-card', $membership)
                    : null,
            ],
            'member' => $member ? [
                'name' => (string) ($member->full_name ?? trim($member->first_name.' '.$member->last_name)),
                'email' => (string) ($member->email ?? ''),
                'memberNumber' => (string) ($member->member_number ?? ''),
                'initials' => strtoupper(substr((string) ($member->first_name ?: 'M'), 0, 1).substr((string) ($member->last_name ?: ''), 0, 1)),
                'photoUrl' => $member->photo_url ?? $member->avatar_url,
            ] : null,
            'plan' => $plan ? [
                'name' => (string) $plan->name,
                'priceLabel' => $symbol.number_format((float) $plan->price, 2),
                'cyclePhrase' => $cyclePhrase,
                'billingLabel' => $cycleLabel,
                'accessLabel' => $plan->has_24_7_access ? 'All Access' : 'Standard Hours',
                'description' => (string) ($plan->description ?? ''),
            ] : null,
            'planFeatures' => $planFeatures,
            'payments' => $payments,
            'checkIns' => $checkIns,
            'timeline' => $this->membershipTimeline($membership, $symbol, $canViewFinance),
            'billing' => [
                'nextDueLabel' => $renewalDate?->format('M j, Y'),
                'nextDueRelative' => is_int($daysLeft)
                    ? ($daysLeft < 0
                        ? abs($daysLeft).' '.\Illuminate\Support\Str::plural('day', abs($daysLeft)).' overdue'
                        : ($daysLeft === 0 ? 'today' : 'in '.$daysLeft.' '.\Illuminate\Support\Str::plural('day', $daysLeft)))
                    : null,
                'amountDueLabel' => $symbol.number_format($price, 2),
                'cycleLabel' => $cycleLabel,
                'methodLabel' => ($membership->payment_method_display ?? '—').($usesGoCardless ? ' (GoCardless)' : ''),
            ],
            // The routes behind these buttons need manage-members (and
            // process-epos for recording a payment); a coach only views, so
            // the buttons are hidden rather than left to fail with a 403.
            'permissions' => [
                'canPause' => $canManageMembers && $membership->isActive(),
                'canResume' => $canManageMembers && $membership->isPaused(),
                'canCancel' => $canManageMembers && $membership->canCancel() && !$membership->isCancelled() && !$membership->isExpired(),
                'underContract' => !$membership->isCancelled() && $membership->hasMinimumContractTermRemaining(),
                'canRenew' => $canManageMembers && !$membership->isCancelled() && ($membership->isOverdue() || $membership->isExpired()),
                'canChangePlan' => $canManageMembers && !$membership->isCancelled() && !$membership->isExpired(),
                'canDelete' => $viewer->can('delete', $membership),
                'canEditMember' => $member ? $viewer->can('update', $member) : false,
                'canDeleteMember' => $member ? $viewer->can('delete', $member) : false,
                // A locked plan still lets staff turn auto-renew back on to
                // take back an end-of-period cancellation.
                'canToggleAutoRenew' => $canManageMembers && !$membership->isCancelled() && !$membership->isExpired()
                    && (!app(MembershipRenewalPreferenceService::class)->isLocked($membership)
                        || app(MembershipRenewalPreferenceService::class)->staffCanWithdrawCancellation($membership)),
                'renewalLockedReason' => app(MembershipRenewalPreferenceService::class)->lockedReason($membership),
                'canRecordPayment' => $viewer->can('process-epos') && $membership->isPastDue(),
                'canWaivePayment' => $viewer->can('manage-settings'),
                'canViewPayments' => $canViewFinance,
            ],
            'urls' => [
                // The plans page needs finance.view, so a coach goes back to
                // the members list instead of into a 403.
                'back' => $canViewFinance ? route('memberships.index') : route('members.index'),
                'memberProfile' => $member ? route('members.show', $member) : null,
                'memberEdit' => $member ? route('members.edit', $member) : null,
                'memberDelete' => $member ? route('members.destroy', $member) : null,
                'pause' => route('memberships.pause', $membership),
                'resume' => route('memberships.resume', $membership),
                'cancel' => route('memberships.cancel', $membership),
                'changePlan' => route('memberships.change-plan', $membership),
                'renew' => route('memberships.renew', $membership),
                'destroy' => route('memberships.destroy', $membership),
                'autoRenew' => route('memberships.auto-renew', $membership),
                'recordPayment' => route('memberships.record-payment', $membership),
                'notes' => route('memberships.notes', $membership),
                'payments' => $canViewFinance ? route('payments.index') : null,
                'activityLog' => route('dashboard.activity'),
            ],
            // Only the plans this member can be moved to. A gym that has not
            // recorded their gender still sees every plan here.
            'changePlanOptions' => MembershipPlan::where('gym_id', $membership->gym_id)
                ->where('is_active', true)
                ->forGender($member?->gender)
                ->orderBy('display_order')
                ->orderBy('id')
                ->get()
                ->map(fn (MembershipPlan $option) => [
                    'id' => $option->id,
                    'name' => (string) $option->name,
                    'priceLabel' => $symbol.number_format((float) $option->price, 2),
                    'billingLabel' => $this->planBillingLabel($option),
                    'isCurrent' => $option->id === $membership->membership_plan_id,
                ])->values(),
            'minPauseDate' => now()->addDay()->format('Y-m-d'),
        ];
    }

    /**
     * Recent activity for the timeline card: milestones, payments and check-ins.
     * Payments are left out for staff without finance.view.
     */
    private function membershipTimeline(Membership $membership, string $symbol, bool $withPayments = true): array
    {
        $events = collect();

        foreach ($membership->checkIns->take(3) as $checkIn) {
            $at = $checkIn->checked_in_at ?? $checkIn->created_at;
            $events->push([
                'at' => $at,
                'tone' => 'green',
                'title' => 'Member checked in',
                'detail' => null,
            ]);
        }

        foreach ($withPayments ? $membership->payments->take(3) : [] as $payment) {
            $at = $payment->processed_at ?? $payment->created_at;
            $failed = strtolower((string) $payment->status) === 'failed';
            $events->push([
                'at' => $at,
                'tone' => $failed ? 'red' : 'blue',
                'title' => $failed ? 'Payment failed' : 'Payment received',
                'detail' => $symbol.number_format((float) $payment->amount, 2)
                    .' via '.ucwords(str_replace('_', ' ', (string) ($payment->payment_method ?: 'payment'))),
            ]);
        }

        if ($membership->renewed_at) {
            $events->push([
                'at' => $membership->renewed_at,
                'tone' => 'blue',
                'title' => 'Membership renewed',
                'detail' => $membership->membershipPlan?->name,
            ]);
        }

        if ($membership->plan_changed_at) {
            $events->push([
                'at' => $membership->plan_changed_at,
                'tone' => 'blue',
                'title' => 'Plan changed',
                'detail' => $membership->membershipPlan?->name,
            ]);
        }

        if ($membership->paused_at) {
            $events->push([
                'at' => $membership->paused_at,
                'tone' => 'amber',
                'title' => 'Membership paused',
                'detail' => $membership->pause_resume_date
                    ? 'Resumes '.$membership->pause_resume_date->format('M j, Y')
                    : null,
            ]);
        }

        if ($membership->cancelled_at) {
            $events->push([
                'at' => $membership->cancelled_at,
                'tone' => 'red',
                'title' => 'Membership cancelled',
                'detail' => $membership->cancellation_reason,
            ]);
        }

        if ($membership->auto_renew && ($membership->activated_at || $membership->created_at)) {
            // Dated from when someone chose it, where someone did (a member
            // renewing at the kiosk switches it on long after joining).
            $chosenAt = $membership->renewal_preference_source !== null
                && $membership->renewal_preference_source !== MembershipRenewalPreferenceService::SOURCE_KIOSK_POSTPONED
                    ? $membership->renewal_preference_asked_at
                    : null;

            $events->push([
                'at' => $chosenAt ?? $membership->activated_at ?? $membership->created_at,
                'tone' => 'amber',
                'title' => 'Auto-renew enabled',
                'detail' => filled($membership->gocardless_mandate_id)
                    ? 'Direct Debit setup complete'
                    : app(MembershipRenewalPreferenceService::class)->sourceLabel($membership),
            ]);
        }

        // Changes the dates above do not show: a cancellation taken back, a
        // pause that could not end, or a repair made when an update was
        // installed.
        AuditLog::query()
            ->withoutGlobalScopes()
            ->where('auditable_type', Membership::class)
            ->where('auditable_id', $membership->id)
            ->where('event', AuditLog::EVENT_MEMBERSHIP_CHANGE)
            ->latest('id')
            ->limit(3)
            ->get()
            ->each(function (AuditLog $log) use ($events): void {
                $events->push([
                    'at' => $log->created_at,
                    'tone' => 'amber',
                    'title' => 'Membership changed',
                    'detail' => $log->notes,
                ]);
            });

        $events->push([
            'at' => $membership->created_at,
            'tone' => 'blue',
            'title' => 'Membership created',
            'detail' => $membership->membershipPlan?->name,
        ]);

        return $events
            ->filter(fn ($event) => $event['at'] !== null)
            ->sortByDesc('at')
            ->take(8)
            ->map(fn ($event) => [
                'tone' => $event['tone'],
                'title' => $event['title'],
                'detail' => $event['detail'],
                'dateLabel' => $event['at']->format('M j, Y g:i A'),
            ])
            ->values()
            ->all();
    }

    /**
     * Soft-delete a membership.
     */
    public function destroy(Request $request, Membership $membership): RedirectResponse|JsonResponse
    {
        $this->authorize('delete', $membership);

        // Extra guardrail: ensure membership belongs to the current user's gym.
        if ($membership->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        // If a membership is being deleted from the staff UI, we also want to
        // remove the member profile (User) so we don't leave orphaned members.
        //
        // Safety: only delete the member when they have no other non-deleted
        // memberships after this deletion.
        $membership->loadMissing('user');
        $member = $membership->user;

        if ($member) {
            $this->authorize('delete', $member);
        }

        // Deletes the membership, and the member too when it was their last
        // one. Their Direct Debit or card subscription is stopped first unless
        // another membership still renews on it; if it cannot be stopped,
        // nothing is deleted.
        try {
            app(MemberDeletionService::class)->deleteMembership($membership, $member);
        } catch (MemberBillingStillActiveException $e) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return redirect()->back()->with('error', $e->getMessage());
        }

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Membership deleted successfully.',
                'redirect' => route('memberships.index'),
            ]);
        }

        return redirect()
            ->route('memberships.index')
            ->with('success', 'Membership deleted successfully.');
    }

    /**
     * Pause a membership.
     */
    public function pause(Request $request, Membership $membership): RedirectResponse|JsonResponse
    {
        if ($membership->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        try {
            $validated = $request->validate([
                'resume_date' => ['required', 'date', 'after:today'],
                'reason' => ['nullable', 'string', 'max:500'],
            ]);
        } catch (ValidationException $e) {
            if ($request->wantsJson()) {
                throw $e;
            }

            $firstError = collect($e->errors())->flatten()->first();

            return back()
                ->withInput()
                ->withErrors($e->errors())
                ->with('error', $firstError ?: 'Validation failed.');
        }

        try {
            $this->membershipService->pauseMembership(
                $membership,
                Carbon::parse($validated['resume_date']),
                $validated['reason'] ?? null
            );

            if ($request->wantsJson()) {
                return response()->json(['message' => 'Membership paused successfully.']);
            }

            return back()->with('success', 'Membership paused successfully.');
        } catch (MembershipException $e) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Resume a paused membership.
     */
    public function resume(Request $request, Membership $membership): RedirectResponse|JsonResponse
    {
        if ($membership->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        try {
            $this->membershipService->resumeMembership($membership);

            if ($request->wantsJson()) {
                return response()->json(['message' => 'Membership resumed successfully.']);
            }

            return back()->with('success', 'Membership resumed successfully.');
        } catch (MembershipException $e) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Cancel a membership.
     */
    public function cancel(Request $request, Membership $membership): RedirectResponse|JsonResponse
    {
        if ($membership->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        try {
            $validated = $request->validate([
                'reason' => ['required', 'string', 'max:500'],
                'immediate' => ['boolean'],
                'notes' => ['nullable', 'string', 'max:1000'],
            ]);
        } catch (ValidationException $e) {
            if ($request->wantsJson()) {
                throw $e;
            }

            $firstError = collect($e->errors())->flatten()->first();

            return back()
                ->withInput()
                ->withErrors($e->errors())
                ->with('error', $firstError ?: 'Validation failed.');
        }

        try {
            $this->membershipService->cancelMembership(
                $membership,
                $validated['reason'],
                $validated['immediate'] ?? false
            );

            if ($request->wantsJson()) {
                return response()->json(['message' => 'Membership cancelled successfully.']);
            }

            return back()->with('success', 'Membership cancelled successfully.');
        } catch (MembershipException $e) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Create a new membership for a member.
     */
    public function create(Request $request): View
    {
        $gymId = (int) $request->user()->gym_id;
        $gym = $request->user()->gym;
        TenantContext::applyGymTimezoneByGymId($gymId);

        // A member with a paused membership is left out too: it comes back
        // by itself on its resume date, so a second one would be billed on
        // top. Staff resume or cancel it from the membership first.
        $members = User::where('gym_id', $gymId)
            ->where('role', 'member')
            ->whereDoesntHave('memberships', fn($q) => $q->whereIn('status', [Membership::STATUS_ACTIVE, Membership::STATUS_PAUSED]))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'gym_id', 'first_name', 'last_name', 'email', 'phone', 'gender', 'photo_path', 'avatar_path']);

        $plans = MembershipPlan::where('gym_id', $gymId)
            ->where('is_active', true)
            ->sellableBy($gym)
            ->orderBy('display_order')
            ->orderBy('id')
            ->get();

        $symbol = $this->currencySymbol((string) ($gym->currency ?: 'GBP'));

        $membershipCreatePayload = [
            'urls' => [
                'store' => route('memberships.store'),
                'back' => route('memberships.index'),
            ],
            'members' => $members->map(fn (User $member) => [
                'id' => $member->id,
                'name' => trim($member->first_name.' '.$member->last_name),
                'email' => (string) $member->email,
                'phone' => (string) ($member->phone ?? ''),
                // Most members have no gender recorded. An empty one narrows
                // nothing, which is the rule everywhere else.
                'gender' => (string) ($member->gender ?? ''),
                'photoUrl' => $member->photo_url ?? $member->avatar_url,
            ])->values(),
            // Every plan goes to the page. Staff pick the member after the page
            // loads, so the list is narrowed in the browser.
            'plans' => $plans->map(fn (MembershipPlan $plan) => $this->planCardPayload($plan, $symbol))->values(),
            'preselectedMemberId' => $request->query('user_id'),
            'today' => now()->format('Y-m-d'),
        ];

        return view('memberships.create', compact('membershipCreatePayload'));
    }

    /**
     * One plan card for the create-membership page.
     */
    private function planCardPayload(MembershipPlan $plan, string $symbol): array
    {
        $features = collect($plan->features ?? [])
            ->map(fn ($feature) => is_string($feature) ? trim($feature) : '')
            ->filter()
            ->values();
        if ($features->isEmpty()) {
            $features = collect($plan->feature_highlights);
        }
        if ($features->isEmpty()) {
            $features = collect(['Gym access']);
        }

        $months = $this->planMonths($plan);
        $joiningFee = (float) ($plan->joining_fee ?? 0);

        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'durationLabel' => $this->planDurationLabel($plan),
            'summary' => $features->first(),
            'features' => $features->take(3)->values(),
            'priceLabel' => $symbol.number_format((float) $plan->price, 2),
            'isFree' => (float) $plan->price <= 0,
            'perMonthLabel' => $months !== null && $months > 1
                ? $symbol.number_format((float) $plan->price / $months, 2)
                : null,
            'billingLabel' => $this->planBillingLabel($plan),
            'renewalNote' => $this->planRenewalNote($plan),
            'autoRenew' => (bool) $plan->auto_renew,
            'joiningFeeLabel' => $joiningFee > 0 ? $symbol.number_format($joiningFee, 2) : null,
            'commitmentLabel' => $plan->isContract()
                ? 'Minimum '.$plan->effectiveMinimumContractMonths().'-month contract'
                : ($plan->isOneOff() ? 'One-off membership' : 'Cancel anytime'),
            'isFeatured' => (bool) $plan->is_featured,
            'audience' => (string) $plan->audience,
            'audienceLabel' => $plan->isGendered() ? $plan->audienceLabel() : null,
        ];
    }

    /**
     * How many months one billing cycle covers, or null when it isn't month-shaped.
     */
    private function planMonths(MembershipPlan $plan): ?int
    {
        $monthsPerPeriod = match (MembershipPlan::normalizeBillingPeriod((string) $plan->billing_period)) {
            'monthly' => 1,
            'quarterly' => 3,
            'bi_annual' => 6,
            'yearly' => 12,
            default => null,
        };
        if ($monthsPerPeriod === null) {
            return null;
        }

        return max(1, (int) ($plan->billing_interval ?: 1)) * $monthsPerPeriod;
    }

    private function planDurationLabel(MembershipPlan $plan): string
    {
        $months = $this->planMonths($plan);
        if ($months !== null) {
            return $months === 1 ? '1 Month' : $months.' Months';
        }

        $normalized = MembershipPlan::normalizeBillingPeriod((string) $plan->billing_period);
        $interval = max(1, (int) ($plan->billing_interval ?: 1));

        return match ($normalized) {
            'weekly' => $interval === 1 ? '1 Week' : $interval.' Weeks',
            'daily' => $interval === 1 ? '1 Day' : $interval.' Days',
            'per_session' => 'Day Pass & Single Session',
            default => ucfirst((string) $plan->billing_description),
        };
    }

    private function planBillingLabel(MembershipPlan $plan): string
    {
        if ($plan->isOneOff()) {
            return 'One-off payment';
        }

        $cycle = $this->planCyclePhrase($plan);

        return $plan->auto_renew
            ? 'Recurring, billed '.$cycle
            : 'Fixed term, billed '.$cycle;
    }

    /**
     * Second sentence for the summary banner, after "This membership will start on {date}.".
     */
    private function planRenewalNote(MembershipPlan $plan): string
    {
        if ($plan->isOneOff()) {
            return 'It is a one-off purchase and does not renew.';
        }

        if (!$plan->auto_renew) {
            return 'It runs for its fixed term and does not renew automatically.';
        }

        return 'It renews '.$this->planCyclePhrase($plan).' until cancelled.';
    }

    private function planCyclePhrase(MembershipPlan $plan): string
    {
        $months = $this->planMonths($plan);
        if ($months === 1) {
            return 'monthly';
        }
        if ($months === 12) {
            return 'yearly';
        }
        if ($months !== null) {
            return 'every '.$months.' months';
        }

        $normalized = MembershipPlan::normalizeBillingPeriod((string) $plan->billing_period);
        $interval = max(1, (int) ($plan->billing_interval ?: 1));

        return match ($normalized) {
            'weekly' => $interval === 1 ? 'weekly' : 'every '.$interval.' weeks',
            'daily' => $interval === 1 ? 'daily' : 'every '.$interval.' days',
            default => 'every billing period',
        };
    }

    private function currencySymbol(string $currency): string
    {
        return match (strtoupper(trim($currency))) {
            'GBP', '' => '£',
            'EUR' => '€',
            'USD' => '$',
            default => strtoupper(trim($currency)).' ',
        };
    }

    /**
     * Store a new membership.
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $gymId = $request->user()->gym_id;

        try {
            $validated = $request->validate([
                'user_id' => ['required', 'integer', 'exists:users,id'],
                'membership_plan_id' => ['required', 'integer', 'exists:membership_plans,id'],
                'start_date' => ['nullable', 'date', 'after_or_equal:today'],
                // push_account / push_till are the staff create page's two options;
                // cash / card / direct_debit remain for older callers.
                'payment_method' => ['required', 'in:push_account,push_till,cash,card,direct_debit'],
                'notes' => ['nullable', 'string', 'max:1000'],
            ]);
        } catch (ValidationException $e) {
            if ($request->wantsJson()) {
                throw $e;
            }

            $firstError = collect($e->errors())->flatten()->first();

            return back()
                ->withInput()
                ->withErrors($e->errors())
                ->with('error', $firstError ?: 'Validation failed.');
        }

        // Verify user belongs to this gym
        $user = User::where('id', $validated['user_id'])
            ->where('gym_id', $gymId)
            ->firstOrFail();

        $plan = MembershipPlan::where('id', $validated['membership_plan_id'])
            ->where('gym_id', $gymId)
            ->firstOrFail();

        try {
            // Guardrail: never sell/activate a membership for underage members.
            // This must run before any payment attempt.
            $this->membershipService->assertUserEligibleForMembership($user);

            $gym = $request->user()->gym;

            if (! $plan->canBeSoldBy($gym)) {
                $message = MembershipException::planNeedsCardOrDirectDebit()->getMessage();

                if ($request->wantsJson()) {
                    return response()->json(['message' => $message], 422);
                }

                return back()->withInput()->with('error', $message);
            }

            if ($plan->isContract() && $validated['payment_method'] === 'cash') {
                $message = 'Contract plans are paid by card or Direct Debit, so they cannot be sold for cash.';

                if ($request->wantsJson()) {
                    return response()->json(['message' => $message], 422);
                }

                return back()->withInput()->with('error', $message);
            }

            if (in_array($validated['payment_method'], ['push_account', 'push_till'], true)) {
                return $this->storePushedMembership($request, $user, $plan, $validated);
            }

            if ($validated['payment_method'] === 'direct_debit') {
                if (!$this->hasConnectedGoCardless($gymId)) {
                    $message = 'GoCardless is not connected for this gym yet. Connect the gym GoCardless account in Settings > Integrations before creating Direct Debit memberships.';

                    if ($request->wantsJson()) {
                        return response()->json(['message' => $message], 422);
                    }

                    return back()->withInput()->with('error', $message);
                }

                try {
                    $intent = $this->goCardlessBillingService->startStaffMembershipPurchase(
                        $gym,
                        $user,
                        $plan,
                        $request->getSchemeAndHttpHost(),
                    );
                } catch (MembershipException $e) {
                    // Refused for a reason staff can act on (a paused
                    // membership, a plan for the other gender): say which.
                    throw $e;
                } catch (\Throwable) {
                    $intent = null;
                }

                $authorisationUrl = $intent?->metadata['authorisation_url'] ?? null;
                if (is_string($authorisationUrl) && $authorisationUrl !== '') {
                    if ($request->wantsJson()) {
                        return response()->json(['redirect' => $authorisationUrl]);
                    }

                    return redirect()->away($authorisationUrl);
                }

                $message = 'Unable to start the GoCardless membership flow right now.';

                if ($request->wantsJson()) {
                    return response()->json(['message' => $message], 422);
                }

                return back()->withInput()->with('error', $message);
            }

            $membership = $this->membershipService->createMembership($user, $plan, [
                'start_date' => !empty($validated['start_date'])
                    ? Carbon::parse($validated['start_date'])
                    : now(),
                'payment_method' => $validated['payment_method'],
                'notes' => $validated['notes'] ?? null,
            ]);

            return $this->storeSuccessResponse($request, $membership, 'Membership created successfully.');
        } catch (MembershipException $e) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withInput()->with('error', $e->getMessage());
        }
    }

    /**
     * The staff create page's two payment options: push the charge to the
     * member's account (the kiosk collects it at sign-in) or to the till
     * (the POS pending list collects it at reception).
     */
    private function storePushedMembership(Request $request, User $user, MembershipPlan $plan, array $validated): RedirectResponse|JsonResponse
    {
        $startDate = !empty($validated['start_date']) ? Carbon::parse($validated['start_date']) : now();
        $staffNotes = trim((string) ($validated['notes'] ?? ''));

        $options = [
            'start_date' => $startDate,
            'notes' => $staffNotes !== '' ? $staffNotes : null,
        ];

        // Free plans have nothing to collect, so they activate straight away.
        if ((float) $plan->price <= 0) {
            $membership = $this->membershipService->createMembership($user, $plan, $options + ['payment_method' => 'cash']);

            return $this->storeSuccessResponse($request, $membership, 'Membership created successfully.');
        }

        if ($validated['payment_method'] === 'push_till') {
            $systemNote = 'Pending payment at the till (staff membership sale).';
            $options['notes'] = trim(($staffNotes !== '' ? $staffNotes."\n\n" : '').$systemNote);
            $options['payment_method'] = 'cash'; // The till takes the payment in cash.
            $options['defer_activation'] = true;
            $options['deferred_status'] = Membership::STATUS_AWAITING_RECEPTION_PAYMENT;

            $membership = DB::transaction(function () use ($request, $user, $plan, $options) {
                $membership = $this->membershipService->createMembership($user, $plan, $options);
                $this->createTillHandoffTransaction($request, $user, $plan, $membership);

                return $membership;
            });

            return $this->storeSuccessResponse(
                $request,
                $membership,
                'Membership pushed to the till. It activates once the payment is taken there.'
            );
        }

        $systemNote = 'Payment due on the member account. The kiosk collects it at sign-in.';
        $options['notes'] = trim(($staffNotes !== '' ? $staffNotes."\n\n" : '').$systemNote);
        // Placeholder method: the kiosk payment overwrites it when the member pays.
        $options['payment_method'] = 'card';
        // Deferred with no explicit status leaves the membership pending, which
        // the kiosk sign-in flow picks up as "membership unpaid".
        $options['defer_activation'] = true;

        $membership = $this->membershipService->createMembership($user, $plan, $options);

        return $this->storeSuccessResponse(
            $request,
            $membership,
            "Membership pushed to the member's account. The kiosk asks them to pay when they next sign in."
        );
    }

    /**
     * Queue the sale on the POS till's pending list, mirroring the kiosk
     * registration handoff so the existing recall + finalize flow activates
     * the membership once payment is taken.
     */
    private function createTillHandoffTransaction(Request $request, User $user, MembershipPlan $plan, Membership $membership): void
    {
        $items = [[
            'product_id' => null,
            'membership_plan_id' => (int) $plan->id,
            'name' => 'Membership - '.$plan->name,
            'item_type' => 'membership',
            'quantity' => 1,
            'unit_price' => (float) $plan->price,
            'tax_rate' => 0,
            'description' => 'Staff membership sale handoff to the till.',
        ]];

        $payload = [
            'status' => 'pending_recall',
            'customer_name' => (string) $user->name,
            'customer_email' => (string) $user->email,
            'customer_id' => (int) $user->id,
            'membership_id' => (int) $membership->id,
            'membership_plan_id' => (int) $plan->id,
            'items' => $items,
            'origin' => 'staff_membership_sale',
            'created_at' => now()->toIso8601String(),
        ];

        $this->transactionService->createTransaction(
            gymId: (int) $membership->gym_id,
            customerId: (int) $user->id,
            items: $items,
            staffId: (int) $request->user()->id,
            options: [
                'membership_id' => (int) $membership->id,
                'source' => 'kiosk_pending_recall',
                'status' => 'awaiting_reception_payment',
                'notes' => 'Pending payment at the till (staff membership sale).',
                'staff_notes' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]
        );
    }

    private function storeSuccessResponse(Request $request, Membership $membership, string $message): RedirectResponse|JsonResponse
    {
        if ($request->wantsJson()) {
            session()->flash('success', $message);

            return response()->json(['redirect' => route('memberships.show', $membership)]);
        }

        return redirect()
            ->route('memberships.show', $membership)
            ->with('success', $message);
    }

    /**
     * Change a membership plan.
     */
    public function changePlan(Request $request, Membership $membership): RedirectResponse|JsonResponse
    {
        if ($membership->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        $validated = $request->validate([
            'new_plan_id' => ['required', 'integer', 'exists:membership_plans,id'],
            'immediate' => ['boolean'],
        ]);

        $newPlan = MembershipPlan::where('id', $validated['new_plan_id'])
            ->where('gym_id', $membership->gym_id)
            ->firstOrFail();

        try {
            $this->membershipService->changePlan(
                $membership,
                $newPlan,
                $validated['immediate'] ?? true
            );

            if ($request->wantsJson()) {
                return response()->json(['message' => 'Membership plan changed successfully.']);
            }

            return back()->with('success', 'Membership plan changed successfully.');
        } catch (MembershipException $e) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Live card and auto-renewal details from Stripe for the membership page.
     * Loaded after the page so a slow Stripe never holds the page up.
     */
    public function stripeCard(Request $request, Membership $membership, MembershipStripeCardPayload $cardPayload): JsonResponse
    {
        if ($membership->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        TenantContext::applyGymTimezoneByGymId((int) $membership->gym_id);

        return response()->json($cardPayload->live($membership));
    }

    /**
     * Toggle auto-renew for a membership (billing snapshot switch).
     */
    public function updateAutoRenew(Request $request, Membership $membership): JsonResponse
    {
        if ($membership->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        if ($membership->isCancelled() || $membership->isExpired()) {
            return response()->json(['message' => 'Auto-renew cannot be changed on a cancelled or expired membership.'], 422);
        }

        $validated = $request->validate([
            'auto_renew' => ['required', 'boolean'],
        ]);

        // Same rules as the member's own switch: contracts inside their term
        // and plans the gym has fixed cannot be changed, and turning renewal
        // off stops any Direct Debit or card subscription still collecting.
        $result = app(MembershipRenewalPreferenceService::class)->setMode(
            $membership,
            $validated['auto_renew'] ? Membership::RENEWAL_MODE_AUTOMATIC : Membership::RENEWAL_MODE_AT_GYM,
            MembershipRenewalPreferenceService::SOURCE_STAFF,
        );

        $membership->refresh();

        $message = $membership->auto_renew
            ? ($result['needs_payment_method']
                ? 'Auto-renew enabled. The member has been emailed to add a card or Direct Debit.'
                : 'Auto-renew enabled.')
            : 'Auto-renew disabled. The member pays at the gym when their membership is next due.';

        // Turning auto-renew on for a membership cancelled at the end of its
        // period takes the cancellation back. Say so, or staff can undo a
        // cancellation without knowing.
        if (! empty($result['cancellation_withdrawn'])) {
            $membership->loadMissing('membershipPlan');
            $chargeDate = $membership->next_billing_date?->format('j M Y');
            $charged = ! $result['needs_payment_method']
                && $chargeDate !== null
                && MembershipRenewalChargeService::renewalPrice($membership, $membership->membershipPlan) > 0;

            $message = 'Cancellation withdrawn. '.($charged
                ? "Auto-renew enabled; the member will be charged on {$chargeDate}."
                : $message);
        }

        return response()->json([
            'autoRenew' => (bool) $membership->auto_renew,
            'renewalSourceLabel' => app(MembershipRenewalPreferenceService::class)->sourceLabel($membership),
            'needsPaymentMethod' => (bool) $result['needs_payment_method'],
            'cancellationWithdrawn' => ! empty($result['cancellation_withdrawn']),
            'message' => $message,
        ]);
    }

    /**
     * Staff took a missed membership payment by hand (cash, card on the desk
     * terminal, bank transfer) or are waiving it: the member is paid up again
     * and any queued retry is withdrawn.
     */
    public function recordOutstandingPayment(Request $request, Membership $membership): JsonResponse
    {
        if ($membership->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        if (!$membership->isPastDue()) {
            return response()->json(['message' => 'Nothing is outstanding on this membership.'], 422);
        }

        $validated = $request->validate([
            'method' => ['required', 'in:cash,card,bank_transfer,waived'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $waived = $validated['method'] === 'waived';

        // Waiving writes off money the gym is owed, which is the owner's or a
        // manager's call; the desk can only record money actually taken.
        if ($waived && ! $request->user()->can('manage-settings')) {
            abort(403, 'Only the owner or a manager can waive an unpaid period.');
        }

        $billingState = app(MembershipBillingStateService::class);
        $open = $billingState->latestOpenRecurringPayment($membership);
        $membership->loadMissing('membershipPlan');

        // processed_by is not mass-assignable, so a plain create() dropped it
        // and the payment showed as recorded by "System".
        $payment = Payment::query()->forceCreate([
            'gym_id' => (int) $membership->gym_id,
            'membership_id' => (int) $membership->id,
            'user_id' => (int) $membership->user_id,
            'payment_method' => $waived ? 'cash' : $validated['method'],
            'payment_provider' => 'manual',
            'amount' => $waived ? 0.0 : (float) ($open?->amount ?? $membership->membershipPlan?->price ?? 0),
            'currency' => strtoupper((string) ($open?->currency ?: $membership->membershipPlan?->currency ?: 'GBP')),
            'status' => 'succeeded',
            'processed_at' => now(),
            'processed_by' => $request->user()->id,
            'is_recurring' => true,
            'metadata' => array_filter([
                'source' => $waived ? 'staff_waived_period' : 'staff_recorded_payment',
                'note' => trim((string) ($validated['note'] ?? '')) ?: null,
                'recorded_by_user_id' => $request->user()->id,
            ]),
        ]);

        $billingState->settleOutOfBand($membership, $payment);

        AuditLog::log(
            $membership,
            AuditLog::EVENT_UPDATED,
            ['billing_state' => Membership::BILLING_PAST_DUE],
            ['billing_state' => Membership::BILLING_OK],
            $waived ? 'Unpaid period waived by staff' : 'Missed payment recorded by staff ('.$validated['method'].')'
        );

        return response()->json([
            'message' => $waived ? 'Unpaid period waived. The member can sign in again.' : 'Payment recorded. The member can sign in again.',
        ]);
    }

    /**
     * Update the staff notes shown on the membership detail page.
     */
    public function updateNotes(Request $request, Membership $membership): JsonResponse
    {
        if ($membership->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $membership->update(['notes' => $validated['notes'] ?? null]);

        return response()->json([
            'notes' => (string) ($membership->notes ?? ''),
            'updatedLabel' => $membership->updated_at?->format('M j, Y g:i A'),
            'message' => 'Notes saved.',
        ]);
    }

    /**
     * Renew a membership.
     */
    public function renew(Request $request, Membership $membership): RedirectResponse|JsonResponse
    {
        if ($membership->gym_id !== $request->user()->gym_id) {
            abort(404);
        }

        // Their Direct Debit or card takes the period by itself. A GoCardless
        // renewal here started a second Direct Debit for the same period.
        if ($refusal = app(MembershipRenewalChargeService::class)->inPersonPaymentRefusal($membership)) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $refusal->getMessage()], 422);
            }

            return back()->with('error', $refusal->getMessage());
        }

        if ($this->canUseGoCardlessRenewal($membership)) {
            // GoCardless can refuse or be unreachable. Staff are told, as
            // when selling a Direct Debit membership, instead of a 500.
            try {
                $intent = $this->goCardlessBillingService->startMemberRenewal(
                    $membership,
                    $request->getSchemeAndHttpHost(),
                    [
                        'surface' => 'staff_portal',
                        'return_path' => route('memberships.show', $membership, absolute: false),
                    ]
                );
            } catch (\Throwable $e) {
                report($e);
                $intent = null;
            }

            $authorisationUrl = $intent?->metadata['authorisation_url'] ?? null;
            if (is_string($authorisationUrl) && $authorisationUrl !== '') {
                if ($request->wantsJson()) {
                    return response()->json(['redirect' => $authorisationUrl]);
                }

                return redirect()->away($authorisationUrl);
            }

            $message = 'Unable to start the GoCardless renewal flow right now.';

            if ($request->wantsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->with('error', $message);
        }

        if (!($request->user()?->gym?->hasFeature('epos') ?? false)) {
            $message = 'Renewals are taken at the till, and your package does not include it. Upgrade your plan to renew a membership over the counter.';

            if ($request->wantsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return back()->with('error', $message);
        }

        // Renewals go through the till so access is only restored once the
        // payment is recorded. The till reads this parameter at boot, puts the
        // member and their renewal line on the sale, and sends the membership
        // id back with the payment so the row is EXTENDED rather than a second
        // one written — see App\Services\Pos\PosTillDeepLink. /pos rather than
        // a named register: a gym with one till goes straight through, and a
        // gym with several is asked which one first.
        $tillUrl = route('pos.index', ['renew_membership_id' => $membership->id]);

        if ($request->wantsJson()) {
            return response()->json(['redirect' => $tillUrl]);
        }

        return redirect()->to($tillUrl);
    }

    private function canUseGoCardlessRenewal(Membership $membership): bool
    {
        if (strtolower((string) $membership->payment_method) !== 'direct_debit') {
            return false;
        }

        $connected = GymPaymentConnection::existsForGym($membership->gym_id, 'gocardless', 'connected');

        if (!$connected) {
            return false;
        }

        $profile = MemberBillingProfile::findForGymMember($membership->gym_id, $membership->user_id);

        return !$profile || !$profile->action_required;
    }

    private function hasConnectedGoCardless(int $gymId): bool
    {
        return GymPaymentConnection::existsForGym($gymId, 'gocardless', 'connected');
    }
}
