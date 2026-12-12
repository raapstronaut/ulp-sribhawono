<?php

namespace App\Services\Sync;

/**
 * Pemeriksaan integritas identitas dan nilai sumber gangguan (GANGGUAN_PUSAT_IMPORT) sebelum apply.
 *
 * Latar: preview 11 Des 2026 menemukan ID APKT kejadian Oktober dikosongkan di sheet (56 kejadian
 * lama "hilang" dari kelompok ber-ID) dan teks error formula (#REF!) masuk sebagai nilai, tetapi
 * pengaman jumlah baris tetap lulus karena baris tanpa ID ikut terhitung.
 *
 * Kelas ini murni (tanpa database/berkas): menerima hasil parsing command dan selisih
 * GangguanSyncDiff, lalu mengembalikan diagnostik dan daftar penahan (blockers). Penyebab kosong
 * BUKAN anomali: kejadian baru boleh belum berlabel.
 *
 * Penahan:
 * - MISSING_IDENTITIES     : ID yang sudah ada di PostgreSQL tidak ditemukan di sumber;
 * - INVALID_KNOWN_IDENTITY : ID yang sudah ada muncul di sumber dengan baris tidak valid;
 * - VALID_RATIO_BELOW_MIN  : record ber-ID valid / baris sumber ULP < min_valid_ratio;
 * - FORMULA_ERROR_INTRODUCED: nilai di PostgreSQL akan diganti teks error spreadsheet
 *                             (valid → error, atau error → error lain);
 * - NEW_RECORD_FORMULA_ERROR: record baru membawa teks error spreadsheet.
 */
final class GangguanSourceIntegrity
{
    public const MISSING_IDENTITIES = 'MISSING_IDENTITIES';

    public const INVALID_KNOWN_IDENTITY = 'INVALID_KNOWN_IDENTITY';

    public const VALID_RATIO_BELOW_MIN = 'VALID_RATIO_BELOW_MIN';

    public const FORMULA_ERROR_INTRODUCED = 'FORMULA_ERROR_INTRODUCED';

    public const NEW_RECORD_FORMULA_ERROR = 'NEW_RECORD_FORMULA_ERROR';

    public const BLOCKERS = [
        self::MISSING_IDENTITIES, self::INVALID_KNOWN_IDENTITY, self::VALID_RATIO_BELOW_MIN,
        self::FORMULA_ERROR_INTRODUCED, self::NEW_RECORD_FORMULA_ERROR,
    ];

    /** Teks error Google Sheets/Excel; IMPORTRANGE dapat menambahkan keterangan setelah kode. */
    private const ERROR_PATTERN = '/^#(REF!|N\/A|VALUE!|DIV\/0!|NAME\?|NUM!|NULL!|ERROR!|SPILL!|CALC!|GETTING_DATA)/i';

    /** Kolom proses yang tidak diperiksa sebagai nilai sumber. */
    private const SKIP_COLUMNS = ['id_gangguan', 'sumber_data', 'last_synced_at', 'created_at', 'updated_at'];

    public static function errorCode(mixed $value): ?string
    {
        if (! is_string($value) || preg_match(self::ERROR_PATTERN, ltrim($value), $m) !== 1) {
            return null;
        }

        return '#'.strtoupper($m[1]);
    }

    /**
     * @param  int  $sourceRows  baris sumber untuk ULP ini (termasuk tanpa ID)
     * @param  array<int, array<string, mixed>>  $records  record valid ber-ID
     * @param  array<int, ?string>  $withoutIdDates  tanggal (Y-m-d atau null) baris sumber tanpa ID APKT
     * @param  array<string, mixed>  $diff  hasil GangguanSyncDiff::compare
     * @param  array<string, array<string, mixed>>  $existing  nilai PostgreSQL untuk ID changed + missing (per id_gangguan)
     * @return array{blockers: array<int, string>, counts: array<string, int|float>, missing_by_month: array<string, int>, without_id_by_month: array<string, int>, error_cells_by_code: array<string, int>, error_transitions: array<int, array<string, mixed>>, new_with_errors: array<int, string>}
     */
    public static function evaluate(int $sourceRows, array $records, array $withoutIdDates, array $diff, array $existing, float $minValidRatio): array
    {
        $valid = count($records);
        $ratio = $sourceRows > 0 ? round($valid / $sourceRows, 4) : 0.0;

        $missingByMonth = [];
        foreach ($diff['missing_from_source'] as $id) {
            $month = self::month($existing[$id]['tanggal_kejadian'] ?? null);
            $missingByMonth[$month] = ($missingByMonth[$month] ?? 0) + 1;
        }
        ksort($missingByMonth);
        $withoutIdByMonth = [];
        foreach ($withoutIdDates as $date) {
            $month = self::month($date);
            $withoutIdByMonth[$month] = ($withoutIdByMonth[$month] ?? 0) + 1;
        }
        ksort($withoutIdByMonth);

        $errorCells = [];
        $newIds = array_flip(array_map(fn ($n) => is_array($n) ? (string) $n['id_gangguan'] : (string) $n, $diff['new']));
        $newWithErrors = [];
        $bySource = [];
        foreach ($records as $record) {
            $id = (string) $record['id_gangguan'];
            $bySource[$id] = $record;
            foreach ($record as $column => $value) {
                if (in_array($column, self::SKIP_COLUMNS, true) || ($code = self::errorCode($value)) === null) {
                    continue;
                }
                $errorCells[$code] = ($errorCells[$code] ?? 0) + 1;
                if (isset($newIds[$id])) {
                    $newWithErrors[$id] = true;
                }
            }
        }
        ksort($errorCells);

        $transitions = [];
        foreach ($diff['changed'] as $id => $columns) {
            foreach ($columns as $column) {
                $after = $bySource[$id][$column] ?? null;
                if (self::errorCode($after) === null) {
                    continue;
                }
                $before = $existing[$id][$column] ?? null;
                $transitions[] = [
                    'id_gangguan' => (string) $id,
                    'column' => $column,
                    'kind' => self::errorCode($before) === null ? 'VALID_TO_ERROR' : 'ERROR_TO_ERROR',
                    'error_code' => self::errorCode($after),
                ];
            }
        }

        $blockers = [];
        if ($diff['missing_from_source'] !== []) {
            $blockers[] = self::MISSING_IDENTITIES;
        }
        if (($diff['invalid_in_source'] ?? []) !== []) {
            $blockers[] = self::INVALID_KNOWN_IDENTITY;
        }
        if ($ratio < $minValidRatio) {
            $blockers[] = self::VALID_RATIO_BELOW_MIN;
        }
        if ($transitions !== []) {
            $blockers[] = self::FORMULA_ERROR_INTRODUCED;
        }
        if ($newWithErrors !== []) {
            $blockers[] = self::NEW_RECORD_FORMULA_ERROR;
        }

        return [
            'blockers' => $blockers,
            'counts' => [
                'source_rows' => $sourceRows,
                'valid_records' => $valid,
                'valid_ratio' => $ratio,
                'without_id' => count($withoutIdDates),
                'missing_identities' => count($diff['missing_from_source']),
                'invalid_known_identities' => count($diff['invalid_in_source'] ?? []),
                'error_cells' => array_sum($errorCells),
                'error_transitions' => count($transitions),
                'new_with_errors' => count($newWithErrors),
            ],
            'missing_by_month' => $missingByMonth,
            'without_id_by_month' => $withoutIdByMonth,
            'error_cells_by_code' => $errorCells,
            'error_transitions' => $transitions,
            'new_with_errors' => array_keys($newWithErrors),
        ];
    }

    private static function month(mixed $date): string
    {
        $value = substr(trim((string) $date), 0, 7);

        return preg_match('/^\d{4}-\d{2}$/', $value) === 1 ? $value : 'TANPA_TANGGAL';
    }
}
