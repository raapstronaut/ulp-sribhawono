<?php

namespace App\Services\Vegetation;

use App\Models\Penyulang;
use App\Models\WorkOrderLocationTarget;
use App\Services\Work\LocationTargetResolver;
use App\Support\PenyulangName;

/**
 * Pure adapter: VegetasiSourceRow raw rows -> ROW vegetation candidates keyed by
 * ID POHON (canonical identity, kept as the exact trimmed string so leading
 * zeros survive). No database access; no guessing of identity, feeder or
 * column semantics.
 */
final class RowVegetationCandidateAdapter
{
    /** Same bound as LocationTargetResolver's source_ref. */
    public const ID_POHON_MAX_LENGTH = 64;

    // Rejected rows (not candidates at all).
    public const REJECT_ID_MISSING = 'ID_POHON_KOSONG';

    public const REJECT_ID_TOO_LONG = 'ID_POHON_TERLALU_PANJANG';

    // Review issues: conflicting/ambiguous data, a human must decide.
    public const ISSUE_IDENTITY_CONFLICT = 'ID_POHON_IDENTITY_CONFLICT';

    public const ISSUE_MEASUREMENT_CONFLICT = 'DUPLICATE_MEASUREMENT_CONFLICT';

    public const ISSUE_PENYULANG_AMBIGUOUS = 'PENYULANG_AMBIGUOUS';

    public const ISSUE_ID_FORMAT_SUSPECT = 'ID_POHON_FORMAT_SUSPECT';

    // Incomplete issues: risk cannot be assessed -> UNKNOWN.
    public const ISSUE_PENYULANG_UNRESOLVED = 'PENYULANG_UNRESOLVED';

    public const ISSUE_PENYULANG_INACTIVE = 'PENYULANG_INACTIVE';

    public const ISSUE_COORDINATE_INVALID = 'COORDINATE_INVALID';

    public const ISSUE_SPECIES_MISSING = 'SPECIES_MISSING';

    public const ISSUE_KONDISI_MISSING = 'SPS_KONDISI_MISSING';

    public const ISSUE_INSPECTION_DATE_INVALID = 'INSPECTION_DATE_MISSING_OR_INVALID';

    public const ISSUE_INSPECTION_DATE_FUTURE = 'INSPECTION_DATE_IN_FUTURE';

    public const ISSUE_CABLE_SEMANTICS_UNVERIFIED = 'CABLE_DISTANCE_SEMANTICS_UNVERIFIED';

    public const ISSUE_CABLE_VALUE_INVALID = 'CABLE_DISTANCE_VALUE_INVALID';

    // Informational only.
    public const INFO_DUPLICATE_CONSISTENT = 'DUPLICATE_ROWS_CONSISTENT';

    public const REVIEW_ISSUES = [
        self::ISSUE_IDENTITY_CONFLICT,
        self::ISSUE_MEASUREMENT_CONFLICT,
        self::ISSUE_PENYULANG_AMBIGUOUS,
        self::ISSUE_ID_FORMAT_SUSPECT,
    ];

    /** Columns the adapter reads; callers should select only these. */
    public const COLUMNS = [
        'id', 'id_pohon_raw', 'nama_pohon_raw', 'penyulang_raw', 'id_tiang_raw', 'nama_tiang_raw',
        'jenis_pohon_raw', 'pertumbuhan_pohon_raw', 'jarak_aman_raw', 'jarak_bahaya_raw', 'kondisi_raw',
        'section_raw', 'latitude_raw', 'longitude_raw', 'jarak_pohon_raw', 'jarak_pohon_saat_ini_raw',
        'tanggal_periksa_raw', 'tanggal_perkiraan_bahaya_raw', 'source_row_number', 'imported_at',
    ];

    public function __construct(private readonly SpsVegetationSemantics $semantics) {}

    /**
     * Normalized source spelling -> matching master feeders.
     *
     * @param  iterable<Penyulang>  $penyulangs
     * @return array<string, array<int, array{id: string, kode: string, active: bool}>>
     */
    public static function penyulangIndex(iterable $penyulangs): array
    {
        $index = [];
        foreach ($penyulangs as $penyulang) {
            foreach (PenyulangName::sourceNames($penyulang) as $name) {
                $index[$name][(string) $penyulang->getKey()] = [
                    'id' => (string) $penyulang->getKey(),
                    'kode' => (string) $penyulang->kode_penyulang,
                    'active' => (bool) $penyulang->is_active,
                ];
            }
        }

        return array_map('array_values', $index);
    }

    public static function idPohon(mixed $raw): string
    {
        return is_string($raw) ? trim($raw) : (is_int($raw) ? (string) $raw : '');
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null rejection record, null when the row is a candidate
     */
    public function rejection(array $row): ?array
    {
        $id = self::idPohon($row['id_pohon_raw'] ?? null);
        $reason = $id === '' ? self::REJECT_ID_MISSING
            : (mb_strlen($id) > self::ID_POHON_MAX_LENGTH ? self::REJECT_ID_TOO_LONG : null);

        return $reason === null ? null : [
            'source_row_id' => $row['id'] ?? null,
            'source_row_number' => $row['source_row_number'] ?? null,
            'reason' => $reason,
        ];
    }

    /**
     * Build one candidate from every source row carrying the same ID POHON.
     *
     * @param  array<int, array<string, mixed>>  $rows  non-empty, same trimmed ID POHON
     * @param  array<string, array<int, array{id: string, kode: string, active: bool}>>  $penyulangIndex
     * @return array<string, mixed>
     */
    public function adapt(array $rows, array $penyulangIndex, ?string $asOf = null): array
    {
        usort($rows, fn (array $a, array $b): int => [(int) ($a['source_row_number'] ?? PHP_INT_MAX), (int) ($a['id'] ?? 0)]
            <=> [(int) ($b['source_row_number'] ?? PHP_INT_MAX), (int) ($b['id'] ?? 0)]);
        $row = $rows[0];
        $id = self::idPohon($row['id_pohon_raw'] ?? null);
        $issues = [];
        $info = [];

        // Spreadsheet coercion (e.g. "118258.0", "1.18E+05") may have dropped leading zeros.
        if (preg_match('/^\d+\.0+$|e[+-]?\d+$/i', $id)) {
            $issues[] = self::ISSUE_ID_FORMAT_SUSPECT;
        }

        if (count($rows) > 1) {
            // Same rule as LocationTargetResolver::assertSingleTree.
            $variants = array_unique(array_map(fn (array $r): string => PenyulangName::canonical($r['penyulang_raw'] ?? null)
                .'|'.trim((string) ($r['id_tiang_raw'] ?? '')), $rows));
            if (count($variants) > 1) {
                $issues[] = self::ISSUE_IDENTITY_CONFLICT;
            } else {
                $measured = array_unique(array_map(fn (array $r): string => json_encode([
                    mb_strtoupper(trim((string) ($r['jenis_pohon_raw'] ?? ''))),
                    trim((string) ($r['kondisi_raw'] ?? '')),
                    trim((string) ($r['jarak_pohon_raw'] ?? '')),
                    trim((string) ($r['jarak_pohon_saat_ini_raw'] ?? '')),
                    LocationTargetResolver::coordinates($r['latitude_raw'] ?? null, $r['longitude_raw'] ?? null),
                    trim((string) ($r['tanggal_periksa_raw'] ?? '')),
                ]), $rows));
                if (count($measured) > 1) {
                    $issues[] = self::ISSUE_MEASUREMENT_CONFLICT;
                } else {
                    $info[] = self::INFO_DUPLICATE_CONSISTENT;
                }
            }
        }

        $penyulangRaw = $row['penyulang_raw'] ?? null;
        $matches = $penyulangIndex[PenyulangName::normalize($penyulangRaw)] ?? [];
        $penyulang = null;
        if (count($matches) > 1) {
            $issues[] = self::ISSUE_PENYULANG_AMBIGUOUS;
        } elseif ($matches === []) {
            $issues[] = self::ISSUE_PENYULANG_UNRESOLVED;
        } else {
            $penyulang = $matches[0];
            if (! $penyulang['active']) {
                $issues[] = self::ISSUE_PENYULANG_INACTIVE;
            }
        }

        [$latitude, $longitude] = LocationTargetResolver::coordinates($row['latitude_raw'] ?? null, $row['longitude_raw'] ?? null);
        if ($latitude === null) {
            $issues[] = self::ISSUE_COORDINATE_INVALID;
        }

        $species = trim((string) ($row['jenis_pohon_raw'] ?? ''));
        if ($species === '') {
            $issues[] = self::ISSUE_SPECIES_MISSING;
        }
        $kondisi = trim((string) ($row['kondisi_raw'] ?? ''));
        if ($kondisi === '') {
            $issues[] = self::ISSUE_KONDISI_MISSING;
        }
        $inspectedOn = self::date($row['tanggal_periksa_raw'] ?? null);
        if ($inspectedOn === null) {
            $issues[] = self::ISSUE_INSPECTION_DATE_INVALID;
        } elseif ($asOf !== null && strcmp($inspectedOn, $asOf) > 0) {
            // A future inspection is not an observation yet. No maximum age is invented.
            $issues[] = self::ISSUE_INSPECTION_DATE_FUTURE;
        }

        $cableColumn = $this->semantics->cableDistanceColumn();
        $cable = null;
        if ($cableColumn === null) {
            $issues[] = self::ISSUE_CABLE_SEMANTICS_UNVERIFIED;
        } else {
            $cable = self::metres($row[$cableColumn] ?? null);
            if ($cable === null) {
                $issues[] = self::ISSUE_CABLE_VALUE_INVALID;
            }
        }

        $label = implode(' · ', array_filter(array_map(fn ($v) => trim((string) $v),
            [$id, $row['nama_pohon_raw'] ?? null, $row['nama_tiang_raw'] ?? null]), fn (string $v) => $v !== ''));

        return [
            'id_pohon' => $id,
            'target' => [
                'target_type' => WorkOrderLocationTarget::TYPE_VEGETASI,
                'target_key' => LocationTargetResolver::vegetationTargetKey($id),
                'latitude' => $latitude,
                'longitude' => $longitude,
            ],
            'label' => $label,
            'penyulang' => [
                'raw' => $penyulangRaw,
                'penyulang_id' => $penyulang['id'] ?? null,
                'kode' => $penyulang['kode'] ?? null,
            ],
            'section' => $row['section_raw'] ?? null,
            'species' => $species === '' ? null : $species,
            'sps_kondisi_raw' => $kondisi === '' ? null : $kondisi,
            'inspected_on' => $inspectedOn,
            'cable_distance_m' => $cable,
            'cable_distance_column' => $cableColumn,
            'raw_unverified' => [
                'jarak_pohon' => $row['jarak_pohon_raw'] ?? null,
                'jarak_pohon_saat_ini' => $row['jarak_pohon_saat_ini_raw'] ?? null,
                'jarak_aman' => $row['jarak_aman_raw'] ?? null,
                'jarak_bahaya' => $row['jarak_bahaya_raw'] ?? null,
                'pertumbuhan_pohon' => $row['pertumbuhan_pohon_raw'] ?? null,
                'tanggal_perkiraan_bahaya' => $row['tanggal_perkiraan_bahaya_raw'] ?? null,
            ],
            'issues' => array_values(array_unique($issues)),
            'informational' => $info,
            'provenance' => [
                'source_table' => 'vegetasi_source_rows',
                'identity' => 'ID_POHON',
                'source_row_ids' => array_map(fn (array $r) => $r['id'] ?? null, $rows),
                'source_row_numbers' => array_map(fn (array $r) => $r['source_row_number'] ?? null, $rows),
                'representative_row_number' => $row['source_row_number'] ?? null,
                'imported_at' => isset($row['imported_at']) ? (string) $row['imported_at'] : null,
            ],
        ];
    }

    /** SPS dates are not zero-padded ("2026-6-19"); other formats are not guessed. */
    public static function date(mixed $raw): ?string
    {
        if (! is_string($raw) || ! preg_match('/^\s*(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T]\d{1,2}:\d{2}(?::\d{2})?)?\s*$/', $raw, $m)) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            ? sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]) : null;
    }

    /** Finite non-negative metres; accepts the SPS comma decimal ("0,47"). */
    public static function metres(mixed $raw): ?float
    {
        $value = is_string($raw) || is_int($raw) || is_float($raw) ? trim((string) $raw) : '';
        if (! str_contains($value, '.') && substr_count($value, ',') === 1) {
            $value = str_replace(',', '.', $value);
        }

        if (! preg_match('/^\d+(\.\d+)?$/', $value)) {
            return null; // Rejects signs, exponents, INF/NAN, thousand separators and text.
        }
        $number = (float) $value;

        return is_finite($number) ? $number : null; // Huge digit strings overflow to INF.
    }
}
