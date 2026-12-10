<?php

namespace App\Services\Ml\Dataset;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Kontrak evaluasi temporal ML-01 (temuan review D). Jendela label baris mingguan dengan horizon
 * 30 hari saling tumpang tindih (minggu berurutan berbagi ±3 minggu jendela label), sehingga
 * split acak membocorkan label uji ke data latih. Kontrak ini hanya mengizinkan:
 *
 * - forward-chaining / rolling origin: latih selalu sebelum uji, blok uji berurutan;
 * - PURGE: baris latih dibuang bila jendela labelnya [as_of, as_of + horizon) menyentuh awal
 *   blok uji, yaitu syarat latih: as_of + horizon ≤ test_start (gap = horizon);
 * - hanya baris label MATURE dengan jendela fitur lengkap yang dievaluasi.
 *
 * Kontrak ini tidak melatih apa pun; ia hanya menetapkan dan mendokumentasikan pembagian yang sah.
 */
final class TemporalEvaluationContract
{
    public const VERSION = 'ml01.temporal_eval.v1';

    public function __construct(
        public readonly int $testBlockWeeks = 4,
        public readonly int $minTrainWeeks = 8,
        public readonly int $maxFolds = 3,
    ) {
        if ($testBlockWeeks < 1 || $minTrainWeeks < 1 || $maxFolds < 1) {
            throw new InvalidArgumentException('Parameter kontrak evaluasi harus ≥ 1.');
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows  baris builder
     * @return array<string, mixed>
     */
    public function build(array $rows, DatasetParameters $params): array
    {
        $eligible = array_values(array_filter($rows, fn (array $r) => $r['label_status'] === SectionWeekDatasetBuilder::LABEL_MATURE && $r['feature_window_complete'] === true));
        $dates = array_values(array_unique(array_column($eligible, 'as_of_date')));
        sort($dates);

        $folds = [];
        // Blok uji dari ujung histori ke belakang, lalu diurutkan maju.
        for ($k = 0; $k < $this->maxFolds; $k++) {
            $testEndIdx = count($dates) - 1 - $k * $this->testBlockWeeks;
            $testStartIdx = $testEndIdx - $this->testBlockWeeks + 1;
            if ($testStartIdx < 0) {
                break;
            }
            $testStart = $dates[$testStartIdx];
            $testEnd = $dates[$testEndIdx];
            $train = array_values(array_filter($dates, fn (string $d) => self::labelEnd($d, $params) <= $testStart));
            $purged = array_values(array_filter($dates, fn (string $d) => $d < $testStart && self::labelEnd($d, $params) > $testStart));
            if (count($train) < $this->minTrainWeeks) {
                break;
            }
            $folds[] = [
                'train_as_of' => ['from' => $train[0], 'to' => end($train), 'weeks' => count($train)] + $this->counts($eligible, $train),
                'purged_as_of' => $purged,
                'test_as_of' => ['from' => $testStart, 'to' => $testEnd, 'weeks' => $this->testBlockWeeks] + $this->counts($eligible, array_slice($dates, $testStartIdx, $this->testBlockWeeks)),
            ];
        }
        $folds = array_reverse($folds);
        foreach ($folds as $i => &$fold) {
            $fold = ['fold' => $i + 1] + $fold;
        }
        unset($fold);

        return [
            'contract_version' => self::VERSION,
            'method' => 'ROLLING_ORIGIN_FORWARD_CHAINING_WITH_PURGE',
            'random_split_allowed' => false,
            'group_shuffle_allowed' => false,
            'eligible_rows' => 'label_status = MATURE dan feature_window_complete = true',
            'purge_rule' => 'Baris latih wajib memenuhi as_of_date + horizon_days <= awal blok uji; baris di antaranya dibuang (purge), bukan dipindah ke uji.',
            'horizon_days' => $params->horizonDays,
            'gap_days' => $params->horizonDays,
            'test_block_weeks' => $this->testBlockWeeks,
            'min_train_weeks' => $this->minTrainWeeks,
            'eligible_as_of_weeks' => count($dates),
            'folds' => $folds,
            'sufficient' => $folds !== [],
            'note' => 'Kontrak pembagian saja. Fold dihitung dari snapshot ini; histori matang yang pendek membuat evaluasi berisiko tinggi varians. Bukan izin melatih model (lihat training_readiness).',
        ];
    }

    public static function labelEnd(string $asOf, DatasetParameters $params): string
    {
        return CarbonImmutable::parse($asOf)->addDays($params->horizonDays)->toDateString();
    }

    /**
     * @param  array<int, array<string, mixed>>  $eligible
     * @param  array<int, string>  $dates
     * @return array{rows: int, positives: int}
     */
    private function counts(array $eligible, array $dates): array
    {
        $set = array_flip($dates);
        $rows = array_filter($eligible, fn (array $r) => isset($set[$r['as_of_date']]));

        return ['rows' => count($rows), 'positives' => count(array_filter($rows, fn (array $r) => $r['label'] === 1))];
    }
}
