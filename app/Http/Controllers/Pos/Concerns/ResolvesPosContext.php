<?php

declare(strict_types=1);

namespace App\Http\Controllers\Pos\Concerns;

use App\Models\Gym;
use App\Models\PosRegister;
use App\Models\PosRegisterSession;
use App\Models\PosRegisterUser;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The gym, the till and the shift a POS request is about, resolved the same
 * way in every POS controller.
 *
 * The gym is always looked up from the signed-in user rather than left to the
 * global tenant scope. A software admin has no tenant bound at all, so the
 * scope applies nothing and a page written against it would show one grid full
 * of every gym's products. Naming the gym costs one query and removes the
 * whole class of problem.
 */
trait ResolvesPosContext
{
    /**
     * The gym this request belongs to.
     */
    protected function currentGym(Request $request): Gym
    {
        $gymId = (int) ($request->user()?->gym_id ?? 0);

        if ($gymId <= 0) {
            throw new NotFoundHttpException('No gym is selected.');
        }

        TenantContext::applyGymTimezoneByGymId($gymId);

        return Gym::query()->findOrFail($gymId);
    }

    /**
     * The till this request is about, checked against the gym.
     *
     * Route model binding alone is not enough: the binding runs through the
     * tenant scope, which does nothing for a software admin, so a till id from
     * another gym would resolve.
     */
    protected function posRegister(Request $request, PosRegister|int|string $register, ?Gym $gym = null): PosRegister
    {
        $gym = $gym ?? $this->currentGym($request);

        $resolved = $register instanceof PosRegister
            ? $register
            : PosRegister::query()->withoutGlobalScopes()->find((int) $register);

        if (! $resolved instanceof PosRegister || (int) $resolved->gym_id !== (int) $gym->id) {
            throw new NotFoundHttpException('That till was not found.');
        }

        return $resolved;
    }

    /**
     * The shift that is open on this till, if there is one.
     */
    protected function openShift(PosRegister $register): ?PosRegisterSession
    {
        return PosRegisterSession::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $register->gym_id)
            ->where('pos_register_id', (int) $register->id)
            ->whereNull('closed_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * That staff member's row on that till, if they have one.
     */
    protected function registerAccess(User $user, PosRegister $register): ?PosRegisterUser
    {
        return PosRegisterUser::query()
            ->withoutGlobalScopes()
            ->where('pos_register_id', (int) $register->id)
            ->where('user_id', (int) $user->id)
            ->first();
    }

    /**
     * Whether this person may work on this till at all. Owners, managers and
     * software admins may work on any till in their own gym; everybody else
     * needs to have been added to it.
     */
    protected function canUseRegister(User $user, PosRegister $register): bool
    {
        if ((int) $user->gym_id !== (int) $register->gym_id && ! $user->isSoftwareAdmin()) {
            return false;
        }

        if (PosRegisterUser::roleBypassesPivot($user->role)) {
            return true;
        }

        return $this->registerAccess($user, $register) !== null;
    }

    /**
     * Whether this person may take money off a sale.
     *
     * Check this on the server on every submit that carries a discount. The
     * till hides the button, but hiding a button stops nobody who can type a
     * request by hand.
     */
    protected function canDiscount(User $user, PosRegister $register): bool
    {
        if (PosRegisterUser::roleBypassesPivot($user->role)) {
            return true;
        }

        return (bool) $this->registerAccess($user, $register)?->can_discount;
    }

    /**
     * Whether this person may give money back.
     */
    protected function canRefund(User $user, PosRegister $register): bool
    {
        if (PosRegisterUser::roleBypassesPivot($user->role)) {
            return true;
        }

        return (bool) $this->registerAccess($user, $register)?->can_refund;
    }

    /**
     * A successful reply.
     *
     * Every POS endpoint answers the same shape: a plain JSON object with
     * `ok` and whatever that endpoint is for. The register reads `res.ok`,
     * `res.sale`, `res.customer` and so on straight off it, so nothing may be
     * wrapped in a `data` envelope.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function posOk(array $payload = [], int $status = 200): JsonResponse
    {
        return response()->json(['ok' => true] + $payload, $status);
    }

    /**
     * A reply that says what went wrong in words a receptionist can act on.
     *
     * The register shows `message` to the cashier, so write it for them: what
     * happened, and what to do about it.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function posFail(string $message, int $status = 422, array $payload = []): JsonResponse
    {
        return response()->json(['ok' => false, 'message' => $message] + $payload, $status);
    }

    /**
     * A field the till sends as a short piece of text, trimmed.
     *
     * For the fields no rule stands in front of. A body that puts a list or an
     * object there is read as nothing sent, because casting one to a string is
     * an error and the till would get a 500.
     */
    protected function stringInput(Request $request, string $key, string $default = ''): string
    {
        $value = $request->input($key, $default);

        return is_scalar($value) ? trim((string) $value) : $default;
    }
}
