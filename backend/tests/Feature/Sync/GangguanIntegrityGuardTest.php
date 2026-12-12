<?php

namespace Tests\Feature\Sync;

use App\Models\SourceSyncRun;
use App\Services\GoogleSheetValues;
use App\Services\Sync\GangguanSourceIntegrity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * Penahan integritas gangguan:sync (hotfix preview 11 Des 2026): ID APKT lama yang dikosongkan di
 * sumber, rasio record valid, dan teks error formula tidak boleh lolos apply terkendali. Sumber
 * sintetis; Google Sheets dipalsukan; SQLite in-memory.
 */
class GangguanIntegrityGuardTest extends TestCase
{
    use RefreshDatabase;

    private const RANGE = "'GANGGUAN_PUSAT_IMPORT'!A1:CY";

    private const SEP = 46280; // 2026-09-15

    private const OCT = 46300; // 2026-10-05

    private const DEC = 46361; // 2026-12-05

    private string $credentialsPath;

    /** @var array<int, array<int, mixed>> */
    private array $rows = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->credentialsPath = tempnam(sys_get_temp_dir(), 'sync-cred');
        file_put_contents($this->credentialsPath, '{}');
        config(['services.google_sheets.credentials_path' => $this->credentialsPath, 'services.google_sheets.spreadsheet_id' => 'sheet-test']);
        $test = $this;
        $this->app->instance(GoogleSheetValues::class, new class($test) extends GoogleSheetValues
        {
            public function __construct(private GangguanIntegrityGuardTest $test) {}

            public function get(string $credentialsPath, string $spreadsheetId, string $range, array $params = []): array
            {
                return $this->test->sheet();
            }
        });
    }

    protected function tearDown(): void
    {
        @unlink($this->credentialsPath);
        parent::tearDown();
    }

    public function sheet(): array
    {
        return $this->rows;
    }

    public function test_october_identity_loss_is_rejected_for_controlled_apply_with_diagnostics(): void
    {
        // PostgreSQL: 10 kejadian September + 10 Oktober, semuanya ber-ID.
        $this->rows = $this->sheetOf([...$this->events('S', 10, self::SEP), ...$this->events('O', 10, self::OCT)]);
        $this->assertSame(0, $this->sync(['--preview' => $this->preview()])[0]);
        $snapshot = $this->tableSnapshot();

        // Sumber terbaru: ID Oktober dikosongkan, 2 kejadian baru tanpa penyebab, satu nilai menjadi #REF!.
        $sep = $this->events('S', 10, self::SEP);
        $sep[0]['kategori'] = '#REF! (Source contains an error. Check the source document to resolve.)';
        $this->rows = $this->sheetOf([...$sep, ...$this->events('', 10, self::OCT), ...$this->events('D', 2, self::DEC, cause: '')]);

        [$code, $output] = $this->sync(['--dry-run' => true]);
        $this->assertSame(1, $code, $output);
        $this->assertStringNotContainsString('PREVIEW_FINGERPRINT=', $output, 'Snapshot yang ditahan tidak boleh menghasilkan fingerprint yang dapat disetujui.');
        $this->assertStringContainsString('INTEGRITY_BLOCKERS=MISSING_IDENTITIES,VALID_RATIO_BELOW_MIN,FORMULA_ERROR_INTRODUCED', $output);
        $this->assertStringContainsString('ID hilang per bulan kejadian: 2026-10: 10', $output);
        $this->assertStringContainsString('Baris tanpa ID APKT per bulan: 2026-10: 10', $output);
        $this->assertStringContainsString('S1 | kategori_proteksi_pusat | VALID_TO_ERROR | #REF!', $output);
        $this->assertStringContainsString('SNAPSHOT SUMBER DITOLAK', $output);

        $run = SourceSyncRun::query()->latest('id')->first();
        $this->assertSame(SourceSyncRun::MODE_DRY_RUN, $run->mode);
        $this->assertSame(SourceSyncRun::STATUS_FAILED, $run->status);
        $this->assertSame(SourceSyncRun::STAGE_SNAPSHOT_GUARD, $run->failure_stage);
        $this->assertNull($run->preview_fingerprint);
        $counts = is_array($run->counts) ? $run->counts : json_decode((string) $run->counts, true);
        $this->assertSame(10, $counts['missing_from_source']);
        $this->assertSame(10, $counts['invalid_without_id']);
        $this->assertSame(1, $counts['error_transitions']);

        // Apply terkendali dengan fingerprint apa pun ditolak sebelum menulis.
        [$code, $output] = $this->sync(['--preview' => str_repeat('a', 64)]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('SNAPSHOT SUMBER DITOLAK', $output);
        config(['sps_sync.require_approved_preview' => true]);
        $this->assertSame(1, $this->sync()[0]);

        // Data lama dipertahankan utuh: tidak ada kejadian dihapus, label tidak diisi, ID tidak dibuat.
        $this->assertSame($snapshot, $this->tableSnapshot());
        $this->assertSame(20, DB::table('gangguans')->count());
    }

    public function test_formula_error_replacing_an_existing_error_text_is_also_held(): void
    {
        $events = $this->events('S', 3, self::SEP);
        $events[0]['kategori'] = '#REF! ()';
        $this->rows = $this->sheetOf($events);
        // Keadaan lama (seperti PostgreSQL saat ini): teks error sudah tersimpan lewat jalur cron lama.
        $this->assertSame(0, $this->sync()[0]);

        $events[0]['kategori'] = '#REF! (Source contains an error. Check the source document to resolve.)';
        $this->rows = $this->sheetOf($events);
        [$code, $output] = $this->sync(['--dry-run' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('INTEGRITY_BLOCKERS=FORMULA_ERROR_INTRODUCED', $output);
        $this->assertStringContainsString('S1 | kategori_proteksi_pusat | ERROR_TO_ERROR | #REF!', $output);
        $this->assertSame('#REF! ()', DB::table('gangguans')->where('id_gangguan', 'S1')->value('kategori_proteksi_pusat'));
    }

    public function test_new_record_carrying_a_spreadsheet_error_is_held(): void
    {
        $events = $this->events('S', 3, self::SEP);
        $events[2]['penyulang'] = '#N/A';
        $this->rows = $this->sheetOf($events);

        [$code, $output] = $this->sync(['--dry-run' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('INTEGRITY_BLOCKERS=NEW_RECORD_FORMULA_ERROR', $output);
        $this->assertSame(0, DB::table('gangguans')->count());
    }

    public function test_empty_cause_and_a_few_rows_without_id_are_not_integrity_anomalies(): void
    {
        $this->rows = $this->sheetOf($this->events('S', 30, self::SEP));
        $this->assertSame(0, $this->sync(['--preview' => $this->preview()])[0]);

        // Kejadian baru belum berlabel dan satu kejadian belum mendapat ID APKT: rasio 31/32 >= 0,95.
        $this->rows = $this->sheetOf([...$this->events('S', 30, self::SEP), ...$this->events('D', 1, self::DEC, cause: ''), ...$this->events('', 1, self::DEC)]);
        [$code, $output] = $this->sync(['--dry-run' => true]);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('INTEGRITY_BLOCKERS=NONE', $output);

        $this->assertSame(0, $this->sync(['--preview' => $this->preview()])[0]);
        $this->assertSame(31, DB::table('gangguans')->count());
        $this->assertNull(DB::table('gangguans')->where('id_gangguan', 'D1')->value('penyebab'));
    }

    public function test_legacy_cron_path_keeps_its_behaviour_unless_the_documented_policy_is_enabled(): void
    {
        $this->rows = $this->sheetOf([...$this->events('S', 5, self::SEP), ...$this->events('O', 5, self::OCT)]);
        $this->assertSame(0, $this->sync()[0]);
        $this->rows = $this->sheetOf([...$this->events('S', 5, self::SEP), ...$this->events('', 5, self::OCT), ...$this->events('D', 1, self::DEC)]);

        config(['sps_sync.gangguan.integrity_blocks_unpreviewed' => true]);
        [$code, $output] = $this->sync();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('SNAPSHOT SUMBER DITOLAK', $output);
        $this->assertSame(10, DB::table('gangguans')->count());

        config(['sps_sync.gangguan.integrity_blocks_unpreviewed' => false]);
        [$code, $output] = $this->sync();
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('PERINGATAN integritas sumber', $output);
        $this->assertSame(11, DB::table('gangguans')->count(), 'Kejadian lama tetap disimpan; tidak ada yang dihapus.');
    }

    public function test_spreadsheet_error_detection(): void
    {
        foreach (['#REF!', '#REF! (Source contains an error.)', '#N/A', '#VALUE!', '#DIV/0!', '#NAME?', '#NUM!', '#NULL!', '#ERROR!', ' #ref!'] as $v) {
            $this->assertNotNull(GangguanSourceIntegrity::errorCode($v), $v);
        }
        foreach (['', 'BINATANG', '#12', 'REF!', null, 12.5, 'Tiang #REF!'] as $v) {
            $this->assertNull(GangguanSourceIntegrity::errorCode($v), var_export($v, true));
        }
    }

    private function preview(): string
    {
        [$code, $output] = $this->sync(['--dry-run' => true]);
        $this->assertSame(0, $code, $output);
        $this->assertSame(1, preg_match('/^PREVIEW_FINGERPRINT=([0-9a-f]{64})\r?$/m', $output, $m));

        return $m[1];
    }

    /** @return array{0: int, 1: string} */
    private function sync(array $args = []): array
    {
        $output = new BufferedOutput;
        $code = Artisan::call('gangguan:sync', $args, $output);

        return [$code, $output->fetch()];
    }

    private function tableSnapshot(): array
    {
        return DB::table('gangguans')->orderBy('id_gangguan')->get()->map(fn ($r) => (array) $r)->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function events(string $prefix, int $count, int $serial, string $cause = 'BINATANG'): array
    {
        $events = [];
        for ($i = 1; $i <= $count; $i++) {
            $events[] = ['id' => $prefix === '' ? '' : $prefix.$i, 'date' => $serial, 'penyulang' => 'REOG', 'peralatan' => 'REC '.$prefix.$i, 'cause' => $cause, 'kategori' => 'TEMPORER'];
        }

        return $events;
    }

    /** @param  array<int, array<string, mixed>>  $events */
    private function sheetOf(array $events): array
    {
        $header = array_fill(0, 103, '');
        foreach ([0 => 'Penyulang', 2 => 'ULP Koreksi', 3 => 'Tanggal', 25 => 'No: Transaksi APKT', 51 => 'NoTi',
            79 => 'FOTO CORRECTIVE', 80 => 'FOTO GANGGUAN', 91 => 'HEWAN', 96 => 'ENS APKT', 98 => 'KEYPOINT TERGANGGU'] as $index => $name) {
            $header[$index] = $name;
        }
        $rows = [$header];
        foreach ($events as $e) {
            $row = array_fill(0, 103, '');
            [$row[0], $row[1], $row[2], $row[3], $row[6], $row[25], $row[31]] = [$e['penyulang'], $e['peralatan'], 'SRIBAWONO', $e['date'], $e['cause'], $e['id'], $e['kategori']];
            $rows[] = $row;
        }

        return $rows;
    }
}
