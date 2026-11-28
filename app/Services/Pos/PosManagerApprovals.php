<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\PosRegister;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * A manager's PIN typed at the till to let a cashier do one thing they are not
 * set up to do.
 *
 * PosOperationsController::managerOverride writes the approval to audit_logs
 * when the manager types their PIN. The card checkout, the queued cash sale
 * (/sync), the refund and the void all read it back here, so every path keeps
 * the same rule. An approval counts when it is:
 *
 *   - for this till and for the cashier who asked for it,
 *   - for this kind of thing (a PIN typed for a discount is not a refund),
 *   - a few minutes old at most, and
 *   - not used yet.
 *
 * It is good for one action. It used to stay good for its whole five minutes,
 * so one PIN let a cashier take money off, or give money back on, as many
 * sales as they could ring up in that time. Using it writes spent_at onto the
 * approval row with a conditional update, so two requests at the same moment
 * cannot both use the same approval.
 *
 * The use is written onto the approval's own audit row, and giveBack() clears
 * it again so the approval can be used. So that the trail still shows an
 * approval that was taken and then handed back, giveBack() first adds a row
 * of its own (EVENT_GIVEN_BACK) saying what it had been used on. Rows are
 * only ever added for that, never changed.
 */
class PosManagerApprovals
{
    /** The audit event PosOperationsController::managerOverride writes. */
    public const EVENT = 'pos_manager_override';

    /** Written when an approval that was used is handed back by giveBack(). */
    public const EVENT_GIVEN_BACK = 'pos_manager_override_given_back';

    /** How long a manager's approval at the till stays good for. */
    public const WINDOW_MINUTES = 5;

    /**
     * How far a till's clock may be out from ours when a queued sale says
     * when it was rung up.
     */
    public const CLOCK_SKEW_MINUTES = 2;

    /**
     * A queued sale rung up longer ago than this cannot use an approval.
     *
     * The time comes from the till, so a made-up time can reach back to any
     * approval this cashier was given on this till and never used. The limit
     * keeps that close to the five minutes a card sale gets. A manager can
     * only approve while the till is online, so a queued sale this late means
     * the till went offline straight after the approval and stayed offline
     * for hours. That sale comes back as a conflict for a manager to look at.
     */
    public const QUEUED_SALE_LIMIT_HOURS = 4;

    /**
     * Which `context.scope` values the till sends with a manager PIN count as
     * approving each action. The register sends 'cart-discount' and
     * 'line-discount' from its discount screens.
     *
     * @var array<string, array<int, string>>
     */
    private const SCOPES = [
        'discount' => ['cart-discount', 'line-discount', 'discount'],
        'refund' => ['refund'],
        'void' => ['void'],
    ];

    /**
     * The discounts on a sale, the way the till asks a manager about them: one
     * for a discount on the whole cart, and one for each line with money
     * taken off. Each carries its kind (percent or amount) and figure, and a
     * line its product name, so it can be matched to the approval the till
     * asked for it.
     *
     * @param  array<string, mixed>  $input  PosSaleService::normaliseTillPayload()'s input
     * @return array<int, array{scope: string, type: string, value: float, name: string}>
     */
    public static function discountsOn(array $input): array
    {
        $discounts = [];

        $cartValue = round((float) ($input['discount_amount'] ?? 0), 2);
        if ($cartValue > 0) {
            $discounts[] = [
                'scope' => 'cart',
                'type' => (string) ($input['discount_type'] ?? '') === 'percentage' ? 'percent' : 'amount',
                'value' => $cartValue,
                'name' => '',
            ];
        }

        foreach ((array) ($input['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $percent = round((float) ($item['discount_percent'] ?? 0), 2);
            $amount = round((float) ($item['discount_amount'] ?? 0), 2);
            if ($percent <= 0 && $amount <= 0) {
                continue;
            }

            $discounts[] = [
                'scope' => 'line',
                'type' => $percent > 0 ? 'percent' : 'amount',
                'value' => $percent > 0 ? $percent : $amount,
                'name' => self::plainName($item['name'] ?? $item['product_name'] ?? ''),
            ];
        }

        return $discounts;
    }

    /**
     * Whether an unused approval is waiting, without using it.
     *
     * Parking a bill checks this: the bill is not sold yet, and the checkout
     * that sells it later is what uses the approval.
     *
     * @param  'discount'|'refund'|'void'  $action
     */
    public function has(Gym $gym, PosRegister $till, User $staff, string $action, ?CarbonInterface $rungUpAt = null): bool
    {
        return $this->waitingApprovals($gym, $till, $staff, $action, $rungUpAt) !== [];
    }

    /**
     * Use up the oldest approval waiting for a refund or a void, and say
     * which it was. An empty answer means there was nothing to use, so the
     * action must be refused.
     *
     * @param  'refund'|'void'  $action
     * @return array<int, int> the approval id used, to give back if the action does not happen
     */
    public function spend(Gym $gym, PosRegister $till, User $staff, string $action, string $usedFor): array
    {
        foreach ($this->waitingApprovals($gym, $till, $staff, $action, null) as $approval) {
            if ($this->claim($approval['id'], $usedFor, $gym, $till)) {
                return [$approval['id']];
            }
        }

        return [];
    }

    /**
     * Use up the approvals the till asked for the discounts on this sale, and
     * say which were used. An empty answer means there was nothing to use, so
     * the sale must be refused.
     *
     * Each discount uses the approval that was asked for it: the same kind of
     * discount (on the cart or on a line) for the same figure, and on a line
     * for the same product where the till said which. An approval that names
     * a different figure is left alone, because it was given for another
     * cart, such as a bill the cashier has parked. That bill still needs it
     * when it is sold. Counting discounts and taking that many approvals used
     * to let a small discount nobody approved take the parked bill's
     * approval, and the parked bill was then refused, after its card had
     * been charged.
     *
     * An approval that names no figure (older tills) fits any discount of its
     * kind. Among approvals that fit equally well, the oldest goes first.
     *
     * The till only asks a manager about some discounts, so a sale can carry
     * a discount no approval was asked for. As before, the sale goes through
     * when at least one approval was used for it. When none fits at all, for
     * instance because the cashier changed the figure after the manager
     * approved it, the oldest approval of the same kind is used, as before.
     *
     * $rungUpAt is for a sale that sat in the till's queue: when the till says
     * it was rung up. Only an approval given in the few minutes before then
     * counts, so a queued sale cannot take an approval the manager has just
     * given for the cart on the screen now.
     *
     * @param  array<string, mixed>  $input  PosSaleService::normaliseTillPayload()'s input
     * @return array<int, int> the approval ids used, to give back if the sale is not recorded
     */
    public function spendOnDiscounts(
        Gym $gym,
        PosRegister $till,
        User $staff,
        array $input,
        string $usedFor,
        ?CarbonInterface $rungUpAt = null
    ): array {
        $waiting = $this->waitingApprovals($gym, $till, $staff, 'discount', $rungUpAt);
        if ($waiting === []) {
            return [];
        }

        $discounts = self::discountsOn($input);
        $spent = [];
        $tried = [];

        foreach ($discounts as $discount) {
            foreach ($this->bestFirst($discount, $waiting) as $approvalId) {
                if (isset($tried[$approvalId])) {
                    continue;
                }
                $tried[$approvalId] = true;

                if ($this->claim($approvalId, $usedFor, $gym, $till)) {
                    $spent[] = $approvalId;
                    break;
                }
            }
        }

        if ($spent !== []) {
            return $spent;
        }

        // Nothing matched a discount on this sale. Fall back to the oldest
        // approval of a kind the sale carries.
        $kinds = array_values(array_unique(array_column($discounts, 'scope')));

        foreach ($waiting as $approval) {
            if (isset($tried[$approval['id']])) {
                continue;
            }

            $fits = $approval['scope'] === 'any' || $kinds === [] || in_array($approval['scope'], $kinds, true);
            if ($fits && $this->claim($approval['id'], $usedFor, $gym, $till)) {
                return [$approval['id']];
            }
        }

        return [];
    }

    /**
     * Put approvals back when the action they were used for did not happen,
     * so the cashier does not have to fetch the manager again for a sale that
     * was refused for some other reason.
     *
     * @param  array<int, int>  $approvalIds
     */
    public function giveBack(array $approvalIds): void
    {
        if ($approvalIds === []) {
            return;
        }

        try {
            // One transaction, so the trail never says an approval was handed
            // back while it is still spent. If any of it fails the approval
            // stays spent, which is the safe way round.
            DB::transaction(function () use ($approvalIds): void {
                $this->recordGivenBack($approvalIds);

                AuditLog::query()
                    ->withoutGlobalScopes()
                    ->whereKey($approvalIds)
                    ->update(['new_values->spent_at' => null]);

                AuditLog::query()
                    ->withoutGlobalScopes()
                    ->whereKey($approvalIds)
                    ->update(['new_values->spent_on' => null]);
            });
        } catch (\Throwable $e) {
            // Left spent: the cashier asks the manager again. That is the safe
            // way for this to fail.
            Log::warning('A manager approval at the till could not be given back.', [
                'approval_ids' => $approvalIds,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * One row per approval being handed back, saying what it was used on and
     * when, so clearing spent_at does not wipe that from the audit trail.
     *
     * A queued sale that keeps failing takes the same approval and hands it
     * back each time the till sends it again. The first time is written down;
     * the same approval handed back from the same kind of use again adds
     * nothing the trail does not already say, so it is not written again.
     *
     * @param  array<int, int>  $approvalIds
     */
    private function recordGivenBack(array $approvalIds): void
    {
        $approvals = AuditLog::query()
            ->withoutGlobalScopes()
            ->whereKey($approvalIds)
            ->where('event', self::EVENT)
            ->lockForUpdate()
            ->get(['id', 'gym_id', 'user_id', 'auditable_type', 'auditable_id', 'new_values']);

        foreach ($approvals as $approval) {
            $values = is_array($approval->new_values) ? $approval->new_values : [];
            if (($values['spent_at'] ?? null) === null) {
                continue;
            }

            $spentOn = (string) ($values['spent_on'] ?? '');

            $alreadyWritten = AuditLog::query()
                ->withoutGlobalScopes()
                ->where('gym_id', $approval->gym_id)
                ->where('event', self::EVENT_GIVEN_BACK)
                ->where('auditable_id', $approval->auditable_id)
                ->where('new_values->approval_id', (int) $approval->id)
                ->get(['id', 'new_values'])
                ->contains(function (AuditLog $row) use ($approval, $spentOn): bool {
                    $given = is_array($row->new_values) ? $row->new_values : [];

                    return (int) ($given['approval_id'] ?? 0) === (int) $approval->id
                        && (string) ($given['spent_on'] ?? '') === $spentOn;
                });

            if ($alreadyWritten) {
                continue;
            }

            AuditLog::query()->create([
                'gym_id' => $approval->gym_id,
                'user_id' => $approval->user_id,
                'auditable_type' => $approval->auditable_type,
                'auditable_id' => $approval->auditable_id,
                'event' => self::EVENT_GIVEN_BACK,
                'new_values' => [
                    'approval_id' => (int) $approval->id,
                    'approver_id' => (int) ($values['approver_id'] ?? 0),
                    'spent_at' => (string) $values['spent_at'],
                    'spent_on' => (string) ($values['spent_on'] ?? ''),
                    'given_back_at' => Carbon::now()->toIso8601String(),
                ],
                'notes' => 'Manager approval handed back because the action did not go through',
            ]);
        }
    }

    /**
     * Mark one approval as used. Only one request can turn spent_at from
     * empty to set, so an approval is never used twice however the requests
     * race.
     */
    private function claim(int $approvalId, string $usedFor, Gym $gym, PosRegister $till): bool
    {
        try {
            $claimed = AuditLog::query()
                ->withoutGlobalScopes()
                ->whereKey($approvalId)
                ->whereNull('new_values->spent_at')
                ->update(['new_values->spent_at' => Carbon::now()->toIso8601String()]);

            if ($claimed !== 1) {
                return false;
            }

            // What it was used on, for whoever reads the audit trail.
            AuditLog::query()
                ->withoutGlobalScopes()
                ->whereKey($approvalId)
                ->update(['new_values->spent_on' => mb_substr($usedFor, 0, 120)]);

            return true;
        } catch (\Throwable $e) {
            Log::warning('A manager approval at the till could not be marked as used.', [
                'gym_id' => (int) $gym->id,
                'pos_register_id' => (int) $till->id,
                'approval_id' => $approvalId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * The approvals that fit this discount, best fit first, oldest first
     * among equals. An approval for a different figure does not fit at all.
     *
     * @param  array{scope: string, type: string, value: float, name: string}  $discount
     * @param  array<int, array{id: int, scope: string, type: string|null, value: float|null, name: string}>  $waiting
     * @return array<int, int>
     */
    private function bestFirst(array $discount, array $waiting): array
    {
        $ranked = [];

        foreach ($waiting as $order => $approval) {
            if ($approval['scope'] !== $discount['scope'] && $approval['scope'] !== 'any') {
                continue;
            }

            $sameKind = $approval['scope'] === $discount['scope'];

            if ($approval['type'] === null || $approval['value'] === null) {
                // Says nothing about the figure: it fits, but after any
                // approval that names this figure.
                $rank = $sameKind ? 3 : 4;
            } elseif ($approval['type'] !== $discount['type'] || abs($approval['value'] - $discount['value']) >= 0.005) {
                continue;
            } elseif ($approval['name'] !== '' && $discount['name'] !== '' && $approval['name'] !== $discount['name']) {
                $rank = $sameKind ? 1 : 2;
            } else {
                $rank = $sameKind ? 0 : 2;
            }

            $ranked[] = [$rank, $order, $approval['id']];
        }

        usort($ranked, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_map(static fn (array $row): int => $row[2], $ranked);
    }

    /**
     * Unused approvals for this cashier, till and action, oldest first, with
     * what the till said each one was for.
     *
     * For a discount, scope is 'cart' or 'line' when the till said which, and
     * 'any' when it did not. Type and value are the discount the manager was
     * shown, or null when the till did not send them.
     *
     * @return array<int, array{id: int, scope: string, type: string|null, value: float|null, name: string}>
     */
    private function waitingApprovals(Gym $gym, PosRegister $till, User $staff, string $action, ?CarbonInterface $rungUpAt): array
    {
        $scopes = self::SCOPES[$action] ?? [];
        if ($scopes === []) {
            return [];
        }

        $window = $this->window($rungUpAt);
        if ($window === null) {
            return [];
        }

        try {
            $approvals = AuditLog::query()
                ->withoutGlobalScopes()
                ->where('gym_id', (int) $gym->id)
                ->where('event', self::EVENT)
                ->where('auditable_type', PosRegister::class)
                ->where('auditable_id', (int) $till->id)
                ->where('user_id', (int) $staff->id)
                ->whereNull('new_values->spent_at')
                ->whereBetween('created_at', $window)
                ->orderBy('id')
                ->limit(20)
                ->get(['id', 'new_values']);
        } catch (\Throwable) {
            return [];
        }

        $waiting = [];

        foreach ($approvals as $approval) {
            $values = is_array($approval->new_values) ? $approval->new_values : [];

            if ((int) ($values['requested_by_id'] ?? 0) !== (int) $staff->id) {
                continue;
            }

            $context = is_array($values['context'] ?? null) ? $values['context'] : [];
            $scope = strtolower(trim((string) ($context['scope'] ?? '')));

            // The register's own helper documents a context of
            // {discount: {...}} with no scope, so that shape counts too.
            if (! in_array($scope, $scopes, true) && ! ($scope === '' && array_key_exists($action, $context))) {
                continue;
            }

            $details = is_array($context[$action] ?? null) ? $context[$action] : $context;
            $value = $details['value'] ?? null;

            $waiting[] = [
                'id' => (int) $approval->id,
                'scope' => match ($scope) {
                    'cart-discount' => 'cart',
                    'line-discount' => 'line',
                    default => 'any',
                },
                'type' => match (strtolower(trim((string) ($details['type'] ?? '')))) {
                    'percent', 'percentage' => 'percent',
                    'amount', 'fixed' => 'amount',
                    default => null,
                },
                'value' => is_numeric($value) ? round((float) $value, 2) : null,
                'name' => self::plainName($context['product_name'] ?? ''),
            ];
        }

        return $waiting;
    }

    /**
     * A product name as the till sends it, trimmed and in lower case, for
     * comparing one with another.
     */
    private static function plainName(mixed $name): string
    {
        return is_string($name) ? mb_strtolower(trim($name)) : '';
    }

    /**
     * When an approval must have been given to count.
     *
     * Asked now (a card sale, a refund, a void): the last few minutes. For a
     * sale that waited in the till's queue: the few minutes before the till
     * says it was rung up, give or take a till clock that is a little out.
     * The till asks for the PIN before the sale is finished, so an approval
     * given after that belongs to a later cart. Null when no approval can
     * count: the sale was rung up too long ago.
     *
     * @return array{0: Carbon, 1: Carbon}|null
     */
    private function window(?CarbonInterface $rungUpAt): ?array
    {
        $now = Carbon::now();

        if ($rungUpAt === null) {
            return [$now->copy()->subMinutes(self::WINDOW_MINUTES), $now];
        }

        // Compared in the zone our own timestamps are written in. A time
        // ahead of ours is a till clock running fast: nothing was rung up
        // later than now.
        $at = Carbon::instance($rungUpAt)->setTimezone($now->getTimezone());
        if ($at->greaterThan($now)) {
            $at = $now->copy();
        }

        if ($at->lessThan($now->copy()->subHours(self::QUEUED_SALE_LIMIT_HOURS))) {
            return null;
        }

        $to = $at->copy()->addMinutes(self::CLOCK_SKEW_MINUTES);

        return [
            $at->copy()->subMinutes(self::WINDOW_MINUTES + self::CLOCK_SKEW_MINUTES),
            $to->greaterThan($now) ? $now->copy() : $to,
        ];
    }
}
