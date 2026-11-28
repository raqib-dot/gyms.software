<?php

namespace App\Http\Controllers;

use App\Exceptions\PaymentException;
use App\Models\Gym;
use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentDetailPayload;
use App\Services\PaymentService;
use App\Services\PaymentsLedgerPayload;
use App\Services\TenantContext;
use App\Support\Payments\GymPaymentMethods;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

class PaymentController extends Controller
{
    /**
     * The payments ledger: what has been collected, what is waiting and what
     * bounced, plus the switches for how this gym takes money.
     */
    public function index(Request $request, PaymentsLedgerPayload $payload): View
    {
        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        $paymentsPayload = $payload->build($viewer, $request->query());

        return view('payments.index', compact('paymentsPayload'));
    }

    /**
     * JSON slice behind the search box, the filters and the pager.
     */
    public function data(Request $request, PaymentsLedgerPayload $payload): JsonResponse
    {
        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        return response()->json($payload->table($viewer, $request->query()));
    }

    /**
     * JSON slice behind the four cards along the bottom, each of which has its
     * own range dropdown.
     */
    public function insights(Request $request, PaymentsLedgerPayload $payload): JsonResponse
    {
        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        return response()->json($payload->insights($viewer, $request->query()));
    }

    /**
     * Record a payment handed over at the desk.
     *
     * Nothing leaves the building here — no card is charged and no Direct Debit
     * is set up. The money is already in the till; this writes down that it is.
     */
    public function collect(
        Request $request,
        PaymentsLedgerPayload $payload,
        GymPaymentMethods $paymentMethods,
    ): JsonResponse {
        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        if (! $payload->permissions($viewer)['collect']) {
            abort(403, 'You cannot take payments for this gym.');
        }

        $gym = Gym::findOrFail((int) $viewer->gym_id);

        if (! $paymentMethods->enabledMap($gym)[GymPaymentMethods::CASH]) {
            return response()->json([
                'message' => 'Cash at the till is switched off for this gym.',
            ], 422);
        }

        $validated = $request->validate([
            'member_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query->where('gym_id', $gym->id)),
            ],
            // Whole pennies only. The amount used to be checked before it
            // was rounded, so 0.004 passed and was saved as a paid 0.00.
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:100000'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'amount.decimal' => 'Enter the amount with no more than 2 decimal places, for example 12.50.',
            'amount.min' => 'Enter an amount of at least 0.01.',
        ]);

        $payment = Payment::createCashPayment(
            (int) $gym->id,
            (int) $validated['member_id'],
            round((float) $validated['amount'], 2),
        );

        $note = trim((string) ($validated['note'] ?? ''));

        $payment->forceFill([
            'notes' => $note !== '' ? $note : null,
            'processed_by' => (int) $viewer->id,
            'metadata' => array_merge($payment->metadata ?? [], [
                'collected_at_till' => true,
                'collected_by' => (int) $viewer->id,
            ]),
        ])->save();

        Log::info('Cash payment recorded from the payments ledger', [
            'payment_id' => $payment->id,
            'gym_id' => $gym->id,
            'viewer_id' => $viewer->id,
        ]);

        return response()->json([
            'message' => 'Payment recorded.',
            'reference' => $payment->payment_reference,
            'metrics' => $this->freshMetrics($payload, $viewer),
        ]);
    }

    /**
     * Members the cash dialog can take a payment from.
     */
    public function collectableMembers(Request $request, PaymentsLedgerPayload $payload): JsonResponse
    {
        $viewer = $request->user();

        if (! $payload->permissions($viewer)['collect']) {
            abort(403);
        }

        $term = trim((string) $request->query('search', ''));

        $members = User::query()
            ->where('gym_id', (int) $viewer->gym_id)
            ->where('role', 'member')
            ->when($term !== '', function ($query) use ($term): void {
                $like = '%'.$term.'%';

                $query->where(function ($scoped) use ($like): void {
                    $scoped->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('email', 'like', $like)
                        ->orWhere('member_number', 'like', $like)
                        ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", [$like]);
                });
            })
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->limit(20)
            ->get(['id', 'first_name', 'last_name', 'email', 'member_number']);

        return response()->json([
            'members' => $members->map(fn (User $member): array => [
                'id' => (int) $member->id,
                'name' => trim($member->first_name.' '.$member->last_name),
                'email' => $member->email,
                'member_number' => $member->member_number,
            ])->all(),
        ]);
    }

    /**
     * Switch one payment method on or off.
     *
     * This writes the same gym settings the integrations screen does, so both
     * places always agree about what is on.
     */
    public function updateMethods(
        Request $request,
        PaymentsLedgerPayload $payload,
        GymPaymentMethods $paymentMethods,
    ): JsonResponse {
        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        if (! $payload->permissions($viewer)['manage']) {
            abort(403, 'You cannot change how this gym takes payments.');
        }

        $validated = $request->validate([
            'method' => ['required', 'string', Rule::in(GymPaymentMethods::KEYS)],
            'enabled' => ['required', 'boolean'],
        ]);

        $gym = Gym::findOrFail((int) $viewer->gym_id);
        $method = (string) $validated['method'];
        $enabled = (bool) $validated['enabled'];

        if ($enabled) {
            $errors = $paymentMethods->validate($gym, [$method]);

            if ($errors !== []) {
                return response()->json(['message' => implode(' ', $errors)], 422);
            }
        }

        $state = $paymentMethods->toggle($gym, $method, $enabled);
        $gym->refresh();

        $blocked = $enabled === false && $state[$method] === true;

        return response()->json([
            'message' => $blocked
                ? 'Cash at the till stays on while both providers are off, so you can still take money.'
                : 'Payment methods updated.',
            'methods' => $payload->methods($gym),
            'providers' => $payload->providerPerformance($gym),
        ]);
    }

    /**
     * Try a failed payment again against the member's saved card or mandate.
     */
    public function retry(Request $request, Payment $payment, PaymentService $paymentService): JsonResponse
    {
        $this->assertPaymentBelongsToCurrentGym($request, $payment);

        $viewer = $request->user();

        if (! app(PaymentsLedgerPayload::class)->permissions($viewer)['collect']) {
            abort(403, 'You cannot retry payments for this gym.');
        }

        if (! $payment->canBeRetried()) {
            return response()->json([
                'message' => 'This payment has had all the retries it gets.',
            ], 422);
        }

        try {
            $attempt = $paymentService->retryPayment($payment);
        } catch (PaymentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        } catch (Throwable $exception) {
            Log::error('Payment retry failed unexpectedly from the payments ledger', [
                'payment_id' => $payment->id,
                'gym_id' => $payment->gym_id,
                'viewer_id' => $viewer?->id,
                'error' => $exception->getMessage(),
            ]);

            return response()->json(['message' => 'Unable to retry this payment right now.'], 500);
        }

        // Only now, after the retry has been written, so the retry itself is
        // stored exactly as before. The tiles count "this month" at the gym.
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        // A Direct Debit is only asked for here; the bank confirms it days
        // later. A card charge Stripe has not finished yet is not the bank's.
        return response()->json([
            'message' => match (true) {
                $attempt->status === 'succeeded' => 'Payment collected.',
                $attempt->payment_method === 'card' => 'The card payment is still going through. It will show as paid once the card company confirms it.',
                default => 'Payment requested. It will show as paid once the bank confirms it.',
            },
            'metrics' => $this->freshMetrics(app(PaymentsLedgerPayload::class), $viewer),
        ]);
    }

    /**
     * The headline tiles after a payment was taken or retried, so the page
     * can show totals that include it.
     *
     * The money is already recorded by the time this runs. A failure here
     * must not turn that into an error for staff, who would then take the
     * payment again, so it gives null and the page keeps the tiles it has.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function freshMetrics(PaymentsLedgerPayload $payload, User $viewer): ?array
    {
        try {
            return $payload->metricsFor($viewer);
        } catch (Throwable $exception) {
            Log::warning('Could not rebuild the payments tiles after a payment', [
                'gym_id' => $viewer->gym_id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Display one payment including refund history and actions.
     */
    public function show(Request $request, Payment $payment, PaymentDetailPayload $payload): View
    {
        $this->assertPaymentBelongsToCurrentGym($request, $payment);

        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        return view('payments.show', [
            'paymentDetailPayload' => $payload->build($viewer, $payment),
        ]);
    }

    /**
     * Process a refund for one payment from the ledger detail screen.
     */
    public function refund(
        Request $request,
        Payment $payment,
        PaymentService $paymentService,
        PaymentDetailPayload $payload,
    ): RedirectResponse|JsonResponse {
        $this->assertPaymentBelongsToCurrentGym($request, $payment);

        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);
        $canProcessRefund = $viewer && in_array((string) $viewer->role, ['gym_owner', 'gym_admin'], true);

        if (!$canProcessRefund) {
            abort(403, 'Only gym owners or gym admins can process refunds.');
        }

        $validated = $request->validate([
            // Same rule as cash taken: 0.004 would round to a 0.00 refund.
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01'],
            'reason' => ['required', 'string', 'max:255'],
        ], [
            'amount.decimal' => 'Enter the refund with no more than 2 decimal places, for example 12.50.',
            'amount.min' => 'Enter a refund of at least 0.01.',
        ]);

        try {
            $paymentService->refundPaymentRecord(
                $payment,
                round((float) $validated['amount'], 2),
                trim((string) $validated['reason']),
                $viewer,
            );
        } catch (PaymentException $exception) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return redirect()
                ->route('payments.show', $payment)
                ->with('error', $exception->getMessage());
        } catch (Throwable $exception) {
            Log::error('Payment refund failed unexpectedly from payments ledger', [
                'payment_id' => $payment->id,
                'gym_id' => $payment->gym_id,
                'viewer_id' => $request->user()?->id,
                'error' => $exception->getMessage(),
            ]);

            if ($request->wantsJson()) {
                return response()->json(['message' => 'Unable to process this refund right now.'], 500);
            }

            return redirect()
                ->route('payments.show', $payment)
                ->with('error', 'Unable to process this refund right now.');
        }

        // A refund of a till sale that renewed or started a membership can take
        // that membership back. Say what happened to it, so an owner who meant
        // the member to keep it knows to put it right.
        $membership = $paymentService->tillMembershipOutcomeOfLastRefund();
        $message = 'Refund processed and recorded on the ledger.';
        if ($membership !== null && trim((string) $membership['message']) !== '') {
            $message .= ' '.trim((string) $membership['message']);
        }

        if ($request->wantsJson()) {
            return response()->json([
                'message' => $message,
                'membership' => $membership,
                'payload' => $payload->build($viewer, $payment->fresh() ?? $payment),
            ]);
        }

        return redirect()
            ->route('payments.show', $payment)
            ->with('success', $message);
    }

    /**
     * Save the internal memo shown on the payment detail screen.
     */
    public function updateNote(Request $request, Payment $payment, PaymentDetailPayload $payload): JsonResponse
    {
        $this->assertPaymentBelongsToCurrentGym($request, $payment);

        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        if (! $payload->permissions($viewer)['manage']) {
            abort(403, 'You cannot edit payment notes for this gym.');
        }

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $note = trim((string) ($validated['note'] ?? ''));

        $payment->forceFill([
            'notes' => $note !== '' ? $note : null,
            'metadata' => array_merge($payment->metadata ?? [], [
                'note_updated_by' => (int) $viewer->id,
                'note_updated_at' => now()->toIso8601String(),
            ]),
        ])->save();

        return response()->json([
            'message' => $note !== '' ? 'Note saved.' : 'Note removed.',
            'payload' => $payload->build($viewer, $payment->fresh() ?? $payment),
        ]);
    }

    /**
     * A printable receipt for one payment, opened in its own tab.
     */
    public function receipt(Request $request, Payment $payment, PaymentService $paymentService): View
    {
        $this->assertPaymentBelongsToCurrentGym($request, $payment);

        TenantContext::applyGymTimezoneByGymId((int) $request->user()->gym_id);

        return view('payments.receipt', [
            'payment' => $payment,
            'receipt' => $paymentService->generateReceipt($payment),
        ]);
    }

    private function assertPaymentBelongsToCurrentGym(Request $request, Payment $payment): void
    {
        abort_unless((int) $payment->gym_id === (int) $request->user()->gym_id, 404);
    }
}
