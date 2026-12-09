<?php

namespace Tests\Unit;

use App\Services\NaiveBayesAnalyticsService;
use PHPUnit\Framework\TestCase;

class NaiveBayesAnalyticsServiceTest extends TestCase
{
    public function test_productivity_forecast_uses_gaussian_naive_bayes(): void
    {
        $result = (new NaiveBayesAnalyticsService)->analyzeProductivity([
            ['total_volume' => 90, 'count' => 9],
            ['total_volume' => 100, 'count' => 10],
            ['total_volume' => 115, 'count' => 12],
            ['total_volume' => 130, 'count' => 14],
        ]);

        $this->assertSame('ready', $result['status']);
        $this->assertSame('Gaussian Naive Bayes', $result['model_info']['algorithm']);
        $this->assertSame('Walk-forward model selection', $result['model_info']['forecast_algorithm']);
        $this->assertGreaterThan(0, $result['model_info']['validation_periods']);
        $this->assertCount(3, $result['forecast_series']);
        $this->assertEqualsWithDelta(1.0, array_sum($result['probabilities']), 0.001);
    }

    public function test_forecast_selects_the_pattern_with_the_best_historical_accuracy(): void
    {
        $history = [];
        for ($year = 0; $year < 2; $year++) {
            foreach ([100, 130, 160, 190, 220, 250, 280, 310, 280, 220, 160, 120] as $volume) {
                $history[] = ['total_volume' => $volume, 'count' => 10];
            }
        }

        $result = (new NaiveBayesAnalyticsService)->analyzeProductivity($history);

        $this->assertSame('seasonal_naive', $result['model_info']['forecast_method']);
        $this->assertSame(100.0, $result['forecast_series'][0]['predicted_volume']);
        $this->assertSame(130.0, $result['forecast_series'][1]['predicted_volume']);
        $this->assertSame(160.0, $result['forecast_series'][2]['predicted_volume']);
        $this->assertSame(0.0, $result['model_info']['validation_smape_pct']);
    }

    public function test_forecast_intervals_reflect_observed_error_and_widen_over_time(): void
    {
        $result = (new NaiveBayesAnalyticsService)->analyzeProductivity([
            ['total_volume' => 100, 'count' => 10],
            ['total_volume' => 140, 'count' => 12],
            ['total_volume' => 90, 'count' => 9],
            ['total_volume' => 155, 'count' => 13],
            ['total_volume' => 110, 'count' => 10],
            ['total_volume' => 170, 'count' => 14],
        ]);

        $first = $result['forecast_series'][0];
        $third = $result['forecast_series'][2];

        $this->assertGreaterThan($first['predicted_volume'], $first['upper_bound']);
        $this->assertLessThan($first['predicted_volume'], $first['lower_bound']);
        $this->assertGreaterThan(
            $first['upper_bound'] - $first['lower_bound'],
            $third['upper_bound'] - $third['lower_bound'],
        );
    }

    public function test_environmental_analysis_classifies_low_and_high_risk_inputs(): void
    {
        $service = new NaiveBayesAnalyticsService;
        $lowRisk = $service->analyzeEnvironment([[
            'river_setback_m' => 55, 'water_turbidity_ntu' => 12, 'air_quality_pm25' => 15,
            'noise_level_db' => 55, 'excavation_depth_m' => 8, 'flood_risk' => 'low',
        ]]);
        $highRisk = $service->analyzeEnvironment([[
            'river_setback_m' => 12, 'water_turbidity_ntu' => 80, 'air_quality_pm25' => 78,
            'noise_level_db' => 105, 'excavation_depth_m' => 40, 'flood_risk' => 'high',
        ]]);

        $this->assertSame('GREEN', $lowRisk['grade']);
        $this->assertSame('RED', $highRisk['grade']);
        $this->assertEqualsWithDelta(1.0, array_sum($highRisk['probabilities']), 0.001);
    }

    public function test_models_refuse_to_invent_results_without_data(): void
    {
        $service = new NaiveBayesAnalyticsService;

        $this->assertSame('insufficient_data', $service->analyzeProductivity([])['status']);
        $this->assertSame('insufficient_data', $service->analyzeEnvironment([])['status']);
    }
}
