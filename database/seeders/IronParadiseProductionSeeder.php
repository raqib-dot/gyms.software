<?php

namespace Database\Seeders;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use Carbon\Carbon;
use Faker\Factory as FakerFactory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class IronParadiseProductionSeeder extends Seeder
{
    private const GYM_SLUG = 'iron-paradise-fitness';
    private const TOTAL_MEMBERS = 1250;
    private const ACTIVE_MEMBERSHIPS = 1062; // 85%
    private const CANCELLED_MEMBERSHIPS = 125; // 10%
    private const OVERDUE_MEMBERSHIPS = 63; // 5%
    private const SEED_HASH_ROUNDS = 4;
    private const RECENT_FEED_TRANSACTIONS_PER_DAY = 14;
    private const RECENT_FEED_MEMBERSHIP_PAYMENTS_PER_DAY = 10;

    private int $paymentReferenceCounter = 1;
    private int $transactionCounter = 1;

    public function run(): void
    {
        mt_srand(20260221);

        DB::disableQueryLog();

        $tableColumns = [
            'users' => $this->tableColumns('users'),
            'memberships' => $this->tableColumns('memberships'),
            'check_ins' => $this->tableColumns('check_ins'),
            'transactions' => $this->tableColumns('transactions'),
            'payments' => $this->tableColumns('payments'),
            'membership_plans' => $this->tableColumns('membership_plans'),
            'gyms' => $this->tableColumns('gyms'),
        ];

        $faker = FakerFactory::create('en_GB');
        $now = now();

        $this->command?->info('Iron Paradise: preparing gym and owner records...');
        $package = $this->ensureGymPackage();
        $gym = $this->ensureGym($package->id, $tableColumns['gyms']);
        $owner = $this->ensureOwner($gym->id, $now, $tableColumns['users']);

        $this->command?->info('Iron Paradise: purging previous seeded dataset...');
        $this->purgeGymDataset($gym->id);

        $this->command?->info('Iron Paradise: seeding plans and members...');
        $plans = $this->seedMembershipPlans($gym->id, $now);
        [$members, $featuredUserIds] = $this->seedMembers($gym->id, $faker, $now, $tableColumns['users']);

        $this->command?->info('Iron Paradise: seeding memberships and check-ins...');
        [$membershipRecords, $overdueUserIds] = $this->seedMemberships(
            $gym->id,
            $owner->id,
            $members,
            $plans,
            $tableColumns['memberships'],
            $now
        );
        $this->syncMembershipPlanCounters($plans, $membershipRecords, $tableColumns['membership_plans']);
        $this->seedCheckIns(
            $gym->id,
            $membershipRecords,
            $featuredUserIds,
            $tableColumns['check_ins'],
            $now
        );

        $this->command?->info('Iron Paradise: seeding transactions and payments...');
        $this->seedTransactions(
            $gym->id,
            $owner->id,
            $membershipRecords,
            $tableColumns['transactions'],
            $now
        );
        $this->seedPayments(
            $gym->id,
            $membershipRecords,
            $overdueUserIds,
            $tableColumns['payments'],
            $now
        );

        Cache::flush();

        $this->command?->info('Iron Paradise Fitness production-style dataset seeded successfully.');
    }

    private function ensureGymPackage(): GymPackage
    {
        return GymPackage::query()->updateOrCreate(
            ['code' => 'growth-plus'],
            [
                'name' => 'Growth Plus',
                'description' => 'High-capacity package tuned for large single-club operations.',
                'display_order' => 1,
                'is_active' => true,
                'is_public' => true,
                'currency' => 'GBP',
                'price' => 699.00,
                'billing_period' => 'monthly',
                'features' => [
                    'classes_enabled' => true,
                    'kiosk_pos_enabled' => true,
                    'kiosk_signin_register_enabled' => true,
                    'kiosk_signout_enabled' => true,
                    'kiosk_register_enabled' => true,
                    'kiosk_signin_register_plus_enabled' => true,
                    'kiosk_signout_plus_enabled' => true,
                    'kiosk_register_plus_enabled' => true,
                    'reports_enabled' => true,
                ],
                'limits' => [
                    'max_members' => 3000,
                    'max_trainers' => 60,
                    'kiosk_signin_register_licenses' => 6,
                    'kiosk_signin_register_plus_licenses' => 4,
                    'kiosk_signout_licenses' => 4,
                    'kiosk_signout_plus_licenses' => 2,
                    'kiosk_register_licenses' => 4,
                    'kiosk_register_plus_licenses' => 2,
                    'kiosk_pos_licenses' => 6,
                ],
            ]
        );
    }

    private function ensureGym(int $gymPackageId, array $gymColumns): Gym
    {
        $payload = [
            'name' => 'Iron Paradise Fitness',
            'description' => 'High-performance strength and conditioning club dataset seeded for production-grade dashboard previews.',
            'email' => 'hello@ironparadise.gym.software',
            'phone' => '+44 20 3987 1022',
            'website' => 'https://ironparadise.gym.software',
            'address_line_1' => '27 Forge Lane',
            'city' => 'Manchester',
            'postcode' => 'M1 4BT',
            'country' => 'GB',
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
            'locale' => 'en_GB',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'subscription_ends_at' => null,
            'is_active' => true,
            'gym_package_id' => $gymPackageId,
            'settings' => [
                'max_capacity' => 420,
                'dashboard_profile' => 'production_ready',
                'brand_tone' => 'performance',
            ],
            'opening_hours' => [
                'mon' => ['open' => '05:00', 'close' => '23:00'],
                'tue' => ['open' => '05:00', 'close' => '23:00'],
                'wed' => ['open' => '05:00', 'close' => '23:00'],
                'thu' => ['open' => '05:00', 'close' => '23:00'],
                'fri' => ['open' => '05:00', 'close' => '22:00'],
                'sat' => ['open' => '06:00', 'close' => '20:00'],
                'sun' => ['open' => '07:00', 'close' => '19:00'],
            ],
        ];

        $payload = $this->filterColumns($payload, $gymColumns);

        return Gym::query()->updateOrCreate(
            ['slug' => self::GYM_SLUG],
            $payload
        );
    }

    private function ensureOwner(int $gymId, Carbon $now, array $userColumns): User
    {
        $payload = [
            'gym_id' => $gymId,
            'name' => 'Iron Paradise',
            'first_name' => 'Iron',
            'last_name' => 'Paradise',
            'email_verified_at' => $now,
            'password' => Hash::make('iLoveGym$oftware67"', ['rounds' => self::SEED_HASH_ROUNDS]),
            'role' => 'gym_owner',
            'phone' => '+44 7700 900122',
            'is_active' => true,
            'approved_at' => $now,
            'approved_by' => null,
        ];

        $payload = $this->filterColumns($payload, $userColumns);

        /** @var User $owner */
        $owner = User::withTrashed()->updateOrCreate(
            ['email' => 'ironparadise@gym.software'],
            $payload
        );

        if (method_exists($owner, 'trashed') && $owner->trashed()) {
            $owner->restore();
        }

        return $owner;
    }

    private function purgeGymDataset(int $gymId): void
    {
        DB::table('check_ins')->where('gym_id', $gymId)->delete();

        if (Schema::hasTable('class_bookings')) {
            DB::table('class_bookings')->where('gym_id', $gymId)->delete();
        }

        $transactionIds = DB::table('transactions')
            ->where('gym_id', $gymId)
            ->pluck('id');

        if ($transactionIds->isNotEmpty() && Schema::hasTable('transaction_items')) {
            DB::table('transaction_items')->whereIn('transaction_id', $transactionIds)->delete();
        }

        DB::table('payments')->where('gym_id', $gymId)->delete();
        DB::table('transactions')->where('gym_id', $gymId)->delete();
        DB::table('memberships')->where('gym_id', $gymId)->delete();
        DB::table('users')->where('gym_id', $gymId)->where('role', 'member')->delete();
    }

    /**
     * @return array<string, MembershipPlan>
     */
    private function seedMembershipPlans(int $gymId, Carbon $now): array
    {
        $planSeeds = [
            'iron-foundation' => [
                'name' => 'Iron Foundation',
                'description' => 'Core floor access, open gym hours, and starter class allocations.',
                'price' => 39.00,
                'display_order' => 1,
                'badge_text' => null,
            ],
            'iron-performance' => [
                'name' => 'Iron Performance',
                'description' => 'Most popular tier with expanded classes and premium access windows.',
                'price' => 49.00,
                'display_order' => 0,
                'badge_text' => 'Most Popular',
            ],
            'iron-elite' => [
                'name' => 'Iron Elite',
                'description' => 'Unlimited classes, all-hours access, and enhanced perks.',
                'price' => 59.00,
                'display_order' => 2,
                'badge_text' => 'Elite',
            ],
        ];

        $plans = [];

        foreach ($planSeeds as $slug => $seed) {
            $plan = MembershipPlan::withoutGymScope()->updateOrCreate(
                ['gym_id' => $gymId, 'slug' => $slug],
                [
                    'gym_id' => $gymId,
                    'name' => $seed['name'],
                    'slug' => $slug,
                    'description' => $seed['description'],
                    'features' => [
                        'Gym Floor Access',
                        'Locker Room Access',
                        'Member App Access',
                    ],
                    'price' => $seed['price'],
                    'currency' => 'GBP',
                    'billing_period' => 'monthly',
                    'billing_interval' => 1,
                    'duration_days' => null,
                    'auto_renew' => true,
                    'has_class_access' => true,
                    'class_bookings_per_period' => $slug === 'iron-foundation' ? 6 : null,
                    'visit_limit_per_period' => null,
                    'has_trainer_access' => $slug !== 'iron-foundation',
                    'trainer_sessions_per_period' => $slug === 'iron-elite' ? 2 : null,
                    'has_epos_discount' => $slug !== 'iron-foundation',
                    'epos_discount_percentage' => $slug === 'iron-elite' ? 12 : ($slug === 'iron-performance' ? 8 : 0),
                    'access_hours' => null,
                    'has_24_7_access' => $slug !== 'iron-foundation',
                    'max_access_per_day' => null,
                    'max_members' => null,
                    'current_member_count' => 0,
                    'is_featured' => $slug === 'iron-performance',
                    'display_order' => $seed['display_order'],
                    'badge_text' => $seed['badge_text'],
                    'badge_color' => $slug === 'iron-elite' ? '#7c3aed' : '#10b981',
                    'is_active' => true,
                    'is_visible' => true,
                    'available_from' => $now->copy()->subMonths(18),
                    'available_until' => null,
                ]
            );

            $plans[$slug] = $plan;
        }

        return $plans;
    }

    /**
     * @return array{0: Collection<int, User>, 1: array<int, int>}
     */
    private function seedMembers(int $gymId, \Faker\Generator $faker, Carbon $now, array $userColumns): array
    {
        $featuredNames = [
            ['Marcus', 'Thorne'],
            ['Sarah', 'Jenkins'],
            ['David', 'Vane'],
            ['Priya', 'Mehta'],
            ['Liam', 'Callahan'],
            ['Naomi', 'Brooks'],
            ['Owen', 'Carter'],
            ['Elena', 'Morales'],
            ['Tyler', 'Shaw'],
            ['Aisha', 'Khan'],
            ['Jasper', 'Cole'],
            ['Maya', 'Reid'],
        ];

        $signupTimestamps = $this->buildSignupTimestamps(self::TOTAL_MEMBERS, $now);
        shuffle($signupTimestamps);

        $memberPasswordHash = Hash::make('MemberAccess#2026', ['rounds' => self::SEED_HASH_ROUNDS]);
        $pinHashPool = $this->buildPinHashPool();

        $memberRows = [];
        $featuredEmails = [];

        for ($i = 0; $i < self::TOTAL_MEMBERS; $i++) {
            [$firstName, $lastName] = $i < count($featuredNames)
                ? $featuredNames[$i]
                : [$faker->firstName(), $faker->lastName()];

            $sequence = $i + 1;
            $baseEmail = Str::slug($firstName . '.' . $lastName, '.');
            $email = strtolower(sprintf('%s.%04d@ironparadise.gym', $baseEmail, $sequence));

            if ($i < count($featuredNames)) {
                $featuredEmails[] = $email;
            }

            $pinHash = $pinHashPool[array_rand($pinHashPool)];
            $hasFingerprint = random_int(1, 100) <= 72;
            $createdAt = $signupTimestamps[$i];

            $row = [
                'uuid' => (string) Str::uuid(),
                'gym_id' => $gymId,
                'name' => trim($firstName . ' ' . $lastName),
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email,
                'email_verified_at' => $now,
                'password' => $memberPasswordHash,
                'role' => 'member',
                'phone' => '+44 7' . random_int(100000000, 999999999),
                'member_number' => sprintf('IPM%05d', $sequence),
                'pin_code' => $pinHash,
                'has_biometric_enrolled' => $hasFingerprint,
                'fingerprint_id' => $hasFingerprint ? sprintf('IPF-%05d', $sequence) : null,
                'fingerprint_enrolled_at' => $hasFingerprint ? $createdAt->copy()->addDays(random_int(1, 90)) : null,
                'is_active' => true,
                'approved_at' => $now,
                'approved_by' => null,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ];

            $memberRows[] = $this->filterColumns($row, $userColumns);
        }

        $this->insertChunked('users', $memberRows, 250);

        $members = User::query()
            ->where('gym_id', $gymId)
            ->where('role', 'member')
            ->orderBy('id')
            ->get(['id', 'email', 'first_name', 'last_name', 'created_at']);

        $featuredUserIds = $members
            ->whereIn('email', $featuredEmails)
            ->pluck('id')
            ->values()
            ->all();

        return [$members, $featuredUserIds];
    }

    /**
     * @return array<int, string>
     */
    private function buildPinHashPool(int $size = 24): array
    {
        $pool = [];

        while (count($pool) < $size) {
            $pin = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $pool[$pin] = Hash::make($pin, ['rounds' => self::SEED_HASH_ROUNDS]);
        }

        return array_values($pool);
    }

    /**
     * @param array<string, MembershipPlan> $plans
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, int>}
     */
    private function seedMemberships(
        int $gymId,
        int $ownerId,
        Collection $members,
        array $plans,
        array $membershipColumns,
        Carbon $now
    ): array {
        $statusPool = array_merge(
            array_fill(0, self::ACTIVE_MEMBERSHIPS, 'active'),
            array_fill(0, self::CANCELLED_MEMBERSHIPS, 'cancelled'),
            array_fill(0, self::OVERDUE_MEMBERSHIPS, 'overdue')
        );
        shuffle($statusPool);

        $activePlanPool = array_merge(
            array_fill(0, 319, 'iron-foundation'),
            array_fill(0, 478, 'iron-performance'),
            array_fill(0, 265, 'iron-elite')
        );
        shuffle($activePlanPool);

        $generalPlanPool = array_merge(
            array_fill(0, 5, 'iron-foundation'),
            array_fill(0, 7, 'iron-performance'),
            array_fill(0, 4, 'iron-elite')
        );

        $membershipRows = [];
        $overdueUserIds = [];

        foreach ($members->values() as $index => $member) {
            $statusLabel = $statusPool[$index] ?? 'active';
            $planSlug = $statusLabel === 'active'
                ? array_pop($activePlanPool)
                : $generalPlanPool[random_int(0, count($generalPlanPool) - 1)];

            /** @var MembershipPlan $plan */
            $plan = $plans[$planSlug ?: 'iron-performance'];

            $startAt = Carbon::parse($member->created_at)->copy();
            $billingDay = random_int(1, 28);
            $activatedAt = $startAt->copy()->addMinutes(random_int(5, 240));

            $membershipStatus = 'active';
            $cancelledAt = null;
            $cancelledBy = null;
            $endDate = null;
            $nextBillingDate = $now->copy()->addDays(random_int(2, 25))->toDateString();
            $lastPaymentDate = $now->copy()->subDays(random_int(2, 30));
            $notes = 'Production-style seed membership record.';

            if ($statusLabel === 'cancelled') {
                $membershipStatus = 'cancelled';
                $cancelledAt = $startAt->copy()->addDays(random_int(45, 300));
                if ($cancelledAt->greaterThan($now->copy()->subDays(3))) {
                    $cancelledAt = $now->copy()->subDays(random_int(3, 70));
                }

                $cancelledBy = $ownerId;
                $endDate = $cancelledAt->toDateString();
                $nextBillingDate = $cancelledAt->copy()->subDays(random_int(2, 21))->toDateString();
                $lastPaymentDate = $cancelledAt->copy()->subDays(random_int(3, 28));
                $notes = 'Cancelled historical membership for retention/churn reporting.';
            }

            if ($statusLabel === 'overdue') {
                $membershipStatus = 'active';
                $nextBillingDate = $now->copy()->subDays(random_int(1, 24))->toDateString();
                $lastPaymentDate = $now->copy()->subDays(random_int(35, 75));
                $notes = 'Active but overdue membership for payment-alert dashboard widgets.';
                $overdueUserIds[] = (int) $member->id;
            }

            $row = [
                'uuid' => (string) Str::uuid(),
                'gym_id' => $gymId,
                'user_id' => (int) $member->id,
                'membership_plan_id' => (int) $plan->id,
                'membership_number' => sprintf('IPF%06d', $index + 1),
                'status' => $membershipStatus,
                'start_date' => $startAt->toDateString(),
                'end_date' => $endDate,
                'next_billing_date' => $nextBillingDate,
                'billing_day' => $billingDay,
                'activated_at' => $activatedAt,
                'paused_at' => null,
                'cancelled_at' => $cancelledAt,
                'expired_at' => null,
                'renewed_at' => null,
                'pause_days_used' => 0,
                'pause_days_allowed' => 30,
                'classes_booked_this_period' => random_int(0, 4),
                'trainer_sessions_this_period' => random_int(0, 2),
                'check_ins_this_period' => random_int(5, 28),
                'last_check_in_at' => $now->copy()->subDays(random_int(0, 7))->subMinutes(random_int(5, 600)),
                'price_paid' => (float) $plan->price,
                'currency' => 'GBP',
                'payment_method' => 'direct_debit',
                'auto_renew' => true,
                'renewal_count' => random_int(0, 7),
                'last_billing_date' => $lastPaymentDate->toDateString(),
                'last_payment_date' => $lastPaymentDate,
                'cancellation_reason' => $statusLabel === 'cancelled' ? ['moving_away', 'cost', 'schedule_change'][random_int(0, 2)] : null,
                'cancellation_notes' => $statusLabel === 'cancelled' ? 'Historical cancellation seeded for realistic retention analytics.' : null,
                'cancellation_requested_at' => $statusLabel === 'cancelled' ? $cancelledAt?->copy()->subDays(random_int(1, 10)) : null,
                'cancelled_by' => $cancelledBy,
                'notes' => $notes,
                'created_at' => $startAt,
                'updated_at' => $statusLabel === 'cancelled' ? $cancelledAt : $now->copy()->subDays(random_int(0, 20)),
            ];

            $membershipRows[] = $this->filterColumns($row, $membershipColumns);
        }

        $this->insertChunked('memberships', $membershipRows, 250);

        $records = DB::table('memberships')
            ->where('gym_id', $gymId)
            ->select([
                'id',
                'user_id',
                'membership_plan_id',
                'status',
                'created_at',
                'cancelled_at',
                'next_billing_date',
                'price_paid',
            ])
            ->get()
            ->map(fn ($row) => (array) $row)
            ->values()
            ->all();

        return [$records, array_values(array_unique($overdueUserIds))];
    }

    /**
     * @param array<string, MembershipPlan> $plans
     * @param array<int, array<string, mixed>> $membershipRecords
     */
    private function syncMembershipPlanCounters(array $plans, array $membershipRecords, array $membershipPlanColumns): void
    {
        $activeCounts = [];

        foreach ($membershipRecords as $record) {
            if (($record['status'] ?? null) !== 'active') {
                continue;
            }

            $planId = (int) ($record['membership_plan_id'] ?? 0);
            if ($planId <= 0) {
                continue;
            }

            $activeCounts[$planId] = ($activeCounts[$planId] ?? 0) + 1;
        }

        foreach ($plans as $plan) {
            if (!isset($membershipPlanColumns['current_member_count'])) {
                continue;
            }

            DB::table('membership_plans')
                ->where('id', $plan->id)
                ->update(['current_member_count' => $activeCounts[$plan->id] ?? 0]);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $membershipRecords
     * @param array<int, int> $featuredUserIds
     */
    private function seedCheckIns(
        int $gymId,
        array $membershipRecords,
        array $featuredUserIds,
        array $checkInColumns,
        Carbon $now
    ): void {
        $membershipByUser = [];
        $activeUserIds = [];

        foreach ($membershipRecords as $record) {
            $userId = (int) $record['user_id'];
            if ($userId <= 0) {
                continue;
            }

            $membershipByUser[$userId] = (int) $record['id'];

            if (($record['status'] ?? null) === 'active') {
                $activeUserIds[] = $userId;
            }
        }

        if ($activeUserIds === []) {
            return;
        }

        $rows = [];

        for ($dayOffset = 29; $dayOffset >= 0; $dayOffset--) {
            $day = $now->copy()->subDays($dayOffset)->startOfDay();
            $isWeekend = in_array((int) $day->format('N'), [6, 7], true);

            $dailyTarget = $isWeekend
                ? random_int(90, 140)
                : random_int(170, 250);

            for ($i = 0; $i < $dailyTarget; $i++) {
                $userId = $activeUserIds[random_int(0, count($activeUserIds) - 1)];
                $checkedInAt = $this->randomCheckInTimestamp($day, $now);
                $method = $this->pickCheckInMethod();

                $checkedOutAt = $checkedInAt->copy()->addMinutes(random_int(35, 130));
                $duration = $checkedOutAt->diffInMinutes($checkedInAt);

                if ($checkedOutAt->greaterThan($now)) {
                    $checkedOutAt = null;
                    $duration = null;
                }

                if ($dayOffset === 0 && $checkedInAt->greaterThan($now->copy()->subHours(3)) && random_int(1, 100) <= 40) {
                    $checkedOutAt = null;
                    $duration = null;
                }

                $row = [
                    'uuid' => (string) Str::uuid(),
                    'gym_id' => $gymId,
                    'user_id' => $userId,
                    'membership_id' => $membershipByUser[$userId] ?? null,
                    'check_in_method' => $method,
                    'status' => 'success',
                    'failure_reason' => null,
                    'checked_in_at' => $checkedInAt,
                    'checked_out_at' => $checkedOutAt,
                    'duration_minutes' => $duration,
                    'terminal_id' => 'IPF-KIOSK-01',
                    'ip_address' => '10.42.0.' . random_int(10, 240),
                    'location' => 'Main Entrance',
                    'is_valid' => true,
                    'validation_status' => 'valid',
                    'validation_message' => null,
                    'is_manual_override' => false,
                    'override_by' => null,
                    'override_reason' => null,
                    'is_guest' => false,
                    'created_at' => $checkedInAt,
                    'updated_at' => $checkedInAt,
                ];

                $rows[] = $this->filterColumns($row, $checkInColumns);
            }

            $failedAttempts = random_int(4, 9);
            for ($f = 0; $f < $failedAttempts; $f++) {
                $attemptAt = $this->randomCheckInTimestamp($day, $now);
                $reason = ['invalid_pin', 'fingerprint_not_recognized', 'membership_expired', 'visit_limit_reached'][random_int(0, 3)];
                $method = ['pin', 'biometric', 'qr_code'][random_int(0, 2)];

                $failedRow = [
                    'uuid' => (string) Str::uuid(),
                    'gym_id' => $gymId,
                    'user_id' => $activeUserIds[random_int(0, count($activeUserIds) - 1)],
                    'membership_id' => null,
                    'check_in_method' => $method,
                    'status' => 'failed',
                    'failure_reason' => $reason,
                    'checked_in_at' => $attemptAt,
                    'checked_out_at' => null,
                    'duration_minutes' => null,
                    'terminal_id' => 'IPF-KIOSK-01',
                    'ip_address' => '10.42.0.' . random_int(10, 240),
                    'location' => 'Main Entrance',
                    'is_valid' => false,
                    'validation_status' => $reason,
                    'validation_message' => 'Seeded failed attempt for kiosk alert realism.',
                    'is_manual_override' => false,
                    'override_by' => null,
                    'override_reason' => null,
                    'is_guest' => false,
                    'created_at' => $attemptAt,
                    'updated_at' => $attemptAt,
                ];

                $rows[] = $this->filterColumns($failedRow, $checkInColumns);
            }
        }

        $recentCandidates = $featuredUserIds !== [] ? $featuredUserIds : $activeUserIds;

        for ($i = 0; $i < 50; $i++) {
            $userId = $recentCandidates[$i % count($recentCandidates)];
            $checkedInAt = $now->copy()->subMinutes(random_int(1, 119))->subSeconds(random_int(0, 59));
            $method = $this->pickCheckInMethod();

            $checkedOutAt = null;
            $duration = null;

            if (random_int(1, 100) <= 28) {
                $candidateCheckout = $checkedInAt->copy()->addMinutes(random_int(10, 65));
                if ($candidateCheckout->lessThan($now)) {
                    $checkedOutAt = $candidateCheckout;
                    $duration = $candidateCheckout->diffInMinutes($checkedInAt);
                }
            }

            $recentRow = [
                'uuid' => (string) Str::uuid(),
                'gym_id' => $gymId,
                'user_id' => $userId,
                'membership_id' => $membershipByUser[$userId] ?? null,
                'check_in_method' => $method,
                'status' => 'success',
                'failure_reason' => null,
                'checked_in_at' => $checkedInAt,
                'checked_out_at' => $checkedOutAt,
                'duration_minutes' => $duration,
                'terminal_id' => 'IPF-KIOSK-02',
                'ip_address' => '10.42.1.' . random_int(10, 240),
                'location' => 'Turnstile Lane',
                'is_valid' => true,
                'validation_status' => 'valid',
                'validation_message' => null,
                'is_manual_override' => false,
                'override_by' => null,
                'override_reason' => null,
                'is_guest' => false,
                'created_at' => $checkedInAt,
                'updated_at' => $checkedInAt,
            ];

            $rows[] = $this->filterColumns($recentRow, $checkInColumns);
        }

        $this->insertChunked('check_ins', $rows, 500);
    }

    /**
     * @param array<int, array<string, mixed>> $membershipRecords
     */
    private function seedTransactions(
        int $gymId,
        int $ownerId,
        array $membershipRecords,
        array $transactionColumns,
        Carbon $now
    ): void {
        if ($membershipRecords === []) {
            return;
        }

        $userIds = array_values(array_unique(array_map(fn ($m) => (int) $m['user_id'], $membershipRecords)));
        if ($userIds === []) {
            return;
        }

        $rows = [];
        $recentFeedTransactionTimestamps = $this->buildRecentFeedTimestamps(
            $now,
            self::RECENT_FEED_TRANSACTIONS_PER_DAY,
            self::RECENT_FEED_TRANSACTIONS_PER_DAY,
            6,
            22
        );

        for ($i = 0; $i < 420; $i++) {
            if ($recentFeedTransactionTimestamps !== []) {
                $createdAt = array_pop($recentFeedTransactionTimestamps);
            } else {
                $createdAt = $i < 44
                    ? $now->copy()->subMinutes(random_int(15, 760))
                    : $now->copy()->subDays(random_int(1, 45))->setTime(random_int(6, 22), random_int(0, 59), random_int(0, 59));
            }

            $subtotal = round(random_int(450, 9200) / 100, 2);
            $taxAmount = round($subtotal * 0.20, 2);
            $discount = random_int(1, 100) <= 17 ? round(random_int(25, 500) / 100, 2) : 0.00;
            $total = max(1, round($subtotal + $taxAmount - $discount, 2));

            $row = [
                'uuid' => (string) Str::uuid(),
                'gym_id' => $gymId,
                'user_id' => $userIds[random_int(0, count($userIds) - 1)],
                'staff_id' => $ownerId,
                'membership_id' => null,
                'transaction_number' => $this->nextTransactionNumber($createdAt),
                'receipt_number' => sprintf('IPR-%s-%05d', $createdAt->format('Ymd'), $this->transactionCounter),
                'type' => 'sale',
                'source' => 'pos',
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'discount_amount' => $discount,
                'total_amount' => $total,
                'currency' => 'GBP',
                'discount_type' => $discount > 0 ? 'fixed' : null,
                'discount_value' => $discount > 0 ? $discount : null,
                'discount_reason' => $discount > 0 ? 'Member loyalty offer' : null,
                'payment_status' => 'paid',
                'amount_paid' => $total,
                'amount_due' => 0,
                'change_given' => 0,
                'status' => 'completed',
                'completed_at' => $createdAt,
                'terminal_id' => 'IPF-POS-01',
                'location' => 'Front Desk',
                'notes' => null,
                'staff_notes' => 'Seeded POS revenue data for dashboard realism.',
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ];

            $rows[] = $this->filterColumns($row, $transactionColumns);
        }

        $this->insertChunked('transactions', $rows, 300);
    }

    /**
     * @param array<int, array<string, mixed>> $membershipRecords
     * @param array<int, int> $overdueUserIds
     */
    private function seedPayments(
        int $gymId,
        array $membershipRecords,
        array $overdueUserIds,
        array $paymentColumns,
        Carbon $now
    ): void {
        $rows = [];

        $overdueLookup = array_fill_keys($overdueUserIds, true);
        $lastTwelveMonthsStart = $now->copy()->startOfMonth()->subMonths(11);

        foreach ($membershipRecords as $record) {
            $membershipId = (int) ($record['id'] ?? 0);
            $userId = (int) ($record['user_id'] ?? 0);
            $status = (string) ($record['status'] ?? 'active');
            $createdAt = Carbon::parse($record['created_at'] ?? $now)->startOfMonth();
            $cancelledAt = isset($record['cancelled_at']) && $record['cancelled_at']
                ? Carbon::parse($record['cancelled_at'])->startOfMonth()
                : null;

            $price = max(1.00, (float) ($record['price_paid'] ?? 49.00));

            $cursor = $createdAt->greaterThan($lastTwelveMonthsStart)
                ? $createdAt->copy()
                : $lastTwelveMonthsStart->copy();

            $endCursor = $now->copy()->startOfMonth();

            while ($cursor->lessThanOrEqualTo($endCursor)) {
                if ($status === 'cancelled' && $cancelledAt && $cursor->greaterThan($cancelledAt)) {
                    break;
                }

                $scheduledAt = $cursor->copy()
                    ->setDay(min(random_int(1, 28), $cursor->daysInMonth))
                    ->setTime(random_int(5, 11), random_int(0, 59), random_int(0, 59));

                if ($scheduledAt->greaterThan($now)) {
                    $cursor->addMonthNoOverflow();
                    continue;
                }

                $isOverdueThisMonth = isset($overdueLookup[$userId]) && $cursor->isSameMonth($now);

                if (!$isOverdueThisMonth) {
                    $base = [
                        'uuid' => (string) Str::uuid(),
                        'gym_id' => $gymId,
                        'user_id' => $userId,
                        'membership_id' => $membershipId,
                        'transaction_id' => null,
                        'payment_reference' => $this->nextPaymentReference($now),
                        'payment_method' => 'direct_debit',
                        'payment_provider' => 'gocardless',
                        'payment_type' => 'recurring',
                        'amount' => $price,
                        'currency' => 'GBP',
                        'status' => 'succeeded',
                        'scheduled_date' => $scheduledAt->toDateString(),
                        'processed_at' => $scheduledAt,
                        'completed_at' => $scheduledAt,
                        'failed_at' => null,
                        'failure_reason' => null,
                        'failure_code' => null,
                        'retry_count' => 0,
                        'next_retry_at' => null,
                        'refund_amount' => 0,
                        'refunded_amount' => 0,
                        'is_fully_refunded' => false,
                        'metadata' => json_encode([
                            'source' => 'subscription_recurring',
                            'seed' => 'iron_paradise_production',
                        ], JSON_THROW_ON_ERROR),
                        'created_at' => $scheduledAt,
                        'updated_at' => $scheduledAt,
                    ];

                    $rows[] = $this->filterColumns($base, $paymentColumns);
                }

                $cursor->addMonthNoOverflow();
            }
        }

        $overdueMemberships = collect($membershipRecords)
            ->filter(fn ($record) => isset($overdueLookup[(int) $record['user_id']]))
            ->values();

        foreach ($overdueMemberships->take(18) as $index => $record) {
            $failedAt = $now->copy()->subDays($index % 2)->setTime(random_int(8, 20), random_int(0, 59), random_int(0, 59));

            $failed = [
                'uuid' => (string) Str::uuid(),
                'gym_id' => $gymId,
                'user_id' => (int) $record['user_id'],
                'membership_id' => (int) $record['id'],
                'transaction_id' => null,
                'payment_reference' => $this->nextPaymentReference($now),
                'payment_method' => 'direct_debit',
                'payment_provider' => 'gocardless',
                'payment_type' => 'recurring',
                'amount' => max(1.00, (float) ($record['price_paid'] ?? 49.00)),
                'currency' => 'GBP',
                'status' => 'failed',
                'scheduled_date' => $failedAt->toDateString(),
                'processed_at' => null,
                'completed_at' => null,
                'failed_at' => $failedAt,
                'failure_reason' => 'insufficient_funds',
                'failure_code' => 'DD01',
                'retry_count' => 1,
                'next_retry_at' => $failedAt->copy()->addDays(3),
                'refund_amount' => 0,
                'refunded_amount' => 0,
                'is_fully_refunded' => false,
                'metadata' => json_encode([
                    'source' => 'failed_direct_debit',
                    'seed' => 'iron_paradise_production',
                ], JSON_THROW_ON_ERROR),
                'created_at' => $failedAt,
                'updated_at' => $failedAt,
            ];

            $rows[] = $this->filterColumns($failed, $paymentColumns);
        }

        foreach ($overdueMemberships->slice(18, 12) as $record) {
            $scheduled = $now->copy()->setTime(random_int(7, 20), random_int(0, 59), random_int(0, 59));

            $pending = [
                'uuid' => (string) Str::uuid(),
                'gym_id' => $gymId,
                'user_id' => (int) $record['user_id'],
                'membership_id' => (int) $record['id'],
                'transaction_id' => null,
                'payment_reference' => $this->nextPaymentReference($now),
                'payment_method' => 'direct_debit',
                'payment_provider' => 'gocardless',
                'payment_type' => 'recurring',
                'amount' => max(1.00, (float) ($record['price_paid'] ?? 49.00)),
                'currency' => 'GBP',
                'status' => 'pending',
                'scheduled_date' => $scheduled->toDateString(),
                'processed_at' => null,
                'completed_at' => null,
                'failed_at' => null,
                'failure_reason' => null,
                'failure_code' => null,
                'retry_count' => 0,
                'next_retry_at' => $scheduled->copy()->addDays(2),
                'refund_amount' => 0,
                'refunded_amount' => 0,
                'is_fully_refunded' => false,
                'metadata' => json_encode([
                    'source' => 'payment_pending_review',
                    'seed' => 'iron_paradise_production',
                ], JSON_THROW_ON_ERROR),
                'created_at' => $scheduled,
                'updated_at' => $scheduled,
            ];

            $rows[] = $this->filterColumns($pending, $paymentColumns);
        }

        $this->appendRecentSuccessfulMembershipPayments(
            $rows,
            $gymId,
            $membershipRecords,
            $overdueLookup,
            $paymentColumns,
            $now
        );

        if ($rows === []) {
            return;
        }

        $insertColumnMap = [];
        foreach ($rows as $row) {
            foreach (array_keys($row) as $column) {
                $insertColumnMap[$column] = true;
            }
        }

        $normalizedRowTemplate = array_fill_keys(array_keys($insertColumnMap), null);
        $rows = array_map(
            static fn (array $row): array => array_replace($normalizedRowTemplate, $row),
            $rows
        );

        $this->insertChunked('payments', $rows, 500);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, array<string, mixed>> $membershipRecords
     * @param array<int, bool> $overdueLookup
     * @param array<string, bool> $paymentColumns
     */
    private function appendRecentSuccessfulMembershipPayments(
        array &$rows,
        int $gymId,
        array $membershipRecords,
        array $overdueLookup,
        array $paymentColumns,
        Carbon $now
    ): void {
        $eligibleMemberships = array_values(array_filter(
            $membershipRecords,
            static function (array $record) use ($overdueLookup): bool {
                $membershipId = (int) ($record['id'] ?? 0);
                $userId = (int) ($record['user_id'] ?? 0);
                $status = (string) ($record['status'] ?? '');

                if ($membershipId <= 0 || $userId <= 0 || $status !== 'active') {
                    return false;
                }

                return !isset($overdueLookup[$userId]);
            }
        ));

        if ($eligibleMemberships === []) {
            return;
        }

        shuffle($eligibleMemberships);

        $targetCount = min(
            count($eligibleMemberships),
            self::RECENT_FEED_MEMBERSHIP_PAYMENTS_PER_DAY * 2
        );

        $recentFeedTimestamps = $this->buildRecentFeedTimestamps(
            $now,
            (int) ceil($targetCount / 2),
            (int) floor($targetCount / 2),
            5,
            11
        );

        for ($i = 0; $i < $targetCount; $i++) {
            $record = $eligibleMemberships[$i];
            $scheduledAt = $recentFeedTimestamps !== []
                ? array_pop($recentFeedTimestamps)
                : $this->randomTimestampInWindow($now->copy()->startOfDay(), $now, 5, 11);

            $payment = [
                'uuid' => (string) Str::uuid(),
                'gym_id' => $gymId,
                'user_id' => (int) $record['user_id'],
                'membership_id' => (int) $record['id'],
                'transaction_id' => null,
                'payment_reference' => $this->nextPaymentReference($scheduledAt),
                'payment_method' => 'direct_debit',
                'payment_provider' => 'gocardless',
                'payment_type' => 'recurring',
                'amount' => max(1.00, (float) ($record['price_paid'] ?? 49.00)),
                'currency' => 'GBP',
                'status' => 'succeeded',
                'scheduled_date' => $scheduledAt->toDateString(),
                'processed_at' => $scheduledAt,
                'completed_at' => $scheduledAt,
                'failed_at' => null,
                'failure_reason' => null,
                'failure_code' => null,
                'retry_count' => 0,
                'next_retry_at' => null,
                'refund_amount' => 0,
                'refunded_amount' => 0,
                'is_fully_refunded' => false,
                'metadata' => json_encode([
                    'source' => 'recent_membership_feed',
                    'seed' => 'iron_paradise_production',
                ], JSON_THROW_ON_ERROR),
                'created_at' => $scheduledAt,
                'updated_at' => $scheduledAt,
            ];

            $rows[] = $this->filterColumns($payment, $paymentColumns);
        }
    }

    /**
     * @return array<int, Carbon>
     */
    private function buildSignupTimestamps(int $totalMembers, Carbon $now): array
    {
        $months = 12;
        $growthRate = 1.025;
        $targets = $this->buildMonthlyTargets($totalMembers, $months, $growthRate);

        $timestamps = [];

        for ($monthIndex = 0; $monthIndex < $months; $monthIndex++) {
            $monthStart = $now->copy()->subMonths($months - $monthIndex - 1)->startOfMonth();
            $isCurrentMonth = $monthStart->isSameMonth($now);
            $maxDay = $isCurrentMonth ? max(1, (int) $now->format('d')) : $monthStart->daysInMonth;

            for ($i = 0; $i < $targets[$monthIndex]; $i++) {
                $day = random_int(1, $maxDay);
                $timestamps[] = $monthStart->copy()->setDay($day)->setTime(
                    random_int(6, 21),
                    random_int(0, 59),
                    random_int(0, 59)
                );
            }
        }

        while (count($timestamps) < $totalMembers) {
            $timestamps[] = $now->copy()->subDays(random_int(0, 330))->setTime(
                random_int(6, 21),
                random_int(0, 59),
                random_int(0, 59)
            );
        }

        return array_slice($timestamps, 0, $totalMembers);
    }

    /**
     * @return array<int, int>
     */
    private function buildMonthlyTargets(int $total, int $months, float $growthRate): array
    {
        $weights = [];
        for ($i = 0; $i < $months; $i++) {
            $weights[$i] = $growthRate ** $i;
        }

        $weightTotal = array_sum($weights);
        $targets = [];
        $allocated = 0;

        for ($i = 0; $i < $months; $i++) {
            $count = (int) floor(($weights[$i] / $weightTotal) * $total);
            $targets[$i] = $count;
            $allocated += $count;
        }

        $remaining = $total - $allocated;
        $cursor = $months - 1;

        while ($remaining > 0) {
            $targets[$cursor]++;
            $remaining--;
            $cursor = $cursor <= 0 ? $months - 1 : $cursor - 1;
        }

        return $targets;
    }

    private function pickCheckInMethod(): string
    {
        $roll = random_int(1, 100);

        if ($roll <= 60) {
            return 'qr_code';
        }

        if ($roll <= 90) {
            return 'biometric';
        }

        return 'pin';
    }

    private function randomCheckInTimestamp(Carbon $day, Carbon $now): Carbon
    {
        $roll = random_int(1, 100);

        if ($roll <= 45) {
            $hour = random_int(6, 8);
        } elseif ($roll <= 80) {
            $hour = random_int(17, 19);
        } elseif ($roll <= 90) {
            $hour = random_int(12, 14);
        } else {
            $hour = random_int(9, 21);
        }

        $timestamp = $day->copy()->setTime($hour, random_int(0, 59), random_int(0, 59));

        if ($timestamp->greaterThan($now)) {
            return $now->copy()->subMinutes(random_int(1, 10));
        }

        return $timestamp;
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
     * @return array<string, bool>
     */
    private function tableColumns(string $table): array
    {
        return array_fill_keys(Schema::getColumnListing($table), true);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, bool> $columns
     * @return array<string, mixed>
     */
    private function filterColumns(array $row, array $columns): array
    {
        return array_intersect_key($row, $columns);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function insertChunked(string $table, array $rows, int $chunkSize = 500): void
    {
        foreach (array_chunk($rows, $chunkSize) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    private function nextPaymentReference(Carbon $now): string
    {
        $ref = sprintf('IPPAY%s%06d', $now->format('Ymd'), $this->paymentReferenceCounter);
        $this->paymentReferenceCounter++;

        return $ref;
    }

    private function nextTransactionNumber(Carbon $now): string
    {
        $value = sprintf('IPTXN%s%06d', $now->format('YmdHis'), $this->transactionCounter);
        $this->transactionCounter++;

        return $value;
    }
}
