<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\ClassSchedule;
use App\Models\EmailLog;
use App\Models\Gym;
use App\Models\StaffInvitation;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Builds the payload for the React staff page (/settings/staff).
 *
 * Every figure on this page comes from a table the app already writes to:
 * users, staff_invitations, email_logs, class_schedules and audit_logs. There is
 * no rota or clock-in table in this codebase, so nothing here reports shifts,
 * hours worked or leave.
 */
class StaffDirectoryPayload
{
    /** Rows per page in the activity tab. */
    public const ACTIVITY_PER_PAGE = 25;

    /** How far back the activity tab reads. */
    private const ACTIVITY_WINDOW_DAYS = 90;

    /** Invitation emails listed under the invitations tab. */
    private const EMAIL_LOG_LIMIT = 20;

    /** Roles that appear in the directory, in the order they are listed. */
    private const DIRECTORY_ROLES = [
        User::ROLE_GYM_OWNER,
        User::ROLE_GYM_MANAGER,
        User::ROLE_GYM_FRONT_DESK,
        User::ROLE_GYM_COACH,
    ];

    /**
     * Capability prefixes grouped into the areas shown in the ACCESS column and
     * in the roles matrix. The keys match App\Models\User capability strings.
     *
     * @var array<string, array{label: string, capabilities: array<int, string>}>
     */
    private const ACCESS_AREAS = [
        'members' => ['label' => 'Members', 'capabilities' => ['members.view', 'members.manage']],
        'classes' => ['label' => 'Classes', 'capabilities' => ['classes.manage']],
        'finance' => ['label' => 'Finance', 'capabilities' => ['finance.view', 'finance.process']],
        'reports' => ['label' => 'Reports', 'capabilities' => ['reports.view']],
        'support' => ['label' => 'Support', 'capabilities' => ['support.manage']],
        'kiosk' => ['label' => 'Kiosk', 'capabilities' => ['kiosk.manage']],
        'website' => ['label' => 'Website', 'capabilities' => ['website.manage']],
        'settings' => ['label' => 'Settings', 'capabilities' => ['settings.view', 'settings.manage']],
    ];

    /** Audit fields whose names are never listed back to the page. */
    private const AUDIT_HIDDEN_FIELDS = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'pin_code',
        'biometric_template',
        'token_hash',
        'stripe_setup_intent_id',
        'stripe_payment_method_id',
    ];

    /** Today's schedule, memoised for the life of one payload build. */
    private ?Collection $todaysSchedules = null;

    /**
     * The full first-paint payload.
     */
    public function build(User $viewer): array
    {
        $gymId = (int) $viewer->gym_id;
        $gym = $viewer->gym;

        $staff = $this->staffQuery($gymId)->get();
        $sessionsByTrainer = $this->todaysSessionsByTrainer($gymId, $gym);
        $invitations = $this->invitations($gymId);
        $classesToday = $this->classesToday($gymId, $gym);

        return [
            'meta' => [
                'title' => 'Staff',
                'subtitle' => 'Who works here, what they can open and when they last signed in.',
                'activity_window_days' => self::ACTIVITY_WINDOW_DAYS,
            ],
            'routes' => [
                'index' => route('settings.staff'),
                'settings' => route('settings.index'),
                'invite' => route('settings.staff.invite'),
                'activity' => route('settings.staff.activity'),
                'classes' => $this->classesEnabled($gym) ? route('classes.schedule') : null,
            ],
            'metrics' => $this->metrics($staff, $invitations['pending'], $classesToday),
            'staff' => $staff
                ->map(fn (User $member) => $this->staffRow($member, $viewer, $sessionsByTrainer))
                ->values()
                ->all(),
            'roleOptions' => $this->roleOptions(),
            'roleMatrix' => $this->roleMatrix($staff),
            'invitations' => $invitations['rows'],
            'inviteEmails' => $this->inviteEmails($gymId),
            'seats' => $this->seats($gym, $staff),
            'classesToday' => $classesToday,
            'activity' => $this->activity($viewer, []),
        ];
    }

    /**
     * One page of the activity tab.
     *
     * @param  array<string, mixed>  $input
     */
    public function activity(User $viewer, array $input): array
    {
        $gymId = (int) $viewer->gym_id;
        $page = max(1, (int) ($input['page'] ?? 1));
        $staffIds = $this->staffQuery($gymId)->pluck('id');

        if ($staffIds->isEmpty()) {
            return $this->emptyActivity($page);
        }

        $query = AuditLog::query()
            ->where('gym_id', $gymId)
            ->whereIn('user_id', $staffIds)
            ->where('created_at', '>=', now()->subDays(self::ACTIVITY_WINDOW_DAYS))
            ->orderByDesc('id');

        $actorId = (int) ($input['user'] ?? 0);
        if ($actorId > 0 && $staffIds->contains($actorId)) {
            $query->where('user_id', $actorId);
        }

        $paginator = $query->paginate(self::ACTIVITY_PER_PAGE, ['*'], 'page', $page);

        /** @var Collection<int, AuditLog> $entries */
        $entries = collect($paginator->items());
        $actors = User::query()
            ->whereIn('id', $entries->pluck('user_id')->filter()->unique())
            ->get(['id', 'first_name', 'last_name', 'name', 'email'])
            ->keyBy('id');
        $subjects = $this->auditSubjectNames($entries);

        return [
            'rows' => $entries->map(function (AuditLog $entry) use ($actors, $subjects) {
                $actor = $actors->get($entry->user_id);
                $when = $entry->created_at;

                return [
                    'id' => $entry->id,
                    'actor' => $actor ? $this->displayName($actor) : 'Removed user',
                    'actor_id' => $entry->user_id,
                    'event' => $entry->event_display,
                    'subject' => $this->auditSubjectLabel($entry, $subjects),
                    'fields' => $this->auditFields($entry),
                    'ip' => $entry->ip_address,
                    'at' => $when?->toIso8601String(),
                    'at_label' => $when ? $when->isoFormat('D MMM, HH:mm') : null,
                ];
            })->all(),
            'actors' => $this->activityActorOptions($gymId, $staffIds),
            'filters' => ['user' => $actorId > 0 ? $actorId : null],
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ];
    }

    // ── Staff rows ──────────────────────────────────────────────────────────

    private function staffQuery(int $gymId)
    {
        return User::query()
            ->where('gym_id', $gymId)
            ->whereIn('role', self::DIRECTORY_ROLES)
            ->orderByRaw($this->roleOrderExpression())
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->orderBy('id');
    }

    /**
     * Owner first, then manager, front desk, coach — the order the roles matrix
     * and the invite dropdown use as well.
     */
    private function roleOrderExpression(): string
    {
        $cases = [];
        foreach (self::DIRECTORY_ROLES as $index => $role) {
            $cases[] = sprintf("WHEN '%s' THEN %d", $role, $index);
        }

        return 'CASE role '.implode(' ', $cases).' ELSE '.count(self::DIRECTORY_ROLES).' END';
    }

    /**
     * @param  Collection<int, array<int, array<string, mixed>>>  $sessionsByTrainer
     */
    private function staffRow(User $member, User $viewer, Collection $sessionsByTrainer): array
    {
        $isOwner = $member->role === User::ROLE_GYM_OWNER;
        $isSelf = $member->id === $viewer->id;
        $sessions = $sessionsByTrainer->get($member->id, []);
        $capabilities = User::dashboardCapabilitiesForRole((string) $member->role);

        return [
            'id' => $member->id,
            'name' => $this->displayName($member),
            'initials' => $this->initials($member),
            'email' => $member->email,
            'phone' => $member->phone,
            'photo_url' => $member->photo_url,
            'is_self' => $isSelf,
            'is_owner' => $isOwner,
            'can_manage' => $viewer->can('manage-staff-directory') && ! $isOwner && ! $isSelf,
            'role' => [
                'key' => $member->role,
                'label' => User::roleLabel((string) $member->role),
            ],
            'status' => $this->staffStatus($member),
            'access' => [
                'label' => $this->accessLabel($capabilities),
                'areas' => $this->accessAreas($capabilities),
                'full' => in_array('*', $capabilities, true),
            ],
            'security' => [
                'two_factor' => (bool) $member->two_factor_enabled,
                'two_factor_confirmed_at' => $member->two_factor_confirmed_at?->toIso8601String(),
                'must_change_password' => (bool) $member->must_change_password,
            ],
            'last_active' => $this->stamp($member->last_login_at, 'Never signed in'),
            'last_login_ip' => $member->last_login_ip,
            'joined' => $this->stamp($member->created_at),
            'today' => [
                'count' => count($sessions),
                'sessions' => $sessions,
            ],
            'emergency_contact' => $this->emergencyContact($member),
            'specializations' => $member->role === User::ROLE_GYM_COACH
                ? array_values(array_filter((array) ($member->trainer_specializations ?? [])))
                : [],
            'urls' => [
                'update' => route('settings.staff.update', $member),
                'remove' => route('settings.staff.remove', $member),
            ],
        ];
    }

    /**
     * @return array{key: string, label: string}
     */
    private function staffStatus(User $member): array
    {
        if ($member->is_active === false) {
            return ['key' => 'suspended', 'label' => 'Suspended'];
        }

        if ($member->approved_at === null) {
            return ['key' => 'awaiting_approval', 'label' => 'Awaiting approval'];
        }

        if ($member->must_change_password) {
            return ['key' => 'password_reset', 'label' => 'Password reset due'];
        }

        if ($member->last_login_at === null) {
            return ['key' => 'never_signed_in', 'label' => 'Never signed in'];
        }

        return ['key' => 'active', 'label' => 'Active'];
    }

    /**
     * @return array{name: string, phone: ?string, relationship: ?string}|null
     */
    private function emergencyContact(User $member): ?array
    {
        $name = trim((string) $member->emergency_contact_name);
        $phone = trim((string) $member->emergency_contact_phone);

        if ($name === '' && $phone === '') {
            return null;
        }

        return [
            'name' => $name !== '' ? $name : 'Not named',
            'phone' => $phone !== '' ? $phone : null,
            'relationship' => trim((string) $member->emergency_contact_relationship) ?: null,
        ];
    }

    // ── Access areas ────────────────────────────────────────────────────────

    /**
     * @param  array<int, string>  $capabilities
     * @return array<int, string>
     */
    private function accessAreas(array $capabilities): array
    {
        if (in_array('*', $capabilities, true)) {
            return array_column(self::ACCESS_AREAS, 'label');
        }

        $areas = [];
        foreach (self::ACCESS_AREAS as $area) {
            if (array_intersect($area['capabilities'], $capabilities) !== []) {
                $areas[] = $area['label'];
            }
        }

        return $areas;
    }

    /**
     * @param  array<int, string>  $capabilities
     */
    private function accessLabel(array $capabilities): string
    {
        if (in_array('*', $capabilities, true)) {
            return 'Everything';
        }

        $areas = $this->accessAreas($capabilities);
        if ($areas === []) {
            return 'Dashboard only';
        }

        $shown = array_slice($areas, 0, 2);
        $rest = count($areas) - count($shown);

        return implode(' + ', $shown).($rest > 0 ? ' +'.$rest : '');
    }

    /**
     * @param  Collection<int, User>  $staff
     */
    private function roleMatrix(Collection $staff): array
    {
        $counts = $staff->groupBy('role')->map->count();

        $roles = [];
        foreach (self::DIRECTORY_ROLES as $role) {
            $capabilities = User::dashboardCapabilitiesForRole($role);
            $full = in_array('*', $capabilities, true);

            $roles[] = [
                'key' => $role,
                'label' => User::roleLabel($role),
                'headcount' => (int) ($counts[$role] ?? 0),
                'assignable' => array_key_exists($role, User::ownerAssignableStaffRoles()),
                'areas' => collect(self::ACCESS_AREAS)
                    ->map(fn (array $area, string $key) => [
                        'key' => $key,
                        'granted' => $full || array_intersect($area['capabilities'], $capabilities) !== [],
                    ])
                    ->values()
                    ->all(),
            ];
        }

        return [
            'areas' => collect(self::ACCESS_AREAS)
                ->map(fn (array $area, string $key) => ['key' => $key, 'label' => $area['label']])
                ->values()
                ->all(),
            'roles' => $roles,
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function roleOptions(): array
    {
        $options = [];
        foreach (User::ownerAssignableStaffRoles() as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return $options;
    }

    // ── Invitations ─────────────────────────────────────────────────────────

    /**
     * @return array{rows: array<int, array<string, mixed>>, pending: int}
     */
    private function invitations(int $gymId): array
    {
        $invitations = StaffInvitation::query()
            ->where('gym_id', $gymId)
            ->pending()
            ->orderByDesc('id')
            ->get();

        $rows = $invitations->map(function (StaffInvitation $invitation) {
            $expired = $invitation->expires_at?->isPast() ?? false;

            return [
                'id' => $invitation->id,
                'name' => trim($invitation->first_name.' '.$invitation->last_name),
                'email' => $invitation->email,
                'role' => [
                    'key' => $invitation->role,
                    'label' => User::roleLabel((string) $invitation->role),
                ],
                'expired' => $expired,
                'expires_at' => $invitation->expires_at?->toIso8601String(),
                'expires_label' => $invitation->expires_at
                    ? ($expired
                        ? 'Expired '.$invitation->expires_at->diffForHumans()
                        : 'Expires '.$invitation->expires_at->diffForHumans())
                    : null,
                'sent_label' => $invitation->last_sent_at
                    ? 'Sent '.$invitation->last_sent_at->diffForHumans()
                    : null,
                'urls' => [
                    'resend' => route('settings.staff.resend', $invitation),
                    'cancel' => route('settings.staff.invitation.cancel', $invitation),
                ],
            ];
        })->values()->all();

        return ['rows' => $rows, 'pending' => count($rows)];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function inviteEmails(int $gymId): array
    {
        return EmailLog::query()
            ->where('gym_id', $gymId)
            ->where('email_type', EmailLog::TYPE_STAFF_INVITE)
            ->orderByDesc('id')
            ->limit(self::EMAIL_LOG_LIMIT)
            ->get()
            ->map(function (EmailLog $log) {
                $sentAt = $log->sent_at ?? $log->created_at;

                return [
                    'id' => $log->id,
                    'name' => $log->recipient_name ?: $log->recipient_email,
                    'email' => $log->recipient_email,
                    'status' => $log->status,
                    'status_label' => $log->status_label,
                    'error' => $log->status === 'failed' ? $log->error_message : null,
                    'at_label' => $sentAt?->isoFormat('D MMM, HH:mm'),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Trainer seats come from the gym package; other roles are uncapped.
     *
     * @param  Collection<int, User>  $staff
     */
    private function seats(?Gym $gym, Collection $staff): ?array
    {
        $max = $gym?->packageLimit('max_trainers');
        if ($max === null) {
            return null;
        }

        $used = $staff->where('role', User::ROLE_GYM_COACH)->count();

        return [
            'role' => User::roleLabel(User::ROLE_GYM_COACH),
            'used' => $used,
            'max' => (int) $max,
            'remaining' => max(0, (int) $max - $used),
        ];
    }

    // ── Classes today ───────────────────────────────────────────────────────

    private function classesEnabled(?Gym $gym): bool
    {
        return (bool) ($gym?->hasFeature('classes') ?? false);
    }

    /**
     * Today's classes keyed by the trainer taking them, for the TODAY column.
     *
     * @return Collection<int, array<int, array<string, mixed>>>
     */
    private function todaysSessionsByTrainer(int $gymId, ?Gym $gym): Collection
    {
        if (! $this->classesEnabled($gym)) {
            return collect();
        }

        return $this->todaysSchedules($gymId)
            ->filter(fn (ClassSchedule $schedule) => $schedule->trainer_id !== null)
            ->groupBy('trainer_id')
            ->map(fn (Collection $schedules) => $schedules
                ->map(fn (ClassSchedule $schedule) => $this->sessionRow($schedule))
                ->values()
                ->all());
    }

    /**
     * The strip under the directory: every class running today and who has it.
     */
    private function classesToday(int $gymId, ?Gym $gym): ?array
    {
        if (! $this->classesEnabled($gym)) {
            return null;
        }

        $schedules = $this->todaysSchedules($gymId);
        $unassigned = $schedules->whereNull('trainer_id')->count();

        return [
            'total' => $schedules->count(),
            'unassigned' => $unassigned,
            'sessions' => $schedules
                ->map(fn (ClassSchedule $schedule) => $this->sessionRow($schedule, true))
                ->values()
                ->all(),
        ];
    }

    /**
     * Today's schedule, read once per payload build.
     *
     * @return Collection<int, ClassSchedule>
     */
    private function todaysSchedules(int $gymId): Collection
    {
        if ($this->todaysSchedules instanceof Collection) {
            return $this->todaysSchedules;
        }

        return $this->todaysSchedules = ClassSchedule::query()
            ->where('gym_id', $gymId)
            ->whereBetween('starts_at', [Carbon::today(), Carbon::today()->endOfDay()])
            ->where('status', '!=', 'cancelled')
            ->with([
                'gymClass:id,name,color,max_capacity',
                'trainer:id,first_name,last_name,name,email',
            ])
            ->orderBy('starts_at')
            ->get();
    }

    private function sessionRow(ClassSchedule $schedule, bool $withTrainer = false): array
    {
        $capacity = (int) ($schedule->max_capacity ?: $schedule->gymClass?->max_capacity ?: 0);
        $booked = (int) $schedule->booked_count;

        $row = [
            'id' => $schedule->id,
            'name' => $schedule->gymClass?->name ?? 'Class',
            'starts_at' => $schedule->starts_at?->toIso8601String(),
            'time_label' => $schedule->starts_at
                ? $schedule->starts_at->format('H:i').($schedule->ends_at ? '–'.$schedule->ends_at->format('H:i') : '')
                : null,
            'location' => $schedule->location,
            'booked' => $booked,
            'capacity' => $capacity,
            'status' => $schedule->status,
        ];

        if ($withTrainer) {
            $row['trainer'] = $schedule->trainer ? $this->displayName($schedule->trainer) : null;
            $row['trainer_id'] = $schedule->trainer_id;
        }

        return $row;
    }

    // ── Metrics ─────────────────────────────────────────────────────────────

    /**
     * @param  Collection<int, User>  $staff
     * @param  array{total: int, unassigned: int}|null  $classesToday
     */
    private function metrics(Collection $staff, int $pendingInvites, ?array $classesToday): array
    {
        $total = $staff->count();
        $active = $staff->filter(fn (User $member) => $member->is_active !== false && $member->approved_at !== null)->count();
        $joinedThisMonth = $staff->filter(fn (User $member) => $member->created_at?->isSameMonth(now()) ?? false)->count();
        $signedInToday = $staff->filter(fn (User $member) => $member->last_login_at?->isToday() ?? false)->count();
        $withTwoFactor = $staff->filter(fn (User $member) => (bool) $member->two_factor_enabled)->count();

        $share = fn (int $count) => $total > 0 ? round($count / $total * 100).'% of the team' : 'No staff yet';

        $classesFoot = match (true) {
            $classesToday === null => 'Classes are off on your plan',
            $classesToday['total'] === 0 => 'Nothing scheduled',
            $classesToday['unassigned'] > 0 => $classesToday['unassigned'].' with no trainer',
            default => 'All have a trainer',
        };

        return [
            [
                'id' => 'active',
                'label' => 'Active staff',
                'value' => $active,
                'tone' => 'blue',
                'foot' => match (true) {
                    $total - $active === 1 => '1 other not active',
                    $total > $active => ($total - $active).' others not active',
                    $joinedThisMonth > 0 => $joinedThisMonth.' joined this month',
                    default => 'No change this month',
                },
            ],
            [
                'id' => 'signed_in',
                'label' => 'Signed in today',
                'value' => $signedInToday,
                'tone' => 'green',
                'foot' => $share($signedInToday),
            ],
            [
                'id' => 'classes',
                'label' => 'Classes today',
                'value' => $classesToday['total'] ?? 0,
                'tone' => ($classesToday['unassigned'] ?? 0) > 0 ? 'amber' : 'slate',
                'foot' => $classesFoot,
            ],
            [
                'id' => 'invites',
                'label' => 'Pending invites',
                'value' => $pendingInvites,
                'tone' => 'slate',
                'foot' => $pendingInvites > 0 ? 'Waiting to be accepted' : 'None outstanding',
            ],
            [
                'id' => 'two_factor',
                'label' => 'Two-factor on',
                'value' => $withTwoFactor,
                'tone' => $withTwoFactor === $total && $total > 0 ? 'green' : 'red',
                'foot' => $share($withTwoFactor),
            ],
        ];
    }

    // ── Activity helpers ────────────────────────────────────────────────────

    /**
     * @param  Collection<int, AuditLog>  $entries
     * @return array<int, string>
     */
    private function auditSubjectNames(Collection $entries): array
    {
        $userIds = $entries
            ->where('auditable_type', User::class)
            ->pluck('auditable_id')
            ->filter()
            ->unique();

        if ($userIds->isEmpty()) {
            return [];
        }

        return User::query()
            ->withTrashed()
            ->whereIn('id', $userIds)
            ->get(['id', 'first_name', 'last_name', 'name', 'email'])
            ->mapWithKeys(fn (User $user) => [$user->id => $this->displayName($user)])
            ->all();
    }

    /**
     * @param  array<int, string>  $subjects
     */
    private function auditSubjectLabel(AuditLog $entry, array $subjects): string
    {
        if ($entry->auditable_type === User::class && isset($subjects[$entry->auditable_id])) {
            return $subjects[$entry->auditable_id];
        }

        $model = $entry->model_name;

        return $entry->auditable_id ? $model.' #'.$entry->auditable_id : $model;
    }

    /**
     * Field names only — audit rows can hold hashes and tokens, so no values
     * from old_values/new_values ever reach the page.
     *
     * The model's own changes accessor compares raw attributes against cast
     * ones, which reports untouched booleans and dates as edits. This compares
     * the two sides as strings so only real edits are listed.
     *
     * @return array<int, string>
     */
    private function auditFields(AuditLog $entry): array
    {
        if ($entry->event !== AuditLog::EVENT_UPDATED) {
            return [];
        }

        $old = $entry->old_values ?? [];
        $new = $entry->new_values ?? [];
        $ignored = array_merge(self::AUDIT_HIDDEN_FIELDS, ['updated_at']);

        $changed = [];
        foreach (array_keys($new) as $field) {
            if (in_array($field, $ignored, true) || ! array_key_exists($field, $old)) {
                continue;
            }

            if ($this->auditValue($old[$field]) !== $this->auditValue($new[$field])) {
                $changed[] = str_replace('_', ' ', $field);
            }
        }

        return array_slice($changed, 0, 6);
    }

    /**
     * Flattens an audited value to a string so `1` and `true`, or a Carbon date
     * and its stored form, do not read as a change.
     */
    private function auditValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_array($value)) {
            return (string) json_encode($value);
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        $value = trim((string) $value);

        // Timestamps are stored one way and cast another, so the same moment
        // arrives as "2026-08-02 11:59:12" on one side and ISO-8601 on the
        // other. Both are reduced to the same string here.
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}/', $value) === 1) {
            $parsed = strtotime($value);

            return $parsed === false ? $value : gmdate('Y-m-d H:i:s', $parsed);
        }

        return $value;
    }

    /**
     * @param  Collection<int, int>  $staffIds
     * @return array<int, array{value: int, label: string}>
     */
    private function activityActorOptions(int $gymId, Collection $staffIds): array
    {
        return User::query()
            ->whereIn('id', $staffIds)
            ->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name', 'name', 'email'])
            ->map(fn (User $user) => ['value' => $user->id, 'label' => $this->displayName($user)])
            ->values()
            ->all();
    }

    private function emptyActivity(int $page): array
    {
        return [
            'rows' => [],
            'actors' => [],
            'filters' => ['user' => null],
            'pagination' => [
                'current_page' => $page,
                'last_page' => 1,
                'total' => 0,
                'from' => null,
                'to' => null,
            ],
        ];
    }

    // ── Small shared helpers ────────────────────────────────────────────────

    private function displayName(User $user): string
    {
        $name = trim($user->first_name.' '.$user->last_name);

        if ($name !== '') {
            return $name;
        }

        return trim((string) $user->name) !== '' ? (string) $user->name : (string) $user->email;
    }

    private function initials(User $user): string
    {
        $first = mb_substr(trim((string) $user->first_name), 0, 1);
        $last = mb_substr(trim((string) $user->last_name), 0, 1);
        $initials = mb_strtoupper($first.$last);

        if ($initials !== '') {
            return $initials;
        }

        return mb_strtoupper(mb_substr($this->displayName($user), 0, 2));
    }

    /**
     * @return array{iso: ?string, label: string}
     */
    private function stamp(?Carbon $moment, string $emptyLabel = '—'): array
    {
        if ($moment === null) {
            return ['iso' => null, 'label' => $emptyLabel];
        }

        return [
            'iso' => $moment->toIso8601String(),
            'label' => $moment->diffForHumans(['short' => true]),
        ];
    }
}
