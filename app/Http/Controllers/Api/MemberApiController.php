<?php

namespace App\Http\Controllers\Api;

use App\Models\Gym;
use App\Models\User;
use App\Models\CheckIn;
use App\Services\CheckInService;
use App\Exceptions\CheckInException;
use App\Exceptions\MemberBillingStillActiveException;
use App\Services\MemberDeletionService;
use App\Support\EmailConsent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class MemberApiController extends BaseApiController
{
    public function __construct(
        protected CheckInService $checkInService
    ) {}

    /**
     * List all members for authenticated user's gym.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $this->getUser($request);

        $query = User::where('gym_id', $user->gym_id)
            ->where('role', 'member')
            ->with(['activeMembership.membershipPlan'])
            ->orderBy('first_name');

        // Search by name or email
        if ($request->has('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                  ->orWhere('last_name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            });
        }

        // Filter by membership status
        if ($request->has('membership_status')) {
            $status = $request->input('membership_status');
            if ($status === 'active') {
                $query->whereHas('activeMembership');
            } elseif ($status === 'expired') {
                $query->whereDoesntHave('activeMembership');
            }
        }

        $members = $query->paginate($this->perPage($request));

        return $this->successResponse($members);
    }

    /**
     * Store a new member.
     */
    public function store(Request $request): JsonResponse
    {
        // Adding members takes members.manage, the same as the members page.
        // The old role list let coaches in, and a coach only has members.view.
        if ($request->user()->cannot('manage-members')) {
            return $this->unauthorizedResponse();
        }

        $user = $this->getUser($request);

        // The members page and the till both stop at the package's member
        // limit. This route did not, so a gym could add members it had not
        // paid for.
        $gym = $user->gym_id ? Gym::query()->find((int) $user->gym_id) : null;
        if ($gym && ($limitMessage = $this->memberLimitMessage($gym)) !== null) {
            return $this->errorResponse($limitMessage, 422);
        }

        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', Rule::unique('users', 'email')->where(fn ($q) => $q->where('gym_id', $user->gym_id)->whereNull('deleted_at'))],
            'phone' => ['nullable', 'string', 'max:20'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            ...$this->addressRules(),
            'emergency_contact_name' => ['nullable', 'string', 'max:100'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:20'],
            'pin_code' => ['nullable', 'string', 'size:5', 'regex:/^[0-9]{5}$/', $this->pinNotTaken((int) $user->gym_id, null)],
            'password' => ['nullable', Password::min(8)],
            'transactional_consent' => ['accepted'],
            'marketing_consent' => ['nullable', 'boolean'],
        ]);

        $validated = $this->withAddressLine($validated);

        $member = User::create([
            'gym_id' => $user->gym_id,
            'role' => 'member',
            'first_name' => $validated['first_name'],
            'last_name' => $validated['last_name'],
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? null,
            'date_of_birth' => $validated['date_of_birth'] ?? null,
            'address_line_1' => $validated['address_line_1'] ?? null,
            'address_line_2' => $validated['address_line_2'] ?? null,
            'city' => $validated['city'] ?? null,
            'county' => $validated['county'] ?? null,
            'postcode' => $validated['postcode'] ?? null,
            'emergency_contact_name' => $validated['emergency_contact_name'] ?? null,
            'emergency_contact_phone' => $validated['emergency_contact_phone'] ?? null,
            'pin_code' => isset($validated['pin_code']) ? User::encodePinForStorage($validated['pin_code']) : null,
            'password' => isset($validated['password']) ? Hash::make($validated['password']) : Hash::make(str()->random(16)),
            // Gym staff supplied the address, the same trust the member form
            // gets. Left unverified, the recipient check held back every
            // email to the member, password reset links included.
            'email_verified_at' => now(),
            'notification_preferences' => EmailConsent::mergePreferences(
                existing: [],
                transactional: true,
                marketing: $request->boolean('marketing_consent'),
                source: 'member_api_create'
            ),
        ]);

        return $this->successResponse($member, 'Member created successfully.', 201);
    }

    /**
     * Show member details.
     */
    public function show(Request $request, User $member): JsonResponse
    {
        // Ensure this is a member of the user's gym, not a staff account
        if (!$this->isGymMember($request, $member)) {
            return $this->notFoundResponse('Member');
        }

        $member->load([
            'activeMembership.membershipPlan',
            'memberships' => fn($q) => $q->latest()->limit(5),
            'checkIns' => fn($q) => $q->latest()->limit(10),
            'classBookings' => fn($q) => $q->with('classSchedule.gymClass')->latest()->limit(5),
        ]);

        return $this->successResponse($member);
    }

    /**
     * Update member details.
     */
    public function update(Request $request, User $member): JsonResponse
    {
        $user = $request->user();

        // Ensure this is a member of the user's gym, not a staff account
        if (!$this->isGymMember($request, $member)) {
            return $this->notFoundResponse('Member');
        }

        // Changing a member's details takes members.manage, the same as the
        // members page. A coach used to get through on role alone and could
        // change anyone's email, PIN and phone.
        if ($user->cannot('manage-members')) {
            return $this->unauthorizedResponse();
        }

        $validated = $request->validate([
            'first_name' => ['sometimes', 'string', 'max:100'],
            'last_name' => ['sometimes', 'string', 'max:100'],
            'email' => [
                'sometimes',
                'email',
                Rule::unique('users', 'email')
                    ->where(fn ($q) => $q->where('gym_id', $member->gym_id)->whereNull('deleted_at'))
                    ->ignore($member->id),
            ],
            'phone' => ['nullable', 'string', 'max:20'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            ...$this->addressRules(),
            'emergency_contact_name' => ['nullable', 'string', 'max:100'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:20'],
            'pin_code' => ['nullable', 'string', 'size:5', 'regex:/^[0-9]{5}$/', $this->pinNotTaken((int) $member->gym_id, (int) $member->id)],
        ]);

        // Handle PIN code update
        if (isset($validated['pin_code'])) {
            $validated['pin_code'] = User::encodePinForStorage($validated['pin_code']);
        }

        $member->update($this->withAddressLine($validated));

        return response()->json([
            'success' => true,
            'message' => 'Member updated successfully.',
            'data' => $member->fresh(),
        ]);
    }

    /**
     * Delete member.
     */
    public function destroy(Request $request, User $member): JsonResponse
    {
        $user = $request->user();

        // Ensure this is a member of the user's gym. Without the member check
        // an owner could delete a staff account, or their own, from here.
        if (!$this->isGymMember($request, $member)) {
            return $this->notFoundResponse('Member');
        }

        // Only owners can delete members
        if (!in_array($user->role, ['gym_owner', 'software_admin'])) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized.',
            ], 403);
        }

        // Soft delete the member and their memberships, stopping their Direct
        // Debit or card subscription first. This used to delete the member
        // alone, leaving the subscription collecting and the memberships live.
        try {
            app(MemberDeletionService::class)->deleteMember($member);
        } catch (MemberBillingStillActiveException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Member deleted successfully.',
        ]);
    }

    /**
     * Check in a member (staff-assisted).
     */
    public function checkIn(Request $request, User $member): JsonResponse
    {
        $user = $request->user();

        // Ensure this is a member of the user's gym, not a staff account
        if (!$this->isGymMember($request, $member)) {
            return $this->notFoundResponse('Member');
        }

        // A desk check-in lets in a member whose payment has lapsed, so it
        // takes the same ability as the Check in button on the member's page.
        if ($user->cannot('update', $member)) {
            return $this->unauthorizedResponse();
        }

        try {
            // This called staffCheckIn(), which CheckInService never had, so
            // every check-in sent here answered 500. manualCheckIn() is what
            // the member's page uses.
            $checkIn = $this->checkInService->manualCheckIn(
                gymId: (int) $user->gym_id,
                userId: (int) $member->id,
                staffId: (int) $user->id
            );

            return response()->json([
                'success' => true,
                'message' => 'Member checked in successfully.',
                'data' => $checkIn,
            ]);
        } catch (CheckInException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Get member's check-in history.
     */
    public function checkInHistory(Request $request, User $member): JsonResponse
    {
        // Ensure this is a member of the user's gym, not a staff account
        if (!$this->isGymMember($request, $member)) {
            return $this->notFoundResponse('Member');
        }

        $checkIns = CheckIn::where('user_id', $member->id)
            ->orderBy('checked_in_at', 'desc')
            ->paginate($this->perPage($request));

        return response()->json([
            'success' => true,
            'data' => $checkIns,
        ]);
    }

    /**
     * Whether the {member} in the URL is a member of the caller's gym.
     *
     * The route binding finds any user, staff included. Checking the gym
     * alone let a coach read the owner's record and change the owner's
     * email, then take the account over with a password reset.
     */
    private function isGymMember(Request $request, User $member): bool
    {
        return $this->verifyGymOwnership($request, $member) && $member->isMember();
    }

    /**
     * The page size the caller asked for, kept to at most 100 rows so one
     * request cannot pull the whole table.
     */
    private function perPage(Request $request): int
    {
        return max(1, min(100, (int) $request->input('per_page', 20)));
    }

    /**
     * The users table has no "address" column, only the lines below, so a
     * lone "address" passed validation and was then dropped without a word.
     * It is still accepted, and saved as the first line.
     *
     * @return array<string, array<int, string>>
     */
    private function addressRules(): array
    {
        return [
            'address' => ['nullable', 'string', 'max:255'],
            'address_line_1' => ['nullable', 'string', 'max:255'],
            'address_line_2' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'county' => ['nullable', 'string', 'max:100'],
            'postcode' => ['nullable', 'string', 'max:20'],
        ];
    }

    /**
     * Move a lone "address" onto address_line_1.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function withAddressLine(array $validated): array
    {
        if (array_key_exists('address', $validated) && !array_key_exists('address_line_1', $validated)) {
            $validated['address_line_1'] = $validated['address'];
        }
        unset($validated['address']);

        return $validated;
    }

    /**
     * The kiosk finds a person by PIN alone and lets in the first match, so
     * two people on one PIN means one of them gets in as the other. The
     * members page never hits this because it makes the PIN up itself.
     */
    private function pinNotTaken(int $gymId, ?int $ignoreUserId): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($gymId, $ignoreUserId): void {
            if (!is_string($value) || preg_match('/^\d{5}$/', $value) !== 1) {
                return;
            }

            $holder = User::findByPin($gymId, $value);
            if ($holder !== null && (int) $holder->id !== $ignoreUserId) {
                $fail('Someone at this gym already uses this PIN. Choose a different one.');
            }
        };
    }

    /**
     * Why the gym cannot add another member, or null when it can. Counted
     * the same way as the members page and the till.
     */
    private function memberLimitMessage(Gym $gym): ?string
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

        return "This gym has reached its package limit of {$maxMembers} members. Please upgrade your plan.";
    }
}
