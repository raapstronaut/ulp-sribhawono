<?php

namespace Tests\Feature\Sync;

use App\Services\GoogleSheetValues;
use App\Services\Sync\GangguanSyncDiff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * Sprint 08: pratinjau dan pengaman sync SPS. Fixture sintetis; tanpa koneksi SPS.
 * Pratinjau tidak boleh menulis; sync tidak pernah menghapus baris yang hilang dari sumber.
 */
class SyncSafetyPreviewTest extends TestCase
{
    use RefreshDatabase;

    private const GANGGUAN_RANGE = "'GANGGUAN_PUSAT_IMPORT'!A1:CY";

    private const APKUK_RANGE = "'APKUK_RAW'!A1:L";

    private string $credentialsPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->credentialsPath = tempnam(sys_get_temp_dir(), 'sync-cred');
        file_put_contents($this->credentialsPath, '{}');
        config(['services.google_sheets.credentials_path' => $this->credentialsPath, 'services.google_sheets.spreadsheet_id' => 'sheet-test']);
    }

    protected function tearDown(): void
    {
        @unlink($this->credentialsPath);
        parent::tearDown();
    }

    public function test_gangguan_diff_separates_new_changed_unchanged_missing_and_classification(): void
    {
        $existing = [
            ['id_gangguan' => 'A', 'penyulang' => 'REOG', 'penyebab' => 'POHON', 'lama_padam_menit' => '12.50', 'tanggal_kejadian' => '2026-10-01 00:00:00', 'last_synced_at' => '2026-01-01'],
            ['id_gangguan' => 'B', 'penyulang' => 'REOG', 'penyebab' => 'HEWAN', 'lama_padam_menit' => null, 'tanggal_kejadian' => '2026-10-02', 'last_synced_at' => '2026-01-01'],
            ['id_gangguan' => 'C', 'penyulang' => 'REOG', 'penyebab' => 'POHON', 'lama_padam_menit' => '5', 'tanggal_kejadian' => '2026-10-03', 'last_synced_at' => '2026-01-01'],
            ['id_gangguan' => 'D', 'penyulang' => 'REOG', 'penyebab' => null, 'lama_padam_menit' => null, 'tanggal_kejadian' => '2026-10-04', 'last_synced_at' => '2026-01-01'],
        ];
        $records = [
            ['id_gangguan' => 'A', 'penyulang' => 'REOG', 'penyebab' => 'POHON', 'lama_padam_menit' => '12.5', 'tanggal_kejadian' => '2026-10-01', 'last_synced_at' => '2026-12-11'],
            ['id_gangguan' => 'B', 'penyulang' => 'REOG', 'penyebab' => 'LAYANG-LAYANG', 'lama_padam_menit' => null, 'tanggal_kejadian' => '2026-10-02', 'last_synced_at' => '2026-12-11'],
            ['id_gangguan' => 'C', 'penyulang' => 'KECAK', 'penyebab' => 'POHON', 'lama_padam_menit' => '5', 'tanggal_kejadian' => '2026-10-03', 'last_synced_at' => '2026-12-11'],
            ['id_gangguan' => 'E', 'penyulang' => 'REOG', 'penyebab' => null, 'lama_padam_menit' => null, 'tanggal_kejadian' => '2026-10-05', 'last_synced_at' => '2026-12-11'],
        ];

        $diff = GangguanSyncDiff::compare($records, $existing);

        $this->assertSame(['E'], $diff['new']);
        $this->assertSame(1, $diff['unchanged']); // A: hanya format angka/tanggal dan last_synced_at
        $this->assertSame(['B' => ['penyebab'], 'C' => ['penyulang']], $diff['changed']);
        $this->assertSame(['B'], $diff['classification_changed']);
        $this->assertSame(['C'], $diff['ownership_changed']);
        $this->assertSame(['D'], $diff['missing_from_source']);
        $this->assertEqualsCanonicalizing(['B', 'C', 'D'], $diff['needs_review']);
    }

    public function test_gangguan_diff_normalizes_by_column_type_and_separates_invalid_from_missing(): void
    {
        $base = ['penyulang' => 'REOG', 'tanggal_kejadian' => '2026-10-01'];
        $existing = [
            ['id_gangguan' => 'KODE'] + $base + ['kode_gangguan' => '07', 'no_tiang' => '0012', 'lama_padam_menit' => '12.50000000'],
            ['id_gangguan' => 'SKALA'] + $base + ['kode_gangguan' => 'X', 'no_tiang' => null, 'lama_padam_menit' => '1.12345679'],
            ['id_gangguan' => 'SAMA'] + $base + ['kode_gangguan' => 'X', 'no_tiang' => null, 'lama_padam_menit' => '-0.00000000'],
            ['id_gangguan' => 'RUSAK'] + $base + ['kode_gangguan' => 'X', 'no_tiang' => null, 'lama_padam_menit' => null],
            ['id_gangguan' => 'HILANG'] + $base + ['kode_gangguan' => 'X', 'no_tiang' => null, 'lama_padam_menit' => null],
        ];
        $records = [
            // Kode dan tiang adalah teks: "7" ≠ "07", "12" ≠ "0012"; 12.5 sama dengan 12.50000000.
            ['id_gangguan' => 'KODE'] + $base + ['kode_gangguan' => '7', 'no_tiang' => '12', 'lama_padam_menit' => '12.5'],
            // Lebih banyak digit dari skala 8: dibandingkan setelah dibulatkan seperti DB.
            ['id_gangguan' => 'SKALA'] + $base + ['kode_gangguan' => 'X', 'no_tiang' => null, 'lama_padam_menit' => '1.123456789'],
            ['id_gangguan' => 'SAMA'] + $base + ['kode_gangguan' => 'X', 'no_tiang' => null, 'lama_padam_menit' => '0'],
        ];

        $diff = GangguanSyncDiff::compare($records, $existing, ['RUSAK']);

        $this->assertSame(['KODE' => ['kode_gangguan', 'no_tiang']], $diff['changed']);
        $this->assertSame(2, $diff['unchanged']);
        $this->assertSame(['HILANG'], $diff['missing_from_source']);
        $this->assertSame(['RUSAK'], $diff['invalid_in_source']);
        $this->assertContains('RUSAK', $diff['needs_review']);
        $this->assertSame('12.5', GangguanSyncDiff::normalize('lama_padam_menit', '12.50000000'));
        $this->assertSame('07', GangguanSyncDiff::normalize('kode_gangguan', ' 07 '));
    }

    public function test_gangguan_dry_run_reports_diff_and_writes_nothing(): void
    {
        $this->seedGangguan(['APKT-1' => 'POHON', 'APKT-9' => 'HEWAN']);
        $before = DB::table('gangguans')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->fakeSheets([self::GANGGUAN_RANGE => $this->gangguanRows(['APKT-1' => 'LAYANG', 'APKT-2' => 'POHON'])]);

        [$code, $output] = $this->runSync('gangguan:sync', ['--dry-run' => true]);

        // APKT-9 hilang dari sumber: diagnostik tetap lengkap, tetapi snapshot ditahan (exit 1, tanpa fingerprint).
        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('INTEGRITY_BLOCKERS=MISSING_IDENTITIES', $output);
        $this->assertStringNotContainsString('PREVIEW_FINGERPRINT=', $output);
        $this->assertMatchesRegularExpression('/Baru\s*\|\s*1/', $output);
        $this->assertMatchesRegularExpression('/klasifikasi penyebab berubah\s*\|\s*1/', $output);
        $this->assertMatchesRegularExpression('/hilang dari sumber \(tetap disimpan\)\s*\|\s*1/', $output);
        $this->assertStringContainsString('Hilang dari sumber (tidak dihapus): APKT-9', $output);
        $this->assertSame($before, DB::table('gangguans')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
    }

    public function test_gangguan_real_sync_never_deletes_rows_missing_from_source(): void
    {
        $this->seedGangguan(['APKT-9' => 'HEWAN']);
        $this->fakeSheets([self::GANGGUAN_RANGE => $this->gangguanRows(['APKT-1' => 'POHON'])]);

        [$code, $output] = $this->runSync('gangguan:sync');

        $this->assertSame(0, $code, $output);
        $this->assertSame(['APKT-1', 'APKT-9'], DB::table('gangguans')->orderBy('id_gangguan')->pluck('id_gangguan')->all());
        $this->assertSame('HEWAN', DB::table('gangguans')->where('id_gangguan', 'APKT-9')->value('penyebab'));
    }

    public function test_gangguan_empty_source_header_change_and_duplicates_abort_without_writes(): void
    {
        $this->seedGangguan(['APKT-9' => 'HEWAN']);
        $header = $this->gangguanRows([])[0];

        $changedHeader = $this->gangguanRows(['APKT-1' => 'POHON']);
        $changedHeader[0][25] = 'No Transaksi';
        $duplicate = $this->gangguanRows(['APKT-1' => 'POHON']);
        $duplicate[] = $duplicate[1];

        foreach (['kosong (koneksi/impor gagal)' => [], 'header saja' => [$header], 'header berubah' => $changedHeader, 'ID ganda' => $duplicate] as $case => $rows) {
            $this->fakeSheets([self::GANGGUAN_RANGE => $rows]);
            [$code, $output] = $this->runSync('gangguan:sync');
            $this->assertSame(1, $code, $case.': '.$output);
            $this->assertSame(['APKT-9'], DB::table('gangguans')->pluck('id_gangguan')->all(), $case);
        }
    }

    public function test_apkuk_dry_run_prints_work_impact_and_writes_nothing(): void
    {
        $this->fakeSheets([self::APKUK_RANGE => $this->apkukRows(2800)]);

        [$code, $output] = $this->runSync('apkuk:sync', ['--dry-run' => true]);

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Dampak terhadap pekerjaan (perlu tinjauan Admin)', $output);
        $this->assertSame(0, DB::table('apkuks')->count());
        $this->assertSame(0, DB::table('apkuk_sync_runs')->count());
    }

    /** @param  array<string, string>  $causes */
    private function seedGangguan(array $causes): void
    {
        foreach ($causes as $id => $cause) {
            DB::table('gangguans')->insert(['id_gangguan' => $id, 'tanggal_kejadian' => '2025-10-21', 'penyulang' => 'REOG', 'ulp' => 'SRIBAWONO',
                'peralatan' => 'REC TEST', 'penyebab' => $cause, 'sumber_data' => 'PLN_PUSAT', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** @param  array<string, array<int, mixed>|\Throwable>  $byRange */
    private function fakeSheets(array $byRange): void
    {
        $this->app->instance(GoogleSheetValues::class, new class($byRange) extends GoogleSheetValues
        {
            public function __construct(private array $byRange) {}

            public function get(string $credentialsPath, string $spreadsheetId, string $range, array $params = []): array
            {
                $value = $this->byRange[$range] ?? [];
                if ($value instanceof \Throwable) {
                    throw $value;
                }

                return $value;
            }
        });
    }

    /** @return array{0: int, 1: string} */
    private function runSync(string $command, array $args = []): array
    {
        $output = new BufferedOutput;
        $code = Artisan::call($command, $args, $output);

        return [$code, $output->fetch()];
    }

    /** @param  array<string, string>  $causes  ID APKT => penyebab */
    private function gangguanRows(array $causes): array
    {
        $header = array_fill(0, 103, '');
        foreach ([0 => 'Penyulang', 2 => 'ULP Koreksi', 3 => 'Tanggal', 25 => 'No: Transaksi APKT', 51 => 'NoTi',
            79 => 'FOTO CORRECTIVE', 80 => 'FOTO GANGGUAN', 91 => 'HEWAN', 96 => 'ENS APKT', 98 => 'KEYPOINT TERGANGGU'] as $index => $name) {
            $header[$index] = $name;
        }
        $rows = [$header];
        foreach ($causes as $id => $cause) {
            $row = array_fill(0, 103, '');
            [$row[0], $row[1], $row[2], $row[3], $row[6], $row[25]] = ['REOG', 'REC TEST', 'SRIBAWONO', 45950, $cause, $id];
            $rows[] = $row;
        }

        return $rows;
    }

    private function apkukRows(int $count): array
    {
        $rows = [['ID', 'Tanggal', 'Petugas', 'Penyulang', 'Section', 'No. Tiang/Gardu', 'Naik Dari', 'Terpasang bh', 'Kurang bh', 'Status', 'Koordinat', 'Foto']];
        foreach (range(1, $count) as $i) {
            $rows[] = ["A{$i}", 45950, 'Petugas', 'REOG', 'SEC 1', sprintf('F.REOG.%06d', $i), 'TR', 1, 2, 'BELUM EKSEKUSI', '-5.2,105.7', null];
        }

        return $rows;
    }
}
