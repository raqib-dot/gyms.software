<?php

namespace Database\Seeders;

use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class IronParadiseClassesCoachingCommerceSeeder extends Seeder
{
    private const GYM_SLUG = 'iron-paradise-fitness';
    private const SEED_TAG = '[IP-COACHING-CLASSES-COMMERCE-2026]';
    private const RETAIL_REVENUE_TARGET_PENCE = 150000; // £1,500.00
    private const RECENT_RETAIL_TRANSACTIONS_PER_DAY = 8;
    private const RECENT_MEMBERSHIP_FEES_PER_DAY = 4;
    private const RECENT_CLASS_CREDITS_PER_DAY = 3;

    private int $bookingReferenceCounter = 1;
    private int $transactionCounter = 1;
    private int $paymentReferenceCounter = 1;

    /**
     * @var array<string, array<string, bool>>
     */
    private array $columnCache = [];

    /**
     * @var array<string, int>
     */
    private array $trainerRotation = [];

    public function run(): void
    {
        mt_srand(20260221);

        $gym = Gym::query()->where('slug', self::GYM_SLUG)->first();
        if (!$gym) {
            throw new \RuntimeException('Iron Paradise Fitness gym not found. Run IronParadiseProductionSeeder first.');
        }

        $now = now($gym->timezone ?: config('app.timezone', 'Europe/London'));

        $this->command?->info('Iron Paradise Showcase: preparing member/staff context...');
        [$memberIds, $membershipByUser, $membershipPlanPriceById] = $this->loadMemberContext((int) $gym->id, $now);

        $this->command?->info('Iron Paradise Showcase: clearing previous showcase records for this seeder...');
        $this->purgeExistingSeededData((int) $gym->id);

        $this->command?->info('Iron Paradise Showcase: seeding trainer roster...');
        $trainerData = $this->seedTrainerRoster((int) $gym->id, $now);

        $this->command?->info('Iron Paradise Showcase: seeding class catalog, weekly cadence, and booking demand...');
        $classes = $this->seedClassCatalog((int) $gym->id);
        $scheduleStats = $this->seedSchedulesAndBookings(
            (int) $gym->id,
            $now,
            $classes,
            $trainerData['active_by_specialty'],
            $memberIds,
            $membershipByUser
        );

        $this->command?->info('Iron Paradise Showcase: seeding retail catalog and commerce streams...');
        $catalog = $this->seedRetailCatalog((int) $gym->id);
        $commerceStats = $this->seedTransactionsAndPayments(
            (int) $gym->id,
            $now,
            $memberIds,
            $trainerData['all_ids'],
            $membershipByUser,
            $membershipPlanPriceById,
            $catalog['products_by_id'],
            $scheduleStats['class_credit_booking_ids']
        );

        Cache::flush();

        $this->command?->info(sprintf(
            'Iron Paradise Showcase seeded. Trainers: %d, Schedules: %d, Bookings: %d (past-7-days: %d), Retail Products: %d, Retail Revenue: £%0.2f, Transactions: %d',
            $trainerData['total_trainers'],
            $scheduleStats['schedule_count'],
            $scheduleStats['booking_count'],
            $scheduleStats['historical_booking_count'],
            $catalog['product_count'],
            $commerceStats['retail_revenue_pence'] / 100,
            $commerceStats['transaction_count']
        ));
    }

    /**
     * @return array{0: array<int, int>, 1: array<int, array{id: int, membership_plan_id: int|null}>, 2: array<int, float>}
     */
    private function loadMemberContext(int $gymId, Carbon $now): array
    {
        $memberIds = User::query()
            ->where('gym_id', $gymId)
            ->where('role', 'member')
            ->where('is_active', true)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (count($memberIds) < 90) {
            $this->seedFallbackMembers($gymId, $now, 90 - count($memberIds));

            $memberIds = User::query()
                ->where('gym_id', $gymId)
                ->where('role', 'member')
                ->where('is_active', true)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        $membershipByUser = [];
        $membershipRows = DB::table('memberships')
            ->where('gym_id', $gymId)
            ->where('status', 'active')
            ->orderByDesc('id')
            ->get(['id', 'user_id', 'membership_plan_id']);

        foreach ($membershipRows as $row) {
            $userId = (int) $row->user_id;
            if ($userId <= 0 || isset($membershipByUser[$userId])) {
                continue;
            }

            $membershipByUser[$userId] = [
                'id' => (int) $row->id,
                'membership_plan_id' => $row->membership_plan_id !== null ? (int) $row->membership_plan_id : null,
            ];
        }

        $planIds = array_values(array_filter(array_map(
            fn ($membership) => $membership['membership_plan_id'],
            $membershipByUser
        )));

        $membershipPlanPriceById = [];
        if ($planIds !== []) {
            $membershipPlanPriceById = DB::table('membership_plans')
                ->whereIn('id', array_values(array_unique($planIds)))
                ->pluck('price', 'id')
                ->map(fn ($value) => (float) $value)
                ->all();
        }

        return [$memberIds, $membershipByUser, $membershipPlanPriceById];
    }

    private function seedFallbackMembers(int $gymId, Carbon $now, int $toCreate): void
    {
        if ($toCreate <= 0) {
            return;
        }

        $existingCount = User::query()
            ->where('gym_id', $gymId)
            ->where('role', 'member')
            ->count();

        $passwordHash = Hash::make('IronParadiseMember#2026');

        for ($i = 1; $i <= $toCreate; $i++) {
            $seq = $existingCount + $i;
            $firstName = 'Member';
            $lastName = sprintf('Seed%03d', $seq);
            $email = sprintf('iron.paradise.member.%04d@seed.local', $seq);

            User::query()->updateOrCreate(
                ['gym_id' => $gymId, 'email' => $email],
                [
                    'gym_id' => $gymId,
                    'name' => trim($firstName . ' ' . $lastName),
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'email_verified_at' => $now,
                    'password' => $passwordHash,
                    'role' => 'member',
                    'member_number' => sprintf('IPM%05d', $seq),
                    'phone' => '+44 7' . random_int(100000000, 999999999),
                    'is_active' => true,
                    'approved_at' => $now,
                    'approved_by' => null,
                ]
            );
        }
    }

    private function purgeExistingSeededData(int $gymId): void
    {
        DB::table('class_bookings')
            ->where('gym_id', $gymId)
            ->where('staff_notes', self::SEED_TAG . ' booking')
            ->delete();

        DB::table('class_schedules')
            ->where('gym_id', $gymId)
            ->where('notes', 'like', self::SEED_TAG . '%')
            ->delete();

        $seededTransactionIds = DB::table('transactions')
            ->where('gym_id', $gymId)
            ->where('staff_notes', 'like', self::SEED_TAG . '%')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($seededTransactionIds !== []) {
            DB::table('payments')->whereIn('transaction_id', $seededTransactionIds)->delete();
            DB::table('transaction_items')->whereIn('transaction_id', $seededTransactionIds)->delete();
            DB::table('transactions')->whereIn('id', $seededTransactionIds)->delete();
        }
    }

    /**
     * @return array{total_trainers: int, all_ids: array<int, int>, active_by_specialty: array<string, array<int, int>>}
     */
    private function seedTrainerRoster(int $gymId, Carbon $now): array
    {
        $trainerSeeds = [
            [
                'email' => 'jordan.reyes@ironparadise.gym',
                'first_name' => 'Jordan',
                'last_name' => 'Reyes',
                'specialty' => 'Strength & Conditioning',
                'specialty_key' => 'strength_conditioning',
                'years' => 11,
                'certifications' => 'CSCS, UKSCA Performance Coach',
                'hourly_rate' => 52.00,
                'status' => 'active',
            ],
            [
                'email' => 'amber.hale@ironparadise.gym',
                'first_name' => 'Amber',
                'last_name' => 'Hale',
                'specialty' => 'Strength & Conditioning',
                'specialty_key' => 'strength_conditioning',
                'years' => 8,
                'certifications' => 'NSCA-CPT, Olympic Lifting Level 1',
                'hourly_rate' => 48.00,
                'status' => 'active',
            ],
            [
                'email' => 'omar.khan@ironparadise.gym',
                'first_name' => 'Omar',
                'last_name' => 'Khan',
                'specialty' => 'HIIT Specialist',
                'specialty_key' => 'hiit_specialist',
                'years' => 7,
                'certifications' => 'ACE-CPT, Precision Nutrition L1',
                'hourly_rate' => 46.00,
                'status' => 'active',
            ],
            [
                'email' => 'sasha.wright@ironparadise.gym',
                'first_name' => 'Sasha',
                'last_name' => 'Wright',
                'specialty' => 'HIIT Specialist',
                'specialty_key' => 'hiit_specialist',
                'years' => 6,
                'certifications' => 'CIMSPA, Les Mills Grit',
                'hourly_rate' => 44.00,
                'status' => 'active',
            ],
            [
                'email' => 'maya.shah@ironparadise.gym',
                'first_name' => 'Maya',
                'last_name' => 'Shah',
                'specialty' => 'Yoga/Mobility',
                'specialty_key' => 'yoga_mobility',
                'years' => 10,
                'certifications' => 'RYT-500, NASM Corrective Exercise',
                'hourly_rate' => 47.00,
                'status' => 'active',
            ],
            [
                'email' => 'lucas.green@ironparadise.gym',
                'first_name' => 'Lucas',
                'last_name' => 'Green',
                'specialty' => 'Barbell Club Coach',
                'specialty_key' => 'strength_conditioning',
                'years' => 9,
                'certifications' => 'British Weight Lifting Level 2, CSCS',
                'hourly_rate' => 50.00,
                'status' => 'active',
            ],
            [
                'email' => 'talia.brooks@ironparadise.gym',
                'first_name' => 'Talia',
                'last_name' => 'Brooks',
                'specialty' => 'Open Mat Coach',
                'specialty_key' => 'open_mat',
                'years' => 12,
                'certifications' => 'UKCC Level 2 Combat Sports, First Aid Level 3',
                'hourly_rate' => 49.00,
                'status' => 'active',
            ],
            [
                'email' => 'sofia.nolan@ironparadise.gym',
                'first_name' => 'Sofia',
                'last_name' => 'Nolan',
                'specialty' => 'Yoga/Mobility',
                'specialty_key' => 'yoga_mobility',
                'years' => 5,
                'certifications' => 'RYT-200, Mobility Specialist L1',
                'hourly_rate' => 41.00,
                'status' => 'on_break',
            ],
            [
                'email' => 'declan.price@ironparadise.gym',
                'first_name' => 'Declan',
                'last_name' => 'Price',
                'specialty' => 'Strength & Conditioning',
                'specialty_key' => 'strength_conditioning',
                'years' => 4,
                'certifications' => 'Level 3 Personal Trainer, EXOS XPS',
                'hourly_rate' => 39.00,
                'status' => 'on_break',
            ],
        ];

        $allTrainerIds = [];
        $activeBySpecialty = [
            'strength_conditioning' => [],
            'hiit_specialist' => [],
            'yoga_mobility' => [],
            'open_mat' => [],
        ];

        foreach ($trainerSeeds as $seed) {
            $statusLabel = $seed['status'] === 'on_break' ? 'On Break' : 'Active';

            $trainer = User::query()->updateOrCreate(
                ['gym_id' => $gymId, 'email' => $seed['email']],
                [
                    'gym_id' => $gymId,
                    'name' => trim($seed['first_name'] . ' ' . $seed['last_name']),
                    'first_name' => $seed['first_name'],
                    'last_name' => $seed['last_name'],
                    'email_verified_at' => $now,
                    'password' => Hash::make('TrainerAccess#2026'),
                    'role' => 'gym_trainer',
                    'trainer_specializations' => [$seed['specialty']],
                    'trainer_hourly_rate' => $seed['hourly_rate'],
                    'trainer_bio' => sprintf(
                        '%s specialist. Years of Experience: %d. Certifications: %s. Availability Status: %s.',
                        $seed['specialty'],
                        $seed['years'],
                        $seed['certifications'],
                        $statusLabel
                    ),
                    'notes' => self::SEED_TAG . ' trainer-status=' . strtolower(str_replace(' ', '_', $statusLabel)),
                    'is_active' => $seed['status'] !== 'on_break',
                    'approved_at' => $now,
                    'approved_by' => null,
                ]
            );

            $allTrainerIds[] = (int) $trainer->id;

            if ($seed['status'] !== 'on_break') {
                $activeBySpecialty[$seed['specialty_key']][] = (int) $trainer->id;
            }
        }

        return [
            'total_trainers' => count($trainerSeeds),
            'all_ids' => $allTrainerIds,
            'active_by_specialty' => $activeBySpecialty,
        ];
    }

    /**
     * @return array<string, GymClass>
     */
    private function seedClassCatalog(int $gymId): array
    {
        $classSeeds = [
            [
                'slug' => 'morning-blitz',
                'name' => 'Morning Blitz',
                'category' => 'hiit',
                'difficulty' => 'intermediate',
                'duration' => 45,
                'capacity' => 22,
                'color' => '#ef4444',
                'short' => '06:00 peak HIIT conditioning block.',
            ],
            [
                'slug' => 'barbell-club',
                'name' => 'Barbell Club',
                'category' => 'barbell_club',
                'difficulty' => 'intermediate',
                'duration' => 60,
                'capacity' => 20,
                'color' => '#f97316',
                'short' => 'Strength cycle with technical barbell progressions.',
            ],
            [
                'slug' => 'yoga-flow',
                'name' => 'Yoga Flow',
                'category' => 'yoga_flow',
                'difficulty' => 'all',
                'duration' => 60,
                'capacity' => 24,
                'color' => '#3b82f6',
                'short' => 'Mobility-focused flow for movement quality and recovery.',
            ],
            [
                'slug' => 'open-mat',
                'name' => 'Open Mat',
                'category' => 'open_mat',
                'difficulty' => 'all',
                'duration' => 60,
                'capacity' => 18,
                'color' => '#8b5cf6',
                'short' => 'Technical rounds and coached open practice.',
            ],
            [
                'slug' => 'afterwork-power',
                'name' => 'Afterwork Power',
                'category' => 'barbell_club',
                'difficulty' => 'advanced',
                'duration' => 50,
                'capacity' => 20,
                'color' => '#f59e0b',
                'short' => '18:00 peak strength + power session.',
            ],
            [
                'slug' => 'hiit-surge',
                'name' => 'HIIT Surge',
                'category' => 'hiit',
                'difficulty' => 'advanced',
                'duration' => 40,
                'capacity' => 20,
                'color' => '#dc2626',
                'short' => 'High-output intervals to finish the day.',
            ],
        ];

        $classes = [];

        foreach ($classSeeds as $seed) {
            $class = GymClass::query()->updateOrCreate(
                ['gym_id' => $gymId, 'slug' => $seed['slug']],
                [
                    'gym_id' => $gymId,
                    'name' => $seed['name'],
                    'slug' => $seed['slug'],
                    'description' => self::SEED_TAG . ' ' . $seed['short'],
                    'short_description' => $seed['short'],
                    'category' => $seed['category'],
                    'difficulty_level' => $seed['difficulty'],
                    'duration_minutes' => $seed['duration'],
                    'max_capacity' => $seed['capacity'],
                    'min_capacity' => 1,
                    'requires_booking' => true,
                    'booking_opens_hours' => 168,
                    'booking_closes_hours' => 1,
                    'cancellation_hours' => 12,
                    'allows_waitlist' => true,
                    'waitlist_max' => 12,
                    'requires_membership' => true,
                    'allow_drop_in' => true,
                    'drop_in_price' => 14.00,
                    'currency' => 'GBP',
                    'color' => $seed['color'],
                    'is_featured' => in_array($seed['slug'], ['morning-blitz', 'afterwork-power'], true),
                    'display_order' => 0,
                    'is_active' => true,
                    'is_visible' => true,
                ]
            );

            $classes[$seed['slug']] = $class;
        }

        return $classes;
    }

    /**
     * @param array<string, GymClass> $classes
     * @param array<string, array<int, int>> $activeBySpecialty
     * @param array<int, int> $memberIds
     * @param array<int, array{id: int, membership_plan_id: int|null}> $membershipByUser
     * @return array{schedule_count: int, booking_count: int, historical_booking_count: int, class_credit_booking_ids: array<int, int>}
     */
    private function seedSchedulesAndBookings(
        int $gymId,
        Carbon $now,
        array $classes,
        array $activeBySpecialty,
        array $memberIds,
        array $membershipByUser
    ): array {
        $slotBlueprint = $this->classSlotBlueprint();
        $startDate = $now->copy()->startOfWeek(Carbon::MONDAY)->subWeek()->startOfDay();

        $schedules = [];

        for ($dayOffset = 0; $dayOffset < 14; $dayOffset++) {
            $date = $startDate->copy()->addDays($dayOffset);
            $phase = $dayOffset < 7 ? 'history_week' : 'current_week';
            $isRecurring = $dayOffset >= 7;

            foreach ($slotBlueprint as $slot) {
                if (!isset($classes[$slot['class_slug']])) {
                    continue;
                }

                $class = $classes[$slot['class_slug']];
                $startsAt = $date->copy()->setTimeFromTimeString($slot['time']);
                $endsAt = $startsAt->copy()->addMinutes((int) $class->duration_minutes);

                $status = $endsAt->lessThan($now)
                    ? 'completed'
                    : ($startsAt->greaterThan($now) ? 'scheduled' : 'in_progress');

                $trainerId = $this->pickTrainerId($slot['specialty_key'], $activeBySpecialty);

                $schedulePayload = [
                    'uuid' => (string) Str::uuid(),
                    'gym_id' => $gymId,
                    'gym_class_id' => (int) $class->id,
                    'trainer_id' => $trainerId,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'duration_minutes' => (int) $class->duration_minutes,
                    'max_capacity' => (int) ($class->max_capacity ?? 20),
                    'location' => $slot['location'],
                    'notes' => sprintf('%s schedule phase=%s', self::SEED_TAG, $phase),
                    'is_recurring' => $isRecurring,
                    'recurrence_rule' => $isRecurring ? 'FREQ=WEEKLY;BYDAY=' . $this->rruleDayToken($date) : null,
                    'parent_schedule_id' => null,
                    'booked_count' => 0,
                    'waitlist_count' => 0,
                    'attended_count' => 0,
                    'status' => $status,
                    'created_at' => $startsAt,
                    'updated_at' => $startsAt,
                ];

                $scheduleId = DB::table('class_schedules')->insertGetId(
                    $this->filterForTable('class_schedules', $schedulePayload)
                );

                $schedules[] = [
                    'id' => $scheduleId,
                    'class_slug' => $slot['class_slug'],
                    'phase' => $phase,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'capacity' => (int) ($class->max_capacity ?? 20),
                ];
            }
        }

        $bookingRows = [];
        $historicalBookingCount = 0;

        $today = $now->toDateString();
        $yesterday = $now->copy()->subDay()->toDateString();
        $pastWeekStart = $now->copy()->subDays(7)->startOfDay();

        foreach ($schedules as $schedule) {
            $date = $schedule['starts_at']->toDateString();
            $isTodayOrYesterday = in_array($date, [$today, $yesterday], true);
            $isPeakSession = in_array($schedule['class_slug'], ['morning-blitz', 'afterwork-power'], true);
            $isPast = $schedule['ends_at']->lessThanOrEqualTo($now);

            $capacity = max(1, $schedule['capacity']);

            if ($isPeakSession && $isTodayOrYesterday) {
                $confirmedTarget = $capacity;
                $waitlistTarget = random_int(4, 9);
            } elseif ($isTodayOrYesterday) {
                $confirmedTarget = max(1, (int) floor($capacity * (random_int(80, 100) / 100)));
                $waitlistTarget = $confirmedTarget >= (int) floor($capacity * 0.95)
                    ? random_int(1, 4)
                    : random_int(0, 2);
            } elseif ($schedule['phase'] === 'current_week' && $isPast) {
                $confirmedTarget = max(1, (int) floor($capacity * (random_int(62, 88) / 100)));
                $waitlistTarget = random_int(0, 2);
            } elseif ($schedule['phase'] === 'history_week') {
                $confirmedTarget = max(1, (int) floor($capacity * (random_int(42, 72) / 100)));
                $waitlistTarget = random_int(0, 1);
            } else {
                $confirmedTarget = max(1, (int) floor($capacity * (random_int(48, 82) / 100)));
                $waitlistTarget = $isPeakSession ? random_int(1, 5) : random_int(0, 2);
            }

            $neededMembers = min(count($memberIds), $confirmedTarget + $waitlistTarget);
            $selectedMembers = $this->pickUniqueMemberIds($memberIds, $neededMembers);

            $bookedCount = 0;
            $waitlistCount = 0;
            $attendedCount = 0;

            for ($i = 0; $i < $confirmedTarget && $i < count($selectedMembers); $i++) {
                $userId = $selectedMembers[$i];
                $status = 'confirmed';
                $checkedInAt = null;
                $cancelledAt = null;
                $cancellationReason = null;
                $lateCancellation = false;

                if ($isPast) {
                    $roll = random_int(1, 100);

                    if ($roll <= 78) {
                        $status = 'attended';
                        $attendedCount++;
                        $checkedInAt = $schedule['starts_at']->copy()->subMinutes(random_int(4, 18));
                    } elseif ($roll <= 91) {
                        $status = 'no_show';
                    } else {
                        $status = 'cancelled';
                        $cancelledAt = $schedule['starts_at']->copy()->subHours(random_int(1, 8));
                        $cancellationReason = 'schedule_conflict';
                        $lateCancellation = $cancelledAt->diffInHours($schedule['starts_at']) < 12;
                    }
                }

                if (in_array($status, ['confirmed', 'attended', 'no_show'], true)) {
                    $bookedCount++;
                }

                $bookedAt = $schedule['starts_at']->copy()->subHours(random_int(2, 120));
                if ($bookedAt->greaterThan($now)) {
                    $bookedAt = $now->copy()->subMinutes(random_int(5, 120));
                }

                $confirmedAt = $bookedAt->copy()->addMinutes(random_int(1, 45));
                if ($confirmedAt->greaterThan($now)) {
                    $confirmedAt = $bookedAt;
                }

                $bookingRows[] = $this->filterForTable('class_bookings', [
                    'uuid' => (string) Str::uuid(),
                    'gym_id' => $gymId,
                    'class_schedule_id' => $schedule['id'],
                    'user_id' => $userId,
                    'membership_id' => $membershipByUser[$userId]['id'] ?? null,
                    'booking_reference' => $this->nextBookingReference($now),
                    'status' => $status,
                    'waitlist_position' => null,
                    'booked_at' => $bookedAt,
                    'confirmed_at' => $confirmedAt,
                    'checked_in_at' => $checkedInAt,
                    'cancelled_at' => $cancelledAt,
                    'cancellation_reason' => $cancellationReason,
                    'cancelled_by' => null,
                    'late_cancellation' => $lateCancellation,
                    'is_paid' => false,
                    'amount_paid' => null,
                    'payment_method' => null,
                    'transaction_id' => null,
                    'notes' => null,
                    'staff_notes' => self::SEED_TAG . ' booking',
                    'created_at' => $bookedAt,
                    'updated_at' => $bookedAt,
                ]);

                if ($schedule['starts_at']->betweenIncluded($pastWeekStart, $now)) {
                    $historicalBookingCount++;
                }
            }

            for ($j = 0; $j < $waitlistTarget; $j++) {
                $memberIndex = $confirmedTarget + $j;
                if (!isset($selectedMembers[$memberIndex])) {
                    break;
                }

                $userId = $selectedMembers[$memberIndex];
                $bookedAt = $schedule['starts_at']->copy()->subHours(random_int(2, 48));
                if ($bookedAt->greaterThan($now)) {
                    $bookedAt = $now->copy()->subMinutes(random_int(5, 90));
                }

                $bookingRows[] = $this->filterForTable('class_bookings', [
                    'uuid' => (string) Str::uuid(),
                    'gym_id' => $gymId,
                    'class_schedule_id' => $schedule['id'],
                    'user_id' => $userId,
                    'membership_id' => $membershipByUser[$userId]['id'] ?? null,
                    'booking_reference' => $this->nextBookingReference($now),
                    'status' => 'waitlisted',
                    'waitlist_position' => $j + 1,
                    'booked_at' => $bookedAt,
                    'confirmed_at' => null,
                    'checked_in_at' => null,
                    'cancelled_at' => null,
                    'cancellation_reason' => null,
                    'cancelled_by' => null,
                    'late_cancellation' => false,
                    'is_paid' => false,
                    'amount_paid' => null,
                    'payment_method' => null,
                    'transaction_id' => null,
                    'notes' => null,
                    'staff_notes' => self::SEED_TAG . ' booking',
                    'created_at' => $bookedAt,
                    'updated_at' => $bookedAt,
                ]);

                $waitlistCount++;

                if ($schedule['starts_at']->betweenIncluded($pastWeekStart, $now)) {
                    $historicalBookingCount++;
                }
            }

            DB::table('class_schedules')
                ->where('id', $schedule['id'])
                ->update([
                    'booked_count' => $bookedCount,
                    'waitlist_count' => $waitlistCount,
                    'attended_count' => $attendedCount,
                    'updated_at' => $now,
                ]);
        }

        $this->insertChunked('class_bookings', $bookingRows, 500);

        $classCreditBookingIds = DB::table('class_bookings')
            ->where('gym_id', $gymId)
            ->where('staff_notes', self::SEED_TAG . ' booking')
            ->whereIn('status', ['attended', 'confirmed', 'no_show'])
            ->orderBy('id')
            ->limit(400)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return [
            'schedule_count' => count($schedules),
            'booking_count' => count($bookingRows),
            'historical_booking_count' => $historicalBookingCount,
            'class_credit_booking_ids' => $classCreditBookingIds,
        ];
    }

    /**
     * @return array<int, array{class_slug: string, time: string, location: string, specialty_key: string}>
     */
    private function classSlotBlueprint(): array
    {
        return [
            ['class_slug' => 'morning-blitz', 'time' => '06:00', 'location' => 'Performance Arena', 'specialty_key' => 'hiit_specialist'],
            ['class_slug' => 'barbell-club', 'time' => '07:15', 'location' => 'Strength Hall', 'specialty_key' => 'strength_conditioning'],
            ['class_slug' => 'yoga-flow', 'time' => '12:00', 'location' => 'Recovery Studio', 'specialty_key' => 'yoga_mobility'],
            ['class_slug' => 'open-mat', 'time' => '16:30', 'location' => 'Open Mat Zone', 'specialty_key' => 'open_mat'],
            ['class_slug' => 'afterwork-power', 'time' => '18:00', 'location' => 'Strength Hall', 'specialty_key' => 'strength_conditioning'],
            ['class_slug' => 'hiit-surge', 'time' => '19:15', 'location' => 'Performance Arena', 'specialty_key' => 'hiit_specialist'],
        ];
    }

    /**
     * @param array<string, array<int, int>> $activeBySpecialty
     */
    private function pickTrainerId(string $specialtyKey, array $activeBySpecialty): ?int
    {
        $pool = $activeBySpecialty[$specialtyKey] ?? [];

        if ($pool === []) {
            $pool = collect($activeBySpecialty)->flatten()->unique()->values()->all();
        }

        if ($pool === []) {
            return null;
        }

        $index = $this->trainerRotation[$specialtyKey] ?? 0;
        $trainerId = $pool[$index % count($pool)];
        $this->trainerRotation[$specialtyKey] = $index + 1;

        return (int) $trainerId;
    }

    /**
     * @param array<int, int> $memberIds
     * @return array<int, int>
     */
    private function pickUniqueMemberIds(array $memberIds, int $count): array
    {
        if ($memberIds === [] || $count <= 0) {
            return [];
        }

        $pool = $memberIds;
        shuffle($pool);

        return array_slice($pool, 0, min($count, count($pool)));
    }

    /**
     * @param array<int, Product> $productsById
     * @param array<int, int> $classCreditBookingIds
     * @param array<int, int> $memberIds
     * @param array<int, int> $staffIds
     * @param array<int, array{id: int, membership_plan_id: int|null}> $membershipByUser
     * @param array<int, float> $membershipPlanPriceById
     * @return array{transaction_count: int, retail_revenue_pence: int}
     */
    private function seedTransactionsAndPayments(
        int $gymId,
        Carbon $now,
        array $memberIds,
        array $staffIds,
        array $membershipByUser,
        array $membershipPlanPriceById,
        array $productsById,
        array $classCreditBookingIds
    ): array {
        $transactionCount = 0;
        $retailRevenuePence = 0;

        $productList = array_values($productsById);
        $soldQuantities = [];
        $recentRetailTimestamps = $this->buildRecentFeedTimestamps(
            $now,
            self::RECENT_RETAIL_TRANSACTIONS_PER_DAY,
            self::RECENT_RETAIL_TRANSACTIONS_PER_DAY,
            7,
            21
        );

        $retailRemaining = self::RETAIL_REVENUE_TARGET_PENCE;
        while ($retailRemaining > 0 && $productList !== []) {
            $lineTotalPence = $retailRemaining > 7000
                ? random_int(2200, 5400)
                : $retailRemaining;

            if ($lineTotalPence > $retailRemaining) {
                $lineTotalPence = $retailRemaining;
            }

            $subtotalPence = (int) round($lineTotalPence / 1.20);
            $taxPence = $lineTotalPence - $subtotalPence;

            $product = $productList[array_rand($productList)];
            $customerId = random_int(1, 100) <= 78 && $memberIds !== []
                ? (int) $memberIds[array_rand($memberIds)]
                : null;

            $membershipId = $customerId !== null ? ($membershipByUser[$customerId]['id'] ?? null) : null;

            $createdAt = $recentRetailTimestamps !== []
                ? array_pop($recentRetailTimestamps)
                : $now->copy()->subDays(random_int(0, 29))->setTime(random_int(7, 21), random_int(0, 59), random_int(0, 59));

            $transactionId = $this->insertTransaction([
                'gym_id' => $gymId,
                'user_id' => $customerId,
                'staff_id' => $staffIds !== [] ? (int) $staffIds[array_rand($staffIds)] : null,
                'membership_id' => $membershipId,
                'type' => 'sale',
                'source' => 'pos',
                'subtotal' => $subtotalPence / 100,
                'tax_amount' => $taxPence / 100,
                'discount_amount' => 0,
                'total_amount' => $lineTotalPence / 100,
                'payment_status' => 'paid',
                'amount_paid' => $lineTotalPence / 100,
                'amount_due' => 0,
                'status' => 'completed',
                'completed_at' => $createdAt,
                'terminal_id' => 'IP-POS-01',
                'location' => 'Front Desk',
                'staff_notes' => self::SEED_TAG . ' stream=retail_sales',
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            $this->insertTransactionItem([
                'transaction_id' => $transactionId,
                'product_id' => (int) $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'description' => $product->description,
                'item_type' => 'product',
                'quantity' => 1,
                'unit_price' => $subtotalPence / 100,
                'tax_rate' => 20.00,
                'tax_amount' => $taxPence / 100,
                'discount_amount' => 0,
                'line_total' => $lineTotalPence / 100,
                'membership_plan_id' => null,
                'class_booking_id' => null,
                'notes' => self::SEED_TAG,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            $this->insertPayment([
                'gym_id' => $gymId,
                'user_id' => $customerId,
                'transaction_id' => $transactionId,
                'membership_id' => $membershipId,
                'amount' => $lineTotalPence / 100,
                'payment_method' => random_int(1, 100) <= 65 ? 'card' : 'cash',
                'payment_provider' => 'manual',
                'payment_type' => 'one_time',
                'status' => 'succeeded',
                'scheduled_date' => $createdAt->toDateString(),
                'processed_at' => $createdAt,
                'completed_at' => $createdAt,
                'metadata' => [
                    'seed_tag' => self::SEED_TAG,
                    'stream' => 'retail_sales',
                ],
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            if ((bool) $product->track_inventory) {
                $soldQuantities[(int) $product->id] = ($soldQuantities[(int) $product->id] ?? 0) + 1;
            }

            $transactionCount++;
            $retailRevenuePence += $lineTotalPence;
            $retailRemaining -= $lineTotalPence;
        }

        foreach ($soldQuantities as $productId => $qtySold) {
            DB::table('products')
                ->where('id', $productId)
                ->where('track_inventory', true)
                ->update([
                    'stock_quantity' => DB::raw('GREATEST(stock_quantity - ' . (int) $qtySold . ', 0)'),
                    'updated_at' => $now,
                ]);
        }

        $activeMembershipRows = array_values($membershipByUser);
        shuffle($activeMembershipRows);

        $recentMembershipFeeTimestamps = $this->buildRecentFeedTimestamps(
            $now,
            self::RECENT_MEMBERSHIP_FEES_PER_DAY,
            self::RECENT_MEMBERSHIP_FEES_PER_DAY,
            5,
            10
        );

        $membershipFeeCount = min(24, count($activeMembershipRows));
        for ($i = 0; $i < $membershipFeeCount; $i++) {
            $membership = $activeMembershipRows[$i];
            $userId = array_key_exists('id', $membership) ? array_search($membership, $membershipByUser, true) : null;

            if (!is_int($userId)) {
                continue;
            }

            $planId = $membership['membership_plan_id'];
            $amount = $planId !== null && isset($membershipPlanPriceById[$planId])
                ? (float) $membershipPlanPriceById[$planId]
                : 49.00;

            $createdAt = $recentMembershipFeeTimestamps !== []
                ? array_pop($recentMembershipFeeTimestamps)
                : $now->copy()->subDays(random_int(0, 27))->setTime(random_int(5, 10), random_int(0, 59), random_int(0, 59));

            $transactionId = $this->insertTransaction([
                'gym_id' => $gymId,
                'user_id' => $userId,
                'staff_id' => null,
                'membership_id' => $membership['id'],
                'type' => 'membership_fee',
                'source' => 'membership',
                'subtotal' => $amount,
                'tax_amount' => 0,
                'discount_amount' => 0,
                'total_amount' => $amount,
                'payment_status' => 'paid',
                'amount_paid' => $amount,
                'amount_due' => 0,
                'status' => 'completed',
                'completed_at' => $createdAt,
                'terminal_id' => null,
                'location' => 'Direct Debit',
                'staff_notes' => self::SEED_TAG . ' stream=membership_fees',
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            $this->insertTransactionItem([
                'transaction_id' => $transactionId,
                'product_id' => null,
                'name' => 'Membership Fee',
                'sku' => null,
                'description' => 'Monthly membership billing cycle.',
                'item_type' => 'membership',
                'quantity' => 1,
                'unit_price' => $amount,
                'tax_rate' => 0,
                'tax_amount' => 0,
                'discount_amount' => 0,
                'line_total' => $amount,
                'membership_plan_id' => $planId,
                'class_booking_id' => null,
                'notes' => self::SEED_TAG,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            $this->insertPayment([
                'gym_id' => $gymId,
                'user_id' => $userId,
                'transaction_id' => $transactionId,
                'membership_id' => $membership['id'],
                'amount' => $amount,
                'payment_method' => 'direct_debit',
                'payment_provider' => 'gocardless',
                'payment_type' => 'recurring',
                'status' => 'succeeded',
                'scheduled_date' => $createdAt->toDateString(),
                'processed_at' => $createdAt,
                'completed_at' => $createdAt,
                'metadata' => [
                    'seed_tag' => self::SEED_TAG,
                    'stream' => 'membership_fees',
                ],
                'is_recurring' => true,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            $transactionCount++;
        }

        $classBookingUserMap = [];
        if ($classCreditBookingIds !== []) {
            $classBookingUserMap = DB::table('class_bookings')
                ->whereIn('id', $classCreditBookingIds)
                ->pluck('user_id', 'id')
                ->map(fn ($value) => (int) $value)
                ->all();
        }

        $recentClassCreditTimestamps = $this->buildRecentFeedTimestamps(
            $now,
            self::RECENT_CLASS_CREDITS_PER_DAY,
            self::RECENT_CLASS_CREDITS_PER_DAY,
            8,
            21
        );

        $classCreditCount = min(20, count($classCreditBookingIds));
        for ($i = 0; $i < $classCreditCount; $i++) {
            $bookingId = $classCreditBookingIds[array_rand($classCreditBookingIds)];
            $userId = $classBookingUserMap[$bookingId] ?? null;
            if ($userId === null) {
                continue;
            }

            $membershipId = $membershipByUser[$userId]['id'] ?? null;
            $amount = random_int(900, 1800) / 100;
            $subtotal = round($amount / 1.2, 2);
            $tax = round($amount - $subtotal, 2);

            $createdAt = $recentClassCreditTimestamps !== []
                ? array_pop($recentClassCreditTimestamps)
                : $now->copy()->subDays(random_int(0, 21))->setTime(random_int(8, 21), random_int(0, 59), random_int(0, 59));

            $transactionId = $this->insertTransaction([
                'gym_id' => $gymId,
                'user_id' => $userId,
                'staff_id' => $staffIds !== [] ? (int) $staffIds[array_rand($staffIds)] : null,
                'membership_id' => $membershipId,
                'type' => 'class_credit',
                'source' => 'class_booking',
                'subtotal' => $subtotal,
                'tax_amount' => $tax,
                'discount_amount' => 0,
                'total_amount' => $amount,
                'payment_status' => 'paid',
                'amount_paid' => $amount,
                'amount_due' => 0,
                'status' => 'completed',
                'completed_at' => $createdAt,
                'terminal_id' => 'IP-CLASS-DESK',
                'location' => 'Classes Desk',
                'staff_notes' => self::SEED_TAG . ' stream=class_credits',
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            $this->insertTransactionItem([
                'transaction_id' => $transactionId,
                'product_id' => null,
                'name' => 'Class Credit',
                'sku' => null,
                'description' => 'Single class credit purchase.',
                'item_type' => 'class',
                'quantity' => 1,
                'unit_price' => $subtotal,
                'tax_rate' => 20,
                'tax_amount' => $tax,
                'discount_amount' => 0,
                'line_total' => $amount,
                'membership_plan_id' => null,
                'class_booking_id' => $bookingId,
                'notes' => self::SEED_TAG,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            $this->insertPayment([
                'gym_id' => $gymId,
                'user_id' => $userId,
                'transaction_id' => $transactionId,
                'membership_id' => $membershipId,
                'amount' => $amount,
                'payment_method' => 'card',
                'payment_provider' => 'manual',
                'payment_type' => 'one_time',
                'status' => 'succeeded',
                'scheduled_date' => $createdAt->toDateString(),
                'processed_at' => $createdAt,
                'completed_at' => $createdAt,
                'metadata' => [
                    'seed_tag' => self::SEED_TAG,
                    'stream' => 'class_credits',
                ],
                'is_recurring' => false,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            $transactionCount++;
        }

        return [
            'transaction_count' => $transactionCount,
            'retail_revenue_pence' => $retailRevenuePence,
        ];
    }

    /**
     * @return array{product_count: int, products_by_id: array<int, Product>}
     */
    private function seedRetailCatalog(int $gymId): array
    {
        $categorySeeds = [
            ['slug' => 'supplements', 'name' => 'Supplements', 'color' => '#0ea5e9', 'description' => 'Recovery and performance nutrition.'],
            ['slug' => 'apparel', 'name' => 'Apparel', 'color' => '#7c3aed', 'description' => 'Iron Paradise apparel and accessories.'],
            ['slug' => 'beverages', 'name' => 'Beverages', 'color' => '#22c55e', 'description' => 'Hydration and ready-to-drink options.'],
        ];

        $categoriesBySlug = [];
        foreach ($categorySeeds as $index => $seed) {
            $category = ProductCategory::query()->updateOrCreate(
                ['gym_id' => $gymId, 'slug' => $seed['slug']],
                [
                    'gym_id' => $gymId,
                    'name' => $seed['name'],
                    'slug' => $seed['slug'],
                    'description' => self::SEED_TAG . ' ' . $seed['description'],
                    'color' => $seed['color'],
                    'display_order' => $index,
                    'is_active' => true,
                ]
            );

            $categoriesBySlug[$seed['slug']] = $category;
        }

        $productSeeds = [
            ['sku' => 'IPF-WHEY-CHOCO', 'name' => 'Whey Isolate (Chocolate)', 'category' => 'supplements', 'price' => 34.99, 'cost_price' => 17.50, 'stock' => 28, 'threshold' => 8],
            ['sku' => 'IPF-WHEY-VAN', 'name' => 'Whey Isolate (Vanilla)', 'category' => 'supplements', 'price' => 34.99, 'cost_price' => 17.50, 'stock' => 24, 'threshold' => 8],
            ['sku' => 'IPF-PRE-BLUERAZ', 'name' => 'Pre-Workout (Blue Raz)', 'category' => 'supplements', 'price' => 27.50, 'cost_price' => 13.20, 'stock' => 22, 'threshold' => 6],
            ['sku' => 'IPF-CREATINE', 'name' => 'Creatine', 'category' => 'supplements', 'price' => 19.99, 'cost_price' => 9.50, 'stock' => 30, 'threshold' => 10],
            ['sku' => 'IPF-TEE-BLK', 'name' => 'Iron Paradise Branded T-Shirts', 'category' => 'apparel', 'price' => 24.00, 'cost_price' => 9.20, 'stock' => 18, 'threshold' => 8],
            ['sku' => 'IPF-LIFT-STRAP', 'name' => 'Lifting Straps', 'category' => 'apparel', 'price' => 14.50, 'cost_price' => 5.40, 'stock' => 14, 'threshold' => 14],
            ['sku' => 'IPF-GYM-BAG', 'name' => 'Gym Bags', 'category' => 'apparel', 'price' => 39.00, 'cost_price' => 16.00, 'stock' => 12, 'threshold' => 15],
            ['sku' => 'IPF-WATER-CASE', 'name' => 'Case of Water', 'category' => 'beverages', 'price' => 8.50, 'cost_price' => 3.30, 'stock' => 50, 'threshold' => 20],
            ['sku' => 'IPF-RTD-SHAKE', 'name' => 'Protein Shakes (RTD)', 'category' => 'beverages', 'price' => 3.80, 'cost_price' => 1.45, 'stock' => 36, 'threshold' => 12],
            ['sku' => 'IPF-ENERGY', 'name' => 'Energy Drinks', 'category' => 'beverages', 'price' => 2.60, 'cost_price' => 0.95, 'stock' => 20, 'threshold' => 20],
        ];

        $productsById = [];

        foreach ($productSeeds as $index => $seed) {
            $category = $categoriesBySlug[$seed['category']];

            $product = Product::query()->updateOrCreate(
                ['gym_id' => $gymId, 'sku' => $seed['sku']],
                [
                    'gym_id' => $gymId,
                    'product_category_id' => $category->id,
                    'name' => $seed['name'],
                    'slug' => Str::slug($seed['name']),
                    'description' => self::SEED_TAG . ' localized inventory item',
                    'sku' => $seed['sku'],
                    'price' => $seed['price'],
                    'cost_price' => $seed['cost_price'],
                    'currency' => 'GBP',
                    'tax_rate' => 20.00,
                    'price_includes_tax' => true,
                    'eligible_for_member_discount' => true,
                    'member_discount_percentage' => 8,
                    'track_inventory' => true,
                    'stock_quantity' => $seed['stock'],
                    'low_stock_threshold' => $seed['threshold'],
                    'allow_backorder' => false,
                    'product_type' => 'physical',
                    'display_order' => $index,
                    'is_featured' => in_array($seed['sku'], ['IPF-WHEY-CHOCO', 'IPF-GYM-BAG', 'IPF-RTD-SHAKE'], true),
                    'show_on_pos' => true,
                    'is_active' => true,
                ]
            );

            $productsById[(int) $product->id] = $product;
        }

        return [
            'product_count' => count($productsById),
            'products_by_id' => $productsById,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function insertPayment(array $payload): int
    {
        $metadata = $payload['metadata'] ?? null;

        $row = [
            'uuid' => (string) Str::uuid(),
            'payment_reference' => $this->nextPaymentReference(),
            'gym_id' => $payload['gym_id'],
            'transaction_id' => $payload['transaction_id'] ?? null,
            'membership_id' => $payload['membership_id'] ?? null,
            'user_id' => $payload['user_id'] ?? null,
            'payment_method' => $payload['payment_method'] ?? 'card',
            'payment_provider' => $payload['payment_provider'] ?? 'manual',
            'payment_type' => $payload['payment_type'] ?? 'one_time',
            'amount' => $payload['amount'],
            'currency' => 'GBP',
            'status' => $payload['status'] ?? 'succeeded',
            'scheduled_date' => $payload['scheduled_date'] ?? null,
            'processed_at' => $payload['processed_at'] ?? null,
            'completed_at' => $payload['completed_at'] ?? null,
            'failed_at' => null,
            'failure_reason' => null,
            'failure_code' => null,
            'refund_amount' => 0,
            'refunded_amount' => 0,
            'is_fully_refunded' => false,
            'metadata' => is_array($metadata) ? json_encode($metadata) : $metadata,
            'idempotency_key' => (string) Str::uuid(),
            'retry_count' => 0,
            'next_retry_at' => null,
            'is_recurring' => (bool) ($payload['is_recurring'] ?? false),
            'billing_period_start' => null,
            'billing_period_end' => null,
            'created_at' => $payload['created_at'] ?? now(),
            'updated_at' => $payload['updated_at'] ?? now(),
        ];

        return DB::table('payments')->insertGetId($this->filterForTable('payments', $row));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function insertTransaction(array $payload): int
    {
        $createdAt = $payload['created_at'] ?? now();

        $row = [
            'uuid' => (string) Str::uuid(),
            'gym_id' => $payload['gym_id'],
            'user_id' => $payload['user_id'] ?? null,
            'staff_id' => $payload['staff_id'] ?? null,
            'membership_id' => $payload['membership_id'] ?? null,
            'transaction_number' => $this->nextTransactionNumber($createdAt),
            'receipt_number' => sprintf('IPR-%s-%05d', $createdAt->format('Ymd'), $this->transactionCounter),
            'type' => $payload['type'] ?? 'sale',
            'source' => $payload['source'] ?? 'pos',
            'subtotal' => $payload['subtotal'] ?? 0,
            'tax_amount' => $payload['tax_amount'] ?? 0,
            'discount_amount' => $payload['discount_amount'] ?? 0,
            'total_amount' => $payload['total_amount'] ?? 0,
            'currency' => 'GBP',
            'discount_type' => null,
            'discount_value' => null,
            'discount_reason' => null,
            'discount_code' => null,
            'payment_status' => $payload['payment_status'] ?? 'paid',
            'amount_paid' => $payload['amount_paid'] ?? $payload['total_amount'] ?? 0,
            'amount_due' => $payload['amount_due'] ?? 0,
            'change_given' => 0,
            'status' => $payload['status'] ?? 'completed',
            'completed_at' => $payload['completed_at'] ?? $createdAt,
            'voided_at' => null,
            'voided_by' => null,
            'void_reason' => null,
            'original_transaction_id' => null,
            'terminal_id' => $payload['terminal_id'] ?? null,
            'location' => $payload['location'] ?? null,
            'notes' => $payload['notes'] ?? null,
            'staff_notes' => $payload['staff_notes'] ?? self::SEED_TAG,
            'created_at' => $createdAt,
            'updated_at' => $payload['updated_at'] ?? $createdAt,
        ];

        return DB::table('transactions')->insertGetId($this->filterForTable('transactions', $row));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function insertTransactionItem(array $payload): int
    {
        $row = [
            'uuid' => (string) Str::uuid(),
            'transaction_id' => $payload['transaction_id'],
            'product_id' => $payload['product_id'] ?? null,
            'name' => $payload['name'] ?? 'Item',
            'sku' => $payload['sku'] ?? null,
            'description' => $payload['description'] ?? null,
            'item_type' => $payload['item_type'] ?? 'product',
            'quantity' => $payload['quantity'] ?? 1,
            'unit_price' => $payload['unit_price'] ?? 0,
            'tax_rate' => $payload['tax_rate'] ?? 0,
            'tax_amount' => $payload['tax_amount'] ?? 0,
            'discount_amount' => $payload['discount_amount'] ?? 0,
            'line_total' => $payload['line_total'] ?? 0,
            'membership_plan_id' => $payload['membership_plan_id'] ?? null,
            'class_booking_id' => $payload['class_booking_id'] ?? null,
            'notes' => $payload['notes'] ?? null,
            'created_at' => $payload['created_at'] ?? now(),
            'updated_at' => $payload['updated_at'] ?? now(),
        ];

        return DB::table('transaction_items')->insertGetId($this->filterForTable('transaction_items', $row));
    }

    private function nextBookingReference(Carbon $now): string
    {
        return sprintf('IPB%s%06d', $now->format('ymd'), $this->bookingReferenceCounter++);
    }

    private function nextTransactionNumber(Carbon $time): string
    {
        return sprintf('IPTXNCC%s%06d', $time->format('YmdHis'), $this->transactionCounter++);
    }

    private function nextPaymentReference(): string
    {
        return sprintf('IPPAYCC%s%06d', now()->format('Ymd'), $this->paymentReferenceCounter++);
    }

    private function rruleDayToken(Carbon $date): string
    {
        return match ((int) $date->format('N')) {
            1 => 'MO',
            2 => 'TU',
            3 => 'WE',
            4 => 'TH',
            5 => 'FR',
            6 => 'SA',
            default => 'SU',
        };
    }

    /**
     * @return array<int, Carbon>
     */
    private function buildRecentFeedTimestamps(
        Carbon $now,
        int $todayCount,
        int $yesterdayCount,
        int $startHour,
        int $endHour
    ): array {
        $timestamps = [];
        $today = $now->copy()->startOfDay();
        $yesterday = $now->copy()->subDay()->startOfDay();

        for ($i = 0; $i < $todayCount; $i++) {
            $timestamps[] = $this->randomTimestampInWindow($today, $now, $startHour, $endHour);
        }

        for ($i = 0; $i < $yesterdayCount; $i++) {
            $timestamps[] = $this->randomTimestampInWindow($yesterday, $now, $startHour, $endHour);
        }

        shuffle($timestamps);

        return $timestamps;
    }

    private function randomTimestampInWindow(
        Carbon $dayStart,
        Carbon $now,
        int $startHour,
        int $endHour
    ): Carbon {
        $start = max(0, min(23, $startHour));
        $end = max($start, min(23, $endHour));

        $timestamp = $dayStart->copy()->setTime(
            random_int($start, $end),
            random_int(0, 59),
            random_int(0, 59)
        );

        if ($timestamp->greaterThan($now)) {
            $startTs = $dayStart->getTimestamp();
            $endTs = $now->getTimestamp();

            if ($endTs <= $startTs) {
                return $dayStart->copy();
            }

            return Carbon::createFromTimestamp(
                random_int($startTs, $endTs),
                $now->getTimezone()
            );
        }

        return $timestamp;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function filterForTable(string $table, array $payload): array
    {
        if (!isset($this->columnCache[$table])) {
            if (!Schema::hasTable($table)) {
                return [];
            }

            $this->columnCache[$table] = array_fill_keys(Schema::getColumnListing($table), true);
        }

        return array_intersect_key($payload, $this->columnCache[$table]);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function insertChunked(string $table, array $rows, int $chunkSize = 500): void
    {
        if ($rows === []) {
            return;
        }

        foreach (array_chunk($rows, $chunkSize) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }
}
