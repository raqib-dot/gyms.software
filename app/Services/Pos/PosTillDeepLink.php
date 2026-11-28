<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\User;
use App\Services\MembershipRenewalChargeService;
use Illuminate\Http\Request;

/**
 * What a link into the till asked it to do.
 *
 * Staff reach the till from two places that already know what the cashier is
 * about to ring up: the dashboard's low-stock tiles, which want the shop in
 * front of them, and the memberships page's "renew on the till" button, which
 * knows exactly whose membership and on which plan. Both arrive as query
 * parameters on /pos, and this turns them into the facts the register needs —
 * server-side, because only the server can say whether that membership belongs
 * to this gym and what its plan costs.
 *
 * The result rides the page as one `data-pos-deep-link` attribute. The till
 * reads it once at boot and then clears the query string, so a reload does not
 * ring the renewal up a second time.
 */
class PosTillDeepLink
{
    /**
     * The query keys a link into the till may carry. Used to forward them
     * through the register chooser's redirect, so a gym with one till does not
     * lose the deep link on the way to it.
     */
    public const QUERY_KEYS = ['open', 'renew_membership_id'];

    /**
     * Screens a link may ask for by name. An allowlist, not a pass-through: a
     * crafted URL should not be able to drive the till to an arbitrary screen.
     */
    private const OPENABLE = ['products'];

    /**
     * The deep-link parameters on this request, ready to be handed to a
     * redirect. Absent keys stay absent so a plain /pos redirect stays plain.
     *
     * @return array<string, string>
     */
    public static function queryFrom(Request $request): array
    {
        $carried = [];

        foreach (self::QUERY_KEYS as $key) {
            $value = $request->query($key);

            if (is_string($value) && trim($value) !== '') {
                $carried[$key] = trim($value);
            }
        }

        return $carried;
    }

    /**
     * What this request is asking the till to open, or null when it is an
     * ordinary visit and the till should just start where it always does.
     *
     * @return array{open: string|null, renewal: array<string, mixed>|null, problem: string|null}|null
     */
    public function resolve(Gym $gym, Request $request): ?array
    {
        $open = (string) $request->query('open', '');
        $open = in_array($open, self::OPENABLE, true) ? $open : null;

        $membershipId = (int) $request->query('renew_membership_id', 0);

        if ($open === null && $membershipId <= 0) {
            return null;
        }

        [$renewal, $problem] = $membershipId > 0
            ? $this->renewal($gym, $membershipId)
            : [null, null];

        return [
            'open' => $open,
            'renewal' => $renewal,
            'problem' => $problem,
        ];
    }

    /**
     * The member and the line a renewal puts on the sale.
     *
     * The membership id comes off a URL, so it is looked up against this gym
     * rather than trusted: the global scope does nothing for a software admin,
     * and a staff member who edits the number in the address bar must not be
     * able to renew another gym's member.
     *
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    private function renewal(Gym $gym, int $membershipId): array
    {
        $membership = Membership::query()
            ->withoutGlobalScopes()
            ->where('id', $membershipId)
            ->where('gym_id', (int) $gym->id)
            ->with(['user', 'membershipPlan'])
            ->first();

        if (! $membership instanceof Membership) {
            return [null, 'That membership is not one of this gym\'s, so it cannot be renewed here.'];
        }

        $plan = $membership->membershipPlan;
        $member = $membership->user;

        if ($plan === null || ! $member instanceof User) {
            return [null, 'That membership has no plan or no member on it, so the till cannot price a renewal.'];
        }

        // Said before the sale is rung up, so a card is not charged at the
        // reader only for the till to refuse the renewal after.
        if ($refusal = app(MembershipRenewalChargeService::class)->inPersonPaymentRefusal($membership)) {
            return [null, $refusal->getMessage()];
        }

        return [[
            'membership_id' => (int) $membership->id,
            'customer' => $this->customerBlock($member),
            'line' => [
                'membership_plan_id' => (int) $plan->id,
                // Named on the receipt the way the kiosk till named it, so a
                // gym's takings read the same whichever till took the money.
                'name' => 'Membership renewal - '.$plan->name,
                'unit_price' => round((float) $plan->price, 2),
                'quantity' => 1,
            ],
        ], null];
    }

    /**
     * The member, in the shape the cart attaches one in.
     *
     * Same keys and same reason as the block a recalled held bill carries
     * (App\Http\Controllers\Pos\PosOrdersController::customerBlock): without
     * `member_pricing` the till quotes the walk-in price on the rest of the
     * basket while the server rings the member price.
     *
     * @return array<string, mixed>
     */
    private function customerBlock(User $member): array
    {
        $current = $member->getCurrentMembership();

        return [
            'id' => (int) $member->id,
            'name' => trim((string) $member->first_name.' '.(string) $member->last_name),
            'phone' => $member->phone ? (string) $member->phone : null,
            'email' => $member->email ? (string) $member->email : null,
            'member_pricing' => [
                // A day pass whose day has gone gets no member price (see
                // User::hasActiveMembership), so it must not here either.
                'active' => $current !== null && $member->hasActiveMembership(),
                'plan_discount_percentage' => round(
                    (float) ($current?->membershipPlan?->epos_discount_percentage ?? 0),
                    2
                ),
            ],
        ];
    }
}
