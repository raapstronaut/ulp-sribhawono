<?php

namespace App\Services\Vegetation;

/**
 * Explicit semantic contract for SPS VEGETASI_RAW columns used by ROW advisory.
 * Nothing here is inferred from column names: unconfirmed columns stay unmapped.
 */
final class SpsVegetationSemantics
{
    public const STATUS_VERIFIED = 'VERIFIED';

    public const STATUS_UNVERIFIED = 'UNVERIFIED';

    public const STATUS_INVALID_CONFIG = 'INVALID_CONFIG';

    /** Only these SPS columns may ever be declared tree-to-cable distance (metres). */
    public const CABLE_DISTANCE_CANDIDATE_COLUMNS = ['jarak_pohon_saat_ini_raw', 'jarak_pohon_raw'];

    public function __construct(
        private readonly ?string $cableColumn = null,
        private readonly ?string $evidence = null,
    ) {}

    public static function fromConfig(): self
    {
        $column = config('vegetation.sps.cable_distance_column');
        $evidence = config('vegetation.sps.cable_distance_evidence');

        return new self(
            is_string($column) && trim($column) !== '' ? trim($column) : null,
            is_string($evidence) && trim($evidence) !== '' ? trim($evidence) : null,
        );
    }

    public function cableDistanceStatus(): string
    {
        if ($this->cableColumn === null) {
            return self::STATUS_UNVERIFIED;
        }
        if (! in_array($this->cableColumn, self::CABLE_DISTANCE_CANDIDATE_COLUMNS, true) || $this->evidence === null) {
            return self::STATUS_INVALID_CONFIG;
        }

        return self::STATUS_VERIFIED;
    }

    /** Column holding verified tree-to-cable distance in metres, or null when unverified. */
    public function cableDistanceColumn(): ?string
    {
        return $this->cableDistanceStatus() === self::STATUS_VERIFIED ? $this->cableColumn : null;
    }

    /** @return array<string, array<string, mixed>> */
    public function describe(): array
    {
        return [
            'species' => [
                'column' => 'jenis_pohon_raw',
                'status' => 'HEADER_MATCH',
                'note' => 'SPS "JENIS POHON" dicocokkan ke referensi pertumbuhan kolom "Jenis Pohon".',
            ],
            'growth_rate' => [
                'column' => null,
                'status' => 'REFERENCE_ONLY',
                'note' => 'Laju cm/hari hanya dari referensi terverifikasi; "PERTUMBUHAN POHON" SPS adalah kode/label, bukan cm/hari (DT-8).',
            ],
            'cable_distance' => [
                'column' => $this->cableDistanceColumn(),
                'configured_column' => $this->cableColumn,
                'status' => $this->cableDistanceStatus(),
                'evidence' => $this->evidence,
                'note' => 'JARAK POHON belum terbukti sebagai jarak pohon ke kabel; tanpa bukti hasilnya UNKNOWN.',
            ],
            'pole_distance' => [
                'column' => null,
                'status' => 'NOT_MAPPED',
                'note' => 'Jarak tiang tidak pernah menggantikan jarak kabel.',
            ],
            'jarak_aman_bahaya' => [
                'column' => 'jarak_aman_raw/jarak_bahaya_raw',
                'status' => 'DISPLAY_ONLY_UNVERIFIED',
                'note' => 'Makna nilai (mis. 100) belum dikonfirmasi; tidak dipakai klasifikasi.',
            ],
            'kondisi' => [
                'column' => 'kondisi_raw',
                'status' => 'SPS_LABEL_RAW',
                'note' => 'Label kondisi SPS ditampilkan apa adanya; tidak dipetakan ke kategori SPS jarak.',
            ],
        ];
    }
}
