<?php

declare(strict_types=1);

namespace App\Http\Controllers\Pos;

use App\Http\Controllers\Admin\ReadsScalarQueryInput;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\Concerns\ResolvesPosContext;
use App\Http\Middleware\SignInPosTerminal;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\PosCashMovement;
use App\Models\PosPrinter;
use App\Models\PosPrintJob;
use App\Models\PosRegister;
use App\Models\PosRegisterActiveSession;
use App\Models\PosRegisterSession;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use App\Notifications\PosManagerPinLockoutNotification;
use App\Services\GymLocalizationSettingsPayload;
use App\Services\GymStaffNotifier;
use App\Services\Pos\PosRefundTotals;
use App\Services\Pos\PosSnapshotService;
use App\Support\ClientIp;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

use function Illuminate\Support\defer;

/**
 * Running the till: signing on, the cash drawer, end of day, who has the till
 * open, and what needs attention.
 *
 * Two different things here are called a session and they are not the same:
 *
 *   pos_register_sessions         the SHIFT. One cashier, one till, from the
 *                                 float being counted in to the drawer being
 *                                 counted out. This is what the money hangs off.
 *   pos_register_active_sessions  one open BROWSER TAB holding the till, kept
 *                                 alive by a heartbeat. Taking this over closes
 *                                 a tab, not a shift.
 *
 * Every money figure on this page scopes on transactions.pos_register_session_id.
 * A sale that is rung up without that id is invisible to the end-of-day read and
 * the close will still happen, so the sale path has to keep forwarding it.
 */
class PosOperationsController extends Controller
{
    use ReadsScalarQueryInput;
    use ResolvesPosContext;

    /** Wrong PINs allowed before the till stops asking. */
    private const PIN_MAX_ATTEMPTS = 5;

    /** How long the till stops asking for. */
    private const PIN_LOCKOUT_SECONDS = 300;

    /** A till PIN is between these many digits. */
    private const PIN_MIN_DIGITS = 4;

    private const PIN_MAX_DIGITS = 8;

    /**
     * Wrong manager PINs one member of staff may type on one till, within
     * OVERRIDE_WINDOW_SECONDS, before that till stops asking them.
     *
     * A right manager PIN answers with the manager's name, so it has to be
     * slow to guess. It used to allow five tries per five minutes per till
     * and address, started again after every right PIN, which is well over a
     * thousand guesses a day.
     */
    private const OVERRIDE_MAX_WRONG = 5;

    private const OVERRIDE_WINDOW_SECONDS = 900;

    /**
     * How long the till stops asking each time: 5 minutes the first time,
     * 30 minutes each time after that on the same till in the same day.
     */
    private const OVERRIDE_LOCKOUT_SECONDS = [300, 1800];

    /**
     * Wrong manager PINs one member of staff may type in a day. A right PIN
     * takes none off. Only approvals stop: the cashier can still sell, and a
     * manager can still do the job signed in as themselves.
     *
     * Staff signed in as themselves are counted on all of the gym's tills
     * together. A paired tablet is counted on its own till: every tablet
     * signs in as the same till account, usually the owner's, so one count
     * for that account would let one counter stop approvals on every tablet
     * and on the owner's own login.
     */
    private const OVERRIDE_MAX_WRONG_PER_DAY = 15;

    /**
     * How long approvals stop once the day's wrong PINs reach
     * OVERRIDE_MAX_WRONG_PER_DAY, and again after each wrong PIN that day
     * after that. Four hours, not the rest of the day, so a gym whose counter
     * reached the cap is not without large discounts until tomorrow. That is
     * about twenty guesses a day on one till, so going through every 4-digit
     * PIN still takes over a year.
     */
    private const OVERRIDE_DAY_LOCKOUT_SECONDS = 14400;

    /**
     * Payment rows the till counts as money actually taken.
     *
     * A refund in full turns the original payment to `refunded`, but that money
     * was still taken when the sale was rung up. The refund comes off on its own
     * line, so leaving these out would take the same money off twice. The
     * negative ledger row a refund writes is also `refunded`; the queries below
     * leave those out by their refund_entry flag.
     */
    private const PAID_STATUSES = ['succeeded', 'completed', 'refunded'];

    /** See PosRefundTotals::SOLD_STATUSES. */
    private const SOLD_STATUSES = PosRefundTotals::SOLD_STATUSES;

    /**
     * Reasons the till gives for a drawer kick that is already on record: a
     * cash sale, or a movement it has just saved through /cash-drawer/event.
     * Any other kick is someone opening the drawer by hand, which is a no-sale.
     */
    private const DRAWER_KICK_RECORDED_REASONS = ['cash_sale', 'cash_event'];

    // =====================================================================
    // The shift
    // =====================================================================

    /**
     * Sign on to the till.
     *
     * The PIN checked is the signed-in staff member's own till PIN, not any
     * PIN that happens to belong to somebody in the gym. Getting through the
     * Laravel login is not enough on its own: the shift gate is what puts a
     * name against the money in the drawer.
     */
    public function authenticateShift(Request $request, string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            // Not length-checked here on purpose: whatever set the PIN decided
            // how long it is, and rejecting a PIN that was legitimately set
            // would lock a cashier out of their own till.
            'pin' => ['required', 'string', 'max:64'],
            'mode' => ['nullable', 'string', 'in:open,resume,takeover'],
            'opening_float' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'note' => ['nullable', 'string', 'max:240'],
        ], [
            'pin.required' => 'Enter your till PIN.',
            'opening_float.numeric' => 'Enter the opening float as a number, for example 50.00.',
        ]);

        $mode = (string) ($validated['mode'] ?? 'open');
        $throttleKey = $this->pinThrottleKey($request, 'shift', $till);

        if (RateLimiter::tooManyAttempts($throttleKey, self::PIN_MAX_ATTEMPTS)) {
            return $this->posFail($this->lockedOutMessage($throttleKey), 429, [
                'error' => 'pin_locked_out',
            ]);
        }

        if (! $this->canUseRegister($user, $till)) {
            return $this->posFail(
                'You have not been added to this till. Ask a manager to add you to it.',
                403,
                ['error' => 'no_access']
            );
        }

        $hash = (string) ($user->till_pin_hash ?? '');

        if ($hash === '') {
            // Staff set their own till PIN on their profile page, with their
            // password. Nobody else can set it for them.
            return $this->posFail(
                'You do not have a till PIN yet. Set one on your profile page, then try again.',
                403,
                ['error' => 'no_pin', 'set_pin_url' => route('profile.index').'#till-pin']
            );
        }

        if (! Hash::check((string) $validated['pin'], $hash)) {
            RateLimiter::hit($throttleKey, self::PIN_LOCKOUT_SECONDS);

            return $this->posFail('That PIN was not recognised.', 401, [
                'error' => 'invalid_pin',
                'attempts_remaining' => max(0, self::PIN_MAX_ATTEMPTS - RateLimiter::attempts($throttleKey)),
            ]);
        }

        RateLimiter::clear($throttleKey);

        $openingFloat = round((float) ($validated['opening_float'] ?? 0), 2);
        $note = trim((string) ($validated['note'] ?? ''));

        $outcome = DB::transaction(function () use ($gym, $till, $user, $mode, $openingFloat, $note) {
            $open = $this->lockOpenShift($gym, $till);

            // Nobody on the till: this person opens a shift, whatever mode the
            // gate thought it was in.
            if (! $open instanceof PosRegisterSession) {
                return ['session' => $this->openShiftFor($gym, $till, $user, $openingFloat, $note), 'event' => 'opened'];
            }

            // Their own shift, still running: pick it back up.
            if ((int) $open->opened_by_user_id === (int) $user->id) {
                if ($note !== '') {
                    $open->appendNote($note, $user);
                }

                return ['session' => $open, 'event' => 'resumed'];
            }

            if ($mode !== 'takeover') {
                return ['conflict' => $open];
            }

            // A handover closes the outgoing cashier's shift and opens a new
            // one. Folding both cashiers' takings into a single shift would
            // leave nobody accountable for either, which is the whole point of
            // a shift in the first place.
            $outgoingName = (string) ($open->openedBy?->name ?? 'the previous cashier');
            $closedAt = now();
            $summary = $this->buildShiftSummary($gym, $till, $open, null);
            $summary['closed_at'] = $this->iso($closedAt);
            $summary['duration_minutes'] = $this->durationMinutes($open->opened_at, $closedAt);

            $open->appendNote(sprintf('Taken over by %s.', (string) $user->name), $user);
            $open->forceFill([
                'closed_at' => $closedAt,
                'closed_by_user_id' => (int) $user->id,
                'expected_total' => $summary['expected_in_drawer'],
                'summary' => $summary,
            ])->save();

            // The cash does not leave the drawer at a handover, so the
            // incoming cashier starts on what the outgoing one should have had.
            $carriedFloat = round((float) $summary['expected_in_drawer'], 2);

            $session = $this->openShiftFor(
                $gym,
                $till,
                $user,
                $carriedFloat,
                $note !== '' ? $note : sprintf('Taken over from %s.', $outgoingName)
            );

            return ['session' => $session, 'event' => 'taken_over', 'previous' => $open];
        });

        if (isset($outcome['conflict'])) {
            /** @var PosRegisterSession $open */
            $open = $outcome['conflict'];
            $openedByName = (string) ($open->openedBy?->name ?? 'Another cashier');

            return $this->posFail(
                sprintf('%s has this till open. Take over to start your own shift.', $openedByName),
                409,
                [
                    'error' => 'takeover_required',
                    'opened_by_name' => $openedByName,
                    'opened_by_user_id' => $open->opened_by_user_id,
                ]
            );
        }

        /** @var PosRegisterSession $session */
        $session = $outcome['session'];

        $this->audit($request, $gym, $till, 'pos_shift_'.$outcome['event'], [
            'pos_register_session_id' => (int) $session->id,
            'opening_float' => (float) $session->opening_float,
            'previous_session_id' => isset($outcome['previous']) ? (int) $outcome['previous']->id : null,
        ]);

        return $this->posOk([
            'session' => $this->shiftPayload($session, $user),
            'user' => ['id' => (int) $user->id, 'name' => (string) $user->name],
            // What this cashier is allowed to do on this till. The ported
            // client gates discounts and refunds on its own constants and
            // fails open, so these are advisory here — the sale path is what
            // actually enforces them.
            'permissions' => [
                'can_discount' => $this->canDiscount($user, $till),
                'can_refund' => $this->canRefund($user, $till),
            ],
        ]);
    }

    /**
     * What has happened on the open shift so far. Nothing is changed and
     * nothing is closed — this is the read a manager takes at handover.
     */
    public function shiftActivity(Request $request, string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        $session = $this->openShift($till);

        $counts = [
            'sales' => 0, 'voids' => 0, 'refunds' => 0,
            'drops' => 0, 'pickups' => 0, 'paid_out' => 0, 'paid_in' => 0,
            'no_sale' => 0, 'holds' => 0, 'recalls' => 0,
        ];

        if (! $session instanceof PosRegisterSession) {
            return $this->posOk(['shift' => null, 'counts' => $counts, 'events' => []]);
        }

        $events = [];

        $sales = $this->shiftTransactions($gym, $session)
            ->with('staff:id,name')
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        foreach ($sales as $sale) {
            [$type, $label, $tone] = $this->describeSale($sale);

            if ($type === 'sale') {
                $counts['sales']++;
            } elseif ($type === 'void') {
                $counts['voids']++;
            } elseif ($type === 'refund') {
                $counts['refunds']++;
            } elseif ($type === 'hold') {
                $counts['holds']++;
            }

            if ((string) $sale->source === 'kiosk_pending_recall') {
                $counts['recalls']++;
            }

            $events[] = [
                'id' => 'sale-'.$sale->id,
                'type' => $type,
                'occurred_at' => $this->iso($sale->completed_at ?? $sale->created_at),
                'actor_name' => (string) ($sale->staff?->name ?? ''),
                'amount' => round((float) $sale->total_amount, 2),
                'label' => $label,
                'tone' => $tone,
            ];
        }

        $movements = PosCashMovement::query()
            ->where('gym_id', (int) $gym->id)
            ->where('pos_register_session_id', (int) $session->id)
            ->with('user:id,name')
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        foreach ($movements as $movement) {
            $key = match ((string) $movement->type) {
                PosCashMovement::TYPE_DROP => 'drops',
                PosCashMovement::TYPE_PICKUP => 'pickups',
                PosCashMovement::TYPE_PAID_OUT => 'paid_out',
                PosCashMovement::TYPE_PAID_IN => 'paid_in',
                default => 'no_sale',
            };
            $counts[$key]++;

            $events[] = [
                'id' => 'cash-'.$movement->id,
                'type' => (string) $movement->type,
                'occurred_at' => $this->iso($movement->occurred_at ?? $movement->created_at),
                'actor_name' => (string) ($movement->user?->name ?? ''),
                'amount' => round((float) $movement->amount, 2),
                'label' => $this->cashMovementLabel($movement),
                'tone' => in_array((string) $movement->type, PosCashMovement::TYPES_OUT, true) ? 'warn' : 'muted',
            ];
        }

        usort($events, static fn (array $a, array $b): int => strcmp((string) $b['occurred_at'], (string) $a['occurred_at']));

        return $this->posOk([
            'shift' => [
                'id' => (int) $session->id,
                'opened_at' => $this->iso($session->opened_at),
                'opened_by' => (string) ($session->openedBy?->name ?? ''),
                'opening_float' => round((float) $session->opening_float, 2),
            ],
            'counts' => $counts,
            'events' => array_slice($events, 0, 250),
        ]);
    }

    /**
     * Close the shift and hand back the end-of-day read in the same reply.
     *
     * The read is also written onto the shift row. A cashier who closes the
     * till and then dismisses the screen has to be able to look the figures up
     * the next morning without ringing anybody.
     */
    public function endDay(Request $request, string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        /** @var User $user */
        $user = $request->user();

        if (! $this->canUseRegister($user, $till)) {
            return $this->posFail('You have not been added to this till, so you cannot close it.', 403);
        }

        $validated = $request->validate([
            'closing_float' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'note' => ['nullable', 'string', 'max:240'],
        ], [
            'closing_float.numeric' => 'Enter the counted cash as a number, for example 245.50.',
        ]);

        // No figure at all is not the same as counting nothing: leaving it out
        // closes the shift without a count, and the board then shows what was
        // expected without calling the drawer short.
        $countedTotal = ($validated['closing_float'] ?? null) === null
            ? null
            : round((float) $validated['closing_float'], 2);
        $note = trim((string) ($validated['note'] ?? ''));

        $result = DB::transaction(function () use ($gym, $till, $user, $countedTotal, $note) {
            $session = $this->lockOpenShift($gym, $till);

            if (! $session instanceof PosRegisterSession) {
                return ['error' => 'No shift is open on this till, so there is nothing to close.'];
            }

            $openedBy = (int) $session->opened_by_user_id;
            $isOwnShift = $openedBy === 0 || $openedBy === (int) $user->id;

            if (! $isOwnShift && ! $this->bypassesPivot($user)) {
                $name = (string) ($session->openedBy?->name ?? 'Another cashier');

                return ['error' => sprintf('%s has this shift open. They or a manager have to close it.', $name)];
            }

            $closedAt = now();
            $summary = $this->buildShiftSummary($gym, $till, $session, $countedTotal);

            // Stamped before the row is written, so the copy kept on the shift
            // reads the same as the one the cashier is looking at.
            $summary['closed_at'] = $this->iso($closedAt);
            $summary['duration_minutes'] = $this->durationMinutes($session->opened_at, $closedAt);

            if ($note !== '') {
                $session->appendNote($note, $user);
            }

            $session->forceFill([
                'closed_at' => $closedAt,
                'closed_by_user_id' => (int) $user->id,
                'closing_float' => $countedTotal,
                'counted_total' => $countedTotal,
                'expected_total' => $summary['expected_in_drawer'],
                'variance' => $summary['variance'],
                'summary' => $summary,
            ])->save();

            return ['summary' => $summary, 'session' => $session];
        });

        if (isset($result['error'])) {
            return $this->posFail((string) $result['error'], 422);
        }

        $this->audit($request, $gym, $till, 'pos_shift_closed', [
            'pos_register_session_id' => (int) $result['session']->id,
            'counted_total' => $countedTotal,
            'expected_total' => $result['summary']['expected_in_drawer'],
            'variance' => $result['summary']['variance'],
        ]);

        // The register reads these straight off the top level, not out of a
        // `summary` key — see shift.slice.js closeShift.
        return $this->posOk($result['summary']);
    }

    // =====================================================================
    // The cash drawer
    // =====================================================================

    /**
     * The drawer ledger: what it started with, what went in, what came out and
     * what should be in it right now.
     */
    public function cashDrawerSummary(Request $request, string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        $session = $this->openShift($till);

        $summary = $this->drawerSummary($gym, $till, $session);

        $events = PosCashMovement::query()
            ->where('gym_id', (int) $gym->id)
            ->where('pos_register_id', (int) $till->id)
            ->when(
                $session instanceof PosRegisterSession,
                static fn ($query) => $query->where('pos_register_session_id', (int) $session->id),
                static fn ($query) => $query->whereNull('pos_register_session_id')
            )
            ->with('user:id,name')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (PosCashMovement $movement): array => [
                'id' => (int) $movement->id,
                'type' => (string) $movement->type,
                'amount' => round((float) $movement->amount, 2),
                'reason' => (string) ($movement->reason ?? ''),
                'occurred_at' => $this->iso($movement->occurred_at ?? $movement->created_at),
                'actor_name' => (string) ($movement->user?->name ?? ''),
            ])
            ->all();

        return $this->posOk([
            'summary' => $summary,
            'events' => $events,
            'shift' => $session instanceof PosRegisterSession ? [
                'id' => (int) $session->id,
                'opened_at' => $this->iso($session->opened_at),
                'opened_by' => (string) ($session->openedBy?->name ?? ''),
            ] : null,
        ]);
    }

    /**
     * Record one movement of cash that was not a sale.
     */
    public function cashDrawerEvent(Request $request, string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        /** @var User $user */
        $user = $request->user();

        if (! $this->canUseRegister($user, $till)) {
            return $this->posFail('You have not been added to this till.', 403);
        }

        $validated = $request->validate([
            'type' => ['required', 'string', 'in:'.implode(',', PosCashMovement::TYPES)],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'reason' => ['nullable', 'string', 'max:240'],
        ], [
            'type.required' => 'Choose what kind of cash movement this is.',
            'type.in' => 'That is not a kind of cash movement this till records.',
            'amount.numeric' => 'Enter the amount as a number, for example 20.00.',
        ]);

        $type = (string) $validated['type'];
        $amount = round((float) ($validated['amount'] ?? 0), 2);

        if ($type !== PosCashMovement::TYPE_NO_SALE && $amount <= 0) {
            return $this->posFail('Enter how much cash moved.', 422);
        }

        $session = $this->openShift($till);

        if (! $session instanceof PosRegisterSession) {
            return $this->posFail('Open a shift before recording cash movements.', 422);
        }

        $movement = $this->recordCashMovement(
            $gym,
            $till,
            $session,
            $user,
            $type,
            $type === PosCashMovement::TYPE_NO_SALE ? 0.0 : $amount,
            trim((string) ($validated['reason'] ?? ''))
        );

        return $this->posOk([
            'movement' => [
                'id' => (int) $movement->id,
                'type' => (string) $movement->type,
                'amount' => round((float) $movement->amount, 2),
                'reason' => (string) ($movement->reason ?? ''),
                'occurred_at' => $this->iso($movement->occurred_at),
                'actor_name' => (string) $user->name,
            ],
            'summary' => $this->drawerSummary($gym, $till, $session->refresh()),
        ]);
    }

    /**
     * Kick the drawer open, and write it down as a no-sale when nothing else
     * accounts for it.
     *
     * The drawer is wired to the receipt printer, so opening it means queuing a
     * pulse for whichever printer this till is pointed at.
     */
    public function openCashDrawer(Request $request, string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        /** @var User $user */
        $user = $request->user();

        if (! $this->canUseRegister($user, $till)) {
            return $this->posFail('You have not been added to this till.', 403);
        }

        $reason = Str::limit($this->stringInput($request, 'reason'), 240, '');

        $printerId = $till->receiptPrinterId();
        $printer = $printerId === null ? null : PosPrinter::query()
            ->where('gym_id', (int) $gym->id)
            ->whereKey($printerId)
            ->first();

        if (! $printer instanceof PosPrinter) {
            return $this->posFail(
                'No printer is chosen for this till, and the drawer opens through the printer. Pick one under Devices.',
                422
            );
        }

        $movement = in_array($reason, self::DRAWER_KICK_RECORDED_REASONS, true)
            ? null
            : $this->recordCashMovement(
                $gym,
                $till,
                $this->openShift($till),
                $user,
                PosCashMovement::TYPE_NO_SALE,
                0.0,
                $reason
            );

        // The till app opens the drawer itself, through the printer on the
        // gym's own network, and only comes here so a drawer opened by hand
        // is on the shift. Queuing a kick as well would open it a second time
        // whenever that job was next picked up.
        if ($request->boolean('opened_on_till')) {
            return $this->posOk([
                'queued' => false,
                'print_job_id' => null,
                'printer' => ['id' => (int) $printer->id, 'name' => (string) $printer->name],
            ]);
        }

        $job = PosPrintJob::query()->create([
            'gym_id' => (int) $gym->id,
            'transaction_id' => null,
            'pos_printer_id' => (int) $printer->id,
            'created_by_user_id' => (int) $user->id,
            'status' => PosPrintJob::STATUS_QUEUED,
            'attempts' => 0,
            'payload' => [
                'kind' => 'cash_drawer_kick',
                'pos_register_id' => (int) $till->id,
                'pos_cash_movement_id' => $movement instanceof PosCashMovement ? (int) $movement->id : null,
                'reason' => $reason,
            ],
            'client_ref' => 'drawer-'.Str::uuid()->toString(),
        ]);

        return $this->posOk([
            'queued' => true,
            'print_job_id' => (int) $job->id,
            'printer' => ['id' => (int) $printer->id, 'name' => (string) $printer->name],
        ]);
    }

    /**
     * What hardware this till is pointed at and whether any of it is complaining.
     */
    public function deviceStatus(Request $request, string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);

        $selectedId = $till->receiptPrinterId();
        $health = $this->printerHealth($gym);
        $snapshot = app(PosSnapshotService::class);

        $printers = PosPrinter::query()
            ->where('gym_id', (int) $gym->id)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get()
            ->map(function (PosPrinter $printer) use ($selectedId, $health): array {
                $stats = $health[(int) $printer->id] ?? ['recent_failures' => 0, 'last_seen_at' => null];

                return [
                    'id' => (int) $printer->id,
                    'name' => (string) $printer->name,
                    'purpose' => (string) $printer->purpose,
                    'connection_type' => (string) $printer->connection_type,
                    'address' => (string) ($printer->address ?? ''),
                    'paper_size' => (string) $printer->paper_size,
                    'active' => (bool) $printer->is_active,
                    'selected' => $selectedId !== null && (int) $printer->id === $selectedId,
                    'recent_failures' => (int) $stats['recent_failures'],
                    'last_seen_at' => $stats['last_seen_at'],
                ];
            })
            ->all();

        $receipt = null;
        foreach ($printers as $printer) {
            if ($printer['selected']) {
                $receipt = $printer;
                break;
            }
        }

        return $this->posOk([
            'register' => [
                'id' => (int) $till->id,
                'name' => (string) $till->name,
                'selected_printer_id' => $selectedId,
            ],
            'printers' => $printers,
            'receipt_printer' => $receipt,
            // The printer a receipt from this till actually comes out of:
            // the one picked for it, or else the gym's default. The till app
            // prints to this address itself.
            'print_target' => $snapshot->printTarget($snapshot->receiptPrinter($gym, $till)),
            'card_reader' => $this->readerBinding($till),
            // Nothing in gym-software drives a second customer-facing screen
            // yet, so say so rather than render a switch that does nothing.
            'customer_display' => ['enabled' => false],
        ]);
    }

    // =====================================================================
    // Who has the till open
    // =====================================================================

    /**
     * Claim the till for this browser tab.
     */
    public function claimSession(Request $request, string $register): JsonResponse
    {
        return $this->claimOrTakeOver($request, $register, false);
    }

    /**
     * Keep the claim alive, and report anything that has changed under it.
     */
    public function heartbeatSession(Request $request, string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);

        $instanceId = $this->sessionInstanceId($request);

        if ($instanceId === '') {
            return $this->posFail('This tab did not say which session it is.', 422, ['error' => 'not_registered']);
        }

        $row = $this->activeSessionRow($gym, $till, $instanceId);

        if (! $row instanceof PosRegisterActiveSession) {
            return $this->posFail('This tab is not registered on the till any more.', 410, [
                'error' => 'not_registered',
            ]);
        }

        if ($row->terminated_at !== null) {
            return $this->posFail(
                'Another terminal took this till over. Sign in again to carry on.',
                410,
                [
                    'error' => 'terminated',
                    'termination_reason' => (string) ($row->terminated_reason ?? 'takeover'),
                    'terminated_at' => $this->iso($row->terminated_at),
                ]
            );
        }

        $row->forceFill(['last_heartbeat_at' => now()])->save();

        $conflict = $this->liveConflict($gym, $till, $instanceId);

        return $this->posOk([
            'session' => $this->activeSessionPayload($row),
            'conflict' => $conflict,
            'stale_threshold_seconds' => PosRegisterActiveSession::STALE_AFTER_SECONDS,
            'terminal' => $this->terminalHeartbeat($till, $this->stringInput($request, 'terminal_version')),
        ]);
    }

    /**
     * Take the till off whichever tab is holding it and claim it here.
     */
    public function takeoverSession(Request $request, string $register): JsonResponse
    {
        return $this->claimOrTakeOver($request, $register, true);
    }

    /**
     * Let go of the till on the way out.
     *
     * This arrives from sendBeacon as form data during page unload, so it reads
     * plain input and never validates: a release that 422s just leaves a ghost
     * tab holding the till for ninety seconds.
     */
    public function releaseSession(Request $request, string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);

        $instanceId = $this->sessionInstanceId($request);

        if ($instanceId !== '') {
            $row = $this->activeSessionRow($gym, $till, $instanceId);

            if ($row instanceof PosRegisterActiveSession && $row->terminated_at === null) {
                $row->terminate('release', (int) ($request->user()?->id ?? 0) ?: null);
            }
        }

        return $this->posOk(['released' => true]);
    }

    // =====================================================================
    // What the cashier needs to keep an eye on
    // =====================================================================

    /**
     * The 45-second poll behind the attention badges in the topbar.
     */
    public function operationsSummary(Request $request, string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        $session = $this->openShift($till);

        $jobCounts = PosPrintJob::query()
            ->where('gym_id', (int) $gym->id)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $stock = $this->stockBuckets($gym);

        $selectedId = $till->receiptPrinterId();
        $printer = $selectedId === null ? null : PosPrinter::query()
            ->where('gym_id', (int) $gym->id)
            ->whereKey($selectedId)
            ->first();

        $health = $printer instanceof PosPrinter
            ? ($this->printerHealth($gym)[(int) $printer->id] ?? ['recent_failures' => 0, 'last_seen_at' => null])
            : ['recent_failures' => 0, 'last_seen_at' => null];

        return $this->posOk([
            'summary' => [
                'print_jobs' => [
                    'failed' => (int) ($jobCounts[PosPrintJob::STATUS_FAILED] ?? 0),
                    'pending' => (int) ($jobCounts[PosPrintJob::STATUS_QUEUED] ?? 0)
                        + (int) ($jobCounts[PosPrintJob::STATUS_PRINTING] ?? 0),
                ],
                'stock_alerts' => [
                    'out' => count($stock['out']),
                    'low' => count($stock['low']),
                ],
                'printer' => [
                    'assigned' => $printer instanceof PosPrinter,
                    'id' => $printer instanceof PosPrinter ? (int) $printer->id : null,
                    'name' => (string) ($printer?->name ?? ''),
                    'connection_type' => (string) ($printer?->connection_type ?? ''),
                    'active' => $printer instanceof PosPrinter ? (bool) $printer->is_active : true,
                    'online' => $health['last_seen_at'] === null ? null : ((int) $health['recent_failures'] === 0),
                    'recent_failures' => (int) $health['recent_failures'],
                    'last_seen_at' => $health['last_seen_at'],
                ],
                'shift' => [
                    'active_session' => $session instanceof PosRegisterSession
                        ? [
                            'id' => (int) $session->id,
                            'opened_by_user_id' => $session->opened_by_user_id === null ? null : (int) $session->opened_by_user_id,
                            'opened_by_name' => (string) ($session->openedBy?->name ?? ''),
                            'opened_at' => $this->iso($session->opened_at),
                        ]
                        : null,
                ],
            ],
        ]);
    }

    /**
     * The takings chip in the topbar: this till today, and the gym today.
     *
     * The sales count is every sale rung up today, refunded ones included, as
     * on the Z-report. The money figures (gross_revenue and register_revenue,
     * the only amounts the chip shows) are what was taken less what was handed
     * back today, so a £100 sale refunded in full does not show as £100 of
     * takings. The refunds are also returned on their own.
     */
    public function todaySummary(Request $request, string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);

        $from = now()->startOfDay();
        $to = now()->endOfDay();

        $gymTotals = $this->soldQuery($gym)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('COUNT(*) as sales_count, COALESCE(SUM(total_amount), 0) as gross_revenue')
            ->first();

        $registerTotals = $this->soldQuery($gym)
            ->where('pos_register_id', (int) $till->id)
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('COUNT(*) as sales_count, COALESCE(SUM(total_amount), 0) as gross_revenue')
            ->first();

        $gymRefunds = $this->refundTotals($gym, null, $from, $to);
        $registerRefunds = $this->refundTotals($gym, (int) $till->id, $from, $to);

        $salesCount = (int) ($gymTotals->sales_count ?? 0);
        $soldValue = round((float) ($gymTotals->gross_revenue ?? 0), 2);
        $registerSoldValue = round((float) ($registerTotals->gross_revenue ?? 0), 2);

        // gross_revenue is what the till has taken after refunds, the same
        // basis as the Z-report's net. A refund today for an earlier day's
        // sale can take it below zero with no sales yet, so the chip also
        // gets what was sold before refunds and labels the figure itself.
        return $this->posOk([
            'today' => [
                'sales_count' => $salesCount,
                'sales_total' => $soldValue,
                'gross_revenue' => round($soldValue - $gymRefunds['total'], 2),
                'refunds_total' => $gymRefunds['total'],
                'register_sales_count' => (int) ($registerTotals->sales_count ?? 0),
                'register_sales_total' => $registerSoldValue,
                'register_revenue' => round($registerSoldValue - $registerRefunds['total'], 2),
                'register_refunds_total' => $registerRefunds['total'],
                // A basket is what was rung up, so this stays before refunds.
                'average_basket' => $salesCount > 0 ? round($soldValue / $salesCount, 2) : 0.0,
            ],
        ]);
    }

    /**
     * Products the till sells that have run out, are close to it, or have never
     * been given a level to warn at.
     */
    public function stockAlerts(Request $request, string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $this->posRegister($request, $register, $gym);

        $buckets = $this->stockBuckets($gym);

        return $this->posOk([
            'alerts' => $buckets,
            'summary' => [
                'out' => count($buckets['out']),
                'low' => count($buckets['low']),
            ],
        ]);
    }

    // =====================================================================
    // Manager override and the Z-read
    // =====================================================================

    /**
     * A manager types their PIN to let a cashier do something they cannot.
     *
     * Every approval is written to audit_logs. An override that leaves no trace
     * is not an approval, it is a shrug. Every wrong PIN is written there too,
     * so the owner can see somebody working through PINs.
     *
     * Wrong PINs count against the member of staff asking, on this till and
     * across the day (OVERRIDE_MAX_WRONG, OVERRIDE_MAX_WRONG_PER_DAY), and
     * against the till itself on a paired tablet (overrideThrottleKeys). A
     * right PIN takes nothing off either count: a manager who knows their own
     * PIN could otherwise type it between guesses at a colleague's and never
     * be slowed down.
     */
    public function managerOverride(Request $request, string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);

        $validated = $request->validate([
            'pin' => ['required', 'string', 'max:64'],
            'reason' => ['nullable', 'string', 'max:240'],
            'context' => ['nullable', 'array'],
        ], [
            'pin.required' => 'Enter the manager PIN.',
        ]);

        $keys = $this->overrideThrottleKeys($request, $till);

        $lockedFor = $this->overrideLockedFor($keys);
        if ($lockedFor > 0) {
            return $this->posFail($this->overrideLockedMessage($lockedFor), 429, ['error' => 'pin_locked_out']);
        }

        $pin = preg_replace('/\D+/', '', (string) $validated['pin']) ?? '';

        if (strlen($pin) < self::PIN_MIN_DIGITS || strlen($pin) > self::PIN_MAX_DIGITS) {
            return $this->posFail('A manager PIN is between 4 and 8 digits.', 422);
        }

        $approver = $this->findManagerByPin($gym, $pin);

        if ($approver === false) {
            // Two managers on one PIN: the approval would go down under
            // whichever came first, so it is not given at all. It still
            // counts as a wrong PIN, because the answer says the PIN is a
            // manager's.
            $lockedFor = $this->countWrongManagerPin($request, $gym, $till, $keys, 'shared_pin', $validated);

            return $this->posFail(
                $this->withLockout(
                    'More than one manager has this PIN, so the till cannot tell who is approving. One of them needs to set a new till PIN on their profile page.',
                    $lockedFor
                ),
                409,
                ['error' => 'shared_pin']
            );
        }

        if (! $approver instanceof User) {
            $lockedFor = $this->countWrongManagerPin($request, $gym, $till, $keys, 'wrong_pin', $validated);

            return $this->posFail(
                $this->withLockout('That PIN does not belong to a manager here.', $lockedFor),
                401,
                ['error' => 'invalid_pin']
            );
        }

        $reason = trim((string) ($validated['reason'] ?? ''));

        $this->audit($request, $gym, $till, 'pos_manager_override', [
            'approver_id' => (int) $approver->id,
            'approver_name' => (string) $approver->name,
            'requested_by_id' => (int) ($request->user()?->id ?? 0),
            'requested_by_name' => (string) ($request->user()?->name ?? ''),
            'reason' => $reason,
            'context' => $validated['context'] ?? [],
        ] + $this->askingDevice($request), $reason);

        return $this->posOk([
            'approver' => [
                'id' => (int) $approver->id,
                'name' => (string) $approver->name,
                'role' => (string) $approver->role,
            ],
        ]);
    }

    /**
     * The day's read for this till: takings, tender mix, hourly shape and the
     * best sellers. Read-only — it closes nothing.
     */
    public function zReport(Request $request, string $register): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);

        $date = $this->parseDate($this->scalarInput($request, 'date'));
        $from = $date->copy()->startOfDay();
        $to = $date->copy()->endOfDay();

        $base = fn (): EloquentBuilder => Transaction::query()
            ->where('gym_id', (int) $gym->id)
            ->where('pos_register_id', (int) $till->id)
            ->where('is_held', false)
            ->whereBetween('created_at', [$from, $to]);

        $sold = (clone $base())->whereIn('status', self::SOLD_STATUSES)->where('type', 'sale');

        $totals = (clone $sold)
            ->selectRaw('COUNT(*) as sales_count')
            ->selectRaw('COALESCE(SUM(total_amount), 0) as gross')
            ->selectRaw('COALESCE(SUM(tax_amount), 0) as tax')
            ->selectRaw('COALESCE(SUM(discount_amount), 0) as discount')
            ->first();

        $voids = (clone $base())->where('status', 'voided')->count();
        $refunds = $this->refundTotals($gym, (int) $till->id, $from, $to);
        $gross = round((float) ($totals->gross ?? 0), 2);
        $tax = round((float) ($totals->tax ?? 0), 2);

        return $this->posOk([
            'date' => $date->toDateString(),
            'business' => ['name' => (string) $gym->name],
            'register' => ['id' => (int) $till->id, 'name' => (string) $till->name, 'code' => (string) $till->code],
            'totals' => [
                'count' => (int) ($totals->sales_count ?? 0),
                'gross' => $gross,
                'tax' => $tax,
                'discount' => round((float) ($totals->discount ?? 0), 2),
                'refunds' => $refunds['total'],
                'voids' => $voids,
                'net' => round($gross - $tax - $refunds['total'], 2),
            ],
            'hourly' => $this->hourlyRows(clone $sold),
            'channel_mix' => $this->channelRows(clone $sold),
            'payment_mix' => $this->paymentRows($gym, $till->id, null, $from, $to),
            'top_items' => $this->topItemRows($gym, $till->id, null, $from, $to),
        ]);
    }

    // =====================================================================
    // Shift helpers
    // =====================================================================

    /**
     * The open shift, locked for the length of the surrounding transaction so
     * two tills cannot close or take over the same money at once.
     */
    private function lockOpenShift(Gym $gym, PosRegister $register): ?PosRegisterSession
    {
        return PosRegisterSession::query()
            ->where('gym_id', (int) $gym->id)
            ->where('pos_register_id', (int) $register->id)
            ->whereNull('closed_at')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();
    }

    private function openShiftFor(
        Gym $gym,
        PosRegister $register,
        User $user,
        float $openingFloat,
        string $note
    ): PosRegisterSession {
        $session = PosRegisterSession::query()->create([
            'gym_id' => (int) $gym->id,
            'pos_register_id' => (int) $register->id,
            'opened_by_user_id' => (int) $user->id,
            'opened_at' => now(),
            'opening_float' => $openingFloat,
        ]);

        if ($note !== '') {
            $session->appendNote($note, $user);
        }

        return $session;
    }

    /**
     * @return array<string, mixed>
     */
    private function shiftPayload(PosRegisterSession $session, User $user): array
    {
        return [
            'id' => (int) $session->id,
            'opened_at' => $this->iso($session->opened_at),
            'opened_by_user_id' => $session->opened_by_user_id === null ? null : (int) $session->opened_by_user_id,
            'opened_by_name' => (string) ($session->openedBy?->name ?? $user->name),
            'opening_float' => round((float) $session->opening_float, 2),
        ];
    }

    /**
     * Sales, refunds, voids and parked bills that belong to one shift.
     */
    private function shiftTransactions(Gym $gym, PosRegisterSession $session): EloquentBuilder
    {
        return Transaction::query()
            ->where('gym_id', (int) $gym->id)
            ->where('pos_register_session_id', (int) $session->id);
    }

    /**
     * Sold sales for a gym, refunded ones included, with parked bills left out.
     * The Order Hub reads the same set, so its "today" matches this chip.
     */
    private function soldQuery(Gym $gym): EloquentBuilder
    {
        return PosRefundTotals::soldSales($gym);
    }

    /**
     * The whole end-of-day read for one shift.
     *
     * @return array<string, mixed>
     */
    private function buildShiftSummary(
        Gym $gym,
        PosRegister $register,
        PosRegisterSession $session,
        ?float $countedTotal
    ): array {
        $sessionId = (int) $session->id;

        $sold = $this->shiftTransactions($gym, $session)
            ->where('is_held', false)
            ->whereIn('status', self::SOLD_STATUSES)
            ->where('type', 'sale');

        $totals = (clone $sold)
            ->selectRaw('COUNT(*) as sales_count')
            ->selectRaw('COALESCE(SUM(total_amount), 0) as total_revenue')
            ->selectRaw('COALESCE(SUM(subtotal), 0) as subtotal_total')
            ->selectRaw('COALESCE(SUM(discount_amount), 0) as discount_total')
            ->selectRaw('COALESCE(SUM(tax_amount), 0) as tax_total')
            ->first();

        $voided = $this->shiftTransactions($gym, $session)
            ->where('status', 'voided')
            ->selectRaw('COUNT(*) as voided_count, COALESCE(SUM(total_amount), 0) as voided_total')
            ->first();

        $salesCount = (int) ($totals->sales_count ?? 0);
        $totalRevenue = round((float) ($totals->total_revenue ?? 0), 2);
        $taxTotal = round((float) ($totals->tax_total ?? 0), 2);

        $openedAt = $session->opened_at instanceof Carbon ? $session->opened_at : now();
        $refunds = $this->refundTotals($gym, (int) $register->id, $openedAt, now());

        $drawer = $this->drawerSummary($gym, $register, $session);
        $expected = round((float) $drawer['expected_balance'], 2);

        $summary = [
            'session_id' => $sessionId,
            'register_id' => (int) $register->id,
            'register_name' => (string) $register->name,
            'opened_at' => $this->iso($session->opened_at),
            'closed_at' => $this->iso($session->closed_at),
            'duration_minutes' => $this->durationMinutes($session->opened_at, $session->closed_at ?? now()),
            'opened_by' => (string) ($session->openedBy?->name ?? ''),
            'currency' => (string) ($gym->currency ?? 'GBP'),

            'sales_count' => $salesCount,
            'total_revenue' => $totalRevenue,
            'subtotal_total' => round((float) ($totals->subtotal_total ?? 0), 2),
            'discount_total' => round((float) ($totals->discount_total ?? 0), 2),
            'tax_total' => $taxTotal,
            'net_total' => round($totalRevenue - $taxTotal, 2),
            'average_ticket' => $salesCount > 0 ? round($totalRevenue / $salesCount, 2) : 0.0,

            'voided_count' => (int) ($voided->voided_count ?? 0),
            'voided_total' => round((float) ($voided->voided_total ?? 0), 2),
            'refund_count' => $refunds['count'],
            'refund_total' => $refunds['total'],

            'opening_float' => round((float) $session->opening_float, 2),
            'closing_float' => $countedTotal,
            'cash_taken' => round((float) $drawer['cash_sales'], 2),
            'cash_in' => round((float) $drawer['pickups'] + (float) $drawer['paid_in'], 2),
            'cash_out' => round((float) $drawer['drops'] + (float) $drawer['paid_out'], 2),
            'expected_in_drawer' => $expected,
            'variance' => $countedTotal === null ? null : round($countedTotal - $expected, 2),

            'payments' => $this->paymentRows($gym, (int) $register->id, $sessionId, null, null),
            // gym-software has no service modes (eat in, takeaway and the like),
            // so this stays empty and the board hides the panel.
            'by_service' => [],
            'by_channel' => array_map(
                static fn (array $row): array => ['channel' => $row['code'], 'count' => $row['count'], 'revenue' => $row['revenue']],
                $this->channelRows(clone $sold)
            ),
            'by_hour' => $this->hourlyRows(clone $sold),
            'top_items' => array_map(
                static fn (array $row): array => [
                    'product_name' => $row['name'],
                    'qty' => $row['units'],
                    'revenue' => $row['revenue'],
                ],
                $this->topItemRows($gym, (int) $register->id, $sessionId, null, null)
            ),
        ];

        return $summary;
    }

    /**
     * What one row in the shift feed is, in words: [type, label, tone].
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function describeSale(Transaction $sale): array
    {
        $status = (string) $sale->status;
        $type = (string) $sale->type;
        $number = (string) ($sale->receipt_number ?: $sale->transaction_number);

        if ((bool) $sale->is_held) {
            return ['hold', 'Bill parked '.$number, 'muted'];
        }

        if ($status === 'voided') {
            return ['void', 'Sale voided '.$number, 'danger'];
        }

        if ($type === 'refund' || in_array($status, ['refunded', 'partially_refunded'], true)) {
            return ['refund', 'Refund '.$number, 'warn'];
        }

        return ['sale', 'Sale '.$number, 'success'];
    }

    // =====================================================================
    // Cash helpers
    // =====================================================================

    /**
     * The drawer projection.
     *
     * One formula, everywhere: opening float, plus the cash actually taken,
     * plus what was put in, minus what was taken out. The source this was
     * ported from had two different formulas — the mid-shift ledger counted
     * drops and the close did not — so a till that dropped £200 to the safe
     * read exactly £200 short at close while reading level all afternoon.
     *
     * The movement figures come back as one aggregate, not a fold over a page
     * of recent rows, so a busy shift does not quietly under-count them.
     *
     * @return array<string, float|int>
     */
    private function drawerSummary(Gym $gym, PosRegister $register, ?PosRegisterSession $session): array
    {
        $openingFloat = $session instanceof PosRegisterSession
            ? round((float) $session->opening_float, 2)
            : 0.0;

        $movements = PosCashMovement::query()
            ->where('gym_id', (int) $gym->id)
            ->where('pos_register_id', (int) $register->id)
            ->when(
                $session instanceof PosRegisterSession,
                static fn ($query) => $query->where('pos_register_session_id', (int) $session->id),
                static fn ($query) => $query->whereNull('pos_register_session_id')
            )
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'drop' THEN amount ELSE 0 END), 0) as drops")
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'pickup' THEN amount ELSE 0 END), 0) as pickups")
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'paid_in' THEN amount ELSE 0 END), 0) as paid_in")
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'paid_out' THEN amount ELSE 0 END), 0) as paid_out")
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'no_sale' THEN 1 ELSE 0 END), 0) as no_sale_count")
            ->first();

        $drops = round((float) ($movements->drops ?? 0), 2);
        $pickups = round((float) ($movements->pickups ?? 0), 2);
        $paidIn = round((float) ($movements->paid_in ?? 0), 2);
        $paidOut = round((float) ($movements->paid_out ?? 0), 2);

        $cashSales = 0.0;

        if ($session instanceof PosRegisterSession) {
            $taken = $this->paymentsForShift($gym, (int) $session->id)
                ->where('payments.payment_method', 'cash')
                ->selectRaw('COALESCE(SUM(payments.amount), 0) as gross')
                ->first();

            $openedAt = $session->opened_at instanceof Carbon ? $session->opened_at : now();

            // Cash handed back during this shift comes out of this drawer even
            // when the sale was rung up on an earlier one, so the window is the
            // shift's clock (when each refund happened) rather than the sale's
            // shift id or the moment the payment was taken.
            $givenBack = $this->refundTotals($gym, (int) $register->id, $openedAt, now(), 'cash');

            $cashSales = round((float) ($taken->gross ?? 0) - $givenBack['total'], 2);
        }

        $expected = round($openingFloat + $cashSales + $pickups + $paidIn - $drops - $paidOut, 2);

        return [
            'opening_float' => $openingFloat,
            'cash_sales' => $cashSales,
            'drops' => $drops,
            'pickups' => $pickups,
            'paid_in' => $paidIn,
            'paid_out' => $paidOut,
            'no_sale_count' => (int) ($movements->no_sale_count ?? 0),
            // Both keys on purpose. The cash-count modal reads
            // `expected_balance` and the drawer modal reads `expected`; the
            // source shipped only `expected`, so the whole variance block on
            // the count screen never rendered.
            'expected' => $expected,
            'expected_balance' => $expected,
        ];
    }

    private function recordCashMovement(
        Gym $gym,
        PosRegister $register,
        ?PosRegisterSession $session,
        User $user,
        string $type,
        float $amount,
        string $reason
    ): PosCashMovement {
        return PosCashMovement::query()->create([
            'gym_id' => (int) $gym->id,
            'pos_register_id' => (int) $register->id,
            'pos_register_session_id' => $session instanceof PosRegisterSession ? (int) $session->id : null,
            'user_id' => (int) $user->id,
            'type' => $type,
            'amount' => round($amount, 2),
            'reason' => $reason !== '' ? $reason : null,
            'occurred_at' => now(),
        ]);
    }

    private function cashMovementLabel(PosCashMovement $movement): string
    {
        return match ((string) $movement->type) {
            PosCashMovement::TYPE_DROP => 'Cash dropped to the safe',
            PosCashMovement::TYPE_PICKUP => 'Cash brought to the drawer',
            PosCashMovement::TYPE_PAID_IN => 'Cash paid in',
            PosCashMovement::TYPE_PAID_OUT => 'Cash paid out',
            default => 'Drawer opened, nothing sold',
        };
    }

    // =====================================================================
    // Money queries
    // =====================================================================

    /**
     * Payment legs that belong to one shift.
     *
     * transactions has no payment_method column, so every tender breakdown has
     * to come off payments. TransactionService::getDailySummary groups by
     * transactions.payment_method, which does not exist, and its tender bucket
     * is always keyed null — do not reuse it.
     */
    private function paymentsForShift(Gym $gym, int $sessionId): QueryBuilder
    {
        return DB::table('payments')
            ->join('transactions', 'transactions.id', '=', 'payments.transaction_id')
            ->whereNull('payments.deleted_at')
            ->whereNull('transactions.deleted_at')
            ->where('payments.gym_id', $gym->id)
            ->whereIn('payments.status', self::PAID_STATUSES)
            ->where(fn ($query) => PosRefundTotals::withoutRefundEntries($query))
            ->where('transactions.pos_register_session_id', $sessionId);
    }

    /**
     * Payment legs taken on one till between two moments.
     */
    private function paymentsForRegisterWindow(Gym $gym, int $registerId, Carbon $from, Carbon $to): QueryBuilder
    {
        return DB::table('payments')
            ->join('transactions', 'transactions.id', '=', 'payments.transaction_id')
            ->whereNull('payments.deleted_at')
            ->whereNull('transactions.deleted_at')
            ->where('payments.gym_id', $gym->id)
            ->whereIn('payments.status', self::PAID_STATUSES)
            ->where(fn ($query) => PosRefundTotals::withoutRefundEntries($query))
            ->where('transactions.pos_register_id', $registerId)
            ->whereBetween('payments.created_at', [$from, $to]);
    }

    /**
     * Money taken by tender. Gross: refunds are reported on their own line so
     * the same money is not taken off twice.
     *
     * @return array<int, array<string, mixed>>
     */
    private function paymentRows(Gym $gym, int $registerId, ?int $sessionId, ?Carbon $from, ?Carbon $to): array
    {
        $query = $sessionId !== null
            ? $this->paymentsForShift($gym, $sessionId)
            : $this->paymentsForRegisterWindow($gym, $registerId, $from ?? now()->startOfDay(), $to ?? now()->endOfDay());

        return $query
            ->selectRaw('payments.payment_method as method')
            ->selectRaw('COUNT(*) as leg_count')
            ->selectRaw('COALESCE(SUM(payments.amount), 0) as amount_total')
            ->groupBy('payments.payment_method')
            ->orderByDesc('amount_total')
            ->get()
            ->map(static fn ($row): array => [
                'method' => (string) ($row->method ?: 'other'),
                'count' => (int) $row->leg_count,
                'amount' => round((float) $row->amount_total, 2),
            ])
            ->all();
    }

    /**
     * Money handed back on this till between two moments, optionally for one
     * tender only. PosRefundTotals holds the rules, so the Order Hub takes off
     * exactly the same refunds as the chip, the Z-report and the shift close.
     *
     * A null register means every sale in the gym, the same set soldQuery()
     * reads, for the gym-wide figure on the today chip.
     *
     * @return array{count: int, total: float}
     */
    private function refundTotals(Gym $gym, ?int $registerId, Carbon $from, Carbon $to, ?string $method = null): array
    {
        return app(PosRefundTotals::class)->between($gym, $registerId, $from, $to, $method);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function hourlyRows(EloquentBuilder $sold): array
    {
        return $sold
            ->selectRaw('HOUR(created_at) as hour_of_day, COUNT(*) as sales_count, COALESCE(SUM(total_amount), 0) as revenue')
            ->groupBy('hour_of_day')
            ->orderBy('hour_of_day')
            ->get()
            ->map(static fn ($row): array => [
                'hour' => (int) $row->hour_of_day,
                'count' => (int) $row->sales_count,
                'revenue' => round((float) $row->revenue, 2),
            ])
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function channelRows(EloquentBuilder $sold): array
    {
        return $sold
            ->selectRaw('source, COUNT(*) as sales_count, COALESCE(SUM(total_amount), 0) as revenue')
            ->groupBy('source')
            ->orderByDesc('revenue')
            ->get()
            ->map(static fn ($row): array => [
                'code' => (string) ($row->source ?: 'pos'),
                'count' => (int) $row->sales_count,
                'revenue' => round((float) $row->revenue, 2),
            ])
            ->all();
    }

    /**
     * Best sellers. TransactionItem has no gym_id of its own, so it is always
     * joined back to the sale before it is counted.
     *
     * @return array<int, array<string, mixed>>
     */
    private function topItemRows(Gym $gym, int $registerId, ?int $sessionId, ?Carbon $from, ?Carbon $to): array
    {
        $query = TransactionItem::query()
            ->joinedToGym((int) $gym->id)
            ->whereIn('transactions.status', self::SOLD_STATUSES)
            ->where('transactions.type', 'sale')
            ->where('transactions.is_held', false)
            ->where('transactions.pos_register_id', $registerId);

        if ($sessionId !== null) {
            $query->where('transactions.pos_register_session_id', $sessionId);
        } else {
            $query->whereBetween('transactions.created_at', [
                $from ?? now()->startOfDay(),
                $to ?? now()->endOfDay(),
            ]);
        }

        return $query
            ->select(DB::raw('transaction_items.name as item_name'))
            ->selectRaw('COALESCE(SUM(transaction_items.quantity), 0) as units')
            ->selectRaw('COUNT(*) as line_count')
            ->selectRaw('COALESCE(SUM(transaction_items.line_total), 0) as revenue')
            ->groupBy('transaction_items.name')
            ->orderByDesc('units')
            ->limit(10)
            ->get()
            ->map(static fn ($row): array => [
                'name' => (string) $row->item_name,
                'units' => (int) $row->units,
                'line_count' => (int) $row->line_count,
                'revenue' => round((float) $row->revenue, 2),
            ])
            ->all();
    }

    // =====================================================================
    // Presence helpers
    // =====================================================================

    private function claimOrTakeOver(Request $request, string $register, bool $takeOver): JsonResponse
    {
        $gym = $this->currentGym($request);
        $till = $this->posRegister($request, $register, $gym);
        /** @var User $user */
        $user = $request->user();

        if (! $this->canUseRegister($user, $till)) {
            return $this->posFail('You have not been added to this till. Ask a manager to add you to it.', 403);
        }

        $instanceId = $this->sessionInstanceId($request);

        if ($instanceId === '') {
            return $this->posFail('This tab did not say which session it is. Reload the page.', 422);
        }

        $mode = Str::limit($this->stringInput($request, 'mode', 'owner'), 16, '');
        $deviceId = Str::limit($this->stringInput($request, 'device_id'), 64, '');

        $result = DB::transaction(function () use ($gym, $till, $user, $instanceId, $mode, $deviceId, $takeOver, $request) {
            $terminated = 0;

            if ($takeOver) {
                $others = PosRegisterActiveSession::query()
                    ->where('gym_id', (int) $gym->id)
                    ->where('pos_register_id', (int) $till->id)
                    ->where('session_instance_id', '!=', $instanceId)
                    ->whereNull('terminated_at')
                    ->lockForUpdate()
                    ->get();

                foreach ($others as $other) {
                    $other->terminate('takeover', (int) $user->id);
                    $terminated++;
                }
            } else {
                // A paired tablet shows one page, so a live row from the same
                // device is that tablet before it restarted or its session was
                // renewed, not a second cashier. It takes its own till back.
                if ($deviceId !== '' && $request->hasSession() && $request->session()->has(SignInPosTerminal::SESSION_KEY)) {
                    PosRegisterActiveSession::query()
                        ->where('gym_id', (int) $gym->id)
                        ->where('pos_register_id', (int) $till->id)
                        ->where('session_instance_id', '!=', $instanceId)
                        ->where('device_id', $deviceId)
                        ->whereNull('terminated_at')
                        ->lockForUpdate()
                        ->get()
                        ->each(function (PosRegisterActiveSession $own) use ($user, &$terminated): void {
                            $own->terminate('terminal_restart', (int) $user->id);
                            $terminated++;
                        });
                }

                // Locked, so two tabs opening at the same second cannot both
                // decide the till is free and end up staring at each other.
                $conflict = $this->liveConflict($gym, $till, $instanceId, true);

                if ($conflict !== null) {
                    return ['conflict' => $conflict];
                }
            }

            $row = $this->activeSessionRow($gym, $till, $instanceId);

            $attributes = [
                'device_id' => $deviceId !== '' ? $deviceId : null,
                'user_id' => (int) $user->id,
                'user_name' => (string) $user->name,
                'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
                'ip_address' => Str::limit((string) (ClientIp::forRequest($request)->address ?? ''), 64, ''),
                'mode' => $mode !== '' ? $mode : 'owner',
                'claimed_at' => now(),
                'last_heartbeat_at' => now(),
                // A row this tab released or lost earlier comes back to life
                // only here, and only once nothing else is holding the till.
                'terminated_at' => null,
                'terminated_reason' => null,
                'terminated_by_user_id' => null,
            ];

            if ($row instanceof PosRegisterActiveSession) {
                $row->forceFill($attributes)->save();
            } else {
                $row = PosRegisterActiveSession::query()->create($attributes + [
                    'gym_id' => (int) $gym->id,
                    'pos_register_id' => (int) $till->id,
                    'session_instance_id' => $instanceId,
                ]);
            }

            return ['row' => $row, 'terminated' => $terminated];
        });

        if (isset($result['conflict'])) {
            return $this->posFail(
                sprintf(
                    'That till is already open on another device (%s). Take it over to carry on here.',
                    $result['conflict']['user_name'] !== '' ? $result['conflict']['user_name'] : 'unknown cashier'
                ),
                409,
                ['conflict' => $result['conflict'], 'stale_threshold_seconds' => PosRegisterActiveSession::STALE_AFTER_SECONDS]
            );
        }

        /** @var PosRegisterActiveSession $row */
        $row = $result['row'];

        $payload = [
            'session' => $this->activeSessionPayload($row),
            'status' => 'active',
            'stale_threshold_seconds' => PosRegisterActiveSession::STALE_AFTER_SECONDS,
            'terminal' => $this->terminalHeartbeat($till, ''),
        ];

        if ($takeOver) {
            $payload['terminated_other_sessions'] = (int) $result['terminated'];
            $this->audit($request, $gym, $till, 'pos_terminal_taken_over', [
                'session_instance_id' => $instanceId,
                'terminated_other_sessions' => (int) $result['terminated'],
            ]);
        }

        return $this->posOk($payload);
    }

    private function sessionInstanceId(Request $request): string
    {
        return Str::limit($this->stringInput($request, 'session_instance_id'), 64, '');
    }

    private function activeSessionRow(Gym $gym, PosRegister $register, string $instanceId): ?PosRegisterActiveSession
    {
        return PosRegisterActiveSession::query()
            ->where('gym_id', (int) $gym->id)
            ->where('pos_register_id', (int) $register->id)
            ->where('session_instance_id', $instanceId)
            ->first();
    }

    /**
     * Another tab that is still checking in, if there is one.
     *
     * @return array<string, mixed>|null
     */
    private function liveConflict(Gym $gym, PosRegister $register, string $instanceId, bool $lock = false): ?array
    {
        $other = PosRegisterActiveSession::query()
            ->where('gym_id', (int) $gym->id)
            ->where('pos_register_id', (int) $register->id)
            ->where('session_instance_id', '!=', $instanceId)
            ->live()
            ->when($lock, static fn ($query) => $query->lockForUpdate())
            ->orderByDesc('last_heartbeat_at')
            ->first();

        if (! $other instanceof PosRegisterActiveSession) {
            return null;
        }

        $payload = $this->activeSessionPayload($other);
        $payload['is_stale'] = ! $other->isLive();

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function activeSessionPayload(PosRegisterActiveSession $row): array
    {
        $heartbeat = $row->last_heartbeat_at instanceof Carbon ? $row->last_heartbeat_at : null;
        $claimed = $row->claimed_at instanceof Carbon ? $row->claimed_at : null;

        return [
            'id' => (int) $row->id,
            'session_instance_id' => (string) $row->session_instance_id,
            'device_id' => (string) ($row->device_id ?? ''),
            'user_id' => $row->user_id === null ? null : (int) $row->user_id,
            'user_name' => (string) ($row->user_name ?? ''),
            'user_agent' => (string) ($row->user_agent ?? ''),
            'ip_address' => (string) ($row->ip_address ?? ''),
            'mode' => (string) $row->mode,
            'claimed_at' => $this->iso($claimed),
            'last_heartbeat_at' => $this->iso($heartbeat),
            'heartbeat_age_seconds' => $heartbeat === null ? null : (int) max(0, $heartbeat->diffInSeconds(now())),
            'claimed_age_seconds' => $claimed === null ? null : (int) max(0, $claimed->diffInSeconds(now())),
            'is_stale' => false,
        ];
    }

    /**
     * The card reader this till is bound to, shaped for the heartbeat.
     *
     * The version is a fingerprint of the binding: the till sends back the one
     * it holds, and the reply only carries the binding again when it differs,
     * which keeps a 30-second ping small.
     *
     * @return array<string, mixed>
     */
    private function terminalHeartbeat(PosRegister $register, string $knownVersion): array
    {
        $binding = $this->readerBinding($register);
        $version = substr(md5((string) json_encode($binding)), 0, 12);

        $payload = ['version' => $version, 'changed' => $knownVersion !== $version];

        if ($payload['changed']) {
            $payload['binding'] = $binding;
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function readerBinding(PosRegister $register): array
    {
        $reader = $register->cardReader;

        if ($reader === null) {
            return [
                'assigned' => false,
                'online' => false,
                'status' => 'unassigned',
                'label' => '',
                'reader_id' => '',
                'location_id' => '',
                'device_type' => '',
            ];
        }

        $online = (bool) $reader->isOnline();

        return [
            'assigned' => true,
            'online' => $online,
            'status' => $online ? 'online' : 'offline',
            'label' => (string) ($reader->label ?? ''),
            'reader_id' => (string) ($reader->stripe_reader_id ?? ''),
            'location_id' => (string) ($reader->stripe_location_id ?? ''),
            'device_type' => (string) ($reader->device_type ?? ''),
        ];
    }

    // =====================================================================
    // Stock, printers, PINs, plumbing
    // =====================================================================

    /**
     * @return array{out: array<int, array<string, mixed>>, low: array<int, array<string, mixed>>, unconfigured: array<int, array<string, mixed>>}
     */
    private function stockBuckets(Gym $gym): array
    {
        $products = Product::query()
            ->where('gym_id', (int) $gym->id)
            ->forPos()
            ->where('track_inventory', true)
            ->orderBy('name')
            ->limit(400)
            ->get(['id', 'name', 'sku', 'stock_quantity', 'low_stock_threshold']);

        $buckets = ['out' => [], 'low' => [], 'unconfigured' => []];

        foreach ($products as $product) {
            $row = [
                'id' => (int) $product->id,
                'name' => (string) $product->name,
                'sku' => (string) ($product->sku ?? ''),
                'stock_quantity' => (int) $product->stock_quantity,
                'low_stock_threshold' => $product->low_stock_threshold === null
                    ? null
                    : (int) $product->low_stock_threshold,
            ];

            $threshold = (int) ($product->low_stock_threshold ?? 0);

            if ((int) $product->stock_quantity <= 0) {
                $buckets['out'][] = $row;
            } elseif ($threshold > 0 && (int) $product->stock_quantity <= $threshold) {
                $buckets['low'][] = $row;
            } elseif ($threshold <= 0) {
                $buckets['unconfigured'][] = $row;
            }
        }

        return $buckets;
    }

    /**
     * Recent print trouble, per printer.
     *
     * @return array<int, array{recent_failures: int, last_seen_at: string|null}>
     */
    private function printerHealth(Gym $gym): array
    {
        $since = now()->subHours(2);

        $rows = PosPrintJob::query()
            ->where('gym_id', (int) $gym->id)
            ->whereNotNull('pos_printer_id')
            ->where('updated_at', '>=', $since->copy()->subHours(22))
            ->selectRaw('pos_printer_id')
            ->selectRaw('SUM(CASE WHEN status = ? AND updated_at >= ? THEN 1 ELSE 0 END) as failures', [
                PosPrintJob::STATUS_FAILED,
                $since,
            ])
            ->selectRaw('MAX(CASE WHEN status = ? THEN updated_at ELSE NULL END) as last_printed_at', [
                PosPrintJob::STATUS_PRINTED,
            ])
            ->groupBy('pos_printer_id')
            ->get();

        $health = [];

        foreach ($rows as $row) {
            $health[(int) $row->pos_printer_id] = [
                'recent_failures' => (int) $row->failures,
                'last_seen_at' => $row->last_printed_at === null
                    ? null
                    : $this->iso(Carbon::parse((string) $row->last_printed_at)),
            ];
        }

        return $health;
    }

    /**
     * Find the manager whose till PIN this is.
     *
     * Only owners and managers are looked at, and only ones who have been given
     * a till PIN. The member door PIN (users.pin_code) is never consulted: it is
     * generated for every member in the gym, so a member whose door PIN happened
     * to match would be approving discounts.
     *
     * Gives false when more than one manager has this PIN. The profile page
     * refuses a manager PIN a colleague already uses, but PINs set before that
     * check existed could still clash.
     */
    private function findManagerByPin(Gym $gym, string $pin): User|false|null
    {
        $candidates = User::query()
            ->where('gym_id', (int) $gym->id)
            ->whereIn('role', [User::ROLE_GYM_OWNER, User::ROLE_GYM_MANAGER])
            ->where('is_active', true)
            ->whereNotNull('till_pin_hash')
            ->orderBy('id')
            ->limit(50)
            ->get(['id', 'name', 'role', 'till_pin_hash']);

        $match = null;
        foreach ($candidates as $candidate) {
            if (Hash::check($pin, (string) $candidate->till_pin_hash)) {
                if ($match !== null) {
                    return false;
                }

                $match = $candidate;
            }
        }

        return $match;
    }

    /**
     * A throttle key for a PIN attempt: one till and the member of staff
     * signed in to it.
     *
     * Per person, so one cashier fumbling a PIN does not shut the colleague
     * stood next to them out of the till. Not per address: every till in a
     * gym usually shares one, and behind Cloudflare a raw request()->ip() is
     * an edge that carries everybody's traffic.
     */
    private function pinThrottleKey(Request $request, string $purpose, PosRegister $register): string
    {
        return sprintf('pos:%s:%d:user:%d', $purpose, (int) $register->id, (int) ($request->user()?->id ?? 0));
    }

    /**
     * The counts the manager PIN is held to.
     *
     *   recent    wrong PINs on this till in the last OVERRIDE_WINDOW_SECONDS
     *   lock      set while this till has stopped asking this person
     *   strikes   how many times it has stopped asking them today, so the
     *             next stop is longer
     *   day       wrong PINs today, which a right PIN never takes off
     *   day_lock  set while approvals are stopped because the day's count
     *             reached OVERRIDE_MAX_WRONG_PER_DAY
     *
     * Staff signed in as themselves have one day count across the gym's tills.
     * A paired tablet (SignInPosTerminal) is signed in as the gym's till
     * account, usually the owner, and so is every other tablet in the gym, so
     * a tablet's counts are kept for its own till and apart from the same
     * account signed in by password. One counter reaching the cap then stops
     * approvals on that till only, not on every tablet and not on the owner's
     * own login.
     *
     * @return array{recent: string, lock: string, strikes: string, day: string, day_lock: string}
     */
    private function overrideThrottleKeys(Request $request, PosRegister $register): array
    {
        $userId = (int) ($request->user()?->id ?? 0);
        $recent = $this->pinThrottleKey($request, 'override', $register);
        $day = 'pos:override-day:user:'.$userId;

        if ($this->terminalLinkId($request) > 0) {
            $recent .= ':terminal';
            $day = sprintf('pos:override-day:%d:user:%d:terminal', (int) $register->id, $userId);
        }

        return [
            'recent' => $recent,
            'lock' => $recent.':lock',
            'strikes' => $recent.':strikes',
            'day' => $day,
            'day_lock' => $day.':lock',
        ];
    }

    /**
     * The POS licence a paired tablet signed in with, or 0 for staff signed
     * in as themselves.
     */
    private function terminalLinkId(Request $request): int
    {
        return $request->hasSession()
            ? (int) $request->session()->get(SignInPosTerminal::SESSION_KEY, 0)
            : 0;
    }

    /**
     * Which tablet asked, for the audit trail. On a paired tablet the account
     * is the same on every counter, so the licence and the tablet's own id are
     * what tell them apart.
     *
     * @return array{kiosk_link_id: int|null, device_id: string|null}
     */
    private function askingDevice(Request $request): array
    {
        $linkId = $this->terminalLinkId($request);
        $deviceId = $request->input('device_id');
        $deviceId = is_scalar($deviceId) ? Str::limit(trim((string) $deviceId), 64, '') : '';

        return [
            'kiosk_link_id' => $linkId > 0 ? $linkId : null,
            'device_id' => $deviceId !== '' ? $deviceId : null,
        ];
    }

    /**
     * Seconds until the till asks this person for a manager PIN again, or 0
     * when it asks now.
     *
     * @param  array{recent: string, lock: string, strikes: string, day: string, day_lock: string}  $keys
     */
    private function overrideLockedFor(array $keys): int
    {
        $wait = 0;

        foreach (['lock', 'day_lock'] as $lock) {
            if (RateLimiter::tooManyAttempts($keys[$lock], 1)) {
                $wait = max($wait, RateLimiter::availableIn($keys[$lock]), 1);
            }
        }

        return $wait;
    }

    /**
     * Count a wrong manager PIN and write it to the audit trail. Gives the
     * seconds the till now stops asking for, or 0 while it still asks.
     *
     * @param  array{recent: string, lock: string, strikes: string, day: string, day_lock: string}  $keys
     * @param  array<string, mixed>  $validated
     */
    private function countWrongManagerPin(
        Request $request,
        Gym $gym,
        PosRegister $register,
        array $keys,
        string $outcome,
        array $validated
    ): int {
        RateLimiter::hit($keys['recent'], self::OVERRIDE_WINDOW_SECONDS);
        $wrongToday = RateLimiter::hit($keys['day'], 86400);

        $lockedFor = 0;

        if (RateLimiter::attempts($keys['recent']) >= self::OVERRIDE_MAX_WRONG) {
            $strike = RateLimiter::hit($keys['strikes'], 86400);
            $steps = self::OVERRIDE_LOCKOUT_SECONDS;
            $lockedFor = $steps[min($strike, count($steps)) - 1];

            // The recent count starts again once the stop is over. The day's
            // count and the strikes carry on.
            RateLimiter::clear($keys['recent']);
            RateLimiter::clear($keys['lock']);
            RateLimiter::hit($keys['lock'], $lockedFor);
        }

        if ($wrongToday >= self::OVERRIDE_MAX_WRONG_PER_DAY) {
            // Past the day's cap every wrong PIN stops approvals for
            // OVERRIDE_DAY_LOCKOUT_SECONDS from now, until the day's count
            // runs out. A right PIN once the stop is over still works.
            RateLimiter::clear($keys['day_lock']);
            RateLimiter::hit($keys['day_lock'], self::OVERRIDE_DAY_LOCKOUT_SECONDS);
            $lockedFor = max($lockedFor, self::OVERRIDE_DAY_LOCKOUT_SECONDS);
        }

        $context = is_array($validated['context'] ?? null) ? $validated['context'] : [];

        try {
            // The PIN itself is never written down.
            $this->audit($request, $gym, $register, 'pos_manager_override_refused', [
                'outcome' => $outcome,
                'requested_by_id' => (int) ($request->user()?->id ?? 0),
                'requested_by_name' => (string) ($request->user()?->name ?? ''),
                'scope' => Str::limit(trim((string) (is_scalar($context['scope'] ?? null) ? $context['scope'] : '')), 40, ''),
                'wrong_today' => $wrongToday,
                'locked_for_seconds' => $lockedFor,
            ] + $this->askingDevice($request), trim((string) ($validated['reason'] ?? '')));
        } catch (\Throwable $e) {
            Log::warning('A wrong manager PIN at the till could not be written to the audit trail.', [
                'gym_id' => (int) $gym->id,
                'pos_register_id' => (int) $register->id,
                'error' => $e->getMessage(),
            ]);
        }

        if ($lockedFor > 0) {
            $this->alertOwnerOfOverrideLockout($request, $gym, $register, $wrongToday, $lockedFor);
        }

        return $lockedFor;
    }

    /**
     * Tell the owner the till has stopped taking manager PINs. Nothing else
     * shows them the refused PINs on the audit trail.
     *
     * Once a day per till, by the gym's own clock, however many times it
     * stops. It goes after the till has had its answer, and a failure is only
     * logged, so the alert never holds up or breaks the till. "always",
     * because a wrong PIN is answered with an error status.
     */
    private function alertOwnerOfOverrideLockout(Request $request, Gym $gym, PosRegister $register, int $wrongToday, int $lockedFor): void
    {
        $device = $this->askingDevice($request);
        $onTablet = $device['kiosk_link_id'] !== null;

        // A paired tablet is signed in as the till account, not as whoever
        // is at the counter, so its name would point at the wrong person.
        $staffName = $onTablet ? null : trim((string) ($request->user()?->name ?? ''));
        $everyTill = ! $onTablet && $wrongToday >= self::OVERRIDE_MAX_WRONG_PER_DAY;

        defer(function () use ($gym, $register, $wrongToday, $lockedFor, $device, $staffName, $everyTill): void {
            try {
                try {
                    $now = now(trim((string) $gym->timezone) ?: null);
                } catch (\Throwable) {
                    $now = now();
                }

                $key = sprintf('pos:override-alert:%d:%d:%s', (int) $gym->id, (int) $register->id, $now->toDateString());
                if (! Cache::add($key, true, $now->copy()->endOfDay())) {
                    return;
                }

                $notification = (new PosManagerPinLockoutNotification(
                    $register,
                    $wrongToday,
                    $lockedFor,
                    $staffName,
                    $everyTill,
                    $device['kiosk_link_id'],
                    $device['device_id'],
                ))->locale(GymLocalizationSettingsPayload::defaultLocale($gym));

                app(GymStaffNotifier::class)->send($gym, 'pos_manager_pin_lockout', $notification);
            } catch (\Throwable $e) {
                Log::warning('The owner could not be told that a till stopped taking manager PINs.', [
                    'gym_id' => (int) $gym->id,
                    'pos_register_id' => (int) $register->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }, always: true);
    }

    /**
     * The answer to a wrong manager PIN, with the wait added when this was
     * the one that made the till stop asking.
     */
    private function withLockout(string $message, int $lockedFor): string
    {
        return $lockedFor > 0 ? $message.' '.$this->overrideLockedMessage($lockedFor) : $message;
    }

    private function overrideLockedMessage(int $seconds): string
    {
        $minutes = (int) ceil(max(1, $seconds) / 60);

        if ($minutes <= 1) {
            return 'Too many wrong manager PINs. Try again in a minute.';
        }

        if ($minutes < 90) {
            return sprintf('Too many wrong manager PINs. Try again in %d minutes.', $minutes);
        }

        return sprintf('Too many wrong manager PINs. Try again in %d hours.', (int) ceil($minutes / 60));
    }

    private function lockedOutMessage(string $throttleKey): string
    {
        $seconds = RateLimiter::availableIn($throttleKey);
        $minutes = (int) ceil(max(1, $seconds) / 60);

        return $minutes <= 1
            ? 'Too many wrong PINs. Try again in a minute.'
            : sprintf('Too many wrong PINs. Try again in %d minutes.', $minutes);
    }

    private function bypassesPivot(User $user): bool
    {
        return in_array((string) $user->role, [
            User::ROLE_SOFTWARE_ADMIN,
            User::ROLE_GYM_OWNER,
            User::ROLE_GYM_MANAGER,
        ], true);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function audit(
        Request $request,
        Gym $gym,
        PosRegister $register,
        string $event,
        array $values,
        string $notes = ''
    ): void {
        AuditLog::create([
            'gym_id' => (int) $gym->id,
            'user_id' => $request->user()?->id,
            'auditable_type' => PosRegister::class,
            'auditable_id' => (int) $register->id,
            'event' => $event,
            'new_values' => $values,
            'ip_address' => Str::limit((string) (ClientIp::forRequest($request)->address ?? ''), 45, ''),
            'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            'url' => Str::limit($request->fullUrl(), 500, ''),
            'notes' => $notes !== '' ? $notes : null,
        ]);
    }

    private function parseDate(string $raw): Carbon
    {
        $raw = trim($raw);

        if ($raw === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
            return now()->startOfDay();
        }

        try {
            $parsed = Carbon::createFromFormat('Y-m-d', $raw);
        } catch (\Throwable) {
            $parsed = null;
        }

        return $parsed instanceof Carbon ? $parsed->startOfDay() : now()->startOfDay();
    }

    private function durationMinutes(mixed $from, mixed $to): int
    {
        if (! $from instanceof Carbon) {
            return 0;
        }

        $end = $to instanceof Carbon ? $to : now();

        return (int) max(0, $from->diffInMinutes($end));
    }

    private function iso(mixed $value): ?string
    {
        return $value instanceof Carbon ? $value->toIso8601String() : null;
    }
}
