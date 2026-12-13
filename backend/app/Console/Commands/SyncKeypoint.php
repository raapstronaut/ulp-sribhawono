<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ControlledSourceSync;
use App\Console\Commands\Concerns\ReportsSyncResult;
use App\Console\Commands\Concerns\RunsScheduledSyncWithPreview;
use App\Models\SourceSyncRun;
use App\Services\GoogleSheetValues;
use App\Services\Sync\KeypointSyncDiff;
use App\Services\Sync\SourceSnapshotFingerprint;
use App\Services\Sync\SourceSyncRunRecorder;
use App\Services\Sync\SyncErrorSanitizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncKeypoint extends Command
{
    use ControlledSourceSync;
    use ReportsSyncResult;
    use RunsScheduledSyncWithPreview;

    protected $signature = 'keypoint:sync
        {--dry-run : Periksa sumber dan identitas, tanpa menyimpan ke PostgreSQL}
        {--scheduled : Jalur scheduler: dry-run lalu apply dengan fingerprint yang sama}
        {--preview= : Fingerprint preview dry-run yang disetujui; ditolak bila sumber, data PostgreSQL, dampak, atau kebijakan berubah}';

    protected $description = 'Sinkronisasi KEYPOINT_RAW MASTER_DATA ke tabel keypoints';

    private const SOURCE = 'SPS_BOS';

    private const RANGE = "'KEYPOINT_RAW'!A1:E";

    public function handle(GoogleSheetValues $sheets, SourceSyncRunRecorder $runs): int
    {
        if ($this->option('scheduled')) {
            return $this->runScheduledSyncWithPreview('keypoint:sync');
        }

        return $this->runControlled(SourceSyncRun::SOURCE_KEYPOINT, $runs, fn (bool $dryRun) => $this->sync($sheets, $dryRun));
    }

    private function sync(GoogleSheetValues $sheets, bool $dryRun): int
    {
        $credentialsPath = config('services.google_sheets.credentials_path');
        $spreadsheetId = config('services.google_sheets.spreadsheet_id');

        if (! $credentialsPath || ! is_file($credentialsPath) || ! $spreadsheetId) {
            $this->error('Kredensial atau Spreadsheet ID Google Sheets belum lengkap di config/services.php.');

            return self::FAILURE;
        }

        if (! $this->previewOptionIsValid()) {
            return self::FAILURE;
        }

        $this->stage = SourceSyncRun::STAGE_SOURCE_READ;
        try {
            $rows = $sheets->get(
                $credentialsPath,
                $spreadsheetId,
                self::RANGE,
                ['valueRenderOption' => 'UNFORMATTED_VALUE']
            );
        } catch (\Throwable $e) {
            $this->error('Google Sheets gagal dibaca: '.SyncErrorSanitizer::clean($e->getMessage()));

            return self::FAILURE;
        }
        $this->runAttributes['source_observed_at'] = now();
        $this->stage = SourceSyncRun::STAGE_SOURCE_VALIDATION;

        if (count($rows) < 2) {
            $this->error('KEYPOINT_RAW kosong/belum selesai dimuat. PostgreSQL tidak diubah.');

            return self::FAILURE;
        }

        $expectedHeaders = ['PENYULANG', 'JENIS', 'NAMA', 'KOORDINAT', 'NOTE'];
        foreach ($expectedHeaders as $index => $expected) {
            $actual = trim((string) ($rows[0][$index] ?? ''));
            if ($actual !== $expected) {
                $this->error('Header kolom '.($index + 1)." salah: '{$actual}', seharusnya '{$expected}'.");

                return self::FAILURE;
            }
        }

        $records = [];
        $keysAndRows = [];
        $issues = [];
        $nonEmptyRows = 0;
        $ambiguous = 0;
        $now = now();

        foreach (array_slice($rows, 1) as $index => $row) {
            $sheetRow = $index + 2;
            $row = array_pad($row, 5, null);

            if (count(array_filter($row, fn ($value) => trim((string) ($value ?? '')) !== '')) === 0) {
                continue;
            }
            $nonEmptyRows++;

            $penyulang = $this->text($row[0]);
            $jenis = $this->text($row[1]);
            $nama = $this->text($row[2]);
            $koordinatRaw = $this->text($row[3]);
            $note = $this->text($row[4]);

            if ($penyulang === null || $jenis === null || $nama === null) {
                $issues[] = "Baris {$sheetRow}: PENYULANG, JENIS, atau NAMA kosong";

                continue;
            }

            if (mb_strlen($penyulang) > 255 || mb_strlen($jenis) > 255 || mb_strlen($nama) > 255) {
                $issues[] = "Baris {$sheetRow}: identitas Keypoint melebihi 255 karakter";

                continue;
            }

            // Pada audit awal 129 data, kombinasi penyulang + jenis + nama unik.
            // Koordinat dan NOTE sengaja tidak menjadi bagian identitas agar pembaruannya tidak menduplikasi data.
            $key = hash('sha256', self::SOURCE.'|'
                .$this->normalizeIdentity($penyulang).'|'
                .$this->normalizeIdentity($jenis).'|'
                .$this->normalizeIdentity($nama));

            if (isset($keysAndRows[$key])) {
                $ambiguous++;
                $issues[] = "Baris {$keysAndRows[$key]} dan {$sheetRow}: kombinasi PENYULANG + JENIS + NAMA sama";

                continue;
            }
            $keysAndRows[$key] = $sheetRow;

            [$latitude, $longitude] = $this->parseCoordinates($koordinatRaw);
            if ($latitude === null || $longitude === null) {
                $issues[] = "Baris {$sheetRow}: koordinat kosong/tidak valid (".($koordinatRaw ?? 'KOSONG').')';

                continue;
            }

            $records[] = [
                'legacy_key' => $key,
                'penyulang' => $penyulang,
                'jenis' => $jenis,
                'nama' => $nama,
                'koordinat_raw' => $koordinatRaw,
                'latitude' => $latitude,
                'longitude' => $longitude,
                'note' => $note,
                'sumber_input' => self::SOURCE,
                'source_row_number' => $sheetRow,
                'last_synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $this->table(['Pemeriksaan', 'Jumlah'], [
            ['Baris Keypoint terisi', $nonEmptyRows],
            ['Siap diproses', count($records)],
            ['Identitas unik', count($keysAndRows)],
            ['Kesalahan validasi', count($issues)],
        ]);

        $this->runAttributes['source_fingerprint'] = $sourceFingerprint = SourceSnapshotFingerprint::source($records, 'legacy_key', $issues);
        $this->runAttributes['counts'] = [
            'source_rows_read' => $nonEmptyRows,
            'valid' => count($records),
            'invalid' => count($issues) - $ambiguous,
            'ambiguous_identities' => $ambiguous,
        ];

        if ($issues !== []) {
            $this->error('Ada data yang perlu diperbaiki. PostgreSQL tidak diubah:');
            $this->listLimited($issues);

            return self::FAILURE;
        }

        // Hasil audit awal: 129 baris data. Jika IMPORTRANGE belum lengkap, batalkan.
        $minExpected = (int) config('sps_sync.keypoint.min_expected_rows', 120);
        if ($nonEmptyRows < $minExpected || count($records) !== $nonEmptyRows) {
            $this->error('Jumlah data sumber terlalu sedikit/tidak sama dengan data valid. Sync dibatalkan.');

            return self::FAILURE;
        }

        $policy = [
            'contract' => 'keypoint.preview.v2',
            'source' => SourceSnapshotFingerprint::sourceIdentity($spreadsheetId, self::RANGE),
            'identity' => 'PENYULANG+JENIS+NAMA',
            'min_expected_rows' => $minExpected,
            'compared_columns' => KeypointSyncDiff::COMPARED,
        ];
        // Preview mengikat sumber, selisih (termasuk dampak temuan/WO), keadaan tabel tujuan, dan kebijakan.
        $previewOf = fn (array $diff) => SourceSnapshotFingerprint::preview($sourceFingerprint, $diff,
            SourceSnapshotFingerprint::tableState(DB::table('keypoints')->where('sumber_input', self::SOURCE), 'id'), $policy);

        try {
            $this->stage = SourceSyncRun::STAGE_SNAPSHOT_GUARD;
            $diff = KeypointSyncDiff::compare($records, self::SOURCE);
            $missing = $diff['missing_from_source'];
            $impact = $diff['location_impact'];
            $preview = $previewOf($diff);
            $this->runAttributes['preview_fingerprint'] = $preview;
            $this->runAttributes['counts'] += [
                'new' => count($diff['new']),
                'changed' => count($diff['changed']),
                'unchanged' => $diff['unchanged'],
                'location_changed' => count($diff['location_changed']),
                'missing_from_source' => count($missing),
                // Dampak perubahan koordinat dipisah; satu keypoint dapat masuk beberapa kategori.
                'location_changed_referenced_by_findings' => count($impact['referenced_by_findings']),
                'location_changed_open_findings' => count($impact['open_findings']),
                'location_changed_active_work_orders' => count($impact['active_work_orders']),
                'location_changed_work_history' => count($impact['work_history']),
            ];

            if ($missing !== []) {
                $this->error(count($missing).' identitas Keypoint lama tidak ditemukan pada sumber terbaru.');
                $this->error('Kemungkinan PENYULANG/JENIS/NAMA berubah, data dihapus, atau IMPORTRANGE belum lengkap.');
                $this->error('Sinkronisasi dibatalkan agar tidak membuat duplikat. Periksa dan rekonsiliasi dahulu.');

                return self::FAILURE;
            }

            $this->table(['Selisih terhadap PostgreSQL', 'Jumlah'], [
                ['Baru', count($diff['new'])],
                ['Berubah isi', count($diff['changed'])],
                ['  di antaranya koordinat berubah', count($diff['location_changed'])],
                ['    pernah dirujuk temuan', count($impact['referenced_by_findings'])],
                ['    dirujuk temuan terbuka', count($impact['open_findings'])],
                ['    terikat WO aktif', count($impact['active_work_orders'])],
                ['    memiliki histori pekerjaan selesai', count($impact['work_history'])],
                ['Tidak berubah', $diff['unchanged']],
            ]);
            $this->line('PREVIEW_FINGERPRINT='.$preview);
            if ($dryRun) {
                $this->info('DRY RUN KEYPOINT BERHASIL. PostgreSQL tidak diubah. Untuk menerapkan tepat selisih ini: keypoint:sync --preview='.$preview);

                return self::SUCCESS;
            }
            if (! $this->approvalAllowsApply($preview)) {
                return self::FAILURE;
            }

            $before = DB::table('keypoints')->where('sumber_input', self::SOURCE)->count();
            $updateColumns = array_values(array_diff(array_keys($records[0]), [
                'legacy_key', 'sumber_input', 'created_at',
            ]));
            $applied = $this->applyLocked(SourceSyncRun::SOURCE_KEYPOINT,
                fn () => $previewOf(KeypointSyncDiff::compare($records, self::SOURCE)),
                function () use ($records, $updateColumns): void {
                    foreach (array_chunk($records, 200) as $chunk) {
                        DB::table('keypoints')->upsert($chunk, ['legacy_key'], $updateColumns);
                    }
                });
            if (! $applied) {
                return self::FAILURE;
            }

            $after = DB::table('keypoints')->where('sumber_input', self::SOURCE)->count();
            $this->info("SYNC KEYPOINT BERHASIL. Total data SPS bos: {$after}; bertambah: ".($after - $before).'.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            return $this->failureAfterAttempt($e, 'Sync Keypoint');
        }
    }

    private function text(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }

    private function normalizeIdentity(string $value): string
    {
        return mb_strtoupper((string) preg_replace('/\s+/u', ' ', trim($value)));
    }

    /** @return array{?string, ?string} */
    private function parseCoordinates(?string $raw): array
    {
        if ($raw === null) {
            return [null, null];
        }
        if (! preg_match('/^\s*([+-]?\d+(?:\.\d+)?)\s*,\s*([+-]?\d+(?:\.\d+)?)\s*$/', $raw, $matches)) {
            return [null, null];
        }

        $lat = (float) $matches[1];
        $lon = (float) $matches[2];
        if (! is_finite($lat) || ! is_finite($lon) || $lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
            return [null, null];
        }

        return [number_format($lat, 7, '.', ''), number_format($lon, 7, '.', '')];
    }
}
