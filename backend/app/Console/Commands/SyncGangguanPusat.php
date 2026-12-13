<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ControlledSourceSync;
use App\Console\Commands\Concerns\ReportsSyncResult;
use App\Console\Commands\Concerns\RunsScheduledSyncWithPreview;
use App\Models\SourceSyncRun;
use App\Services\GoogleSheetValues;
use App\Services\Sync\GangguanSourceIntegrity;
use App\Services\Sync\GangguanSyncDiff;
use App\Services\Sync\SourceSnapshotFingerprint;
use App\Services\Sync\SourceSyncRunRecorder;
use App\Services\Sync\SyncErrorSanitizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncGangguanPusat extends Command
{
    use ControlledSourceSync;
    use ReportsSyncResult;
    use RunsScheduledSyncWithPreview;

    protected $signature = 'gangguan:sync
        {--dry-run : Periksa data tanpa menulis ke PostgreSQL}
        {--scheduled : Jalur scheduler: dry-run lalu apply dengan fingerprint yang sama}
        {--preview= : Fingerprint preview dry-run yang disetujui; ditolak bila sumber, data PostgreSQL, dampak, atau kebijakan berubah}';

    protected $description = 'Sinkronkan gangguan PLN pusat dari Google Sheets ke PostgreSQL';

    private const RANGE = "'GANGGUAN_PUSAT_IMPORT'!A1:CY";

    public function handle(GoogleSheetValues $sheets, SourceSyncRunRecorder $runs): int
    {
        if ($this->option('scheduled')) {
            return $this->runScheduledSyncWithPreview('gangguan:sync');
        }

        return $this->runControlled(SourceSyncRun::SOURCE_GANGGUAN, $runs, fn (bool $dryRun) => $this->sync($sheets, $dryRun));
    }

    private function sync(GoogleSheetValues $sheets, bool $dryRun): int
    {
        $credentials = config('services.google_sheets.credentials_path');
        $spreadsheetId = config('services.google_sheets.spreadsheet_id');

        if (! $credentials || ! is_file($credentials) || ! $spreadsheetId) {
            $this->error('Konfigurasi Google Sheets belum lengkap.');

            return self::FAILURE;
        }

        if (! $this->previewOptionIsValid()) {
            return self::FAILURE;
        }

        $this->stage = SourceSyncRun::STAGE_SOURCE_READ;
        try {
            $rows = $sheets->get(
                $credentials,
                $spreadsheetId,
                self::RANGE,
                [
                    'valueRenderOption' => 'UNFORMATTED_VALUE',
                    'dateTimeRenderOption' => 'SERIAL_NUMBER',
                ]
            );
        } catch (\Throwable $e) {
            $this->error('Gagal membaca Google Sheets: '.SyncErrorSanitizer::clean($e->getMessage()));

            return self::FAILURE;
        }
        $this->runAttributes['source_observed_at'] = now();
        $this->stage = SourceSyncRun::STAGE_SOURCE_VALIDATION;

        if (count($rows) < 2) {
            $this->error('Hasil impor kosong atau belum selesai diperbarui. PostgreSQL tidak diubah.');

            return self::FAILURE;
        }

        $header = $rows[0];
        $expected = [
            0 => 'Penyulang', 2 => 'ULP Koreksi', 3 => 'Tanggal',
            25 => 'No: Transaksi APKT', 51 => 'NoTi',
            79 => 'FOTO CORRECTIVE', 80 => 'FOTO GANGGUAN',
            91 => 'HEWAN', 96 => 'ENS APKT', 98 => 'KEYPOINT TERGANGGU',
        ];
        foreach ($expected as $index => $name) {
            if (trim((string) ($header[$index] ?? '')) !== $name) {
                $this->error('Header kolom '.($index + 1)." tidak cocok: {$name}. Tidak ada data disimpan.");

                return self::FAILURE;
            }
        }

        $records = [];
        $ids = [];
        $withoutId = [];
        $withoutIdDates = [];
        $badDates = [];
        $badNumbers = [];
        $total = 0;
        $now = now();

        foreach (array_slice($rows, 1) as $index => $row) {
            $sheetRow = $index + 2;
            if (strtoupper(trim((string) ($row[2] ?? ''))) !== 'SRIBAWONO') {
                continue;
            }
            $total++;

            $id = trim((string) ($row[25] ?? ''));
            $id = trim((string) preg_replace('/\*+\s*$/', '', $id));
            if ($id === '' || str_starts_with($id, '#') || strlen($id) > 100) {
                $withoutId[] = [$sheetRow, $this->text($row, 3) ?? '', $this->text($row, 0) ?? '', $this->text($row, 1) ?? ''];
                $withoutIdDates[] = $this->dateValue($row[3] ?? null);

                continue;
            }
            if (isset($ids[$id])) {
                $this->runAttributes['counts'] = ['source_rows_read' => $total, 'ambiguous_identities' => 1];
                $this->error("ID APKT duplikat: {$id} (baris {$ids[$id]} dan {$sheetRow}). Sync dibatalkan.");

                return self::FAILURE;
            }
            $ids[$id] = $sheetRow;

            $date = $this->dateValue($row[3] ?? null);
            if ($date === null) {
                $badDates[] = [$sheetRow, $id, $this->text($row, 3) ?? ''];

                continue;
            }

            $records[] = [
                'id_gangguan' => $id,
                'tanggal_kejadian' => $date,
                'penyulang' => $this->text($row, 0),
                'ulp' => $this->text($row, 2),
                'peralatan' => $this->text($row, 1),
                'kategori_proteksi_pusat' => $this->text($row, 31),
                'kode_gangguan' => $this->text($row, 4),
                'sifat_gangguan' => $this->text($row, 28),
                'penyebab' => $this->text($row, 6),
                'jenis_hewan' => $this->text($row, 91),
                'uraian_penyebab' => $this->text($row, 5),
                'no_tiang' => $this->text($row, 51),
                'keypoint_pusat' => $this->text($row, 98),
                'lepas' => $this->timeValue($row[7] ?? null),
                'masuk' => $this->timeValue($row[11] ?? null),
                'lama_padam_menit' => $this->decimalValue($row[14] ?? null, 'lama_padam_menit', $sheetRow, $badNumbers),
                'ens_kwh' => $this->decimalValue($row[15] ?? null, 'ens_kwh', $sheetRow, $badNumbers),
                'ens_apkt_kwh' => $this->decimalValue($row[96] ?? null, 'ens_apkt_kwh', $sheetRow, $badNumbers),
                'beban_amp' => $this->decimalValue($row[8] ?? null, 'beban_amp', $sheetRow, $badNumbers),
                'beban_setelah_amp' => $this->decimalValue($row[12] ?? null, 'beban_setelah_amp', $sheetRow, $badNumbers),
                'rele_kerja' => $this->text($row, 9),
                'arus_gangguan_amp' => $this->decimalValue($row[10] ?? null, 'arus_gangguan_amp', $sheetRow, $badNumbers),
                'material_rusak' => $this->text($row, 24),
                'tindakan_corrective' => $this->text($row, 48),
                'tindakan_preventive' => $this->text($row, 49),
                'keterangan_temuan' => $this->text($row, 86),
                'foto_gangguan_url' => $this->text($row, 80),
                'foto_corrective_url' => $this->text($row, 79),
                'sumber_data' => 'PLN_PUSAT',
                'last_synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $this->table(['Pemeriksaan', 'Jumlah'], [
            ['Gangguan SRIBAWONO terbaca', $total],
            ['Siap disinkronkan', count($records)],
            ['Tanpa ID APKT', count($withoutId)],
            ['Tanggal tidak terbaca', count($badDates)],
            ['Nilai angka tidak valid (disimpan NULL)', count($badNumbers)],
        ]);

        if ($withoutId) {
            $this->warn('Tanpa ID APKT (dilewati; akan dicoba lagi saat sync berikutnya):');
            $this->table(['Baris', 'Tanggal', 'Penyulang', 'Peralatan'], array_slice($withoutId, 0, 10));
            $this->noteHiddenRows(count($withoutId), 10);
        }
        if ($badDates) {
            $this->warn('Tanggal tidak valid (baris dilewati):');
            $this->table(['Baris', 'ID APKT', 'Tanggal'], array_slice($badDates, 0, 10));
            $this->noteHiddenRows(count($badDates), 10);
        }
        if ($badNumbers) {
            $this->warn('Angka tidak valid (nilai numeriknya menjadi NULL, sumber tidak diubah):');
            $this->table(['Baris', 'Kolom', 'Nilai asli'], array_slice($badNumbers, 0, 10));
            $this->noteHiddenRows(count($badNumbers), 10);
        }

        $invalidIds = array_column($badDates, 1);
        $sourceFingerprint = SourceSnapshotFingerprint::source($records, 'id_gangguan', [
            ...array_map(fn (array $r) => ['TANPA_ID', ...array_slice($r, 1)], $withoutId),
            ...array_map(fn (array $r) => ['TANGGAL', ...array_slice($r, 1)], $badDates),
            ...array_map(fn (array $r) => ['ANGKA', ...array_slice($r, 1)], $badNumbers),
        ]);
        $this->runAttributes['source_fingerprint'] = $sourceFingerprint;
        $this->runAttributes['counts'] = [
            'source_rows_read' => $total,
            'valid' => count($records),
            'invalid' => count($withoutId) + count($badDates),
            'invalid_without_id' => count($withoutId),
            'invalid_date' => count($badDates),
            'invalid_number_values' => count($badNumbers),
            'ambiguous_identities' => 0,
            // Gangguan tidak direferensikan WO/temuan; dampaknya ke pekerjaan aktif tidak langsung.
            'active_work_link' => 'TIDAK_ADA_RELASI',
        ];

        if ($total === 0 || $records === []) {
            $this->error('Tidak ada record valid. PostgreSQL tidak diubah.');

            return self::FAILURE;
        }

        $minValidRatio = (float) config('sps_sync.gangguan.min_valid_ratio', 0.95);
        $policy = [
            // v3: pemeriksaan integritas identitas/error formula ikut menentukan kelayakan apply.
            'contract' => 'gangguan.preview.v3',
            'integrity' => ['min_valid_ratio' => $minValidRatio, 'blockers' => GangguanSourceIntegrity::BLOCKERS],
            'source' => SourceSnapshotFingerprint::sourceIdentity($spreadsheetId, self::RANGE),
            'ulp' => 'SRIBAWONO',
            'drop_guard' => config('sps_sync.gangguan'),
            'decimal_scales' => GangguanSyncDiff::DECIMAL_SCALES,
            'classification_columns' => GangguanSyncDiff::CLASSIFICATION_COLUMNS,
            'ownership_columns' => GangguanSyncDiff::OWNERSHIP_COLUMNS,
        ];
        // Preview mengikat sumber, selisih, keadaan tabel tujuan, dan kebijakan (dihitung ulang di bawah kunci).
        $previewOf = fn (array $diff) => SourceSnapshotFingerprint::preview($sourceFingerprint, $diff,
            SourceSnapshotFingerprint::tableState(DB::table('gangguans'), 'id_gangguan'), $policy);

        try {
            $this->stage = SourceSyncRun::STAGE_SNAPSHOT_GUARD;
            $before = DB::table('gangguans')->count();
            $minExisting = (int) config('sps_sync.gangguan.drop_guard_min_existing', 100);
            $minRatio = (float) config('sps_sync.gangguan.drop_guard_min_ratio', 0.8);
            if ($before >= $minExisting && $total < $before * $minRatio) {
                $this->error('Jumlah sumber turun drastis dibanding PostgreSQL. Sync dihentikan untuk keamanan.');

                return self::FAILURE;
            }
            $diff = GangguanSyncDiff::compare($records, DB::table('gangguans')->cursor(), $invalidIds);
            $integrity = GangguanSourceIntegrity::evaluate($total, $records, $withoutIdDates, $diff,
                $this->existingValues([...array_keys($diff['changed']), ...$diff['missing_from_source']]), $minValidRatio);
            $this->runAttributes['counts'] = array_merge($this->runAttributes['counts'], [
                'integrity_blockers' => implode(',', $integrity['blockers']),
                'valid_ratio' => $integrity['counts']['valid_ratio'],
                'error_cells' => $integrity['counts']['error_cells'],
                'error_transitions' => $integrity['counts']['error_transitions'],
                'new_with_errors' => $integrity['counts']['new_with_errors'],
            ]);
            $this->runAttributes['counts'] += [
                'new' => count($diff['new']),
                'changed' => count($diff['changed']),
                'unchanged' => $diff['unchanged'],
                'classification_changed' => count($diff['classification_changed']),
                'ownership_changed' => count($diff['ownership_changed']),
                'missing_from_source' => count($diff['missing_from_source']),
                'invalid_in_source' => count($diff['invalid_in_source']),
                'needs_review' => count($diff['needs_review']),
            ];
            $this->reportDiff($diff);
            $this->reportIntegrity($integrity, $minValidRatio);
            if ($integrity['blockers'] !== []) {
                if ($dryRun || $this->isControlledApply() || config('sps_sync.gangguan.integrity_blocks_unpreviewed')) {
                    // Diagnostik tetap tampil; tanpa fingerprint agar snapshot ini tidak dapat disetujui untuk apply.
                    $this->error('SNAPSHOT SUMBER DITOLAK untuk apply terkendali: '.implode(', ', $integrity['blockers'])
                        .'. Perbaiki sumber lalu jalankan dry-run baru. PostgreSQL tidak diubah.');

                    return self::FAILURE;
                }
                // Jalur cron lama tanpa preview: perilaku tidak diubah diam-diam (lihat sps_sync.gangguan.integrity_blocks_unpreviewed).
                $this->warn('PERINGATAN integritas sumber (jalur tanpa preview, perilaku lama dipertahankan): '.implode(', ', $integrity['blockers']).'.');
            }
            $preview = $previewOf($diff);
            $this->runAttributes['preview_fingerprint'] = $preview;
            $this->line('PREVIEW_FINGERPRINT='.$preview);
            if ($dryRun) {
                $this->info('DRY RUN BERHASIL. PostgreSQL tidak diubah. Untuk menerapkan tepat selisih ini: gangguan:sync --preview='.$preview);

                return self::SUCCESS;
            }
            if (! $this->approvalAllowsApply($preview)) {
                return self::FAILURE;
            }

            $updatedColumns = array_values(array_diff(array_keys($records[0]), ['id_gangguan', 'created_at']));
            $applied = $this->applyLocked(SourceSyncRun::SOURCE_GANGGUAN,
                fn () => $previewOf(GangguanSyncDiff::compare($records, DB::table('gangguans')->cursor(), $invalidIds)),
                function () use ($records, $updatedColumns): void {
                    foreach (array_chunk($records, 200) as $batch) {
                        DB::table('gangguans')->upsert($batch, ['id_gangguan'], $updatedColumns);
                    }
                });
            if (! $applied) {
                return self::FAILURE;
            }
            $after = DB::table('gangguans')->count();
            $this->info("SYNC BERHASIL. Total PostgreSQL: {$after}; bertambah: ".($after - $before).'.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            return $this->failureAfterAttempt($e, 'Sync');
        }
    }

    /** Selisih terhadap PostgreSQL sebelum upsert; tidak ada baris yang dihapus. */
    private function reportDiff(array $diff): void
    {
        $this->table(['Selisih terhadap PostgreSQL', 'Jumlah'], [
            ['Baru', count($diff['new'])],
            ['Berubah isi', count($diff['changed'])],
            ['  di antaranya klasifikasi penyebab berubah', count($diff['classification_changed'])],
            ['  di antaranya penyulang/lokasi berubah', count($diff['ownership_changed'])],
            ['Tidak berubah', $diff['unchanged']],
            ['Ada di PostgreSQL, hilang dari sumber (tetap disimpan)', count($diff['missing_from_source'])],
            ['Ada di PostgreSQL, baris sumbernya tidak valid (tidak diperbarui)', count($diff['invalid_in_source'])],
            ['Perlu tinjauan Admin', count($diff['needs_review'])],
        ]);
        $sample = array_slice($diff['classification_changed'], 0, 10);
        if ($sample !== []) {
            $this->warn('Klasifikasi berubah (ID APKT | kolom): '.implode('; ', array_map(fn (string $id) => $id.' | '.implode(',', $diff['changed'][$id]), $sample)));
            $this->noteHiddenRows(count($diff['classification_changed']), 10);
        }
        if ($diff['missing_from_source'] !== []) {
            $this->warn('Hilang dari sumber (tidak dihapus): '.implode(', ', array_slice($diff['missing_from_source'], 0, 10)));
            $this->noteHiddenRows(count($diff['missing_from_source']), 10);
        }
    }

    /**
     * Nilai PostgreSQL untuk ID tertentu (pembanding error formula dan periode identitas hilang).
     *
     * @param  array<int, string>  $ids
     * @return array<string, array<string, mixed>>
     */
    private function existingValues(array $ids): array
    {
        $values = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            foreach (DB::table('gangguans')->whereIn('id_gangguan', $chunk)->get() as $row) {
                $values[(string) $row->id_gangguan] = (array) $row;
            }
        }

        return $values;
    }

    /** Diagnostik integritas identitas dan error formula; tampil juga saat snapshot ditolak. */
    private function reportIntegrity(array $integrity, float $minValidRatio): void
    {
        $c = $integrity['counts'];
        $this->table(['Integritas sumber', 'Nilai'], [
            ['Baris sumber ULP', $c['source_rows']],
            ['Record ber-ID valid', $c['valid_records']],
            ['Rasio valid / baris sumber (minimum '.$minValidRatio.')', $c['valid_ratio']],
            ['Baris tanpa ID APKT', $c['without_id']],
            ['ID di PostgreSQL tidak ditemukan di sumber', $c['missing_identities']],
            ['ID di PostgreSQL dengan baris sumber tidak valid', $c['invalid_known_identities']],
            ['Sel berisi error spreadsheet (record valid)', $c['error_cells']],
            ['Nilai PostgreSQL akan diganti error formula', $c['error_transitions']],
            ['Record baru berisi error formula', $c['new_with_errors']],
        ]);
        $months = fn (array $m) => implode(', ', array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($m), $m));
        if ($integrity['missing_by_month'] !== []) {
            $this->warn('ID hilang per bulan kejadian: '.$months($integrity['missing_by_month']));
        }
        if ($integrity['without_id_by_month'] !== []) {
            $this->warn('Baris tanpa ID APKT per bulan: '.$months($integrity['without_id_by_month']));
        }
        if ($integrity['error_cells_by_code'] !== []) {
            $this->warn('Error spreadsheet per kode: '.$months($integrity['error_cells_by_code']));
        }
        foreach (array_slice($integrity['error_transitions'], 0, 10) as $t) {
            $this->warn("Error formula: {$t['id_gangguan']} | {$t['column']} | {$t['kind']} | {$t['error_code']}");
        }
        $this->noteHiddenRows(count($integrity['error_transitions']), 10);
        $this->line('INTEGRITY_BLOCKERS='.($integrity['blockers'] === [] ? 'NONE' : implode(',', $integrity['blockers'])));
    }

    private function noteHiddenRows(int $total, int $shown): void
    {
        if ($total > $shown) {
            $this->line(' … dan '.($total - $shown).' baris lainnya (tidak ditampilkan)');
        }
    }

    private function text(array $row, int $index): ?string
    {
        $value = trim((string) ($row[$index] ?? ''));

        return $value === '' ? null : $value;
    }

    private function dateValue(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            $days = (int) floor($value);
            if ($days < 40000 || $days > 80000) {
                return null;
            }

            return (new \DateTimeImmutable('1899-12-30', new \DateTimeZone('UTC')))
                ->modify("+{$days} days")->format('Y-m-d');
        }
        $s = trim((string) $value);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $s, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]) : null;
        }
        if (preg_match('/^(\d{1,2})[\/-](\d{1,2})[\/-](\d{4})$/', $s, $m)) {
            return checkdate((int) $m[2], (int) $m[1], (int) $m[3]) ? sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]) : null;
        }
        if (! preg_match('/^(\d{1,2})\s+([[:alpha:]]+)\s+(\d{4})$/u', $s, $m)) {
            return null;
        }
        $months = [
            'jan' => 'Jan', 'feb' => 'Feb', 'mar' => 'Mar', 'apr' => 'Apr',
            'mei' => 'May', 'may' => 'May', 'jun' => 'Jun', 'jul' => 'Jul',
            'agu' => 'Aug', 'aug' => 'Aug', 'sep' => 'Sep', 'okt' => 'Oct',
            'oct' => 'Oct', 'nov' => 'Nov', 'des' => 'Dec', 'dec' => 'Dec',
        ];
        $month = $months[strtolower($m[2])] ?? null;
        if ($month === null) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!j M Y', "{$m[1]} {$month} {$m[3]}");

        return $date === false ? null : $date->format('Y-m-d');
    }

    private function timeValue(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            $fraction = $value - floor($value);
            $seconds = ((int) round($fraction * 86400)) % 86400;

            return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
        }
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private function decimalValue(mixed $value, string $field, int $row, array &$issues): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        $raw = trim((string) $value);
        $s = str_replace(["\xc2\xa0", ' '], '', $raw);
        if (preg_match('/^-?\d{1,3}(?:\.\d{3})+,\d+$/', $s)) {
            $s = str_replace(',', '.', str_replace('.', '', $s));
        } elseif (preg_match('/^-?\d{1,3}(?:,\d{3})+\.\d+$/', $s)) {
            $s = str_replace(',', '', $s);
        } elseif (preg_match('/^-?\d+,\d+$/', $s)) {
            $s = str_replace(',', '.', $s);
        }
        if (is_numeric($s)) {
            return $s;
        }
        $issues[] = [$row, $field, $raw];

        return null;
    }
}
