<?php

namespace Tests\Unit\Ml;

use App\Services\Ml\Experiment\DecisionTreeModel;
use App\Services\Ml\Experiment\LogisticRegressionModel;
use App\Services\Ml\Experiment\Metrics;
use PHPUnit\Framework\TestCase;

/**
 * Metrik dan model ML-02 diuji dengan nilai yang dihitung manual, termasuk skor seri dan
 * kasus tidak terdefinisi.
 */
class ExperimentMetricsTest extends TestCase
{
    public function test_average_precision_and_roc_auc_match_hand_computed_values(): void
    {
        $y = [1, 0, 1, 0];
        $s = [0.9, 0.8, 0.7, 0.1];
        // AP = 0,5·1 + 0,5·(2/3); AUC = 3 dari 4 pasangan positif–negatif terurut benar.
        $this->assertEqualsWithDelta(0.5 + 0.5 * 2 / 3, Metrics::averagePrecision($y, $s)['value'], 1e-12);
        $this->assertEqualsWithDelta(0.75, Metrics::rocAuc($y, $s)['value'], 1e-12);
    }

    public function test_ties_are_one_threshold_and_constant_scores_equal_prevalence(): void
    {
        $y = [1, 0, 0, 0];
        $s = [0.3, 0.3, 0.3, 0.3];
        $this->assertEqualsWithDelta(0.25, Metrics::averagePrecision($y, $s)['value'], 1e-12);
        $this->assertEqualsWithDelta(0.5, Metrics::rocAuc($y, $s)['value'], 1e-12);
        // Seri di batas K dihitung sebagai nilai harapan: 2 slot dari 4 baris seri berisi 1 positif.
        $k = Metrics::atKPerGroup($y, $s, ['w1', 'w1', 'w1', 'w1'], 2);
        $this->assertEqualsWithDelta(0.25, $k['mean_precision'], 1e-12);
        $this->assertEqualsWithDelta(0.5, $k['mean_recall'], 1e-12);
    }

    public function test_undefined_metrics_are_null_with_a_reason(): void
    {
        $this->assertSame(['value' => null, 'reason' => 'tidak ada positif di data uji'], Metrics::averagePrecision([0, 0], [0.2, 0.1]));
        $this->assertSame(['value' => null, 'reason' => 'hanya satu kelas di data uji'], Metrics::rocAuc([1, 1], [0.2, 0.1]));
        $none = Metrics::atThreshold([1, 0], [0.2, 0.1], 0.5);
        $this->assertNull($none['precision']);
        $this->assertEqualsWithDelta(0.0, $none['recall'], 1e-12);
        $this->assertSame('tidak ada prediksi positif', $none['reason']);

        $k = Metrics::atKPerGroup([0, 0, 1, 0], [0.9, 0.1, 0.8, 0.2], ['a', 'a', 'b', 'b'], 1);
        $this->assertSame(1, $k['groups_without_positive']);
        $this->assertEqualsWithDelta(1.0, $k['mean_recall'], 1e-12); // hanya minggu b yang punya positif
        $this->assertEqualsWithDelta(0.5, $k['mean_precision'], 1e-12);
    }

    public function test_brier_and_train_only_rate_matched_threshold(): void
    {
        $this->assertEqualsWithDelta((0.2 ** 2 + 0.3 ** 2) / 2, Metrics::brier([1, 0], [0.8, 0.3]), 1e-12);
        // 2 positif di latih → ambang = skor ke-2 tertinggi.
        $this->assertSame(0.7, Metrics::rateMatchedThreshold([1, 0, 1, 0], [0.9, 0.7, 0.4, 0.1]));
        $this->assertGreaterThan(0.9, Metrics::rateMatchedThreshold([0, 0], [0.9, 0.1]));
    }

    public function test_logistic_regression_converges_deterministically_and_ranks_signal(): void
    {
        $x = [];
        $y = [];
        for ($i = 0; $i < 200; $i++) {
            $v = ($i % 20) / 19;
            $x[] = [$v, ($i * 7 % 13) / 12];
            $y[] = ($i % 20) >= 12 || $i % 9 === 0 ? 1 : 0;
        }
        $a = (new LogisticRegressionModel)->fit($x, $y);
        $b = (new LogisticRegressionModel)->fit($x, $y);

        $this->assertTrue($a->converged);
        $this->assertSame($a->weights(), $b->weights());
        $this->assertGreaterThan($a->predict([0.1, 0.5]), $a->predict([0.9, 0.5]));
        foreach ($x as $row) {
            $p = $a->predict($row);
            $this->assertTrue($p > 0 && $p < 1);
        }
    }

    public function test_decision_tree_respects_min_leaf_and_finds_the_separating_split(): void
    {
        $x = [];
        $y = [];
        for ($i = 0; $i < 100; $i++) {
            $x[] = [(float) $i, 1.0];
            $y[] = $i >= 60 ? 1 : 0;
        }
        $tree = (new DecisionTreeModel)->fit($x, $y);

        $this->assertSame('f0 <= 59.5', $tree->describe(['f0', 'f1'])['split']);
        $this->assertEqualsWithDelta(1 / 62, $tree->predict([10.0, 1.0]), 1e-12);
        $this->assertEqualsWithDelta(41 / 42, $tree->predict([80.0, 1.0]), 1e-12);

        // Terlalu sedikit baris untuk dua daun minimal: satu daun saja.
        $small = (new DecisionTreeModel)->fit(array_slice($x, 50, 40), array_slice($y, 50, 40));
        $this->assertSame(1, $small->leaves);
    }
}
