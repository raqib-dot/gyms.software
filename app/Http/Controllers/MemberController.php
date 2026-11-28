<?php

namespace App\Http\Controllers;

use App\Exceptions\Sms\SmsOperationException;
use App\Exceptions\Sms\SmsSentButNotRecordedException;
use App\Exceptions\MembershipException;
use App\Exceptions\MemberBillingStillActiveException;
use App\Mail\MemberCredentialsMail;
use App\Mail\MemberManualEmailMail;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\GymSmsAddon;
use App\Models\KioskLink;
use App\Models\User;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Transaction;
use App\Services\MembershipService;
use App\Services\CheckInService;
use App\Services\BiometricService;
use App\Services\MemberCsvService;
use App\Services\MemberCredentialsEmailService;
use App\Services\MemberDeletionService;
use App\Services\MemberPhoneVerificationService;
use App\Services\MembersIndexPayload;
use App\Services\MemberViewPayload;
use App\Services\QrCodeService;
use App\Services\SmsAddonService;
use App\Services\TenantContext;
use App\Support\EmailConsent;
use App\Support\MemberFilePaths;
use App\Support\Kiosk\FingerprintReaderUrl;
use App\Support\MemberQrPayload;
use App\Support\SmsPhoneNumber;
use App\Exceptions\BiometricException;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class MemberController extends Controller
{
    /** Ceiling on a single selection, so one click cannot fan out unbounded work. */
    private const BULK_LIMIT = 500;

    /**
     * How long one turn of a member import runs before it stops between rows
     * (see import). Well under nginx's usual 60 second wait and Cloudflare's
     * 100, because the row in hand is always finished and one row can take
     * a few seconds.
     */
    private const IMPORT_TURN_SECONDS = 20.0;

    /**
     * How long the per-gym import lock lasts if a turn dies without letting
     * it go. Released as soon as a turn ends; this only matters for a crash.
     */
    private const IMPORT_LOCK_SECONDS = 600;

    public function __construct(
        protected MembershipService $membershipService,
        protected CheckInService $checkInService,
        protected BiometricService $biometricService,
        protected QrCodeService $qrCodeService
    ) {}

    /**
     * Display a listing of members.
     */
    public function index(Request $request, MembersIndexPayload $payload): View
    {
        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        $membersPayload = $payload->build($viewer, $request->query());

        return view('members.index', compact('membersPayload'));
    }

    /**
     * JSON slice behind the members table — filter, sort and page changes.
     */
    public function data(Request $request, MembersIndexPayload $payload): JsonResponse
    {
        $viewer = $request->user();
        TenantContext::applyGymTimezoneByGymId((int) $viewer->gym_id);

        return response()->json($payload->table($viewer, $request->query()));
    }

    /**
     * Act on a selection from the members table.
     *
     * Every action re-resolves the members from the viewer's own gym and checks
     * the same policy the single-member routes do, so a hand-crafted list of ids
     * cannot reach anything the staff member could not open one at a time.
     */
    public function bulk(Request $request): JsonResponse
    {
        $viewer = $request->user();

        $validated = $request->validate([
            'action' => ['required', Rule::in(['email', 'sms', 'change_plan', 'delete'])],
            'ids' => ['required', 'array', 'min:1', 'max:' . self::BULK_LIMIT],
            'ids.*' => ['integer'],
            'subject' => ['required_if:action,email', 'string', 'max:150'],
            'message' => ['required_if:action,email', 'string', 'max:5000'],
            'body' => ['required_if:action,sms', 'string', 'max:1000'],
            'plan_id' => ['required_if:action,change_plan', 'integer'],
            'immediate' => ['sometimes', 'boolean'],
        ]);

        $members = User::query()
            ->where('gym_id', $viewer->gym_id)
            ->where('role', User::ROLE_MEMBER)
            ->whereIn('id', array_map('intval', $validated['ids']))
            ->with('activeMembership')
            ->get();

        if ($members->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'None of the selected members are available.'], 422);
        }

        return match ($validated['action']) {
            'email' => $this->bulkEmail($viewer, $members, $validated['subject'], $validated['message']),
            'sms' => $this->bulkSms($viewer, $members, $validated['body']),
            'change_plan' => $this->bulkChangePlan($viewer, $members, (int) $validated['plan_id'], $request->boolean('immediate', true)),
            default => $this->bulkDelete($viewer, $members),
        };
    }

    /**
     * @param  \Illuminate\Support\Collection<int, User>  $members
     */
    private function bulkEmail(User $viewer, $members, string $subject, string $message): JsonResponse
    {
        $gym = Gym::query()->findOrFail((int) $viewer->gym_id);
        $subject = trim($subject);
        $message = trim($message);
        $sent = 0;
        $skipped = [];

        foreach ($members as $member) {
            if ($viewer->cannot('update', $member)) {
                $skipped[] = ['name' => $member->full_name, 'reason' => 'Not permitted'];
                continue;
            }

            $email = is_string($member->email) ? trim($member->email) : '';
            if ($email === '') {
                $skipped[] = ['name' => $member->full_name, 'reason' => 'No email address'];
                continue;
            }

            try {
                Mail::to($email)->send(new MemberManualEmailMail(
                    gym: $gym,
                    member: $member,
                    subjectLine: $subject,
                    messageBody: $message
                ));
                $sent++;
            } catch (\Throwable $e) {
                $skipped[] = ['name' => $member->full_name, 'reason' => $e->getMessage()];
            }
        }

        return $this->bulkResult($sent, $skipped, 'Emailed :count member|Emailed :count members');
    }

    /**
     * @param  \Illuminate\Support\Collection<int, User>  $members
     */
    private function bulkSms(User $viewer, $members, string $body): JsonResponse
    {
        $addon = $viewer->gym?->smsAddon;
        if (!$addon instanceof GymSmsAddon) {
            return response()->json([
                'success' => false,
                'message' => 'No active SMS number is configured for this gym.',
            ], 422);
        }

        $service = app(SmsAddonService::class);
        $body = trim($body);
        $sent = 0;
        $skipped = [];

        foreach ($members as $member) {
            if ($viewer->cannot('update', $member)) {
                $skipped[] = ['name' => $member->full_name, 'reason' => 'Not permitted'];
                continue;
            }

            try {
                $service->sendToMember($addon, $member, $body);
                $sent++;
            } catch (SmsOperationException $e) {
                $skipped[] = ['name' => $member->full_name, 'reason' => $e->getMessage()];
            } catch (SmsSentButNotRecordedException) {
                // The text went out and was paid for. Listing it as skipped
                // invited staff to send it again.
                $sent++;
            } catch (\Throwable $e) {
                $skipped[] = ['name' => $member->full_name, 'reason' => $e->getMessage()];
            }
        }

        return $this->bulkResult($sent, $skipped, 'Messaged :count member|Messaged :count members');
    }

    /**
     * @param  \Illuminate\Support\Collection<int, User>  $members
     */
    private function bulkChangePlan(User $viewer, $members, int $planId, bool $immediate): JsonResponse
    {
        $plan = MembershipPlan::query()
            ->where('gym_id', $viewer->gym_id)
            ->find($planId);

        if (!$plan instanceof MembershipPlan) {
            return response()->json(['success' => false, 'message' => 'That membership plan is not available.'], 422);
        }

        $changed = 0;
        $skipped = [];

        foreach ($members as $member) {
            if ($viewer->cannot('manageMembership', $member)) {
                $skipped[] = ['name' => $member->full_name, 'reason' => 'Not permitted'];
                continue;
            }

            $membership = $member->activeMembership;
            if (!$membership instanceof Membership) {
                $skipped[] = ['name' => $member->full_name, 'reason' => 'No active membership'];
                continue;
            }

            if ((int) $membership->membership_plan_id === $plan->id) {
                $skipped[] = ['name' => $member->full_name, 'reason' => 'Already on this plan'];
                continue;
            }

            try {
                $this->membershipService->changePlan($membership, $plan, $immediate);
                $changed++;
            } catch (MembershipException $e) {
                $skipped[] = ['name' => $member->full_name, 'reason' => $e->getMessage()];
            } catch (\Throwable $e) {
                $skipped[] = ['name' => $member->full_name, 'reason' => $e->getMessage()];
            }
        }

        return $this->bulkResult($changed, $skipped, 'Moved :count member to ' . $plan->name . '|Moved :count members to ' . $plan->name);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, User>  $members
     */
    private function bulkDelete(User $viewer, $members): JsonResponse
    {
        $deleted = 0;
        $skipped = [];

        // Each delete can call GoCardless or Stripe. Keep going if the browser
        // or proxy gives up on a long list, so no member is left half done.
        ignore_user_abort(true);
        @set_time_limit(0);

        foreach ($members as $member) {
            if ($viewer->cannot('delete', $member)) {
                $skipped[] = ['name' => $member->full_name, 'reason' => 'Not permitted'];
                continue;
            }

            // Stops their Direct Debit or card subscription first. A member
            // whose subscription cannot be stopped is kept and listed as skipped.
            try {
                app(MemberDeletionService::class)->deleteMember($member);
            } catch (MemberBillingStillActiveException $e) {
                $skipped[] = ['name' => $member->full_name, 'reason' => $e->getMessage()];
                continue;
            }
            $deleted++;
        }

        return $this->bulkResult($deleted, $skipped, 'Deleted :count member|Deleted :count members');
    }

    /**
     * @param  array<int, array{name: string, reason: string}>  $skipped
     */
    private function bulkResult(int $count, array $skipped, string $summary): JsonResponse
    {
        $message = trans_choice($summary, $count, ['count' => number_format($count)]);

        if ($skipped !== []) {
            $message .= '. ' . count($skipped) . ' skipped.';
        }

        return response()->json([
            'success' => $count > 0,
            'count' => $count,
            'message' => $count > 0 ? $message : 'Nothing was changed. ' . count($skipped) . ' skipped.',
            'skipped' => $skipped,
        ], $count > 0 ? 200 : 422);
    }

    /**
     * Export members as CSV for the current gym.
     *
     * `ids[]` narrows the file to a selection made on the members table; without
     * it the whole gym is exported as before.
     */
    public function export(Request $request)
    {
        $gymId = (int) $request->user()->gym_id;

        $validated = $request->validate([
            'ids' => ['sometimes', 'array', 'max:' . self::BULK_LIMIT],
            'ids.*' => ['integer'],
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['ids'] ?? [])));

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="members-export-' . now()->format('Y-m-d') . '.csv"',
        ];

        $callback = app(MemberCsvService::class)->exportMembersCallback($gymId, $ids);

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Show the import members page.
     */
    public function importForm(Request $request): View
    {
        $memberImportPayload = [
            'urls' => [
                'import' => route('members.import'),
                'template' => route('members.import.template'),
                'membersIndex' => route('members.index'),
            ],
            'csvHeaders' => MemberCsvService::CSV_HEADERS,
            'exampleRow' => app(MemberCsvService::class)->exampleRow(),
            'maxFileSizeMb' => 10,
        ];

        return view('members.import', compact('memberImportPayload'));
    }

    /**
     * Download an import template CSV with an example row.
     */
    public function downloadImportTemplate(Request $request)
    {
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="members-import-template.csv"',
        ];

        $callback = app(MemberCsvService::class)->importTemplateCallback();

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Import members from CSV into the current gym.
     */
    public function import(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'csv_file' => ['required', 'file', 'mimes:csv,txt', 'max:10240'],
            'start' => ['sometimes', 'integer', 'min:0'],
        ]);

        $gymId = (int) $request->user()->gym_id;

        // One import turn per gym at a time. A turn that outlasted the web
        // server's wait carries on out of sight, and pressing Import Members
        // again then ran the same rows twice at once: both found no member
        // for a row and both added one. The page waits and tries again.
        $lock = Cache::lock('member-import:'.$gymId, self::IMPORT_LOCK_SECONDS);
        if (! $lock->get()) {
            $busy = 'Another import for this gym is still running. Wait a minute, then press Import Members again.';

            if ($request->wantsJson()) {
                return response()->json(['message' => $busy, 'busy' => true], Response::HTTP_CONFLICT);
            }

            return redirect()->route('members.import.form')->with('error', $busy);
        }

        // A turn that dies (out of memory, say) never reaches the finally
        // below, and the gym could not import again until the lock ran out.
        register_shutdown_function(static function () use ($lock): void {
            try {
                $lock->release();
            } catch (\Throwable) {
                // Already let go, or the cache cannot be reached: it runs out by itself.
            }
        });

        try {
            return $this->importTurn($request, $validated, $gymId);
        } finally {
            $lock->release();
        }
    }

    /**
     * One turn of a member import, run while the gym's import lock is held.
     *
     * @param  array<string,mixed>  $validated
     */
    private function importTurn(Request $request, array $validated, int $gymId): RedirectResponse|JsonResponse
    {
        // The package's member cap applies to imported members too, as it
        // does on the member form and at the till. Without it one file could
        // add thousands of members on a package paid for a hundred. Counted
        // again on every turn, so the members earlier turns added count.
        $gym = Gym::query()->findOrFail($gymId);
        $newMemberSlots = $gym->memberSlotsLeft();

        // A big file took longer than the web server and Cloudflare wait for
        // a reply (about a minute), so staff got an error page while the
        // import went on unseen. The import page sends the file in turns:
        // each stops between rows after IMPORT_TURN_SECONDS and the page
        // sends the file again from results.next_start. Keep going if the tab
        // is closed mid-turn, so the row in hand is finished, not cut short.
        ignore_user_abort(true);
        @set_time_limit(0);

        // Only a page that sends `start` knows to send the rest of the file.
        // An import page loaded before this change, or a node whose page
        // build is older than its code, sends the file once and takes the
        // reply as the end. It still gets every row in one go.
        $inTurns = array_key_exists('start', $validated);

        $results = app(MemberCsvService::class)->importMembers(
            $gymId,
            $validated['csv_file'],
            $newMemberSlots,
            $newMemberSlots === null ? null : $this->memberLimitMessage($gym),
            (int) ($validated['start'] ?? 0),
            $inTurns ? self::IMPORT_TURN_SECONDS : null,
        );

        $finished = $results['next_start'] === null;

        $message = ($finished ? 'Import complete' : 'Import not finished')
            .": {$results['created']} created, {$results['updated']} updated";
        if ($results['restored'] > 0) {
            $message .= ", {$results['restored']} restored";
        }
        if ($results['failed'] > 0) {
            $message .= ", {$results['failed']} failed";
        }
        $message .= '.';

        if (! $finished) {
            // +2: next_start counts from the first row under the headers.
            $message .= ' Rows from row '.($results['next_start'] + 2).' on are not imported yet.';
        }

        // Staff need to know, or the member keeps typing the old PIN and the
        // kiosk checks in whoever has it now.
        $newPinRows = $results['new_pins'] ?? [];
        if ($newPinRows !== []) {
            $message .= count($newPinRows) === 1
                ? ' The member restored on row '.$newPinRows[0].' has a new PIN, because another member now has their old one. Their profile shows the new PIN.'
                : ' The members restored on rows '.implode(', ', $newPinRows).' have new PINs, because other members now have their old ones. Their profiles show the new PINs.';
        }

        if ($request->wantsJson()) {
            return response()->json([
                'message' => $message,
                'results' => $results,
            ]);
        }

        return redirect()
            ->route('members.import.form')
            ->with('import_results', $results)
            ->with($results['failed'] > 0 || ! $finished ? 'error' : 'success', $message);
    }

    /**
     * What the member form and the import say when the package is full.
     */
    private function memberLimitMessage(Gym $gym): string
    {
        $maxMembers = (int) $gym->packageLimit('max_members');

        return "This gym has reached its package limit of {$maxMembers} members. Please upgrade your plan.";
    }

    /**
     * Show the form for creating a new member.
     */
    public function create(Request $request): View
    {
        $gym = Gym::query()->findOrFail((int) $request->user()->gym_id);
        TenantContext::applyGymTimezoneByGymId($gym->id);

        $plans = MembershipPlan::where('gym_id', $gym->id)
            ->where('is_active', true)
            ->sellableBy($gym)
            ->orderBy('display_order')
            ->orderBy('id')
            ->get();

        $symbol = $this->currencySymbol((string) ($gym->currency ?: 'GBP'));

        $memberCreatePayload = [
            'urls' => [
                'store' => route('members.store'),
                'index' => route('members.index'),
                'plans' => route('memberships.plans'),
            ],
            // Every plan goes to the page. Staff can change the gender field
            // without a reload, so the list is narrowed in the browser.
            'plans' => $plans->map(fn (MembershipPlan $plan) => [
                'id' => $plan->id,
                'name' => $plan->name,
                'priceLabel' => $symbol.number_format((float) $plan->price, fmod((float) $plan->price, 1.0) === 0.0 ? 0 : 2),
                'periodLabel' => $this->billingPeriodLabel((string) $plan->billing_period),
                'isFeatured' => (bool) $plan->is_featured,
                'audience' => (string) $plan->audience,
                'audienceLabel' => $plan->isGendered() ? $plan->audienceLabel() : null,
                'features' => $this->planFeatureList($plan),
                // Only these plans are charged on Billing Start (the form's hint).
                'renewsAutomatically' => $plan->forcesAutomaticRenewal(),
            ])->values(),
            'dobMax' => now()->subYears((int) config('kiosk.min_member_age_years', 16))->format('Y-m-d'),
            'today' => now()->format('Y-m-d'),
            'maxPhotoMb' => 5,
        ];

        return view('members.create', compact('memberCreatePayload'));
    }

    private function currencySymbol(string $currency): string
    {
        $currency = strtoupper(trim($currency));

        return match ($currency) {
            'GBP', '' => '£',
            'EUR' => '€',
            'USD' => '$',
            default => $currency.' ',
        };
    }

    private function billingPeriodLabel(string $period): string
    {
        return match (strtolower(trim($period))) {
            'monthly' => 'month',
            'yearly', 'annual', 'annually' => 'year',
            'weekly' => 'week',
            'quarterly' => 'quarter',
            'daily' => 'day',
            default => trim($period),
        };
    }

    /**
     * Bullet list for the plan cards: the plan's own feature list when set,
     * otherwise a short list derived from its access flags.
     *
     * @return array<int, string>
     */
    private function planFeatureList(MembershipPlan $plan, int $limit = 4): array
    {
        $features = collect($plan->features ?? [])
            ->map(fn ($feature) => is_string($feature) ? trim($feature) : '')
            ->filter()
            ->values();

        if ($features->isNotEmpty()) {
            return $features->take($limit)->all();
        }

        $derived = [$plan->has_24_7_access ? '24/7 gym access' : 'Gym access'];
        if ($plan->has_class_access) {
            $derived[] = 'Group classes';
        }
        if ($plan->has_trainer_access) {
            $derived[] = 'Trainer sessions';
        }
        if ($plan->has_epos_discount && (float) $plan->epos_discount_percentage > 0) {
            $derived[] = number_format((float) $plan->epos_discount_percentage, 0).'% shop discount';
        }

        return array_slice($derived, 0, $limit);
    }

    /**
     * Store a newly created member.
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $gym = Gym::query()->findOrFail((int) $request->user()->gym_id);
        // Counted across a network that shares members (Gym::memberSlotsLeft).
        if ($gym->memberSlotsLeft() === 0) {
            $limitMessage = $this->memberLimitMessage($gym);
            if ($request->wantsJson()) {
                return response()->json([
                    'message' => $limitMessage,
                    'errors' => ['package' => [$limitMessage]],
                ], 422);
            }

            return back()
                ->withInput()
                ->with('error', $limitMessage);
        }

        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->where(fn ($q) => $q->where('gym_id', $gym->id)->whereNull('deleted_at'))],
            'phone' => ['nullable', 'string', 'max:20'],
            'sms_consent_given' => ['nullable', 'boolean'],
            'date_of_birth' => ['required', 'date', 'before:today'],
            'gender' => ['nullable', Rule::in(['Male', 'Female'])],
            'is_student' => ['nullable', 'boolean'],
            // Saved as address_line_1, which holds 255 characters.
            'address' => ['nullable', 'string', 'max:255'],
            'emergency_contact_name' => ['nullable', 'string', 'max:100'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:20'],
            'emergency_contact_relationship' => ['nullable', 'string', 'max:100'],
            'membership_plan_id' => ['nullable', 'integer', 'exists:membership_plans,id'],
            'membership_start_date' => ['nullable', 'date'],
            'billing_start_date' => ['nullable', 'date', 'after_or_equal:membership_start_date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'photo' => ['nullable', 'image', 'max:5120'], // 5MB max
            'photo_captured' => ['nullable', 'string'], // Base64 webcam capture
            'photo_required' => ['nullable', 'boolean'],
            'pin_enabled' => ['nullable', 'boolean'],
            'enroll_fingerprint' => ['nullable', 'boolean'],
            'transactional_consent' => ['accepted'],
            'marketing_consent' => ['nullable', 'boolean'],
        ]);

        // Look the plan up before anything is saved or emailed. A plan switched
        // off while the form was open (or another gym's plan id) used to pass
        // validation, create the member, send their login and then 404, which
        // left a member with no plan whose email blocked every retry.
        $plan = null;
        if (!empty($validated['membership_plan_id'])) {
            $plan = MembershipPlan::where('gym_id', $gym->id)
                ->where('is_active', true)
                ->find($validated['membership_plan_id']);

            if (!$plan instanceof MembershipPlan) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'membership_plan_id' => 'That plan is no longer available. Pick another plan and try again.',
                ]);
            }
        }

        // Billing Start puts off the first automatic payment, so a date far
        // ahead gives the plan away until then. Front desk and managers can
        // go up to three months after the start (billing on the 1st, a free
        // month or two); a later date is the owner's call.
        if (!empty($validated['billing_start_date']) && !$request->user()->canManageGym()) {
            $latestBillingStart = (!empty($validated['membership_start_date'])
                ? Carbon::parse($validated['membership_start_date'])->startOfDay()
                : today())->addMonthsNoOverflow(3);

            if (Carbon::parse($validated['billing_start_date'])->startOfDay()->gt($latestBillingStart)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'billing_start_date' => 'Billing Start can be up to 3 months after the start date, so '
                        .$latestBillingStart->format('j M Y').' at the latest. Ask the gym owner if it needs to be later.',
                ]);
            }
        }

        // The form's "Capture sign-up photo required" toggle: when on, a photo
        // must arrive with the request (upload or webcam capture).
        if ($request->boolean('photo_required') && !$request->hasFile('photo') && empty($validated['photo_captured'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'photo' => 'Add a member photo, or turn off "Capture sign-up photo required".',
            ]);
        }

        // Handle photo upload or webcam capture
        $photoPath = null;
        $photoCapturedAt = null;

        if ($request->hasFile('photo')) {
            // Handle uploaded file
            $photoPath = $request->file('photo')->store('member-photos', 'local');
            $photoCapturedAt = now();
        } elseif (!empty($validated['photo_captured'])) {
            // Handle webcam capture (base64 data)
            $photoPath = $this->saveBase64Image($validated['photo_captured'], $request->user()->gym_id);
            $photoCapturedAt = now();
        }

        // "Enable PIN check-in" toggle. Absent (legacy form posts) means enabled.
        $pinEnabled = !$request->has('pin_enabled') || $request->boolean('pin_enabled');
        $generatedPin = $pinEnabled ? User::generateUniquePin($gym->id) : null;

        $member = User::create([
            'gym_id' => $request->user()->gym_id,
            'role' => 'member',
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? null,
            'sms_consent_given_at' => $request->boolean('sms_consent_given') ? now() : null,
            'date_of_birth' => $validated['date_of_birth'] ?? null,
            'gender' => $validated['gender'] ?? null,
            'is_student' => $request->boolean('is_student'),
            // The users table has no "address" column, so the form's one
            // address box is kept as the first address line.
            'address_line_1' => $validated['address'] ?? null,
            'emergency_contact_name' => $validated['emergency_contact_name'] ?? null,
            'emergency_contact_phone' => $validated['emergency_contact_phone'] ?? null,
            'emergency_contact_relationship' => $validated['emergency_contact_relationship'] ?? null,
            'pin_code' => $generatedPin !== null ? User::encodePinForStorage($generatedPin) : null,
            'password' => Hash::make(Str::random(16)),
            'notes' => $validated['notes'] ?? null,
            'photo_path' => $photoPath,
            'photo_captured_at' => $photoCapturedAt,
            // Members should never require admin approval; only gyms do.
            'is_active' => true,
            // Staff typed the address in with the member present, the same trust
            // the website checkout flow already gets — without this the welcome
            // credentials email is blocked by the recipient compliance gate.
            'email_verified_at' => now(),
            'approved_at' => now(),
            'approved_by' => $request->user()->id,
            'notification_preferences' => EmailConsent::mergePreferences(
                existing: [],
                transactional: true,
                marketing: $request->boolean('marketing_consent'),
                source: 'admin_member_create',
            ),
        ]);

        // The model's creating hook auto-assigns a PIN to every member, so an
        // opted-out member has to be cleared after the fact.
        if (!$pinEnabled) {
            $member->forceFill(['pin_code' => null])->saveQuietly();
        }

        app(MemberCredentialsEmailService::class)->sendWelcome($member, $generatedPin);

        // Create membership if plan selected
        if ($plan instanceof MembershipPlan) {
            $membershipOptions = [
                'payment_method' => 'cash',
                'activate_without_payment' => true,
                'recorded_amount' => 0.0,
                'payment_context' => 'member_created_with_plan_by_admin',
            ];
            if (!empty($validated['membership_start_date'])) {
                $membershipOptions['start_date'] = Carbon::parse($validated['membership_start_date'])->startOfDay();
            }
            // When a plan that renews by itself takes its first payment. Billing
            // Start counts when it is after the start and after today; on the
            // start date the member keeps the first period joining here covers.
            // Never today or earlier (MembershipService::firstAutomaticPaymentDate),
            // so it is passed even when Billing Start was left empty.
            $billingStart = !empty($validated['billing_start_date'])
                ? Carbon::parse($validated['billing_start_date'])->startOfDay()
                : null;
            $membershipOptions['first_billing_date'] = $billingStart
                ?? ($membershipOptions['start_date'] ?? today());

            try {
                // Staff assignment should activate immediately without requiring a kiosk flow.
                // We still write a £0.00 payment row for audit/auditability.
                $membership = $this->membershipService->createMembership($member, $plan, $membershipOptions);
                $this->recordPutOffFirstPayment($membership, $billingStart);
            } catch (MembershipException $e) {
                if ($request->wantsJson()) {
                    session()->flash('error', $e->getMessage());
                    if ($generatedPin !== null) {
                        session()->flash('generated_pin', $generatedPin);
                    }

                    return response()->json([
                        'redirect' => route('members.edit', $member),
                        'pin' => $generatedPin,
                        'warning' => $e->getMessage(),
                    ]);
                }

                return redirect()
                    ->route('members.edit', $member)
                    ->with('error', $e->getMessage());
            }
        }

        // "Enroll fingerprint later" sends staff straight to the enrollment
        // card on the member's edit page.
        $destination = $request->boolean('enroll_fingerprint')
            ? route('members.edit', $member).'#fingerprint'
            : route('members.show', $member);

        if ($request->wantsJson()) {
            session()->flash('success', 'Member created successfully.');
            if ($generatedPin !== null) {
                session()->flash('generated_pin', $generatedPin);
            }

            return response()->json([
                'redirect' => $destination,
                'pin' => $generatedPin,
                'member' => [
                    'id' => $member->id,
                    'name' => trim($member->first_name.' '.$member->last_name),
                ],
            ]);
        }

        $redirect = redirect($destination)->with('success', 'Member created successfully.');

        if ($generatedPin !== null) {
            $redirect->with('generated_pin', $generatedPin);
        }

        return $redirect;
    }

    /**
     * Note who moved a new member's first automatic payment to Billing Start,
     * and to when. Until that day the plan is not charged, so the owner can
     * see it was chosen on purpose and by whom.
     */
    private function recordPutOffFirstPayment(Membership $membership, ?Carbon $billingStart): void
    {
        $nextDue = $membership->next_billing_date;
        if ($billingStart === null
            || !$membership->auto_renew
            || $nextDue === null
            || !$nextDue->isSameDay($billingStart)
            || $membership->start_date === null
            || !$billingStart->gt($membership->start_date->copy()->startOfDay())) {
            return;
        }

        try {
            AuditLog::log(
                $membership,
                AuditLog::EVENT_MEMBERSHIP_CHANGE,
                null,
                [
                    'start_date' => $membership->start_date->toDateString(),
                    'next_billing_date' => $nextDue->toDateString(),
                ],
                'First automatic payment set to '.$nextDue->format('j M Y').' with Billing Start when the member was added.',
            );
        } catch (\Throwable $e) {
            // The member and the membership are saved; a missing note must
            // not turn that into an error page.
            \Illuminate\Support\Facades\Log::warning('Could not record the Billing Start of a new member.', [
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Save a base64 encoded image.
     */
    protected function saveBase64Image(string $base64Data, int $gymId): ?string
    {
        // Remove data URI prefix if present
        if (preg_match('/^data:image\/(\w+);base64,/', $base64Data, $matches)) {
            $extension = $matches[1];
            $base64Data = substr($base64Data, strpos($base64Data, ',') + 1);
        } else {
            $extension = 'jpg';
        }

        // Decode base64 data
        $imageData = base64_decode($base64Data);
        if ($imageData === false) {
            return null;
        }

        // Generate unique filename
        $filename = 'member-photos/' . $gymId . '/' . Str::uuid() . '.' . $extension;

        // Store the image
        Storage::disk('local')->put($filename, $imageData);

        return $filename;
    }

    public function photo(Request $request, User $member): Response
    {
        $this->authorize('view', $member);

        $path = $this->resolveMemberPhotoPath($member);
        if ($path === null) {
            abort(404);
        }

        $disk = Storage::disk('local');
        if (!$disk->exists($path)) {
            abort(404);
        }

        $absolutePath = $disk->path($path);
        $ext = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION));
        $contentType = match ($ext) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        return response()->stream(function () use ($absolutePath) {
            $handle = fopen($absolutePath, 'rb');

            if ($handle === false) {
                return;
            }

            while (! feof($handle)) {
                echo fread($handle, 1024 * 128);
            }

            fclose($handle);
        }, 200, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    private function resolveMemberPhotoPath(User $member): ?string
    {
        // photo_path can come from a CSV import. Only a path in this gym's
        // member photo folder is shown, or deleted when the photo is
        // replaced, never another gym's logo or export on the same disk.
        return MemberFilePaths::memberPhoto($member->photo_path, $member->gym_id);
    }

    /**
     * Display the specified member.
     */
    public function show(Request $request, User $member): View
    {
        // Ensure member belongs to user's gym
        $this->authorize('view', $member);

        $member->load([
            'activeMembership.membershipPlan',
            'latestMembership.membershipPlan',
        ]);

        $pendingReceptionMembership = $member->memberships()
            ->where('status', Membership::STATUS_AWAITING_RECEPTION_PAYMENT)
            ->with('membershipPlan')
            ->latest('start_date')
            ->first();

        $pendingReceptionContext = null;
        if ($pendingReceptionMembership) {
            $pendingRecallTransaction = Transaction::query()
                ->where('gym_id', (int) $member->gym_id)
                ->where('user_id', (int) $member->id)
                ->where('membership_id', (int) $pendingReceptionMembership->id)
                ->where('source', 'kiosk_pending_recall')
                ->where('payment_status', 'pending')
                ->whereIn('status', ['pending', 'awaiting_reception_payment'])
                ->latest('created_at')
                ->first();

            $amountDue = (float) ($pendingRecallTransaction?->amount_due ?? 0);
            if ($amountDue <= 0) {
                $amountDue = (float) ($pendingRecallTransaction?->total_amount ?? $pendingReceptionMembership->price_paid ?? 0);
            }

            $pendingReceptionContext = [
                'membership_id' => (int) $pendingReceptionMembership->id,
                'status' => (string) $pendingReceptionMembership->status,
                'plan_name' => (string) ($pendingReceptionMembership->membershipPlan?->name ?? 'Membership'),
                'registered_at' => $pendingRecallTransaction?->created_at ?? $pendingReceptionMembership->created_at,
                'transaction_number' => (string) ($pendingRecallTransaction?->transaction_number ?? ''),
                'amount_due' => $amountDue,
                'currency' => strtoupper((string) (
                    $pendingRecallTransaction?->currency
                    ?? $pendingReceptionMembership->currency
                    ?? $pendingReceptionMembership->membershipPlan?->currency
                    ?? 'GBP'
                )),
                'membership_notes' => (string) ($pendingReceptionMembership->notes ?? ''),
            ];
        }

        $generatedPayload = session('generated_sign_in_qr_payload');
        if (!$this->isQrPayloadForMember($generatedPayload, $member)) {
            $generatedPayload = null;
        }

        $signInQrPayload = is_string($generatedPayload) && trim($generatedPayload) !== ''
            ? trim($generatedPayload)
            : $this->buildSignInQrPayload($member);

        $signInQrSvg = $this->qrCodeService->svg($signInQrPayload, 192, 1);
        $qrCheckInEnabled = (bool) ($request->user()?->gym?->hasFeature('kiosk_qr_code') ?? false);
        $hasSignInTerminal = KioskLink::activeForGym((int) $member->gym_id, KioskLink::TYPE_CHECK_IN) !== null;

        $payload = app(MemberViewPayload::class)->build($member);

        $active = $member->activeMembership;
        $canCheckIn = $active !== null && ! $active->isOverdue();
        $checkInBlockedReason = $active === null
            ? 'No active membership'
            : ($active->isOverdue() ? 'Renewal overdue' : null);

        // A paused membership comes back by itself on its resume date, so the
        // create page will not sell this member a second one. Send staff to
        // the paused membership to resume or cancel it instead of offering
        // "Add Membership" and landing them on a page that refuses the member.
        $pausedMembership = $active === null
            ? $member->memberships()
                ->where('status', Membership::STATUS_PAUSED)
                ->latest('start_date')
                ->latest('id')
                ->first()
            : null;
        $currentMembership = $active ?? $pausedMembership;

        $gym = $member->gym;
        $ownerUser = $gym?->owners()->orderBy('id')->first();

        $notice = null;
        if ($pendingReceptionContext !== null) {
            $registeredAt = $pendingReceptionContext['registered_at'];
            $notice = [
                'title' => 'Kiosk registration awaiting reception payment',
                'lines' => array_values(array_filter([
                    'Plan: ' . $pendingReceptionContext['plan_name'],
                    'Amount due: ' . $pendingReceptionContext['currency'] . ' ' . number_format($pendingReceptionContext['amount_due'], 2),
                    $pendingReceptionContext['transaction_number'] !== ''
                        ? 'Reference: ' . $pendingReceptionContext['transaction_number']
                        : null,
                    $registeredAt ? 'Registered: ' . $registeredAt->format('d M Y H:i') : null,
                ])),
                'actionLabel' => 'Set Membership Active',
                'actionUrl' => route('memberships.show', $pendingReceptionContext['membership_id'], false),
            ];
        }

        // Each action below is only offered to staff its endpoint lets in. A
        // coach can view members but not change them, and used to get every
        // button and then a 403 ("This action is unauthorized").
        $canUpdate = $request->user()->can('update', $member);
        $canDelete = $request->user()->can('delete', $member);

        $payload += [
            'context' => 'gym',
            'csrf' => csrf_token(),
            'meta' => [
                'title' => $payload['member']['name'],
                'backLabel' => 'Back to Members',
                'timezoneNote' => 'All times are shown in ' . config('app.timezone') . ' timezone.',
            ],
            'urls' => [
                'back' => route('members.index', [], false),
                'edit' => $canUpdate ? route('members.edit', $member, false) : null,
                'photoFull' => $payload['member']['photoUrl'],
                'manageMembership' => $currentMembership ? route('memberships.show', $currentMembership, false) : null,
                // Selling a plan needs manage-members (see routes); a coach
                // would only reach a refusal page.
                'addMembership' => $currentMembership === null && $request->user()->can('manage-members')
                    ? route('memberships.create', ['user_id' => $member->id], false)
                    : null,
            ],
            'gym' => [
                'name' => (string) ($gym?->name ?? 'Gym'),
                'isPrimary' => true,
                'accessStatus' => ! $member->is_active
                    ? ['label' => 'Suspended', 'tone' => 'red']
                    : ['label' => 'Approved', 'tone' => 'green'],
                'accessSince' => $member->created_at?->format('d M Y'),
                'viewUrl' => null,
            ],
            'owner' => $ownerUser ? [
                'name' => trim((string) $ownerUser->full_name) ?: (string) $ownerUser->name,
                'email' => (string) $ownerUser->email,
                'mobile' => trim((string) ($ownerUser->phone ?? '')),
            ] : null,
            'qr' => [
                'svg' => $signInQrSvg,
                'payload' => $signInQrPayload,
                'enabled' => $qrCheckInEnabled,
                'hasTerminal' => $hasSignInTerminal,
                'regenerateUrl' => $canUpdate ? route('members.regenerate-qr', $member, false) : null,
            ],
            'notice' => $notice,
            'manualEmail' => [
                'url' => $canUpdate ? route('members.send-manual-email', $member, false) : null,
            ],
            'generatedPin' => session('generated_pin'),
            'actions' => array_values(array_filter([
                $canUpdate ? [
                    'key' => 'edit',
                    'label' => 'Edit Member',
                    'description' => 'Update member information',
                    'tone' => 'neutral',
                    'type' => 'link',
                    'url' => route('members.edit', $member, false),
                ] : null,
                $canUpdate ? [
                    'key' => 'reset_pin',
                    'label' => 'Reset PIN',
                    'description' => 'Generate new PIN',
                    'tone' => 'neutral',
                    'type' => 'post',
                    'url' => route('members.reset-pin', $member, false),
                    'confirm' => 'Generate a new PIN for this member? The old PIN stops working immediately.',
                    'result' => 'pin',
                ] : null,
                $canUpdate ? [
                    'key' => 'send_welcome',
                    'label' => 'Send Welcome Email',
                    'description' => 'Send login credentials',
                    'tone' => 'neutral',
                    'type' => 'post',
                    'url' => route('members.send-credentials-email', $member, false),
                    'confirm' => 'Email this member a new temporary password and PIN? Their current password and PIN stop working.',
                    'result' => 'pin',
                ] : null,
                $canUpdate ? [
                    'key' => 'check_in',
                    'label' => 'Check In',
                    'description' => $checkInBlockedReason ?? 'Record a manual check-in',
                    'tone' => 'neutral',
                    'type' => 'post',
                    'url' => route('members.check-in', $member, false),
                    'disabled' => ! $canCheckIn,
                    'reload' => true,
                ] : null,
                $canDelete ? [
                    'key' => 'delete',
                    'label' => 'Delete Member',
                    'description' => 'Remove this member',
                    'tone' => 'danger',
                    'type' => 'form',
                    'method' => 'DELETE',
                    'url' => route('members.destroy', $member, false),
                    'confirm' => 'Delete this member? Their memberships are removed with them.',
                ] : null,
            ])),
            'moreActions' => array_values(array_filter([
                $canUpdate ? [
                    'key' => 'manual_email',
                    'label' => 'Compose Manual Email',
                    'type' => 'modal',
                    'modal' => 'manualEmail',
                ] : null,
                trim((string) ($member->phone ?? '')) !== '' ? [
                    'key' => 'call',
                    'label' => 'Call Member',
                    'type' => 'link',
                    'url' => 'tel:' . preg_replace('/[^0-9+]/', '', (string) $member->phone),
                ] : null,
                [
                    'key' => 'qr',
                    'label' => 'Sign-in QR Code',
                    'type' => 'modal',
                    'modal' => 'qr',
                ],
                $currentMembership ? [
                    'key' => 'manage_membership',
                    'label' => 'Manage Membership',
                    'type' => 'link',
                    'url' => route('memberships.show', $currentMembership, false),
                ] : ($request->user()->can('manage-members') ? [
                    'key' => 'add_membership',
                    'label' => 'Add Membership',
                    'type' => 'link',
                    'url' => route('memberships.create', ['user_id' => $member->id], false),
                ] : null),
            ])),
        ];

        return view('members.show', ['memberViewPayload' => $payload, 'member' => $member]);
    }

    /**
     * Show the form for editing the specified member.
     */
    public function edit(Request $request, User $member): View
    {
        $this->authorize('update', $member);

        $gym = Gym::query()->findOrFail((int) $request->user()->gym_id);
        TenantContext::applyGymTimezoneByGymId($gym->id);

        $plans = MembershipPlan::where('gym_id', $gym->id)
            ->where('is_active', true)
            ->sellableBy($gym)
            ->orderBy('display_order')
            ->orderBy('id')
            ->get();

        $member->load(['activeMembership.membershipPlan', 'latestMembership.membershipPlan']);
        $active = $member->activeMembership;
        $pausedMembership = $member->memberships()
            ->where('status', Membership::STATUS_PAUSED)
            ->latest('start_date')
            ->latest('id')
            ->first();

        $symbol = $this->currencySymbol((string) ($gym->currency ?: 'GBP'));

        $lastCheckInRaw = $member->checkIns()->max('checked_in_at');
        $lastCheckIn = $lastCheckInRaw ? Carbon::parse($lastCheckInRaw) : null;

        $lastAudit = AuditLog::query()
            ->where('auditable_type', User::class)
            ->where('auditable_id', $member->id)
            ->latest()
            ->first();
        $updatedAt = $lastAudit?->created_at ?? $member->updated_at;
        $updatedByUser = $lastAudit?->user_id ? User::query()->find($lastAudit->user_id) : null;
        $updatedBy = $updatedByUser
            ? (trim((string) $updatedByUser->full_name) ?: (string) $updatedByUser->name)
            : (string) ($gym->name ?? '');

        $hasPin = $member->pin_code !== null;
        $fingerprintCount = $this->storedFingerprintCount($member);
        $fingerprintEnrolled = $fingerprintCount > 0 || !empty($member->fingerprint_id) || (bool) $member->has_biometric_enrolled;
        $hasPhoto = trim((string) ($member->photo_path ?? '')) !== '';
        $kioskReady = $hasPin || $fingerprintEnrolled;

        $transactionalOptIn = (bool) data_get($member->notification_preferences, 'transactional_opt_in', false);
        $marketingOptIn = (bool) data_get($member->notification_preferences, 'marketing_opt_in', false);
        $consentsGranted = ($transactionalOptIn ? 1 : 0) + ($marketingOptIn ? 1 : 0) + ($member->hasSmsConsent() ? 1 : 0);

        $currentPlan = $active?->membershipPlan;

        $memberEditPayload = [
            'csrf' => csrf_token(),
            'flash' => [
                'success' => session('success'),
                'error' => session('error'),
                'generatedPin' => session('generated_pin'),
            ],
            'urls' => [
                'update' => route('members.update', $member, false),
                'show' => route('members.show', $member, false),
                'index' => route('members.index', [], false),
                'destroy' => route('members.destroy', $member, false),
                'resetPin' => route('members.reset-pin', $member, false),
                'removePin' => route('members.pin.delete', $member, false),
                'fingerprintUpdate' => route('members.fingerprint.update', $member, false),
                'fingerprintDelete' => route('members.fingerprint.delete', $member, false),
                'fingerprintVerify' => route('members.fingerprint.verify', $member, false),
                'sendMessage' => route('members.send-manual-email', $member, false),
                'suspend' => $active ? route('memberships.pause', $active, false) : null,
                'resume' => $pausedMembership ? route('memberships.resume', $pausedMembership, false) : null,
            ],
            'member' => [
                'id' => (int) $member->id,
                'name' => trim((string) $member->full_name) ?: (string) $member->name,
                'initials' => strtoupper(mb_substr((string) $member->first_name, 0, 1) . mb_substr((string) $member->last_name, 0, 1)) ?: 'M',
                'memberId' => trim((string) ($member->member_number ?? '')) !== '' ? (string) $member->member_number : ('#' . $member->id),
                'photoUrl' => trim((string) ($member->photo_url ?? '')) !== '' ? (string) $member->photo_url : null,
                'status' => $member->is_active
                    ? ['label' => 'Active', 'tone' => 'green']
                    : ['label' => 'Inactive', 'tone' => 'red'],
                'planName' => $currentPlan?->name,
            ],
            'form' => [
                'first_name' => (string) $member->first_name,
                'last_name' => (string) $member->last_name,
                'email' => (string) $member->email,
                'phone' => (string) ($member->phone ?? ''),
                'date_of_birth' => $member->date_of_birth?->format('Y-m-d') ?? '',
                // The select only has Male and Female. See User::formGender().
                'gender' => (string) User::formGender($member->gender),
                'is_student' => (bool) $member->is_student,
                'transactional_consent' => $transactionalOptIn,
                'marketing_consent' => $marketingOptIn,
                // Consent still in force. A member who texted STOP or turned
                // texts off in the portal keeps sms_consent_given_at, and
                // showing them ticked hid the opt-out and undid it on save.
                'sms_consent_given' => $member->hasSmsConsent() && !$member->hasSmsOptedOut(),
                // The one address box holds the first address line. Town and
                // postcode from the kiosk or an import stay in their own columns.
                'address' => (string) ($member->address_line_1 ?? ''),
                'emergency_contact_name' => (string) ($member->emergency_contact_name ?? ''),
                'emergency_contact_phone' => (string) ($member->emergency_contact_phone ?? ''),
                'emergency_contact_relationship' => (string) ($member->emergency_contact_relationship ?? ''),
                'membership_plan_id' => $currentPlan?->id !== null ? (string) $currentPlan->id : '',
                'notes' => (string) ($member->notes ?? ''),
            ],
            'summary' => [
                'lastVisit' => [
                    'date' => $lastCheckIn?->format('M j, Y'),
                    'relative' => $lastCheckIn?->diffForHumans(),
                ],
                'joined' => [
                    'date' => $member->created_at?->format('M j, Y'),
                    'relative' => $this->membershipTenureLabel($member->created_at),
                ],
                'email' => (string) $member->email,
                'phone' => (string) ($member->phone ?? ''),
                'kioskReady' => $kioskReady,
                'updated' => [
                    'date' => $updatedAt?->format('M j, Y'),
                    'by' => $updatedBy,
                ],
            ],
            'accessMethods' => [
                'pin' => $hasPin,
                'fingerprint' => $fingerprintEnrolled,
                'photoId' => $hasPhoto,
                'kioskReady' => $kioskReady,
            ],
            'security' => [
                'emailVerified' => $member->email_verified_at !== null,
                'phoneVerified' => $member->hasVerifiedPhone(),
                'smsConsent' => $member->hasSmsConsent(),
                'smsOptedOut' => $member->hasSmsOptedOut(),
                'consentLabel' => $consentsGranted >= 3 ? 'All consents granted' : $consentsGranted . ' of 3 granted',
                'lastUpdated' => [
                    'date' => $updatedAt?->format('M j, Y'),
                    'by' => $updatedBy,
                ],
            ],
            'recentActivity' => $this->recentActivityForEdit($member),
            'membership' => [
                'hasActive' => $active !== null,
                'isPaused' => $pausedMembership !== null && $active === null,
                'current' => $active ? [
                    'plan' => (string) ($currentPlan?->name ?? 'Membership'),
                    'priceLabel' => $currentPlan
                        ? $symbol . number_format((float) $currentPlan->price, 2) . ' / ' . strtolower((string) $currentPlan->billing_period)
                        : null,
                    'startDate' => $active->start_date?->format('M j, Y'),
                    'renewsOn' => $active->renewal_date?->format('M j, Y')
                        ?? ($active->end_date?->format('M j, Y') ?? 'No end date'),
                    'status' => ucfirst((string) $active->status),
                    'statusTone' => 'green',
                ] : null,
            ],
            // Every plan goes to the page. Staff can change the gender field
            // without a reload, so the list is narrowed in the browser.
            'plans' => $plans->map(fn (MembershipPlan $plan) => [
                'id' => (string) $plan->id,
                'name' => (string) $plan->name,
                'label' => $plan->name . ' – ' . $symbol . number_format((float) $plan->price, 2) . '/' . strtolower((string) $plan->billing_period),
                'audience' => (string) $plan->audience,
                'audienceLabel' => $plan->isGendered() ? $plan->audienceLabel() : null,
                'features' => $this->planFeatureList($plan, 6),
            ])->values(),
            'pin' => [
                'hasPin' => $hasPin,
                'pin' => $member->revealed_pin ?: null,
            ],
            'fingerprint' => [
                'enrolled' => $fingerprintEnrolled,
                'count' => $fingerprintCount,
                'requiredCaptures' => 3,
                'enrolledAt' => $member->fingerprint_enrolled_at?->format('M j, Y H:i'),
                'wsUrl' => FingerprintReaderUrl::for($request, $gym),
            ],
            'dobMax' => now()->subYears((int) config('kiosk.min_member_age_years', 16))->format('Y-m-d'),
            'maxPhotoMb' => 5,
        ];

        return view('members.edit', compact('member', 'memberEditPayload'));
    }

    /**
     * How many fingerprint templates are stored for the member.
     */
    private function storedFingerprintCount(User $member): int
    {
        $raw = $member->biometric_template;
        if (!is_string($raw) || trim($raw) === '') {
            return 0;
        }

        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return count(array_filter($decoded, fn ($t) => is_string($t) && trim($t) !== ''));
        }

        return 1;
    }

    /**
     * "16 months" style tenure label for the summary strip.
     */
    private function membershipTenureLabel($createdAt): ?string
    {
        if (!$createdAt) {
            return null;
        }

        $months = (int) $createdAt->diffInMonths(now());

        return $months >= 1
            ? $months . ' ' . ($months === 1 ? 'month' : 'months')
            : $createdAt->diffForHumans();
    }

    /**
     * Latest audit entries for the edit page's activity rail.
     *
     * @return array<int, array{id: string, title: string, time: string, type: string}>
     */
    private function recentActivityForEdit(User $member): array
    {
        $items = AuditLog::query()
            ->where('auditable_type', User::class)
            ->where('auditable_id', $member->id)
            ->latest()
            ->limit(4)
            ->get()
            ->map(fn (AuditLog $log) => [
                'id' => 'audit-' . $log->id,
                'title' => (string) $log->event_display,
                'time' => $log->created_at?->format('M j, Y · h:i A') ?? '',
                'type' => (string) $log->event,
            ]);

        if ($items->isEmpty() && $member->created_at) {
            $items->push([
                'id' => 'account-created',
                'title' => 'Account Created',
                'time' => $member->created_at->format('M j, Y · h:i A'),
                'type' => 'created',
            ]);
        }

        return $items->values()->all();
    }

    /**
     * Update the specified member.
     */
    public function update(Request $request, User $member): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $member);

        // The platform admin stores gender as lowercase "male"/"female", so a
        // page opened on such a member posts that spelling back.
        $submittedGender = $request->input('gender');
        if (is_string($submittedGender) && User::formGender($submittedGender) !== null) {
            $request->merge(['gender' => User::formGender($submittedGender)]);
        }

        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->where(fn ($q) => $q->where('gym_id', $request->user()->gym_id)->whereNull('deleted_at'))->ignore($member->id)],
            'phone' => ['nullable', 'string', 'max:20'],
            'sms_consent_given' => ['nullable', 'boolean'],
            'sms_consent_shown' => ['nullable', 'boolean'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'gender' => ['nullable', Rule::in(['Male', 'Female'])],
            'is_student' => ['nullable', 'boolean'],
            // Saved as address_line_1, which holds 255 characters.
            'address' => ['nullable', 'string', 'max:255'],
            'emergency_contact_name' => ['nullable', 'string', 'max:100'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:20'],
            'emergency_contact_relationship' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'transactional_consent' => ['sometimes', 'accepted'],
            'transactional_consent_shown' => ['nullable', 'boolean'],
            'marketing_consent' => ['nullable', 'boolean'],
            'marketing_consent_shown' => ['nullable', 'boolean'],
            'photo' => ['nullable', 'image', 'max:5120'],
            'photo_captured' => ['nullable', 'string'],
            // Optional plan change from edit page.
            'membership_plan_id' => [
                'nullable',
                'integer',
                Rule::exists('membership_plans', 'id')->where(fn ($q) => $q
                    ->where('gym_id', $request->user()->gym_id)
                    ->where('is_active', true)
                ),
            ],
        ]);

        // A gender this form has no option for (support can record "other")
        // shows as blank and comes back blank. Leave it as it is.
        if (($validated['gender'] ?? null) === null && $member->hasGenderOutsideForms()) {
            unset($validated['gender']);
        }

        // Checkbox inputs are omitted when unchecked; we want explicit persistence.
        $validated['is_student'] = $request->boolean('is_student');
        // The box shows consent still in force (see edit()), and the page
        // posts the value it showed. Texts are switched on or off only when
        // staff changed the box. A page opened before the member texted STOP
        // or turned texts off in the portal still has the box ticked, and
        // saving any other change on it used to switch texts back on.
        // Turning texts off clears consent and leaves any opt-out as it is,
        // so a later START from the member still works.
        $smsWasOn = $member->hasSmsConsent() && !$member->hasSmsOptedOut();
        $wantsSms = $request->boolean('sms_consent_given');
        $boxChanged = $request->has('sms_consent_shown')
            ? $wantsSms !== $request->boolean('sms_consent_shown')
            : $wantsSms !== $smsWasOn;
        if ($boxChanged && $wantsSms && !$smsWasOn) {
            // A member who had opted out agreed again today, so the record
            // shows today's date, not the first consent.
            $validated['sms_consent_given_at'] = $member->hasSmsOptedOut()
                ? now()
                : ($member->sms_consent_given_at ?? now());
            $validated['sms_opted_out_at'] = null;
        } elseif ($boxChanged && !$wantsSms && $smsWasOn) {
            $validated['sms_consent_given_at'] = null;
        }

        // The page posts both email boxes on every save, with what each one
        // showed when it opened. Email consent is rewritten only when staff
        // changed a box. Every save used to re-date the consent record and
        // name this page as its source, and a page opened before the member
        // turned marketing off in the portal turned it back on.
        $existingPreferences = is_array($member->notification_preferences) ? $member->notification_preferences : [];
        $wantsMarketing = $request->boolean('marketing_consent');
        $transactionalChanged = $request->has('transactional_consent')
            && !$request->boolean('transactional_consent_shown')
            && ($existingPreferences['transactional_opt_in'] ?? false) !== true;
        $marketingChanged = ($request->has('transactional_consent') || $request->has('marketing_consent'))
            && (!$request->has('marketing_consent_shown') || $wantsMarketing !== $request->boolean('marketing_consent_shown'))
            && $wantsMarketing !== (bool) ($existingPreferences['marketing_opt_in'] ?? false);
        if ($transactionalChanged || $marketingChanged) {
            $validated['notification_preferences'] = EmailConsent::mergePreferences(
                existing: $existingPreferences,
                transactional: $transactionalChanged ? true : null,
                marketing: $marketingChanged ? $wantsMarketing : null,
                source: 'admin_member_update'
            );
        }

        $incomingPhone = trim((string) ($validated['phone'] ?? ''));
        $currentPhone = trim((string) ($member->phone ?? ''));
        // The same number typed another way (with spaces, or 07700 900123
        // for +44 7700 900123 in a UK gym) keeps its verification.
        if (!SmsPhoneNumber::sameNumber($incomingPhone, $currentPhone, $member->smsPhoneRegion())) {
            $validated['phone_verified_at'] = null;
        }

        // Replace the member photo when a new one arrives with the save.
        $previousPhotoPath = $this->resolveMemberPhotoPath($member);
        $newPhotoPath = null;
        if ($request->hasFile('photo')) {
            $newPhotoPath = $request->file('photo')->store('member-photos/' . $member->gym_id, 'local');
        } elseif (!empty($validated['photo_captured'])) {
            $newPhotoPath = $this->saveBase64Image($validated['photo_captured'], (int) $member->gym_id);
        }
        if ($newPhotoPath !== null) {
            $validated['photo_path'] = $newPhotoPath;
            $validated['photo_captured_at'] = now();
        }

        $desiredPlanId = $validated['membership_plan_id'] ?? null;
        unset($validated['membership_plan_id']);
        unset($validated['sms_consent_given'], $validated['sms_consent_shown']);
        unset($validated['transactional_consent'], $validated['marketing_consent']);
        unset($validated['transactional_consent_shown'], $validated['marketing_consent_shown']);
        unset($validated['photo'], $validated['photo_captured']);

        // The users table has no "address" column, so the address box used to
        // be dropped here without a word. It is the first address line.
        if (array_key_exists('address', $validated)) {
            $validated['address_line_1'] = $validated['address'];
            unset($validated['address']);
        }

        $member->update($validated);

        if ($newPhotoPath !== null && $previousPhotoPath !== null && $previousPhotoPath !== $newPhotoPath) {
            Storage::disk('local')->delete($previousPhotoPath);
        }

        // Apply membership plan change if requested.
        if (!empty($desiredPlanId)) {
            $plan = MembershipPlan::where('gym_id', $request->user()->gym_id)
                ->where('is_active', true)
                ->findOrFail($desiredPlanId);

            $activeMembership = $member->memberships()
                ->where('status', Membership::STATUS_ACTIVE)
                ->orderByDesc('start_date')
                ->orderByDesc('id')
                ->first();

            try {
                if ($activeMembership) {
                    if ((int) $activeMembership->membership_plan_id !== (int) $plan->id) {
                        $updatedMembership = $this->membershipService->changePlan($activeMembership, $plan, true);
                        $this->membershipService->recordAdministrativePayment(
                            $updatedMembership,
                            'member_plan_changed_by_admin',
                            0.0,
                            'cash'
                        );
                    }
                } else {
                    $this->membershipService->createMembership($member, $plan, [
                        'payment_method' => 'cash',
                        'activate_without_payment' => true,
                        'recorded_amount' => 0.0,
                        'payment_context' => 'member_plan_assigned_by_admin',
                    ]);
                }
            } catch (MembershipException $e) {
                if ($request->wantsJson()) {
                    return response()->json([
                        'success' => false,
                        'message' => $e->getMessage(),
                    ], 422);
                }

                return redirect()
                    ->route('members.edit', $member)
                    ->with('error', $e->getMessage());
            }

            $confirmedActiveMembership = $member->memberships()
                ->where('status', Membership::STATUS_ACTIVE)
                ->orderByDesc('start_date')
                ->orderByDesc('id')
                ->first();

            if (
                $confirmedActiveMembership !== null
                && (int) $confirmedActiveMembership->membership_plan_id !== (int) $plan->id
            ) {
                if ($request->wantsJson()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Membership plan update could not be confirmed. Please retry.',
                    ], 422);
                }

                return redirect()
                    ->route('members.edit', $member)
                    ->with('error', 'Membership plan update could not be confirmed. Please retry.');
            }
        }

        if ($request->wantsJson()) {
            session()->flash('success', 'Member updated successfully.');

            return response()->json([
                'success' => true,
                'message' => 'Member updated successfully.',
                'redirect' => route('members.show', $member),
            ]);
        }

        return redirect()
            ->route('members.show', $member)
            ->with('success', 'Member updated successfully.');
    }

    /**
     * Remove a member's kiosk PIN.
     */
    public function removePin(Request $request, User $member): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $member);

        $member->update(['pin_code' => null]);

        return $request->expectsJson()
            ? response()->json(['success' => true, 'message' => 'PIN removed. The member can no longer check in by PIN.'])
            : back()->with('success', 'PIN removed. The member can no longer check in by PIN.');
    }

    /**
     * Check a live fingerprint capture against the member's enrollment.
     */
    public function verifyFingerprintMatch(Request $request, User $member): JsonResponse
    {
        $this->authorize('update', $member);

        $validated = $request->validate([
            'fingerprint_template' => ['required', 'string', 'min:100'],
        ]);

        try {
            $match = $this->biometricService->verifyFingerprint($member, $validated['fingerprint_template']);
        } catch (BiometricException $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage()], $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 422);
        }

        return response()->json(['success' => true, 'match' => $match]);
    }

    /**
     * Re-enroll/update a member's fingerprint from the staff UI.
     */
    public function updateFingerprint(Request $request, User $member): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $member);

        $validated = $request->validate([
            // Accept either single template string or array of templates
            'fingerprint_template' => 'required_without:fingerprint_templates|string|min:100',
            'fingerprint_templates' => 'required_without:fingerprint_template|array|min:1|max:10',
            'fingerprint_templates.*' => 'required|string|min:100',
        ]);

        // Support both single template and array of templates
        $templates = $validated['fingerprint_templates'] ?? [$validated['fingerprint_template']];
        try {
            $this->biometricService->updateFingerprint($member, $templates);
        } catch (BiometricException $e) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'error' => $e->getMessage()], $e->getCode() ?: 400)
                : redirect()->back()->with('error', $e->getMessage());
        }

        return $request->expectsJson()
            ? response()->json(['success' => true])
            : redirect()->back()->with('success', 'Fingerprint updated successfully.');
    }

    /**
     * Clear a member's fingerprint enrollment.
     */
    public function deleteFingerprint(Request $request, User $member): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $member);

        $this->biometricService->deleteEnrollment($member);
        $member->update([
            'biometric_template' => null,
            'fingerprint_id' => null,
            'fingerprint_enrolled_at' => null,
            'has_biometric_enrolled' => false,
        ]);

        return $request->expectsJson()
            ? response()->json(['success' => true])
            : redirect()->back()->with('success', 'Fingerprint enrollment cleared.');
    }

    /**
     * Remove the specified member.
     */
    public function destroy(Request $request, User $member): RedirectResponse|JsonResponse
    {
        $this->authorize('delete', $member);

        // Soft delete the member and their memberships so we don't leave
        // orphaned membership rows in the staff UI. Their Direct Debit or card
        // subscription is stopped first; if it cannot be, nothing is deleted.
        try {
            app(MemberDeletionService::class)->deleteMember($member);
        } catch (MemberBillingStillActiveException $e) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return redirect()->back()->with('error', $e->getMessage());
        }

        // Allow callers (e.g. /gym/memberships) to tell us where to return to,
        // as long as it stays on this site.
        $destination = $this->sameSiteReturnAddress($request, $request->input('redirect_to'))
            ?? route('members.index');

        // The membership page deletes with fetch. A redirect there is followed
        // as another DELETE to the members list, which has no DELETE route, so
        // the page reported a failure after the member was already gone.
        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Member deleted successfully.',
                'redirect' => $destination,
            ]);
        }

        return redirect($destination)->with('success', 'Member deleted successfully.');
    }

    /**
     * A return address on this site, or null.
     *
     * Browsers drop tabs and newlines from URLs and read "\" as "/", so
     * "/\t/evil.test" or "/\evil.test" would leave the site. Those are refused
     * outright; anything else must be a plain path or name this site's host.
     */
    private function sameSiteReturnAddress(Request $request, mixed $redirectTo): ?string
    {
        if (!is_string($redirectTo) || $redirectTo === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $redirectTo)) {
            return null;
        }

        $parts = parse_url($redirectTo);
        if ($parts === false) {
            return null;
        }

        if (!isset($parts['scheme']) && !isset($parts['host'])) {
            return str_starts_with($redirectTo, '/') && !str_starts_with($redirectTo, '//')
                ? $redirectTo
                : null;
        }

        if (!in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $allowed = array_filter([
            strtolower($request->getHost()),
            strtolower((string) parse_url(url('/'), PHP_URL_HOST)),
        ]);

        return $host !== '' && in_array($host, $allowed, true) ? $redirectTo : null;
    }

    /**
     * Manual check-in for a member.
     */
    public function checkIn(Request $request, User $member): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $member);

        try {
            $this->checkInService->manualCheckIn(
                gymId: $request->user()->gym_id,
                userId: $member->id,
                staffId: $request->user()->id
            );

            return $request->expectsJson()
                ? response()->json(['success' => true, 'message' => "{$member->full_name} checked in successfully."])
                : back()->with('success', "{$member->full_name} checked in successfully.");
        } catch (\Exception $e) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $e->getMessage()], 422)
                : back()->with('error', $e->getMessage());
        }
    }

    /**
     * Generate a new QR code for the member.
     */
    public function regenerateQr(Request $request, User $member): RedirectResponse
    {
        $this->authorize('update', $member);

        // The page promises the old code stops working immediately. Only a
        // new code used to be made, so a lost card or a shared screenshot
        // still opened the door. Every code made before this is now refused.
        $validFrom = MemberQrPayload::replaceCodesFor($member);

        $payload = MemberQrPayload::build(
            memberId: (int) $member->id,
            gymId: (int) $member->gym_id,
            generatedAt: $validFrom,
        );

        return redirect()
            ->route('members.show', $member)
            ->with('generated_sign_in_qr_payload', $payload)
            ->with('success', 'Sign-in QR code generated successfully.');
    }

    /**
     * Send a member credential email with a fresh temporary password + PIN.
     */
    public function sendCredentialsEmail(
        Request $request,
        User $member,
        MemberCredentialsEmailService $credentialsEmailService
    ): RedirectResponse|JsonResponse {
        $this->authorize('update', $member);

        try {
            $result = $credentialsEmailService->send($member);
        } catch (\RuntimeException $e) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $e->getMessage()], 422)
                : back()->with('error', $e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'pin' => $result['pin'],
                'message' => 'Credentials email sent to ' . $result['email'] . '.',
            ]);
        }

        return redirect()
            ->route('members.show', $member)
            ->with('generated_pin', $result['pin'])
            ->with('generated_sign_in_qr_payload', $result['qr_payload'])
            ->with('success', 'Credentials email sent to ' . $result['email'] . '.');
    }

    /**
     * Send a manual, ad-hoc email to a member from the member profile quick actions.
     */
    public function sendManualEmail(Request $request, User $member): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $member);

        $validated = $request->validateWithBag('sendManualEmail', [
            'subject' => ['required', 'string', 'max:150'],
            'message' => ['required', 'string', 'max:5000'],
        ]);

        $email = is_string($member->email) ? trim($member->email) : '';
        if ($email === '') {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => 'This member does not have an email address.'], 422)
                : redirect()
                    ->route('members.show', $member)
                    ->with('error', 'This member does not have an email address.');
        }

        $subject = trim((string) $validated['subject']);
        $message = trim((string) $validated['message']);
        $gym = Gym::query()->findOrFail((int) $member->gym_id);

        try {
            Mail::to($email)->send(new MemberManualEmailMail(
                gym: $gym,
                member: $member,
                subjectLine: $subject,
                messageBody: $message
            ));
        } catch (\Throwable $e) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => 'Failed to send manual email: ' . $e->getMessage()], 422)
                : redirect()
                    ->route('members.show', $member)
                    ->with('error', 'Failed to send manual email: ' . $e->getMessage());
        }

        return $request->expectsJson()
            ? response()->json(['success' => true, 'message' => 'Manual email sent to ' . $email . '.'])
            : redirect()
                ->route('members.show', $member)
                ->with('success', 'Manual email sent to ' . $email . '.');
    }

    /**
     * Generate a new unique PIN for a member.
     */
    public function resetPin(Request $request, User $member): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $member);

        $pin = User::generateUniquePin($member->gym_id);
        $member->update([
            'pin_code' => User::encodePinForStorage($pin),
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'pin' => $pin,
                'message' => 'PIN code generated successfully.',
            ]);
        }

        return back()
            ->with('generated_pin', $pin)
            ->with('success', 'PIN code generated successfully.');
    }

    public function sendSmsVerification(
        Request $request,
        User $member,
        MemberPhoneVerificationService $verificationService
    ): RedirectResponse {
        $this->authorize('update', $member);

        $addon = $request->user()?->gym?->smsAddon;
        if (!$addon) {
            return redirect()
                ->route('members.show', $member)
                ->with('error', 'SMS addon is not active for this gym.');
        }

        try {
            $verificationService->send($member, $addon, $request->ip());
        } catch (SmsOperationException $e) {
            return redirect()
                ->route('members.show', $member)
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('members.show', $member)
            ->with('success', 'SMS verification code sent successfully.');
    }

    public function verifySmsVerification(
        Request $request,
        User $member,
        MemberPhoneVerificationService $verificationService
    ): RedirectResponse {
        $this->authorize('update', $member);

        $validated = $request->validate([
            'otp_code' => ['required', 'string', 'size:6'],
        ]);

        try {
            $verificationService->verify($member, (string) $validated['otp_code']);
        } catch (SmsOperationException $e) {
            return redirect()
                ->route('members.show', $member)
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('members.show', $member)
            ->with('success', 'Member phone number verified successfully.');
    }

    /**
     * Build the kiosk QR payload for member sign-in.
     */
    protected function buildSignInQrPayload(User $member): string
    {
        return MemberQrPayload::build(
            memberId: (int) $member->id,
            gymId: (int) $member->gym_id,
        );
    }

    /**
     * Check whether a QR payload belongs to the current member.
     */
    protected function isQrPayloadForMember(mixed $payload, User $member): bool
    {
        if (!is_string($payload) || trim($payload) === '') {
            return false;
        }

        $decoded = MemberQrPayload::decode((string) trim($payload));
        if (!is_array($decoded)) {
            return false;
        }

        return (int) ($decoded['member_id'] ?? 0) === (int) $member->id
            && (int) ($decoded['gym_id'] ?? 0) === (int) $member->gym_id;
    }

    private function resolveGymAuthLoginUrl(Gym $gym, string $surface): string
    {
        $surface = trim($surface, '/');
        $host = $this->resolveGymTenantHost($gym);

        if ($host !== null) {
            return 'https://' . $host . '/' . $surface . '/login';
        }

        return url('/' . $surface . '/login');
    }

    private function resolveGymTenantHost(Gym $gym): ?string
    {
        // Only once it is live: see Gym::liveCustomDomain().
        $customDomain = $this->normalizeTenantHost($gym->liveCustomDomain());
        if ($customDomain !== '') {
            return $customDomain;
        }

        $baseDomain = $this->normalizeTenantHost((string) config('cluster.cloudflare.base_domain', 'gyms.software'));
        $subdomain = $this->normalizeTenantHost((string) ($gym->subdomain ?? ''));

        if ($subdomain !== '' && $baseDomain !== '') {
            return $subdomain . '.' . $baseDomain;
        }

        $slug = $this->normalizeTenantHost((string) ($gym->slug ?? ''));

        if ($slug !== '' && $baseDomain !== '') {
            return $slug . '.' . $baseDomain;
        }

        return null;
    }

    private function normalizeTenantHost(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (str_contains($value, '://')) {
            $parsedHost = parse_url($value, PHP_URL_HOST);
            $value = is_string($parsedHost) ? $parsedHost : '';
        } else {
            $value = preg_replace('#^https?://#i', '', $value) ?? $value;
            $value = explode('/', $value, 2)[0];
        }

        return strtolower(trim($value, '.'));
    }
}
