<?php

namespace App\Http\Controllers\Gym;

use App\Exceptions\PaymentException;
use App\Http\Controllers\Controller;
use App\Models\MemberBillingProfile;
use App\Models\Payment;
use App\Models\User;
use App\Services\GoCardlessInstalmentScheduleService;
use App\Services\GoCardlessMemberDetailPayload;
use App\Services\GoCardlessMemberOutboundPaymentService;
use App\Services\GoCardlessMembersPayload;
use App\Services\GoCardlessProfileActionsService;
use App\Services\GoCardlessProfileSyncService;
use App\Services\PaymentService;
use App\Services\TenantContext;
use App\Support\CsvCell;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class GoCardlessMembersController extends Controller
{
    public function index(Request $request, GoCardlessMembersPayload $payload): View
    {
        $viewer = $request->user();
        $this->ensureConsoleAccess($viewer);
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        return view('gym.payments.gocardless-members.index', [
            'gocardlessMembersPayload' => $payload->build($viewer, $request->query()),
        ]);
    }

    public function data(Request $request, GoCardlessMembersPayload $payload): JsonResponse
    {
        $viewer = $request->user();
        $this->ensureConsoleAccess($viewer);
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        return response()->json([
            'payload' => $payload->build($viewer, $request->query()),
        ]);
    }

    public function export(Request $request, GoCardlessMembersPayload $payload): StreamedResponse
    {
        $viewer = $request->user();
        $this->ensureConsoleAccess($viewer);
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        $export = $payload->exportRows($viewer, $request->query());

        return response()->streamDownload(function () use ($export): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, $export['header']);
            foreach ($export['rows'] as $row) {
                fputcsv($handle, CsvCell::row($row));
            }
            fclose($handle);
        }, 'gocardless-members-'.now()->format('Y-m-d').'.csv', [
            'Content-Type' => 'text/csv',
        ]);
    }

    public function show(
        Request $request,
        string $profile,
        GoCardlessProfileSyncService $profileSyncService,
        GoCardlessMemberDetailPayload $payload,
    ): View|RedirectResponse {
        $viewer = $request->user();
        $this->ensureConsoleAccess($viewer);
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);
        $profile = $this->resolveProfile($viewer, $profile);
        if ($profile instanceof RedirectResponse) {
            return $profile;
        }

        $profileSyncService->syncProfile($profile);
        $profile->refresh();

        return view('gym.payments.gocardless-members.show', [
            'gocardlessMemberPayload' => $payload->build($profile, $request->query()),
        ]);
    }

    public function showData(
        Request $request,
        string $profile,
        GoCardlessProfileSyncService $profileSyncService,
        GoCardlessMemberDetailPayload $payload,
    ): JsonResponse|RedirectResponse {
        $viewer = $request->user();
        $this->ensureConsoleAccess($viewer);
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);
        $profile = $this->resolveProfile($viewer, $profile);
        if ($profile instanceof RedirectResponse) {
            return $profile;
        }

        // Filtering and paging skip the provider round-trip; the explicit
        // refresh button asks for a re-sync.
        if ($request->boolean('sync')) {
            $profileSyncService->syncProfile($profile);
            $profile->refresh();
        }

        return response()->json([
            'payload' => $payload->build($profile, $request->query()),
        ]);
    }

    public function showExport(
        Request $request,
        string $profile,
        GoCardlessMemberDetailPayload $payload,
    ): StreamedResponse|RedirectResponse {
        $viewer = $request->user();
        $this->ensureConsoleAccess($viewer);
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);
        $profile = $this->resolveProfile($viewer, $profile);
        if ($profile instanceof RedirectResponse) {
            return $profile;
        }

        $export = $payload->exportRows($profile, $request->query());

        return response()->streamDownload(function () use ($export): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, $export['header']);
            foreach ($export['rows'] as $row) {
                fputcsv($handle, CsvCell::row($row));
            }
            fclose($handle);
        }, 'gocardless-payments-'.$profile->id.'-'.now()->format('Y-m-d').'.csv', [
            'Content-Type' => 'text/csv',
        ]);
    }

    public function pauseSubscription(
        Request $request,
        string $profile,
        GoCardlessProfileActionsService $actionsService,
        GoCardlessMemberDetailPayload $payload,
    ): JsonResponse|RedirectResponse {
        return $this->runProfileAction(
            $request,
            $profile,
            fn (MemberBillingProfile $resolved) => $actionsService->pauseSubscription($resolved),
            'Subscription paused.',
            $payload,
        );
    }

    public function resumeSubscription(
        Request $request,
        string $profile,
        GoCardlessProfileActionsService $actionsService,
        GoCardlessMemberDetailPayload $payload,
    ): JsonResponse|RedirectResponse {
        return $this->runProfileAction(
            $request,
            $profile,
            fn (MemberBillingProfile $resolved) => $actionsService->resumeSubscription($resolved),
            'Subscription resumed.',
            $payload,
        );
    }

    public function cancelMandate(
        Request $request,
        string $profile,
        GoCardlessProfileActionsService $actionsService,
        GoCardlessMemberDetailPayload $payload,
    ): JsonResponse|RedirectResponse {
        return $this->runProfileAction(
            $request,
            $profile,
            fn (MemberBillingProfile $resolved) => $actionsService->cancelMandate($resolved),
            'Mandate cancelled.',
            $payload,
        );
    }

    public function refund(
        Request $request,
        string $profile,
        PaymentService $paymentService,
        GoCardlessMemberDetailPayload $payload,
    ): JsonResponse|RedirectResponse {
        $viewer = $request->user();
        $this->ensureConsoleAccess($viewer);
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);
        $profile = $this->resolveProfile($viewer, $profile);
        if ($profile instanceof RedirectResponse) {
            return $profile;
        }

        $validated = $request->validate([
            'payment_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $payment = Payment::query()
            ->where('id', (int) $validated['payment_id'])
            ->where('gym_id', $profile->gym_id)
            ->where('user_id', $profile->user_id)
            ->where('payment_provider', 'gocardless')
            ->firstOrFail();

        try {
            $paymentService->refundPaymentRecord(
                $payment,
                round((float) $validated['amount'], 2),
                trim((string) $validated['reason']),
                $viewer,
            );
        } catch (PaymentException $exception) {
            return $this->actionError($request, $profile, $exception->getMessage());
        } catch (\Throwable $exception) {
            Log::error('GoCardless refund failed unexpectedly', [
                'profile_id' => $profile->id,
                'payment_id' => $payment->id,
                'viewer_id' => $viewer->id,
                'error' => $exception->getMessage(),
            ]);

            return $this->actionError($request, $profile, 'Unable to process the GoCardless refund right now.');
        }

        return $this->actionSuccess($request, $profile, 'GoCardless refund processed successfully.', $payload);
    }

    public function createInstalmentSchedule(
        Request $request,
        string $profile,
        GoCardlessInstalmentScheduleService $instalments,
        GoCardlessMemberDetailPayload $payload,
    ): JsonResponse|RedirectResponse {
        $this->ensureConsoleAccess($request->user());
        TenantContext::applyGymTimezoneByGymId((int) $request->user()->gym_id);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'total_amount' => ['required', 'numeric', 'min:0.02', 'max:100000'],
            'instalment_count' => [
                'required',
                'integer',
                'min:'.GoCardlessInstalmentScheduleService::MIN_INSTALMENTS,
                'max:'.GoCardlessInstalmentScheduleService::MAX_INSTALMENTS,
            ],
            'interval_unit' => ['required', 'string', Rule::in(GoCardlessInstalmentScheduleService::INTERVAL_UNITS)],
            'interval' => ['nullable', 'integer', 'min:1', 'max:12'],
            'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ], [
            'start_date.after_or_equal' => 'The first instalment cannot be in the past.',
        ]);

        return $this->runProfileAction(
            $request,
            $profile,
            fn (MemberBillingProfile $resolved) => $instalments->create(
                $resolved,
                (string) $validated['name'],
                round((float) $validated['total_amount'], 2),
                (int) $validated['instalment_count'],
                (string) $validated['interval_unit'],
                (int) ($validated['interval'] ?? 1),
                Carbon::createFromFormat('Y-m-d', (string) $validated['start_date'])->startOfDay(),
                $request->user(),
            ),
            'Instalment plan set up. GoCardless collects each instalment on its date.',
            $payload,
        );
    }

    public function cancelInstalmentSchedule(
        Request $request,
        string $profile,
        string $schedule,
        GoCardlessInstalmentScheduleService $instalments,
        GoCardlessMemberDetailPayload $payload,
    ): JsonResponse|RedirectResponse {
        return $this->runProfileAction(
            $request,
            $profile,
            fn (MemberBillingProfile $resolved) => $instalments->cancel($resolved, $schedule),
            'Instalment plan cancelled. No further instalments will be collected.',
            $payload,
        );
    }

    public function sendOutboundPayment(
        Request $request,
        string $profile,
        GoCardlessMemberOutboundPaymentService $outboundPayments,
        GoCardlessMemberDetailPayload $payload,
    ): JsonResponse|RedirectResponse {
        $this->ensureConsoleAccess($request->user());

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:100000'],
            'description' => ['required', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:'.GoCardlessMemberOutboundPaymentService::MAX_REFERENCE_LENGTH],
        ]);

        return $this->runProfileAction(
            $request,
            $profile,
            fn (MemberBillingProfile $resolved) => $outboundPayments->send(
                $resolved,
                round((float) $validated['amount'], 2),
                (string) $validated['description'],
                isset($validated['reference']) ? (string) $validated['reference'] : null,
                $request->user(),
            ),
            'Payment sent to GoCardless. It may need approving in your GoCardless dashboard before it goes out.',
            $payload,
        );
    }

    public function cancelOutboundPayment(
        Request $request,
        string $profile,
        string $outbound,
        GoCardlessMemberOutboundPaymentService $outboundPayments,
        GoCardlessMemberDetailPayload $payload,
    ): JsonResponse|RedirectResponse {
        return $this->runProfileAction(
            $request,
            $profile,
            fn (MemberBillingProfile $resolved) => $outboundPayments->cancel($resolved, $outbound),
            'Payment cancelled.',
            $payload,
        );
    }

    private function runProfileAction(
        Request $request,
        string $profile,
        callable $action,
        string $successMessage,
        GoCardlessMemberDetailPayload $payload,
    ): JsonResponse|RedirectResponse {
        $viewer = $request->user();
        $this->ensureConsoleAccess($viewer);
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);
        $profile = $this->resolveProfile($viewer, $profile);
        if ($profile instanceof RedirectResponse) {
            return $profile;
        }

        try {
            $action($profile);
        } catch (\RuntimeException $exception) {
            return $this->actionError($request, $profile, $exception->getMessage());
        } catch (\Throwable $exception) {
            Log::error('GoCardless profile action failed unexpectedly', [
                'profile_id' => $profile->id,
                'viewer_id' => $viewer->id,
                'error' => $exception->getMessage(),
            ]);

            return $this->actionError($request, $profile, 'Unable to reach GoCardless right now. Try again.');
        }

        return $this->actionSuccess($request, $profile, $successMessage, $payload);
    }

    private function actionSuccess(
        Request $request,
        MemberBillingProfile $profile,
        string $message,
        GoCardlessMemberDetailPayload $payload,
    ): JsonResponse|RedirectResponse {
        if ($request->wantsJson()) {
            return response()->json([
                'message' => $message,
                'payload' => $payload->build($profile->refresh(), $request->query()),
            ]);
        }

        return redirect()
            ->route('gym.payments.gocardless-members.show', $profile)
            ->with('success', $message);
    }

    private function actionError(Request $request, MemberBillingProfile $profile, string $message): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return response()->json(['message' => $message], 422);
        }

        return redirect()
            ->route('gym.payments.gocardless-members.show', $profile)
            ->with('error', $message);
    }

    private function ensureConsoleAccess(?User $user): void
    {
        abort_unless($user instanceof User, 403);

        if (in_array((string) $user->role, ['gym_owner', 'gym_admin'], true)) {
            return;
        }

        abort(403, 'Billing operations access required.');
    }

    private function resolveProfile(?User $viewer, string $profile): MemberBillingProfile|RedirectResponse
    {
        if (!MemberBillingProfile::storageReady(false)) {
            return redirect()
                ->route('gym.payments.gocardless-members.index')
                ->with('error', 'GoCardless billing records are not available on this gym database yet. Run the latest tenant billing migrations to load member billing profiles.');
        }

        $resolved = MemberBillingProfile::query()->findOrFail((int) $profile);
        abort_unless((int) $resolved->gym_id === (int) $viewer?->gym_id, 404);

        return $resolved;
    }
}
