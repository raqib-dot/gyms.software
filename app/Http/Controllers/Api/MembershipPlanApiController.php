<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\MembershipController;
use App\Models\MembershipPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MembershipPlanApiController extends BaseApiController
{
    /**
     * List all membership plans for authenticated user's gym.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        
        $query = MembershipPlan::where('gym_id', $user->gym_id)
            ->withCount(['memberships as active_count' => fn($q) => $q->where('status', 'active')]);

        // Filter by active status
        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        // Filter by visibility
        if ($request->has('is_visible')) {
            $query->where('is_visible', $request->boolean('is_visible'));
        }

        // Filter by featured
        if ($request->has('is_featured')) {
            $query->where('is_featured', $request->boolean('is_featured'));
        }

        $plans = $query->orderBy('display_order')->get();

        return response()->json([
            'success' => true,
            'data' => $plans,
        ]);
    }

    /**
     * Store a new membership plan.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        // Only owners can create plans
        if (!in_array($user->role, ['gym_owner', 'software_admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized.',
            ], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'price' => ['required', 'numeric', 'min:0', 'max:'.MembershipController::MAX_PLAN_AMOUNT],
            'joining_fee' => ['nullable', 'numeric', 'min:0', 'max:'.MembershipController::MAX_PLAN_AMOUNT],
            'billing_period' => ['required', 'in:weekly,monthly,quarterly,bi_annual,biannual,semi_annual,semiannual,six_month,six_monthly,six_months,6_month,6_months,yearly,annual,per_session,session'],
            'billing_interval' => ['nullable', 'integer', 'min:1', 'max:12'],
            'duration_days' => ['nullable', 'integer', 'min:1', 'max:36500'],
            'auto_renew' => ['boolean'],
            'commitment_type' => ['nullable', 'in:rolling,contract,one_off'],
            'minimum_contract_months' => ['nullable', 'integer', 'min:1', 'max:60'],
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
            'display_order' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ]);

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

        if ($blocked = $this->planNeedsProviderMessage($user->gym, $validated)) {
            return response()->json(['success' => false, 'message' => $blocked], 422);
        }

        $validated['gym_id'] = $user->gym_id;
        // The gym's own currency, as on the Plans page: every charge reads the
        // plan's currency, so a fixed 'GBP' billed other gyms in pounds.
        $validated['currency'] = MembershipPlan::currencyForGym($user->gym);

        if (!array_key_exists('display_order', $validated) || $validated['display_order'] === null) {
            $validated['display_order'] = (MembershipPlan::where('gym_id', $validated['gym_id'])->max('display_order') ?? -1) + 1;
        }

        $plan = MembershipPlan::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Membership plan created successfully.',
            'data' => $plan,
        ], 201);
    }

    /**
     * Show membership plan details.
     */
    public function show(Request $request, MembershipPlan $plan): JsonResponse
    {
        $user = $request->user();

        // Ensure plan belongs to user's gym
        if ($plan->gym_id !== $user->gym_id) {
            return response()->json([
                'success' => false,
                'message' => 'Membership plan not found.',
            ], 404);
        }

        $plan->loadCount(['memberships as active_count' => fn($q) => $q->where('status', 'active')]);
        $plan->loadCount(['memberships as total_count']);

        return response()->json([
            'success' => true,
            'data' => $plan,
        ]);
    }

    /**
     * Update membership plan.
     */
    public function update(Request $request, MembershipPlan $plan): JsonResponse
    {
        $user = $request->user();

        // Ensure plan belongs to user's gym
        if ($plan->gym_id !== $user->gym_id) {
            return response()->json([
                'success' => false,
                'message' => 'Membership plan not found.',
            ], 404);
        }

        // Only owners can update plans
        if (!in_array($user->role, ['gym_owner', 'software_admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized.',
            ], 403);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'price' => ['sometimes', 'numeric', 'min:0', 'max:'.MembershipController::MAX_PLAN_AMOUNT],
            'joining_fee' => ['sometimes', 'numeric', 'min:0', 'max:'.MembershipController::MAX_PLAN_AMOUNT],
            'billing_period' => ['sometimes', 'in:weekly,monthly,quarterly,bi_annual,biannual,semi_annual,semiannual,six_month,six_monthly,six_months,6_month,6_months,yearly,annual,per_session,session'],
            'billing_interval' => ['nullable', 'integer', 'min:1', 'max:12'],
            'duration_days' => ['nullable', 'integer', 'min:1', 'max:36500'],
            'auto_renew' => ['boolean'],
            'commitment_type' => ['sometimes', 'in:rolling,contract,one_off'],
            'minimum_contract_months' => ['nullable', 'integer', 'min:1', 'max:60'],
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
            'audience' => ['sometimes', 'in:anyone,women,men'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ]);

        if (array_key_exists('billing_period', $validated)) {
            $validated['billing_period'] = MembershipPlan::normalizeBillingPeriod((string) $validated['billing_period']) ?? 'monthly';
        }

        if (array_key_exists('joining_fee', $validated)) {
            $validated['joining_fee'] = (float) ($validated['joining_fee'] ?? 0);
        }

        // Every rule here is optional, so a request that says nothing about who
        // the plan is for leaves that alone.
        if (array_key_exists('audience', $validated)) {
            $validated['audience'] = MembershipPlan::normalizeAudience($validated['audience']);
        }

        $effectiveBillingPeriod = MembershipPlan::normalizeBillingPeriod((string) ($validated['billing_period'] ?? $plan->billing_period)) ?? 'monthly';
        $effectiveCommitmentType = array_key_exists('commitment_type', $validated)
            ? MembershipPlan::normalizeCommitmentType((string) $validated['commitment_type'])
            : MembershipPlan::normalizeCommitmentType((string) $plan->commitment_type);

        if ($effectiveBillingPeriod === 'per_session') {
            $validated['auto_renew'] = false;
            $validated['billing_interval'] = 1;
            // Per-session plans are treated as same-day access windows.
            $validated['duration_days'] = null;
            $validated['commitment_type'] = MembershipPlan::COMMITMENT_ONE_OFF;
            $validated['minimum_contract_months'] = null;
        } else {
            if ($effectiveCommitmentType === MembershipPlan::COMMITMENT_ONE_OFF) {
                $effectiveCommitmentType = MembershipPlan::COMMITMENT_ROLLING;
                $validated['commitment_type'] = MembershipPlan::COMMITMENT_ROLLING;
                $validated['minimum_contract_months'] = null;
            }

            if (array_key_exists('commitment_type', $validated)) {
                $validated['commitment_type'] = $effectiveCommitmentType;
            }

            if ($effectiveCommitmentType === MembershipPlan::COMMITMENT_CONTRACT) {
                if (array_key_exists('minimum_contract_months', $validated) || array_key_exists('commitment_type', $validated)) {
                    $validated['minimum_contract_months'] = max(
                        1,
                        (int) ($validated['minimum_contract_months'] ?? $plan->minimum_contract_months ?? 12)
                    );
                }
            } elseif (array_key_exists('minimum_contract_months', $validated) || array_key_exists('commitment_type', $validated)) {
                $validated['minimum_contract_months'] = null;
            }
        }

        if ($blocked = $this->planNeedsProviderMessage($user->gym, $validated, $plan)) {
            return response()->json(['success' => false, 'message' => $blocked], 422);
        }

        if (
            ($validated['commitment_type'] ?? null) === MembershipPlan::COMMITMENT_CONTRACT
            && ! $plan->isContract()
            && $plan->hasCurrentMembers()
        ) {
            return response()->json([
                'success' => false,
                'message' => 'This plan has members on it, and a contract would hold them to a term they did not agree to. Copy the plan and make the copy a contract.',
            ], 422);
        }

        $plan->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Membership plan updated successfully.',
            'data' => $plan->fresh(),
        ]);
    }

    /**
     * Delete/deactivate membership plan.
     */
    public function destroy(Request $request, MembershipPlan $plan): JsonResponse
    {
        $user = $request->user();

        // Ensure plan belongs to user's gym
        if ($plan->gym_id !== $user->gym_id) {
            return response()->json([
                'success' => false,
                'message' => 'Membership plan not found.',
            ], 404);
        }

        // Only owners can delete plans
        if (!in_array($user->role, ['gym_owner', 'software_admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized.',
            ], 403);
        }

        // Check if plan has active memberships
        $activeCount = $plan->memberships()->where('status', 'active')->count();
        
        if ($activeCount > 0) {
            return response()->json([
                'success' => false,
                'message' => "Cannot delete plan with {$activeCount} active membership(s). Deactivate the plan instead.",
            ], 400);
        }

        // Soft delete
        $plan->delete();

        return response()->json([
            'success' => true,
            'message' => 'Membership plan deleted successfully.',
        ]);
    }

    /**
     * Get public membership plans (for member registration/purchase).
     */
    public function publicPlans(Request $request): JsonResponse
    {
        $gymId = $request->input('gym_id');

        if (!$gymId) {
            return response()->json([
                'success' => false,
                'message' => 'Gym ID is required.',
            ], 400);
        }

        $plans = MembershipPlan::where('gym_id', $gymId)
            ->where('is_active', true)
            ->where('is_visible', true)
            ->orderBy('display_order')
            ->orderBy('price')
            // No login here, so only what a gym's join page shows. The whole
            // row carried the live member count and cap for each plan.
            ->get([
                'id',
                'name',
                'slug',
                'description',
                'features',
                'price',
                'joining_fee',
                'currency',
                'billing_period',
                'billing_interval',
                'duration_days',
                'commitment_type',
                'minimum_contract_months',
                'audience',
                'is_featured',
                'badge_text',
                'badge_color',
            ]);

        return response()->json([
            'success' => true,
            'data' => $plans,
        ]);
    }

    /**
     * Why the gym cannot make this plan, or null. Contracts and "always
     * automatic" plans are charged without the member present, which a gym
     * with neither Stripe nor GoCardless connected cannot do. An existing
     * plan of that kind stays editable.
     *
     * @param  array<string, mixed>  $validated
     */
    private function planNeedsProviderMessage($gym, array $validated, ?MembershipPlan $existing = null): ?string
    {
        if ($gym && $gym->takesAutomaticPayments()) {
            return null;
        }

        $commitment = (string) ($validated['commitment_type'] ?? $existing?->commitment_type ?? MembershipPlan::COMMITMENT_ROLLING);
        $collection = (string) ($validated['renewal_collection'] ?? $existing?->renewal_collection ?? MembershipPlan::RENEWAL_COLLECTION_MEMBER_CHOICE);

        if ($commitment === MembershipPlan::COMMITMENT_CONTRACT && ! $existing?->isContract()) {
            return 'Contracts are paid by card or Direct Debit. Connect Stripe or GoCardless in Settings > Integrations, then try again.';
        }

        if (
            $commitment !== MembershipPlan::COMMITMENT_CONTRACT
            && $commitment !== MembershipPlan::COMMITMENT_ONE_OFF
            && $collection === MembershipPlan::RENEWAL_COLLECTION_AUTOMATIC
            && (! $existing || ! $existing->forcesAutomaticRenewal())
        ) {
            return 'Automatic payments need Stripe or GoCardless. Connect one in Settings > Integrations, or choose another way to pay.';
        }

        return null;
    }
}
