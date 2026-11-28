<?php

declare(strict_types=1);

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Admin\ReadsScalarQueryInput;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesPosContext;
use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\PosRegister;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use App\Services\MemberCredentialsEmailService;
use App\Services\MembershipRenewalChargeService;
use App\Support\MemberQrPayload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Putting a member on the sale: search, scan, quick sign-up and their details.
 *
 * "Customer" on the till means a member of this gym. There is no separate
 * customer record, so everything here reads and writes the users table.
 *
 * The gym is named explicitly on every request rather than left to the tenant
 * scope, which applies nothing at all for a software admin.
 */
class PosCustomersController extends Controller
{
    use ReadsScalarQueryInput;
    use ResolvesPosContext;

    /** Sales in these states are money the member actually spent. */
    private const SPENT_STATUSES = ['completed'];

    /** What the past-sales list shows: anything that was rung up and paid. */
    private const HISTORY_STATUSES = ['completed', 'refunded', 'partially_refunded'];

    private const SEARCH_LIMIT = 20;

    private const RECENT_LIMIT = 12;

    private const HISTORY_LIMIT = 8;

    private const USUAL_LIMIT = 6;

    /**
     * Find a member to put on the sale.
     *
     * `?q=` searches name, member number, email and phone. `?recent=1` is the
     * idle state of the modal: members who bought here lately, topped up with
     * the newest members so a gym that has only just opened still sees tiles.
     */
    public function search(Request $request, int|string $register): JsonResponse
    {
        [$gym] = $this->till($request, $register);

        $term = trim($this->scalarInput($request, 'q'));
        $wantsRecent = $request->boolean('recent') || $term === '';

        if ($wantsRecent) {
            $members = $this->recentMembers($gym);
        } else {
            if (mb_strlen($term) < 2) {
                return $this->posOk(['results' => []]);
            }

            $members = $this->searchMembers($gym, $term);
        }

        return $this->posOk([
            'results' => $this->rowsFor($gym, $members),
            'mode' => $wantsRecent ? 'recent' : 'search',
        ]);
    }

    /**
     * Everything the member panel shows: who they are, what they have bought,
     * what their membership entitles them to and anything still owed.
     */
    public function detail(Request $request, int|string $register, int|string $customer): JsonResponse
    {
        [$gym] = $this->till($request, $register);

        $member = $this->findMember($gym, (int) $customer);
        if (! $member instanceof User) {
            return $this->posFail('That member is not on this gym.', 404);
        }

        $stats = $this->saleStatsFor($gym, [(int) $member->id])->get((int) $member->id);
        $payload = $this->customerRow($member, $stats);

        $payload['recent_orders'] = $this->recentOrders($gym, $member);
        $payload['popular_items'] = $this->popularItems($gym, $member);
        $payload['membership'] = $this->membershipSummary($member);
        $payload['epos_discount'] = $this->memberDiscountPercentage($member);
        $payload['visits'] = $this->visitSummary($gym, $member);
        $payload['balance'] = $this->outstandingBalance($gym, $member);
        $payload['till_payment_refusal'] = $this->tillPaymentRefusal($member);

        return $this->posOk(['customer' => $payload]);
    }

    /**
     * Add a walk-in as a member without leaving the sale.
     *
     * A name is all the cashier has to type. If the phone or email already
     * belongs to somebody here we attach that record instead of writing a
     * second copy of the same person.
     */
    public function quickCreate(Request $request, int|string $register): JsonResponse
    {
        [$gym, , $staff] = $this->till($request, $register);

        if (! Gate::forUser($staff)->allows('manage-members')) {
            return $this->posFail('You cannot add members. Ask a manager to add them.', 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'phone' => ['nullable', 'string', 'max:64'],
            'email' => ['nullable', 'email:rfc', 'max:191'],
        ], [
            'name.required' => 'Type the member\'s name.',
            'email.email' => 'That email address does not look right.',
        ]);

        $name = trim((string) $validated['name']);
        $phone = trim((string) ($validated['phone'] ?? ''));
        $email = trim((string) ($validated['email'] ?? ''));

        $existing = $this->matchExistingMember($gym, $phone, $email);
        if ($existing instanceof User) {
            return $this->posOk([
                'customer' => $this->customerRow($existing, $this->saleStatsFor($gym, [(int) $existing->id])->get((int) $existing->id)),
                'matched_existing' => true,
            ]);
        }

        $limitMessage = $this->memberLimitReached($gym);
        if ($limitMessage !== null) {
            return $this->posFail($limitMessage, 422);
        }

        [$firstName, $lastName] = $this->splitName($name);
        $hasRealEmail = $email !== '';

        $member = new User;
        $member->forceFill([
            'gym_id' => (int) $gym->id,
            'role' => User::ROLE_MEMBER,
            'name' => $name,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $hasRealEmail ? $email : $this->placeholderEmail($gym),
            'phone' => $phone !== '' ? $phone : null,
            'password' => Hash::make(Str::random(32)),
            'is_active' => true,
            'approved_at' => now(),
            'approved_by' => (int) $staff->id,
            // Staff typed this in with the person standing there, the same
            // trust the front-desk member form already gets. Without it the
            // welcome email is held back by the recipient compliance gate.
            'email_verified_at' => $hasRealEmail ? now() : null,
            'notes' => 'Added at the till.',
        ]);
        $member->save();

        if ($hasRealEmail) {
            app(MemberCredentialsEmailService::class)->sendWelcome($member);
        }

        return $this->posOk([
            'customer' => $this->customerRow($member->refresh(), null),
            'matched_existing' => false,
        ]);
    }

    /**
     * Read a scanned member card.
     *
     * The card carries the same signed payload the door kiosk reads, so this
     * decodes it the same way. A barcode reader pointed at a printed member
     * number works too, which is what most desks actually do.
     */
    public function scanQr(Request $request, int|string $register): JsonResponse
    {
        [$gym] = $this->till($request, $register);

        $validated = $request->validate([
            'token' => ['required', 'string', 'max:512'],
        ], [
            'token.required' => 'Nothing was scanned.',
        ]);

        $scanned = trim((string) $validated['token']);
        $scanned = preg_replace('/\s+/', ' ', $scanned) ?? $scanned;

        $member = $this->memberFromScan($gym, $scanned);
        if (! $member instanceof User) {
            return $this->posFail('That scan did not match a member of this gym. Search for them by name instead.', 422);
        }

        return $this->posOk([
            'customer' => $this->customerRow($member, $this->saleStatsFor($gym, [(int) $member->id])->get((int) $member->id)),
        ]);
    }

    /**
     * Correct a member's name, phone or email from the till.
     */
    public function saveDetails(Request $request, int|string $register, int|string $customer): JsonResponse
    {
        [$gym, , $staff] = $this->till($request, $register);

        if (! Gate::forUser($staff)->allows('manage-members')) {
            return $this->posFail('You cannot change member details. Ask a manager.', 403);
        }

        $member = $this->findMember($gym, (int) $customer);
        if (! $member instanceof User) {
            return $this->posFail('That member is not on this gym.', 404);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'phone' => ['nullable', 'string', 'max:64'],
            'email' => [
                'nullable',
                'email:rfc',
                'max:191',
                Rule::unique('users', 'email')
                    ->ignore($member->id)
                    ->where(fn ($query) => $query->where('gym_id', (int) $gym->id)->whereNull('deleted_at')),
            ],
        ], [
            'name.required' => 'A member needs a name.',
            'email.email' => 'That email address does not look right.',
            'email.unique' => 'Another member here already uses that email address.',
        ]);

        $name = trim((string) $validated['name']);
        $phone = trim((string) ($validated['phone'] ?? ''));
        $email = trim((string) ($validated['email'] ?? ''));
        [$firstName, $lastName] = $this->splitName($name);

        $changes = [
            'name' => $name,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'phone' => $phone !== '' ? $phone : null,
        ];

        // Blanking the email would leave the row without one, and the column
        // does not allow that. An empty box means "leave it alone".
        if ($email !== '') {
            $changes['email'] = $email;
        }

        $member->forceFill($changes)->save();

        return $this->posOk([
            'customer' => $this->customerRow($member->refresh(), $this->saleStatsFor($gym, [(int) $member->id])->get((int) $member->id)),
        ]);
    }

    /**
     * The gym, the till and the person working it, or a refusal the register
     * can show as it is.
     *
     * @return array{0: Gym, 1: PosRegister, 2: User}
     */
    private function till(Request $request, int|string $register): array
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        $staff = $request->user();

        if (! $staff instanceof User || ! $this->canUseRegister($staff, $till)) {
            abort($this->posFail('You have not been added to this till. Ask a manager to add you.', 403));
        }

        return [$gym, $till, $staff];
    }

    /**
     * Members of this gym, named explicitly rather than left to the scope.
     */
    private function memberQuery(Gym $gym): Builder
    {
        return User::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->where('role', User::ROLE_MEMBER);
    }

    private function findMember(Gym $gym, int $memberId): ?User
    {
        if ($memberId <= 0) {
            return null;
        }

        return $this->memberQuery($gym)->find($memberId);
    }

    /**
     * @return Collection<int, User>
     */
    private function searchMembers(Gym $gym, string $term): Collection
    {
        $like = '%'.addcslashes($term, '%_\\').'%';
        $digits = preg_replace('/\D+/', '', $term) ?? '';

        return $this->memberQuery($gym)
            ->where(function (Builder $query) use ($like, $digits): void {
                $query->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('name', 'like', $like)
                    ->orWhereRaw("CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, '')) like ?", [$like])
                    ->orWhere('email', 'like', $like)
                    ->orWhere('member_number', 'like', $like);

                if (strlen($digits) >= 3) {
                    $query->orWhereRaw(
                        "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone, ''), ' ', ''), '-', ''), '(', ''), ')', ''), '+', '') like ?",
                        ['%'.$digits.'%']
                    );
                }
            })
            // gender is selected on purpose: the till narrows the plan list by
            // it, and a column left out reads null and shows every plan.
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->limit(self::SEARCH_LIMIT)
            ->get([
                'id', 'gym_id', 'first_name', 'last_name', 'name', 'email', 'phone',
                'member_number', 'gender', 'is_active', 'created_at',
            ]);
    }

    /**
     * Who to show before the cashier types anything: members who bought here
     * lately, then the newest members to fill the grid.
     *
     * @return Collection<int, User>
     */
    private function recentMembers(Gym $gym): Collection
    {
        $buyerIds = Transaction::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->whereNotNull('user_id')
            ->whereIn('status', self::SPENT_STATUSES)
            ->groupBy('user_id')
            ->orderByRaw('MAX(created_at) desc')
            ->limit(self::RECENT_LIMIT)
            ->pluck('user_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $members = $buyerIds === []
            ? collect()
            : $this->memberQuery($gym)->whereIn('id', $buyerIds)->get();

        $order = array_flip($buyerIds);
        $members = $members->sortBy(static fn (User $member): int => $order[(int) $member->id] ?? PHP_INT_MAX)->values();

        if ($members->count() >= self::RECENT_LIMIT) {
            return $members;
        }

        $newest = $this->memberQuery($gym)
            ->whereNotIn('id', $members->pluck('id')->all() ?: [0])
            ->orderByDesc('id')
            ->limit(self::RECENT_LIMIT - $members->count())
            ->get();

        return $members->concat($newest)->values();
    }

    /**
     * Sales figures for a set of members, in one query.
     *
     * @param  array<int, int>  $memberIds
     * @return Collection<int, object>
     */
    private function saleStatsFor(Gym $gym, array $memberIds): Collection
    {
        $memberIds = array_values(array_filter(array_map('intval', $memberIds)));
        if ($memberIds === []) {
            return collect();
        }

        return Transaction::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->whereIn('user_id', $memberIds)
            ->whereIn('status', self::SPENT_STATUSES)
            ->groupBy('user_id')
            ->selectRaw('user_id')
            ->selectRaw('COUNT(*) as order_count')
            ->selectRaw('SUM(total_amount) as total_spent')
            ->selectRaw('MAX(COALESCE(completed_at, created_at)) as last_order_at')
            ->get()
            ->keyBy(static fn ($row): int => (int) $row->user_id);
    }

    /**
     * @param  Collection<int, User>  $members
     * @return array<int, array<string, mixed>>
     */
    private function rowsFor(Gym $gym, Collection $members): array
    {
        $ids = $members->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $stats = $this->saleStatsFor($gym, $ids);
        $pricing = $this->memberPricingFor($ids);

        return $members
            ->map(fn (User $member): array => $this->customerRow(
                $member,
                $stats->get((int) $member->id),
                $pricing[(int) $member->id] ?? null,
            ))
            ->all();
    }

    /**
     * What each of these members pays in the shop, in one query.
     *
     * The register works a member price out for itself so the figure on the
     * Pay button is the figure the sale is rung at, and it needs the same two
     * facts Product::getPriceForUser uses: whether the membership is active,
     * and what the plan takes off the shop. Product-level member prices ride
     * the catalogue rows, not this.
     *
     * @param  array<int, int>  $memberIds
     * @return array<int, array{active: bool, plan_discount_percentage: float}>
     */
    private function memberPricingFor(array $memberIds): array
    {
        $memberIds = array_values(array_filter(array_map('intval', $memberIds)));
        if ($memberIds === []) {
            return [];
        }

        $pricing = [];

        Membership::query()
            ->withoutGlobalScope('gym')
            ->whereIn('user_id', $memberIds)
            ->where('status', 'active')
            ->with('membershipPlan')
            // Oldest first, so the latest start date is the one left standing —
            // the membership getCurrentMembership() would have picked.
            ->orderBy('start_date')
            ->get()
            ->each(function (Membership $membership) use (&$pricing): void {
                $plan = $membership->membershipPlan;
                $userId = (int) $membership->user_id;
                // A day pass whose day has gone does not make them a member
                // (User::hasActiveMembership), and like getCurrentMembership()
                // it is only picked when there is nothing else running.
                $lapsedPass = $membership->isLapsedOneOffPass();
                if ($lapsedPass && ($pricing[$userId]['active'] ?? false)) {
                    return;
                }

                $pricing[$userId] = [
                    'active' => ! $lapsedPass,
                    'plan_discount_percentage' => round((float) ($plan->epos_discount_percentage ?? 0), 2),
                ];
            });

        return $pricing;
    }

    /**
     * One member, in the shape the register reads everywhere: the chip, the
     * search tile and the attached-member card all take these keys.
     *
     * @return array<string, mixed>
     */
    private function customerRow(User $member, ?object $stats, ?array $memberPricing = null): array
    {
        $memberPricing ??= $this->memberPricingFor([(int) $member->id])[(int) $member->id] ?? null;

        $name = trim((string) $member->full_name);
        $phone = trim((string) ($member->phone ?? ''));
        $email = trim((string) ($member->email ?? ''));
        $lastOrderAt = $stats?->last_order_at;

        return [
            'id' => (int) $member->id,
            'name' => $name,
            'display_name' => $name,
            'first_name' => (string) ($member->first_name ?? ''),
            'last_name' => (string) ($member->last_name ?? ''),
            'phone' => $phone,
            'primary_phone' => $phone,
            'mobile_phone' => $phone,
            'email' => $email,
            'primary_email' => $email,
            'member_number' => (string) ($member->member_number ?? ''),
            // The till filters the plan list by this. Null means show them all.
            'gender' => $member->gender ? (string) $member->gender : null,
            'is_active' => (bool) $member->is_active,
            'order_count' => (int) ($stats->order_count ?? 0),
            'total_spent' => round((float) ($stats->total_spent ?? 0), 2),
            'last_order_at' => $lastOrderAt !== null ? $this->isoTime($lastOrderAt) : null,
            // What the register needs to price this member's basket the way
            // the sale will actually be rung up. Attach a member without it
            // and the Pay button quotes the walk-in price.
            'member_pricing' => [
                'active' => (bool) ($memberPricing['active'] ?? false),
                'plan_discount_percentage' => round((float) ($memberPricing['plan_discount_percentage'] ?? 0), 2),
            ],
        ];
    }

    /**
     * This member's last few sales, with their lines, so the cashier can ring
     * the same thing up again.
     *
     * @return array<int, array<string, mixed>>
     */
    private function recentOrders(Gym $gym, User $member): array
    {
        $sales = Transaction::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->where('user_id', (int) $member->id)
            ->whereIn('status', self::HISTORY_STATUSES)
            ->with(['items'])
            ->orderByDesc('id')
            ->limit(self::HISTORY_LIMIT)
            ->get();

        if ($sales->isEmpty()) {
            return [];
        }

        $productIds = $sales
            ->flatMap(static fn (Transaction $sale) => $sale->items->pluck('product_id'))
            ->filter()
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $stillOnSale = $productIds === []
            ? []
            : Product::query()
                ->withoutGlobalScope('gym')
                ->where('gym_id', (int) $gym->id)
                ->forPos()
                ->whereIn('id', $productIds)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

        return $sales->map(function (Transaction $sale) use ($stillOnSale): array {
            $items = $sale->items->map(static fn (TransactionItem $item): array => [
                'product_id' => $item->product_id !== null ? (int) $item->product_id : null,
                'product_name' => (string) $item->name,
                'sku' => (string) ($item->sku ?? ''),
                'quantity' => (int) $item->quantity,
                'unit_price' => round((float) $item->unit_price, 2),
                'line_total' => round((float) $item->line_total, 2),
            ])->values()->all();

            $reorderable = collect($items)
                ->contains(static fn (array $item): bool => $item['product_id'] !== null
                    && in_array($item['product_id'], $stillOnSale, true));

            return [
                'id' => (int) $sale->id,
                'status' => (string) $sale->status,
                'completed_at' => $this->isoTime($sale->completed_at ?? $sale->created_at),
                'total' => round((float) $sale->total_amount, 2),
                'item_count' => count($items),
                'reorderable' => $reorderable,
                'items' => $items,
            ];
        })->all();
    }

    /**
     * What this member buys most, limited to things still on sale so every
     * tile is one the cashier can actually tap.
     *
     * @return array<int, array<string, mixed>>
     */
    private function popularItems(Gym $gym, User $member): array
    {
        $rows = TransactionItem::query()
            ->joinedToGym((int) $gym->id)
            ->select('transaction_items.product_id')
            ->selectRaw('SUM(transaction_items.quantity) as total_quantity')
            ->selectRaw('COUNT(DISTINCT transaction_items.transaction_id) as order_count')
            ->selectRaw('AVG(transaction_items.unit_price) as avg_unit_price')
            ->where('transactions.user_id', (int) $member->id)
            ->whereIn('transactions.status', self::SPENT_STATUSES)
            ->whereNotNull('transaction_items.product_id')
            ->groupBy('transaction_items.product_id')
            ->orderByDesc('total_quantity')
            ->limit(self::USUAL_LIMIT)
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $products = Product::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->forPos()
            ->whereIn('id', $rows->pluck('product_id')->map(static fn ($id): int => (int) $id)->all())
            ->get(['id', 'name'])
            ->keyBy(static fn (Product $product): int => (int) $product->id);

        return $rows
            ->filter(static fn ($row): bool => $products->has((int) $row->product_id))
            ->map(static fn ($row): array => [
                'product_id' => (int) $row->product_id,
                'product_name' => (string) $products->get((int) $row->product_id)->name,
                'quantity' => (int) $row->total_quantity,
                'order_count' => (int) $row->order_count,
                'avg_unit_price' => round((float) $row->avg_unit_price, 2),
            ])
            ->values()
            ->all();
    }

    /**
     * The membership behind the member: what they are on, and until when.
     *
     * @return array<string, mixed>|null
     */
    private function membershipSummary(User $member): ?array
    {
        $membership = $member->memberships()
            ->with('membershipPlan')
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderByDesc('start_date')
            ->first();

        if (! $membership instanceof Membership) {
            return null;
        }

        $plan = $membership->membershipPlan;

        return [
            'id' => (int) $membership->id,
            'status' => (string) $membership->status,
            'is_active' => (string) $membership->status === 'active',
            'plan_name' => $plan ? (string) $plan->name : '',
            'start_date' => $this->isoTime($membership->start_date),
            'end_date' => $this->isoTime($membership->end_date),
        ];
    }

    /**
     * The plan this member must not pay for at the till, and why, or null
     * when the till may take the money. Their Direct Debit or saved card
     * takes the next period by itself. The ring-up refuses the sale too
     * (PosSaleService), but by then the card has been charged, so the till
     * reads this before it opens payment.
     *
     * @return array{membership_plan_id: int, message: string}|null
     */
    private function tillPaymentRefusal(User $member): ?array
    {
        // The membership a plan tile renews (PosSaleService::performRingUp).
        $membership = $member->getCurrentMembership();
        if (! $membership instanceof Membership) {
            return null;
        }

        $refusal = app(MembershipRenewalChargeService::class)->inPersonPaymentRefusal($membership);

        return $refusal === null ? null : [
            'membership_plan_id' => (int) $membership->membership_plan_id,
            'message' => $refusal->getMessage(),
        ];
    }

    /**
     * The shop discount this member gets, and where it comes from.
     *
     * Products can carry their own member price, which beats a percentage, so
     * this is the plan's figure only — the sale itself is priced product by
     * product by PosCartPricingService.
     *
     * @return array<string, mixed>
     */
    private function memberDiscountPercentage(User $member): array
    {
        $membership = $member->getCurrentMembership();
        $plan = $membership?->membershipPlan;
        $percentage = 0.0;

        if ($plan && (bool) ($plan->has_epos_discount ?? false)) {
            $percentage = round((float) ($plan->epos_discount_percentage ?? 0), 2);
        }

        return [
            'percentage' => $percentage,
            'plan_name' => $plan ? (string) $plan->name : '',
            // As the sale is priced: a lapsed day pass gets no member discount.
            'applies' => $percentage > 0 && $membership !== null && $member->hasActiveMembership(),
        ];
    }

    /**
     * How often they are in, which is the fastest way for a cashier to tell
     * a regular from somebody who joined and never came back.
     *
     * @return array<string, mixed>
     */
    private function visitSummary(Gym $gym, User $member): array
    {
        $base = CheckIn::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->where('user_id', (int) $member->id);

        $total = (clone $base)->count();
        $lastThirtyDays = (clone $base)->where('checked_in_at', '>=', now()->subDays(30))->count();
        $last = (clone $base)->orderByDesc('checked_in_at')->value('checked_in_at');

        return [
            'total' => $total,
            'last_30_days' => $lastThirtyDays,
            'last_visit_at' => $last !== null ? $this->isoTime($last) : null,
        ];
    }

    /**
     * Anything still owed on this member's account, the same sum the member
     * page shows.
     */
    private function outstandingBalance(Gym $gym, User $member): float
    {
        return round((float) Transaction::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $gym->id)
            ->where('user_id', (int) $member->id)
            ->whereIn('payment_status', ['pending', 'partial'])
            ->sum('amount_due'), 2);
    }

    /**
     * Who a scanned card belongs to.
     *
     * A member card carries the signed payload the door kiosk reads; a printed
     * member number carries nothing, so it is looked up as it is. Either way
     * the answer has to be a member of this gym.
     */
    private function memberFromScan(Gym $gym, string $scanned): ?User
    {
        if ($scanned === '') {
            return null;
        }

        $decoded = MemberQrPayload::decode($scanned);
        if (is_array($decoded)) {
            $memberId = (int) ($decoded['member_id'] ?? 0);
            $gymId = (int) ($decoded['gym_id'] ?? 0);

            if ($memberId <= 0 || $gymId !== (int) $gym->id) {
                return null;
            }

            return $this->findMember($gym, $memberId);
        }

        $code = trim($scanned);

        return $this->memberQuery($gym)
            ->where(function (Builder $query) use ($code): void {
                $query->where('member_number', $code);

                if (ctype_digit($code)) {
                    $query->orWhere('id', (int) $code);
                }
            })
            ->orderBy('id')
            ->first();
    }

    /**
     * The member this phone number or email already belongs to, if any.
     */
    private function matchExistingMember(Gym $gym, string $phone, string $email): ?User
    {
        if ($email !== '') {
            $byEmail = $this->memberQuery($gym)->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->first();
            if ($byEmail instanceof User) {
                return $byEmail;
            }
        }

        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) >= 6) {
            $byPhone = $this->memberQuery($gym)
                ->whereRaw(
                    "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone, ''), ' ', ''), '-', ''), '(', ''), ')', ''), '+', '') like ?",
                    ['%'.$digits]
                )
                ->orderBy('id')
                ->first();

            if ($byPhone instanceof User) {
                return $byPhone;
            }
        }

        return null;
    }

    /**
     * Whether this gym's package has room for another member.
     */
    private function memberLimitReached(Gym $gym): ?string
    {
        $maxMembers = $gym->packageLimit('max_members');
        if ($maxMembers === null) {
            return null;
        }

        $gymIds = [(int) $gym->id];
        if ($gym->gymNetwork && $gym->gymNetwork->share_dataset) {
            $gymIds = $gym->gymNetwork->gyms()->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        }

        $current = User::query()
            ->withoutGlobalScope('gym')
            ->whereIn('gym_id', $gymIds)
            ->where('role', User::ROLE_MEMBER)
            ->count();

        if ($current < $maxMembers) {
            return null;
        }

        return sprintf(
            'This gym is at its package limit of %d members, so nobody new can be added. Sell to them without a member on the sale, or upgrade the plan.',
            $maxMembers
        );
    }

    /**
     * An address for a member who gave none. The users table will not take an
     * empty one, and .invalid can never reach a real inbox.
     */
    private function placeholderEmail(Gym $gym): string
    {
        return sprintf('till-%d-%s@no-email.invalid', (int) $gym->id, Str::lower(Str::random(10)));
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = (string) array_shift($parts);
        $last = implode(' ', $parts);

        return [$first, $last];
    }

    private function isoTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return \Illuminate\Support\Carbon::parse($value)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }
}
