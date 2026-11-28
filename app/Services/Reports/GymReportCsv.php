<?php

namespace App\Services\Reports;

use App\Models\ClassBooking;
use App\Services\AttendanceReportPayload;
use App\Services\MembershipReportPayload;
use App\Services\RevenueReportPayload;
use App\Support\CsvCell;
use Carbon\Carbon;

/**
 * Builds the gym report CSVs as strings, so the same bytes can be streamed
 * from the export buttons and attached to scheduled report emails.
 *
 * Each file applies the filters the report page had on, through the page's
 * own queries where it can, so an export taken with a filter on (card
 * payments only, one location) holds the same rows as the screen and the
 * PDF. Scheduled emails pass no filters and get the whole gym.
 */
class GymReportCsv
{
    /** Check-ins read per query by the attendance file. */
    protected const ATTENDANCE_BATCH_SIZE = 1000;

    public function __construct(
        private readonly RevenueReportPayload $revenueReport,
        private readonly MembershipReportPayload $membershipReport,
        private readonly AttendanceReportPayload $attendanceReport,
    ) {
    }

    /**
     * @param  array<string, mixed>  $filters  That report's normalizeFilters() output; empty means no filter.
     */
    public function build(string $type, int $gymId, Carbon $from, Carbon $to, array $overviewPayload = [], array $filters = []): string
    {
        return match ($type) {
            'overview' => $this->overview($overviewPayload),
            'revenue' => $this->revenue($gymId, $from, $to, $filters),
            'memberships' => $this->memberships($gymId, $from, $to, $filters),
            'attendance' => $this->attendance($gymId, $from, $to, $filters),
            'classes' => $this->classes($gymId, $from, $to, $filters),
            default => throw new \InvalidArgumentException("Unknown report type: {$type}"),
        };
    }

    /**
     * A summary of every widget on the reports overview page.
     *
     * @param  array<string, mixed>  $payload  Output of ReportsOverviewPayload::build().
     */
    public function overview(array $payload): string
    {
        $handle = $this->open();
        $symbol = (string) ($payload['meta']['currency_symbol'] ?? '');

        fputcsv($handle, ['Overview Report']);
        fputcsv($handle, ['Period', $payload['filters']['range_label'] ?? '']);
        fputcsv($handle, []);

        fputcsv($handle, ['Metric', 'Value', 'Change']);
        foreach ($payload['kpis'] ?? [] as $kpi) {
            $value = match ($kpi['format']) {
                'money' => $symbol.number_format((float) $kpi['value'], 2),
                'percent' => $kpi['value'] === null ? 'N/A' : $kpi['value'].'%',
                default => number_format((float) ($kpi['value'] ?? 0)),
            };
            $delta = $kpi['delta'];
            fputcsv($handle, [
                $kpi['label'],
                $value,
                $delta ? sprintf('%s%s%s', $delta['direction'] === 'down' ? '-' : '+', $delta['pct'], $delta['unit']) : '',
            ]);
        }

        fputcsv($handle, []);
        fputcsv($handle, ['Date', 'Revenue', 'Check-ins']);
        $checkins = collect($payload['checkins_by_day']['points'] ?? [])->keyBy('date');
        foreach ($payload['revenue_trend']['points'] ?? [] as $point) {
            fputcsv($handle, [
                $point['date'],
                number_format((float) $point['amount'], 2),
                (int) ($checkins[$point['date']]['count'] ?? 0),
            ]);
        }

        fputcsv($handle, []);
        fputcsv($handle, ['Class', 'Bookings', 'Occupancy', 'Instructor']);
        foreach ($payload['top_classes'] ?? [] as $class) {
            fputcsv($handle, [
                CsvCell::safe($class['name']),
                $class['bookings'],
                $class['occupancy'] === null ? '' : $class['occupancy'].'%',
                CsvCell::safe($class['instructor'] ?? ''),
            ]);
        }

        fputcsv($handle, []);
        fputcsv($handle, ['Membership Plan', 'Active Members', 'Share']);
        foreach ($payload['membership_breakdown']['items'] ?? [] as $item) {
            fputcsv($handle, [CsvCell::safe($item['name']), $item['count'], $item['pct'].'%']);
        }

        return $this->close($handle);
    }

    /**
     * Every money movement behind the revenue report, so the file adds up to
     * the on-screen total: payments taken outside the till (membership card
     * and Direct Debit collections, staff-recorded payments), paid till
     * sales, and refunds as negative lines on the day they were given back.
     * The rows come from RevenueReportPayload's own queries, filters and all.
     * Voided or unpaid sales are left out because no money was taken, and
     * the negative ledger row a staff refund writes is left to the refund
     * lines, so no refund comes off twice.
     *
     * A till sale paid by more than one method (20.00 cash, 40.00 card) is
     * one line per method, for the part each paid, so the file adds up by
     * method the way the page's method breakdown does.
     *
     * Every line names its currency. An export from the page holds only the
     * currency shown there. A scheduled email passes no filters and lists
     * every currency, so money in an old currency is not left out unseen.
     *
     * @param  array<string, mixed>  $filters
     */
    public function revenue(int $gymId, Carbon $from, Carbon $to, array $filters = []): string
    {
        $filters += ['method' => null, 'category' => null, 'location' => null, 'staffId' => null, 'currency' => null];
        $rows = [];

        $this->revenueReport->paymentsBase($gymId, $filters)
            ->whereRaw('COALESCE(processed_at, payments.created_at) BETWEEN ? AND ?', [$from, $to])
            ->orderBy('id')
            ->chunk(200, function ($payments) use (&$rows) {
                foreach ($payments as $p) {
                    $rows[] = [
                        $p->processed_at ?? $p->created_at,
                        (string) ($p->payment_reference ?: $p->id),
                        $p->membership_id !== null || $p->payment_type === 'recurring' ? 'membership' : 'payment',
                        (string) $p->payment_method,
                        (float) $p->amount,
                        (string) $p->status,
                        (string) $p->currency,
                    ];
                }
            });

        $onlyMethod = $filters['method'] !== null && $filters['method'] !== 'not_recorded'
            ? (string) $filters['method']
            : null;

        $this->revenueReport->transactionsBase($gymId, $filters)
            ->whereRaw('COALESCE(completed_at, transactions.created_at) BETWEEN ? AND ?', [$from, $to])
            ->with('payments:id,transaction_id,payment_method,amount,status,metadata')
            ->orderBy('id')
            ->chunk(200, function ($transactions) use (&$rows, $onlyMethod) {
                foreach ($transactions as $t) {
                    foreach ($this->revenueReport->saleAmountsByMethod($t) as $method => $amount) {
                        if ($onlyMethod !== null && (string) $method !== $onlyMethod) {
                            continue;
                        }

                        $rows[] = [
                            $t->completed_at ?? $t->created_at,
                            (string) ($t->transaction_number ?: $t->id),
                            (string) $t->type,
                            // How the sale was paid, not whether it was paid.
                            (string) $method,
                            (float) $amount,
                            (string) $t->status,
                            (string) $t->currency,
                        ];
                    }
                }
            });

        // One line per refund, on the day that refund was given. Reading the
        // payment's running refund total put two refunds on one payment on
        // the day of the later one, for their sum.
        foreach (RefundsGivenBack::lines($gymId, $this->revenueReport->refundedPaymentsBase($gymId, $filters), $from, $to) as $refund) {
            $rows[] = [
                $refund['at'],
                $refund['reference'],
                'refund',
                $refund['method'],
                -1 * $refund['amount'],
                'refunded',
                $refund['currency'],
            ];
        }

        usort($rows, fn (array $a, array $b) => $a[0] <=> $b[0]);

        $handle = $this->open();
        fputcsv($handle, ['Date', 'Reference', 'Type', 'Payment Method', 'Amount', 'Status', 'Currency']);
        foreach ($rows as [$at, $reference, $type, $method, $amount, $status, $currency]) {
            // References can be outside text (a bank transfer's reference), so
            // every cell goes through CsvCell. The amount has no thousands
            // separator: "-1,234.00" is not a plain number to CsvCell, which
            // would turn a large refund into text.
            fputcsv($handle, CsvCell::row([
                $at?->format('Y-m-d H:i'),
                $reference,
                $type,
                $method,
                number_format($amount, 2, '.', ''),
                $status,
                strtoupper(trim($currency)),
            ]));
        }

        return $this->close($handle);
    }

    /**
     * @param  array<string, mixed>  $filters  The plan and status filters from the page.
     */
    public function memberships(int $gymId, Carbon $from, Carbon $to, array $filters = []): string
    {
        $filters += ['planId' => null, 'status' => null];
        $handle = $this->open();
        fputcsv($handle, ['Member', 'Email', 'Plan', 'Status', 'Start Date', 'End Date', 'Price']);

        $this->membershipReport->base($gymId, $filters)
            ->with(['user', 'membershipPlan'])
            ->whereBetween('created_at', [$from, $to])
            // chunk() pages with LIMIT/OFFSET. A member import creates many
            // memberships in the same second, and without a tiebreaker the
            // database may order those tied rows differently on each page, so
            // the file repeated some memberships and dropped others.
            ->orderBy('created_at')
            ->orderBy('id')
            ->chunk(100, function ($memberships) use ($handle) {
                foreach ($memberships as $m) {
                    // What this member pays, as the report page counts it:
                    // their own price, or the plan's when none was recorded.
                    // The plan's current price was wrong for discounts and
                    // for members who joined before a price change.
                    $price = (float) ($m->price_paid ?? 0) > 0
                        ? (float) $m->price_paid
                        : (float) ($m->membershipPlan?->price ?? 0);

                    // Member and plan names are free text.
                    fputcsv($handle, CsvCell::row([
                        $m->user?->full_name ?? 'N/A',
                        $m->user?->email ?? 'N/A',
                        $m->membershipPlan?->name ?? 'N/A',
                        $m->status,
                        $m->start_date?->format('Y-m-d'),
                        $m->end_date?->format('Y-m-d'),
                        number_format($price, 2),
                    ]));
                }
            });

        return $this->close($handle);
    }

    /**
     * Successful check-ins only, like the page: a wrong PIN at the door is
     * not a visit.
     *
     * @param  array<string, mixed>  $filters  The location and check-in method filters from the page.
     */
    public function attendance(int $gymId, Carbon $from, Carbon $to, array $filters = []): string
    {
        $handle = $this->open();
        $this->writeAttendance($handle, $gymId, $from, $to, $filters);

        return $this->close($handle);
    }

    /**
     * The attendance file written to an open stream, so the download can
     * send rows as they are read instead of building a year of them first.
     *
     * The window is read one day at a time. chunk() pages with LIMIT/OFFSET,
     * and paged over the whole window every page re-read all the rows before
     * it: a year at a busy gym took so long that the request timed out and
     * the owner got no file. Inside one day the rows to skip stay few.
     *
     * @param  resource  $handle
     * @param  array<string, mixed>  $filters  The location and check-in method filters from the page.
     */
    public function writeAttendance($handle, int $gymId, Carbon $from, Carbon $to, array $filters = []): void
    {
        $filters += ['location' => null, 'method' => null];
        fputcsv($handle, ['Date', 'Time', 'Member', 'Check-in Method', 'Check-out Time', 'Duration (min)']);

        for ($start = $from->copy(); $start->lessThanOrEqualTo($to); $start = $next) {
            $next = $start->copy()->addDay()->startOfDay();
            $isLastDay = $next->greaterThan($to);

            $this->attendanceReport->base($gymId, $filters)
                // Only what the member's name is made from.
                ->with('user:id,first_name,last_name,name,email')
                ->where('checked_in_at', '>=', $start)
                ->where('checked_in_at', $isLastDay ? '<=' : '<', $isLastDay ? $to : $next)
                // Busy kiosks log check-ins in the same second; the id keeps the
                // pages from repeating or dropping those (see memberships()).
                ->orderBy('checked_in_at')
                ->orderBy('id')
                ->chunk(static::ATTENDANCE_BATCH_SIZE, function ($checkIns) use ($handle) {
                    foreach ($checkIns as $c) {
                        // diffInMinutes gives a signed fraction (61.283333333333).
                        // Whole minutes, never below zero, as the page's own
                        // average counts a visit.
                        $duration = $c->checked_out_at
                            ? max(0, (int) $c->checked_in_at->diffInMinutes($c->checked_out_at))
                            : null;

                        fputcsv($handle, CsvCell::row([
                            $c->checked_in_at->format('Y-m-d'),
                            $c->checked_in_at->format('H:i'),
                            $c->user?->full_name ?? 'Guest',
                            $c->method_display,
                            $c->checked_out_at?->format('H:i'),
                            $duration,
                        ]));
                    }
                });
        }
    }

    /**
     * @param  array<string, mixed>  $filters  The category, instructor and location filters from the page.
     */
    public function classes(int $gymId, Carbon $from, Carbon $to, array $filters = []): string
    {
        $filters += ['category' => null, 'instructor' => null, 'location' => null];
        $handle = $this->open();
        fputcsv($handle, ['Session Date', 'Class', 'Instructor', 'Member', 'Status', 'Booked At']);

        ClassBooking::forGym($gymId)
            ->with(['classSchedule.gymClass', 'classSchedule.trainer', 'user'])
            // The same filters as ClassReportPayload::applyFilters(). A
            // session's own location wins over its class's.
            ->whereHas('classSchedule', function ($schedule) use ($from, $to, $filters) {
                $schedule->whereBetween('starts_at', [$from, $to]);

                if ($filters['instructor'] !== null) {
                    $schedule->where('class_schedules.trainer_id', $filters['instructor']);
                }
                if ($filters['category'] !== null || $filters['location'] !== null) {
                    $schedule->whereHas('gymClass', function ($class) use ($filters) {
                        if ($filters['category'] !== null) {
                            $class->where('gym_classes.category', $filters['category']);
                        }
                        if ($filters['location'] !== null) {
                            $class->whereRaw(
                                "COALESCE(NULLIF(class_schedules.location, ''), gym_classes.location) = ?",
                                [$filters['location']]
                            );
                        }
                    });
                }
            })
            // Same-second bookings need the id as a tiebreaker so the pages
            // neither repeat nor drop them (see memberships()).
            ->orderBy('created_at')
            ->orderBy('id')
            ->chunk(100, function ($bookings) use ($handle) {
                foreach ($bookings as $b) {
                    fputcsv($handle, CsvCell::row([
                        $b->classSchedule?->starts_at?->format('Y-m-d H:i') ?? 'N/A',
                        $b->classSchedule?->gymClass?->name ?? 'N/A',
                        $b->classSchedule?->trainer?->full_name ?? 'N/A',
                        $b->user?->full_name ?? 'Guest',
                        $b->status,
                        $b->created_at->format('Y-m-d H:i'),
                    ]));
                }
            });

        return $this->close($handle);
    }

    /**
     * @return resource
     */
    private function open()
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new \RuntimeException('Unable to open a temporary stream for the CSV.');
        }

        return $handle;
    }

    /**
     * @param  resource  $handle
     */
    private function close($handle): string
    {
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }
}
