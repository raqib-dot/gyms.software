<?php

namespace App\Services;

use App\Models\CheckIn;
use App\Models\User;
use App\Support\MemberPortal\MemberPortalShell;
use App\Support\MemberPortal\MemberPortalViewModelBuilder;
use Illuminate\Support\Carbon;

/**
 * Builds the JSON payload for the React member visits page (/member/visits):
 * portal shell, visit stat tiles, activity chart buckets, the paginated
 * recent-visits table, the visit calendar and the right-rail stat cards.
 */
class MemberVisitsPayload
{
    public const PER_PAGE = 8;

    /**
     * Timestamps win over duration_minutes: some stored durations carry a
     * different sign convention, so a session only counts when a real
     * checkout time exists after the check-in.
     */
    private const DURATION_SQL = 'TIMESTAMPDIFF(MINUTE, checked_in_at, checked_out_at)';

    public function __construct(
        private readonly MemberPortalViewModelBuilder $builder,
        private readonly MemberPortalShell $shell,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(User $member): array
    {
        $base = $this->builder->visits($member);

        $gymName = (string) data_get($base, 'gym.name', __('member_portal.defaults.gym'));
        $dayCounts = $this->dayCounts($member);
        $streak = $this->streak($dayCounts);

        return array_merge($this->shell->build($member, $base, 'visits', 'member.visits'), [
            'meta' => [
                'title' => $gymName . ' ' . __('member_portal.visits.title'),
                'locale' => app()->getLocale(),
            ],
            'hero' => [
                'eyebrow' => __('member_portal.visits.eyebrow'),
                'title' => __('member_portal.visits.title'),
                'copy' => __('member_portal.visits.subtitle'),
                'card_button' => [
                    'label' => __('member_portal.visits.view_card'),
                    'href' => $this->shell->routePath('member.card'),
                ],
            ],
            'stats' => $this->stats($member, $dayCounts, $streak),
            'activity' => [
                'title' => __('member_portal.visits.activity_title'),
                'views' => $this->activityViews($dayCounts),
            ],
            'recent' => array_merge(
                [
                    'title' => __('member_portal.visits.recent_title'),
                    'subtitle' => __('member_portal.visits.recent_subtitle', ['gym' => $gymName]),
                    'data_path' => $this->shell->routePath('member.visits.data'),
                ],
                $this->visitsPage($member, 1),
            ),
            'calendar' => $this->calendar($dayCounts),
            'streak' => [
                'title' => __('member_portal.visits.streak_title'),
                'value' => trans_choice('member_portal.visits.streak_days', $streak, ['count' => $streak]),
                'copy' => $streak > 0
                    ? __('member_portal.visits.streak_copy_active')
                    : __('member_portal.visits.streak_copy_idle'),
                'active' => $streak > 0,
            ],
            'visit_stats' => [
                'title' => __('member_portal.visits.stats_title'),
                'rows' => $this->visitStatRows($member, $dayCounts),
            ],
            'quote' => [
                'text' => __('member_portal.visits.quote'),
                'attribution' => __('member_portal.visits.quote_attribution'),
            ],
            't' => array_merge($this->shell->strings(), $this->strings()),
        ]);
    }

    /**
     * One page of the recent-visits table; also served by the JSON data
     * endpoint that powers "View all" / "Load more".
     *
     * @return array<string, mixed>
     */
    public function visitsPage(User $member, int $page): array
    {
        $member->loadMissing('gym');

        $paginator = $member->checkIns()
            ->orderByDesc('checked_in_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', max(1, $page));

        return [
            'rows' => $paginator->getCollection()
                ->map(fn (CheckIn $checkIn) => $this->mapRow($member, $checkIn))
                ->values()
                ->all(),
            'page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'total' => $paginator->total(),
        ];
    }

    /**
     * Valid check-in counts keyed by date (Y-m-d, ascending). Feeds the
     * stat tiles, chart buckets, calendar and streaks from a single query.
     *
     * @return array<string, int>
     */
    private function dayCounts(User $member): array
    {
        return $member->checkIns()
            ->valid()
            ->selectRaw('DATE(checked_in_at) as visit_day, COUNT(*) as visit_count')
            ->groupBy('visit_day')
            ->orderBy('visit_day')
            ->pluck('visit_count', 'visit_day')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /**
     * @param array<string, int> $dayCounts
     */
    private function streak(array $dayCounts): int
    {
        // A streak survives until a full day is missed: count consecutive
        // visit days backwards from today, or from yesterday when today has
        // no check-in yet.
        $cursor = isset($dayCounts[today()->toDateString()]) ? today() : today()->subDay();

        $streak = 0;
        while (isset($dayCounts[$cursor->toDateString()])) {
            $streak++;
            $cursor = $cursor->subDay();
        }

        return $streak;
    }

    /**
     * @param array<string, int> $dayCounts
     * @return array<int, array<string, mixed>>
     */
    private function stats(User $member, array $dayCounts, int $streak): array
    {
        $monthPrefix = now()->format('Y-m');
        $thisMonth = 0;
        foreach ($dayCounts as $day => $count) {
            if (str_starts_with($day, $monthPrefix)) {
                $thisMonth += $count;
            }
        }

        $avgMinutes = $this->completedSessions($member)
            ->selectRaw('AVG(' . self::DURATION_SQL . ') as avg_minutes')
            ->value('avg_minutes');

        return [
            [
                'key' => 'total',
                'label' => __('member_portal.visits.stat_total'),
                'value' => (string) array_sum($dayCounts),
                'sub' => __('member_portal.visits.stat_total_sub'),
            ],
            [
                'key' => 'streak',
                'label' => __('member_portal.visits.stat_streak'),
                'value' => (string) $streak,
                'sub' => __('member_portal.visits.stat_streak_sub'),
            ],
            [
                'key' => 'month',
                'label' => __('member_portal.visits.stat_month'),
                'value' => (string) $thisMonth,
                'sub' => __('member_portal.visits.stat_month_sub'),
            ],
            [
                'key' => 'avg',
                'label' => __('member_portal.visits.stat_avg'),
                'value' => $avgMinutes !== null ? $this->durationLabel((int) round((float) $avgMinutes)) : '—',
                'sub' => __('member_portal.visits.stat_avg_sub'),
            ],
        ];
    }

    /**
     * @param array<string, int> $dayCounts
     * @return array<int, array<string, mixed>>
     */
    private function activityViews(array $dayCounts): array
    {
        $weekStart = now()->startOfWeek()->subWeeks(11);
        $weeks = [];
        for ($i = 0; $i < 12; $i++) {
            $start = $weekStart->copy()->addWeeks($i);
            $weeks[] = [
                'label' => $start->translatedFormat('j M'),
                'count' => $this->countBetween($dayCounts, $start, $start->copy()->addDays(6)),
            ];
        }

        $monthStart = now()->startOfMonth()->subMonths(11);
        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $start = $monthStart->copy()->addMonths($i);
            $months[] = [
                'label' => $start->translatedFormat('M'),
                'count' => $this->countBetween($dayCounts, $start, $start->copy()->endOfMonth()),
            ];
        }

        $firstDay = array_key_first($dayCounts);
        $firstYear = $firstDay !== null ? (int) substr($firstDay, 0, 4) : now()->year;
        $firstYear = max($firstYear, now()->year - 5);
        $years = [];
        for ($year = $firstYear; $year <= now()->year; $year++) {
            $start = Carbon::create($year)->startOfYear();
            $years[] = [
                'label' => (string) $year,
                'count' => $this->countBetween($dayCounts, $start, $start->copy()->endOfYear()),
            ];
        }

        return [
            [
                'key' => 'weeks',
                'label' => __('member_portal.visits.activity_weeks'),
                'subtitle' => __('member_portal.visits.activity_sub_weeks'),
                'bars' => $weeks,
            ],
            [
                'key' => 'months',
                'label' => __('member_portal.visits.activity_months'),
                'subtitle' => __('member_portal.visits.activity_sub_months'),
                'bars' => $months,
            ],
            [
                'key' => 'years',
                'label' => __('member_portal.visits.activity_year'),
                'subtitle' => __('member_portal.visits.activity_sub_years'),
                'bars' => $years,
            ],
        ];
    }

    /**
     * @param array<string, int> $dayCounts
     */
    private function countBetween(array $dayCounts, Carbon $from, Carbon $to): int
    {
        $fromKey = $from->toDateString();
        $toKey = $to->toDateString();

        $count = 0;
        foreach ($dayCounts as $day => $dayCount) {
            if ($day >= $fromKey && $day <= $toKey) {
                $count += $dayCount;
            }
        }

        return $count;
    }

    /**
     * @param array<string, int> $dayCounts
     * @return array<string, mixed>
     */
    private function calendar(array $dayCounts): array
    {
        $monthNames = [];
        for ($month = 1; $month <= 12; $month++) {
            $monthNames[] = now()->startOfYear()->month($month)->translatedFormat('F');
        }

        $weekdayLabels = [];
        $weekStart = now()->startOfWeek();
        for ($i = 0; $i < 7; $i++) {
            $weekdayLabels[] = $weekStart->copy()->addDays($i)->translatedFormat('D');
        }

        $firstDay = array_key_first($dayCounts);

        return [
            'days' => $dayCounts === [] ? (object) [] : $dayCounts,
            'today' => today()->toDateString(),
            'current_month' => now()->format('Y-m'),
            'min_month' => $firstDay !== null ? substr($firstDay, 0, 7) : now()->format('Y-m'),
            'month_names' => $monthNames,
            'weekday_labels' => $weekdayLabels,
        ];
    }

    /**
     * @param array<string, int> $dayCounts
     * @return array<int, array<string, mixed>>
     */
    private function visitStatRows(User $member, array $dayCounts): array
    {
        $rows = [];

        $longest = $this->completedSessions($member)
            ->selectRaw(self::DURATION_SQL . ' as session_minutes, checked_in_at')
            ->orderByDesc('session_minutes')
            ->first();

        if ($longest !== null) {
            $rows[] = [
                'key' => 'longest',
                'icon' => 'clock',
                'label' => __('member_portal.visits.longest_session'),
                'value' => $this->durationLabel((int) $longest->session_minutes),
                'sub' => $longest->checked_in_at?->translatedFormat('D, j M Y'),
            ];
        }

        $bestWeekStart = null;
        $bestWeekCount = 0;
        $weekTotals = [];
        foreach ($dayCounts as $day => $count) {
            $start = Carbon::parse($day)->startOfWeek()->toDateString();
            $weekTotals[$start] = ($weekTotals[$start] ?? 0) + $count;
            if ($weekTotals[$start] > $bestWeekCount) {
                $bestWeekCount = $weekTotals[$start];
                $bestWeekStart = $start;
            }
        }

        if ($bestWeekStart !== null) {
            $rows[] = [
                'key' => 'best_week',
                'icon' => 'chart',
                'label' => __('member_portal.visits.most_visits_week'),
                'value' => trans_choice('member_portal.visits.visits_count', $bestWeekCount, ['count' => $bestWeekCount]),
                'sub' => __('member_portal.visits.week_of', [
                    'date' => Carbon::parse($bestWeekStart)->translatedFormat('j M'),
                ]),
            ];
        }

        $firstDay = array_key_first($dayCounts);
        if ($firstDay !== null) {
            $rows[] = [
                'key' => 'first',
                'icon' => 'calendar',
                'label' => __('member_portal.visits.first_visit'),
                'value' => Carbon::parse($firstDay)->translatedFormat('j M Y'),
                'sub' => $member->created_at !== null
                    ? __('member_portal.visits.member_since', ['date' => $member->created_at->translatedFormat('j M Y')])
                    : null,
            ];
        }

        return $rows;
    }

    private function completedSessions(User $member)
    {
        return $member->checkIns()
            ->valid()
            ->whereNotNull('checked_out_at')
            ->whereColumn('checked_out_at', '>', 'checked_in_at');
    }

    /**
     * @return array<string, mixed>
     */
    private function mapRow(User $member, CheckIn $checkIn): array
    {
        $in = $checkIn->checked_in_at;
        $out = $checkIn->checked_out_at;
        $ok = (bool) $checkIn->is_valid
            && in_array(strtolower((string) $checkIn->status), ['', 'success', 'allowed', 'completed'], true);

        $durationLabel = null;
        if ($in !== null && $out !== null && $out->greaterThan($in)) {
            $durationLabel = $this->durationLabel((int) $in->diffInMinutes($out));
        }

        $gymName = $member->gym?->name;
        $location = trim((string) $checkIn->location);

        return [
            'id' => $checkIn->id,
            'date_label' => $in?->translatedFormat('D, j M Y'),
            'time_label' => $in?->format('g:i A'),
            'location' => $location !== '' ? $location : $gymName,
            'location_sub' => $location !== '' ? $gymName : null,
            'method' => (string) $checkIn->check_in_method,
            'method_label' => $this->methodLabel((string) $checkIn->check_in_method),
            'ok' => $ok,
            'status_label' => $ok
                ? __('member_portal.visits.verified')
                : __('member_portal.visits.failed'),
            'duration_label' => $durationLabel,
            'photo_url' => $checkIn->webcam_capture_id !== null
                ? $this->shell->routePath('member.visits.photo', $checkIn)
                : null,
            'checked_out_label' => $out !== null && $in !== null && $out->greaterThan($in) ? $out->format('g:i A') : null,
            'note' => $ok ? null : ($checkIn->failure_reason_display ?? $checkIn->validation_message),
        ];
    }

    private function methodLabel(string $method): string
    {
        return match ($method) {
            'qr_code' => __('member_portal.card.activity_method_qr'),
            'pin' => __('member_portal.card.activity_method_pin'),
            'biometric' => __('member_portal.card.activity_method_biometric'),
            'card' => __('member_portal.card.activity_method_card'),
            'manual' => __('member_portal.card.activity_method_manual'),
            'guest' => __('member_portal.card.activity_method_guest'),
            default => ucfirst(str_replace('_', ' ', $method)),
        };
    }

    private function durationLabel(int $minutes): string
    {
        $minutes = max(0, $minutes);
        $hours = intdiv($minutes, 60);
        $mins = $minutes % 60;

        return $hours > 0 ? "{$hours}h {$mins}m" : "{$mins}m";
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
            'activity_empty' => __('member_portal.visits.activity_empty'),
            'col_date' => __('member_portal.visits.col_date'),
            'col_location' => __('member_portal.visits.col_location'),
            'col_method' => __('member_portal.visits.col_method'),
            'col_duration' => __('member_portal.visits.col_duration'),
            'col_photo' => __('member_portal.visits.col_photo'),
            'view_all' => __('member_portal.visits.view_all'),
            'load_more' => __('member_portal.visits.load_more'),
            'loading' => __('member_portal.visits.loading'),
            'load_error' => __('member_portal.visits.load_error'),
            'empty' => __('member_portal.visits.empty'),
            'photo_alt' => __('member_portal.visits.photo_alt'),
            'no_photo' => __('member_portal.visits.no_photo'),
            'detail_out' => __('member_portal.visits.detail_out'),
            'detail_not_checked_out' => __('member_portal.visits.detail_not_checked_out'),
            'row_details' => __('member_portal.visits.row_details'),
            'prev_month' => __('member_portal.visits.prev_month'),
            'next_month' => __('member_portal.visits.next_month'),
            'calendar_visits' => __('member_portal.visits.calendar_visits'),
        ];
    }
}
