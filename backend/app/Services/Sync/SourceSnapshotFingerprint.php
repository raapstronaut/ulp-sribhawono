<?php

namespace App\Services\Sync;

use Illuminate\Database\Query\Builder;

/**
 * Sidik isi sumber, keadaan tabel tujuan, dan preview. Kolom waktu proses (last_synced_at, created_at,
 * updated_at) tidak ikut, sehingga isi yang sama selalu menghasilkan sidik yang sama. Bila sumber,
 * selisih, keadaan tujuan, atau kebijakan berubah sejak dry-run, preview baru wajib dibuat.
 */
final class SourceSnapshotFingerprint
{
    private const VOLATILE = ['last_synced_at', 'created_at', 'updated_at'];

    /**
     * @param  array<int, array<string, mixed>>  $records
     * @param  array<int, mixed>  $rejected  baris sumber yang ditolak validasi (tanpa nomor baris)
     */
    public static function source(array $records, string $identity, array $rejected = []): string
    {
        $rows = [];
        foreach ($records as $record) {
            $row = array_diff_key($record, array_flip(self::VOLATILE));
            ksort($row);
            $rows[(string) $record[$identity]] = array_map(fn ($v) => $v === null ? null : (string) $v, $row);
        }
        ksort($rows, SORT_STRING);
        $rejectedRows = array_map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE), $rejected);
        sort($rejectedRows, SORT_STRING);

        return hash('sha256', json_encode(['records' => $rows, 'rejected' => $rejectedRows], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * Sidik keadaan tabel tujuan: setiap baris dalam cakupan (identitas + semua kolom isi, termasuk
     * kunci primer) kecuali kolom waktu proses. Perubahan nilai awal, identitas, atau baris di
     * kelompok "tidak berubah" mengubah sidik ini walau daftar kolom yang berubah tetap sama.
     *
     * @param  array<int, string>  $exclude  kolom waktu proses yang tidak relevan
     */
    public static function tableState(Builder $query, string $orderBy, array $exclude = []): string
    {
        $exclude = array_flip([...self::VOLATILE, ...$exclude]);
        $context = hash_init('sha256');
        $rows = 0;
        foreach ($query->orderBy($orderBy)->cursor() as $row) {
            $row = array_diff_key((array) $row, $exclude);
            ksort($row);
            hash_update($context, json_encode(array_map(fn ($v) => $v === null ? null : (string) $v, $row), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
            $rows++;
        }

        return hash_final($context).':'.$rows;
    }

    /**
     * Sidik preview = sumber + selisih (termasuk dampak WO/temuan) + keadaan tabel tujuan + kebijakan
     * yang memengaruhi hasil (identitas sumber, pengaman, aturan normalisasi). Berubahnya salah satu
     * membatalkan preview yang sudah disetujui.
     *
     * @param  array<string, mixed>  $diff
     * @param  array<string, mixed>  $policy
     */
    public static function preview(string $sourceFingerprint, array $diff, string $targetState, array $policy): string
    {
        return hash('sha256', json_encode([
            'source' => $sourceFingerprint,
            'diff' => self::canonical($diff),
            'target' => $targetState,
            'policy' => self::canonical($policy),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /** Identitas sumber tanpa membuka ID spreadsheet di log (hanya hash). */
    public static function sourceIdentity(?string $spreadsheetId, string $range): string
    {
        return hash('sha256', (string) $spreadsheetId.'|'.$range);
    }

    public static function isFingerprint(?string $value): bool
    {
        return $value !== null && preg_match('/^[0-9a-f]{64}$/', $value) === 1;
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(fn ($v) => self::canonical($v), $value);
        if (array_is_list($value)) {
            usort($value, fn ($a, $b) => strcmp(json_encode($a) ?: '', json_encode($b) ?: ''));
        } else {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
