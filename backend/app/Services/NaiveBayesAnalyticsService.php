<?php

namespace App\Services;

class NaiveBayesAnalyticsService
{
    private const PRODUCTIVITY_MODEL = [
        'LOW' => [
            'prior' => 0.30,
            'label' => 'Low productivity',
            'color' => '#EF4444',
            'features' => [
                'volume_ratio' => ['mu' => 0.65, 'var' => 0.04],
                'momentum_pct' => ['mu' => -15.0, 'var' => 100.0],
                'load_ratio' => ['mu' => 0.70, 'var' => 0.06],
            ],
            'recommendation' => 'Production is likely to remain below its historical baseline. Review permit, demand, equipment, and access constraints.',
        ],
        'STABLE' => [
            'prior' => 0.45,
            'label' => 'Stable productivity',
            'color' => '#0F766E',
            'features' => [
                'volume_ratio' => ['mu' => 1.00, 'var' => 0.04],
                'momentum_pct' => ['mu' => 0.0, 'var' => 100.0],
                'load_ratio' => ['mu' => 1.00, 'var' => 0.06],
            ],
            'recommendation' => 'Production is likely to remain near its historical baseline under current operating conditions.',
        ],
        'HIGH' => [
            'prior' => 0.25,
            'label' => 'High productivity',
            'color' => '#2563EB',
            'features' => [
                'volume_ratio' => ['mu' => 1.35, 'var' => 0.06],
                'momentum_pct' => ['mu' => 15.0, 'var' => 144.0],
                'load_ratio' => ['mu' => 1.30, 'var' => 0.08],
            ],
            'recommendation' => 'Higher-than-baseline production is likely. Confirm extraction ceilings, hauling capacity, and environmental safeguards.',
        ],
    ];

    private const ENVIRONMENT_MODEL = [
        'GREEN' => [
            'prior' => 0.40,
            'label' => 'Low environmental risk',
            'color' => '#16A34A',
            'features' => [
                'river_setback_m' => ['mu' => 55.0, 'var' => 144.0],
                'water_turbidity_ntu' => ['mu' => 12.0, 'var' => 64.0],
                'air_quality_pm25' => ['mu' => 15.0, 'var' => 64.0],
                'noise_level_db' => ['mu' => 55.0, 'var' => 64.0],
                'excavation_depth_m' => ['mu' => 8.0, 'var' => 36.0],
                'flood_risk_score' => ['mu' => 0.0, 'var' => 0.25],
            ],
            'recommendation' => 'Observed conditions most closely match the low-risk class. Continue routine monitoring and rehabilitation.',
        ],
        'YELLOW' => [
            'prior' => 0.35,
            'label' => 'Moderate environmental risk',
            'color' => '#D97706',
            'features' => [
                'river_setback_m' => ['mu' => 35.0, 'var' => 100.0],
                'water_turbidity_ntu' => ['mu' => 35.0, 'var' => 144.0],
                'air_quality_pm25' => ['mu' => 35.0, 'var' => 144.0],
                'noise_level_db' => ['mu' => 75.0, 'var' => 100.0],
                'excavation_depth_m' => ['mu' => 20.0, 'var' => 64.0],
                'flood_risk_score' => ['mu' => 1.0, 'var' => 0.25],
            ],
            'recommendation' => 'Observed conditions most closely match the caution class. Increase inspection frequency and document corrective controls.',
        ],
        'RED' => [
            'prior' => 0.25,
            'label' => 'High environmental risk',
            'color' => '#DC2626',
            'features' => [
                'river_setback_m' => ['mu' => 15.0, 'var' => 100.0],
                'water_turbidity_ntu' => ['mu' => 75.0, 'var' => 400.0],
                'air_quality_pm25' => ['mu' => 75.0, 'var' => 400.0],
                'noise_level_db' => ['mu' => 100.0, 'var' => 144.0],
                'excavation_depth_m' => ['mu' => 38.0, 'var' => 144.0],
                'flood_risk_score' => ['mu' => 2.0, 'var' => 0.25],
            ],
            'recommendation' => 'Observed conditions most closely match the high-risk class. Suspend affected work and perform a formal compliance review.',
        ],
    ];

    public function analyzeProductivity(array $history, int $months = 3): array
    {
        $rows = array_values(array_filter(array_map(function ($row) {
            $volume = (float) ($row['total_volume'] ?? 0);
            if ($volume <= 0) {
                return null;
            }

            return ['volume' => $volume, 'count' => max(0, (int) ($row['count'] ?? 0))];
        }, $history)));

        if ($rows === []) {
            return $this->insufficient('productivity', 'At least one verified production period is required for Naive Bayes classification.');
        }

        $volumes = array_column($rows, 'volume');
        $counts = array_column($rows, 'count');
        $historicalAverage = array_sum($volumes) / count($volumes);
        $averageLoads = max(array_sum($counts) / max(count($counts), 1), 1.0);
        $recentRows = array_slice($rows, -min(3, count($rows)));
        $recentAverage = array_sum(array_column($recentRows, 'volume')) / count($recentRows);
        $recentLoads = array_sum(array_column($recentRows, 'count')) / count($recentRows);

        if (count($rows) >= 2) {
            $previousVolume = $rows[count($rows) - 2]['volume'];
            $latestVolume = $rows[count($rows) - 1]['volume'];
            $momentum = $previousVolume > 0 ? (($latestVolume - $previousVolume) / $previousVolume) * 100 : 0.0;
        } else {
            $momentum = 0.0;
        }
        $momentum = max(-40.0, min(40.0, $momentum));

        $features = [
            'volume_ratio' => $recentAverage / max($historicalAverage, 0.01),
            'momentum_pct' => $momentum,
            'load_ratio' => $recentLoads / $averageLoads,
        ];
        $classification = $this->classify($features, self::PRODUCTIVITY_MODEL);
        $forecastModel = $this->selectForecastModel($volumes);
        $forecastMethod = $forecastModel['method'];
        $validationError = $forecastModel['smape'];
        $uncertainty = max(0.05, min(0.40, $forecastModel['rmse_ratio']));
        $forecast = [];

        for ($index = 0; $index < $months; $index++) {
            $predicted = max(0, $this->forecastWith($forecastMethod, $volumes, $index + 1));
            $band = min(0.50, $uncertainty * sqrt(1 + ($index * 0.35)));
            $forecast[] = [
                'offset' => $index + 1,
                'predicted_volume' => round($predicted, 2),
                'lower_bound' => round($predicted * (1 - $band), 2),
                'upper_bound' => round($predicted * (1 + $band), 2),
            ];
        }

        return [
            'status' => 'ready',
            'classification' => $classification['class'],
            'classification_label' => $classification['label'],
            'color' => $classification['color'],
            'confidence' => $classification['confidence'],
            'probabilities' => $classification['probabilities'],
            'recommendation' => $classification['recommendation'],
            'average_monthly_volume' => round($historicalAverage, 2),
            'recent_average_volume' => round($recentAverage, 2),
            'observed_momentum_pct' => round($momentum, 2),
            'monthly_growth_rate_pct' => isset($forecast[0]) ? round((($forecast[0]['predicted_volume'] / max($recentAverage, 0.01)) - 1) * 100, 2) : 0,
            'projected_next_month_volume' => $forecast[0]['predicted_volume'] ?? 0,
            'quarterly_forecast_volume' => round(array_sum(array_column($forecast, 'predicted_volume')), 2),
            'forecast_series' => $forecast,
            'quota_depletion_forecast' => "Naive Bayes class: {$classification['label']} ({$classification['confidence']}% confidence).",
            'input_metrics' => array_map(fn ($value) => round($value, 4), $features),
            'model_info' => [
                'algorithm' => 'Gaussian Naive Bayes',
                'purpose' => 'Productivity classification with a backtested volume forecast',
                'classes' => ['LOW', 'STABLE', 'HIGH'],
                'training_basis' => 'Domain-calibrated priors with observed quarry production features',
                'periods_evaluated' => count($rows),
                'forecast_algorithm' => 'Walk-forward model selection',
                'forecast_method' => $forecastMethod,
                'validation_smape_pct' => round($validationError * 100, 2),
                'validation_periods' => $forecastModel['validation_periods'],
            ],
        ];
    }

    /**
     * Select the forecasting method that made the smallest error when each
     * historical month was treated as an unseen future month.
     *
     * @param  array<int, float|int>  $volumes
     * @return array{method: string, smape: float, rmse_ratio: float, validation_periods: int}
     */
    private function selectForecastModel(array $volumes): array
    {
        $methods = ['recent_average', 'last_value', 'linear_trend', 'damped_holt'];
        $validationStart = 3;

        if (count($volumes) >= 15) {
            $methods[] = 'seasonal_naive';
            $validationStart = 12;
        }

        $scores = [];
        foreach ($methods as $method) {
            $absolutePercentageErrors = [];
            $squaredPercentageErrors = [];

            for ($index = $validationStart; $index < count($volumes); $index++) {
                $training = array_slice($volumes, 0, $index);
                $actual = (float) $volumes[$index];
                $predicted = max(0, $this->forecastWith($method, $training, 1));
                $scale = max(($actual + abs($predicted)) / 2, 1.0);
                $percentageError = abs($actual - $predicted) / $scale;

                $absolutePercentageErrors[] = $percentageError;
                $squaredPercentageErrors[] = pow(($actual - $predicted) / max($actual, 1.0), 2);
            }

            $periods = count($absolutePercentageErrors);
            $scores[$method] = [
                'method' => $method,
                'smape' => $periods > 0 ? array_sum($absolutePercentageErrors) / $periods : 1.0,
                'rmse_ratio' => $periods > 0 ? sqrt(array_sum($squaredPercentageErrors) / $periods) : 0.20,
                'validation_periods' => $periods,
            ];
        }

        uasort($scores, function (array $left, array $right): int {
            $errorComparison = $left['smape'] <=> $right['smape'];

            return $errorComparison !== 0
                ? $errorComparison
                : $left['rmse_ratio'] <=> $right['rmse_ratio'];
        });

        return reset($scores);
    }

    /**
     * @param  array<int, float|int>  $history
     */
    private function forecastWith(string $method, array $history, int $horizon): float
    {
        $values = array_map('floatval', array_values($history));
        $count = count($values);
        if ($count === 0) {
            return 0.0;
        }

        if ($method === 'last_value') {
            return $values[$count - 1];
        }

        if ($method === 'seasonal_naive' && $count >= 12) {
            $seasonIndex = ($count - 12 + (($horizon - 1) % 12)) % $count;

            return $values[$seasonIndex];
        }

        if ($method === 'linear_trend') {
            $window = array_slice($values, -min(12, $count));
            $windowCount = count($window);
            $xMean = ($windowCount - 1) / 2;
            $yMean = array_sum($window) / $windowCount;
            $numerator = 0.0;
            $denominator = 0.0;

            foreach ($window as $index => $value) {
                $numerator += ($index - $xMean) * ($value - $yMean);
                $denominator += pow($index - $xMean, 2);
            }

            $slope = $denominator > 0 ? $numerator / $denominator : 0.0;
            $recentMean = array_sum(array_slice($values, -min(6, $count))) / min(6, $count);
            $prediction = $window[$windowCount - 1] + ($slope * (1 - pow(0.80, $horizon)) / 0.20);

            return max($recentMean * 0.50, min($recentMean * 1.50, $prediction));
        }

        if ($method === 'damped_holt') {
            if ($count === 1) {
                return $values[0];
            }

            $alpha = 0.40;
            $beta = 0.20;
            $damping = 0.80;
            $level = $values[0];
            $trend = $values[1] - $values[0];

            for ($index = 1; $index < $count; $index++) {
                $previousLevel = $level;
                $level = ($alpha * $values[$index]) + ((1 - $alpha) * ($level + ($damping * $trend)));
                $trend = ($beta * ($level - $previousLevel)) + ((1 - $beta) * $damping * $trend);
            }

            $prediction = $level + ($trend * $damping * (1 - pow($damping, $horizon)) / (1 - $damping));
            $recentMean = array_sum(array_slice($values, -min(6, $count))) / min(6, $count);

            return max($recentMean * 0.50, min($recentMean * 1.50, $prediction));
        }

        $window = array_slice($values, -min(6, $count));

        return array_sum($window) / count($window);
    }

    public function analyzeEnvironment(array $records): array
    {
        $featureColumns = [
            'river_setback_m', 'water_turbidity_ntu', 'air_quality_pm25', 'noise_level_db', 'excavation_depth_m',
        ];
        $features = [];

        foreach ($featureColumns as $column) {
            $values = array_values(array_filter(array_map(
                fn ($record) => isset($record[$column]) && $record[$column] !== null ? (float) $record[$column] : null,
                $records
            ), fn ($value) => $value !== null));
            if ($values !== []) {
                $features[$column] = array_sum($values) / count($values);
            }
        }

        $riskScores = ['low' => 0.0, 'moderate' => 1.0, 'high' => 2.0];
        $floodValues = array_values(array_filter(array_map(
            fn ($record) => isset($riskScores[$record['flood_risk'] ?? '']) ? $riskScores[$record['flood_risk']] : null,
            $records
        ), fn ($value) => $value !== null));
        if ($floodValues !== []) {
            $features['flood_risk_score'] = array_sum($floodValues) / count($floodValues);
        }

        if ($features === []) {
            return $this->insufficient('environment', 'Field measurements are required for Naive Bayes environmental classification.');
        }

        $classification = $this->classify($features, self::ENVIRONMENT_MODEL);

        return [
            'status' => 'ready',
            'grade' => $classification['class'],
            'grade_label' => $classification['label'],
            'color' => $classification['color'],
            'confidence' => $classification['confidence'],
            'probabilities' => $classification['probabilities'],
            'recommendation' => $classification['recommendation'],
            'input_metrics' => array_map(fn ($value) => round($value, 2), $features),
            'model_info' => [
                'algorithm' => 'Gaussian Naive Bayes',
                'purpose' => 'Environmental risk classification',
                'classes' => ['GREEN', 'YELLOW', 'RED'],
                'training_basis' => 'Domain-calibrated priors with recorded field measurements',
                'records_evaluated' => count($records),
            ],
        ];
    }

    private function classify(array $features, array $model): array
    {
        $logLikelihoods = [];
        foreach ($model as $class => $config) {
            $logLikelihood = log($config['prior']);
            foreach ($features as $feature => $value) {
                if (! isset($config['features'][$feature])) {
                    continue;
                }
                $params = $config['features'][$feature];
                $logLikelihood += log(max($this->gaussianPdf((float) $value, $params['mu'], $params['var']), 1e-12));
            }
            $logLikelihoods[$class] = $logLikelihood;
        }

        $maxLog = max($logLikelihoods);
        $weights = array_map(fn ($value) => exp($value - $maxLog), $logLikelihoods);
        $total = array_sum($weights);
        $probabilities = [];
        $winner = array_key_first($weights);
        $winningProbability = -1.0;

        foreach ($weights as $class => $weight) {
            $probability = $total > 0 ? $weight / $total : 1 / count($weights);
            $probabilities[strtolower($class)] = round($probability, 4);
            if ($probability > $winningProbability) {
                $winningProbability = $probability;
                $winner = $class;
            }
        }

        return [
            'class' => $winner,
            'label' => $model[$winner]['label'],
            'color' => $model[$winner]['color'],
            'confidence' => round($winningProbability * 100, 1),
            'probabilities' => $probabilities,
            'recommendation' => $model[$winner]['recommendation'],
        ];
    }

    private function gaussianPdf(float $value, float $mean, float $variance): float
    {
        $variance = max($variance, 1e-6);

        return (1 / sqrt(2 * M_PI * $variance)) * exp(-pow($value - $mean, 2) / (2 * $variance));
    }

    private function insufficient(string $purpose, string $message): array
    {
        return [
            'status' => 'insufficient_data',
            'message' => $message,
            'confidence' => 0,
            'probabilities' => [],
            'forecast_series' => [],
            'projected_next_month_volume' => 0,
            'quarterly_forecast_volume' => 0,
            'average_monthly_volume' => 0,
            'model_info' => [
                'algorithm' => 'Gaussian Naive Bayes',
                'purpose' => $purpose,
            ],
        ];
    }
}
