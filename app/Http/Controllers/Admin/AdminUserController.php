<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\MemberBillingStillActiveException;
use App\Exceptions\MembershipException;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\LoginAttempt;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Models\UserDocument;
use App\Models\Gym;
use App\Services\AdminGymOwnerClusterService;
use App\Services\BiometricService;
use App\Services\DatabaseCleanupService;
use App\Services\MemberCredentialsEmailService;
use App\Services\MemberDeletionService;
use App\Services\MemberViewPayload;
use App\Services\MembershipService;
use App\Support\CsvCell;
use App\Support\Kiosk\FingerprintReaderUrl;
use App\Support\EmailConsent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminUserController extends Controller
{
    use BuildsPaginationWindow;
    use ReadsScalarQueryInput;

    /** Added to a restore message when the user's memberships were deleted with them. */
    private const RESTORE_KEEPS_MEMBERSHIPS_DELETED = 'Their memberships stay deleted and their payments stay stopped. Add a new membership if they should keep training.';

    private const STAFF_ROLES = [
        User::ROLE_GYM_MANAGER,
        User::ROLE_GYM_FRONT_DESK,
        User::ROLE_GYM_COACH,
    ];

    /**
     * Ensure user is a software admin.
     */
    protected function authorizeAdmin(Request $request): void
    {
        if (!$request->user()->isSoftwareAdmin()) {
            abort(403, 'Unauthorized access.');
        }
    }

    /**
     * Display a listing of all users.
     */
    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        $gyms = Gym::orderBy('name')->get(['id', 'name', 'slug']);
        $selectedGymIsRemote = false;

        $query = User::withTrashed()->with('gym:id,name,slug');

        // Search
        if ($search = $this->scalarInput($request, 'search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%");
            });
        }

        // Role and gym filters go through scalarInput like every other filter
        // here: ?role[]=member is a hand-made link and is ignored, rather than
        // quietly narrowing the list to its first element.
        if ($role = $this->scalarInput($request, 'role')) {
            if ($role === 'staff') {
                $query->whereIn('role', self::STAFF_ROLES);
            } else {
                $query->where('role', $role);
            }
        }

        if ($gymId = $this->scalarInput($request, 'gym_id')) {
            $query->where('gym_id', $gymId);

            if (is_numeric($gymId)) {
                $selectedGym = Gym::query()
                    ->with('serverNode:id,is_admin_node')
                    ->find((int) $gymId);
                $selectedGymIsRemote = $selectedGym?->serverNode !== null && !$selectedGym->serverNode->is_admin_node;
            }
        }

        // Status filter (including deleted rows)
        $status = $this->scalarInput($request, 'status', '');
        if ($status === 'active') {
            $query->where('is_active', true)->whereNull('deleted_at');
        } elseif ($status === 'inactive') {
            $query->where('is_active', false)->whereNull('deleted_at');
        } elseif ($status === 'deleted') {
            $query->onlyTrashed();
        }

        $sort = $this->scalarInput($request, 'sort', 'recently_active');
        match ($sort) {
            'name' => $query->orderBy('name')->orderByDesc('created_at'),
            'oldest' => $query->orderBy('created_at')->orderBy('name'),
            'newest' => $query->orderByDesc('created_at'),
            default => $query->orderByDesc('last_login_at')->orderByDesc('created_at'),
        };

        $perPage = (int) $request->input('per_page', 10);
        if (! in_array($perPage, [10, 25, 50, 100], true)) {
            $perPage = 10;
        }

        $users = $query->paginate($perPage)->withQueryString();
        $adminUsersPayload = $this->buildAdminUsersPayload($request, $users, $gyms, $selectedGymIsRemote);

        return view('admin.users.index', compact('adminUsersPayload'));
    }

    private function buildAdminUsersPayload(Request $request, mixed $users, mixed $gyms, bool $selectedGymIsRemote): array
    {
        $totalUsers = User::withTrashed()->count();
        $activeUsers = User::query()->where('is_active', true)->count();
        $gymOwners = User::withTrashed()->where('role', User::ROLE_GYM_OWNER)->count();
        $softDeletedUsers = User::onlyTrashed()->count();
        $recentWindowStart = now()->subDays(30);
        $previousWindowStart = now()->subDays(60);

        $totalTrend = $this->formatAdminUserTrend(
            User::withTrashed()->where('created_at', '>=', $recentWindowStart)->count(),
            User::withTrashed()->whereBetween('created_at', [$previousWindowStart, $recentWindowStart])->count()
        );
        $activeTrend = $this->formatAdminUserTrend(
            User::query()->where('is_active', true)->where('created_at', '>=', $recentWindowStart)->count(),
            User::query()->where('is_active', true)->whereBetween('created_at', [$previousWindowStart, $recentWindowStart])->count()
        );
        $ownerTrend = $this->formatAdminUserTrend(
            User::withTrashed()->where('role', User::ROLE_GYM_OWNER)->where('created_at', '>=', $recentWindowStart)->count(),
            User::withTrashed()->where('role', User::ROLE_GYM_OWNER)->whereBetween('created_at', [$previousWindowStart, $recentWindowStart])->count()
        );
        $deletedTrend = $this->formatAdminUserTrend(
            User::onlyTrashed()->where('deleted_at', '>=', $recentWindowStart)->count(),
            User::onlyTrashed()->whereBetween('deleted_at', [$previousWindowStart, $recentWindowStart])->count(),
            true
        );

        $tableRows = $users->getCollection()
            ->map(fn (User $user): array => $this->buildAdminUserRow($user))
            ->values()
            ->all();

        return [
            'meta' => [
                'title' => 'All Users',
                'subtitle' => 'Manage control-plane users, gym owners, staff accounts, and soft-deleted records.',
                'generatedAt' => now()->toIso8601String(),
            ],
            'routes' => [
                'index' => route('admin.users.index', absolute: false),
                'purgeSoftDeleted' => route('admin.users.purge-soft-deleted', absolute: false),
                'gyms' => route('admin.gyms.index', absolute: false),
            ],
            'api' => [
                'index' => '/api/super-admin/users',
                'activity' => '/api/super-admin/users/activity',
                'export' => '/api/super-admin/users/export',
                'bulk' => '/api/super-admin/users/bulk-action',
            ],
            'filters' => [
                'search' => $this->scalarInput($request, 'search'),
                'role' => $this->scalarInput($request, 'role', ''),
                'gym_id' => $this->scalarInput($request, 'gym_id', ''),
                'status' => $this->scalarInput($request, 'status', ''),
                'sort' => $this->scalarInput($request, 'sort', 'recently_active'),
                'per_page' => (int) $users->perPage(),
            ],
            'filterOptions' => $this->buildAdminUserFilterOptions($gyms),
            'metrics' => [
                [
                    'id' => 'totalUsers',
                    'label' => 'Total Users',
                    'value' => number_format($totalUsers),
                    'caption' => 'All time',
                    'trend' => $totalTrend['label'],
                    'direction' => $totalTrend['direction'],
                    'tone' => 'blue',
                    'icon' => 'users',
                ],
                [
                    'id' => 'activeUsers',
                    'label' => 'Active Users',
                    'value' => number_format($activeUsers),
                    'caption' => $this->formatAdminUserPercent($activeUsers, $totalUsers).' of total',
                    'trend' => $activeTrend['label'],
                    'direction' => $activeTrend['direction'],
                    'tone' => 'green',
                    'icon' => 'active',
                ],
                [
                    'id' => 'gymOwners',
                    'label' => 'Gym Owners',
                    'value' => number_format($gymOwners),
                    'caption' => $this->formatAdminUserPercent($gymOwners, $totalUsers).' of total',
                    'trend' => $ownerTrend['label'],
                    'direction' => $ownerTrend['direction'],
                    'tone' => 'purple',
                    'icon' => 'crown',
                ],
                [
                    'id' => 'softDeletedUsers',
                    'label' => 'Soft-Deleted Users',
                    'value' => number_format($softDeletedUsers),
                    'caption' => $this->formatAdminUserPercent($softDeletedUsers, $totalUsers).' of total',
                    'trend' => $deletedTrend['label'],
                    'direction' => $deletedTrend['direction'],
                    'tone' => 'red',
                    'icon' => 'trash',
                ],
            ],
            'table' => [
                'rows' => $tableRows,
                'total' => (int) $users->total(),
                'from' => (int) ($users->firstItem() ?? 0),
                'to' => (int) ($users->lastItem() ?? 0),
                'emptyState' => [
                    'title' => 'No users found',
                    'description' => 'Try adjusting your search or filters.',
                ],
            ],
            'pagination' => [
                'currentPage' => (int) $users->currentPage(),
                'lastPage' => (int) $users->lastPage(),
                'perPage' => (int) $users->perPage(),
                'total' => (int) $users->total(),
                'prevUrl' => $users->previousPageUrl(),
                'nextUrl' => $users->nextPageUrl(),
                'pages' => $this->paginationWindow($users),
            ],
            'roleDistribution' => $this->buildAdminUserRoleDistribution($totalUsers),
            'role_distribution' => $this->buildAdminUserRoleDistributionApi($totalUsers),
            'recentActivity' => $this->buildAdminUserRecentActivity($users->getCollection()),
            'notices' => [
                'selectedGymIsRemote' => $selectedGymIsRemote,
            ],
        ];
    }

    private function buildAdminUserFilterOptions(mixed $gyms): array
    {
        return [
            'roles' => [
                ['value' => '', 'label' => 'Role'],
                ['value' => User::ROLE_SOFTWARE_ADMIN, 'label' => 'Software Admin'],
                ['value' => User::ROLE_GYM_OWNER, 'label' => 'Gym Owner'],
                ['value' => 'staff', 'label' => 'Staff'],
                ['value' => User::ROLE_MEMBER, 'label' => 'Member'],
            ],
            'gyms' => $gyms->map(fn (Gym $gym): array => [
                'value' => (string) $gym->id,
                'label' => $gym->name,
            ])->values()->all(),
            'statuses' => [
                ['value' => '', 'label' => 'Status'],
                ['value' => 'active', 'label' => 'Active'],
                ['value' => 'inactive', 'label' => 'Inactive'],
                ['value' => 'deleted', 'label' => 'Soft Deleted'],
            ],
            'sorts' => [
                ['value' => 'recently_active', 'label' => 'Sort by: Recently Active'],
                ['value' => 'newest', 'label' => 'Sort by: Newest'],
                ['value' => 'oldest', 'label' => 'Sort by: Oldest'],
                ['value' => 'name', 'label' => 'Sort by: Name'],
            ],
            'rowsPerPage' => [10, 25, 50, 100],
        ];
    }

    private function buildAdminUserRow(User $user): array
    {
        $role = (string) $user->role;
        $isDeleted = $user->trashed();
        $lastActiveAt = $user->last_login_at ?? $user->updated_at ?? $user->created_at;
        $displayName = $this->adminUserDisplayName($user);

        return [
            'id' => (int) $user->id,
            'name' => $displayName,
            'email' => (string) $user->email,
            'initials' => $this->adminUserInitials($displayName),
            'avatarTone' => $this->adminUserAvatarTone($user->id),
            'role' => [
                'key' => $role,
                'label' => $this->adminUserRoleLabel($role),
                'tone' => $this->adminUserRoleTone($role),
            ],
            'gym' => $user->gym ? [
                'id' => (int) $user->gym->id,
                'name' => $user->gym->name,
                'url' => route('admin.gyms.show', $user->gym->slug ?: $user->gym->id, false),
            ] : null,
            'status' => [
                'label' => $isDeleted ? 'Soft Deleted' : ((bool) $user->is_active ? 'Active' : 'Inactive'),
                'tone' => $isDeleted ? 'deleted' : ((bool) $user->is_active ? 'active' : 'inactive'),
            ],
            'lastActive' => [
                'label' => $this->formatAdminUserRelativeTime($lastActiveAt),
                'tone' => $user->last_login_at ? 'active' : 'idle',
            ],
            'joined' => $user->created_at?->format('M d, Y') ?? '',
            'deleted' => $user->deleted_at?->format('M d, Y'),
            'actions' => [
                'view' => $isDeleted ? null : route('admin.users.show', $user, false),
                'edit' => $isDeleted ? null : route('admin.users.edit', $user, false),
            ],
        ];
    }

    private function buildAdminUserRoleDistribution(int $totalUsers): array
    {
        $items = [
            [
                'id' => 'gymOwners',
                'label' => 'Gym Owners',
                'count' => User::withTrashed()->where('role', User::ROLE_GYM_OWNER)->count(),
                'tone' => 'blue',
            ],
            [
                'id' => 'softwareAdmins',
                'label' => 'Software Admins',
                'count' => User::withTrashed()->where('role', User::ROLE_SOFTWARE_ADMIN)->count(),
                'tone' => 'green',
            ],
            [
                'id' => 'staff',
                'label' => 'Staff',
                'count' => User::withTrashed()->whereIn('role', self::STAFF_ROLES)->count(),
                'tone' => 'sky',
            ],
            [
                'id' => 'members',
                'label' => 'Members',
                'count' => User::withTrashed()->where('role', User::ROLE_MEMBER)->count(),
                'tone' => 'purple',
            ],
        ];

        return collect($items)->map(function (array $item) use ($totalUsers): array {
            $item['percent'] = $totalUsers > 0 ? round(((int) $item['count'] / $totalUsers) * 100, 1) : 0;
            $item['value'] = number_format((int) $item['count']);
            $item['percentLabel'] = number_format((float) $item['percent'], 1).'%';

            return $item;
        })->values()->all();
    }

    private function buildAdminUserRecentActivity(mixed $sourceUsers): array
    {
        return collect($sourceUsers)
            ->sortByDesc(fn (User $user): int => $user->updated_at?->timestamp ?? 0)
            ->take(4)
            ->map(function (User $user): array {
                $roleLabel = $this->adminUserRoleLabel((string) $user->role);
                $gymName = $user->gym?->name;
                $displayName = $this->adminUserDisplayName($user);
                $title = $user->trashed()
                    ? "Soft-deleted user: {$displayName}"
                    : "New user registered: {$displayName}";

                if (! $user->trashed() && $user->isGymOwner() && $gymName) {
                    $title = "{$displayName} was added as a Gym Owner for {$gymName}";
                } elseif (! $user->trashed() && in_array((string) $user->role, self::STAFF_ROLES, true)) {
                    $title = "{$displayName} is active as {$roleLabel}";
                }

                return [
                    'id' => (int) $user->id,
                    'initials' => $this->adminUserInitials($displayName),
                    'tone' => $this->adminUserRoleTone((string) $user->role),
                    'title' => $title,
                    'meta' => ($user->trashed() ? 'By Software Admin' : 'By System').' · '.$this->formatAdminUserRelativeTime($user->updated_at),
                ];
            })
            ->values()
            ->all();
    }

    private function formatAdminUserTrend(int $current, int $previous, bool $negativeWhenIncreasing = false): array
    {
        if ($current === $previous) {
            return ['label' => '0.0%', 'direction' => 'flat'];
        }

        $percentage = $previous > 0
            ? abs((($current - $previous) / $previous) * 100)
            : 100.0;
        $increased = $current > $previous;

        return [
            'label' => number_format($percentage, 1).'%',
            'direction' => $increased
                ? ($negativeWhenIncreasing ? 'down' : 'up')
                : ($negativeWhenIncreasing ? 'up' : 'down'),
        ];
    }

    private function formatAdminUserPercent(int $value, int $total): string
    {
        if ($total <= 0) {
            return '0.0%';
        }

        return number_format(($value / $total) * 100, 1).'%';
    }

    private function formatAdminUserRelativeTime(mixed $timestamp): string
    {
        if (! $timestamp) {
            return 'Never';
        }

        if (method_exists($timestamp, 'isFuture') && $timestamp->isFuture()) {
            return 'Just now';
        }

        return $timestamp->diffForHumans(short: true);
    }

    private function adminUserRoleLabel(string $role): string
    {
        return match ($role) {
            User::ROLE_SOFTWARE_ADMIN => 'Software Admin',
            User::ROLE_GYM_OWNER => 'Gym Owner',
            User::ROLE_GYM_MANAGER => 'Manager',
            User::ROLE_GYM_FRONT_DESK => 'Front Desk',
            User::ROLE_GYM_COACH => 'Coach',
            User::ROLE_MEMBER => 'Member',
            default => ucfirst(str_replace('_', ' ', $role)),
        };
    }

    private function adminUserRoleTone(string $role): string
    {
        return match ($role) {
            User::ROLE_SOFTWARE_ADMIN => 'admin',
            User::ROLE_GYM_OWNER => 'owner',
            User::ROLE_GYM_MANAGER, User::ROLE_GYM_FRONT_DESK, User::ROLE_GYM_COACH => 'staff',
            User::ROLE_MEMBER => 'member',
            default => 'member',
        };
    }

    private function adminUserAvatarTone(?int $id): string
    {
        $tones = ['cyan', 'blue', 'purple', 'green', 'amber', 'pink'];

        return $tones[((int) $id) % count($tones)];
    }

    private function adminUserInitials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $letters = collect($parts)
            ->filter(fn (string $part): bool => $part !== '')
            ->take(2)
            ->map(fn (string $part): string => mb_substr($part, 0, 1))
            ->implode('');

        return mb_strtoupper($letters !== '' ? $letters : 'U');
    }

    private function adminUserDisplayName(User $user): string
    {
        $name = is_string($user->name) ? trim($user->name) : '';
        if ($name !== '') {
            return $name;
        }

        return $user->full_name;
    }

    public function apiUsers(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $perPage = (int) $request->input('per_page', 10);
        if (! in_array($perPage, [10, 25, 50, 100], true)) {
            $perPage = 10;
        }

        $query = $this->adminUsersApiQuery($request);
        $users = $query->paginate($perPage)->withQueryString();

        return response()->json($this->buildAdminUsersApiPayload($request, $users));
    }

    public function apiUserActivity(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json([
            'data' => $this->buildAdminUsersRecentActivityApi(),
        ]);
    }

    public function apiShowUser(Request $request, string|int $user): JsonResponse
    {
        $this->authorizeAdmin($request);

        $record = $this->findAdminUserRecord($user);

        return response()->json([
            'user' => $this->buildAdminUserResource($record, $request->user()),
        ]);
    }

    public function apiStoreUser(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $role = $this->normaliseAdminUserRole($this->scalarInput($request, 'role'));
        $requiresGym = $this->adminUserRoleRequiresGym($role);
        $gymId = $request->input('gym_id');
        $emailRule = Rule::unique('users', 'email')->whereNull('deleted_at');
        if ($role === User::ROLE_MEMBER && is_numeric($gymId)) {
            $emailRule = $emailRule->where(fn ($query) => $query->where('gym_id', (int) $gymId));
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', $emailRule],
            'role' => ['required', Rule::in($this->adminUserAllowedRoles())],
            'gym_id' => ['bail', Rule::requiredIf($requiresGym), 'nullable', 'integer', 'exists:gyms,id'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'suspended'])],
            // With no password and no email nobody could ever sign in.
            'password' => [Rule::requiredIf(! $request->boolean('send_invite')), 'nullable', 'string', 'min:8'],
            'send_invite' => ['nullable', 'boolean'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
        ], [
            'password.required' => 'Enter a password, or tick the box to email them a link to set their own.',
        ]);

        $gym = null;
        if (is_numeric($validated['gym_id'] ?? null)) {
            $gym = Gym::query()->with('serverNode')->find((int) $validated['gym_id']);
            if ($gym?->serverNode && !$gym->serverNode->is_admin_node) {
                throw ValidationException::withMessages([
                    'gym_id' => 'Remote tenant users are not created from the control-plane.',
                ]);
            }
        }

        $status = (string) ($validated['status'] ?? 'active');
        $typedPassword = (string) ($validated['password'] ?? '');
        $sendInvite = (bool) ($validated['send_invite'] ?? false);
        $role = $this->normaliseAdminUserRole((string) $validated['role']);

        $attributes = [
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($typedPassword !== '' ? $typedPassword : Str::random(32)),
            'role' => $role,
            'gym_id' => $validated['gym_id'] ?? null,
            'first_name' => $validated['first_name'] ?? null,
            'last_name' => $validated['last_name'] ?? null,
            'is_active' => $status === 'active',
            // A typed password is a temporary one. With none, the person sets
            // their own from the emailed link and has nothing to change.
            'must_change_password' => $sendInvite && $typedPassword !== '',
            'email_verified_at' => now(),
            // An account a software admin adds by hand does not wait in
            // Awaiting Approval, where sign-in is refused until it is approved.
            'approved_at' => now(),
            'approved_by' => $request->user()->id,
            'notification_preferences' => EmailConsent::mergePreferences(
                existing: [],
                transactional: true,
                marketing: false,
                source: 'admin_user_create_api',
            ),
        ];

        if ($role === User::ROLE_GYM_OWNER) {
            // An approved owner would otherwise be created as active and skip
            // choosing a package. Keep them where approving from the queue
            // leaves an owner who has not been through checkout.
            $attributes['account_status'] = User::ACCOUNT_STATUS_PRE_ONBOARDING;
        }

        $user = User::query()->create($attributes);

        $inviteSent = false;
        if ($sendInvite) {
            try {
                // Emails are shared across accounts; by email alone the broker
                // would send the link for whichever row comes first.
                $inviteSent = Password::sendResetLink(['email' => $user->email, 'id' => $user->id]) === Password::RESET_LINK_SENT;
            } catch (\Throwable $e) {
                // The account exists now; a mail failure must not turn into a
                // 500 that makes the admin retry into "email already taken".
                report($e);
            }
        }

        $message = 'User created.';
        if ($sendInvite) {
            $message = $inviteSent
                ? 'User created. A link to set a password was emailed to ' . $user->email . '.'
                : 'User created, but the email with the password link could not be sent. Open the user and use Send Reset Link.';
        }

        return response()->json([
            'message' => $message,
            'invite_sent' => $inviteSent,
            'user' => $this->buildAdminUserResource($user->fresh()->loadMissing('gym:id,name,slug'), $request->user()),
            'metrics' => $this->buildAdminUsersMetricsApi(),
            'role_distribution' => $this->buildAdminUserRoleDistributionApi(User::withTrashed()->count()),
            'recent_activity' => $this->buildAdminUsersRecentActivityApi(),
        ], 201);
    }

    public function apiUpdateUser(Request $request, string|int $user): JsonResponse
    {
        $this->authorizeAdmin($request);

        $record = $this->findAdminUserRecord($user);

        if ($record->trashed()) {
            throw ValidationException::withMessages([
                'user' => 'Restore this user before editing.',
            ]);
        }

        $role = $this->normaliseAdminUserRole($this->scalarInput($request, 'role', (string) $record->role));
        $gymId = $request->input('gym_id', $record->gym_id);
        $gymId = is_numeric($gymId) ? (int) $gymId : null;
        $requiresGym = $this->adminUserRoleRequiresGym($role);
        $emailRule = Rule::unique('users', 'email')
            ->whereNull('deleted_at')
            ->ignore($record->id);
        if ($role === User::ROLE_MEMBER && $gymId !== null) {
            $emailRule = $emailRule->where(fn ($query) => $query->where('gym_id', $gymId));
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', $emailRule],
            'role' => ['required', Rule::in($this->adminUserAllowedRoles())],
            'gym_id' => ['bail', Rule::requiredIf($requiresGym), 'nullable', 'integer', 'exists:gyms,id'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'suspended'])],
            'password' => ['nullable', 'string', 'min:8'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
        ]);

        if ((int) $request->user()->id === (int) $record->id) {
            if ($this->normaliseAdminUserRole((string) $validated['role']) !== User::ROLE_SOFTWARE_ADMIN) {
                throw ValidationException::withMessages([
                    'role' => 'You cannot remove your own software admin role.',
                ]);
            }

            if (in_array((string) ($validated['status'] ?? 'active'), ['inactive', 'suspended'], true)) {
                throw ValidationException::withMessages([
                    'status' => 'You cannot suspend your own admin account.',
                ]);
            }
        }

        if ($this->isRemoteGymUser($record)) {
            throw ValidationException::withMessages([
                'user' => 'Remote tenant accounts are managed on their hosting node.',
            ]);
        }

        $status = (string) ($validated['status'] ?? ($record->is_active ? 'active' : 'inactive'));
        $updateData = [
            'name' => $validated['name'],
            'email' => $validated['email'],
            'role' => $this->normaliseAdminUserRole((string) $validated['role']),
            'gym_id' => $validated['gym_id'] ?? null,
            'is_active' => $status === 'active',
        ];

        // The Users page dialog sends the full name only, so the first and
        // last name are written only when they were sent. A changed name is
        // split into the two, because full_name shows them ahead of name.
        if ($request->has('first_name') || $request->has('last_name')) {
            foreach (['first_name', 'last_name'] as $field) {
                if ($request->has($field)) {
                    $updateData[$field] = $validated[$field] ?? null;
                }
            }
        } elseif (
            ! in_array(trim((string) $validated['name']), [trim((string) $record->name), $record->full_name], true)
            && (filled($record->first_name) || filled($record->last_name))
        ) {
            $nameParts = preg_split('/\s+/', trim((string) $validated['name']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $lastName = count($nameParts) > 1 ? array_pop($nameParts) : null;
            $updateData['first_name'] = $nameParts !== [] ? implode(' ', $nameParts) : null;
            $updateData['last_name'] = $lastName;
        }

        if (! empty($validated['password'])) {
            $updateData['password'] = Hash::make((string) $validated['password']);
            $updateData['must_change_password'] = true;
        }

        $record->update($updateData);

        return response()->json([
            'message' => 'User updated.',
            'user' => $this->buildAdminUserResource($record->fresh()->loadMissing('gym:id,name,slug'), $request->user()),
            'metrics' => $this->buildAdminUsersMetricsApi(),
            'role_distribution' => $this->buildAdminUserRoleDistributionApi(User::withTrashed()->count()),
            'recent_activity' => $this->buildAdminUsersRecentActivityApi(),
        ]);
    }

    public function apiDeleteUser(Request $request, string|int $user): JsonResponse
    {
        $this->authorizeAdmin($request);

        $record = $this->findAdminUserRecord($user);

        if ((int) $request->user()->id === (int) $record->id) {
            return response()->json([
                'message' => 'You cannot soft delete your own admin account.',
            ], 422);
        }

        if ($record->isSoftwareAdmin() && User::query()->where('role', User::ROLE_SOFTWARE_ADMIN)->count() <= 1) {
            return response()->json([
                'message' => 'Cannot delete the last software admin.',
            ], 422);
        }

        if ($this->isRemoteGymUser($record)) {
            return response()->json([
                'message' => 'Remote tenant accounts are managed on their hosting node.',
            ], 422);
        }

        if (! $record->trashed()) {
            try {
                $this->softDeleteUser($record);
            } catch (MemberBillingStillActiveException $e) {
                return response()->json(['message' => $e->forSoftwareAdmin((int) $record->id)], 422);
            }
        }

        return response()->json([
            'message' => 'User soft deleted.',
            'metrics' => $this->buildAdminUsersMetricsApi(),
            'role_distribution' => $this->buildAdminUserRoleDistributionApi(User::withTrashed()->count()),
            'recent_activity' => $this->buildAdminUsersRecentActivityApi(),
        ]);
    }

    public function apiRestoreUser(Request $request, string|int $user): JsonResponse
    {
        $this->authorizeAdmin($request);

        $record = $this->findAdminUserRecord($user);

        $membershipsStayDeleted = false;
        if ($record->trashed()) {
            $record->restore();
            $membershipsStayDeleted = $this->hasDeletedMemberships([(int) $record->id]);
        }

        return response()->json([
            'message' => $membershipsStayDeleted
                ? 'User restored. '.self::RESTORE_KEEPS_MEMBERSHIPS_DELETED
                : 'User restored.',
            'user' => $this->buildAdminUserResource($record->fresh()->loadMissing('gym:id,name,slug'), $request->user()),
            'metrics' => $this->buildAdminUsersMetricsApi(),
            'role_distribution' => $this->buildAdminUserRoleDistributionApi(User::withTrashed()->count()),
            'recent_activity' => $this->buildAdminUsersRecentActivityApi(),
        ]);
    }

    public function apiBulkUserAction(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'action' => ['required', Rule::in(['activate', 'suspend', 'soft_delete', 'restore', 'change_role'])],
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
            'role' => ['nullable', Rule::in($this->adminUserAllowedRoles())],
            'gym_id' => ['bail', 'nullable', 'integer', 'exists:gyms,id'],
        ]);

        $users = User::withTrashed()
            ->with('gym.serverNode')
            ->whereIn('id', $validated['ids'])
            ->get();

        $updated = 0;
        $skipped = 0;
        $skippedWhy = ['remote' => 0, 'self' => 0, 'deleted' => 0, 'not_deleted' => 0, 'last_admin' => 0];
        $skippedReasons = [];
        $restoredIds = [];
        $actingUserId = (int) $request->user()->id;

        // Each delete can call GoCardless or Stripe. Keep going if the
        // browser gives up on a long list, so no member is left half done.
        if ($validated['action'] === 'soft_delete') {
            ignore_user_abort(true);
            @set_time_limit(0);
        }

        foreach ($users as $record) {
            if ($this->isRemoteGymUser($record)) {
                $skipped++;
                $skippedWhy['remote']++;
                continue;
            }

            if (in_array($validated['action'], ['suspend', 'soft_delete', 'change_role'], true) && (int) $record->id === $actingUserId) {
                $skipped++;
                $skippedWhy['self']++;
                continue;
            }

            if ($validated['action'] === 'activate') {
                if ($record->trashed()) {
                    $skipped++;
                    $skippedWhy['deleted']++;
                    continue;
                }
                $record->update(['is_active' => true]);
                $updated++;
                continue;
            }

            if ($validated['action'] === 'suspend') {
                if ($record->trashed()) {
                    $skipped++;
                    $skippedWhy['deleted']++;
                    continue;
                }
                $record->update(['is_active' => false]);
                $updated++;
                continue;
            }

            if ($validated['action'] === 'soft_delete') {
                if ($record->trashed()) {
                    $skipped++;
                    $skippedWhy['deleted']++;
                    continue;
                }

                if ($record->isSoftwareAdmin() && User::query()->where('role', User::ROLE_SOFTWARE_ADMIN)->count() <= 1) {
                    $skipped++;
                    $skippedWhy['last_admin']++;
                    continue;
                }

                // A member whose payments cannot be stopped is kept and
                // listed, the same as the gym's own bulk delete.
                try {
                    $this->softDeleteUser($record);
                } catch (MemberBillingStillActiveException $e) {
                    $skipped++;
                    $skippedReasons[] = [
                        'id' => (int) $record->id,
                        'name' => $this->adminUserLabel($record),
                        'reason' => $e->forSoftwareAdmin((int) $record->id),
                    ];
                    continue;
                }
                $updated++;
                continue;
            }

            if ($validated['action'] === 'restore') {
                if (! $record->trashed()) {
                    $skipped++;
                    $skippedWhy['not_deleted']++;
                    continue;
                }

                $record->restore();
                $restoredIds[] = (int) $record->id;
                $updated++;
                continue;
            }

            if ($validated['action'] === 'change_role') {
                $role = $this->normaliseAdminUserRole((string) ($validated['role'] ?? ''));
                if (! in_array($role, $this->adminUserAllowedRoles(), true)) {
                    throw ValidationException::withMessages([
                        'role' => 'Choose a valid role.',
                    ]);
                }

                $record->update([
                    'role' => $role,
                    'gym_id' => $this->adminUserRoleRequiresGym($role) ? ($validated['gym_id'] ?? $record->gym_id) : null,
                ]);
                $updated++;
            }
        }

        // The page only shows this message, so it says how many users were
        // changed and why the rest were not. "Bulk action completed." for a
        // list where every user was skipped read as if it had worked. Anyone
        // kept because their payments could not be stopped is named here, or
        // an admin could think a member still being charged was deleted.
        $done = match ($validated['action']) {
            'activate' => 'Activated',
            'suspend' => 'Suspended',
            'soft_delete' => 'Deleted',
            'restore' => 'Restored',
            'change_role' => 'Changed the role of',
        };
        $message = "{$done} {$updated} ".($updated === 1 ? 'user' : 'users').'.'
            .$this->bulkSkippedMessage($skippedWhy);
        if ($skippedReasons !== []) {
            $message = $this->keptForBillingMessage($message, $skippedReasons);
        } elseif ($restoredIds !== [] && $this->hasDeletedMemberships($restoredIds)) {
            $message .= ' '.self::RESTORE_KEEPS_MEMBERSHIPS_DELETED;
        }

        return response()->json([
            'message' => $message,
            'updated_count' => $updated,
            'skipped_count' => $skipped,
            'skipped' => $skippedReasons,
            'metrics' => $this->buildAdminUsersMetricsApi(),
            'role_distribution' => $this->buildAdminUserRoleDistributionApi(User::withTrashed()->count()),
            'recent_activity' => $this->buildAdminUsersRecentActivityApi(),
        ]);
    }

    public function apiExportUsers(Request $request): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $query = $this->adminUsersApiQuery($request);
        $ids = $this->adminUserIdsFromRequest($request);
        if ($ids !== []) {
            $query->whereIn('users.id', $ids);
        }

        return new StreamedResponse(function () use ($query, $request): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['ID', 'Name', 'Email', 'Role', 'Gym', 'Status', 'Last Active', 'Joined', 'Deleted At']);

            $query->get()->each(function (User $user) use ($handle, $request): void {
                $row = $this->buildAdminUserResource($user, $request->user());

                // Names and emails are typed by the users themselves.
                fputcsv($handle, CsvCell::row([
                    $row['id'],
                    $row['name'],
                    $row['email'],
                    $row['role_label'],
                    $row['gym']['name'] ?? '',
                    $row['status'],
                    $row['last_active_at'] ?? '',
                    $row['created_at'] ?? '',
                    $row['deleted_at'] ?? '',
                ]));
            });

            fclose($handle);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="gym-software-users-' . now()->toDateString() . '.csv"',
        ]);
    }

    private function buildAdminUsersApiPayload(Request $request, mixed $users): array
    {
        $totalUsers = User::withTrashed()->count();

        return [
            'data' => $users->getCollection()
                ->map(fn (User $user): array => $this->buildAdminUserResource($user, $request->user()))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => (int) $users->currentPage(),
                'per_page' => (int) $users->perPage(),
                'total' => (int) $users->total(),
                'last_page' => (int) $users->lastPage(),
                'from' => (int) ($users->firstItem() ?? 0),
                'to' => (int) ($users->lastItem() ?? 0),
            ],
            'filters' => $this->buildAdminUsersApiFilterOptions(),
            'metrics' => $this->buildAdminUsersMetricsApi(),
            'role_distribution' => $this->buildAdminUserRoleDistributionApi($totalUsers),
            'recent_activity' => $this->buildAdminUsersRecentActivityApi(),
        ];
    }

    private function adminUsersApiQuery(Request $request): Builder
    {
        $query = User::withTrashed()
            ->with('gym:id,name,slug')
            ->select('users.*');

        if ($request->has('include_trashed') && $request->boolean('include_trashed') === false && ! in_array($this->scalarInput($request, 'status'), ['deleted', 'soft_deleted'], true)) {
            $query->whereNull('users.deleted_at');
        }

        if ($search = trim($this->scalarInput($request, 'search'))) {
            $roleMatches = $this->adminUserRolesMatchingSearch($search);
            $query->where(function (Builder $inner) use ($search, $roleMatches): void {
                $inner
                    ->where('users.name', 'like', "%{$search}%")
                    ->orWhere('users.email', 'like', "%{$search}%")
                    ->orWhere('users.first_name', 'like', "%{$search}%")
                    ->orWhere('users.last_name', 'like', "%{$search}%")
                    ->orWhereHas('gym', fn (Builder $gymQuery) => $gymQuery->where('name', 'like', "%{$search}%"));

                if ($roleMatches !== []) {
                    $inner->orWhereIn('users.role', $roleMatches);
                }
            });
        }

        $role = $this->normaliseAdminUserRole($this->scalarInput($request, 'role', ''));
        if ($role === 'staff') {
            $query->whereIn('users.role', self::STAFF_ROLES);
        } elseif (in_array($role, $this->adminUserAllowedRoles(), true)) {
            $query->where('users.role', $role);
        }

        $gymId = $request->input('gym_id');
        if (is_numeric($gymId)) {
            $query->where('users.gym_id', (int) $gymId);
        }

        match ($this->scalarInput($request, 'status', '')) {
            'active' => $query->whereNull('users.deleted_at')->where('users.is_active', true),
            'inactive', 'suspended' => $query->whereNull('users.deleted_at')->where('users.is_active', false),
            'deleted', 'soft_deleted' => $query->onlyTrashed(),
            default => null,
        };

        $direction = strtolower($this->scalarInput($request, 'direction', 'desc')) === 'asc' ? 'asc' : 'desc';
        $sort = $this->scalarInput($request, 'sort', 'recently_active');

        match ($sort) {
            'name', 'name_asc' => $query->orderBy('users.name', 'asc')->orderByDesc('users.created_at'),
            'name_desc' => $query->orderBy('users.name', 'desc')->orderByDesc('users.created_at'),
            'role' => $query->orderBy('users.role', $direction)->orderBy('users.name'),
            'gym' => $query
                ->leftJoin('gyms', 'gyms.id', '=', 'users.gym_id')
                ->orderBy('gyms.name', $direction)
                ->orderBy('users.name'),
            'joined', 'newest' => $query->orderBy('users.created_at', 'desc')->orderBy('users.name'),
            'oldest' => $query->orderBy('users.created_at', 'asc')->orderBy('users.name'),
            'status' => $query->orderBy('users.is_active', $direction)->orderBy('users.name'),
            default => $query
                ->orderByRaw('users.last_login_at IS NULL')
                ->orderBy('users.last_login_at', $direction)
                ->orderByDesc('users.created_at'),
        };

        return $query;
    }

    private function buildAdminUserResource(User $user, ?User $actingUser): array
    {
        $user->loadMissing('gym:id,name,slug');
        $isDeleted = $user->trashed();
        $displayName = $this->adminUserDisplayName($user);
        $status = $isDeleted ? 'soft_deleted' : ((bool) $user->is_active ? 'active' : 'inactive');
        $isSelf = $actingUser !== null && (int) $actingUser->id === (int) $user->id;
        $canSoftDelete = ! $isDeleted
            && ! $isSelf
            && ! $this->isRemoteGymUser($user)
            && (! $user->isSoftwareAdmin() || User::query()->where('role', User::ROLE_SOFTWARE_ADMIN)->count() > 1);

        return [
            'id' => (int) $user->id,
            'name' => $displayName,
            'email' => (string) $user->email,
            'role' => (string) $user->role,
            'role_label' => $this->adminUserRoleLabel((string) $user->role),
            'gym' => $user->gym ? [
                'id' => (int) $user->gym->id,
                'name' => $user->gym->name,
                'url' => route('admin.gyms.show', $user->gym->slug ?: $user->gym->id, false),
            ] : null,
            'gym_id' => $user->gym_id ? (int) $user->gym_id : null,
            'status' => $status,
            'status_label' => $isDeleted ? 'Soft Deleted' : ((bool) $user->is_active ? 'Active' : 'Inactive'),
            'last_active_at' => $user->last_login_at?->toIso8601String(),
            'last_active_label' => $this->formatAdminUserRelativeTime($user->last_login_at),
            'created_at' => $user->created_at?->toIso8601String(),
            'created_label' => $user->created_at?->format('M d, Y') ?? '',
            'deleted_at' => $user->deleted_at?->toIso8601String(),
            'avatar_url' => $user->avatar_url,
            'initials' => $this->adminUserInitials($displayName),
            'can_view' => true,
            'can_edit' => ! $isDeleted && ! $this->isRemoteGymUser($user),
            'can_soft_delete' => $canSoftDelete,
            'can_restore' => $isDeleted,
            'can_impersonate' => false,
            'is_self' => $isSelf,
            'actions' => [
                'view' => $isDeleted ? null : route('admin.users.show', $user, false),
                'edit' => $isDeleted ? null : route('admin.users.edit', $user, false),
                'api' => url('/api/super-admin/users/' . $user->id),
                'restore' => url('/api/super-admin/users/' . $user->id . '/restore'),
            ],
        ];
    }

    private function buildAdminUsersMetricsApi(): array
    {
        return [
            'total_users' => User::withTrashed()->count(),
            'active_users' => User::query()->where('is_active', true)->count(),
            'gym_owners' => User::withTrashed()->where('role', User::ROLE_GYM_OWNER)->count(),
            'soft_deleted_users' => User::onlyTrashed()->count(),
        ];
    }

    private function buildAdminUsersApiFilterOptions(): array
    {
        return [
            'roles' => [
                ['value' => '', 'label' => 'All Roles'],
                ['value' => User::ROLE_SOFTWARE_ADMIN, 'label' => 'Software Admin'],
                ['value' => User::ROLE_GYM_OWNER, 'label' => 'Gym Owner'],
                ['value' => 'staff', 'label' => 'Staff'],
                ['value' => User::ROLE_GYM_MANAGER, 'label' => 'Manager'],
                ['value' => User::ROLE_GYM_FRONT_DESK, 'label' => 'Front Desk'],
                ['value' => User::ROLE_GYM_COACH, 'label' => 'Coach'],
                ['value' => User::ROLE_MEMBER, 'label' => 'Member'],
            ],
            'gyms' => Gym::query()
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Gym $gym): array => [
                    'id' => (int) $gym->id,
                    'value' => (string) $gym->id,
                    'name' => $gym->name,
                    'label' => $gym->name,
                ])
                ->values()
                ->all(),
            'statuses' => [
                ['value' => '', 'label' => 'All Status'],
                ['value' => 'active', 'label' => 'Active'],
                ['value' => 'inactive', 'label' => 'Inactive'],
                ['value' => 'suspended', 'label' => 'Suspended'],
                ['value' => 'soft_deleted', 'label' => 'Soft Deleted'],
            ],
            'sorts' => [
                ['value' => 'recently_active', 'label' => 'Recently Active', 'direction' => 'desc'],
                ['value' => 'newest', 'label' => 'Newest Joined', 'direction' => 'desc'],
                ['value' => 'oldest', 'label' => 'Oldest Joined', 'direction' => 'asc'],
                ['value' => 'name_asc', 'label' => 'Name A-Z', 'direction' => 'asc'],
                ['value' => 'name_desc', 'label' => 'Name Z-A', 'direction' => 'desc'],
            ],
            'rows_per_page' => [10, 25, 50, 100],
        ];
    }

    private function buildAdminUserRoleDistributionApi(int $totalUsers): array
    {
        return collect([
            ['role' => User::ROLE_GYM_OWNER, 'label' => 'Gym Owners', 'count' => User::withTrashed()->where('role', User::ROLE_GYM_OWNER)->count(), 'tone' => 'owner'],
            ['role' => User::ROLE_SOFTWARE_ADMIN, 'label' => 'Software Admins', 'count' => User::withTrashed()->where('role', User::ROLE_SOFTWARE_ADMIN)->count(), 'tone' => 'admin'],
            ['role' => 'staff', 'label' => 'Staff', 'count' => User::withTrashed()->whereIn('role', self::STAFF_ROLES)->count(), 'tone' => 'staff'],
            ['role' => User::ROLE_MEMBER, 'label' => 'Members', 'count' => User::withTrashed()->where('role', User::ROLE_MEMBER)->count(), 'tone' => 'member'],
        ])->map(function (array $item) use ($totalUsers): array {
            $percentage = $totalUsers > 0 ? round(((int) $item['count'] / $totalUsers) * 100, 1) : 0.0;

            return [
                ...$item,
                'percentage' => $percentage,
                'percent' => $percentage,
                'value' => number_format((int) $item['count']),
                'percentLabel' => number_format($percentage, 1) . '%',
            ];
        })->values()->all();
    }

    private function buildAdminUsersRecentActivityApi(): array
    {
        $logs = AuditLog::query()
            ->where('auditable_type', User::class)
            ->latest()
            ->take(6)
            ->get();

        if ($logs->isEmpty()) {
            return [];
        }

        $targetUsers = User::withTrashed()
            ->whereIn('id', $logs->pluck('auditable_id')->filter()->unique())
            ->get()
            ->keyBy('id');
        $actors = User::withTrashed()
            ->whereIn('id', $logs->pluck('user_id')->filter()->unique())
            ->get()
            ->keyBy('id');

        return $logs->map(function (AuditLog $log) use ($targetUsers, $actors): array {
            $target = $targetUsers->get($log->auditable_id);
            $actor = $actors->get($log->user_id);
            $targetName = $target ? $this->adminUserDisplayName($target) : 'User account';
            $event = $log->event_display;

            return [
                'id' => (int) $log->id,
                'type' => (string) $log->event,
                'title' => "{$event}: {$targetName}",
                'timestamp' => $log->created_at?->toIso8601String(),
                'relative_time' => $this->formatAdminUserRelativeTime($log->created_at),
                'actor' => $actor ? [
                    'id' => (int) $actor->id,
                    'name' => $this->adminUserDisplayName($actor),
                    'email' => (string) $actor->email,
                ] : [
                    'id' => null,
                    'name' => 'System',
                    'email' => null,
                ],
                'target_user' => $target ? [
                    'id' => (int) $target->id,
                    'name' => $this->adminUserDisplayName($target),
                    'email' => (string) $target->email,
                ] : null,
            ];
        })->values()->all();
    }

    private function findAdminUserRecord(string|int $user): User
    {
        return User::withTrashed()
            ->with('gym:id,name,slug')
            ->findOrFail((int) $user);
    }

    private function adminUserAllowedRoles(): array
    {
        return [
            User::ROLE_SOFTWARE_ADMIN,
            User::ROLE_GYM_OWNER,
            User::ROLE_GYM_MANAGER,
            User::ROLE_GYM_FRONT_DESK,
            User::ROLE_GYM_COACH,
            User::ROLE_MEMBER,
        ];
    }

    private function adminUserRoleRequiresGym(string $role): bool
    {
        return in_array($role, [
            User::ROLE_GYM_OWNER,
            User::ROLE_GYM_MANAGER,
            User::ROLE_GYM_FRONT_DESK,
            User::ROLE_GYM_COACH,
            User::ROLE_MEMBER,
        ], true);
    }

    private function normaliseAdminUserRole(string $role): string
    {
        return match ($role) {
            'staff' => User::ROLE_GYM_COACH,
            default => $role,
        };
    }

    private function adminUserRolesMatchingSearch(string $search): array
    {
        $needle = Str::lower($search);

        return collect($this->adminUserAllowedRoles())
            ->filter(fn (string $role): bool => str_contains(Str::lower($this->adminUserRoleLabel($role)), $needle))
            ->values()
            ->all();
    }

    private function adminUserIdsFromRequest(Request $request): array
    {
        $ids = $request->input('ids', []);
        if (is_string($ids)) {
            $ids = preg_split('/\s*,\s*/', $ids) ?: [];
        }

        return collect(is_array($ids) ? $ids : [])
            ->filter(fn (mixed $id): bool => is_numeric($id))
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Display users awaiting admin approval.
     */
    public function awaitingApproval(Request $request): View|RedirectResponse|StreamedResponse
    {
        $this->authorizeAdmin($request);

        if (!Schema::hasColumn('users', 'approved_at')) {
            return redirect()->route('admin.users.index')
                ->with('error', 'User approval is not installed in the database yet. Please run: php artisan migrate');
        }

        $gyms = Gym::query()
            ->whereHas('users', fn ($query) => $query->awaitingApproval())
            ->orderBy('name')
            ->get(['id', 'name']);

        // Keep this queue broad: any unapproved user should remain visible, including
        // legacy/pre-onboarding gym owners that do not yet have checkout timestamps.
        $query = User::query()
            ->with([
                'gym:id,name,slug,gym_package_id,subscription_status,trial_ends_at,subscription_ends_at,settings',
            ])
            ->awaitingApproval();

        $this->applyAwaitingApprovalFilters($request, $query);
        $this->applyAwaitingApprovalSort($request, $query);

        if ($request->input('export') === 'csv') {
            return $this->exportAwaitingApprovalCsv($query);
        }

        $perPage = (int) $request->input('per_page', 5);
        if (! in_array($perPage, [5, 10, 25, 50], true)) {
            $perPage = 5;
        }

        $users = $query->paginate($perPage)->withQueryString();
        $adminAwaitingApprovalPayload = $this->buildAdminAwaitingApprovalPayload($request, $users, $gyms);

        return view('admin.users.awaiting-approval', compact('adminAwaitingApprovalPayload'));
    }

    private function exportAwaitingApprovalCsv(mixed $query): StreamedResponse
    {
        return new StreamedResponse(function () use ($query): void {
            $handle = fopen('php://output', 'w');

            fputcsv($handle, ['Name', 'Email', 'Role', 'Gym', 'Plan', 'Status', 'Risk', 'Submitted']);

            $query->get()->each(function (User $user) use ($handle): void {
                $row = $this->buildAwaitingApprovalRow($user);

                // Names, emails and gym names come from the signup form.
                fputcsv($handle, CsvCell::row([
                    $row['name'],
                    $row['email'],
                    $row['role']['label'],
                    $row['gym']['name'],
                    $row['gym']['plan'],
                    $row['status']['label'],
                    $row['risk']['label'],
                    $row['submitted']['date'],
                ]));
            });

            fclose($handle);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="awaiting-approval-users.csv"',
        ]);
    }

    public function apiAwaitingApprovals(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $query = $this->awaitingApprovalQuery();
        $this->applyAwaitingApprovalFilters($request, $query);
        $this->applyAwaitingApprovalSort($request, $query);

        $perPage = (int) $request->input('per_page', 5);
        if (! in_array($perPage, [5, 10, 25, 50], true)) {
            $perPage = 5;
        }

        $users = $query->paginate($perPage)->withQueryString();

        return response()->json($this->buildAwaitingApprovalApiPayload($request, $users));
    }

    public function apiAwaitingApprovalSummary(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json($this->buildAwaitingApprovalSummary());
    }

    public function apiAwaitingApprovalInsights(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json($this->buildAwaitingApprovalInsights());
    }

    public function apiAwaitingApprovalGymOptions(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json($this->awaitingApprovalGymOptions()
            ->map(fn (array $gym): array => [
                'id' => $gym['value'],
                'name' => $gym['label'],
            ])
            ->values());
    }

    public function apiShowAwaitingApproval(Request $request, User $user): JsonResponse
    {
        $this->authorizeAdmin($request);
        $user->loadMissing('gym:id,name,slug,gym_package_id,subscription_status,trial_ends_at,subscription_ends_at,settings');

        return response()->json([
            'approval' => $this->buildAwaitingApprovalDetail($user),
        ]);
    }

    public function apiApproveAwaitingApproval(Request $request, User $user): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'mode' => ['required', Rule::in(['standard', 'manual'])],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $manualApproval = $validated['mode'] === 'manual';
        $user->loadMissing('gym.serverNode');

        if ($this->awaitingApprovalRequiresManualReview($user) && !$manualApproval) {
            throw ValidationException::withMessages([
                'mode' => 'Manual review is required before this signup can be approved.',
            ]);
        }

        $queuedMessage = $this->approveAwaitingApprovalUserForApi($request, $user, $manualApproval, (string) ($validated['notes'] ?? ''));

        if ($queuedMessage !== null) {
            return response()->json([
                'message' => $queuedMessage,
                'queued' => true,
                'approval' => $this->buildAwaitingApprovalDetail($user->fresh()->loadMissing('gym')),
                'summary' => $this->buildAwaitingApprovalSummary(),
                'insights' => $this->buildAwaitingApprovalInsights(),
            ], 202);
        }

        return response()->json([
            'message' => $manualApproval ? 'Manual approval successful.' : 'Approval successful.',
            'approval' => $this->buildAwaitingApprovalDetail($user->fresh()->loadMissing('gym')),
            'summary' => $this->buildAwaitingApprovalSummary(),
            'insights' => $this->buildAwaitingApprovalInsights(),
        ]);
    }

    public function apiRejectAwaitingApproval(Request $request, User $user): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($this->isRemoteGymUser($user)) {
            throw ValidationException::withMessages([
                'reason' => 'Remote tenant accounts are managed on their hosting node.',
            ]);
        }

        $notes = trim((string) ($validated['notes'] ?? ''));
        $existingNotes = trim((string) ($user->notes ?? ''));
        $decisionNote = 'Rejected during approval review: ' . trim((string) $validated['reason']);
        if ($notes !== '') {
            $decisionNote .= ' Notes: ' . $notes;
        }

        // Deleted before the note is written, so someone whose payments could
        // not be stopped is not left with a note saying they were rejected.
        try {
            $this->softDeleteUser($user);
        } catch (MemberBillingStillActiveException $e) {
            throw ValidationException::withMessages(['reason' => $e->forSoftwareAdmin((int) $user->id)]);
        }

        $user->forceFill([
            'notes' => trim($existingNotes . "\n" . $decisionNote),
        ])->save();

        return response()->json([
            'message' => 'User rejected.',
            'summary' => $this->buildAwaitingApprovalSummary(),
            'insights' => $this->buildAwaitingApprovalInsights(),
        ]);
    }

    public function apiBulkAwaitingApprovals(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'action' => ['required', Rule::in(['approve_ready', 'reject', 'manual_review'])],
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
            'reason' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $users = $this->awaitingApprovalQuery()
            ->whereIn('id', $validated['ids'])
            ->get();

        $approved = 0;
        $rejected = 0;
        $manual = 0;
        $skipped = 0;
        $skippedReasons = [];
        $queuedMessages = [];

        foreach ($users as $user) {
            $requiresManual = $this->awaitingApprovalRequiresManualReview($user);

            if ($validated['action'] === 'approve_ready') {
                if ($requiresManual || $this->awaitingApprovalRisk($user, $requiresManual)['level'] !== 'low') {
                    $skipped++;
                    continue;
                }

                // One signup that cannot be approved must not stop the rest:
                // the ones before it in the list are already approved.
                try {
                    $queuedMessage = $this->approveAwaitingApprovalUserForApi($request, $user, false, (string) ($validated['notes'] ?? ''));
                } catch (ValidationException $e) {
                    $skipped++;
                    $skippedReasons[] = [
                        'id' => (int) $user->id,
                        'name' => $this->adminUserLabel($user),
                        'reason' => (string) (collect($e->errors())->flatten()->first() ?? $e->getMessage()),
                    ];
                    continue;
                }
                if ($queuedMessage !== null) {
                    $queuedMessages[] = $queuedMessage;
                    continue;
                }
                $approved++;
                continue;
            }

            if ($validated['action'] === 'reject') {
                if (trim((string) ($validated['reason'] ?? '')) === '') {
                    throw ValidationException::withMessages([
                        'reason' => 'A rejection reason is required.',
                    ]);
                }

                if ($this->isRemoteGymUser($user)) {
                    $skipped++;
                    continue;
                }

                try {
                    $this->softDeleteUser($user);
                } catch (MemberBillingStillActiveException $e) {
                    $skipped++;
                    $skippedReasons[] = [
                        'id' => (int) $user->id,
                        'name' => $this->adminUserLabel($user),
                        'reason' => $e->forSoftwareAdmin((int) $user->id),
                    ];
                    continue;
                }
                $rejected++;
                continue;
            }

            if ($requiresManual) {
                $manual++;
            } else {
                $skipped++;
            }
        }

        $message = match ($validated['action']) {
            'approve_ready' => "Approved {$approved} ready signup" . ($approved === 1 ? '.' : 's.'),
            'reject' => "Rejected {$rejected} signup" . ($rejected === 1 ? '.' : 's.'),
            default => "{$manual} signup" . ($manual === 1 ? ' is' : 's are') . ' already marked for manual review.',
        };
        if ($skippedReasons !== []) {
            $message = $validated['action'] === 'approve_ready'
                ? $this->notApprovedMessage($message, $skippedReasons)
                : $this->keptForBillingMessage($message, $skippedReasons);
        }
        if ($queuedMessages !== []) {
            $queuedCount = count($queuedMessages);
            $message .= ' ' . ($queuedCount === 1
                ? $queuedMessages[0]
                : "{$queuedCount} signups are not approved yet. Their gyms' hosting nodes did not accept the approval, so each one is queued and will be sent again automatically.");
        }

        return response()->json([
            'message' => $message,
            'approved_count' => $approved,
            'queued_count' => count($queuedMessages),
            'rejected_count' => $rejected,
            'manual_count' => $manual,
            'skipped_count' => $skipped,
            'skipped' => $skippedReasons,
            'summary' => $this->buildAwaitingApprovalSummary(),
            'insights' => $this->buildAwaitingApprovalInsights(),
        ]);
    }

    public function apiExportAwaitingApprovals(Request $request): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $query = $this->awaitingApprovalQuery();
        $this->applyAwaitingApprovalFilters($request, $query);
        $this->applyAwaitingApprovalSort($request, $query);

        return new StreamedResponse(function () use ($query): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Name', 'Email', 'Role', 'Gym', 'Plan', 'Status', 'Risk', 'Submitted']);

            $query->get()->each(function (User $user) use ($handle): void {
                $row = $this->buildApprovalRequestResource($user);
                // Names, emails and gym names come from the signup form.
                fputcsv($handle, CsvCell::row([
                    $row['user']['name'],
                    $row['user']['email'],
                    $row['role_label'],
                    $row['gym']['name'] ?? '-',
                    $row['gym']['plan_name'] ?? 'Not assigned',
                    $row['status_label'],
                    $row['risk_label'],
                    $row['submitted_label'],
                ]));
            });

            fclose($handle);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="awaiting-approvals-' . now()->toDateString() . '.csv"',
        ]);
    }

    public function approveReadyAwaitingApproval(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        if (!Schema::hasColumn('users', 'approved_at')) {
            return redirect()->route('admin.users.index')
                ->with('error', 'User approval is not installed in the database yet. Please run: php artisan migrate');
        }

        $actingAdminId = is_numeric($request->user()?->id) ? (int) $request->user()->id : null;
        $readyUsers = User::query()
            ->with('gym.serverNode')
            ->awaitingApproval()
            ->where(function ($query): void {
                $query
                    ->where('role', '!=', User::ROLE_GYM_OWNER)
                    ->orWhereNotNull('onboarding_checkout_completed_at');
            })
            ->get();

        $approved = 0;
        $skipped = 0;

        foreach ($readyUsers as $user) {
            if ($this->isRemoteGymUser($user)) {
                $skipped++;
                continue;
            }

            $user->update([
                'approved_at' => now(),
                'approved_by' => $actingAdminId,
                'is_active' => true,
            ]);

            $approved++;
        }

        $message = $approved === 1
            ? 'Approved 1 ready signup.'
            : "Approved {$approved} ready signups.";

        $redirect = redirect()->route('admin.users.awaiting-approval')
            ->with('success', $message);

        if ($skipped > 0) {
            $redirect->with('warning', "{$skipped} remote signup(s) were skipped and still need individual review.");
        }

        return $redirect;
    }

    private function applyAwaitingApprovalFilters(Request $request, mixed $query): void
    {
        if ($search = trim($this->scalarInput($request, 'q') ?: $this->scalarInput($request, 'search'))) {
            $query->where(function ($inner) use ($search): void {
                $inner
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhereHas('gym', function ($gymQuery) use ($search): void {
                        $gymQuery->where('name', 'like', "%{$search}%");
                    });
            });
        }

        $role = $this->scalarInput($request, 'role', '');
        if ($role === 'staff') {
            $query->whereIn('role', self::STAFF_ROLES);
        } elseif (in_array($role, [
            User::ROLE_GYM_OWNER,
            User::ROLE_GYM_COACH,
            User::ROLE_GYM_MANAGER,
            User::ROLE_GYM_FRONT_DESK,
            User::ROLE_SOFTWARE_ADMIN,
        ], true)) {
            $query->where('role', $role);
        }

        $gymId = $request->input('gym_id');
        if (is_numeric($gymId)) {
            $query->where('gym_id', (int) $gymId);
        }

        $status = $this->scalarInput($request, 'status', '');
        if (in_array($status, ['manual_review', 'needs_manual_review'], true)) {
            $query
                ->where('role', User::ROLE_GYM_OWNER)
                ->whereNull('onboarding_checkout_completed_at');
        } elseif (in_array($status, ['ready', 'ready_to_approve'], true)) {
            $query->where(function ($inner): void {
                $inner
                    ->where('role', '!=', User::ROLE_GYM_OWNER)
                    ->orWhereNotNull('onboarding_checkout_completed_at');
            });
        }

        $risk = $this->scalarInput($request, 'risk', '');
        if ($risk === 'low') {
            $query->where(function ($inner): void {
                $inner
                    ->where('role', '!=', User::ROLE_GYM_OWNER)
                    ->orWhereNotNull('onboarding_checkout_completed_at');
            });
        } elseif (in_array($risk, ['medium', 'high'], true)) {
            $query
                ->where('role', User::ROLE_GYM_OWNER)
                ->whereNull('onboarding_checkout_completed_at');
        }
    }

    private function applyAwaitingApprovalSort(Request $request, mixed $query): void
    {
        match ($this->scalarInput($request, 'sort', 'newest')) {
            'oldest', 'longest_waiting' => $query->orderBy('created_at')->orderBy('name'),
            'name' => $query->orderBy('name')->orderByDesc('created_at'),
            'risk', 'highest_risk' => $query
                ->orderByRaw(
                    'CASE WHEN role = ? AND onboarding_checkout_completed_at IS NULL THEN 0 ELSE 1 END',
                    [User::ROLE_GYM_OWNER]
                )
                ->orderByDesc('created_at'),
            default => $query->orderByDesc('created_at')->orderBy('name'),
        };
    }

    private function buildAdminAwaitingApprovalPayload(Request $request, mixed $users, mixed $gyms): array
    {
        $pendingUsers = User::query()
            ->awaitingApproval()
            ->get(['id', 'role', 'created_at', 'onboarding_checkout_completed_at']);
        $totalPending = $pendingUsers->count();
        $manualReview = $pendingUsers
            ->filter(fn (User $user): bool => $this->awaitingApprovalRequiresManualReview($user))
            ->count();
        $readyToApprove = max(0, $totalPending - $manualReview);
        $avgWaitSeconds = $totalPending > 0
            ? (int) round($pendingUsers->avg(fn (User $user) => max(0, $user->created_at?->diffInSeconds(now()) ?? 0)))
            : null;

        $rows = $users->getCollection()
            ->map(fn (User $user): array => $this->buildAwaitingApprovalRow($user))
            ->values()
            ->all();

        return [
            'meta' => [
                'title' => 'Awaiting Approval',
                'subtitle' => 'New signups are waiting for a system admin to review and approve.',
                'badge' => $totalPending > 0 ? "{$totalPending} pending" : 'All clear',
            ],
            'routes' => [
                'index' => route('admin.users.awaiting-approval', absolute: false),
                'allUsers' => route('admin.users.index', absolute: false),
                'approveReady' => url('/admin/users/awaiting-approval/approve-ready'),
                'export' => route('admin.users.awaiting-approval', array_filter([
                    'search' => $request->input('search'),
                    'role' => $request->input('role'),
                    'gym_id' => $request->input('gym_id'),
                    'status' => $request->input('status'),
                    'sort' => $request->input('sort'),
                    'export' => 'csv',
                ], fn ($value): bool => $value !== null && $value !== ''), false),
                'history' => route('admin.users.index', ['status' => 'active'], false),
            ],
            'api' => [
                'index' => url('/api/super-admin/approvals'),
                'summary' => url('/api/super-admin/approvals/summary'),
                'insights' => url('/api/super-admin/approvals/insights'),
                'gyms' => url('/api/super-admin/gyms/options'),
                'bulk' => url('/api/super-admin/approvals/bulk'),
                'export' => url('/api/super-admin/approvals/export'),
            ],
            'filters' => [
                'search' => $this->scalarInput($request, 'search'),
                'role' => $this->scalarInput($request, 'role', ''),
                'gym_id' => $this->scalarInput($request, 'gym_id', ''),
                'status' => $this->scalarInput($request, 'status', ''),
                'risk' => $this->scalarInput($request, 'risk', ''),
                'sort' => $this->scalarInput($request, 'sort', 'newest'),
                'per_page' => (int) $users->perPage(),
            ],
            'filterOptions' => [
                'roles' => [
                    ['value' => '', 'label' => 'All Roles'],
                    ['value' => User::ROLE_GYM_OWNER, 'label' => 'Gym Owner'],
                    ['value' => User::ROLE_GYM_COACH, 'label' => 'Coach'],
                    ['value' => User::ROLE_GYM_MANAGER, 'label' => 'Manager'],
                    ['value' => User::ROLE_GYM_FRONT_DESK, 'label' => 'Front Desk'],
                    ['value' => User::ROLE_SOFTWARE_ADMIN, 'label' => 'Software Admin'],
                ],
                'gyms' => $gyms->map(fn (Gym $gym): array => [
                    'value' => (string) $gym->id,
                    'label' => $gym->name,
                ])->values()->all(),
                'statuses' => [
                    ['value' => '', 'label' => 'All Status'],
                    ['value' => 'pending_review', 'label' => 'Pending Review'],
                    ['value' => 'ready', 'label' => 'Ready to Approve'],
                    ['value' => 'manual_review', 'label' => 'Manual Review'],
                ],
                'risks' => [
                    ['value' => '', 'label' => 'All Risk'],
                    ['value' => 'low', 'label' => 'Low Risk'],
                    ['value' => 'medium', 'label' => 'Medium Risk'],
                    ['value' => 'high', 'label' => 'High Risk'],
                ],
                'sorts' => [
                    ['value' => 'newest', 'label' => 'Newest First'],
                    ['value' => 'oldest', 'label' => 'Oldest First'],
                    ['value' => 'name', 'label' => 'Name'],
                    ['value' => 'risk', 'label' => 'Highest Risk'],
                    ['value' => 'longest_waiting', 'label' => 'Longest Waiting'],
                ],
            ],
            'metrics' => [
                [
                    'id' => 'totalPending',
                    'label' => 'Total Pending',
                    'value' => number_format($totalPending),
                    'caption' => 'Signups awaiting review',
                    'tone' => 'blue',
                    'icon' => 'users',
                ],
                [
                    'id' => 'manualReview',
                    'label' => 'Manual Review',
                    'value' => number_format($manualReview),
                    'caption' => 'Require manual approval',
                    'tone' => 'orange',
                    'icon' => 'clipboard',
                ],
                [
                    'id' => 'readyToApprove',
                    'label' => 'Ready to Approve',
                    'value' => number_format($readyToApprove),
                    'caption' => 'Auto-ready for approval',
                    'tone' => 'green',
                    'icon' => 'check',
                ],
                [
                    'id' => 'avgWaitTime',
                    'label' => 'Avg Wait Time',
                    'value' => $this->formatAwaitingApprovalDuration($avgWaitSeconds),
                    'caption' => 'Average pending time',
                    'tone' => 'purple',
                    'icon' => 'clock',
                ],
            ],
            'insights' => [
                ['label' => "Today's Pending", 'value' => number_format(User::query()->awaitingApproval()->whereDate('created_at', today())->count())],
                ['label' => 'Approved Today', 'value' => number_format(User::query()->whereDate('approved_at', today())->count())],
                ['label' => 'Rejected Today', 'value' => number_format(User::onlyTrashed()->whereDate('deleted_at', today())->count())],
            ],
            'quickActions' => [
                'readyCount' => $readyToApprove,
                'manualCount' => $manualReview,
            ],
            'table' => [
                'rows' => $rows,
                'total' => (int) $users->total(),
                'from' => (int) ($users->firstItem() ?? 0),
                'to' => (int) ($users->lastItem() ?? 0),
                'emptyState' => [
                    'title' => 'No users awaiting approval',
                    'description' => 'New signups will appear here until approved.',
                ],
            ],
            'pagination' => [
                'currentPage' => (int) $users->currentPage(),
                'lastPage' => (int) $users->lastPage(),
                'perPage' => (int) $users->perPage(),
                'total' => (int) $users->total(),
                'prevUrl' => $users->previousPageUrl(),
                'nextUrl' => $users->nextPageUrl(),
                'pages' => $this->paginationWindow($users),
            ],
        ];
    }

    private function buildAwaitingApprovalRow(User $user): array
    {
        $requiresManualApproval = $this->awaitingApprovalRequiresManualReview($user);
        $displayName = $this->adminUserDisplayName($user);
        $risk = $this->awaitingApprovalRisk($user, $requiresManualApproval);
        $status = $this->awaitingApprovalStatus($user, $requiresManualApproval);
        $flags = $this->awaitingApprovalFlags($user, $requiresManualApproval);

        return [
            'id' => (int) $user->id,
            'name' => $displayName,
            'email' => (string) $user->email,
            'phone' => $user->phone,
            'initials' => $this->adminUserInitials($displayName),
            'avatarTone' => $this->adminUserAvatarTone($user->id),
            'role' => [
                'key' => (string) $user->role,
                'label' => $this->awaitingApprovalRoleLabel((string) $user->role),
                'tone' => $this->awaitingApprovalRoleTone((string) $user->role),
            ],
            'gym' => $user->gym ? [
                'id' => (int) $user->gym->id,
                'name' => $user->gym->name,
                'url' => route('admin.gyms.show', $user->gym->slug ?: $user->gym->id, false),
                'plan' => $this->awaitingApprovalPlanLabel($user, $requiresManualApproval),
            ] : [
                'id' => null,
                'name' => '-',
                'url' => null,
                'plan' => $requiresManualApproval ? 'No package selected' : 'Not assigned',
            ],
            'submitted' => [
                'date' => $user->created_at?->format('M d, Y') ?? '',
                'relative' => $this->formatAdminUserRelativeTime($user->created_at),
                'iso' => $user->created_at?->toIso8601String(),
            ],
            'status' => $status,
            'risk' => $risk,
            'flags' => $flags,
            'actions' => [
                'view' => route('admin.users.show', $user, false),
                'detail' => url('/api/super-admin/approvals/' . $user->id),
                'reject' => url('/api/super-admin/approvals/' . $user->id . '/reject'),
                'primary' => [
                    'label' => $requiresManualApproval ? 'Manual Review' : 'Approve',
                    'url' => url('/api/super-admin/approvals/' . $user->id . '/approve'),
                    'method' => 'POST',
                    'manualApproval' => $requiresManualApproval,
                    'confirm' => $requiresManualApproval
                        ? 'Approve this gym owner without package selection and card setup?'
                        : null,
                ],
            ],
        ];
    }

    private function awaitingApprovalQuery(): mixed
    {
        return User::query()
            ->with([
                // server_node_id is needed by isRemoteGymUser(). Without it the
                // bulk actions took every gym for one hosted on this node.
                // uuid is what the hosting node finds the gym by when a remote
                // owner is approved.
                'gym:id,uuid,name,slug,server_node_id,gym_package_id,subscription_status,trial_ends_at,subscription_ends_at,settings',
            ])
            ->awaitingApproval();
    }

    private function buildAwaitingApprovalApiPayload(Request $request, mixed $users): array
    {
        return [
            'data' => $users->getCollection()
                ->map(fn (User $user): array => $this->buildApprovalRequestResource($user))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => (int) $users->currentPage(),
                'per_page' => (int) $users->perPage(),
                'total' => (int) $users->total(),
                'last_page' => (int) $users->lastPage(),
                'from' => (int) ($users->firstItem() ?? 0),
                'to' => (int) ($users->lastItem() ?? 0),
            ],
            'summary' => $this->buildAwaitingApprovalSummary(),
            'insights' => $this->buildAwaitingApprovalInsights(),
            'filter_options' => $this->buildAwaitingApprovalApiFilterOptions(),
            'filters' => [
                'q' => $this->scalarInput($request, 'q') ?: $this->scalarInput($request, 'search'),
                'role' => $this->scalarInput($request, 'role', ''),
                'gym_id' => $this->scalarInput($request, 'gym_id', ''),
                'status' => $this->scalarInput($request, 'status', ''),
                'risk' => $this->scalarInput($request, 'risk', ''),
                'sort' => $this->scalarInput($request, 'sort', 'newest'),
                'page' => (int) $users->currentPage(),
                'per_page' => (int) $users->perPage(),
            ],
            'routes' => [
                'index' => route('admin.users.awaiting-approval', absolute: false),
                'history' => route('admin.users.index', ['status' => 'active'], false),
            ],
        ];
    }

    private function buildAwaitingApprovalSummary(): array
    {
        $pendingUsers = User::query()
            ->awaitingApproval()
            ->get(['id', 'role', 'created_at', 'onboarding_checkout_completed_at']);
        $totalPending = $pendingUsers->count();
        $manualReview = $pendingUsers
            ->filter(fn (User $user): bool => $this->awaitingApprovalRequiresManualReview($user))
            ->count();
        $avgWaitSeconds = $totalPending > 0
            ? (int) round($pendingUsers->avg(fn (User $user) => max(0, $user->created_at?->diffInSeconds(now()) ?? 0)))
            : null;

        return [
            'total_pending' => $totalPending,
            'manual_review' => $manualReview,
            'ready_to_approve' => max(0, $totalPending - $manualReview),
            'avg_wait_time' => $this->formatAwaitingApprovalDuration($avgWaitSeconds),
        ];
    }

    private function buildAwaitingApprovalInsights(): array
    {
        return [
            'todays_pending' => User::query()->awaitingApproval()->whereDate('created_at', today())->count(),
            'approved_today' => User::query()->whereDate('approved_at', today())->count(),
            'rejected_today' => User::onlyTrashed()->whereDate('deleted_at', today())->count(),
        ];
    }

    private function buildAwaitingApprovalApiFilterOptions(): array
    {
        return [
            'roles' => [
                ['value' => '', 'label' => 'All Roles'],
                ['value' => User::ROLE_GYM_OWNER, 'label' => 'Gym Owner'],
                ['value' => User::ROLE_GYM_COACH, 'label' => 'Coach'],
                ['value' => 'staff', 'label' => 'Staff'],
                ['value' => User::ROLE_SOFTWARE_ADMIN, 'label' => 'Admin'],
            ],
            'gyms' => $this->awaitingApprovalGymOptions()
                ->map(fn (array $gym): array => [
                    'id' => $gym['value'],
                    'name' => $gym['label'],
                    'value' => $gym['value'],
                    'label' => $gym['label'],
                ])
                ->values()
                ->all(),
            'statuses' => [
                ['value' => '', 'label' => 'All Status'],
                ['value' => 'pending_review', 'label' => 'Pending Review'],
                ['value' => 'manual_review', 'label' => 'Manual Review'],
                ['value' => 'ready_to_approve', 'label' => 'Ready to Approve'],
            ],
            'risks' => [
                ['value' => '', 'label' => 'All Risk'],
                ['value' => 'low', 'label' => 'Low Risk'],
                ['value' => 'medium', 'label' => 'Medium Risk'],
                ['value' => 'high', 'label' => 'High Risk'],
            ],
            'sorts' => [
                ['value' => 'newest', 'label' => 'Newest First'],
                ['value' => 'oldest', 'label' => 'Oldest First'],
                ['value' => 'highest_risk', 'label' => 'Highest Risk'],
                ['value' => 'longest_waiting', 'label' => 'Longest Waiting'],
            ],
            'rows_per_page' => [5, 10, 25, 50],
        ];
    }

    private function awaitingApprovalGymOptions(): mixed
    {
        return Gym::query()
            ->whereHas('users', fn ($query) => $query->awaitingApproval())
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Gym $gym): array => [
                'value' => (string) $gym->id,
                'label' => $gym->name,
            ]);
    }

    private function buildApprovalRequestResource(User $user): array
    {
        $row = $this->buildAwaitingApprovalRow($user);
        $requiresManualApproval = $this->awaitingApprovalRequiresManualReview($user);

        return [
            'id' => $row['id'],
            'user' => [
                'id' => $row['id'],
                'name' => $row['name'],
                'email' => $row['email'],
                'phone' => $row['phone'],
                'avatar_url' => null,
                'initials' => $row['initials'],
                'avatar_tone' => $row['avatarTone'],
            ],
            'role' => $row['role']['key'],
            'role_label' => $row['role']['label'],
            'role_tone' => $row['role']['tone'],
            'gym' => $user->gym ? [
                'id' => (int) $user->gym->id,
                'name' => $user->gym->name,
                'url' => $row['gym']['url'],
                'plan_name' => $row['gym']['plan'],
                'package_selected' => !$requiresManualApproval,
            ] : null,
            'submitted_at' => $row['submitted']['iso'],
            'submitted_label' => $row['submitted']['date'],
            'submitted_relative' => $row['submitted']['relative'],
            'status' => $row['status']['key'],
            'status_label' => $row['status']['label'],
            'status_tone' => $row['status']['tone'],
            'risk_level' => $row['risk']['level'],
            'risk_label' => $row['risk']['label'],
            'risk_tone' => $row['risk']['tone'],
            'flags' => $row['flags'],
            'onboarding_completed' => $user->onboarding_completed_at !== null || $user->onboarding_checkout_completed_at !== null,
            'email_verified' => $user->email_verified_at !== null,
            'phone_verified' => $user->phone_verified_at !== null,
            'billing_method_selected' => $user->stripe_payment_method_id !== null || $user->onboarding_checkout_completed_at !== null,
            'actions' => $row['actions'],
        ];
    }

    private function buildAwaitingApprovalDetail(User $user): array
    {
        $resource = $this->buildApprovalRequestResource($user);
        $requiresManualApproval = $this->awaitingApprovalRequiresManualReview($user);
        $duplicateGymName = false;

        if ($user->gym?->name) {
            $duplicateGymName = Gym::query()
                ->where('name', $user->gym->name)
                ->when($user->gym->id, fn ($query) => $query->where('id', '!=', $user->gym->id))
                ->exists();
        }

        $checklist = [
            'package_selected' => [
                'label' => 'Package selected',
                'passed' => !$requiresManualApproval,
            ],
            'owner_details_completed' => [
                'label' => 'Owner details completed',
                'passed' => trim((string) $user->name) !== '' && trim((string) $user->email) !== '',
            ],
            'gym_profile_completed' => [
                'label' => 'Gym profile completed',
                'passed' => $user->gym !== null && trim((string) $user->gym->name) !== '',
            ],
            'email_verified' => [
                'label' => 'Email verified',
                'passed' => $user->email_verified_at !== null,
            ],
            'payment_method_selected' => [
                'label' => 'Payment method selected',
                'passed' => $user->stripe_payment_method_id !== null || $user->onboarding_checkout_completed_at !== null,
            ],
            'no_duplicate_gym_conflict' => [
                'label' => 'No duplicate gym conflict',
                'passed' => !$duplicateGymName,
            ],
        ];

        return [
            ...$resource,
            'package_selected' => !$requiresManualApproval,
            'package_name' => $resource['gym']['plan_name'] ?? null,
            'onboarding_status' => $user->onboarding_checkout_completed_at ? 'Checkout completed' : 'Incomplete onboarding',
            'signup_date' => $user->created_at?->format('M d, Y g:i A'),
            'ip_address' => $user->last_login_ip,
            'country' => $user->country,
            'admin_notes' => $user->notes,
            'checklist' => $checklist,
            'audit_history' => [
                [
                    'label' => 'Signup created',
                    'timestamp' => $user->created_at?->toIso8601String(),
                    'description' => $user->created_at?->format('M d, Y g:i A'),
                ],
            ],
            'actions' => [
                ...$resource['actions'],
                'approve' => [
                    'url' => url('/api/super-admin/approvals/' . $user->id . '/approve'),
                    'mode' => $requiresManualApproval ? 'manual' : 'standard',
                ],
                'reject' => [
                    'url' => url('/api/super-admin/approvals/' . $user->id . '/reject'),
                ],
            ],
        ];
    }

    /**
     * Approve one signup. Returns null once the user is approved, or the
     * message to show when the gym's hosting node did not accept the approval
     * and it was only queued for another try. In that case nothing is written
     * here: the owner is still unapproved on the node, so they stay in the
     * Awaiting Approval list until an approval gets through.
     */
    private function approveAwaitingApprovalUserForApi(Request $request, User $user, bool $manualApproval, string $notes = ''): ?string
    {
        if ($user->approved_at !== null) {
            return null;
        }

        $actingAdminId = is_numeric($request->user()?->id) ? (int) $request->user()->id : null;

        if ($this->isRemoteGymUser($user)) {
            if (!$user->isGymOwner()) {
                throw ValidationException::withMessages([
                    'user' => 'Remote tenant accounts are managed on their hosting node.',
                ]);
            }

            $payload = [];
            if (is_string($user->uuid) && trim($user->uuid) !== '') {
                $payload['owner_uuid'] = trim($user->uuid);
            } elseif (trim((string) $user->email) !== '') {
                $payload['owner_email'] = mb_strtolower(trim((string) $user->email));
            }
            if ($actingAdminId !== null) {
                $payload['approved_by'] = $actingAdminId;
            }

            $result = app(AdminGymOwnerClusterService::class)->performAction($user->gym, 'approve', $payload);
            if (!($result['success'] ?? false) && !($result['queued'] ?? false)) {
                throw ValidationException::withMessages([
                    'user' => (string) ($result['message'] ?? 'Could not approve the remote gym owner.'),
                ]);
            }

            if (($result['queued'] ?? false) === true) {
                $message = $this->adminUserLabel($user) . ' is not approved yet. The gym\'s hosting node did not accept the approval, so it is queued and will be sent again automatically.';
                if (is_numeric($result['queued_job_id'] ?? null)) {
                    $message .= ' Queue job #' . (int) $result['queued_job_id'] . '.';
                }

                return $message;
            }
        }

        $updateData = [
            'approved_at' => now(),
            'approved_by' => $actingAdminId,
            'is_active' => true,
        ];

        if (
            $user->isGymOwner()
            && $manualApproval
            && $user->onboarding_checkout_completed_at === null
            && !in_array((string) $user->account_status, [
                User::ACCOUNT_STATUS_ONBOARDING,
                User::ACCOUNT_STATUS_ACTIVE_TRIAL,
            ], true)
        ) {
            $updateData['account_status'] = User::ACCOUNT_STATUS_PRE_ONBOARDING;
        }

        if (trim($notes) !== '') {
            $existingNotes = trim((string) ($user->notes ?? ''));
            $updateData['notes'] = trim($existingNotes . "\nApproval note: " . trim($notes));
        }

        $user->forceFill($updateData)->save();

        return null;
    }

    private function awaitingApprovalStatus(User $user, bool $requiresManualApproval): array
    {
        if ($requiresManualApproval) {
            return [
                'key' => 'manual_review',
                'label' => 'Manual Review',
                'tone' => 'manual',
            ];
        }

        return [
            'key' => 'ready_to_approve',
            'label' => 'Ready to Approve',
            'tone' => 'ready',
        ];
    }

    private function awaitingApprovalRisk(User $user, bool $requiresManualApproval): array
    {
        if ($requiresManualApproval) {
            return [
                'level' => 'medium',
                'label' => 'Medium Risk',
                'detail' => 'No package selected',
                'tone' => 'warning',
            ];
        }

        return [
            'level' => 'low',
            'label' => 'Low Risk',
            'detail' => null,
            'tone' => 'low',
        ];
    }

    private function awaitingApprovalFlags(User $user, bool $requiresManualApproval): array
    {
        $flags = [];

        if ($requiresManualApproval) {
            $flags[] = 'No package selected';
        }

        if ($user->email_verified_at === null) {
            $flags[] = 'Email not verified';
        }

        if ($user->isGymOwner() && $user->onboarding_checkout_completed_at === null) {
            $flags[] = 'Incomplete onboarding';
        }

        return array_values(array_unique($flags));
    }

    private function awaitingApprovalRequiresManualReview(User $user): bool
    {
        return $user->isGymOwner() && $user->onboarding_checkout_completed_at === null;
    }

    private function awaitingApprovalRoleTone(string $role): string
    {
        return match ($role) {
            User::ROLE_GYM_OWNER => 'owner',
            User::ROLE_GYM_COACH, User::ROLE_GYM_MANAGER, User::ROLE_GYM_FRONT_DESK => 'coach',
            User::ROLE_SOFTWARE_ADMIN => 'admin',
            default => 'member',
        };
    }

    private function awaitingApprovalRoleLabel(string $role): string
    {
        return match ($role) {
            User::ROLE_SOFTWARE_ADMIN => 'Software Admin',
            User::ROLE_GYM_OWNER => 'Gym Owner',
            User::ROLE_GYM_MANAGER => 'Manager',
            User::ROLE_GYM_FRONT_DESK => 'Front Desk',
            User::ROLE_GYM_COACH => 'Coach',
            User::ROLE_MEMBER => 'Member',
            default => ucfirst(str_replace('_', ' ', $role)),
        };
    }

    private function awaitingApprovalPlanLabel(User $user, bool $requiresManualApproval): string
    {
        if ($requiresManualApproval) {
            return 'No package selected';
        }

        $package = $user->gym?->effectiveGymPackage();

        return $package?->name ?: 'Package selected';
    }

    private function formatAwaitingApprovalDuration(?int $seconds): string
    {
        if ($seconds === null) {
            return '0m';
        }

        if ($seconds < 60) {
            return '<1m';
        }

        $minutes = intdiv($seconds, 60);

        if ($minutes < 60) {
            return $minutes.'m';
        }

        $hours = intdiv($minutes, 60);
        $remainingMinutes = $minutes % 60;

        return $remainingMinutes > 0
            ? "{$hours}h {$remainingMinutes}m"
            : "{$hours}h";
    }

    /**
     * Approve a user who is awaiting approval.
     */
    public function approve(Request $request, User $user): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $validated = $request->validate([
            'manual_approval' => ['nullable', 'boolean'],
        ]);
        $manualApproval = (bool) ($validated['manual_approval'] ?? false);
        $actingAdminId = is_numeric($request->user()?->id) ? (int) $request->user()->id : null;

        if (!Schema::hasColumn('users', 'approved_at')) {
            return redirect()->route('admin.users.index')
                ->with('error', 'User approval is not installed in the database yet. Please run: php artisan migrate');
        }

        if ($user->approved_at !== null) {
            return redirect()->route('admin.users.awaiting-approval')
                ->with('success', 'User is already approved.');
        }

        if ($user->isGymOwner() && $user->onboarding_checkout_completed_at === null && !$manualApproval) {
            return redirect()->route('admin.users.awaiting-approval')
                ->with('error', 'Cannot approve this gym owner until package selection and card setup are complete.');
        }

        if ($this->isRemoteGymUser($user)) {
            if (!$user->isGymOwner()) {
                return redirect()->route('admin.users.awaiting-approval')
                    ->with('error', 'Remote tenant accounts are managed on their hosting node. Use the gym owner account actions on the gym page.');
            }

            $user->loadMissing('gym');
            $gym = $user->gym;
            if (!$gym) {
                return redirect()->route('admin.users.awaiting-approval')
                    ->with('error', 'Cannot approve this gym owner because the gym assignment is missing.');
            }

            $payload = [];
            if (is_string($user->uuid) && trim($user->uuid) !== '') {
                $payload['owner_uuid'] = trim($user->uuid);
            } else {
                $ownerEmail = mb_strtolower(trim((string) $user->email));
                if ($ownerEmail !== '') {
                    $payload['owner_email'] = $ownerEmail;
                }
            }
            if ($actingAdminId !== null) {
                $payload['approved_by'] = $actingAdminId;
            }

            $result = app(AdminGymOwnerClusterService::class)->performAction($gym, 'approve', $payload);
            if (!($result['success'] ?? false)) {
                return redirect()->route('admin.users.awaiting-approval')
                    ->with('error', (string) ($result['message'] ?? 'Could not approve the remote gym owner.'));
            }

            if (($result['queued'] ?? false) === true) {
                $message = (string) ($result['message'] ?? 'Hosting node is unavailable; approval was queued and will retry automatically.');
                $jobId = is_numeric($result['queued_job_id'] ?? null) ? (int) $result['queued_job_id'] : null;
                if ($jobId !== null) {
                    $message .= ' Queue job #' . $jobId . '.';
                }

                return redirect()->route('admin.users.awaiting-approval')
                    ->with('warning', $message);
            }

            $updateData = [
                'approved_at' => now(),
                'approved_by' => $actingAdminId,
                'is_active' => true,
            ];

            if (
                $manualApproval
                && $user->onboarding_checkout_completed_at === null
                && !in_array((string) $user->account_status, [
                    User::ACCOUNT_STATUS_ONBOARDING,
                    User::ACCOUNT_STATUS_ACTIVE_TRIAL,
                ], true)
            ) {
                $updateData['account_status'] = User::ACCOUNT_STATUS_PRE_ONBOARDING;
            }

            $user->update($updateData);

            return $this->redirectAfterGymOwnerApproval($user);
        }

        $updateData = [
            'approved_at' => now(),
            'approved_by' => $actingAdminId,
            'is_active' => true,
        ];

        if (
            $user->isGymOwner()
            && $manualApproval
            && $user->onboarding_checkout_completed_at === null
            && !in_array((string) $user->account_status, [
                User::ACCOUNT_STATUS_ONBOARDING,
                User::ACCOUNT_STATUS_ACTIVE_TRIAL,
            ], true)
        ) {
            $updateData['account_status'] = User::ACCOUNT_STATUS_PRE_ONBOARDING;
        }

        $user->update($updateData);

        if ($user->isGymOwner()) {
            return $this->redirectAfterGymOwnerApproval($user);
        }

        return redirect()->route('admin.users.awaiting-approval')
            ->with('success', 'User approved successfully.');
    }

    /**
     * Display the specified user.
     */
    public function show(Request $request, User $user): View|JsonResponse
    {
        $this->authorizeAdmin($request);

        $user->load(['gym.serverNode', 'activeMembership.membershipPlan', 'latestMembership.membershipPlan']);

        $payload = $this->buildAdminMemberViewPayload($request, $user);

        if ($request->expectsJson()) {
            return response()->json($payload);
        }

        return view('admin.users.show', ['memberViewPayload' => $payload]);
    }

    /**
     * Build the member-view payload for the admin user page.
     */
    private function buildAdminMemberViewPayload(Request $request, User $user): array
    {
        $payload = app(MemberViewPayload::class)->build($user, includePhotoRoute: false);

        $actingUser = $request->user();
        $isSelf = $actingUser !== null && (int) $actingUser->id === (int) $user->id;
        $isRemote = $this->isRemoteGymUser($user);
        $canEdit = ! $user->trashed() && ! $isRemote;
        $canSoftDelete = ! $user->trashed()
            && ! $isSelf
            && ! $isRemote
            && (! $user->isSoftwareAdmin() || User::query()->where('role', User::ROLE_SOFTWARE_ADMIN)->count() > 1);
        $isLocalMember = $user->role === User::ROLE_MEMBER && $user->gym_id && ! $isRemote && ! $user->trashed();

        $gym = $user->gym;
        $ownerUser = $gym?->owners()->orderBy('id')->first();
        $gymViewUrl = $gym ? route('admin.gyms.show', $gym->slug ?: $gym->id, false) : null;

        $actions = array_values(array_filter([
            $canEdit ? [
                'key' => 'edit',
                'label' => 'Edit User',
                'description' => 'Update account details',
                'tone' => 'neutral',
                'type' => 'link',
                'url' => route('admin.users.edit', $user, false),
            ] : null,
            $isLocalMember ? [
                'key' => 'reset_pin',
                'label' => 'Reset PIN',
                'description' => 'Generate new PIN',
                'tone' => 'neutral',
                'type' => 'post',
                'url' => route('admin.users.reset-pin', $user, false),
                'confirm' => 'Generate a new PIN for this member? The old PIN stops working immediately.',
                'result' => 'pin',
            ] : null,
            $isLocalMember && trim((string) $user->email) !== '' ? [
                'key' => 'send_welcome',
                'label' => 'Send Welcome Email',
                'description' => 'Send login credentials',
                'tone' => 'neutral',
                'type' => 'post',
                'url' => route('admin.users.send-welcome', $user, false),
                'confirm' => 'Email this member a new temporary password and PIN? Their current password and PIN stop working.',
                'result' => 'pin',
            ] : null,
            $canEdit && $user->is_active && ! $isSelf ? [
                'key' => 'deactivate',
                'label' => 'Deactivate Account',
                'description' => 'Temporarily disable access',
                'tone' => 'warning',
                'type' => 'post',
                'url' => route('admin.users.account-action', $user, false),
                'payload' => ['action' => 'deactivate'],
                'confirm' => 'Deactivate this account? The user cannot log in until it is activated again.',
                'reload' => true,
            ] : null,
            $canEdit && ! $user->is_active ? [
                'key' => 'activate',
                'label' => 'Activate Account',
                'description' => 'Restore access',
                'tone' => 'neutral',
                'type' => 'post',
                'url' => route('admin.users.account-action', $user, false),
                'payload' => ['action' => 'activate'],
                'reload' => true,
            ] : null,
            $canSoftDelete ? [
                'key' => 'delete',
                'label' => 'Delete User',
                'description' => 'Soft delete this account',
                'tone' => 'danger',
                'type' => 'form',
                'method' => 'DELETE',
                'url' => route('admin.users.destroy', $user, false),
                'confirm' => 'Delete this user? Their memberships end and their payments stop. The account can be restored later, but its memberships cannot.',
            ] : null,
        ]));

        $moreActions = array_values(array_filter([
            $gymViewUrl ? [
                'key' => 'view_gym',
                'label' => 'View Gym Details',
                'type' => 'link',
                'url' => $gymViewUrl,
            ] : null,
            $canEdit && $user->approved_at === null && ! $user->isSoftwareAdmin() ? [
                'key' => 'approve',
                'label' => 'Approve Account',
                'type' => 'post',
                'url' => route('admin.users.account-action', $user, false),
                'payload' => ['action' => 'approve'],
                'reload' => true,
            ] : null,
            $canEdit && $user->email_verified_at === null ? [
                'key' => 'verify_email',
                'label' => 'Mark Email Verified',
                'type' => 'post',
                'url' => route('admin.users.account-action', $user, false),
                'payload' => ['action' => 'verify_email'],
                'reload' => true,
            ] : null,
        ]));

        return $payload + [
            'context' => 'admin',
            'csrf' => csrf_token(),
            'meta' => [
                'title' => $payload['member']['name'],
                'backLabel' => 'Back to Users',
                'timezoneNote' => 'All times are shown in ' . config('app.timezone') . ' timezone.',
            ],
            'urls' => [
                'back' => route('admin.users.index', [], false),
                'edit' => $canEdit ? route('admin.users.edit', $user, false) : null,
                'photoFull' => $payload['member']['photoUrl'],
                'manageMembership' => null,
                'addMembership' => null,
            ],
            'gym' => [
                'name' => $gym ? (string) $gym->name : 'N/A (Software Admin)',
                'isPrimary' => (bool) $gym,
                'accessStatus' => ! $user->is_active
                    ? ['label' => 'Suspended', 'tone' => 'red']
                    : ($user->approved_at === null && ! $user->isSoftwareAdmin()
                        ? ['label' => 'Pending', 'tone' => 'amber']
                        : ['label' => 'Approved', 'tone' => 'green']),
                'accessSince' => $user->created_at?->format('d M Y'),
                'viewUrl' => $gymViewUrl,
            ],
            'owner' => $ownerUser ? [
                'name' => trim((string) $ownerUser->full_name) ?: (string) $ownerUser->name,
                'email' => (string) $ownerUser->email,
                'mobile' => trim((string) ($ownerUser->phone ?? '')),
            ] : null,
            'qr' => null,
            'notice' => $isRemote ? [
                'title' => 'Remote tenant account',
                'lines' => ['This account is hosted on another node. Manage it from the gym page.'],
                'actionLabel' => $gymViewUrl ? 'Open Gym' : null,
                'actionUrl' => $gymViewUrl,
            ] : null,
            'manualEmail' => null,
            'generatedPin' => session('generated_pin'),
            'actions' => $actions,
            'moreActions' => $moreActions,
        ];
    }

    /**
     * Generate a new unique PIN for a member from the admin user page.
     */
    public function resetPin(Request $request, User $user): JsonResponse|RedirectResponse
    {
        $this->authorizeAdmin($request);

        if ($user->role !== User::ROLE_MEMBER || ! $user->gym_id || $this->isRemoteGymUser($user)) {
            $message = 'PIN reset is only available for members hosted on this node.';

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $message], 422)
                : redirect()->route('admin.users.show', $user)->with('error', $message);
        }

        $pin = User::generateUniquePin($user->gym_id);
        $user->update(['pin_code' => User::encodePinForStorage($pin)]);

        return $request->expectsJson()
            ? response()->json(['success' => true, 'pin' => $pin, 'message' => 'PIN code generated successfully.'])
            : redirect()->route('admin.users.show', $user)
                ->with('generated_pin', $pin)
                ->with('success', 'PIN code generated successfully.');
    }

    /**
     * Send a member their credentials email from the admin user page.
     */
    public function sendWelcomeEmail(
        Request $request,
        User $user,
        MemberCredentialsEmailService $credentialsEmailService
    ): JsonResponse|RedirectResponse {
        $this->authorizeAdmin($request);

        if ($user->role !== User::ROLE_MEMBER || ! $user->gym_id || $this->isRemoteGymUser($user)) {
            $message = 'Welcome emails are only available for members hosted on this node.';

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $message], 422)
                : redirect()->route('admin.users.show', $user)->with('error', $message);
        }

        try {
            $result = $credentialsEmailService->send($user);
        } catch (\RuntimeException $e) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $e->getMessage()], 422)
                : redirect()->route('admin.users.show', $user)->with('error', $e->getMessage());
        }

        $message = 'Credentials email sent to ' . $result['email'] . '.';

        return $request->expectsJson()
            ? response()->json(['success' => true, 'pin' => $result['pin'], 'message' => $message])
            : redirect()->route('admin.users.show', $user)
                ->with('generated_pin', $result['pin'])
                ->with('success', $message);
    }

    /**
     * Apply a simple account action (activate, deactivate, verify email, approve).
     */
    public function accountAction(Request $request, User $user): JsonResponse|RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'action' => ['required', Rule::in(['activate', 'deactivate', 'verify_email', 'approve'])],
        ]);

        $action = (string) $validated['action'];

        $error = null;
        if ($this->isRemoteGymUser($user)) {
            $error = 'Remote tenant accounts are managed on their hosting node. Use the gym owner account actions on the gym page.';
        } elseif ($action === 'deactivate' && (int) $request->user()->id === (int) $user->id) {
            $error = 'You cannot deactivate your own account.';
        }

        if ($error !== null) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $error], 422)
                : redirect()->route('admin.users.show', $user)->with('error', $error);
        }

        $message = match ($action) {
            'activate' => 'Account activated.',
            'deactivate' => 'Account deactivated.',
            'verify_email' => 'Email marked as verified.',
            'approve' => 'Account approved.',
        };

        switch ($action) {
            case 'activate':
                $updates = ['is_active' => true];
                if ($user->approved_at === null && Schema::hasColumn('users', 'approved_at')) {
                    $updates['approved_at'] = now();
                    $updates['approved_by'] = $request->user()->id;
                }
                $user->update($updates);
                break;
            case 'deactivate':
                $user->update(['is_active' => false]);
                break;
            case 'verify_email':
                if ($user->email_verified_at === null) {
                    $user->update(['email_verified_at' => now()]);
                }
                break;
            case 'approve':
                $updates = ['is_active' => true];
                if (Schema::hasColumn('users', 'approved_at')) {
                    $updates['approved_at'] = $user->approved_at ?? now();
                    $updates['approved_by'] = $user->approved_by ?? $request->user()->id;
                }
                $user->update($updates);
                break;
        }

        return $request->expectsJson()
            ? response()->json(['success' => true, 'message' => $message])
            : redirect()->route('admin.users.show', $user)->with('success', $message);
    }

    /**
     * Show the form for editing the specified user.
     */
    public function edit(Request $request, User $user): View
    {
        $this->authorizeAdmin($request);

        $user->load(['gym', 'trainer', 'activeMembership.membershipPlan']);

        return view('admin.users.edit', [
            'adminUserEditPayload' => $this->buildAdminUserEditPayload($request, $user),
            'user' => $user,
        ]);
    }

    /**
     * Build the JSON payload for the React edit-user page.
     */
    private function buildAdminUserEditPayload(Request $request, User $user): array
    {
        $actingUser = $request->user();
        $isSelf = $actingUser !== null && (int) $actingUser->id === (int) $user->id;
        $isRemote = $this->isRemoteGymUser($user);
        $canEdit = ! $user->trashed() && ! $isRemote;
        $canDelete = ! $user->trashed()
            && ! $isSelf
            && ! $isRemote
            && (! $user->isSoftwareAdmin() || User::query()->where('role', User::ROLE_SOFTWARE_ADMIN)->count() > 1);
        $isLocalMember = $user->role === User::ROLE_MEMBER && $user->gym_id && ! $isRemote && ! $user->trashed();

        $gym = $user->gym;
        $membership = $user->activeMembership;
        $plan = $membership?->membershipPlan;
        $preferences = is_array($user->notification_preferences) ? $user->notification_preferences : [];

        $status = ['label' => 'Active', 'tone' => 'green'];
        if ($user->trashed()) {
            $status = ['label' => 'Deleted', 'tone' => 'red'];
        } elseif (! $user->is_active) {
            $status = ['label' => 'Inactive', 'tone' => 'red'];
        } elseif ($user->approved_at === null && ! $user->isSoftwareAdmin()) {
            $status = ['label' => 'Pending Approval', 'tone' => 'amber'];
        }

        $memberViewPayload = app(MemberViewPayload::class);

        $totalSpent = (float) $user->transactions()->sum('amount_paid');
        $lastCheckIn = $user->checkIns()->latest('checked_in_at')->first();
        $upcomingBooking = $user->classBookings()
            ->with('classSchedule.gymClass')
            ->whereNull('cancelled_at')
            ->whereHas('classSchedule', fn ($query) => $query->where('starts_at', '>=', now()))
            ->get()
            ->sortBy(fn ($booking) => $booking->classSchedule?->starts_at)
            ->first();
        $recentPurchase = $user->transactions()->latest('created_at')->first();
        $lastAudit = AuditLog::query()
            ->where('auditable_type', User::class)
            ->where('auditable_id', $user->id)
            ->latest()
            ->first();
        $lastEditor = $lastAudit?->user_id ? User::withTrashed()->find($lastAudit->user_id) : null;

        $failedLoginAttempts = LoginAttempt::query()
            ->where('user_id', $user->id)
            ->where(fn ($query) => $query->where('status', 'failed')->orWhere('type', LoginAttempt::TYPE_FAILED))
            ->where('created_at', '>=', now()->subDays(30))
            ->count();

        $activeDevices = null;
        if (config('session.driver') === 'database' && Schema::hasTable('sessions')) {
            $activeDevices = DB::table('sessions')->where('user_id', $user->id)->count();
        }

        $trainers = $user->gym_id
            ? User::query()
                ->where('gym_id', $user->gym_id)
                ->where('role', User::ROLE_GYM_COACH)
                ->orderBy('name')
                ->get(['id', 'name', 'first_name', 'last_name'])
                ->map(fn (User $trainer) => [
                    'id' => (int) $trainer->id,
                    'name' => $memberViewPayload->displayName($trainer),
                ])
                ->values()
                ->all()
            : [];

        $plans = $user->gym_id
            ? MembershipPlan::query()
                ->where('gym_id', $user->gym_id)
                ->orderBy('name')
                ->get(['id', 'name', 'billing_period', 'price', 'currency', 'audience'])
                ->map(fn (MembershipPlan $option) => [
                    'id' => (int) $option->id,
                    // This list is not filtered by gender, so a plan sold to
                    // women or men only says so in the option itself. Support
                    // staff need to see that before they pick one.
                    'name' => $option->isGendered()
                        ? $option->name . ' (' . $option->audienceLabel() . ')'
                        : (string) $option->name,
                    'billingPeriod' => (string) ($option->billing_period ?? ''),
                    'audience' => (string) $option->audience,
                    'audienceLabel' => $option->audienceLabel(),
                ])
                ->values()
                ->all()
            : [];

        $formatDate = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->format('d M Y') : null;
        $formatDateTime = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->format('d M Y, g:i A') : null;

        $recentBookings = $user->classBookings()
            ->with('classSchedule.gymClass')
            ->latest('booked_at')
            ->limit(5)
            ->get()
            ->map(fn (\App\Models\ClassBooking $booking) => [
                'id' => (int) $booking->id,
                'title' => (string) ($booking->classSchedule?->gymClass?->name ?? 'Class booking'),
                'time' => $formatDateTime($booking->classSchedule?->starts_at ?? $booking->booked_at),
                'status' => ucwords(str_replace('_', ' ', (string) $booking->status)),
            ])
            ->values()
            ->all();

        $recentPurchases = $user->transactions()
            ->latest('created_at')
            ->limit(5)
            ->get()
            ->map(fn (\App\Models\Transaction $transaction) => [
                'id' => (int) $transaction->id,
                'title' => (string) ($transaction->transaction_number ?: ('Transaction #' . $transaction->id)),
                'time' => $formatDateTime($transaction->created_at),
                'amount' => '£' . number_format((float) $transaction->total_amount, 2),
                'status' => ucwords(str_replace('_', ' ', (string) $transaction->payment_status)),
            ])
            ->values()
            ->all();

        $smsOptedIn = $user->sms_consent_given_at !== null && $user->sms_opted_out_at === null;

        return [
            'csrf' => csrf_token(),
            'user' => [
                'id' => (int) $user->id,
                'name' => $memberViewPayload->displayName($user),
                'initials' => strtoupper(mb_substr(trim((string) $user->first_name) !== '' ? (string) $user->first_name : (string) $user->name, 0, 1)
                    . mb_substr((string) $user->last_name, 0, 1)),
                'photoUrl' => $user->photo_url ?: $user->avatar_url,
                'status' => $status,
                'roleLabel' => (string) $user->role_display,
                'memberId' => trim((string) ($user->member_number ?? '')) !== '' ? (string) $user->member_number : ('#' . $user->id),
                'idLabel' => $user->role === User::ROLE_MEMBER ? 'Member ID' : 'User ID',
                'gymName' => $gym ? (string) $gym->name : 'No Gym (for Software Admin)',
                'joinedAt' => $formatDate($user->created_at),
                'joinedAgo' => $user->created_at?->diffForHumans(),
                'emailVerified' => $user->email_verified_at !== null,
                'emailVerifiedAt' => $formatDate($user->email_verified_at),
                'isSelf' => $isSelf,
                'isRemote' => $isRemote,
                'trashed' => $user->trashed(),
                'canEdit' => $canEdit,
                'canDelete' => $canDelete,
                'isLocalMember' => $isLocalMember,
            ],
            'stats' => [
                'checkIns' => $user->checkIns()->count(),
                'bookings' => $user->classBookings()->count(),
                'purchases' => $user->transactions()->count(),
                'totalSpent' => '£' . number_format($totalSpent, 2),
            ],
            'form' => [
                'name' => (string) $user->name,
                'first_name' => (string) ($user->first_name ?? ''),
                'last_name' => (string) ($user->last_name ?? ''),
                'email' => (string) $user->email,
                'phone' => (string) ($user->phone ?? ''),
                'date_of_birth' => $user->date_of_birth?->format('Y-m-d') ?? '',
                // The options below use the gym's spelling, "Male"/"Female".
                // This screen used to save lowercase, so match either case or
                // the select lands on "Not specified" for those members.
                'gender' => in_array(strtolower(trim((string) ($user->gender ?? ''))), ['male', 'female'], true)
                    ? ucfirst(strtolower(trim((string) $user->gender)))
                    : '',
                'role' => (string) $user->role,
                'gym_id' => $user->gym_id ? (string) $user->gym_id : '',
                'trainer_id' => $user->trainer_id ? (string) $user->trainer_id : '',
                'address_line_1' => (string) ($user->address_line_1 ?? ''),
                'address_line_2' => (string) ($user->address_line_2 ?? ''),
                'city' => (string) ($user->city ?? ''),
                'postcode' => (string) ($user->postcode ?? ''),
                // Blank when the member never gave a country. The form posts
                // this back on every save, so a filled-in default here was
                // being stored as the member's country.
                'country' => (string) ($user->country ?? ''),
                'emergency_contact_name' => (string) ($user->emergency_contact_name ?? ''),
                'emergency_contact_phone' => (string) ($user->emergency_contact_phone ?? ''),
                'emergency_contact_relationship' => (string) ($user->emergency_contact_relationship ?? ''),
                'preferred_contact_method' => (string) ($preferences['preferred_contact_method'] ?? 'email'),
                'transactional_consent' => (bool) ($preferences['transactional_opt_in'] ?? false),
                'marketing_consent' => (bool) ($preferences['marketing_opt_in'] ?? false),
                'sms_consent' => $smsOptedIn,
                'push_consent' => (bool) ($preferences['push_opt_in'] ?? false),
                'is_active' => (bool) $user->is_active,
                'email_verified' => $user->email_verified_at !== null,
                'notes' => (string) ($user->notes ?? ''),
                'membership_plan_id' => $membership?->membership_plan_id ? (string) $membership->membership_plan_id : '',
                'membership_status' => (string) ($membership?->status ?? ''),
                'membership_start_date' => $membership?->start_date?->format('Y-m-d') ?? '',
                'membership_renewal_date' => $membership?->renewal_date?->format('Y-m-d') ?? '',
            ],
            'options' => [
                'roles' => [
                    ['value' => User::ROLE_SOFTWARE_ADMIN, 'label' => 'Software Admin'],
                    ['value' => User::ROLE_GYM_OWNER, 'label' => 'Gym Owner'],
                    ['value' => User::ROLE_GYM_MANAGER, 'label' => 'Manager'],
                    ['value' => User::ROLE_GYM_FRONT_DESK, 'label' => 'Front Desk'],
                    ['value' => User::ROLE_GYM_COACH, 'label' => 'Coach'],
                    ['value' => User::ROLE_MEMBER, 'label' => 'Member'],
                ],
                'gyms' => Gym::orderBy('name')->get(['id', 'name'])
                    ->map(fn (Gym $option) => ['id' => (int) $option->id, 'name' => (string) $option->name])
                    ->values()
                    ->all(),
                'genders' => [
                    ['value' => '', 'label' => 'Not specified'],
                    ['value' => 'Male', 'label' => 'Male'],
                    ['value' => 'Female', 'label' => 'Female'],
                ],
                'trainers' => $trainers,
                'plans' => $plans,
                // Only a cancel is offered: it goes through the same step as
                // the gym's own Cancel button, which stops the Direct Debit
                // or card first. Pausing needs a resume date and is done from
                // the gym's membership page. Writing Paused or Expired straight
                // onto the row left the member being charged every month.
                'membershipStatuses' => [
                    ['value' => Membership::STATUS_ACTIVE, 'label' => 'Active'],
                    ['value' => Membership::STATUS_CANCELLED, 'label' => 'Cancelled'],
                ],
                'contactMethods' => [
                    ['value' => 'email', 'label' => 'Email'],
                    ['value' => 'phone', 'label' => 'Phone'],
                    ['value' => 'sms', 'label' => 'SMS'],
                ],
            ],
            'membership' => [
                'hasActive' => $membership !== null,
                'planName' => $plan?->name,
                'billingCycle' => $plan?->billing_period ? ucfirst((string) $plan->billing_period) : null,
            ],
            'security' => [
                'pin' => $isLocalMember ? ($user->revealed_pin ?: null) : null,
                'hasPin' => $user->pin_code !== null,
                'twoFactor' => (bool) $user->has_two_factor,
                'biometricEnrolled' => (bool) ($user->has_biometric_enrolled || $user->fingerprint_id),
                'biometricEnrolledAt' => $formatDate($user->fingerprint_enrolled_at),
                'kioskEligible' => $isLocalMember && $user->pin_code !== null,
                'lastLogin' => $formatDateTime($user->last_login_at) ?? 'Never',
                'failedLoginAttempts' => $failedLoginAttempts,
                'activeDevices' => $activeDevices,
                'fingerprintWsUrl' => FingerprintReaderUrl::for($request, $gym),
            ],
            'audit' => [
                'createdOn' => $formatDateTime($user->created_at),
                'updatedOn' => $formatDateTime($user->updated_at),
                'lastEditedBy' => $lastEditor ? $memberViewPayload->displayName($lastEditor) : null,
                'lastEditedOn' => $formatDateTime($lastAudit?->created_at),
                'ipAddress' => (string) ($user->last_login_ip ?? ($lastAudit->ip_address ?? '')),
            ],
            'activity' => [
                'lastCheckIn' => $lastCheckIn ? [
                    'time' => $formatDateTime($lastCheckIn->checked_in_at),
                    'detail' => ucwords(str_replace('_', ' ', (string) ($lastCheckIn->check_in_method ?? 'Check-in'))),
                    'tone' => $lastCheckIn->is_valid === false ? 'red' : 'green',
                    'toneLabel' => $lastCheckIn->is_valid === false ? 'Failed' : 'Success',
                ] : null,
                'upcomingBooking' => $upcomingBooking ? [
                    'time' => $formatDateTime($upcomingBooking->classSchedule?->starts_at),
                    'detail' => (string) ($upcomingBooking->classSchedule?->gymClass?->name ?? 'Class booking'),
                ] : null,
                'recentPurchase' => $recentPurchase ? [
                    'time' => $formatDate($recentPurchase->created_at),
                    'detail' => (string) ($recentPurchase->transaction_number ?: ('Transaction #' . $recentPurchase->id)),
                    'amount' => '£' . number_format((float) $recentPurchase->total_amount, 2),
                ] : null,
                'bookings' => $recentBookings,
                'purchases' => $recentPurchases,
            ],
            'documents' => [
                'items' => UserDocument::query()
                    ->where('user_id', $user->id)
                    ->latest()
                    ->get()
                    ->map(fn (UserDocument $document) => [
                        'id' => (int) $document->id,
                        'name' => (string) $document->name,
                        'type' => (string) $document->type,
                        'typeLabel' => (string) $document->type_label,
                        'uploadedOn' => $formatDate($document->created_at),
                        'size' => $this->formatFileSize((int) $document->size_bytes),
                        'downloadUrl' => route('admin.users.documents.download', [$user, $document], false),
                        'deleteUrl' => $canEdit ? route('admin.users.documents.destroy', [$user, $document], false) : null,
                    ])
                    ->values()
                    ->all(),
                'types' => [
                    ['value' => UserDocument::TYPE_IDENTITY, 'label' => 'Identity Document'],
                    ['value' => UserDocument::TYPE_WAIVER, 'label' => 'Waiver'],
                    ['value' => UserDocument::TYPE_MEDICAL, 'label' => 'Medical'],
                    ['value' => UserDocument::TYPE_OTHER, 'label' => 'Other'],
                ],
                'uploadUrl' => $canEdit ? route('admin.users.documents.store', $user, false) : null,
            ],
            'urls' => [
                'show' => route('admin.users.show', $user, false),
                'index' => route('admin.users.index', [], false),
                'update' => route('admin.users.update', $user, false),
                'destroy' => route('admin.users.destroy', $user, false),
                'resetPin' => $isLocalMember ? route('admin.users.reset-pin', $user, false) : null,
                'sendWelcome' => $isLocalMember && trim((string) $user->email) !== '' ? route('admin.users.send-welcome', $user, false) : null,
                'sendResetLink' => $canEdit && trim((string) $user->email) !== '' ? route('admin.users.send-reset-link', $user, false) : null,
                'accountAction' => $canEdit ? route('admin.users.account-action', $user, false) : null,
                'photo' => $canEdit ? route('admin.users.photo.update', $user, false) : null,
                'fingerprintUpdate' => $isLocalMember ? route('admin.users.fingerprint.update', $user, false) : null,
                'fingerprintDelete' => $isLocalMember ? route('admin.users.fingerprint.delete', $user, false) : null,
                'gymView' => $gym ? route('admin.gyms.show', $gym->slug ?: $gym->id, false) : null,
            ],
        ];
    }

    /**
     * Email the user a password reset link from the admin edit page.
     */
    public function sendResetLink(Request $request, User $user): JsonResponse|RedirectResponse
    {
        $this->authorizeAdmin($request);

        $error = null;
        if ($user->trashed() || $this->isRemoteGymUser($user)) {
            $error = 'Password reset links can only be sent for accounts hosted on this node.';
        } elseif (trim((string) $user->email) === '') {
            $error = 'This account has no email address.';
        }

        if ($error !== null) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $error], 422)
                : redirect()->route('admin.users.edit', $user)->with('error', $error);
        }

        // Emails are shared across accounts; by email alone the broker would
        // send the link for whichever row comes first, not this user.
        $status = Password::sendResetLink(['email' => $user->email, 'id' => $user->id]);

        $sent = $status === Password::RESET_LINK_SENT;
        $message = $sent
            ? 'Password reset link sent to ' . $user->email . '.'
            : ($status === Password::RESET_THROTTLED
                ? 'A reset link was sent recently. Try again in a few minutes.'
                : 'Password reset link could not be sent.');

        return $request->expectsJson()
            ? response()->json(['success' => $sent, 'message' => $message], $sent ? 200 : 422)
            : redirect()->route('admin.users.edit', $user)->with($sent ? 'success' : 'error', $message);
    }

    /**
     * Upload a new profile photo for the user from the admin edit page.
     */
    public function updatePhoto(Request $request, User $user): JsonResponse|RedirectResponse
    {
        $this->authorizeAdmin($request);

        if ($user->trashed() || $this->isRemoteGymUser($user)) {
            $message = 'Photos can only be updated for accounts hosted on this node.';

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $message], 422)
                : redirect()->route('admin.users.edit', $user)->with('error', $message);
        }

        $request->validate([
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png', 'max:2048'],
        ]);

        $previousPath = $user->avatar_path;
        $path = $request->file('photo')->store('avatars', 'public');
        $user->update(['avatar_path' => $path]);

        // The replaced picture is public to anyone with its link.
        if (is_string($previousPath) && $previousPath !== $path) {
            \App\Support\PublicAvatarFile::deleteUnlessShared($previousPath, $user->getConnectionName());
        }

        return $request->expectsJson()
            ? response()->json([
                'success' => true,
                'message' => 'Profile photo updated.',
                'photoUrl' => $user->fresh()->avatar_url,
            ])
            : redirect()->route('admin.users.edit', $user)->with('success', 'Profile photo updated.');
    }

    /**
     * Upload a compliance document for the user from the admin edit page.
     */
    public function storeDocument(Request $request, User $user): JsonResponse
    {
        $this->authorizeAdmin($request);

        if ($user->trashed() || $this->isRemoteGymUser($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Documents can only be managed for accounts hosted on this node.',
            ], 422);
        }

        $validated = $request->validate([
            'document' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:10240'],
            'name' => ['nullable', 'string', 'max:255'],
            'type' => ['required', Rule::in(UserDocument::TYPES)],
        ]);

        $file = $request->file('document');
        $path = $file->store('user-documents/' . $user->id, 'local');

        $document = UserDocument::query()->create([
            'user_id' => $user->id,
            'gym_id' => $user->gym_id,
            'name' => trim((string) ($validated['name'] ?? '')) !== ''
                ? trim((string) $validated['name'])
                : (string) $file->getClientOriginalName(),
            'type' => $validated['type'],
            'path' => $path,
            'mime_type' => (string) $file->getClientMimeType(),
            'size_bytes' => (int) $file->getSize(),
            'uploaded_by' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Document uploaded.',
            'document' => [
                'id' => (int) $document->id,
                'name' => (string) $document->name,
                'type' => (string) $document->type,
                'typeLabel' => (string) $document->type_label,
                'uploadedOn' => $document->created_at->format('d M Y'),
                'size' => $this->formatFileSize((int) $document->size_bytes),
                'downloadUrl' => route('admin.users.documents.download', [$user, $document], false),
                'deleteUrl' => route('admin.users.documents.destroy', [$user, $document], false),
            ],
        ]);
    }

    /**
     * Download a user document from private storage.
     */
    public function downloadDocument(Request $request, User $user, UserDocument $document): StreamedResponse
    {
        $this->authorizeAdmin($request);

        abort_if((int) $document->user_id !== (int) $user->id, 404);
        abort_unless(Storage::disk('local')->exists($document->path), 404);

        $extension = pathinfo($document->path, PATHINFO_EXTENSION);
        $downloadName = $document->name;
        if ($extension !== '' && ! str_ends_with(strtolower($downloadName), '.' . strtolower($extension))) {
            $downloadName .= '.' . $extension;
        }

        return Storage::disk('local')->download($document->path, $downloadName);
    }

    /**
     * Delete a user document and its stored file.
     */
    public function destroyDocument(Request $request, User $user, UserDocument $document): JsonResponse
    {
        $this->authorizeAdmin($request);

        abort_if((int) $document->user_id !== (int) $user->id, 404);

        if ($user->trashed() || $this->isRemoteGymUser($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Documents can only be managed for accounts hosted on this node.',
            ], 422);
        }

        Storage::disk('local')->delete($document->path);
        $document->delete();

        return response()->json(['success' => true, 'message' => 'Document deleted.']);
    }

    /**
     * Human-readable file size for the documents card.
     */
    private function formatFileSize(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1) . ' MB';
        }

        if ($bytes >= 1024) {
            return number_format($bytes / 1024) . ' KB';
        }

        return $bytes . ' B';
    }

    /**
     * Update the specified user.
     */
    public function update(Request $request, User $user): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $desiredRole = $this->scalarInput($request, 'role', (string) $user->role);
        $desiredGymId = $request->input('gym_id', $user->gym_id);
        $desiredGymId = is_numeric($desiredGymId) ? (int) $desiredGymId : null;

        $emailRule = Rule::unique('users', 'email')
            ->whereNull('deleted_at')
            ->ignore($user->id);
        if ($desiredRole === 'member' && $desiredGymId !== null) {
            $emailRule = $emailRule->where(fn ($q) => $q->where('gym_id', $desiredGymId));
        }

        // Gym staff, the member portal and the kiosk save "Male" and "Female"
        // and accept nothing else, so store that spelling here too. A
        // lowercase value saved from this screen made the gym's own member
        // form refuse the member's next save. Take either case.
        $submittedGender = $request->input('gender');
        if (is_string($submittedGender) && trim($submittedGender) !== '') {
            $request->merge(['gender' => ucfirst(strtolower(trim($submittedGender)))]);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', $emailRule],
            'password' => 'nullable|string|min:8',
            'role' => ['required', Rule::in([
                User::ROLE_SOFTWARE_ADMIN,
                User::ROLE_GYM_OWNER,
                User::ROLE_GYM_MANAGER,
                User::ROLE_GYM_FRONT_DESK,
                User::ROLE_GYM_COACH,
                User::ROLE_MEMBER,
            ])],
            'gym_id' => 'bail|nullable|integer|exists:gyms,id',
            'first_name' => 'nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:50',
            'date_of_birth' => 'nullable|date|before:today',
            'gender' => ['nullable', Rule::in(['Male', 'Female'])],
            'trainer_id' => [
                'nullable',
                Rule::exists('users', 'id')->where(fn ($q) => $q->where('role', User::ROLE_GYM_COACH)),
            ],
            'address_line_1' => 'nullable|string|max:255',
            'address_line_2' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:120',
            'postcode' => 'nullable|string|max:20',
            'country' => 'nullable|string|max:120',
            'emergency_contact_name' => 'nullable|string|max:255',
            'emergency_contact_phone' => 'nullable|string|max:50',
            'emergency_contact_relationship' => 'nullable|string|max:120',
            'preferred_contact_method' => ['nullable', Rule::in(['email', 'phone', 'sms'])],
            'notes' => 'nullable|string|max:2000',
            'is_active' => 'nullable|boolean',
            'email_verified' => 'nullable|boolean',
            'transactional_consent' => ['sometimes', 'accepted'],
            'marketing_consent' => ['nullable', 'boolean'],
            'sms_consent' => ['nullable', 'boolean'],
            'push_consent' => ['nullable', 'boolean'],
            'two_factor_enabled' => ['nullable', 'boolean'],
            'membership_plan_id' => 'nullable|exists:membership_plans,id',
            'membership_status' => ['nullable', Rule::in([
                Membership::STATUS_ACTIVE,
                Membership::STATUS_CANCELLED,
            ])],
            'membership_start_date' => 'nullable|date',
        ], [
            'membership_status.in' => 'A membership can only be cancelled from this page. To pause it, use the gym\'s membership page so the member\'s payments pause too.',
        ]);

        // Same two refusals as apiUpdateUser(). Only a software admin reaches
        // this method, so the last one can only lose access by doing it to
        // their own account, and then nobody is left to undo it.
        if ((int) $request->user()->id === (int) $user->id) {
            if ($validated['role'] !== User::ROLE_SOFTWARE_ADMIN) {
                throw ValidationException::withMessages([
                    'role' => 'You cannot remove your own software admin role.',
                ]);
            }

            if ($request->has('is_active') && ! $request->boolean('is_active')) {
                throw ValidationException::withMessages([
                    'is_active' => 'You cannot deactivate your own account.',
                ]);
            }
        }

        $updateData = [
            'name' => $validated['name'],
            'email' => $validated['email'],
            'role' => $validated['role'],
            'gym_id' => $validated['gym_id'] ?? null,
            'first_name' => $validated['first_name'] ?? null,
            'last_name' => $validated['last_name'] ?? null,
        ];

        foreach ([
            'phone', 'date_of_birth', 'gender',
            'address_line_1', 'address_line_2', 'city', 'postcode', 'country',
            'emergency_contact_name', 'emergency_contact_phone', 'emergency_contact_relationship',
            'notes',
        ] as $field) {
            if ($request->has($field)) {
                $updateData[$field] = $validated[$field] ?? null;
            }
        }

        // Trainer assignment only makes sense for members with a gym.
        if ($request->has('trainer_id')) {
            $updateData['trainer_id'] = ($validated['role'] === User::ROLE_MEMBER && ! empty($validated['gym_id']))
                ? ($validated['trainer_id'] ?? null)
                : null;
        }

        // The edit form posts every consent box on every save, so "sent" is
        // not "changed". Only a value that differs from what the form showed
        // is a new consent decision; otherwise an unchanged save re-stamped
        // the consent source and time as if support had just collected it.
        $existingPreferences = is_array($user->notification_preferences) ? $user->notification_preferences : [];
        $transactionalChanged = $request->has('transactional_consent')
            && ($existingPreferences['transactional_opt_in'] ?? false) !== true;
        $marketingChanged = $request->has('marketing_consent')
            && $request->boolean('marketing_consent') !== (bool) ($existingPreferences['marketing_opt_in'] ?? false);

        if ($transactionalChanged || $marketingChanged) {
            $updateData['notification_preferences'] = EmailConsent::mergePreferences(
                existing: $existingPreferences,
                transactional: $request->has('transactional_consent') ? true : null,
                marketing: $request->has('transactional_consent') || $request->has('marketing_consent') ? $request->boolean('marketing_consent') : null,
                source: 'admin_user_update'
            );
        }

        if ($request->has('push_consent') || $request->has('preferred_contact_method')) {
            $preferences = $updateData['notification_preferences'] ?? $existingPreferences;
            if ($request->has('push_consent')
                && $request->boolean('push_consent') !== (bool) ($existingPreferences['push_opt_in'] ?? false)) {
                $preferences['push_opt_in'] = $request->boolean('push_consent');
            }
            $contactMethod = $validated['preferred_contact_method'] ?? 'email';
            if ($request->has('preferred_contact_method')
                && $contactMethod !== ($existingPreferences['preferred_contact_method'] ?? 'email')) {
                $preferences['preferred_contact_method'] = $contactMethod;
            }
            if ($preferences !== $existingPreferences) {
                $updateData['notification_preferences'] = $preferences;
            }
        }

        if ($request->has('sms_consent')) {
            if ($request->boolean('sms_consent')) {
                $updateData['sms_consent_given_at'] = $user->sms_consent_given_at ?? now();
                $updateData['sms_opted_out_at'] = null;
            } elseif ($user->sms_consent_given_at !== null) {
                // An unticked box only means "opted out" for someone who had
                // opted in. The box is also unticked for members who never
                // chose either way, and stamping them would record an opt-out
                // they never made.
                $updateData['sms_opted_out_at'] = $user->sms_opted_out_at ?? now();
            }
        }

        // Admins may only revoke 2FA, never enroll it on the user's behalf.
        if ($request->has('two_factor_enabled') && ! $request->boolean('two_factor_enabled') && $user->two_factor_enabled) {
            $updateData['two_factor_enabled'] = false;
            $updateData['two_factor_secret'] = null;
            $updateData['two_factor_recovery_codes'] = null;
            $updateData['two_factor_confirmed_at'] = null;
        }

        // Handle account status
        if ($request->has('is_active')) {
            $updateData['is_active'] = (bool) $request->input('is_active');

            // If an admin activates a user, treat it as approval as well.
            if (Schema::hasColumn('users', 'approved_at') && $updateData['is_active'] && $user->approved_at === null) {
                $updateData['approved_at'] = now();
                $updateData['approved_by'] = $request->user()->id;
            }
        }

        // Handle email verification
        // The form sends email_verified on every save for a verified user, so
        // keep the original date and only stamp one for an unverified user.
        if ($request->has('email_verified') && $request->input('email_verified')) {
            $updateData['email_verified_at'] = $user->email_verified_at ?? now();
        }

        if ($this->isRemoteGymUser($user)) {
            $message = 'Remote tenant accounts are managed on their hosting node. Use the gym owner account actions on the gym page.';

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $message], 422)
                : redirect()->route('admin.users.show', $user)->with('error', $message);
        }

        $membership = $user->activeMembership;
        $selectedPlan = null;

        // The plan this save moves the member on to, if it moves them at all.
        // The form posts the member's current plan every time, so only a real
        // change counts. Checking every save would lock support out of any
        // member already on a plan that does not match their gender, and that
        // member is the one they opened this screen to fix.
        if ($membership !== null
            && $validated['role'] === User::ROLE_MEMBER
            && $request->has('membership_plan_id')
            && ! empty($validated['membership_plan_id'])
            && (int) $validated['membership_plan_id'] !== (int) $membership->membership_plan_id) {
            $selectedPlan = MembershipPlan::query()
                ->where('id', $validated['membership_plan_id'])
                ->where('gym_id', $updateData['gym_id'])
                ->first();
        }

        // The plan list on this screen is not filtered by gender, so support can
        // pick a women only plan for a man. Refuse the swap before anything is
        // written: support comes here to correct bad data, so a save we turn
        // down has to leave the account as they found it. Judge the gender being
        // saved rather than the stored one, because support may be fixing the
        // gender and the plan together. A member whose gender the gym never
        // recorded still matches every plan.
        if ($selectedPlan !== null) {
            $incomingGender = $request->has('gender')
                ? ($validated['gender'] ?? null)
                : $user->gender;

            if (! $selectedPlan->matchesGender($incomingGender)) {
                // Same sentence the gym's own screens show, so support and the
                // gym describe the problem the same way.
                $message = MembershipException::planNotForMemberGender(
                    strtolower($selectedPlan->audienceLabel())
                )->getMessage();

                return $request->expectsJson()
                    ? response()->json(['success' => false, 'message' => $message], 422)
                    : redirect()->route('admin.users.show', $user)->with('error', $message);
            }
        }

        // Choosing Cancelled goes through the gym's own cancel step. Writing
        // the status straight onto the row left the GoCardless or Stripe
        // subscription running, so the member kept paying for a membership
        // everyone saw as cancelled. That step stops the payments first and
        // refuses when it cannot, so it runs before anything else is saved:
        // a refused cancel leaves the account as support found it.
        $cancelMembership = $membership !== null
            && $validated['role'] === User::ROLE_MEMBER
            && ($validated['membership_status'] ?? null) === Membership::STATUS_CANCELLED;

        if ($cancelMembership) {
            try {
                app(MembershipService::class)->cancelMembership($membership, 'Cancelled by platform support', true);
            } catch (MembershipException $e) {
                $message = $e->getMessage();

                return $request->expectsJson()
                    ? response()->json(['success' => false, 'message' => $message], 422)
                    : redirect()->route('admin.users.show', $user)->with('error', $message);
            }
        }

        // A new plan goes through the gym's own plan change. Writing the plan
        // id straight onto the row left the GoCardless or Stripe subscription
        // collecting the old plan's price, and kept the old price, contract
        // term and any plan change booked earlier. Like the cancel step it
        // stops the old payments first and refuses when it cannot, so it runs
        // before anything else is saved. A cancelled membership keeps its plan.
        if ($selectedPlan !== null && ! $cancelMembership) {
            // That step checks the plan against the member's gender. Give it
            // the gender being saved, which was checked above.
            $memberBeingSaved = clone $user;
            $memberBeingSaved->gender = $incomingGender;
            $membership->setRelation('user', $memberBeingSaved);

            try {
                app(MembershipService::class)->changePlan($membership, $selectedPlan);
            } catch (MembershipException $e) {
                $message = $e->getMessage();

                return $request->expectsJson()
                    ? response()->json(['success' => false, 'message' => $message], 422)
                    : redirect()->route('admin.users.show', $user)->with('error', $message);
            }
        }

        $user->update($updateData);

        if (!empty($validated['password'])) {
            $user->update(['password' => bcrypt($validated['password'])]);
        }

        // A cancelled membership keeps its dates as they were.
        if ($membership !== null && $user->role === User::ROLE_MEMBER && ! $cancelMembership) {
            $membershipUpdates = [];
            if ($request->has('membership_start_date') && ! empty($validated['membership_start_date'])) {
                $membershipUpdates['start_date'] = $validated['membership_start_date'];
            }
            // The renewal date is worked out from the next billing date or the
            // end date. It is not a column, so it is shown but never saved here.
            if ($membershipUpdates !== []) {
                $membership->update($membershipUpdates);
            }
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'User updated successfully.',
                'redirectUrl' => route('admin.users.show', $user, false),
            ]);
        }

        return redirect()->route('admin.users.show', $user)
            ->with('success', 'User updated successfully.');
    }

    /**
     * Re-enroll/update a member's fingerprint from the admin UI.
     */
    public function updateFingerprint(Request $request, User $user, BiometricService $biometricService): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        if (!$user->gym_id) {
            $msg = 'Cannot enroll fingerprint: user has no gym assignment.';
            return $request->expectsJson()
                ? response()->json(['success' => false, 'error' => $msg], 422)
                : redirect()->back()->with('error', $msg);
        }

        $validated = $request->validate([
            // Accept either single template string or array of templates
            'fingerprint_template' => 'required_without:fingerprint_templates|string|min:100',
            'fingerprint_templates' => 'required_without:fingerprint_template|array|min:1|max:10',
            'fingerprint_templates.*' => 'required|string|min:100',
        ]);

        // Support both single template and array of templates
        $templates = $validated['fingerprint_templates'] ?? [$validated['fingerprint_template']];
        try {
            $biometricService->updateFingerprint($user, $templates);
        } catch (\App\Exceptions\BiometricException $e) {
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
    public function deleteFingerprint(Request $request, User $user, BiometricService $biometricService): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $biometricService->deleteEnrollment($user);
        // Also clear any locally stored templates/flags.
        $user->update([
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
     * Remove the specified user.
     */
    public function destroy(Request $request, User $user): RedirectResponse
    {
        $this->authorizeAdmin($request);
        
        if ($user->isSoftwareAdmin() && User::where('role', 'software_admin')->count() <= 1) {
            return redirect()->route('admin.users.index')
                ->with('error', 'Cannot delete the last software admin.');
        }

        if ($this->isRemoteGymUser($user)) {
            return redirect()->route('admin.users.index')
                ->with('error', 'Remote tenant accounts are managed on their hosting node. Use the gym owner account actions on the gym page.');
        }

        try {
            $this->softDeleteUser($user);
        } catch (MemberBillingStillActiveException $e) {
            return redirect()->route('admin.users.index')->with('error', $e->forSoftwareAdmin((int) $user->id));
        }

        return redirect()->route('admin.users.index')
            ->with('success', 'User deleted successfully.');
    }

    /**
     * Soft-delete a user from Software Admin.
     *
     * This used to delete the user row alone. A member's memberships stayed
     * active with auto-renew on, so the nightly billing run kept charging
     * their card or Direct Debit, and a GoCardless or Stripe subscription
     * kept collecting, from someone who could no longer sign in or be found
     * by staff. Every user now goes through the same delete as the gym's own
     * member screens: their subscription is stopped first, their memberships
     * and upcoming class places go with them, and nothing is deleted when
     * the subscription cannot be stopped.
     *
     * @throws MemberBillingStillActiveException
     */
    private function softDeleteUser(User $user): void
    {
        app(MemberDeletionService::class)->deleteMember($user);
    }

    /**
     * Whether any of these users still has memberships the delete removed.
     * A restore brings back the account only: their memberships stay deleted
     * and a cancelled Direct Debit or card subscription cannot be restarted.
     *
     * @param  array<int, int>  $userIds
     */
    private function hasDeletedMemberships(array $userIds): bool
    {
        return Membership::onlyTrashed()
            ->withoutGlobalScope('gym')
            ->whereIn('user_id', $userIds)
            ->exists();
    }

    /**
     * A bulk result that names who was kept because their payments could not
     * be stopped, with the reason for the first one.
     *
     * @param  array<int, array{id: int, name: string, reason: string}>  $kept
     */
    private function keptForBillingMessage(string $summary, array $kept): string
    {
        $count = count($kept);
        $first = $kept[0];

        return $summary.' '
            .($count === 1 ? '1 user was' : "{$count} users were")
            .' kept because their payments could not be stopped. '
            .$first['name'].': '.$first['reason'];
    }

    /**
     * @param  list<array{id: int, name: string, reason: string}>  $notApproved
     */
    private function notApprovedMessage(string $summary, array $notApproved): string
    {
        $count = count($notApproved);
        $first = $notApproved[0];

        return $summary.' '
            .($count === 1 ? '1 signup was' : "{$count} signups were")
            .' not approved. '
            .$first['name'].': '.$first['reason'];
    }

    /**
     * Why a bulk action on All Users left some of the selected users alone,
     * as sentences to add after the count of users it did change.
     *
     * @param  array{remote: int, self: int, deleted: int, not_deleted: int, last_admin: int}  $why
     */
    private function bulkSkippedMessage(array $why): string
    {
        $users = static fn (int $count): string => $count === 1 ? '1 user was' : "{$count} users were";
        $message = '';

        if ($why['remote'] > 0) {
            $message .= ' '.$users($why['remote']).' skipped because their gym is hosted on another node. Manage '
                .($why['remote'] === 1 ? 'that account' : 'those accounts').' on that node.';
        }
        if ($why['self'] > 0) {
            $message .= ' Your own account was left as it is.';
        }
        if ($why['deleted'] > 0) {
            $message .= ' '.$users($why['deleted']).' already deleted.';
        }
        if ($why['not_deleted'] > 0) {
            $message .= ' '.$users($why['not_deleted']).' not deleted, so there was nothing to restore.';
        }
        if ($why['last_admin'] > 0) {
            $message .= ' The last software admin cannot be deleted.';
        }

        return $message;
    }

    private function adminUserLabel(User $user): string
    {
        $name = trim((string) $user->full_name);
        if ($name === '') {
            $name = trim((string) $user->email);
        }

        return $name !== '' ? $name : 'User #'.$user->id;
    }

    /**
     * Permanently remove all soft-deleted users.
     */
    public function purgeSoftDeleted(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        // Through the cleanup service, so their photos, documents, check-in
        // photos and copied audit details go with them. A plain forceDelete()
        // left all of those behind with nothing pointing at them.
        $deletedRows = app(DatabaseCleanupService::class)->purgeUsers(fn () => User::onlyTrashed());

        if ($deletedRows === 0) {
            return redirect()->route('admin.users.index')
                ->with('success', 'No soft-deleted users to purge.');
        }

        return redirect()->route('admin.users.index')
            ->with('success', "Soft-delete purge complete — removed {$deletedRows} user(s).");
    }

    private function isRemoteGymUser(User $user): bool
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return false;
        }

        if (!is_numeric($user->gym_id) || $user->isSoftwareAdmin()) {
            return false;
        }

        $user->loadMissing('gym.serverNode');
        $node = $user->gym?->serverNode;

        return $node !== null && !$node->is_admin_node;
    }

    private function redirectAfterGymOwnerApproval(User $user): RedirectResponse
    {
        if ($user->onboarding_checkout_completed_at === null) {
            $user->loadMissing('gym');

            if ($user->gym || is_numeric($user->gym_id)) {
                return redirect()->route('admin.gyms.awaiting-onboarding')
                    ->with('success', 'Gym owner approved manually. The gym is now in Awaiting Onboarding.')
                    ->with('warning', 'Package selection and card setup are still incomplete.');
            }

            return redirect()->route('admin.users.awaiting-approval')
                ->with('success', 'Gym owner approved manually.')
                ->with('warning', 'Package selection and card setup are still incomplete.');
        }

        return redirect()->route('admin.gyms.awaiting-onboarding')
            ->with('success', 'Gym owner approved. The gym is now in Awaiting Onboarding.');
    }
}
