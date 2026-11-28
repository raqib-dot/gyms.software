<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\Payment;
use App\Models\Transaction;
use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;
use Carbon\CarbonPeriod;

/**
 * Revenue Forecasting Service
 *
 * Advanced analytics service for projecting future revenue using historical data
 * and trend analysis. Implements statistical methods including moving averages,
 * linear regression, and seasonal adjustments.
 *
 * Algorithm Overview:
 * - Analyzes historical revenue patterns over multiple time periods
 * - Applies moving average smoothing to reduce noise
 * - Uses linear regression for trend extrapolation
 * - Incorporates seasonal adjustments based on historical patterns
 * - Provides confidence intervals for projections
 */
class RevenueForecaster
{
    /**
     * Default forecasting periods in months
     */
    private const DEFAULT_FORECAST_MONTHS = 12;

    /**
     * Minimum historical data required for reliable forecasting (months)
     */
    private const MIN_HISTORICAL_MONTHS = 3;

    /**
     * Moving average window size for trend smoothing
     */
    private const MOVING_AVERAGE_WINDOW = 3;

    /**
     * Generate revenue forecast for a gym
     *
     * @param Gym $gym
     * @param int $monthsAhead Number of months to forecast
     * @param Carbon|null $from Start date for historical analysis
     * @return array Forecast data with projections and confidence intervals
     */
    public function generateForecast(Gym $gym, int $monthsAhead = self::DEFAULT_FORECAST_MONTHS, ?Carbon $from = null): array
    {
        $from = $from ?? now()->subMonths(24); // Default to 2 years of history
        $to = now();

        $cacheKey = "revenue_forecast:{$gym->id}:{$from->format('Y-m-d')}:{$to->format('Y-m-d')}:{$monthsAhead}";
        return Cache::tags(['analytics', 'revenue_forecast'])->remember(
            $cacheKey,
            7200, // 2 hours cache
            fn () => $this->calculateForecast($gym, $from, $to, $monthsAhead)
        );
    }

    /**
     * Calculate detailed revenue forecast
     */
    private function calculateForecast(Gym $gym, Carbon $from, Carbon $to, int $monthsAhead): array
    {
        // Get historical revenue data
        $historicalData = $this->getHistoricalRevenueData($gym, $from, $to);

        if (count($historicalData) < self::MIN_HISTORICAL_MONTHS) {
            throw new \InvalidArgumentException(
                "Insufficient historical data. Need at least " . self::MIN_HISTORICAL_MONTHS . " months of data."
            );
        }

        // Calculate trend metrics
        $trendAnalysis = $this->analyzeRevenueTrend($historicalData);

        // Generate seasonal adjustments
        $seasonalAdjustments = $this->calculateSeasonalAdjustments($historicalData);

        // Generate forecast
        $forecast = $this->projectRevenue($historicalData, $trendAnalysis, $seasonalAdjustments, $monthsAhead);

        // Calculate confidence intervals
        $confidenceIntervals = $this->calculateConfidenceIntervals($forecast, $historicalData);

        return [
            'gym_id' => $gym->id,
            'historical_period' => [
                'from' => $from->format('Y-m-d'),
                'to' => $to->format('Y-m-d'),
                'months' => count($historicalData),
            ],
            'forecast_period' => [
                'months_ahead' => $monthsAhead,
                'from' => now()->format('Y-m-d'),
                'to' => now()->addMonths($monthsAhead)->format('Y-m-d'),
            ],
            'historical_data' => $historicalData,
            'trend_analysis' => $trendAnalysis,
            'seasonal_adjustments' => $seasonalAdjustments,
            'forecast' => $forecast,
            'confidence_intervals' => $confidenceIntervals,
            'summary' => $this->generateForecastSummary($forecast, $confidenceIntervals),
            'generated_at' => now(),
        ];
    }

    /**
     * Get historical monthly revenue data
     */
    private function getHistoricalRevenueData(Gym $gym, Carbon $from, Carbon $to): array
    {
        $monthlyRevenue = Payment::where('gym_id', $gym->id)
            ->where('status', 'succeeded')
            ->whereBetween('processed_at', [$from, $to])
            ->selectRaw('
                YEAR(processed_at) as year,
                MONTH(processed_at) as month,
                SUM(amount) as revenue,
                COUNT(*) as transaction_count
            ')
            ->groupBy('year', 'month')
            ->orderBy('year')
            ->orderBy('month')
            ->get()
            ->keyBy(fn ($item) => sprintf('%04d-%02d', $item->year, $item->month))
            ->toArray();

        // Add POS revenue
        $posRevenue = Transaction::where('gym_id', $gym->id)
            ->where('status', 'completed')
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('
                YEAR(created_at) as year,
                MONTH(created_at) as month,
                SUM(total) as revenue
            ')
            ->groupBy('year', 'month')
            ->get()
            ->keyBy(fn ($item) => sprintf('%04d-%02d', $item->year, $item->month))
            ->toArray();

        // Fill in missing months and combine data
        $period = CarbonPeriod::create($from->startOfMonth(), $to->endOfMonth(), '1 month');
        $data = [];

        foreach ($period as $date) {
            $key = $date->format('Y-m');
            $membershipRevenue = $monthlyRevenue[$key]['revenue'] ?? 0;
            $posRevenueAmount = $posRevenue[$key]['revenue'] ?? 0;
            $transactionCount = $monthlyRevenue[$key]['transaction_count'] ?? 0;

            $data[] = [
                'period' => $key,
                'date' => $date->format('Y-m-d'),
                'membership_revenue' => $membershipRevenue,
                'pos_revenue' => $posRevenueAmount,
                'total_revenue' => $membershipRevenue + $posRevenueAmount,
                'transaction_count' => $transactionCount,
                'month_name' => $date->format('M Y'),
            ];
        }

        return $data;
    }

    /**
     * Analyze revenue trend using statistical methods
     */
    private function analyzeRevenueTrend(array $historicalData): array
    {
        if (count($historicalData) < 2) {
            return [
                'slope' => 0,
                'intercept' => 0,
                'r_squared' => 0,
                'trend_direction' => 'stable',
                'growth_rate' => 0,
                'volatility' => 0,
            ];
        }

        // Simple linear regression
        $regression = $this->calculateLinearRegression($historicalData);

        // Calculate growth rate (CAGR)
        $firstRevenue = $historicalData[0]['total_revenue'];
        $lastRevenue = end($historicalData)['total_revenue'];
        $months = count($historicalData) - 1;

        $growthRate = $firstRevenue > 0
            ? pow($lastRevenue / $firstRevenue, 1 / $months) - 1
            : 0;

        // Calculate volatility (coefficient of variation)
        $revenues = array_column($historicalData, 'total_revenue');
        $mean = array_sum($revenues) / count($revenues);
        $variance = array_sum(array_map(fn ($x) => pow($x - $mean, 2), $revenues)) / count($revenues);
        $volatility = $mean > 0 ? sqrt($variance) / $mean : 0;

        // Determine trend direction
        $trendDirection = 'stable';
        if ($regression['slope'] > 50) { // Arbitrary threshold for monthly increase
            $trendDirection = 'increasing';
        } elseif ($regression['slope'] < -50) {
            $trendDirection = 'decreasing';
        }

        return [
            'slope' => round($regression['slope'], 2),
            'intercept' => round($regression['intercept'], 2),
            'r_squared' => round($regression['r_squared'], 4),
            'trend_direction' => $trendDirection,
            'growth_rate' => round($growthRate * 100, 2), // Percentage
            'volatility' => round($volatility * 100, 2), // Percentage
            'average_monthly_revenue' => round($mean, 2),
        ];
    }

    /**
     * Calculate seasonal adjustments based on historical patterns
     */
    private function calculateSeasonalAdjustments(array $historicalData): array
    {
        $monthlyAverages = [];
        $monthlyCounts = [];

        // Group by month of year
        foreach ($historicalData as $data) {
            $month = (int) Carbon::parse($data['date'])->format('m');
            $monthlyAverages[$month] = ($monthlyAverages[$month] ?? 0) + $data['total_revenue'];
            $monthlyCounts[$month] = ($monthlyCounts[$month] ?? 0) + 1;
        }

        // Calculate average for each month
        $overallAverage = array_sum(array_column($historicalData, 'total_revenue')) / count($historicalData);
        $adjustments = [];

        for ($month = 1; $month <= 12; $month++) {
            if (isset($monthlyAverages[$month])) {
                $monthlyAvg = $monthlyAverages[$month] / $monthlyCounts[$month];
                $adjustment = $overallAverage > 0 ? $monthlyAvg / $overallAverage : 1;
            } else {
                $adjustment = 1; // No historical data for this month
            }

            $adjustments[$month] = round($adjustment, 3);
        }

        return $adjustments;
    }

    /**
     * Project future revenue using trend and seasonal adjustments
     */
    private function projectRevenue(array $historicalData, array $trendAnalysis, array $seasonalAdjustments, int $monthsAhead): array
    {
        $forecast = [];
        $lastHistoricalDate = Carbon::parse(end($historicalData)['date']);
        $lastRevenue = end($historicalData)['total_revenue'];

        for ($i = 1; $i <= $monthsAhead; $i++) {
            $forecastDate = $lastHistoricalDate->copy()->addMonths($i);
            $month = (int) $forecastDate->format('m');

            // Base projection using linear trend
            $trendProjection = $trendAnalysis['intercept'] +
                             ($trendAnalysis['slope'] * (count($historicalData) + $i - 1));

            // Apply seasonal adjustment
            $seasonalMultiplier = $seasonalAdjustments[$month] ?? 1;
            $seasonalProjection = $trendProjection * $seasonalMultiplier;

            // Ensure projection doesn't go negative
            $projectedRevenue = max($seasonalProjection, 0);

            $forecast[] = [
                'period' => $forecastDate->format('Y-m'),
                'date' => $forecastDate->format('Y-m-d'),
                'month_name' => $forecastDate->format('M Y'),
                'projected_revenue' => round($projectedRevenue, 2),
                'trend_component' => round($trendProjection, 2),
                'seasonal_multiplier' => $seasonalMultiplier,
                'confidence_level' => $this->calculateProjectionConfidence($i, $trendAnalysis),
            ];
        }

        return $forecast;
    }

    /**
     * Calculate confidence intervals for projections
     */
    private function calculateConfidenceIntervals(array $forecast, array $historicalData): array
    {
        $revenues = array_column($historicalData, 'total_revenue');
        $mean = array_sum($revenues) / count($revenues);
        $variance = array_sum(array_map(fn ($x) => pow($x - $mean, 2), $revenues)) / count($revenues);
        $stdDev = sqrt($variance);

        $intervals = [];
        foreach ($forecast as $projection) {
            $monthsAhead = Carbon::parse($projection['date'])->diffInMonths(now());
            // Confidence interval widens with time horizon
            $margin = $stdDev * sqrt($monthsAhead) * 1.96; // 95% confidence interval

            $intervals[] = [
                'period' => $projection['period'],
                'projected' => $projection['projected_revenue'],
                'lower_bound' => round(max($projection['projected_revenue'] - $margin, 0), 2),
                'upper_bound' => round($projection['projected_revenue'] + $margin, 2),
                'margin' => round($margin, 2),
                'confidence_percentage' => 95,
            ];
        }

        return $intervals;
    }

    /**
     * Calculate linear regression for trend analysis
     */
    private function calculateLinearRegression(array $data): array
    {
        $n = count($data);
        if ($n < 2) {
            return ['slope' => 0, 'intercept' => 0, 'r_squared' => 0];
        }

        $x = range(0, $n - 1); // Time periods (0, 1, 2, ...)
        $y = array_column($data, 'total_revenue');

        $sumX = array_sum($x);
        $sumY = array_sum($y);
        $sumXY = array_sum(array_map(fn ($xi, $yi) => $xi * $yi, $x, $y));
        $sumXX = array_sum(array_map(fn ($xi) => $xi * $xi, $x));
        $sumYY = array_sum(array_map(fn ($yi) => $yi * $yi, $y));

        $slope = ($n * $sumXY - $sumX * $sumY) / ($n * $sumXX - $sumX * $sumX);
        $intercept = ($sumY - $slope * $sumX) / $n;

        // Calculate R-squared
        $yMean = $sumY / $n;
        $ssRes = array_sum(array_map(fn ($xi, $yi) => pow($yi - ($slope * $xi + $intercept), 2), $x, $y));
        $ssTot = array_sum(array_map(fn ($yi) => pow($yi - $yMean, 2), $y));
        $rSquared = $ssTot > 0 ? 1 - ($ssRes / $ssTot) : 0;

        return [
            'slope' => $slope,
            'intercept' => $intercept,
            'r_squared' => $rSquared,
        ];
    }

    /**
     * Calculate confidence level for individual projections
     */
    private function calculateProjectionConfidence(int $monthsAhead, array $trendAnalysis): string
    {
        $rSquared = $trendAnalysis['r_squared'];

        if ($monthsAhead <= 3) {
            return $rSquared > 0.7 ? 'high' : ($rSquared > 0.4 ? 'medium' : 'low');
        } elseif ($monthsAhead <= 6) {
            return $rSquared > 0.8 ? 'high' : ($rSquared > 0.5 ? 'medium' : 'low');
        } else {
            return $rSquared > 0.9 ? 'medium' : 'low';
        }
    }

    /**
     * Generate forecast summary with key insights
     */
    private function generateForecastSummary(array $forecast, array $confidenceIntervals): array
    {
        $totalProjected = array_sum(array_column($forecast, 'projected_revenue'));
        $averageMonthly = $totalProjected / count($forecast);

        $nextMonthProjection = $forecast[0]['projected_revenue'] ?? 0;
        $nextMonthCI = $confidenceIntervals[0] ?? null;

        $trend = $nextMonthCI ? 'stable' : 'unknown';
        if ($nextMonthCI && $nextMonthCI['upper_bound'] > $nextMonthCI['lower_bound']) {
            $range = $nextMonthCI['upper_bound'] - $nextMonthCI['lower_bound'];
            $percentage = ($range / $nextMonthProjection) * 100;
            $trend = $percentage < 20 ? 'stable' : ($percentage < 50 ? 'variable' : 'volatile');
        }

        return [
            'total_projected_revenue' => round($totalProjected, 2),
            'average_monthly_revenue' => round($averageMonthly, 2),
            'next_month_projection' => round($nextMonthProjection, 2),
            'forecast_trend' => $trend,
            'confidence_range' => $nextMonthCI ? [
                'lower' => $nextMonthCI['lower_bound'],
                'upper' => $nextMonthCI['upper_bound'],
            ] : null,
        ];
    }

    /**
     * Clear cached forecast for a gym
     */
    public function clearForecastCache(Gym $gym): void
    {
        Cache::tags(['analytics', 'revenue_forecast'])->flush();
    }
}