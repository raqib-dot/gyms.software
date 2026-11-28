<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\CheckIn;
use App\Models\Payment;
use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;

/**
 * Churn Prediction Service
 *
 * Advanced analytics service for predicting member churn risk using statistical methods
 * and historical data analysis. Implements machine learning-style algorithms to identify
 * members at risk of cancelling their memberships.
 *
 * Algorithm Overview:
 * - Calculates churn risk score (0-100) based on multiple weighted factors
 * - Uses historical attendance patterns, payment behavior, and membership lifecycle data
 * - Applies statistical thresholds to categorize risk levels
 */
class ChurnPredictionService
{
    /**
     * Risk factor weights for churn prediction algorithm
     */
    private const RISK_WEIGHTS = [
        'attendance_frequency' => 0.25,
        'days_since_last_checkin' => 0.20,
        'membership_age' => 0.15,
        'payment_failures' => 0.15,
        'dormant_status' => 0.10,
        'plan_changes' => 0.10,
        'cancellation_history' => 0.05,
    ];

    /**
     * Thresholds for risk categorization
     */
    private const RISK_THRESHOLDS = [
        'low' => 30,
        'medium' => 60,
        'high' => 80,
    ];

    /**
     * Calculate churn risk for a specific member
     *
     * @param int $membershipId
     * @return array Risk analysis with score, level, and factors
     * @throws \InvalidArgumentException
     */
    public function calculateChurnRisk(int $membershipId): array
    {
        $membership = Membership::with(['user', 'payments', 'checkIns'])->find($membershipId);

        if (!$membership) {
            throw new \InvalidArgumentException("Membership not found: {$membershipId}");
        }

        $cacheKey = "churn_risk:{$membershipId}";
        return Cache::tags(['analytics', 'churn_prediction'])->remember(
            $cacheKey,
            3600, // 1 hour cache
            fn () => $this->calculateRiskFactors($membership)
        );
    }

    /**
     * Get churn risk analysis for all active members in a gym
     *
     * @param Gym $gym
     * @param int $limit Maximum number of high-risk members to return
     * @return array Risk analysis for members
     */
    public function getHighRiskMembers(Gym $gym, int $limit = 50): array
    {
        $memberships = Membership::where('gym_id', $gym->id)
            ->where('status', 'active')
            ->whereNull('cancelled_at')
            ->with(['user', 'payments', 'checkIns'])
            ->get();

        $risks = [];
        foreach ($memberships as $membership) {
            try {
                $risk = $this->calculateRiskFactors($membership);
                if ($risk['level'] === 'high') {
                    $risks[] = $risk;
                }
            } catch (\Exception $e) {
                // Skip invalid memberships
                continue;
            }
        }

        // Sort by risk score descending
        usort($risks, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_slice($risks, 0, $limit);
    }

    /**
     * Calculate detailed risk factors for a membership
     *
     * @param Membership $membership
     * @return array
     */
    private function calculateRiskFactors(Membership $membership): array
    {
        $factors = [
            'attendance_frequency' => $this->calculateAttendanceFrequencyRisk($membership),
            'days_since_last_checkin' => $this->calculateRecencyRisk($membership),
            'membership_age' => $this->calculateMembershipAgeRisk($membership),
            'payment_failures' => $this->calculatePaymentFailureRisk($membership),
            'dormant_status' => $this->calculateDormantRisk($membership),
            'plan_changes' => $this->calculatePlanChangeRisk($membership),
            'cancellation_history' => $this->calculateCancellationHistoryRisk($membership),
        ];

        $score = $this->calculateWeightedScore($factors);
        $level = $this->categorizeRiskLevel($score);

        return [
            'membership_id' => $membership->id,
            'user_id' => $membership->user_id,
            'user_name' => $membership->user->name ?? 'Unknown',
            'score' => round($score, 2),
            'level' => $level,
            'factors' => $factors,
            'recommendations' => $this->generateRecommendations($factors, $level),
            'calculated_at' => now(),
        ];
    }

    /**
     * Calculate attendance frequency risk (0-100)
     * Lower attendance frequency = higher risk
     */
    private function calculateAttendanceFrequencyRisk(Membership $membership): float
    {
        $totalDays = $membership->start_date->diffInDays(now());
        if ($totalDays < 7) {
            return 20; // New members get benefit of doubt
        }

        $checkInCount = $membership->checkIns()->count();
        $expectedWeeklyCheckins = 3; // Assume 3 visits per week as healthy
        $expectedTotalCheckins = ($totalDays / 7) * $expectedWeeklyCheckins;

        if ($expectedTotalCheckins <= 0) {
            return 50;
        }

        $attendanceRate = min($checkInCount / $expectedTotalCheckins, 1.0);
        return (1 - $attendanceRate) * 100;
    }

    /**
     * Calculate recency risk based on days since last check-in (0-100)
     * More days since last check-in = higher risk
     */
    private function calculateRecencyRisk(Membership $membership): float
    {
        $lastCheckIn = $membership->last_check_in_at ?? $membership->start_date;
        $daysSinceLastCheckin = $lastCheckIn->diffInDays(now());

        // Risk increases exponentially with time
        if ($daysSinceLastCheckin <= 7) {
            return 10;
        } elseif ($daysSinceLastCheckin <= 14) {
            return 30;
        } elseif ($daysSinceLastCheckin <= 30) {
            return 60;
        } elseif ($daysSinceLastCheckin <= 60) {
            return 80;
        } else {
            return 95;
        }
    }

    /**
     * Calculate membership age risk (0-100)
     * Very new or very old memberships have higher risk
     */
    private function calculateMembershipAgeRisk(Membership $membership): float
    {
        $ageInMonths = $membership->start_date->diffInMonths(now());

        if ($ageInMonths < 1) {
            return 40; // New members still finding their rhythm
        } elseif ($ageInMonths < 3) {
            return 20; // Settling in
        } elseif ($ageInMonths < 12) {
            return 10; // Peak engagement period
        } elseif ($ageInMonths < 24) {
            return 30; // Starting to lose novelty
        } else {
            return 70; // Long-term members may be disengaging
        }
    }

    /**
     * Calculate payment failure risk (0-100)
     * More failed payments = higher risk
     */
    private function calculatePaymentFailureRisk(Membership $membership): float
    {
        $totalPayments = $membership->payments()->count();
        if ($totalPayments === 0) {
            return 0;
        }

        $failedPayments = $membership->payments()->where('status', 'failed')->count();
        $failureRate = $failedPayments / $totalPayments;

        return min($failureRate * 100, 100);
    }

    /**
     * Calculate dormant status risk (0-100)
     * Dormant members have very high risk
     */
    private function calculateDormantRisk(Membership $membership): float
    {
        return $membership->dormant_at ? 100 : 0;
    }

    /**
     * Calculate plan change risk (0-100)
     * Recent plan changes may indicate dissatisfaction
     */
    private function calculatePlanChangeRisk(Membership $membership): float
    {
        if (!$membership->plan_changed_at) {
            return 0;
        }

        $monthsSinceChange = $membership->plan_changed_at->diffInMonths(now());

        if ($monthsSinceChange <= 1) {
            return 60; // Very recent change
        } elseif ($monthsSinceChange <= 3) {
            return 30; // Recent change
        } else {
            return 10; // Older change
        }
    }

    /**
     * Calculate cancellation history risk (0-100)
     * Previous cancellations indicate higher risk
     */
    private function calculateCancellationHistoryRisk(Membership $membership): float
    {
        // Check if user has cancelled memberships before
        $previousCancellations = Membership::where('user_id', $membership->user_id)
            ->where('id', '!=', $membership->id)
            ->whereNotNull('cancelled_at')
            ->count();

        return min($previousCancellations * 20, 100);
    }

    /**
     * Calculate weighted risk score
     */
    private function calculateWeightedScore(array $factors): float
    {
        $score = 0;
        foreach ($factors as $factor => $value) {
            $weight = self::RISK_WEIGHTS[$factor] ?? 0;
            $score += $value * $weight;
        }
        return $score;
    }

    /**
     * Categorize risk level based on score
     */
    private function categorizeRiskLevel(float $score): string
    {
        if ($score >= self::RISK_THRESHOLDS['high']) {
            return 'high';
        } elseif ($score >= self::RISK_THRESHOLDS['medium']) {
            return 'medium';
        } else {
            return 'low';
        }
    }

    /**
     * Generate recommendations based on risk factors and level
     */
    private function generateRecommendations(array $factors, string $level): array
    {
        $recommendations = [];

        if ($level === 'high') {
            $recommendations[] = 'Immediate intervention required - contact member within 24 hours';
        } elseif ($level === 'medium') {
            $recommendations[] = 'Monitor closely and consider outreach within 1 week';
        }

        if ($factors['attendance_frequency'] > 70) {
            $recommendations[] = 'Low attendance detected - suggest personalized fitness plan';
        }

        if ($factors['days_since_last_checkin'] > 80) {
            $recommendations[] = 'Long time since last visit - send re-engagement email';
        }

        if ($factors['payment_failures'] > 50) {
            $recommendations[] = 'Payment issues detected - review billing information';
        }

        if ($factors['dormant_status'] > 0) {
            $recommendations[] = 'Member marked as dormant - immediate reactivation campaign needed';
        }

        return $recommendations;
    }

    /**
     * Clear cached risk calculations for a membership
     */
    public function clearRiskCache(int $membershipId): void
    {
        Cache::tags(['analytics', 'churn_prediction'])->forget("churn_risk:{$membershipId}");
    }

    /**
     * Clear all cached risk calculations for a gym
     */
    public function clearGymRiskCache(Gym $gym): void
    {
        Cache::tags(['analytics', 'churn_prediction'])->flush();
    }
}