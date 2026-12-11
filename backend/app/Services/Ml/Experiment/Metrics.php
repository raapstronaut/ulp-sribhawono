<?php

namespace App\Services\Ml\Experiment;

/**
 * Metrik evaluasi biner untuk eksperimen retrospektif ML-02. Semua metrik menangani skor seri
 * (ties) secara deterministik dan mengembalikan null beserta alasan bila tidak terdefinisi,
 * bukan angka karangan.
 */
final class Metrics
{
    /**
     * Average precision (definisi step-wise, setara sklearn average_precision_score): ambang
     * diambil per nilai skor unik, sehingga skor seri diperlakukan sebagai satu ambang.
     *
     * @param  array<int, int>  $y
     * @param  array<int, float>  $score
     * @return array{value: ?float, reason: ?string}
     */
    public static function averagePrecision(array $y, array $score): array
    {
        $positives = array_sum($y);
        if ($positives === 0) {
            return ['value' => null, 'reason' => 'tidak ada positif di data uji'];
        }
        $ap = 0.0;
        $tp = 0;
        $fp = 0;
        $previousRecall = 0.0;
        foreach (self::groupsDescending($y, $score) as [$groupPositives, $groupSize]) {
            $tp += $groupPositives;
            $fp += $groupSize - $groupPositives;
            $recall = $tp / $positives;
            $precision = $tp / ($tp + $fp);
            $ap += ($recall - $previousRecall) * $precision;
            $previousRecall = $recall;
        }

        return ['value' => $ap, 'reason' => null];
    }

    /**
     * ROC-AUC lewat statistik Mann–Whitney dengan peringkat rata-rata untuk skor seri.
     *
     * @param  array<int, int>  $y
     * @param  array<int, float>  $score
     * @return array{value: ?float, reason: ?string}
     */
    public static function rocAuc(array $y, array $score): array
    {
        $positives = array_sum($y);
        $negatives = count($y) - $positives;
        if ($positives === 0 || $negatives === 0) {
            return ['value' => null, 'reason' => 'hanya satu kelas di data uji'];
        }
        $order = array_keys($score);
        usort($order, fn (int $a, int $b) => $score[$a] <=> $score[$b] ?: $a <=> $b);
        $rankSumPositive = 0.0;
        $n = count($order);
        for ($i = 0; $i < $n;) {
            $j = $i;
            while ($j + 1 < $n && $score[$order[$j + 1]] === $score[$order[$i]]) {
                $j++;
            }
            $averageRank = ($i + $j) / 2 + 1;
            for ($k = $i; $k <= $j; $k++) {
                $rankSumPositive += $y[$order[$k]] === 1 ? $averageRank : 0.0;
            }
            $i = $j + 1;
        }

        return ['value' => ($rankSumPositive - $positives * ($positives + 1) / 2) / ($positives * $negatives), 'reason' => null];
    }

    /**
     * @param  array<int, int>  $y
     * @param  array<int, float>  $probability
     */
    public static function brier(array $y, array $probability): float
    {
        $sum = 0.0;
        foreach ($y as $i => $label) {
            $sum += ($probability[$i] - $label) ** 2;
        }

        return $sum / count($y);
    }

    /**
     * Precision/recall pada ambang tetap (skor >= ambang dianggap positif).
     *
     * @param  array<int, int>  $y
     * @param  array<int, float>  $score
     * @return array{threshold: float, predicted_positive: int, precision: ?float, recall: ?float, reason: ?string}
     */
    public static function atThreshold(array $y, array $score, float $threshold): array
    {
        $tp = 0;
        $predicted = 0;
        foreach ($y as $i => $label) {
            if ($score[$i] >= $threshold) {
                $predicted++;
                $tp += $label;
            }
        }
        $positives = array_sum($y);

        return [
            'threshold' => $threshold,
            'predicted_positive' => $predicted,
            'precision' => $predicted === 0 ? null : (float) ($tp / $predicted),
            'recall' => $positives === 0 ? null : (float) ($tp / $positives),
            'reason' => $predicted === 0 ? 'tidak ada prediksi positif' : ($positives === 0 ? 'tidak ada positif di data uji' : null),
        ];
    }

    /**
     * Ambang dari data latih saja (pencocokan laju positif): skor ke-N tertinggi di latih, dengan
     * N = jumlah positif sebenarnya di latih. Skor seri di batas ikut masuk seluruhnya, sehingga
     * prediksi positif di latih bisa sedikit lebih dari N. Data uji tidak dipakai.
     *
     * @param  array<int, int>  $y
     * @param  array<int, float>  $score
     */
    public static function rateMatchedThreshold(array $y, array $score): float
    {
        $target = array_sum($y);
        $sorted = array_values($score);
        rsort($sorted);
        if ($target === 0) {
            return $sorted[0] + 1.0;
        }

        return $sorted[min($target, count($sorted)) - 1];
    }

    /**
     * Precision@K dan recall@K per kelompok (minggu as_of). Skor seri di batas K dihitung sebagai
     * nilai harapan (proporsional), sehingga tidak ada urutan acak.
     *
     * @param  array<int, int>  $y
     * @param  array<int, float>  $score
     * @param  array<int, string>  $group
     * @return array{k: int, groups: int, mean_precision: ?float, mean_recall: ?float, groups_without_positive: int, pooled_precision: ?float, pooled_recall: ?float}
     */
    public static function atKPerGroup(array $y, array $score, array $group, int $k): array
    {
        $byGroup = [];
        foreach ($group as $i => $g) {
            $byGroup[$g][] = $i;
        }
        ksort($byGroup);
        $precisions = [];
        $recalls = [];
        $hits = 0.0;
        $slots = 0;
        $positives = 0;
        $withoutPositive = 0;
        foreach ($byGroup as $indices) {
            $gy = array_map(fn (int $i) => $y[$i], $indices);
            $gs = array_map(fn (int $i) => $score[$i], $indices);
            $kk = min($k, count($indices));
            $expectedHits = self::expectedHitsAtK($gy, $gs, $kk);
            $groupPositives = array_sum($gy);
            $precisions[] = $expectedHits / $kk;
            $hits += $expectedHits;
            $slots += $kk;
            $positives += $groupPositives;
            if ($groupPositives === 0) {
                $withoutPositive++;
            } else {
                $recalls[] = $expectedHits / $groupPositives;
            }
        }

        return [
            'k' => $k,
            'groups' => count($byGroup),
            'mean_precision' => $precisions === [] ? null : array_sum($precisions) / count($precisions),
            'mean_recall' => $recalls === [] ? null : array_sum($recalls) / count($recalls),
            'groups_without_positive' => $withoutPositive,
            'pooled_precision' => $slots === 0 ? null : $hits / $slots,
            'pooled_recall' => $positives === 0 ? null : $hits / $positives,
        ];
    }

    /**
     * @param  array<int, int>  $y
     * @param  array<int, float>  $score
     */
    private static function expectedHitsAtK(array $y, array $score, int $k): float
    {
        $remaining = $k;
        $hits = 0.0;
        foreach (self::groupsDescending($y, $score) as [$groupPositives, $groupSize]) {
            if ($remaining <= 0) {
                break;
            }
            $take = min($remaining, $groupSize);
            $hits += $groupPositives * $take / $groupSize;
            $remaining -= $take;
        }

        return $hits;
    }

    /**
     * Grup skor seri, urut skor menurun: [jumlah positif, ukuran grup].
     *
     * @param  array<int, int>  $y
     * @param  array<int, float>  $score
     * @return array<int, array{0: int, 1: int}>
     */
    private static function groupsDescending(array $y, array $score): array
    {
        $groups = [];
        foreach ($score as $i => $s) {
            $key = sprintf('%.17g', $s);
            $groups[$key] ??= ['score' => $s, 'pos' => 0, 'n' => 0];
            $groups[$key]['pos'] += $y[$i];
            $groups[$key]['n']++;
        }
        usort($groups, fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return array_map(fn (array $g) => [$g['pos'], $g['n']], $groups);
    }
}
