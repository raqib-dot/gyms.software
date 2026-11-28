<?php

declare(strict_types=1);

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesPosContext;
use App\Models\PosRegister;
use App\Models\User;
use App\Services\Pos\PosRegisterPagePayload;
use App\Services\Pos\PosTillDeepLink;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The till itself: the page the cashier works on.
 *
 * The page is a shell. Everything on screen is drawn by the register in
 * `resources/js/pos-register`, which reads its whole starting state off the
 * `data-pos-*` attributes this controller renders and then asks for the boot
 * snapshot. Those attribute names are the client's contract — see
 * `bootstrap.js` — so they are built in one place,
 * App\Services\Pos\PosRegisterPagePayload, rather than written by hand in the
 * view.
 */
class PosRegisterController extends Controller
{
    use ResolvesPosContext;

    public function __construct(
        private readonly PosRegisterPagePayload $payload,
        private readonly PosTillDeepLink $deepLink,
    ) {}

    /**
     * Which till? One goes straight through; several ask.
     */
    public function index(Request $request): View|RedirectResponse
    {
        $this->authorize('process-epos');

        $gym = $this->currentGym($request);
        $staff = $this->staff($request);

        $registers = PosRegister::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $gym->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->filter(fn (PosRegister $register): bool => $this->canUseRegister($staff, $register))
            ->values();

        if ($registers->count() === 1) {
            // Carry the deep link through. A gym with one till never sees this
            // chooser, so dropping the query here would quietly turn "renew on
            // the till" into an empty basket at the only till they have.
            return redirect()->route('pos.register', [
                'register' => (int) $registers->first()->id,
            ] + PosTillDeepLink::queryFrom($request));
        }

        // Several tills, so the cashier picks one. Whatever the link asked for
        // has to survive that choice, and it is worth saying on screen what
        // they are picking a till *for* — otherwise "renew on the till" lands
        // on a bare chooser with no sign it is still the renewal they clicked.
        $deepLink = $this->deepLink->resolve($gym, $request);

        return view('pos.index', [
            'gym' => $gym,
            'registers' => $registers,
            'canManageTills' => $this->canManageTills($staff),
            'deepLinkQuery' => PosTillDeepLink::queryFrom($request),
            'renewingMemberName' => (string) ($deepLink['renewal']['customer']['name'] ?? ''),
        ]);
    }

    /**
     * The register page.
     */
    public function show(Request $request, int|string $register): View|RedirectResponse
    {
        $this->authorize('process-epos');

        $gym = $this->currentGym($request);
        $staff = $this->staff($request);
        $till = $this->posRegister($request, $register, $gym);

        if (! $this->canUseRegister($staff, $till)) {
            abort(403, 'You have not been added to that till. Ask the gym owner to add you to it.');
        }

        if (! $till->is_active) {
            return redirect()
                ->route('pos.index')
                ->with('error', 'That till is switched off. Pick another one, or switch it back on in till settings.');
        }

        return view('pos.register', [
            'gym' => $gym,
            'register' => $till,
            'posMountAttributes' => $this->payload->mountAttributes(
                $gym,
                $till,
                $staff,
                $this->deepLink->resolve($gym, $request)
            ),
            'posBodyAttributes' => $this->payload->bodyAttributes($gym, $till),
        ]);
    }

    /**
     * A fresh CSRF token for a till that has been open all day.
     *
     * The register calls this after a 419 and retries the request it was in
     * the middle of, so a cashier never loses a sale to an expired token.
     */
    public function csrfToken(Request $request, int|string $register): JsonResponse
    {
        // Resolved so a till id from another gym still 404s, but deliberately
        // not checked against the till's staff list: the token is the same one
        // for the whole session, and a refusal here would break the retry the
        // cashier is waiting on rather than protect anything.
        $this->posRegister($request, $register, $this->currentGym($request));

        return $this->posOk([
            'csrf_token' => csrf_token(),
            // api.js accepts either key. Sending both costs nothing and means
            // an older cached bundle heals too.
            'token' => csrf_token(),
        ]);
    }

    /**
     * Whoever is signed in. The route is behind auth, so there is always one.
     */
    private function staff(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(403, 'Sign in before opening the till.');
        }

        return $user;
    }

    /**
     * Whether this person can add or change tills, which decides whether the
     * chooser offers them a way out of an empty list.
     */
    private function canManageTills(User $staff): bool
    {
        return $staff->isSoftwareAdmin()
            || $staff->hasDashboardCapability('settings.view');
    }
}
