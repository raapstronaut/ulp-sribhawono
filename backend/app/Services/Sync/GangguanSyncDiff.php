<?php

namespace App\Services\Sync;

/**
 * Selisih snapshot GANGGUAN_PUSAT_IMPORT terhadap tabel gangguans (fungsi murni, tanpa I/O).
 *
 * gangguan:sync hanya upsert dan tidak pernah menghapus; selisih ini membuat dampak upsert terlihat
 * sebelum ditulis: baru, berubah (kolom apa), tidak berubah, hilang dari sumber (TETAP disimpan),
 * perubahan klasifikasi penyebab, dan perubahan penyulang/lokasi. Perubahan klasifikasi dan
 * kepemilikan ditandai "perlu tinjauan Admin" karena dipakai Special Case dan dataset ML.
 */
final class GangguanSyncDiff
{
    /** Kolom klasifikasi gangguan (label penyebab). */
    public const CLASSIFICATION_COLUMNS = ['penyebab', 'kode_gangguan', 'sifat_gangguan', 'kategori_proteksi_pusat', 'jenis_hewan', 'uraian_penyebab'];

    /** Kolom kepemilikan/lokasi (penyulang, peralatan, tiang, keypoint). */
    public const OWNERSHIP_COLUMNS = ['penyulang', 'peralatan', 'no_tiang', 'keypoint_pusat', 'ulp'];

    public const IGNORED_COLUMNS = ['id', 'id_gangguan', 'last_synced_at', 'created_at', 'updated_at', 'sumber_data'];

    /** Kolom decimal(p, s) di skema gangguans → skala s; nilai dibandingkan setelah dibulatkan ke skala ini. */
    public const DECIMAL_SCALES = [
        'lama_padam_menit' => 8, 'ens_kwh' => 8, 'ens_apkt_kwh' => 8,
        'beban_amp' => 6, 'beban_setelah_amp' => 6, 'arus_gangguan_amp' => 6,
    ];

    public const DATE_COLUMNS = ['tanggal_kejadian'];

    /**
     * @param  array<int, array<string, mixed>>  $records  baris siap upsert (kunci id_gangguan)
     * @param  iterable<object|array<string, mixed>>  $existing  baris gangguans saat ini
     * @param  array<int, string>  $invalidIds  ID yang ADA di sumber tetapi barisnya tidak valid (mis. tanggal tak terbaca)
     * @return array{new: array<int, string>, changed: array<string, array<int, string>>, unchanged: int, missing_from_source: array<int, string>, invalid_in_source: array<int, string>, classification_changed: array<int, string>, ownership_changed: array<int, string>, needs_review: array<int, string>}
     */
    public static function compare(array $records, iterable $existing, array $invalidIds = []): array
    {
        $current = [];
        foreach ($existing as $row) {
            $row = (array) $row;
            $current[(string) $row['id_gangguan']] = $row;
        }

        $new = [];
        $changed = [];
        $unchanged = 0;
        $classification = [];
        $ownership = [];
        $seen = [];
        foreach ($records as $record) {
            $id = (string) $record['id_gangguan'];
            $seen[$id] = true;
            if (! isset($current[$id])) {
                $new[] = $id;

                continue;
            }
            $columns = [];
            foreach ($record as $column => $value) {
                if (in_array($column, self::IGNORED_COLUMNS, true) || ! array_key_exists($column, $current[$id])) {
                    continue;
                }
                if (self::normalize($column, $value) !== self::normalize($column, $current[$id][$column])) {
                    $columns[] = $column;
                }
            }
            if ($columns === []) {
                $unchanged++;

                continue;
            }
            $changed[$id] = $columns;
            if (array_intersect($columns, self::CLASSIFICATION_COLUMNS) !== []) {
                $classification[] = $id;
            }
            if (array_intersect($columns, self::OWNERSHIP_COLUMNS) !== []) {
                $ownership[] = $id;
            }
        }
        // Baris yang ada di sumber tetapi tidak valid bukan "hilang dari sumber".
        $invalid = array_flip(array_map('strval', $invalidIds));
        $absent = array_map('strval', array_keys(array_diff_key($current, $seen)));
        $missing = array_values(array_filter($absent, fn (string $id) => ! isset($invalid[$id])));
        $invalidKnown = array_values(array_filter($absent, fn (string $id) => isset($invalid[$id])));
        sort($missing);
        sort($invalidKnown);

        return [
            'new' => $new,
            'changed' => $changed,
            'unchanged' => $unchanged,
            'missing_from_source' => $missing,
            'invalid_in_source' => $invalidKnown,
            'classification_changed' => $classification,
            'ownership_changed' => $ownership,
            'needs_review' => array_values(array_unique(array_merge($classification, $ownership, $missing, $invalidKnown))),
        ];
    }

    /**
     * Normalisasi sesuai tipe kolom skema. Kolom teks (termasuk kode, tiang, waktu lepas/masuk yang
     * bertipe string) dibandingkan apa adanya setelah trim: "07" dan "7" tetap berbeda.
     */
    public static function normalize(string $column, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        if (isset(self::DECIMAL_SCALES[$column])) {
            return is_numeric($text) ? self::decimal($text, self::DECIMAL_SCALES[$column]) : $text;
        }
        if (in_array($column, self::DATE_COLUMNS, true)) {
            return substr($text, 0, 10);
        }

        return $text;
    }

    /** Angka desimal kanonik pada skala kolom (tanpa nol di belakang), tanpa membulatkan lewat float bila tidak perlu. */
    private static function decimal(string $text, int $scale): string
    {
        if (preg_match('/^([+-]?)(\d*)(?:\.(\d*))?$/', $text, $m) === 1 && strlen($m[3] ?? '') <= $scale) {
            $int = ltrim($m[2], '0') ?: '0';
            $frac = rtrim($m[3] ?? '', '0');
            $sign = $m[1] === '-' && ($int !== '0' || $frac !== '') ? '-' : '';

            return $sign.$int.($frac === '' ? '' : '.'.$frac);
        }

        // Lebih banyak digit dari skala (DB akan membulatkan) atau notasi eksponen.
        return self::decimal(number_format(round((float) $text, $scale), $scale, '.', ''), $scale);
    }
}
