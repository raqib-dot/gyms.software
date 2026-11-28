<?php

namespace App\Services;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\Terminal;
use App\Models\User;
use App\Models\WebcamCapture;
use App\Support\Kiosk\VisitorCategory;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Builds the front-desk monitoring station payload.
 *
 * Everything here is scoped to a single gym and expects the gym timezone to
 * already be applied (see DashboardController::applyResolvedGymTimezone), so
 * now()/today() line up with what the front desk sees on the wall clock.
 */
class MonitoringStationService
{
    /** How many entries the live feed keeps in memory. */
    private const FEED_LIMIT = 40;

    public function __construct(private readonly ReportingService $reportingService)
    {
    }

    /**
     * Full page payload — everything the React station needs on first paint.
     */
    public function payload(int $gymId, User $viewer, string $timezone): array
    {
        $gym = Gym::query()->withoutGlobalScopes()->find($gymId);

        return [
            'gymName'  => $gym?->name ?? 'Gym',
            'timezone' => $timezone,
            // Matches the guard on the review endpoint, so the buttons are only
            // enabled for staff whose decision will actually be accepted.
            'canReview' => $viewer->canManageGym(),
            'stats'    => $this->stats($gymId),
            'entries'  => $this->entries($gymId, $viewer),
            'insideNow' => $this->insideNow($gymId),
            'attention' => $this->attention($gymId),
            'devices'  => $this->devices($gymId),
            'hourly'   => $this->hourly($gymId),
            'endOfDay' => $this->endOfDay($gymId),
        ];
    }

    /**
     * The slice that changes between polls. Deliberately smaller than payload():
     * devices and hourly buckets move slowly, the feed does not.
     */
    public function livePayload(int $gymId, User $viewer): array
    {
        return [
            'stats'     => $this->stats($gymId),
            'entries'   => $this->entries($gymId, $viewer),
            'insideNow' => $this->insideNow($gymId),
            'attention' => $this->attention($gymId),
            'devices'   => $this->devices($gymId),
            'hourly'    => $this->hourly($gymId),
            'endOfDay'  => $this->endOfDay($gymId),
            'serverTime' => now()->toIso8601String(),
        ];
    }

    /**
     * When end of day last ran and who ran it, for the panel that offers it.
     *
     * @return array{last_run_at: string|null, last_run_label: string|null, last_run_by: string|null}
     */
    private function endOfDay(int $gymId): array
    {
        $gym = Gym::query()->withoutGlobalScopes()->find($gymId);
        $by = trim((string) ($gym?->getSetting('monitoring.end_of_day_by') ?? ''));
        $marker = trim((string) ($gym?->getSetting('monitoring.end_of_day_at') ?? ''));

        $ranAt = null;
        if ($marker !== '') {
            try {
                $ranAt = Carbon::parse($marker);
            } catch (\Throwable) {
                $ranAt = null;
            }
        }

        return [
            'last_run_at' => $ranAt?->toIso8601String(),
            'last_run_label' => $ranAt?->format('j M Y, g:i A'),
            'last_run_by' => $by !== '' ? $by : null,
        ];
    }

    /**
     * Where the board starts reading from.
     *
     * A gym that runs end of day sets its own line; everybody else falls back
     * to midnight. A 24-hour gym has members on the floor across midnight, so
     * the calendar date is the wrong boundary for them - end of day lets the
     * manager draw it when the floor is actually clear.
     */
    private function feedWindowStart(int $gymId): CarbonInterface
    {
        $gym = Gym::query()->withoutGlobalScopes()->find($gymId);
        $marker = trim((string) ($gym?->getSetting('monitoring.end_of_day_at') ?? ''));

        if ($marker !== '') {
            try {
                // Held to a day, so a gym that closed the day once and then
                // forgot does not end up reading "check-ins today" as a count
                // stretching back to whenever they last pressed the button.
                return Carbon::parse($marker)->max(now()->subDay());
            } catch (\Throwable) {
                // A setting nobody can parse should not blank the board.
            }
        }

        return today()->startOfDay();
    }

    // ── Stat tiles ──────────────────────────────────────────────────────────

    private function stats(int $gymId): array
    {
        $occupancy = $this->reportingService->getCurrentOccupancy($gymId);

        $insideNow = (int) ($occupancy['current_occupancy'] ?? 0);
        $capacity = max(0, (int) ($occupancy['max_capacity'] ?? 0));

        $checkInsToday = CheckIn::query()
            ->where('gym_id', $gymId)
            ->successful()
            ->where('checked_in_at', '>=', $this->feedWindowStart($gymId))
            ->count();

        return [
            'inside_now'       => $insideNow,
            'check_ins_today'  => $checkInsToday,
            'on_hold'          => $this->heldMembers($gymId)->count(),
            'capacity'         => $capacity,
            'capacity_percent' => $capacity > 0
                ? (int) round(min(100, ($insideNow / $capacity) * 100))
                : 0,
        ];
    }

    // ── Live entry feed ─────────────────────────────────────────────────────

    /**
     * Today's entry events, newest first: successful sign-ins, failed attempts
     * and sign-outs, each with enough context to drive the focus panel.
     */
    private function entries(int $gymId, User $viewer): array
    {
        $includeCapture = $viewer->isSoftwareAdmin() || $viewer->canManageGym();

        $relations = [
            'user:id,first_name,last_name,email,gym_id,photo_path,desk_hold_at,desk_hold_by,desk_hold_reason',
            'user.deskHoldBy:id,first_name,last_name',
            'user.activeMembership.plan:id,name',
            'webcamCapture',
            'webcamCapture.terminal:id,name,location',
            'overrideByUser:id,first_name,last_name',
        ];

        $windowStart = $this->feedWindowStart($gymId);

        $signIns = CheckIn::query()
            ->where('gym_id', $gymId)
            ->where('checked_in_at', '>=', $windowStart)
            ->with($relations)
            ->orderByDesc('checked_in_at')
            ->limit(self::FEED_LIMIT)
            ->get();

        $signOuts = CheckIn::query()
            ->where('gym_id', $gymId)
            ->successful()
            ->whereNotNull('checked_out_at')
            // Only visits the member closed themselves. A visit staff closed -
            // end of day, or a desk reset - is a correction to the record, not
            // somebody walking out of the door, and the board says so.
            ->whereNull('checkout_source')
            ->where('checked_out_at', '>=', $windowStart)
            ->where('checked_out_at', '<=', now())
            ->with($relations)
            ->orderByDesc('checked_out_at')
            ->limit(self::FEED_LIMIT)
            ->get();

        $lastVisits = $this->previousVisits($gymId, $signIns);

        $events = collect();

        foreach ($signIns as $checkIn) {
            $at = $checkIn->checked_in_at ?? $checkIn->created_at;
            if (!$at) {
                continue;
            }

            $events->push($this->entry(
                $checkIn,
                $checkIn->status === 'failed' ? 'failed_check_in' : 'check_in',
                $at,
                $includeCapture,
                $lastVisits[$checkIn->id] ?? null
            ));
        }

        foreach ($signOuts as $checkIn) {
            $events->push($this->entry(
                $checkIn,
                'check_out',
                $checkIn->checked_out_at,
                $includeCapture,
                null
            ));
        }

        return $events
            ->sortByDesc('sort_key')
            ->take(self::FEED_LIMIT)
            ->values()
            ->map(function (array $entry) {
                unset($entry['sort_key']);

                return $entry;
            })
            ->all();
    }

    /**
     * The tile a site visitor tapped, carried as key and label together: the
     * desk styles emergency services differently from a parcel, and reading
     * that back off a display string would break the first time it is reworded.
     *
     * @return array{key: string, label: string}|null
     */
    private function visitorCategory(CheckIn $checkIn): ?array
    {
        if (! $checkIn->is_guest) {
            return null;
        }

        $key = VisitorCategory::normalise($checkIn->guest_category);
        $label = VisitorCategory::label($key);

        return $key === null || $label === null ? null : ['key' => $key, 'label' => $label];
    }

    private function entry(
        CheckIn $checkIn,
        string $eventType,
        CarbonInterface $at,
        bool $includeCapture,
        ?CarbonInterface $lastVisit
    ): array {
        $member = $checkIn->user;
        $name = $member?->full_name
            ?? ($checkIn->is_guest ? ($checkIn->guest_name ?? 'Guest') : 'Unknown visitor');

        $capture = $includeCapture ? $checkIn->webcamCapture : null;
        $holdState = (string) ($checkIn->desk_hold_state ?? '');

        $outcome = match (true) {
            // Lifting a hold retags every entry it touched, the stopped
            // sign-in attempts included.
            $holdState === CheckIn::HOLD_RELEASED => 'released',
            // A stopped sign-in is not the member failing at anything.
            $checkIn->isHeldAtDeskAttempt() || $holdState === CheckIn::HOLD_ON => 'held',
            // Turned away for being on site already. Nothing is wrong with the
            // membership, and the desk clears it with a different button.
            $checkIn->isPassbackDenied() => 'passback',
            $eventType === 'failed_check_in' => 'failed',
            $eventType === 'check_out' => 'checked_out',
            default => 'granted',
        };

        $membership = $member?->activeMembership;

        return [
            'sort_key'     => $at->getTimestamp(),
            'id'           => $eventType . ':' . $checkIn->id,
            'check_in_id'  => (int) $checkIn->id,
            'member_id'    => $member?->id,
            'name'         => $name,
            'initials'     => $this->initials($name, $member),
            'photo_url'    => $member?->photo_url,
            'member_since' => $member?->created_at?->format('j M Y'),
            'event_type'   => $eventType,
            'outcome'      => $outcome,
            'time'         => $at->format('H:i'),
            'time_label'   => $at->format('g:i A'),
            'relative'     => $at->shortRelativeDiffForHumans(),
            'event_at'     => $at->toIso8601String(),
            'method'       => $this->methodLabel($checkIn->check_in_method),
            'location'     => $this->entryPoint($checkIn, $capture),
            'is_guest'     => (bool) $checkIn->is_guest,
            // What a site visitor signed in as. The desk reads a name it has
            // never seen before and needs to know in one glance whether that is
            // an ambulance crew or a parcel.
            'visitor_category' => $this->visitorCategory($checkIn),
            'failure_reason' => $checkIn->failure_reason_display,
            'membership'   => $membership ? [
                'plan'   => $membership->plan?->name ?? 'Membership',
                'status' => ucfirst((string) $membership->status),
            ] : null,
            'last_visit'   => $lastVisit?->format('j M, H:i'),
            'capture'      => $capture ? [
                'url'      => $capture->getImageUrl(),
                'reason'   => $capture->reason_label,
                'reviewed' => (bool) $capture->reviewed,
                'terminal' => $capture->terminal?->name,
                'captured_at' => $capture->captured_at?->format('g:i A'),
            ] : null,
            'decision'     => $checkIn->is_manual_override ? [
                'note' => $checkIn->override_reason,
                'by'   => $checkIn->overrideByUser?->full_name,
            ] : null,
            // A hold follows the member, not the entry: while it is on they are
            // stopped at the sign-in and sign-out kiosks. The entry keeps its
            // own tag so the feed still shows where the hold was placed.
            'member_held'  => $member ? $member->isHeldAtDesk() : null,
            'hold_state'   => $holdState !== '' ? $holdState : null,
            'hold_note'    => $checkIn->desk_hold_note ?? ($member?->isHeldAtDesk() ? $member->desk_hold_reason : null),
            'hold'         => $member?->isHeldAtDesk() ? [
                'since'  => $member->desk_hold_at?->format('g:i A'),
                'by'     => $member->deskHoldBy?->full_name,
                'reason' => $member->desk_hold_reason,
            ] : null,
            'member_url'   => $member ? route('members.show', $member, false) : null,
        ];
    }

    /**
     * Where the member came through: the recorded location, else the camera
     * that took the capture, else the method they used.
     */
    private function entryPoint(CheckIn $checkIn, ?WebcamCapture $capture): string
    {
        $location = trim((string) ($checkIn->location ?? ''));
        if ($location !== '') {
            return $location;
        }

        $terminal = $capture?->terminal;
        if ($terminal) {
            return trim((string) ($terminal->name ?? '')) ?: 'Terminal';
        }

        return $this->methodLabel($checkIn->check_in_method) ?? 'Front desk';
    }

    /**
     * Human label for a check-in method. The acronyms stay capitalised —
     * ucfirst() alone turns qr_code into "Qr code".
     */
    private function methodLabel(?string $method): ?string
    {
        $key = trim((string) $method);
        if ($key === '') {
            return null;
        }

        return match ($key) {
            'pin' => 'PIN',
            'qr_code', 'qr' => 'QR code',
            'rfid' => 'RFID',
            'nfc' => 'NFC',
            default => ucfirst(str_replace('_', ' ', $key)),
        };
    }

    /**
     * Each member's previous visit before the one in the feed, keyed by the
     * feed check-in id. One query for the whole page rather than one per row.
     */
    private function previousVisits(int $gymId, Collection $checkIns): array
    {
        $memberIds = $checkIns->pluck('user_id')->filter()->unique()->values();
        if ($memberIds->isEmpty()) {
            return [];
        }

        $history = CheckIn::query()
            ->where('gym_id', $gymId)
            ->successful()
            ->whereIn('user_id', $memberIds)
            ->whereNotNull('checked_in_at')
            ->orderByDesc('checked_in_at')
            ->limit($memberIds->count() * 5)
            ->get(['id', 'user_id', 'checked_in_at'])
            ->groupBy('user_id');

        $visits = [];

        foreach ($checkIns as $checkIn) {
            if (!$checkIn->user_id) {
                continue;
            }

            $previous = ($history[$checkIn->user_id] ?? collect())
                ->first(fn ($row) => (int) $row->id !== (int) $checkIn->id);

            if ($previous?->checked_in_at) {
                $visits[$checkIn->id] = $previous->checked_in_at;
            }
        }

        return $visits;
    }

    // ── Inside now ──────────────────────────────────────────────────────────

    /**
     * Members on the floor right now — one row per member, most recent entry.
     */
    private function insideNow(int $gymId): array
    {
        // Elapsed time, not the calendar day: this is the roster staff open to
        // find somebody who cannot tap out themselves. Scoped to today it lost
        // the overnight member at midnight, leaving no row to close by hand.
        $checkIns = CheckIn::query()
            ->where('gym_id', $gymId)
            ->successful()
            ->stillOnSite()
            ->with(['user:id,first_name,last_name,gym_id,photo_path'])
            ->orderByDesc('checked_in_at')
            ->get();

        return $checkIns
            ->unique(fn (CheckIn $checkIn) => $checkIn->user_id ?? 'guest:' . $checkIn->id)
            ->values()
            ->map(function (CheckIn $checkIn) {
                $member = $checkIn->user;
                $name = $member?->full_name
                    ?? ($checkIn->guest_name ?? 'Guest');
                $since = $checkIn->checked_in_at;

                return [
                    'id'        => $checkIn->id,
                    'member_id' => $member?->id,
                    'name'      => $name,
                    'initials'  => $this->initials($name, $member),
                    'photo_url' => $member?->photo_url,
                    'since'     => $since?->format('g:i A'),
                    'duration'  => $since ? $this->duration($since) : null,
                    'member_url' => $member ? route('members.show', $member, false) : null,
                ];
            })
            ->all();
    }

    // ── Attention required ──────────────────────────────────────────────────

    /** Members the desk has stopped at the kiosks and not yet let go. */
    private function heldMembers(int $gymId): Builder
    {
        return User::query()
            ->where('gym_id', $gymId)
            ->whereNotNull('desk_hold_at');
    }

    /**
     * The entry the focus panel should open when staff click a held member —
     * their most recent one, so the desk sees who they are looking for.
     */
    private function latestCheckInIdForMember(int $gymId, int $memberId): ?int
    {
        $id = CheckIn::query()
            ->where('gym_id', $gymId)
            ->where('user_id', $memberId)
            ->orderByDesc('id')
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Members a kiosk turned away because their last visit is still open. They
     * stay listed until somebody signs that visit out, because that is the only
     * thing that lets them back in.
     */
    private function passbackDenials(int $gymId): Collection
    {
        $onSiteMemberIds = CheckIn::forGym($gymId)
            ->successful()
            ->stillOnSite()
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->unique();

        if ($onSiteMemberIds->isEmpty()) {
            return collect();
        }

        return CheckIn::forGym($gymId)
            ->failed()
            ->where('failure_reason', 'passback_denied')
            ->whereIn('user_id', $onSiteMemberIds)
            ->where('checked_in_at', '>=', $this->feedWindowStart($gymId))
            ->with('user:id,first_name,last_name,gym_id')
            ->orderByDesc('checked_in_at')
            ->get()
            ->unique('user_id')
            ->values()
            ->map(fn (CheckIn $denial, int $index) => [
                'id'    => 'passback:' . $denial->user_id,
                'kind'  => 'passback',
                'title' => 'Already signed in — entry denied',
                'meta'  => trim(($denial->user?->full_name ?? 'Member') . ' — still signed in from an earlier visit'),
                'time'  => $denial->checked_in_at?->format('H:i'),
                'check_in_id' => (int) $denial->id,
                'member_id' => (int) $denial->user_id,
                // Under the holds: nobody is standing at the desk waiting, but
                // the member cannot get back in until it is cleared.
                'sort_key' => PHP_INT_MAX - 1000 - $index,
            ]);
    }

    /** What the desk has to act on: members held at the kiosks, then passbacks. */
    private function attention(int $gymId): array
    {
        $holds = $this->heldMembers($gymId)
            ->orderByDesc('desk_hold_at')
            ->limit(8)
            ->get(['id', 'first_name', 'last_name', 'gym_id', 'desk_hold_at', 'desk_hold_reason'])
            ->values()
            ->map(fn (User $member, int $index) => [
                'id'    => 'hold:' . $member->id,
                'kind'  => 'hold',
                'title' => 'Held at desk',
                'meta'  => trim($member->full_name . ($member->desk_hold_reason ? ' — ' . $member->desk_hold_reason : '')),
                'time'  => $member->desk_hold_at?->format('H:i'),
                'check_in_id' => $this->latestCheckInIdForMember($gymId, (int) $member->id),
                'member_id' => (int) $member->id,
                // Holds sit above photo reviews: somebody is waiting to be seen.
                'sort_key' => PHP_INT_MAX - $index,
            ]);

        return $holds
            ->concat($this->passbackDenials($gymId))
            ->sortByDesc('sort_key')
            ->take(8)
            ->values()
            ->map(function (array $row) {
                unset($row['sort_key']);

                return $row;
            })
            ->all();
    }

    // ── Station health ──────────────────────────────────────────────────────

    /**
     * Terminals registered to the gym. A terminal marked online that has not
     * sent a heartbeat in five minutes is reported as stale, not online —
     * the status column only says what the device last claimed.
     */
    private function devices(int $gymId): array
    {
        return Terminal::query()
            ->where('gym_id', $gymId)
            ->orderBy('name')
            ->get(['id', 'name', 'location', 'device_type', 'status', 'last_heartbeat_at', 'last_seen_at'])
            ->map(function (Terminal $terminal) {
                $heartbeat = $terminal->last_heartbeat_at ?? $terminal->last_seen_at;
                $stale = $terminal->status === 'online'
                    && (!$heartbeat || $heartbeat->lt(now()->subMinutes(5)));

                $state = $stale ? 'stale' : $terminal->status;

                return [
                    'id'       => $terminal->id,
                    'name'     => $terminal->name,
                    'location' => $terminal->location,
                    'type'     => str_replace('_', ' ', (string) $terminal->device_type),
                    'state'    => $state,
                    'label'    => match ($state) {
                        'online' => 'Online',
                        'stale' => 'No heartbeat',
                        'error' => 'Error',
                        'maintenance' => 'Maintenance',
                        default => 'Offline',
                    },
                    'last_seen' => $heartbeat?->shortRelativeDiffForHumans(),
                ];
            })
            ->all();
    }

    // ── Check-ins by hour ───────────────────────────────────────────────────

    /**
     * Successful check-ins bucketed into the last 12 whole hours, oldest first.
     */
    private function hourly(int $gymId): array
    {
        $end = now()->startOfHour();
        $start = $end->copy()->subHours(11);

        $counts = CheckIn::query()
            ->where('gym_id', $gymId)
            ->successful()
            ->whereBetween('checked_in_at', [$start, $end->copy()->endOfHour()])
            ->selectRaw('HOUR(checked_in_at) as hour, COUNT(*) as total')
            ->groupBy('hour')
            ->pluck('total', 'hour')
            ->all();

        $buckets = [];

        for ($cursor = $start->copy(); $cursor->lte($end); $cursor->addHour()) {
            $buckets[] = [
                'label' => $cursor->format('H'),
                'count' => (int) ($counts[(int) $cursor->format('G')] ?? 0),
            ];
        }

        return $buckets;
    }

    // ── Shared helpers ──────────────────────────────────────────────────────

    private function initials(string $name, ?User $member): string
    {
        if ($member && ($member->first_name || $member->last_name)) {
            $first = $member->first_name ? mb_substr($member->first_name, 0, 1) : '';
            $last = $member->last_name ? mb_substr($member->last_name, 0, 1) : '';
            $initials = trim($first . $last);

            if ($initials !== '') {
                return mb_strtoupper($initials);
            }
        }

        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = isset($parts[0]) && $parts[0] !== '' ? mb_substr($parts[0], 0, 1) : '';
        $last = isset($parts[1]) && $parts[1] !== '' ? mb_substr($parts[1], 0, 1) : '';
        $initials = trim($first . $last);

        return $initials !== '' ? mb_strtoupper($initials) : '?';
    }

    private function duration(Carbon $since): string
    {
        $minutes = max(0, (int) $since->diffInMinutes(now()));

        if ($minutes < 60) {
            return $minutes . 'm';
        }

        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return $rest === 0 ? $hours . 'h' : $hours . 'h ' . $rest . 'm';
    }
}
