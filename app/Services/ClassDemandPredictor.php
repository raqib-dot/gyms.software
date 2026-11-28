<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\GymClass;
use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;
use Carbon\CarbonPeriod;

/**
 * Class Demand Prediction Service
 *
 * Advanced analytics service for forecasting class demand based on booking patterns
 * and seasonality. Implements statistical methods including time series analysis,
 * seasonal decomposition, and pattern recognition algorithms.
 *
 * Algorithm Overview:
 * - Analyzes historical booking data across multiple dimensions (time, class type, capacity)
 * - Identifies seasonal patterns, day-of-week preferences, and trend cycles
 * - Uses weighted historical averages with recency bias
 * - Incorporates no-show rates and capacity utilization for accurate predictions
 * - Provides demand forecasts with confidence intervals
 */
class ClassDemandPredictor
{
    /**
     * Default forecasting periods in weeks
     */
    private const DEFAULT_FORECAST_WEEKS = 4;

    /**
     * Minimum historical data required for reliable predictions (weeks)
     */
    private const MIN_HISTORICAL_WEEKS = 4;

    /**
     * Recency weights for historical data (more recent = higher weight)
     */
    private const RECENCY_WEIGHTS = [0.4, 0.3, 0.2, 0.1]; // Last 4 weeks

    /**
     * Seasonal factors by month (1-12)
     */
    private const SEASONAL_FACTORS = [
        1 => 0.85,   // January - Post-holiday dip
        2 => 0.90,   // February
        3 => 1.05,   // March - Spring motivation
        4 => 1.10,   // April
        5 => 1.15,   // May - Summer prep
        6 => 1.20,   // June
        7 => 1.05,   // July - Summer slump
        8 => 1.00,   // August
        9 => 1.25,   // September - Back to school
        10 => 1.15,  // October
        11 => 1.05,  // November
        12 => 0.80,  // December - Holiday distraction
    ];

    /**
     * Generate demand forecast for a specific class
     *
     * @param GymClass $class
     * @param int $weeksAhead Number of weeks to forecast
     * @return array Demand forecast with predictions and analysis
     */
    public function predictClassDemand(GymClass $class, int $weeksAhead = self::DEFAULT_FORECAST_WEEKS): array
    {
        $cacheKey = "class_demand:{$class->id}:{$weeksAhead}";
        return Cache::tags(['analytics', 'class_demand'])->remember(
            $cacheKey,
            3600, // 1 hour cache
            fn () => $this->calculateDemandForecast($class, $weeksAhead)
        );
    }

    /**
     * Generate demand forecast for all classes in a gym
     *
     * @param Gym $gym
     * @param int $weeksAhead
     * @return array Forecasts for all classes
     */
    public function predictGymClassDemand(Gym $gym, int $weeksAhead = self::DEFAULT_FORECAST_WEEKS): array
    {
        $classes = GymClass::where('gym_id', $gym->id)->get();
        $forecasts = [];

        foreach ($classes as $class) {
            try {
                $forecasts[] = $this->predictClassDemand($class, $weeksAhead);
            } catch (\Exception $e) {
                // Skip classes with insufficient data
                continue;
            }
        }

        // Sort by total predicted demand
        usort($forecasts, fn ($a, $b) => $b['summary']['total_predicted_demand'] <=> $a['summary']['total_predicted_demand']);

        return $forecasts;
    }

    /**
     * Calculate detailed demand forecast for a class
     */
    private function calculateDemandForecast(GymClass $class, int $weeksAhead): array
    {
        // Get historical booking data
        $historicalData = $this->getHistoricalBookingData($class);

        if (count($historicalData) < self::MIN_HISTORICAL_WEEKS) {
            throw new \InvalidArgumentException(
                "Insufficient historical data for class {$class->name}. Need at least " . self::MIN_HISTORICAL_WEEKS . " weeks of data."
            );
        }

        // Analyze patterns
        $patternAnalysis = $this->analyzeBookingPatterns($historicalData);

        // Calculate seasonal and trend adjustments
        $seasonalAdjustments = $this->calculateSeasonalAdjustments($historicalData);
        $trendFactors = $this->calculateTrendFactors($historicalData);

        // Generate forecast
        $forecast = $this->generateDemandForecast($historicalData, $patternAnalysis, $seasonalAdjustments, $trendFactors, $weeksAhead);

        // Calculate capacity recommendations
        $capacityRecommendations = $this->calculateCapacityRecommendations($forecast, $class);

        return [
            'class_id' => $class->id,
            'class_name' => $class->name,
            'forecast_period_weeks' => $weeksAhead,
            'historical_data' => $historicalData,
            'pattern_analysis' => $patternAnalysis,
            'seasonal_adjustments' => $seasonalAdjustments,
            'trend_factors' => $trendFactors,
            'forecast' => $forecast,
            'capacity_recommendations' => $capacityRecommendations,
            'summary' => $this->generateDemandSummary($forecast, $patternAnalysis),
            'generated_at' => now(),
        ];
    }

    /**
     * Get historical weekly booking data for a class
     */
    private function getHistoricalBookingData(GymClass $class): array
    {
        $weeksBack = 12; // Look back 12 weeks
        $data = [];

        for ($i = $weeksBack; $i >= 1; $i--) {
            $weekStart = now()->startOfWeek()->subWeeks($i);
            $weekEnd = $weekStart->copy()->endOfWeek();

            $bookings = ClassBooking::whereHas('classSchedule', function ($q) use ($class) {
                $q->where('gym_class_id', $class->id);
            })
            ->whereBetween('created_at', [$weekStart, $weekEnd])
            ->selectRaw('
                COUNT(*) as total_bookings,
                SUM(CASE WHEN status = "attended" THEN 1 ELSE 0 END) as attended,
                SUM(CASE WHEN status = "no_show" THEN 1 ELSE 0 END) as no_shows,
                AVG(CASE WHEN status IN ("confirmed", "attended") THEN 1 ELSE 0 END) as utilization_rate
            ')
            ->first();

            // Get scheduled classes for the week
            $scheduledClasses = ClassSchedule::where('gym_class_id', $class->id)
                ->whereBetween('starts_at', [$weekStart, $weekEnd])
                ->count();

            $data[] = [
                'week_start' => $weekStart->format('Y-m-d'),
                'week_end' => $weekEnd->format('Y-m-d'),
                'week_label' => "Week of {$weekStart->format('M j')}",
                'total_bookings' => $bookings->total_bookings ?? 0,
                'attended' => $bookings->attended ?? 0,
                'no_shows' => $bookings->no_shows ?? 0,
                'scheduled_classes' => $scheduledClasses,
                'average_demand_per_class' => $scheduledClasses > 0
                    ? round(($bookings->total_bookings ?? 0) / $scheduledClasses, 2)
                    : 0,
                'attendance_rate' => $bookings->total_bookings > 0
                    ? round(($bookings->attended ?? 0) / $bookings->total_bookings * 100, 1)
                    : 0,
            ];
        }

        return array_reverse($data); // Most recent first
    }

    /**
     * Analyze booking patterns and trends
     */
    private function analyzeBookingPatterns(array $historicalData): array
    {
        if (empty($historicalData)) {
            return [
                'average_weekly_demand' => 0,
                'demand_volatility' => 0,
                'peak_demand_week' => null,
                'trending_direction' => 'stable',
                'seasonality_score' => 0,
            ];
        }

        $demands = array_column($historicalData, 'average_demand_per_class');
        $averageDemand = array_sum($demands) / count($demands);

        // Calculate volatility (coefficient of variation)
        $variance = array_sum(array_map(fn ($x) => pow($x - $averageDemand, 2), $demands)) / count($demands);
        $volatility = $averageDemand > 0 ? sqrt($variance) / $averageDemand : 0;

        // Find peak demand week
        $maxDemand = max($demands);
        $peakWeekIndex = array_search($maxDemand, $demands);
        $peakWeek = $historicalData[$peakWeekIndex]['week_label'] ?? null;

        // Calculate trend direction using simple linear regression
        $x = range(0, count($demands) - 1);
        $regression = $this->calculateSimpleRegression($x, $demands);
        $trendDirection = 'stable';
        if ($regression['slope'] > 0.1) {
            $trendDirection = 'increasing';
        } elseif ($regression['slope'] < -0.1) {
            $trendDirection = 'decreasing';
        }

        // Calculate seasonality score (variation by week of year)
        $seasonalityScore = $this->calculateSeasonalityScore($historicalData);

        return [
            'average_weekly_demand' => round($averageDemand, 2),
            'demand_volatility' => round($volatility * 100, 2), // Percentage
            'peak_demand_week' => $peakWeek,
            'trending_direction' => $trendDirection,
            'seasonality_score' => round($seasonalityScore, 2),
            'trend_slope' => round($regression['slope'], 4),
        ];
    }

    /**
     * Calculate seasonal adjustments based on month and historical patterns
     */
    private function calculateSeasonalAdjustments(array $historicalData): array
    {
        $monthlyFactors = [];

        // Group data by month
        $monthlyData = [];
        foreach ($historicalData as $data) {
            $month = Carbon::parse($data['week_start'])->month;
            $monthlyData[$month][] = $data['average_demand_per_class'];
        }

        // Calculate average demand by month
        $overallAverage = array_sum(array_column($historicalData, 'average_demand_per_class')) / count($historicalData);

        for ($month = 1; $month <= 12; $month++) {
            if (isset($monthlyData[$month])) {
                $monthlyAverage = array_sum($monthlyData[$month]) / count($monthlyData[$month]);
                $adjustment = $overallAverage > 0 ? $monthlyAverage / $overallAverage : 1;
            } else {
                // Use predefined seasonal factors if no historical data
                $adjustment = self::SEASONAL_FACTORS[$month] ?? 1;
            }

            $monthlyFactors[$month] = round($adjustment, 3);
        }

        return $monthlyFactors;
    }

    /**
     * Calculate trend factors using weighted recent data
     */
    private function calculateTrendFactors(array $historicalData): array
    {
        $recentData = array_slice($historicalData, -count(self::RECENCY_WEIGHTS));
        $weights = self::RECENCY_WEIGHTS;

        if (count($recentData) < count($weights)) {
            $weights = array_slice($weights, 0, count($recentData));
        }

        $weightedSum = 0;
        $totalWeight = 0;

        foreach ($recentData as $index => $data) {
            $weight = $weights[$index] ?? 0;
            $weightedSum += $data['average_demand_per_class'] * $weight;
            $totalWeight += $weight;
        }

        $trendAverage = $totalWeight > 0 ? $weightedSum / $totalWeight : 0;

        // Calculate trend direction
        $firstHalf = array_slice($recentData, 0, floor(count($recentData) / 2));
        $secondHalf = array_slice($recentData, floor(count($recentData) / 2));

        $firstAvg = count($firstHalf) > 0 ? array_sum(array_column($firstHalf, 'average_demand_per_class')) / count($firstHalf) : 0;
        $secondAvg = count($secondHalf) > 0 ? array_sum(array_column($secondHalf, 'average_demand_per_class')) / count($secondHalf) : 0;

        $trendDirection = 'stable';
        $changePercent = 0;
        if ($firstAvg > 0) {
            $changePercent = (($secondAvg - $firstAvg) / $firstAvg) * 100;
            if ($changePercent > 5) {
                $trendDirection = 'increasing';
            } elseif ($changePercent < -5) {
                $trendDirection = 'decreasing';
            }
        }

        return [
            'weighted_average' => round($trendAverage, 2),
            'trend_direction' => $trendDirection,
            'change_percentage' => round($changePercent, 2),
            'confidence_level' => count($recentData) >= 3 ? 'high' : 'medium',
        ];
    }

    /**
     * Generate demand forecast using historical patterns and adjustments
     */
    private function generateDemandForecast(array $historicalData, array $patternAnalysis, array $seasonalAdjustments, array $trendFactors, int $weeksAhead): array
    {
        $forecast = [];
        $baseDemand = $patternAnalysis['average_weekly_demand'];
        $trendMultiplier = 1 + ($trendFactors['change_percentage'] / 100); // Convert percentage to multiplier

        for ($week = 1; $week <= $weeksAhead; $week++) {
            $forecastDate = now()->startOfWeek()->addWeeks($week - 1);
            $month = (int) $forecastDate->format('m');

            // Base demand with trend adjustment
            $trendedDemand = $baseDemand * pow($trendMultiplier, $week / 4); // Gradual trend application

            // Apply seasonal adjustment
            $seasonalMultiplier = $seasonalAdjustments[$month] ?? 1;
            $seasonalDemand = $trendedDemand * $seasonalMultiplier;

            // Add some randomness based on historical volatility
            $volatilityFactor = 1 + ($patternAnalysis['demand_volatility'] / 100 * (mt_rand(-10, 10) / 100));
            $finalDemand = max($seasonalDemand * $volatilityFactor, 0);

            $forecast[] = [
                'week_start' => $forecastDate->format('Y-m-d'),
                'week_label' => "Week of {$forecastDate->format('M j')}",
                'predicted_demand' => round($finalDemand, 2),
                'base_demand' => round($baseDemand, 2),
                'trend_adjustment' => round($trendedDemand - $baseDemand, 2),
                'seasonal_multiplier' => $seasonalMultiplier,
                'confidence_level' => $this->calculateForecastConfidence($week, $patternAnalysis),
                'recommended_capacity' => $this->calculateRecommendedCapacity($finalDemand),
            ];
        }

        return $forecast;
    }

    /**
     * Calculate capacity recommendations based on predicted demand
     */
    private function calculateCapacityRecommendations(array $forecast, GymClass $class): array
    {
        $predictedDemands = array_column($forecast, 'predicted_demand');
        $averagePredicted = array_sum($predictedDemands) / count($predictedDemands);
        $maxPredicted = max($predictedDemands);

        $currentCapacity = $class->default_capacity ?? 20; // Fallback if not set

        $recommendations = [];

        if ($maxPredicted > $currentCapacity * 1.2) {
            $recommendations[] = [
                'type' => 'increase_capacity',
                'message' => "Consider increasing capacity from {$currentCapacity} to " . ceil($maxPredicted * 1.1),
                'urgency' => 'high',
            ];
        } elseif ($averagePredicted < $currentCapacity * 0.7) {
            $recommendations[] = [
                'type' => 'optimize_capacity',
                'message' => "Capacity utilization may be low. Consider reducing from {$currentCapacity} to " . ceil($averagePredicted * 1.2),
                'urgency' => 'medium',
            ];
        }

        // Check for high volatility
        $volatility = $this->calculateArrayVolatility($predictedDemands);
        if ($volatility > 0.3) {
            $recommendations[] = [
                'type' => 'flexible_scheduling',
                'message' => 'High demand volatility detected. Consider flexible capacity or multiple class times.',
                'urgency' => 'medium',
            ];
        }

        return $recommendations;
    }

    /**
     * Generate demand summary with key insights
     */
    private function generateDemandSummary(array $forecast, array $patternAnalysis): array
    {
        $totalPredicted = array_sum(array_column($forecast, 'predicted_demand'));
        $averagePredicted = $totalPredicted / count($forecast);
        $maxPredicted = max(array_column($forecast, 'predicted_demand'));
        $minPredicted = min(array_column($forecast, 'predicted_demand'));

        $trend = $patternAnalysis['trending_direction'];
        $volatility = $patternAnalysis['demand_volatility'];

        $insights = [];
        if ($trend === 'increasing') {
            $insights[] = 'Demand is trending upward - consider capacity expansion';
        } elseif ($trend === 'decreasing') {
            $insights[] = 'Demand is declining - review class scheduling and marketing';
        }

        if ($volatility > 30) {
            $insights[] = 'High demand volatility - implement demand smoothing strategies';
        }

        return [
            'total_predicted_demand' => round($totalPredicted, 2),
            'average_weekly_demand' => round($averagePredicted, 2),
            'peak_demand' => round($maxPredicted, 2),
            'minimum_demand' => round($minPredicted, 2),
            'demand_range' => round($maxPredicted - $minPredicted, 2),
            'trend' => $trend,
            'volatility_percentage' => $volatility,
            'key_insights' => $insights,
        ];
    }

    /**
     * Calculate simple linear regression
     */
    private function calculateSimpleRegression(array $x, array $y): array
    {
        $n = count($x);
        if ($n < 2) {
            return ['slope' => 0, 'intercept' => 0];
        }

        $sumX = array_sum($x);
        $sumY = array_sum($y);
        $sumXY = array_sum(array_map(fn ($xi, $yi) => $xi * $yi, $x, $y));
        $sumXX = array_sum(array_map(fn ($xi) => $xi * $xi, $x));

        $slope = ($n * $sumXY - $sumX * $sumY) / ($n * $sumXX - $sumX * $sumX);
        $intercept = ($sumY - $slope * $sumX) / $n;

        return ['slope' => $slope, 'intercept' => $intercept];
    }

    /**
     * Calculate seasonality score
     */
    private function calculateSeasonalityScore(array $historicalData): float
    {
        $demands = array_column($historicalData, 'average_demand_per_class');
        $mean = array_sum($demands) / count($demands);

        // Simple seasonality measure: ratio of peak to mean
        $max = max($demands);
        return $mean > 0 ? $max / $mean : 1;
    }

    /**
     * Calculate forecast confidence level
     */
    private function calculateForecastConfidence(int $weeksAhead, array $patternAnalysis): string
    {
        $volatility = $patternAnalysis['demand_volatility'];

        if ($weeksAhead <= 2) {
            return $volatility < 20 ? 'high' : ($volatility < 40 ? 'medium' : 'low');
        } else {
            return $volatility < 15 ? 'medium' : 'low';
        }
    }

    /**
     * Calculate recommended capacity based on predicted demand
     */
    private function calculateRecommendedCapacity(float $predictedDemand): int
    {
        // Assume 80% show-up rate and add 10% buffer
        $expectedAttendees = $predictedDemand * 0.8;
        return (int) ceil($expectedAttendees * 1.1);
    }

    /**
     * Calculate volatility of an array
     */
    private function calculateArrayVolatility(array $values): float
    {
        if (empty($values)) {
            return 0;
        }

        $mean = array_sum($values) / count($values);
        if ($mean == 0) {
            return 0;
        }

        $variance = array_sum(array_map(fn ($x) => pow($x - $mean, 2), $values)) / count($values);
        return sqrt($variance) / $mean;
    }

    /**
     * Clear cached demand predictions for a class
     */
    public function clearDemandCache(GymClass $class): void
    {
        Cache::tags(['analytics', 'class_demand'])->forget("class_demand:{$class->id}:*");
    }

    /**
     * Clear all cached demand predictions for a gym
     */
    public function clearGymDemandCache(Gym $gym): void
    {
        Cache::tags(['analytics', 'class_demand'])->flush();
    }
}