<?php

namespace App\Services\Ml\Dataset;

use InvalidArgumentException;

/**
 * Parameter dataset ML-01 (kandidat, BUKAN keputusan ML-0). Semua nilai tercatat di manifest
 * sehingga snapshot dapat diulang persis.
 */
final class DatasetParameters
{
    public const GRAIN = 'SECTION_WEEK';

    public const TARGET = 'GANGGUAN_BINATANG';

    /**
     * Jenis dataset. Sumber gangguan tidak menyimpan kapan penyebab dan Section suatu kejadian
     * pertama kali diketahui (seluruh baris dimuat retroaktif), sehingga dataset ini hanya sah
     * untuk riset retrospektif, BUKAN simulasi point-in-time operasional.
     */
    public const DATASET_KIND = 'RETROSPECTIVE_RESEARCH';

    /** Versi kontrak schema baris; naikkan bila kolom/definisi berubah. */
    public const SCHEMA_VERSION = 'ml01.section_week.v2';

    /**
     * @param  int  $horizonDays  Jendela label [as_of, as_of + horizon) dalam hari.
     * @param  array<int, int>  $featureWindows  Jendela fitur historis (hari) sebelum as_of.
     * @param  float  $maxUnlabeledShare  Bulan dianggap labelnya matang bila porsi gangguan tanpa penyebab ≤ nilai ini.
     */
    public function __construct(
        public readonly int $horizonDays = 30,
        public readonly array $featureWindows = [30, 90],
        public readonly float $maxUnlabeledShare = 0.05,
    ) {
        if ($horizonDays < 7 || $horizonDays > 180) {
            throw new InvalidArgumentException('Horizon harus 7–180 hari.');
        }
        if ($featureWindows === [] || min($featureWindows) < 1 || max($featureWindows) > 365) {
            throw new InvalidArgumentException('Jendela fitur harus 1–365 hari.');
        }
        if ($maxUnlabeledShare < 0 || $maxUnlabeledShare > 0.5) {
            throw new InvalidArgumentException('Ambang porsi tanpa label harus 0–0,5.');
        }
    }

    public function longestFeatureWindow(): int
    {
        return max($this->featureWindows);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $windows = $this->featureWindows;
        sort($windows);

        return [
            'grain' => self::GRAIN,
            'dataset_kind' => self::DATASET_KIND,
            'point_in_time_valid' => false,
            'target' => self::TARGET,
            'schema_version' => self::SCHEMA_VERSION,
            'horizon_days' => $this->horizonDays,
            'feature_windows_days' => $windows,
            'max_unlabeled_share' => $this->maxUnlabeledShare,
        ];
    }
}
