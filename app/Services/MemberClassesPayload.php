<?php

namespace App\Services;

use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Membership;
use App\Models\User;
use App\Support\MemberPortal\LateCancellation;
use App\Support\MemberPortal\MemberPortalShell;
use App\Support\MemberPortal\MemberPortalViewModelBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Builds the JSON payload for the React "Book a class" page (/member/classes):
 * portal shell, the browse block (day strip, filter options and every bookable
 * session in the coming window) and the booking rail (upcoming bookings, class
 * credits and the member's most booked class types).
 */
class MemberClassesPayload
{
    public const WINDOW_DAYS = 14;
    public const MAX_SESSIONS = 400;
    public const PAGE_SIZE = 8;

    private const LEVEL_KEYS = ['all', 'beginner', 'intermediate', 'advanced'];

    /**
     * Why the member cannot book each class type, keyed by gym class id
     * (null when they can), worked out once per page build.
     *
     * @var array<int, string|null>
     */
    private array $refusals = [];

    public function __construct(
        private readonly MemberPortalViewModelBuilder $builder,
        private readonly MemberPortalShell $shell,
        private readonly ClassBookingService $bookingService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(User $member): array
    {
        $base = $this->builder->classes($member);
        $gymName = (string) data_get($base, 'gym.name', __('member_portal.defaults.gym'));

        return array_merge(
            $this->shell->build($member, $base, 'classes', 'member.classes.index'),
            $this->browseData($member),
            [
                'meta' => [
                    'title' => $gymName . ' ' . __('member_portal.classes.title'),
                    'locale' => app()->getLocale(),
                ],
                'hero' => [
                    'title' => __('member_portal.classes.title'),
                    'copy' => __('member_portal.classes.subtitle', ['gym' => $gymName]),
                ],
                't' => array_merge($this->shell->strings(), $this->strings()),
            ]
        );
    }

    /**
     * The refreshable page data: browse block + booking rail. Served by the
     * JSON data endpoint and returned after book/cancel actions so the page
     * can re-render without a reload.
     *
     * @return array<string, mixed>
     */
    public function browseData(User $member): array
    {
        $schedules = $this->upcomingSchedules($member);
        $bookings = $this->bookingsBySchedule($member, $schedules);

        $this->refusals = [];

        $sessions = $schedules
            ->map(fn (ClassSchedule $schedule) => $this->mapSession($schedule, $bookings->get($schedule->id), $member))
            ->values();

        return [
            'browse' => [
                'today' => today()->toDateString(),
                'days' => $this->days($sessions),
                'filters' => $this->filterOptions($sessions),
                'sessions' => $sessions->all(),
                'page_size' => self::PAGE_SIZE,
                'data_path' => $this->shell->routePath('member.classes.data'),
            ],
            'rail' => [
                'bookings' => $this->upcomingBookingsPanel($member),
                'credits' => $this->creditsPanel($member),
                'favourites' => $this->favouritesPanel($member),
            ],
        ];
    }

    /**
     * @return Collection<int, ClassSchedule>
     */
    private function upcomingSchedules(User $member): Collection
    {
        return ClassSchedule::query()
            ->where('gym_id', $member->gym_id)
            ->upcoming()
            ->where('starts_at', '<', now()->addDays(self::WINDOW_DAYS)->endOfDay())
            ->whereHas('gymClass', fn ($query) => $query->where('is_active', true))
            ->with(['gymClass', 'trainer', 'substituteTrainer'])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->limit(self::MAX_SESSIONS)
            ->get();
    }

    /**
     * @param Collection<int, ClassSchedule> $schedules
     * @return Collection<int|string, ClassBooking>
     */
    private function bookingsBySchedule(User $member, Collection $schedules): Collection
    {
        if ($schedules->isEmpty()) {
            return collect();
        }

        return $member->classBookings()
            ->whereIn('class_schedule_id', $schedules->pluck('id')->all())
            ->whereNotIn('status', ['cancelled'])
            // For the late-cancel warning (LateCancellation).
            ->with(['membership' => fn ($query) => $query->withoutGlobalScope('gym')->with('membershipPlan')])
            ->get()
            ->keyBy('class_schedule_id');
    }

    /**
     * @return array<string, mixed>
     */
    private function mapSession(ClassSchedule $schedule, ?ClassBooking $booking, User $member): array
    {
        $class = $schedule->gymClass;
        $trainer = $schedule->substituteTrainer ?? $schedule->trainer;
        $startsAt = $schedule->starts_at;

        $durationMinutes = $schedule->duration_minutes
            ?? ($schedule->ends_at !== null ? (int) $startsAt->diffInMinutes($schedule->ends_at) : null)
            ?? $class?->duration_minutes;

        $location = trim((string) ($schedule->location ?? '')) !== ''
            ? trim((string) $schedule->location)
            : trim((string) ($class?->location ?? ''));

        $description = trim((string) ($class?->short_description ?? '')) !== ''
            ? trim((string) $class->short_description)
            : Str::limit(trim((string) ($class?->description ?? '')), 90);

        $level = strtolower(trim((string) ($class?->difficulty_level ?? '')));
        $category = trim((string) ($class?->category ?? ''));

        [$state, $stateLabel] = $this->sessionState($schedule, $booking, $member);

        $spotsAvailable = (int) $schedule->spots_available;
        $lateCancel = $booking !== null ? LateCancellation::rowFields($booking, $schedule) : [];

        return [
            'id' => $schedule->id,
            'date' => $startsAt->toDateString(),
            'time_label' => $startsAt->format('g:i A'),
            'period' => $this->period($startsAt->hour),
            'duration_label' => $durationMinutes !== null && $durationMinutes > 0
                ? __('member_portal.classes.duration_min', ['count' => $durationMinutes])
                : null,
            'name' => $class?->name ?? __('member_portal.defaults.class'),
            'description' => $description !== '' ? $description : null,
            'category' => $category !== '' ? strtolower($category) : null,
            'category_label' => $category !== '' ? $this->categoryLabel($category) : null,
            'level' => in_array($level, self::LEVEL_KEYS, true) ? $level : null,
            'level_label' => in_array($level, self::LEVEL_KEYS, true)
                ? __('member_portal.classes.level_' . $level)
                : null,
            'is_featured' => (bool) ($class?->is_featured ?? false),
            'trainer' => $trainer !== null ? [
                'name' => $trainer->name,
                'initials' => $this->initials((string) $trainer->name),
            ] : null,
            'location' => $location !== '' ? $location : null,
            'spots_available' => $spotsAvailable,
            'capacity' => $schedule->getEffectiveCapacity(),
            'few_spots' => $state === 'book' && $spotsAvailable > 0 && $spotsAvailable <= 3,
            'state' => $state,
            'opens_label' => $state === 'opens_later' ? $stateLabel : null,
            // Why the member cannot book, shown in place of the button.
            'state_note' => $state === 'unavailable' ? $stateLabel : null,
            'booking_status' => $booking?->status,
            'book_path' => $this->shell->routePath('member.classes.book', ['schedule' => $schedule->id]),
            'cancel_path' => $booking !== null
                ? $this->shell->routePath('member.bookings.cancel', ['booking' => $booking->id])
                : null,
            'late_cancel_from' => $lateCancel['late_cancel_from'] ?? null,
            'late_cancel_warning' => $lateCancel['late_cancel_warning'] ?? null,
        ];
    }

    /**
     * Mirrors ClassBookingService: booking window, the member's right to book
     * the class, capacity and waitlist checks, so the button state always
     * matches what the action will do.
     *
     * @return array{0: string, 1: string|null}
     */
    private function sessionState(ClassSchedule $schedule, ?ClassBooking $booking, User $member): array
    {
        if ($booking !== null) {
            return [$booking->status === 'waitlisted' ? 'waitlisted' : 'booked', null];
        }

        $class = $schedule->gymClass;
        $opensAt = $schedule->starts_at->copy()->subHours((int) ($class?->booking_opens_hours ?? 0));
        $closesAt = $schedule->booking_closes_minutes !== null
            ? $schedule->starts_at->copy()->subMinutes((int) $schedule->booking_closes_minutes)
            : $schedule->starts_at->copy()->subHours((int) ($class?->booking_closes_hours ?? 0));

        if (now()->lt($opensAt)) {
            return ['opens_later', __('member_portal.classes.booking_opens', [
                'time' => $opensAt->translatedFormat('D j M, H:i'),
            ])];
        }

        if (now()->gt($closesAt)) {
            return ['closed', null];
        }

        // Checked in the same order as the booking: after the booking window,
        // before capacity. The booking refuses a member who has no
        // membership, owes a payment, has used their credits or whose plan
        // leaves the class out, and a member cannot buy a drop-in here. The
        // page offered Book or Join waitlist anyway, and the click failed.
        if ($class !== null) {
            $refusal = $this->refusals[$class->id] ??= ($this->bookingService->selfBookingRefusal($member, $class) ?? '');

            if ($refusal !== '') {
                return ['unavailable', __('member_portal.classes.unavailable_' . $refusal)];
            }
        }

        if ($schedule->isFull()) {
            return [$schedule->hasWaitlistSpace() ? 'waitlist' : 'full', null];
        }

        return ['book', null];
    }

    private function period(int $hour): string
    {
        return match (true) {
            $hour < 12 => 'morning',
            $hour < 17 => 'afternoon',
            default => 'evening',
        };
    }

    /**
     * @param Collection<int, array<string, mixed>> $sessions
     * @return array<int, array<string, mixed>>
     */
    private function days(Collection $sessions): array
    {
        $countsByDate = $sessions->countBy('date');

        $days = [];
        for ($i = 0; $i < self::WINDOW_DAYS; $i++) {
            $day = today()->addDays($i);
            $days[] = [
                'date' => $day->toDateString(),
                'weekday_label' => $day->translatedFormat('D'),
                'day_label' => $day->translatedFormat('j M'),
                'is_today' => $i === 0,
                'count' => (int) ($countsByDate[$day->toDateString()] ?? 0),
            ];
        }

        return $days;
    }

    /**
     * Filter options come from the sessions actually on the page, so no
     * option ever filters down to an empty list of its own kind.
     *
     * @param Collection<int, array<string, mixed>> $sessions
     * @return array<string, mixed>
     */
    private function filterOptions(Collection $sessions): array
    {
        $categories = $sessions
            ->filter(fn (array $session) => $session['category'] !== null)
            ->unique('category')
            ->sortBy('category_label')
            ->map(fn (array $session) => [
                'value' => $session['category'],
                'label' => $session['category_label'],
            ])
            ->values()
            ->all();

        $locations = $sessions
            ->pluck('location')
            ->filter()
            ->unique()
            ->sort()
            ->map(fn (string $location) => ['value' => $location, 'label' => $location])
            ->values()
            ->all();

        $trainers = $sessions
            ->pluck('trainer.name')
            ->filter()
            ->unique()
            ->sort()
            ->map(fn (string $name) => ['value' => $name, 'label' => $name])
            ->values()
            ->all();

        return [
            'categories' => $categories,
            'locations' => $locations,
            'trainers' => $trainers,
            'periods' => [
                ['value' => 'morning', 'label' => __('member_portal.classes.morning')],
                ['value' => 'afternoon', 'label' => __('member_portal.classes.afternoon')],
                ['value' => 'evening', 'label' => __('member_portal.classes.evening')],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function upcomingBookingsPanel(User $member): array
    {
        $items = $member->classBookings()
            ->whereNotIn('status', ['cancelled'])
            ->with([
                'classSchedule.gymClass',
                'membership' => fn ($query) => $query->withoutGlobalScope('gym')->with('membershipPlan'),
            ])
            ->get()
            ->filter(fn (ClassBooking $booking) => $booking->classSchedule?->starts_at !== null
                && $booking->classSchedule->starts_at->greaterThanOrEqualTo(now()))
            ->sortBy(fn (ClassBooking $booking) => $booking->classSchedule->starts_at->timestamp)
            ->take(3)
            ->values()
            ->map(fn (ClassBooking $booking) => [
                'id' => $booking->id,
                'class_name' => $booking->classSchedule->gymClass?->name ?? __('member_portal.defaults.class'),
                'when_label' => $booking->classSchedule->starts_at->translatedFormat('D, j M')
                    . ' • ' . $booking->classSchedule->starts_at->format('g:i A'),
                'location' => $booking->classSchedule->location
                    ?? $booking->classSchedule->gymClass?->location,
                'status' => $booking->status === 'waitlisted' ? 'waitlisted' : 'confirmed',
                'status_label' => $booking->status === 'waitlisted'
                    ? __('member_portal.classes.waitlisted')
                    : __('member_portal.classes.status_confirmed'),
                'cancel_path' => $booking->canCancel()
                    ? $this->shell->routePath('member.bookings.cancel', ['booking' => $booking->id])
                    : null,
            ] + LateCancellation::rowFields($booking))
            ->all();

        return [
            'items' => $items,
            'manage_href' => $this->shell->routePath('member.bookings'),
        ];
    }

    /**
     * Real class-credit state from the active membership plan: unlimited when
     * the plan has class access without a per-period cap, otherwise the cap
     * minus what was already booked this period.
     *
     * @return array<string, mixed>
     */
    private function creditsPanel(User $member): array
    {
        /** @var Membership|null $membership */
        $membership = $member->activeMembership()->with('membershipPlan')->first();
        $plan = $membership?->membershipPlan;

        if ($membership === null || $plan === null || !$plan->has_class_access) {
            return ['show' => false];
        }

        $limit = $plan->class_bookings_per_period;
        $renewsAt = $membership->next_billing_date ?? $membership->end_date;

        if ($limit === null) {
            return [
                'show' => true,
                'unlimited' => true,
                'headline' => __('member_portal.classes.credits_unlimited'),
                'renews_label' => null,
            ];
        }

        // The same count the booking check uses, so the panel and the Book
        // button never disagree about what is left.
        $used = $membership->classesBookedThisPeriod();
        $remaining = max(0, (int) $limit - $used);

        // Classes booked for after this period count now too (so a renewal
        // cannot hand out a second allowance on top of them). Say so, or a
        // member who has been to two classes reads "4 of 4 used".
        $ahead = $used > 0 ? $membership->classesBookedAheadOfThisPeriod() : 0;
        $usedReplace = [
            'used' => min((int) $limit, $used),
            'total' => (int) $limit,
            'ahead' => $ahead,
        ];

        return [
            'show' => true,
            'unlimited' => false,
            'remaining' => $remaining,
            'headline' => trans_choice('member_portal.classes.credits_remaining', $remaining, ['count' => $remaining]),
            'used_label' => $ahead > 0
                ? trans_choice('member_portal.classes.credits_used_ahead', $ahead, $usedReplace)
                : __('member_portal.classes.credits_used', $usedReplace),
            'renews_label' => $renewsAt !== null
                ? __('member_portal.classes.credits_renews', ['date' => $renewsAt->translatedFormat('j M Y')])
                : null,
        ];
    }

    /**
     * The member's most booked class types, from their real booking history.
     *
     * @return array<string, mixed>
     */
    private function favouritesPanel(User $member): array
    {
        $counts = $member->classBookings()
            ->whereIn('status', ['confirmed', 'attended'])
            ->with(['classSchedule.gymClass'])
            ->get()
            ->map(fn (ClassBooking $booking) => $booking->classSchedule?->gymClass?->name)
            ->filter()
            ->countBy()
            ->sortDesc()
            ->take(3);

        return [
            'show' => $counts->isNotEmpty(),
            'items' => $counts
                ->map(fn (int $count, string $name) => [
                    'label' => $name,
                    'count_label' => trans_choice('member_portal.classes.times_booked', $count, ['count' => $count]),
                ])
                ->values()
                ->all(),
        ];
    }

    private function categoryLabel(string $category): string
    {
        $normalized = strtolower(trim($category));

        return $normalized === 'hiit' ? 'HIIT' : Str::ucfirst($normalized);
    }

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $initials = '';

        foreach (array_slice($parts, 0, 2) as $part) {
            $initials .= Str::upper(Str::substr($part, 0, 1));
        }

        return $initials !== '' ? $initials : '?';
    }

    /**
     * Static UI strings, translated server-side so the React app stays
     * locale-agnostic.
     *
     * @return array<string, string>
     */
    private function strings(): array
    {
        return [
            'search_placeholder' => __('member_portal.classes.search_placeholder'),
            'class_type' => __('member_portal.classes.class_type'),
            'time_of_day' => __('member_portal.classes.time_of_day'),
            'all' => __('member_portal.classes.all'),
            'all_locations' => __('member_portal.classes.all_locations'),
            'all_trainers' => __('member_portal.classes.all_trainers'),
            'todays_classes' => __('member_portal.classes.todays_classes'),
            'this_week' => __('member_portal.classes.this_week'),
            'prev_days' => __('member_portal.classes.prev_days'),
            'next_days' => __('member_portal.classes.next_days'),
            'popular' => __('member_portal.classes.popular'),
            'beginner_friendly' => __('member_portal.classes.beginner_friendly'),
            'few_spots_left' => __('member_portal.classes.few_spots_left'),
            'spots_left_short' => __('member_portal.classes.spots_left_short'),
            'book_now' => __('member_portal.classes.book_now'),
            'join_waitlist' => __('member_portal.classes.join_waitlist'),
            'booked' => __('member_portal.classes.booked'),
            'waitlisted' => __('member_portal.classes.waitlisted'),
            'full' => __('member_portal.classes.full'),
            'booking_closed' => __('member_portal.classes.booking_closed'),
            'cancel_booking' => __('member_portal.classes.cancel_booking'),
            'booking_busy' => __('member_portal.classes.booking_busy'),
            'cancelling' => __('member_portal.classes.cancelling'),
            'showing' => __('member_portal.classes.showing'),
            'load_more' => __('member_portal.classes.load_more'),
            'empty' => __('member_portal.classes.empty'),
            'no_matches' => __('member_portal.classes.no_matches'),
            'no_sessions_day' => __('member_portal.classes.no_sessions_day'),
            'clear_filters' => __('member_portal.classes.clear_filters'),
            'upcoming_title' => __('member_portal.classes.upcoming_title'),
            'manage_bookings' => __('member_portal.classes.manage_bookings'),
            'no_upcoming' => __('member_portal.classes.no_upcoming'),
            'credits_title' => __('member_portal.classes.credits_title'),
            'most_booked_title' => __('member_portal.classes.most_booked_title'),
            'error_generic' => __('member_portal.classes.error_generic'),
        ];
    }
}
