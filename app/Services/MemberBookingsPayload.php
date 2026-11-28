<?php

namespace App\Services;

use App\Models\ClassBooking;
use App\Models\User;
use App\Support\MemberPortal\LateCancellation;
use App\Support\MemberPortal\MemberPortalShell;
use App\Support\MemberPortal\MemberPortalViewModelBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Builds the JSON payload for the React member portal bookings page
 * (/member/bookings): portal shell, booking stats, the upcoming sessions
 * table with its day strip, filterable booking history, the monthly
 * attendance summary and the member's most booked class types.
 */
class MemberBookingsPayload
{
    public const UPCOMING_LIMIT = 50;
    public const HISTORY_LIMIT = 150;
    public const HISTORY_PAGE_SIZE = 8;
    public const DAY_WINDOW = 14;

    public function __construct(
        private readonly MemberPortalViewModelBuilder $builder,
        private readonly MemberPortalShell $shell,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(User $member): array
    {
        $base = $this->builder->bookings($member);
        $gymName = (string) data_get($base, 'gym.name', __('member_portal.defaults.gym'));

        return array_merge(
            $this->shell->build($member, $base, 'bookings', 'member.bookings'),
            $this->data($member),
            [
                'meta' => [
                    'title' => $gymName . ' · ' . __('member_portal.bookings.title'),
                    'locale' => app()->getLocale(),
                ],
                'hero' => [
                    'title' => __('member_portal.bookings.title'),
                    'copy' => __('member_portal.bookings.subtitle'),
                ],
                'links' => [
                    'classes' => $this->shell->routePath('member.classes.index'),
                    'support' => $this->shell->routePath('member.support.create'),
                ],
                't' => array_merge($this->shell->strings(), $this->strings()),
            ],
        );
    }

    /**
     * The refreshable page data, returned after a cancel action so the
     * whole page re-renders without a reload.
     *
     * @return array<string, mixed>
     */
    public function data(User $member): array
    {
        $bookings = $member->classBookings()
            ->with([
                'classSchedule.gymClass',
                'classSchedule.trainer',
                'classSchedule.substituteTrainer',
                // For the late-cancel warning (LateCancellation).
                'membership' => fn ($query) => $query->withoutGlobalScope('gym')->with('membershipPlan'),
            ])
            ->get()
            ->filter(fn (ClassBooking $booking) => $booking->classSchedule?->starts_at !== null);

        $now = now();

        $upcomingAll = $bookings
            ->filter(fn (ClassBooking $booking) => $booking->status !== 'cancelled'
                && $booking->classSchedule->starts_at->greaterThanOrEqualTo($now))
            ->sortBy(fn (ClassBooking $booking) => $booking->classSchedule->starts_at->timestamp)
            ->values();

        $past = $bookings
            ->filter(fn (ClassBooking $booking) => $booking->classSchedule->starts_at->lt($now))
            ->sortByDesc(fn (ClassBooking $booking) => $booking->classSchedule->starts_at->timestamp)
            ->values();

        // Cancelled future bookings still belong in the history list, so the
        // member can see what they cancelled.
        $cancelledUpcoming = $bookings
            ->filter(fn (ClassBooking $booking) => $booking->status === 'cancelled'
                && $booking->classSchedule->starts_at->greaterThanOrEqualTo($now))
            ->sortByDesc(fn (ClassBooking $booking) => $booking->classSchedule->starts_at->timestamp)
            ->values();

        $history = $cancelledUpcoming->concat($past)->take(self::HISTORY_LIMIT)->values();

        return [
            // The gym's date. The history filter's "Last 30 days" cut-off is
            // counted from this; the browser's clock gave the UTC date, a day
            // out for a UK gym just after midnight in summer.
            'today' => today()->toDateString(),
            'stats' => $this->stats($bookings, $upcomingAll, $past),
            'days' => $this->days($upcomingAll),
            'upcoming' => $upcomingAll
                ->take(self::UPCOMING_LIMIT)
                ->map(fn (ClassBooking $booking) => $this->mapUpcoming($booking))
                ->values()
                ->all(),
            'history' => [
                'rows' => $history->map(fn (ClassBooking $booking) => $this->mapHistory($booking))->values()->all(),
                'page_size' => self::HISTORY_PAGE_SIZE,
            ],
            'attendance' => $this->attendance($past),
            'favourites' => $this->favourites($bookings),
        ];
    }

    /**
     * @param Collection<int, ClassBooking> $bookings
     * @param Collection<int, ClassBooking> $upcomingAll
     * @param Collection<int, ClassBooking> $past
     * @return array<string, mixed>
     */
    private function stats(Collection $bookings, Collection $upcomingAll, Collection $past): array
    {
        $month = $this->monthCounts($past);
        $next = $upcomingAll->first()?->classSchedule?->starts_at;

        return [
            'upcoming' => [
                'value' => $upcomingAll->count(),
                'next_label' => $next !== null
                    ? __('member_portal.bookings.stats_next', ['when' => $this->nextLabel($next)])
                    : null,
            ],
            'attended_month' => [
                'value' => $month['attended'],
                'rate_label' => $month['rate'] !== null
                    ? __('member_portal.bookings.stats_rate', ['rate' => $month['rate']])
                    : null,
            ],
            'missed_month' => [
                'value' => $month['missed'],
            ],
            'total' => [
                'value' => $bookings->count(),
            ],
        ];
    }

    private function nextLabel(Carbon $startsAt): string
    {
        $day = match (true) {
            $startsAt->isToday() => __('member_portal.bookings.today'),
            $startsAt->isTomorrow() => __('member_portal.bookings.tomorrow'),
            default => $startsAt->translatedFormat('D, j M'),
        };

        return $day . ', ' . $startsAt->format('g:i A');
    }

    /**
     * Attended / missed / late-cancel counts for sessions that started this
     * month. The rate only counts sessions with a recorded outcome.
     *
     * @param Collection<int, ClassBooking> $past
     * @return array{attended: int, missed: int, late_cancel: int, rate: int|null}
     */
    private function monthCounts(Collection $past): array
    {
        $monthPast = $past->filter(
            fn (ClassBooking $booking) => $booking->classSchedule->starts_at->isSameMonth(now())
        );

        $attended = $monthPast->where('status', 'attended')->count();
        $missed = $monthPast->where('status', 'no_show')->count();
        $lateCancel = $monthPast
            ->filter(fn (ClassBooking $booking) => $booking->status === 'cancelled' && $booking->late_cancellation)
            ->count();

        $withOutcome = $attended + $missed + $lateCancel;

        return [
            'attended' => $attended,
            'missed' => $missed,
            'late_cancel' => $lateCancel,
            'rate' => $withOutcome > 0 ? (int) round($attended / $withOutcome * 100) : null,
        ];
    }

    /**
     * The next 14 days with the member's booking count per day, for the
     * day strip above the upcoming sessions table.
     *
     * @param Collection<int, ClassBooking> $upcomingAll
     * @return array<int, array<string, mixed>>
     */
    private function days(Collection $upcomingAll): array
    {
        $countsByDate = $upcomingAll->countBy(
            fn (ClassBooking $booking) => $booking->classSchedule->starts_at->toDateString()
        );

        $days = [];
        for ($i = 0; $i < self::DAY_WINDOW; $i++) {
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
     * @return array<string, mixed>
     */
    private function mapUpcoming(ClassBooking $booking): array
    {
        $schedule = $booking->classSchedule;
        $startsAt = $schedule->starts_at;

        [$statusLabel, $statusTone] = match (true) {
            $booking->status === 'waitlisted' => [__('member_portal.classes.waitlisted'), 'amber'],
            $booking->hasCheckedIn() => [__('member_portal.bookings.status_checked_in'), 'blue'],
            default => [__('member_portal.classes.status_confirmed'), 'green'],
        };

        return array_merge($this->mapCommon($booking), [
            'status' => (string) $booking->status,
            'status_label' => $statusLabel,
            'status_tone' => $statusTone,
            'waitlist_position' => $booking->status === 'waitlisted' ? $booking->waitlist_position : null,
            'reference' => (string) $booking->booking_reference,
            'booked_label' => $booking->booked_at?->translatedFormat('j M Y'),
            'cancel_path' => $booking->canCancel()
                ? $this->shell->routePath('member.bookings.cancel', ['booking' => $booking->id])
                : null,
        ], LateCancellation::rowFields($booking));
    }

    /**
     * @return array<string, mixed>
     */
    private function mapHistory(ClassBooking $booking): array
    {
        [$outcome, $tone] = match (true) {
            $booking->status === 'attended' => ['attended', 'green'],
            $booking->status === 'no_show' => ['missed', 'red'],
            $booking->status === 'cancelled' && $booking->late_cancellation => ['late_cancel', 'amber'],
            $booking->status === 'cancelled' => ['cancelled', 'muted'],
            default => ['booked', 'muted'],
        };

        $notes = trim((string) ($booking->notes ?? ''));

        return array_merge($this->mapCommon($booking), [
            'outcome' => $outcome,
            'outcome_label' => __('member_portal.bookings.outcome_' . $outcome),
            'outcome_tone' => $tone,
            'notes' => $notes !== '' ? $notes : null,
        ]);
    }

    /**
     * Fields shared by the upcoming and history rows.
     *
     * @return array<string, mixed>
     */
    private function mapCommon(ClassBooking $booking): array
    {
        $schedule = $booking->classSchedule;
        $class = $schedule->gymClass;
        $startsAt = $schedule->starts_at;
        $trainer = $schedule->substituteTrainer ?? $schedule->trainer;

        $durationMinutes = $schedule->duration_minutes
            ?? ($schedule->ends_at !== null ? (int) $startsAt->diffInMinutes($schedule->ends_at) : null)
            ?? $class?->duration_minutes;

        $location = trim((string) ($schedule->location ?? '')) !== ''
            ? trim((string) $schedule->location)
            : trim((string) ($class?->location ?? ''));

        $category = trim((string) ($class?->category ?? ''));

        return [
            'id' => (int) $booking->id,
            'date' => $startsAt->toDateString(),
            'class_name' => $class?->name ?? __('member_portal.defaults.class'),
            'category' => $category !== '' ? strtolower($category) : null,
            'category_label' => $category !== '' ? $this->categoryLabel($category) : null,
            'is_featured' => (bool) ($class?->is_featured ?? false),
            'date_label' => $startsAt->translatedFormat('D, j M'),
            'time_label' => $startsAt->format('g:i A'),
            'duration_label' => $durationMinutes !== null && $durationMinutes > 0
                ? __('member_portal.classes.duration_min', ['count' => $durationMinutes])
                : null,
            'trainer' => $trainer !== null ? [
                'name' => $trainer->name,
                'initials' => $this->initials((string) $trainer->name),
            ] : null,
            'location' => $location !== '' ? $location : null,
        ];
    }

    /**
     * This month's attended / late-cancel / missed counts for the
     * attendance summary donut.
     *
     * @param Collection<int, ClassBooking> $past
     * @return array<string, mixed>
     */
    private function attendance(Collection $past): array
    {
        $month = $this->monthCounts($past);

        return [
            'attended' => $month['attended'],
            'late_cancel' => $month['late_cancel'],
            'missed' => $month['missed'],
            'rate_label' => $month['rate'] !== null
                ? __('member_portal.bookings.stats_rate', ['rate' => $month['rate']])
                : null,
        ];
    }

    /**
     * The member's most booked class types across their whole history,
     * grouped by class category (falling back to the class name).
     *
     * @param Collection<int, ClassBooking> $bookings
     * @return array<int, array<string, mixed>>
     */
    private function favourites(Collection $bookings): array
    {
        return $bookings
            ->filter(fn (ClassBooking $booking) => $booking->status !== 'cancelled')
            ->map(function (ClassBooking $booking) {
                $category = trim((string) ($booking->classSchedule->gymClass?->category ?? ''));

                return $category !== ''
                    ? $this->categoryLabel($category)
                    : $booking->classSchedule->gymClass?->name;
            })
            ->filter()
            ->countBy()
            ->sortDesc()
            ->take(5)
            ->map(fn (int $count, string $label) => ['label' => $label, 'count' => $count])
            ->values()
            ->all();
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
            'stats_upcoming' => __('member_portal.bookings.stats_upcoming'),
            'stats_attended_month' => __('member_portal.bookings.stats_attended_month'),
            'stats_missed' => __('member_portal.bookings.stats_missed'),
            'stats_this_month' => __('member_portal.bookings.stats_this_month'),
            'stats_total' => __('member_portal.bookings.stats_total'),
            'stats_all_time' => __('member_portal.bookings.stats_all_time'),
            'upcoming_title' => __('member_portal.bookings.upcoming_title'),
            'history_title' => __('member_portal.bookings.history_title'),
            'all_days' => __('member_portal.bookings.all_days'),
            'prev_days' => __('member_portal.classes.prev_days'),
            'next_days' => __('member_portal.classes.next_days'),
            'col_class' => __('member_portal.bookings.col_class'),
            'col_date' => __('member_portal.bookings.col_date'),
            'col_time' => __('member_portal.bookings.col_time'),
            'col_trainer' => __('member_portal.bookings.col_trainer'),
            'col_location' => __('member_portal.bookings.col_location'),
            'col_type' => __('member_portal.bookings.col_type'),
            'col_status' => __('member_portal.bookings.col_status'),
            'col_outcome' => __('member_portal.bookings.col_outcome'),
            'col_notes' => __('member_portal.bookings.col_notes'),
            'popular' => __('member_portal.classes.popular'),
            'details' => __('member_portal.bookings.details'),
            'booking_ref' => __('member_portal.bookings.booking_ref'),
            'booked_on' => __('member_portal.bookings.booked_on'),
            'waitlist_position' => __('member_portal.bookings.waitlist_position'),
            'no_upcoming' => __('member_portal.dashboard.no_booked_classes'),
            'no_history' => __('member_portal.bookings.no_recent'),
            'no_matches' => __('member_portal.classes.no_matches'),
            'clear_filters' => __('member_portal.classes.clear_filters'),
            'search_history' => __('member_portal.bookings.search_history'),
            'all_outcomes' => __('member_portal.bookings.all_outcomes'),
            'all_types' => __('member_portal.bookings.all_types'),
            'all_trainers' => __('member_portal.classes.all_trainers'),
            'period_30' => __('member_portal.bookings.period_30'),
            'period_90' => __('member_portal.bookings.period_90'),
            'period_year' => __('member_portal.bookings.period_year'),
            'period_all' => __('member_portal.bookings.period_all'),
            'export' => __('member_portal.bookings.export'),
            'view_more' => __('member_portal.bookings.view_more'),
            'attendance_title' => __('member_portal.bookings.attendance_title'),
            'attendance_empty' => __('member_portal.bookings.attendance_empty'),
            'outcome_attended' => __('member_portal.bookings.outcome_attended'),
            'outcome_late_cancel' => __('member_portal.bookings.outcome_late_cancel'),
            'outcome_missed' => __('member_portal.bookings.outcome_missed'),
            'outcome_cancelled' => __('member_portal.bookings.outcome_cancelled'),
            'outcome_booked' => __('member_portal.bookings.outcome_booked'),
            'fav_title' => __('member_portal.bookings.fav_title'),
            'help_title' => __('member_portal.bookings.help_title'),
            'help_copy' => __('member_portal.bookings.help_copy'),
            'help_cta' => __('member_portal.bookings.help_cta'),
            'book_title' => __('member_portal.bookings.book_title'),
            'book_copy' => __('member_portal.bookings.book_copy'),
            'book_a_class' => __('member_portal.classes.title'),
            'cancel_booking' => __('member_portal.classes.cancel_booking'),
            'cancelling' => __('member_portal.classes.cancelling'),
            'error_generic' => __('member_portal.classes.error_generic'),
        ];
    }
}
