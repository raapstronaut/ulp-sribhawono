<?php

namespace App\Services\Ml\Experiment;

use App\Services\Ml\Dataset\DatasetParameters;
use App\Services\Ml\Dataset\SectionWeekDatasetBuilder;
use App\Services\Ml\Dataset\TemporalEvaluationContract;

/**
 * Kontrak pipeline eksperimen RETROSPEKTIF ML-01: allowlist fitur, split temporal rolling-origin
 * dengan purge sebesar horizon, pemeriksaan overlap antar-split, dan identitas eksperimen yang
 * reproducible. Tidak melatih model, tidak menghitung metrik, tidak mengubah training_ready.
 *
 * Eksperimen ini bukan validasi point-in-time: hasilnya kelak hanya boleh dilaporkan sebagai riset
 * retrospektif (dataset_kind RETROSPECTIVE_RESEARCH).
 */
final class RetrospectiveExperimentPlanner
{
    public const CONTRACT_VERSION = 'ml01.experiment.retrospective.v1';

    /** Kolom yang tidak pernah boleh menjadi fitur: target/turunannya dan identitas baris. */
    public const FORBIDDEN_FEATURES = ['label', 'label_event_count', 'label_status', 'section_id', 'section_key', 'penyulang', 'as_of_date', 'iso_week', 'feature_window_complete'];

    public function __construct(private readonly TemporalEvaluationContract $contract = new TemporalEvaluationContract) {}

    /**
     * Fitur yang diizinkan secara eksplisit untuk parameter dataset ini.
     *
     * @return array<int, string>
     */
    public static function featureAllowlist(DatasetParameters $params): array
    {
        $windows = $params->featureWindows;
        sort($windows);
        $features = ['month', 'days_since_last_binatang'];
        foreach ($windows as $days) {
            $features[] = "binatang_{$days}d";
            $features[] = "all_causes_{$days}d";
        }

        return $features;
    }

    /**
     * @param  array{manifest: array<string, mixed>, params: DatasetParameters, columns: array<int, string>, rows: array<int, array<string, mixed>>}  $dataset  hasil DatasetArtifactValidator
     * @param  array<int, string>|null  $features  null = seluruh allowlist
     * @param  array<string, mixed>  $codeIdentity
     * @return array<string, mixed>
     */
    public function plan(array $dataset, ?array $features, array $codeIdentity): array
    {
        $params = $dataset['params'];
        $allow = self::featureAllowlist($params);
        $features ??= $allow;
        if ($features === [] || count($features) !== count(array_unique($features))) {
            throw new InvalidDatasetException('Daftar fitur kosong atau berisi duplikat.');
        }
        foreach ($features as $feature) {
            if (in_array($feature, self::FORBIDDEN_FEATURES, true)) {
                throw new InvalidDatasetException("Kolom {$feature} dilarang sebagai fitur (target/identitas).");
            }
            if (! in_array($feature, $allow, true) || ! in_array($feature, $dataset['columns'], true)) {
                throw new InvalidDatasetException("Fitur {$feature} tidak ada di allowlist.");
            }
        }

        // Kontrak dari baris yang sama dengan extractor (tipe dipulihkan dari CSV).
        $rows = array_map(fn (array $r) => [
            'as_of_date' => $r['as_of_date'],
            'label_status' => $r['label_status'],
            'feature_window_complete' => $r['feature_window_complete'] === '1',
            'label' => $r['label'] === '' ? null : (int) $r['label'],
        ], $dataset['rows']);
        $contract = $this->contract->build($rows, $params);
        if (! $contract['sufficient']) {
            throw new InvalidDatasetException('Histori matang tidak cukup untuk satu fold pun.');
        }
        $folds = array_map(fn (array $fold) => $this->materialize($fold, $rows, $params), $contract['folds']);
        $this->assertNoOverlap($folds, $params);

        $identity = [
            'contract_version' => self::CONTRACT_VERSION,
            'dataset_version' => $dataset['manifest']['dataset_version'],
            'dataset_content_sha256' => $dataset['manifest']['content_sha256'],
            'features' => $features,
            'evaluation_contract_version' => $contract['contract_version'],
            'test_block_weeks' => $contract['test_block_weeks'],
            'min_train_weeks' => $contract['min_train_weeks'],
            'horizon_days' => $params->horizonDays,
        ];

        return [
            'experiment_id' => 'ml01-exp-'.substr(hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR)), 0, 16),
            'identity' => $identity,
            'dataset_kind' => DatasetParameters::DATASET_KIND,
            'point_in_time_valid' => false,
            'training_ready' => false,
            'forbidden_features' => self::FORBIDDEN_FEATURES,
            'split_method' => $contract['method'],
            'random_split_allowed' => false,
            'folds' => $folds,
            'code_identity' => $codeIdentity,
            'note' => 'Rencana eksperimen retrospektif saja: tidak ada model, tidak ada metrik. Hasil apa pun kelak bukan validasi point-in-time dan bukan dasar keputusan operasional.',
        ];
    }

    /**
     * Indeks baris latih/uji per fold untuk menjalankan eksperimen dari rencana yang sudah ada.
     * Dihitung ulang dari jendela fold dan dicocokkan dengan hash indeks di rencana: bila dataset
     * atau rencana berbeda, ditolak (fail-closed).
     *
     * @param  array{manifest: array<string, mixed>, params: DatasetParameters, columns: array<int, string>, rows: array<int, array<string, mixed>>}  $dataset
     * @param  array<string, mixed>  $plan
     * @return array<int, array{train: array<int, int>, test: array<int, int>}>
     */
    public function splits(array $dataset, array $plan): array
    {
        if (($plan['identity']['dataset_content_sha256'] ?? null) !== $dataset['manifest']['content_sha256']) {
            throw new InvalidDatasetException('Rencana eksperimen bukan untuk isi dataset ini.');
        }
        $rows = array_map(fn (array $r) => [
            'as_of_date' => $r['as_of_date'],
            'label_status' => $r['label_status'],
            'feature_window_complete' => $r['feature_window_complete'] === '1',
            'label' => $r['label'] === '' ? null : (int) $r['label'],
        ], $dataset['rows']);
        $out = [];
        foreach ($plan['folds'] as $fold) {
            $m = $this->materialize($fold, $rows, $dataset['params']);
            if ($m['train_row_indices_sha256'] !== $fold['train_row_indices_sha256'] || $m['test_row_indices_sha256'] !== $fold['test_row_indices_sha256']) {
                throw new InvalidDatasetException("Fold {$fold['fold']}: indeks baris tidak cocok dengan rencana.");
            }
            foreach ($m['_test'] as $i) {
                if ($rows[$i]['label'] === null || $rows[$i]['label_status'] !== SectionWeekDatasetBuilder::LABEL_MATURE) {
                    throw new InvalidDatasetException("Fold {$fold['fold']}: baris uji tanpa label matang.");
                }
            }
            $out[$fold['fold']] = ['train' => $m['_train'], 'test' => $m['_test']];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $fold
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function materialize(array $fold, array $rows, DatasetParameters $params): array
    {
        $eligible = fn (array $r) => $r['label_status'] === SectionWeekDatasetBuilder::LABEL_MATURE && $r['feature_window_complete'];
        $train = [];
        $test = [];
        foreach ($rows as $index => $row) {
            if (! $eligible($row)) {
                continue;
            }
            if ($row['as_of_date'] >= $fold['train_as_of']['from'] && $row['as_of_date'] <= $fold['train_as_of']['to']) {
                $train[] = $index;
            } elseif ($row['as_of_date'] >= $fold['test_as_of']['from'] && $row['as_of_date'] <= $fold['test_as_of']['to']) {
                $test[] = $index;
            }
        }

        return [
            'fold' => $fold['fold'],
            'train_as_of' => $fold['train_as_of'],
            'purged_as_of' => $fold['purged_as_of'],
            'test_as_of' => $fold['test_as_of'],
            'train_row_indices_sha256' => hash('sha256', implode(',', $train)),
            'test_row_indices_sha256' => hash('sha256', implode(',', $test)),
            'train_rows' => count($train),
            'test_rows' => count($test),
            '_train' => $train,
            '_test' => $test,
        ];
    }

    /**
     * Fail-closed: tidak ada baris di latih dan uji sekaligus, setiap jendela label latih berakhir
     * sebelum/tepat di awal uji, dan blok uji antar-fold tidak tumpang tindih.
     *
     * @param  array<int, array<string, mixed>>  $folds
     */
    private function assertNoOverlap(array &$folds, DatasetParameters $params): void
    {
        $previousTestEnd = null;
        foreach ($folds as &$fold) {
            if (array_intersect($fold['_train'], $fold['_test']) !== []) {
                throw new InvalidDatasetException("Fold {$fold['fold']}: baris yang sama ada di latih dan uji.");
            }
            if (TemporalEvaluationContract::labelEnd($fold['train_as_of']['to'], $params) > $fold['test_as_of']['from']) {
                throw new InvalidDatasetException("Fold {$fold['fold']}: jendela label latih menembus blok uji (purge kurang).");
            }
            if ($fold['test_rows'] === 0 || $fold['train_rows'] === 0) {
                throw new InvalidDatasetException("Fold {$fold['fold']}: latih atau uji kosong.");
            }
            if ($previousTestEnd !== null && $fold['test_as_of']['from'] <= $previousTestEnd) {
                throw new InvalidDatasetException("Fold {$fold['fold']}: blok uji tumpang tindih dengan fold sebelumnya.");
            }
            $previousTestEnd = $fold['test_as_of']['to'];
            unset($fold['_train'], $fold['_test']);
        }
        unset($fold);
    }
}
