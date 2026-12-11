<?php

namespace App\Services\Ml\Shadow;

use App\Services\Ml\Dataset\DatasetParameters;
use App\Services\Ml\Experiment\FeatureTransform;
use App\Services\Ml\Experiment\InvalidDatasetException;
use App\Services\Ml\Experiment\LogisticRegressionModel;

/**
 * Replay retrospektif skor risiko Section-minggu dari model riset shadow pada snapshot yang SAMA
 * dengan data latihnya. Minggu skor = as_of terakhir <= training cutoff dengan jendela fitur
 * lengkap, sehingga fitur hanya memakai kejadian sebelum cutoff.
 *
 * Skor adalah risiko RELATIF Section untuk gangguan BINATANG dalam horizon dataset. Skor bukan
 * probabilitas gangguan per tiang dan bukan skor prioritas operasional.
 */
final class SectionRiskReplay
{
    public const SCORE_SEMANTICS = 'Skor risiko relatif Section-minggu (gangguan BINATANG dalam horizon dataset). Bukan probabilitas gangguan per tiang: semua tiang dalam satu Section berbagi skor yang sama. Bukan skor prioritas operasional.';

    /**
     * @param  array{manifest: array<string, mixed>, params: DatasetParameters, columns: array<int, string>, rows: array<int, array<string, mixed>>}  $dataset
     * @param  array<string, mixed>  $artifact  hasil ShadowModelArtifact::read()
     * @return array<string, mixed>
     */
    public function score(array $dataset, array $artifact): array
    {
        $this->assertCompatible($dataset, $artifact);

        $cutoff = $artifact['training_cutoff'];
        $scoreAsOf = null;
        foreach ($dataset['rows'] as $row) {
            if ($row['feature_window_complete'] === '1' && $row['as_of_date'] <= $cutoff && ($scoreAsOf === null || $row['as_of_date'] > $scoreAsOf)) {
                $scoreAsOf = $row['as_of_date'];
            }
        }
        if ($scoreAsOf === null) {
            throw new InvalidDatasetException('Tidak ada minggu dengan jendela fitur lengkap pada atau sebelum cutoff.');
        }

        $weekRows = array_filter($dataset['rows'], fn (array $r) => $r['as_of_date'] === $scoreAsOf);
        [, $vectors] = FeatureTransform::apply($weekRows, $artifact['features']);
        $logistic = LogisticRegressionModel::fromExport($artifact['models']['logistic_regression']);
        $rule = $artifact['models']['frequency_rule'];
        $fallback = (array_sum(array_column($rule['buckets'], 'positives')) + 1) / (array_sum(array_column($rule['buckets'], 'rows')) + 2);

        $sections = [];
        $incomplete = 0;
        foreach ($weekRows as $i => $row) {
            if ($row['feature_window_complete'] !== '1') {
                $incomplete++;

                continue;
            }
            $bucket = $rule['buckets'][min((int) $row[$rule['feature']], 3)] ?? null;
            $sections[$row['section_id']] = [
                'section_key' => $row['section_key'],
                'penyulang' => $row['penyulang'],
                'logistic_regression' => $logistic->predict($vectors[$i]),
                'frequency_rule' => $bucket === null ? $fallback : ($bucket['positives'] + 1) / ($bucket['rows'] + 2),
            ];
        }
        ksort($sections);

        return [
            'model_id' => $artifact['model_id'],
            'artifact_sha256' => $artifact['artifact_sha256'],
            'dataset_version' => $dataset['manifest']['dataset_version'],
            'dataset_content_sha256' => $dataset['manifest']['content_sha256'],
            'training_cutoff' => $cutoff,
            'score_as_of' => $scoreAsOf,
            'features_use_events_before' => $scoreAsOf,
            'score_semantics' => self::SCORE_SEMANTICS,
            'sections_scored' => count($sections),
            'sections_feature_window_incomplete' => $incomplete,
            'sections' => $sections,
        ];
    }

    /**
     * Menolak snapshot atau model yang tidak kompatibel (fail-closed).
     *
     * @param  array<string, mixed>  $dataset
     * @param  array<string, mixed>  $artifact
     */
    private function assertCompatible(array $dataset, array $artifact): void
    {
        $checks = [
            'dataset berbeda dari data latih model' => $artifact['identity']['dataset_content_sha256'] === $dataset['manifest']['content_sha256'],
            'schema dataset berbeda' => $artifact['dataset_schema_version'] === $dataset['manifest']['schema_version'],
            'parameter dataset berbeda' => $artifact['parameters'] == $dataset['params']->toArray(),
            'versi transformasi fitur berbeda' => $artifact['feature_transform_version'] === FeatureTransform::VERSION,
            'fitur model tidak ada di dataset' => array_diff($artifact['features'], $dataset['columns']) === [],
            'dataset bukan RETROSPECTIVE_RESEARCH' => $dataset['manifest']['dataset_kind'] === DatasetParameters::DATASET_KIND,
        ];
        foreach ($checks as $reason => $ok) {
            if (! $ok) {
                throw new InvalidDatasetException('Model/snapshot tidak kompatibel: '.$reason.'.');
            }
        }
    }
}
