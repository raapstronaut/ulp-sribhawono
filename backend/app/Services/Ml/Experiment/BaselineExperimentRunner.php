<?php

namespace App\Services\Ml\Experiment;

use App\Services\Ml\Dataset\DatasetParameters;

/**
 * ML-02: eksperimen baseline retrospektif (EXPERIMENTAL — NOT APPROVED FOR OPERATIONS).
 *
 * Menjalankan empat pembanding pada fold rolling-origin dari rencana ML-01:
 * prevalensi latih, aturan frekuensi historis (fitur allowlist), regresi logistik L2, dan satu
 * pohon keputusan kecil. Semua fitting, standarisasi, dan ambang memakai data latih fold saja;
 * tidak ada resampling, tidak ada pencarian hiperparameter, tidak ada tuning pada data uji.
 * Deterministik: tidak ada komponen acak, sehingga seed tidak dipakai (dicatat 0).
 *
 * Hasil hanya untuk riset internal. Tidak dihubungkan ke generator, skor prioritas, atau scheduler.
 */
final class BaselineExperimentRunner
{
    public const RUNNER_VERSION = 'ml02.baseline.retrospective.v1';

    public const SEED = 0;

    public const PRECISION_AT_K = 5;

    /** Batas atas days_since_last_binatang (hari) untuk baris tanpa kejadian sebelumnya. */
    public const DAYS_CAP = 365;

    public const STATUS = 'EXPERIMENTAL — NOT APPROVED FOR OPERATIONS';

    public function __construct(private readonly RetrospectiveExperimentPlanner $planner = new RetrospectiveExperimentPlanner) {}

    /**
     * @param  array{manifest: array<string, mixed>, params: DatasetParameters, columns: array<int, string>, rows: array<int, array<string, mixed>>}  $dataset
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $codeIdentity
     * @return array<string, mixed>
     */
    public function run(array $dataset, array $plan, array $codeIdentity): array
    {
        $features = $plan['identity']['features'];
        $ruleFeature = $this->ruleFeature($features);
        $splits = $this->planner->splits($dataset, $plan);
        [$names, $vectors] = $this->transform($dataset['rows'], $features);
        $labels = array_map(fn (array $r) => $r['label'] === '' ? null : (int) $r['label'], $dataset['rows']);
        $weeks = array_map(fn (array $r) => (string) $r['as_of_date'], $dataset['rows']);
        $ruleValues = array_map(fn (array $r) => (int) $r[$ruleFeature], $dataset['rows']);

        $folds = [];
        foreach ($plan['folds'] as $fold) {
            $split = $splits[$fold['fold']];
            $folds[] = $this->evaluateFold($fold, $split, $vectors, $labels, $weeks, $ruleValues, $names);
        }

        $config = [
            'runner_version' => self::RUNNER_VERSION,
            'feature_transform' => [
                'month' => 'sin/cos(2π·month/12), tetap (tanpa fitting)',
                'days_since_last_binatang' => 'has_prior_binatang (0/1) + log1p(min(hari, '.self::DAYS_CAP.')); kosong → log1p('.self::DAYS_CAP.')',
                'counts' => 'log1p(jumlah)',
                'standardization' => 'mean/simpangan baku dari latih fold saja (regresi logistik)',
            ],
            'transformed_features' => $names,
            'models' => [
                'prevalence' => 'skor konstan = prevalensi latih',
                'frequency_rule' => "laju positif latih per bucket {$ruleFeature} (0,1,2,3+), Laplace (pos+1)/(n+2)",
                'logistic_regression' => ['penalty' => 'L2', 'C' => LogisticRegressionModel::C, 'solver' => 'Newton', 'max_iterations' => LogisticRegressionModel::MAX_ITERATIONS, 'tolerance' => LogisticRegressionModel::TOLERANCE],
                'decision_tree' => ['criterion' => 'gini', 'max_depth' => DecisionTreeModel::MAX_DEPTH, 'min_samples_leaf' => DecisionTreeModel::MIN_LEAF, 'leaf_probability' => 'Laplace'],
            ],
            'threshold_rule' => 'pencocokan laju positif pada skor latih (in-sample); data uji tidak dipakai',
            'precision_at_k' => ['k' => self::PRECISION_AT_K, 'group' => 'minggu as_of', 'ties' => 'nilai harapan proporsional'],
            'seed' => self::SEED,
            'resampling' => 'tidak ada',
            'hyperparameter_search' => 'tidak ada',
        ];
        $identity = [
            'runner_version' => self::RUNNER_VERSION,
            'experiment_id' => $plan['experiment_id'],
            'dataset_content_sha256' => $dataset['manifest']['content_sha256'],
            'code_sha256' => $codeIdentity['extractor_sources_sha256'] ?? null,
            'config_sha256' => hash('sha256', json_encode($config, JSON_THROW_ON_ERROR)),
        ];

        $result = [
            'status' => self::STATUS,
            'run_id' => 'ml02-run-'.substr(hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR)), 0, 16),
            'identity' => $identity,
            'experiment_id' => $plan['experiment_id'],
            'dataset_version' => $dataset['manifest']['dataset_version'],
            'dataset_kind' => DatasetParameters::DATASET_KIND,
            'target' => 'BINATANG per Section, horizon '.$dataset['params']->horizonDays.' hari',
            'grain' => 'Section-minggu',
            'training_ready' => false,
            'point_in_time_valid' => false,
            'operational_approved' => false,
            'config' => $config,
            'folds' => $folds,
            'code_identity' => $codeIdentity,
            // Runtime dicatat untuk reproduksi; tidak masuk run_id agar identitas tetap pada data+kode+konfigurasi.
            'runtime' => ['php_version' => PHP_VERSION, 'php_int_size' => PHP_INT_SIZE, 'float_epsilon' => PHP_FLOAT_EPSILON, 'os_family' => PHP_OS_FAMILY],
            'limitations' => [
                'Hanya '.count($folds).' fold dan rentang uji pendek: tidak ada klaim generalisasi atau kesiapan operasional.',
                'Dataset RETROSPECTIVE_RESEARCH (point_in_time_valid=false): fitur dibangun ulang dari data sumber saat ini, bukan snapshot saat itu. Kebocoran historis belum dapat dinyatakan hilang.',
                'Ambang dipilih dari skor latih in-sample; untuk model yang fit ke latih, ambang ini optimistis terhadap latih.',
                'Fitur bulan (sin/cos) diekstrapolasi bila bulan uji tidak ada di latih; tidak di-tuning ulang setelah fold uji dilihat.',
                'Baris tanpa kejadian BINATANG sebelumnya tersensor di awal histori; has_prior_binatang ikut mencerminkan panjang histori.',
                'Tidak ada model yang dihubungkan ke generator, skor prioritas operasional, atau scheduler.',
            ],
        ];
        $result['results_sha256'] = hash('sha256', json_encode($result['folds'], JSON_THROW_ON_ERROR));

        return $result;
    }

    /**
     * @param  array<string, mixed>  $fold
     * @param  array{train: array<int, int>, test: array<int, int>}  $split
     * @param  array<int, array<int, float>>  $vectors
     * @param  array<int, ?int>  $labels
     * @param  array<int, string>  $weeks
     * @param  array<int, int>  $ruleValues
     * @param  array<int, string>  $names
     * @return array<string, mixed>
     */
    private function evaluateFold(array $fold, array $split, array $vectors, array $labels, array $weeks, array $ruleValues, array $names): array
    {
        $trainX = array_map(fn (int $i) => $vectors[$i], $split['train']);
        $trainY = array_map(fn (int $i) => $labels[$i], $split['train']);
        $testX = array_map(fn (int $i) => $vectors[$i], $split['test']);
        $testY = array_map(fn (int $i) => $labels[$i], $split['test']);
        $testWeeks = array_map(fn (int $i) => $weeks[$i], $split['test']);
        $trainPrevalence = array_sum($trainY) / count($trainY);

        $bucket = fn (int $v) => min($v, 3);
        $bucketStats = [];
        foreach ($split['train'] as $k => $i) {
            $b = $bucket($ruleValues[$i]);
            $bucketStats[$b] ??= [0, 0];
            $bucketStats[$b][0] += $trainY[$k];
            $bucketStats[$b][1]++;
        }
        $rule = fn (int $i) => isset($bucketStats[$bucket($ruleValues[$i])])
            ? ($bucketStats[$bucket($ruleValues[$i])][0] + 1) / ($bucketStats[$bucket($ruleValues[$i])][1] + 2)
            : ($trainPrevalence * count($trainY) + 1) / (count($trainY) + 2);

        $logistic = (new LogisticRegressionModel)->fit($trainX, $trainY);
        $tree = (new DecisionTreeModel)->fit($trainX, $trainY);

        $scorers = [
            'prevalence' => [fn (array $x, int $i) => $trainPrevalence, []],
            'frequency_rule' => [fn (array $x, int $i) => $rule($i), ['train_buckets' => array_map(fn (array $s) => ['positives' => $s[0], 'rows' => $s[1]], $bucketStats)]],
            'logistic_regression' => [fn (array $x, int $i) => $logistic->predict($x), ['iterations' => $logistic->iterations, 'converged' => $logistic->converged,
                'standardized_coefficients' => array_combine(['intercept', ...$names], array_map(fn (float $w) => round($w, 6), $logistic->weights()))]],
            'decision_tree' => [fn (array $x, int $i) => $tree->predict($x), ['leaves' => $tree->leaves, 'structure' => $tree->describe($names)]],
        ];

        $models = [];
        foreach ($scorers as $name => [$score, $info]) {
            $trainScore = array_map(fn (int $k) => (float) $score($trainX[$k], $split['train'][$k]), array_keys($trainX));
            $testScore = array_map(fn (int $k) => (float) $score($testX[$k], $split['test'][$k]), array_keys($testX));
            $threshold = Metrics::rateMatchedThreshold($trainY, $trainScore);
            $models[$name] = [
                'average_precision' => Metrics::averagePrecision($testY, $testScore),
                'roc_auc' => Metrics::rocAuc($testY, $testScore),
                'brier' => Metrics::brier($testY, $testScore),
                'at_threshold' => Metrics::atThreshold($testY, $testScore, $threshold),
                'at_k' => Metrics::atKPerGroup($testY, $testScore, $testWeeks, self::PRECISION_AT_K),
                'model_info' => $info,
            ];
        }

        $ap = fn (string $m) => $models[$m]['average_precision']['value'];
        $comparison = [];
        foreach (['frequency_rule', 'logistic_regression', 'decision_tree'] as $m) {
            $comparison[$m] = [
                'ap_minus_prevalence' => $ap($m) === null || $ap('prevalence') === null ? null : $ap($m) - $ap('prevalence'),
                'ap_minus_frequency_rule' => $m === 'frequency_rule' || $ap($m) === null || $ap('frequency_rule') === null ? null : $ap($m) - $ap('frequency_rule'),
                'brier_minus_prevalence' => $models[$m]['brier'] - $models['prevalence']['brier'],
            ];
        }

        return [
            'fold' => $fold['fold'],
            'train_as_of' => $fold['train_as_of'],
            'purged_weeks' => count($fold['purged_as_of']),
            'test_as_of' => $fold['test_as_of'],
            'train_rows' => count($trainY),
            'train_positives' => array_sum($trainY),
            'train_prevalence' => $trainPrevalence,
            'test_rows' => count($testY),
            'test_positives' => array_sum($testY),
            'test_prevalence' => array_sum($testY) / count($testY),
            'test_weeks' => count(array_unique($testWeeks)),
            'models' => $models,
            'comparison' => $comparison,
        ];
    }

    /** @param  array<int, string>  $features */
    private function ruleFeature(array $features): string
    {
        $windows = [];
        foreach ($features as $feature) {
            if (preg_match('/^binatang_(\d+)d$/', $feature, $m) === 1) {
                $windows[] = (int) $m[1];
            }
        }
        if ($windows === []) {
            throw new InvalidDatasetException('Baseline frekuensi membutuhkan fitur binatang_<N>d di allowlist rencana.');
        }

        return 'binatang_'.max($windows).'d';
    }

    /**
     * Transformasi tetap (tanpa fitting) dari fitur allowlist ke vektor numerik.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, string>  $features
     * @return array{0: array<int, string>, 1: array<int, array<int, float>>}
     */
    private function transform(array $rows, array $features): array
    {
        $names = [];
        foreach ($features as $feature) {
            match (true) {
                $feature === 'month' => array_push($names, 'month_sin', 'month_cos'),
                $feature === 'days_since_last_binatang' => array_push($names, 'has_prior_binatang', 'log_days_since_last_binatang'),
                default => $names[] = 'log1p_'.$feature,
            };
        }

        $vectors = [];
        foreach ($rows as $i => $row) {
            $v = [];
            foreach ($features as $feature) {
                $raw = (string) $row[$feature];
                if ($feature === 'month') {
                    $angle = 2 * M_PI * (int) $raw / 12;
                    array_push($v, sin($angle), cos($angle));
                } elseif ($feature === 'days_since_last_binatang') {
                    $has = $raw !== '';
                    array_push($v, $has ? 1.0 : 0.0, log1p($has ? min((float) $raw, self::DAYS_CAP) : self::DAYS_CAP));
                } else {
                    if ($raw === '' || ! is_numeric($raw) || (float) $raw < 0) {
                        throw new InvalidDatasetException("Fitur {$feature} baris {$i} tidak numerik non-negatif.");
                    }
                    $v[] = log1p((float) $raw);
                }
            }
            $vectors[$i] = $v;
        }

        return [$names, $vectors];
    }
}
