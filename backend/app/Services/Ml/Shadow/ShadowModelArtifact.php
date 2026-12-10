<?php

namespace App\Services\Ml\Shadow;

use App\Services\Ml\Dataset\DatasetParameters;
use App\Services\Ml\Dataset\SectionWeekDatasetBuilder;
use App\Services\Ml\Experiment\BaselineExperimentRunner;
use App\Services\Ml\Experiment\FeatureTransform;
use App\Services\Ml\Experiment\InvalidDatasetException;
use App\Services\Ml\Experiment\LogisticRegressionModel;
use App\Services\Ml\Experiment\RetrospectiveExperimentPlanner;
use Carbon\CarbonImmutable;

/**
 * Model riset untuk shadow scoring (SHADOW_RESEARCH_ONLY). Dilatih ulang dari dataset tervalidasi
 * dengan training cutoff eksplisit, terpisah dari model fold evaluasi ML-02.
 *
 * Aturan cutoff C:
 * - baris latih hanya yang label-nya matang dan jendela labelnya berakhir paling lambat C
 *   (as_of + horizon <= C); fiturnya memakai kejadian sebelum as_of < C;
 * - tidak ada data setelah C yang dipakai untuk fitur maupun label.
 *
 * Artefak tidak pernah boleh dipakai oleh generator, skor prioritas operasional, atau scheduler.
 * Flag training_ready / point_in_time_valid / operational_approved selalu false.
 */
final class ShadowModelArtifact
{
    public const PURPOSE = 'SHADOW_RESEARCH_ONLY';

    public const ARTIFACT_VERSION = 'ml.shadow.model.v1';

    public const MIN_TRAIN_ROWS = 100;

    public const DIR = 'app/private/ml-models';

    /**
     * @param  array{manifest: array<string, mixed>, params: DatasetParameters, columns: array<int, string>, rows: array<int, array<string, mixed>>}  $dataset
     * @param  array<string, mixed>  $codeIdentity
     * @return array<string, mixed>
     */
    public static function train(array $dataset, string $cutoff, array $codeIdentity, ?CarbonImmutable $now = null): array
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $cutoff) !== 1 || CarbonImmutable::createFromFormat('!Y-m-d', $cutoff)?->toDateString() !== $cutoff) {
            throw new InvalidDatasetException('Training cutoff harus tanggal YYYY-MM-DD yang sah.');
        }
        $dataThrough = (string) ($dataset['manifest']['cut_off_definition']['data_through'] ?? '');
        if ($dataThrough === '' || $cutoff > $dataThrough) {
            throw new InvalidDatasetException('Training cutoff melewati data_through dataset.');
        }

        $params = $dataset['params'];
        $features = RetrospectiveExperimentPlanner::featureAllowlist($params);
        [$names, $vectors] = FeatureTransform::apply($dataset['rows'], $features);
        $ruleFeature = FeatureTransform::ruleFeature($features);

        $x = [];
        $y = [];
        $asOf = [];
        $buckets = [];
        foreach ($dataset['rows'] as $i => $row) {
            if ($row['label_status'] !== SectionWeekDatasetBuilder::LABEL_MATURE || $row['feature_window_complete'] !== '1' || $row['label'] === '') {
                continue;
            }
            $labelEnd = CarbonImmutable::parse($row['as_of_date'])->addDays($params->horizonDays)->toDateString();
            if ($labelEnd > $cutoff) {
                continue;
            }
            $label = (int) $row['label'];
            $x[] = $vectors[$i];
            $y[] = $label;
            $asOf[] = $row['as_of_date'];
            $b = min((int) $row[$ruleFeature], 3);
            $buckets[$b] ??= ['positives' => 0, 'rows' => 0];
            $buckets[$b]['positives'] += $label;
            $buckets[$b]['rows']++;
        }
        $positives = array_sum($y);
        if (count($y) < self::MIN_TRAIN_ROWS || $positives === 0 || $positives === count($y)) {
            throw new InvalidDatasetException('Baris latih sebelum cutoff terlalu sedikit atau hanya satu kelas.');
        }
        ksort($buckets);
        $logistic = (new LogisticRegressionModel)->fit($x, $y);

        $identity = [
            'artifact_version' => self::ARTIFACT_VERSION,
            'dataset_content_sha256' => $dataset['manifest']['content_sha256'],
            'training_cutoff' => $cutoff,
            'features' => $features,
            'feature_transform_version' => FeatureTransform::VERSION,
            'code_sha256' => $codeIdentity['extractor_sources_sha256'] ?? null,
        ];
        $artifact = [
            'model_id' => 'ml-shadow-'.substr(hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR)), 0, 16),
            'purpose' => self::PURPOSE,
            'status' => BaselineExperimentRunner::STATUS,
            'identity' => $identity,
            'training_ready' => false,
            'point_in_time_valid' => false,
            'operational_approved' => false,
            'dataset_version' => $dataset['manifest']['dataset_version'],
            'dataset_schema_version' => $dataset['manifest']['schema_version'],
            'dataset_kind' => DatasetParameters::DATASET_KIND,
            'dataset_data_through' => $dataThrough,
            'parameters' => $params->toArray(),
            'training_cutoff' => $cutoff,
            'training_rule' => 'label MATURE, feature_window_complete, as_of + horizon <= cutoff',
            'training_as_of' => ['from' => min($asOf), 'to' => max($asOf)],
            'training_rows' => count($y),
            'training_positives' => $positives,
            'features' => $features,
            'feature_transform_version' => FeatureTransform::VERSION,
            'transformed_features' => $names,
            'models' => [
                'logistic_regression' => ['C' => LogisticRegressionModel::C] + $logistic->export(),
                'frequency_rule' => ['feature' => $ruleFeature, 'buckets' => $buckets, 'smoothing' => 'Laplace (pos+1)/(n+2)'],
            ],
            'code_identity' => $codeIdentity,
            'trained_at' => ($now ?? CarbonImmutable::now())->toIso8601String(),
            'not_for' => ['generator WO', 'skor prioritas operasional', 'scheduler', 'penugasan WO'],
            'note' => 'Model riset shadow. Bukan model produksi dan bukan model fold evaluasi ML-02.',
        ];
        $artifact['artifact_sha256'] = self::digest($artifact);

        return $artifact;
    }

    /** @param  array<string, mixed>  $artifact */
    public static function write(string $storagePath, array $artifact): string
    {
        $dir = $storagePath.'/'.self::DIR.'/'.$artifact['model_id'];
        if (! is_dir($dir) && ! mkdir($dir, 0700, true)) {
            throw new InvalidDatasetException('Folder model riset tidak dapat dibuat.');
        }
        $json = json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)."\n";
        file_put_contents($dir.'/model.json', $json);
        file_put_contents($dir.'/model.sha256', hash('sha256', $json)."  model.json\n");

        return $dir;
    }

    /**
     * Membaca dan memvalidasi artefak (fail-closed): hash berkas, hash isi, tujuan, dan flag.
     *
     * @return array<string, mixed>
     */
    public static function read(string $storagePath, string $modelId): array
    {
        if (preg_match('/^ml-shadow-[0-9a-f]{16}$/', $modelId) !== 1) {
            throw new InvalidDatasetException('Format model_id tidak sah.');
        }
        $dir = $storagePath.'/'.self::DIR.'/'.$modelId;
        if (! is_file($dir.'/model.json') || ! is_file($dir.'/model.sha256')) {
            throw new InvalidDatasetException('Artefak model riset tidak ditemukan.');
        }
        $json = file_get_contents($dir.'/model.json');
        if (strtok((string) file_get_contents($dir.'/model.sha256'), ' ') !== hash('sha256', (string) $json)) {
            throw new InvalidDatasetException('Hash berkas model tidak cocok.');
        }
        $artifact = json_decode((string) $json, true);
        if (! is_array($artifact) || ($artifact['artifact_sha256'] ?? null) !== self::digest($artifact)) {
            throw new InvalidDatasetException('Isi model tidak cocok dengan artifact_sha256.');
        }
        if (($artifact['model_id'] ?? null) !== $modelId || ($artifact['purpose'] ?? null) !== self::PURPOSE) {
            throw new InvalidDatasetException('Artefak bukan model riset shadow.');
        }
        foreach (['training_ready', 'point_in_time_valid', 'operational_approved'] as $flag) {
            if (($artifact[$flag] ?? null) !== false) {
                throw new InvalidDatasetException("Flag {$flag} artefak harus false.");
            }
        }

        return $artifact;
    }

    /** @param  array<string, mixed>  $artifact */
    private static function digest(array $artifact): string
    {
        unset($artifact['artifact_sha256']);

        return hash('sha256', json_encode($artifact, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }
}
