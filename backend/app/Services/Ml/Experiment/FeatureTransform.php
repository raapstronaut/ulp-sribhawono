<?php

namespace App\Services\Ml\Experiment;

/**
 * Transformasi fitur tetap (tanpa fitting) untuk ML-02 dan model shadow riset. Satu definisi
 * dipakai eksperimen dan replay agar skor shadow tidak memakai fitur yang berbeda dari evaluasi.
 */
final class FeatureTransform
{
    public const VERSION = 'ml02.features.v1';

    /** Batas atas days_since_last_binatang (hari) untuk baris tanpa kejadian sebelumnya. */
    public const DAYS_CAP = 365;

    /** @param  array<int, string>  $features */
    public static function ruleFeature(array $features): string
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
    public static function apply(array $rows, array $features): array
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
