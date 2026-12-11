<?php

namespace Tests\Feature\Sync;

use App\Models\ApkukSyncRun as ApkukSyncRunModel;
use App\Models\SourceSyncRun;
use App\Services\GoogleSheetValues;
use App\Services\Ops\SyncReadiness;
use App\Services\Sync\SourceSnapshotFingerprint;
use App\Services\Sync\SyncErrorSanitizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * Run log gangguan:sync / keypoint:sync (source_sync_runs) dan pengikatan preview dry-run ke snapshot
 * sumber. Google Sheets dipalsukan; data sintetis di SQLite in-memory.
 */
class SourceSyncRunTest extends TestCase
{
    use RefreshDatabase;

    private const GANGGUAN_RANGE = "'GANGGUAN_PUSAT_IMPORT'!A1:CY";

    private const KEYPOINT_RANGE = "'KEYPOINT_RAW'!A1:E";

    private const APKUK_RANGE = "'APKUK_RAW'!A1:L";

    private string $credentialsPath;

    /** @var array<string, mixed> */
    private array $sheets = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->credentialsPath = tempnam(sys_get_temp_dir(), 'sync-cred');
        file_put_contents($this->credentialsPath, '{}');
        config(['services.google_sheets.credentials_path' => $this->credentialsPath, 'services.google_sheets.spreadsheet_id' => 'sheet-test']);
        $test = $this;
        $this->app->instance(GoogleSheetValues::class, new class($test) extends GoogleSheetValues
        {
            public function __construct(private SourceSyncRunTest $test) {}

            public function get(string $credentialsPath, string $spreadsheetId, string $range, array $params = []): array
            {
                $value = $this->test->sheet($range);
                if ($value instanceof \Throwable) {
                    throw $value;
                }

                return $value;
            }
        });
    }

    protected function tearDown(): void
    {
        @unlink($this->credentialsPath);
        parent::tearDown();
    }

    public function sheet(string $range): mixed
    {
        return $this->sheets[$range] ?? [];
    }

    public function test_gangguan_dry_run_is_logged_as_dry_run_and_writes_no_business_data(): void
    {
        $this->sheets[self::GANGGUAN_RANGE] = $this->gangguanRows(['G1' => 'POHON', 'G2' => 'HEWAN', 'G3' => 'PETIR']);

        [$code, $output] = $this->runSync('gangguan:sync', ['--dry-run' => true]);

        $this->assertSame(0, $code);
        $this->assertSame(0, DB::table('gangguans')->count());
        $run = SourceSyncRun::sole();
        $this->assertSame(['GANGGUAN', 'DRY_RUN', 'DRY_RUN'], [$run->source, $run->mode, $run->status]);
        $this->assertNull($run->failure_stage);
        $this->assertNotNull($run->finished_at);
        $this->assertNotNull($run->source_observed_at);
        $this->assertSame(3, $run->counts['valid']);
        $this->assertSame(3, $run->counts['new']);
        $this->assertSame(0, $run->counts['invalid']);
        $this->assertSame('TIDAK_ADA_RELASI', $run->counts['active_work_link']);
        $this->assertTrue(SourceSnapshotFingerprint::isFingerprint($run->source_fingerprint));
        $this->assertStringContainsString('PREVIEW_FINGERPRINT='.$run->preview_fingerprint, $output);
    }

    public function test_gangguan_apply_with_the_approved_preview_succeeds_and_records_it(): void
    {
        $this->sheets[self::GANGGUAN_RANGE] = $this->gangguanRows(['G1' => 'POHON', 'G2' => 'HEWAN']);
        $preview = $this->previewOf('gangguan:sync');

        [$code] = $this->runSync('gangguan:sync', ['--preview' => $preview]);

        $this->assertSame(0, $code);
        $this->assertSame(2, DB::table('gangguans')->count());
        $run = SourceSyncRun::query()->where('mode', 'APPLY')->sole();
        $this->assertSame('SUCCESS', $run->status);
        $this->assertSame($preview, $run->approved_preview);
        $this->assertSame($preview, $run->preview_fingerprint);
    }

    public function test_gangguan_source_change_after_preview_requires_a_new_preview(): void
    {
        $this->sheets[self::GANGGUAN_RANGE] = $this->gangguanRows(['G1' => 'POHON', 'G2' => 'HEWAN']);
        $preview = $this->previewOf('gangguan:sync');
        // Sumber berubah setelah preview disetujui: satu penyebab berubah.
        $this->sheets[self::GANGGUAN_RANGE] = $this->gangguanRows(['G1' => 'POHON', 'G2' => 'LAYANG-LAYANG']);

        [$code, $output] = $this->runSync('gangguan:sync', ['--preview' => $preview]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Jalankan dry-run baru', $output);
        $this->assertSame(0, DB::table('gangguans')->count());
        $run = SourceSyncRun::query()->where('mode', 'APPLY')->sole();
        $this->assertSame(['FAILED', 'PREVIEW_BINDING'], [$run->status, $run->failure_stage]);
        $this->assertNotSame($preview, $run->preview_fingerprint);
    }

    public function test_gangguan_target_change_after_preview_requires_a_new_preview(): void
    {
        $this->sheets[self::GANGGUAN_RANGE] = $this->gangguanRows(['G1' => 'POHON', 'G2' => 'HEWAN']);
        $preview = $this->previewOf('gangguan:sync');
        $this->runSync('gangguan:sync'); // penulis lain menerapkan sumber yang sama lebih dulu

        [$code] = $this->runSync('gangguan:sync', ['--preview' => $preview]);

        $this->assertSame(1, $code);
        $this->assertSame('PREVIEW_BINDING', SourceSyncRun::query()->latest('id')->first()->failure_stage);
    }

    public function test_malformed_preview_and_required_preview_fail_closed_without_writes(): void
    {
        $this->sheets[self::GANGGUAN_RANGE] = $this->gangguanRows(['G1' => 'POHON']);

        [$code] = $this->runSync('gangguan:sync', ['--preview' => 'bukan-fingerprint']);
        $this->assertSame(1, $code);
        $this->assertSame('PREVIEW_BINDING', SourceSyncRun::query()->latest('id')->first()->failure_stage);
        $this->assertNull(SourceSyncRun::query()->latest('id')->first()->approved_preview);

        config(['sps_sync.require_approved_preview' => true]);
        [$code, $output] = $this->runSync('gangguan:sync');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('SPS_SYNC_REQUIRE_PREVIEW', $output);
        $this->assertSame('PREVIEW_BINDING', SourceSyncRun::query()->latest('id')->first()->failure_stage);
        $this->assertSame(0, DB::table('gangguans')->count());

        // Dry-run tetap boleh tanpa preview walau wajib preview.
        $this->assertSame(0, $this->runSync('gangguan:sync', ['--dry-run' => true])[0]);
    }

    public function test_failure_stage_and_reason_are_logged_without_secrets(): void
    {
        $this->sheets[self::GANGGUAN_RANGE] = new RuntimeException(
            'quota exceeded for https://sheets.example/v4?key=AIzaSECRET123&alt=json; Bearer ya29.TOKENVALUE; '
            .'db postgresql://user:pw@db.example:5432/app; password=hunter2 at C:\\Users\\someone\\creds.json owner a.b@example.com');

        [$code, $output] = $this->runSync('gangguan:sync');

        $this->assertSame(1, $code);
        $run = SourceSyncRun::sole();
        $this->assertSame(['FAILED', 'SOURCE_READ'], [$run->status, $run->failure_stage]);
        foreach ([$run->failure_reason, $output] as $text) {
            foreach (['AIzaSECRET123', 'ya29.TOKENVALUE', 'user:pw', 'db.example', 'hunter2', 'C:\\Users', 'a.b@example.com'] as $secret) {
                $this->assertStringNotContainsString($secret, $text);
            }
        }
        $this->assertStringContainsString('quota exceeded', $run->failure_reason);
    }

    public function test_validation_and_guard_failures_record_their_stage(): void
    {
        $rows = $this->gangguanRows(['G1' => 'POHON']);
        $rows[] = $rows[1]; // ID APKT ganda
        $this->sheets[self::GANGGUAN_RANGE] = $rows;
        $this->assertSame(1, $this->runSync('gangguan:sync')[0]);
        $run = SourceSyncRun::query()->latest('id')->first();
        $this->assertSame('SOURCE_VALIDATION', $run->failure_stage);
        $this->assertSame(1, $run->counts['ambiguous_identities']);

        config(['services.google_sheets.spreadsheet_id' => null]);
        $this->assertSame(1, $this->runSync('gangguan:sync')[0]);
        $this->assertSame('CONFIG', SourceSyncRun::query()->latest('id')->first()->failure_stage);
    }

    public function test_initial_database_value_change_with_the_same_changed_columns_invalidates_the_preview(): void
    {
        // Sumber C; database awal A. Preview: penyebab A → C.
        DB::table('gangguans')->insert(['id_gangguan' => 'G1', 'tanggal_kejadian' => '2025-10-21', 'penyulang' => 'REOG', 'ulp' => 'SRIBAWONO',
            'peralatan' => 'REC TEST', 'penyebab' => 'A', 'sumber_data' => 'PLN_PUSAT', 'created_at' => now(), 'updated_at' => now()]);
        $this->sheets[self::GANGGUAN_RANGE] = $this->gangguanRows(['G1' => 'C']);
        $preview = $this->previewOf('gangguan:sync');

        // Penulis lain mengubah A → B; daftar kolom yang berubah tetap [penyebab].
        DB::table('gangguans')->where('id_gangguan', 'G1')->update(['penyebab' => 'B']);

        [$code, $output] = $this->runSync('gangguan:sync', ['--preview' => $preview]);

        $this->assertSame(1, $code, $output);
        $this->assertSame('PREVIEW_BINDING', SourceSyncRun::query()->latest('id')->first()->failure_stage);
        $this->assertSame('B', DB::table('gangguans')->where('id_gangguan', 'G1')->value('penyebab'));
    }

    public function test_identity_change_inside_the_unchanged_group_invalidates_the_preview(): void
    {
        $this->sheets[self::KEYPOINT_RANGE] = $this->keypointRows(121);
        $this->assertSame(0, $this->runSync('keypoint:sync')[0]);
        $preview = $this->previewOf('keypoint:sync'); // seluruhnya "tidak berubah"

        // Baris tidak berubah dihapus lalu disisipkan ulang dengan isi sama tetapi ID berbeda (rujukan temuan/WO memakai ID).
        $row = (array) DB::table('keypoints')->where('nama', 'FCO TEST 5')->first();
        DB::table('keypoints')->where('id', $row['id'])->delete();
        DB::table('keypoints')->insert(array_diff_key($row, ['id' => true]));

        $this->assertSame(1, $this->runSync('keypoint:sync', ['--preview' => $preview])[0]);
        $this->assertSame('PREVIEW_BINDING', SourceSyncRun::query()->latest('id')->first()->failure_stage);
    }

    public function test_relevant_policy_change_requires_a_new_preview(): void
    {
        $this->sheets[self::GANGGUAN_RANGE] = $this->gangguanRows(['G1' => 'POHON']);
        $preview = $this->previewOf('gangguan:sync');
        config(['sps_sync.gangguan.drop_guard_min_ratio' => 0.9]);

        $this->assertSame(1, $this->runSync('gangguan:sync', ['--preview' => $preview])[0]);
        $this->assertSame('PREVIEW_BINDING', SourceSyncRun::query()->latest('id')->first()->failure_stage);
        $this->assertSame(0, DB::table('gangguans')->count());
    }

    public function test_controlled_apply_requires_the_audit_log_while_the_cron_path_stays_compatible(): void
    {
        $this->sheets[self::GANGGUAN_RANGE] = $this->gangguanRows(['G1' => 'POHON']);
        $preview = $this->previewOf('gangguan:sync');
        Schema::drop('source_sync_runs');

        [$code, $output] = $this->runSync('gangguan:sync', ['--preview' => $preview]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Apply terkendali wajib tercatat', $output);
        $this->assertSame(0, DB::table('gangguans')->count());

        $this->assertSame(0, $this->runSync('gangguan:sync')[0], 'Jalur cron tanpa preview tetap berjalan tanpa run log.');
        $this->assertSame(1, DB::table('gangguans')->count());
    }

    public function test_audit_finalisation_failure_is_never_reported_as_rollback(): void
    {
        $this->sheets[self::GANGGUAN_RANGE] = $this->gangguanRows(['G1' => 'POHON']);
        $preview = $this->previewOf('gangguan:sync');
        // Simulasi kegagalan pencatatan status SUCCESS (pencatatan STARTED/FAILED tetap bisa).
        DB::statement("CREATE TRIGGER audit_down BEFORE UPDATE ON source_sync_runs WHEN NEW.status = 'SUCCESS' BEGIN SELECT RAISE(ABORT, 'audit down'); END");

        // Apply terkendali: audit SUCCESS di transaksi yang sama gagal → seluruh apply dibatalkan.
        [$code, $output] = $this->runSync('gangguan:sync', ['--preview' => $preview]);
        $this->assertSame(1, $code, $output);
        $this->assertSame(0, DB::table('gangguans')->count());
        $controlled = SourceSyncRun::query()->latest('id')->first();
        $this->assertSame(['FAILED', 'DATABASE'], [$controlled->status, $controlled->failure_stage]);
        $this->assertStringContainsString('dibatalkan', $output);

        // Jalur cron: data di-commit, audit tidak final → bukan rollback, run tetap STARTED.
        [$code, $output] = $this->runSync('gangguan:sync');
        $this->assertSame(0, $code, $output);
        $this->assertSame(1, DB::table('gangguans')->count());
        $this->assertSame('STARTED', SourceSyncRun::query()->latest('id')->first()->status);
        $this->assertStringContainsString('SUDAH di-commit', $output);
        $this->assertMatchesRegularExpression('/^SYNC_RESULT command=gangguan:sync status=SUCCESS_AUDIT_INCOMPLETE exit=0 /m', $output);
        $this->assertStringNotContainsString('transaksi database dibatalkan', $output);

        DB::statement('DROP TRIGGER audit_down');
        $this->travel(31)->minutes();
        $this->assertSame(SyncReadiness::LAST_RESULT_UNKNOWN, app(SyncReadiness::class)->check()['sources']['gangguan']['status']);
    }

    public function test_apkuk_preview_binds_source_database_state_and_guard_limits(): void
    {
        $this->sheets[self::APKUK_RANGE] = $this->apkukRows(2800);
        $preview = $this->previewOf('apkuk:sync');
        $this->assertSame(0, DB::table('apkuks')->count());
        $this->assertSame(0, DB::table('apkuk_sync_runs')->count(), 'Dry-run apkuk:sync tidak dicatat (kontrak lama).');

        // Batas pengaman manual berbeda dari dry-run → kebijakan berubah → ditolak.
        [$code] = $this->runSync('apkuk:sync', ['--preview' => $preview, '--max-new' => '5000']);
        $this->assertSame(1, $code);
        $this->assertSame(['FAILED', 'PREVIEW_BINDING'], [ApkukSyncRunModel::query()->latest('id')->first()->status, ApkukSyncRunModel::query()->latest('id')->first()->failure_stage]);
        $this->assertSame(0, DB::table('apkuks')->count());

        [$code, $output] = $this->runSync('apkuk:sync', ['--preview' => $preview]);
        $this->assertSame(0, $code, $output);
        $this->assertSame(2800, DB::table('apkuks')->count());
        $run = ApkukSyncRunModel::query()->latest('id')->first();
        $this->assertSame($preview, $run->details['approved_preview']);

        // Sumber tetap C (kurang 3), database awal A (2) berubah menjadi B (7) setelah preview; kolom berubah tetap [kurang_bh].
        $rows = $this->apkukRows(2800);
        $rows[1][8] = 3;
        $this->sheets[self::APKUK_RANGE] = $rows;
        $preview = $this->previewOf('apkuk:sync');
        DB::table('apkuks')->where('source_id', 'A1')->update(['kurang_bh' => 7]);

        [$code, $output] = $this->runSync('apkuk:sync', ['--preview' => $preview]);
        $this->assertSame(1, $code, $output);
        $this->assertSame('PREVIEW_BINDING', ApkukSyncRunModel::query()->latest('id')->first()->failure_stage);
        $this->assertSame(7, (int) DB::table('apkuks')->where('source_id', 'A1')->value('kurang_bh'));

        config(['sps_sync.require_approved_preview' => true]);
        $this->assertSame(1, $this->runSync('apkuk:sync')[0]);
        $this->assertSame('PREVIEW_BINDING', ApkukSyncRunModel::query()->latest('id')->first()->failure_stage);
        $this->assertSame(7, (int) DB::table('apkuks')->where('source_id', 'A1')->value('kurang_bh'));
    }

    public function test_keypoint_runs_report_location_changes_on_keypoints_used_by_findings(): void
    {
        $this->sheets[self::KEYPOINT_RANGE] = $this->keypointRows(121);
        $this->assertSame(0, $this->runSync('keypoint:sync')[0]);
        $used = DB::table('keypoints')->where('nama', 'FCO TEST 1')->value('id');
        $this->seedFindingFor((int) $used);

        $rows = $this->keypointRows(121);
        $rows[1][3] = '-5.3,105.8'; // FCO TEST 1 dirujuk temuan
        $rows[2][3] = '-5.4,105.9'; // FCO TEST 2 belum dirujuk
        $rows[3][4] = 'catatan baru';
        $this->sheets[self::KEYPOINT_RANGE] = $rows;
        $preview = $this->previewOf('keypoint:sync');
        $dry = SourceSyncRun::query()->latest('id')->first();
        $this->assertSame(['KEYPOINT', 'DRY_RUN'], [$dry->source, $dry->status]);
        $this->assertSame(3, $dry->counts['changed']);
        $this->assertSame(2, $dry->counts['location_changed']);
        // Temuan MENUNGGU_VALIDASI: pernah dirujuk dan terbuka; tanpa WO, jadi bukan dampak WO aktif.
        $this->assertSame(1, $dry->counts['location_changed_referenced_by_findings']);
        $this->assertSame(1, $dry->counts['location_changed_open_findings']);
        $this->assertSame(0, $dry->counts['location_changed_active_work_orders']);
        $this->assertSame(0, $dry->counts['location_changed_work_history']);
        $this->assertSame(0, $dry->counts['missing_from_source']);

        $this->assertSame(0, $this->runSync('keypoint:sync', ['--preview' => $preview])[0]);
        $this->assertSame('SUCCESS', SourceSyncRun::query()->latest('id')->first()->status);
        $this->assertSame('-5.3,105.8', DB::table('keypoints')->where('id', $used)->value('koordinat_raw'));
    }

    public function test_keypoint_duplicate_identity_is_logged_as_ambiguous(): void
    {
        $rows = $this->keypointRows(121);
        $rows[] = $rows[1];
        $this->sheets[self::KEYPOINT_RANGE] = $rows;

        $this->assertSame(1, $this->runSync('keypoint:sync')[0]);

        $run = SourceSyncRun::sole();
        $this->assertSame(['FAILED', 'SOURCE_VALIDATION'], [$run->status, $run->failure_stage]);
        $this->assertSame(1, $run->counts['ambiguous_identities']);
        $this->assertSame(0, $run->counts['invalid']);
        $this->assertSame(0, DB::table('keypoints')->count());
    }

    public function test_sync_still_runs_when_the_run_log_table_is_not_migrated(): void
    {
        Schema::drop('source_sync_runs');
        $this->sheets[self::GANGGUAN_RANGE] = $this->gangguanRows(['G1' => 'POHON']);

        [$code, $output] = $this->runSync('gangguan:sync');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('run log', $output);
        $this->assertSame(1, DB::table('gangguans')->count());
    }

    public function test_fingerprint_ignores_order_and_sync_timestamps(): void
    {
        $a = [['id_gangguan' => 'G1', 'penyebab' => 'POHON', 'last_synced_at' => '2026-01-01'], ['id_gangguan' => 'G2', 'penyebab' => null, 'updated_at' => 'x']];
        $b = [['id_gangguan' => 'G2', 'penyebab' => null, 'updated_at' => 'y'], ['penyebab' => 'POHON', 'id_gangguan' => 'G1', 'last_synced_at' => '2026-12-11']];
        $this->assertSame(SourceSnapshotFingerprint::source($a, 'id_gangguan'), SourceSnapshotFingerprint::source($b, 'id_gangguan'));
        $b[1]['penyebab'] = 'HEWAN';
        $this->assertNotSame(SourceSnapshotFingerprint::source($a, 'id_gangguan'), SourceSnapshotFingerprint::source($b, 'id_gangguan'));
        $this->assertSame(
            SourceSnapshotFingerprint::preview('f', ['new' => ['b', 'a'], 'unchanged' => 1], 't', ['x' => 1, 'y' => 2]),
            SourceSnapshotFingerprint::preview('f', ['unchanged' => 1, 'new' => ['a', 'b']], 't', ['y' => 2, 'x' => 1]),
        );
        $this->assertNotSame(
            SourceSnapshotFingerprint::preview('f', ['new' => ['a']], 't', ['x' => 1]),
            SourceSnapshotFingerprint::preview('f', ['new' => ['a']], 't2', ['x' => 1]),
        );
        $this->assertNotSame(
            SourceSnapshotFingerprint::preview('f', ['new' => ['a']], 't', ['x' => 1]),
            SourceSnapshotFingerprint::preview('f', ['new' => ['a']], 't', ['x' => 2]),
        );
    }

    public function test_sanitizer_strips_secret_shapes_and_bounds_length(): void
    {
        $clean = SyncErrorSanitizer::clean("-----BEGIN PRIVATE KEY-----\nMIIabc\n-----END PRIVATE KEY----- client_secret: \"s3cr3t\" /home/app/.env token=abc");
        $this->assertStringNotContainsString('MIIabc', $clean);
        $this->assertStringNotContainsString('s3cr3t', $clean);
        $this->assertStringNotContainsString('/home/app', $clean);
        $this->assertStringNotContainsString('abc', str_replace('[', '', $clean));
        $this->assertLessThanOrEqual(SyncErrorSanitizer::MAX, mb_strlen(SyncErrorSanitizer::clean(str_repeat('x', 2000))));
    }

    public function test_readiness_uses_the_run_log_and_ignores_dry_runs(): void
    {
        $this->sheets[self::GANGGUAN_RANGE] = $this->gangguanRows(['G1' => 'POHON']);
        $this->runSync('gangguan:sync', ['--dry-run' => true]);
        $this->assertSame(SyncReadiness::NEVER_SYNCED, app(SyncReadiness::class)->check()['sources']['gangguan']['status']);

        $this->runSync('gangguan:sync');
        $this->sheets[self::GANGGUAN_RANGE] = new RuntimeException('quota exceeded');
        $this->runSync('gangguan:sync');

        $gangguan = app(SyncReadiness::class)->check()['sources']['gangguan'];
        $this->assertSame(SyncReadiness::LAST_FAILED, $gangguan['status']);
        $this->assertSame('source_sync_runs', $gangguan['evidence']);
        $this->assertSame('SOURCE_READ', $gangguan['last_run']['failure_stage']);
        $this->assertNotNull($gangguan['last_success_or_sync_at']);
        $this->assertSame(SyncReadiness::NEVER_SYNCED, app(SyncReadiness::class)->check()['sources']['keypoint']['status']);
    }

    private function previewOf(string $command): string
    {
        [$code, $output] = $this->runSync($command, ['--dry-run' => true]);
        $this->assertSame(0, $code, $output);
        $this->assertSame(1, preg_match('/^PREVIEW_FINGERPRINT=([0-9a-f]{64})\r?$/m', $output, $m));

        return $m[1];
    }

    /** @return array{0: int, 1: string} */
    private function runSync(string $command, array $args = []): array
    {
        $output = new BufferedOutput;
        $code = Artisan::call($command, $args, $output);

        return [$code, $output->fetch()];
    }

    private function seedFindingFor(int $keypointId): void
    {
        $inspection = (string) Str::uuid();
        DB::table('inspections')->insert([
            'id' => $inspection, 'code' => 'INS-TEST-1', 'visited_at' => now(), 'has_finding' => true, 'source' => 'ADMIN',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('inspection_findings')->insert([
            'id' => (string) Str::uuid(), 'inspection_id' => $inspection, 'finding_code' => 'TEST',
            'description' => 'temuan sintetis', 'keypoint_id' => $keypointId, 'validation_status' => 'MENUNGGU_VALIDASI',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function apkukRows(int $count): array
    {
        $rows = [['ID', 'Tanggal', 'Petugas', 'Penyulang', 'Section', 'No. Tiang/Gardu', 'Naik Dari', 'Terpasang bh', 'Kurang bh', 'Status', 'Koordinat', 'Foto']];
        foreach (range(1, $count) as $i) {
            $rows[] = ["A{$i}", 45950, 'Petugas', 'REOG', 'SEC 1', sprintf('F.REOG.%06d', $i), 'TR', 1, 2, 'BELUM EKSEKUSI', '-5.2,105.7', null];
        }

        return $rows;
    }

    private function keypointRows(int $count): array
    {
        $rows = [['PENYULANG', 'JENIS', 'NAMA', 'KOORDINAT', 'NOTE']];
        foreach (range(1, $count) as $i) {
            $rows[] = ['REOG', 'FCO', "FCO TEST {$i}", '-5.2,105.7', null];
        }

        return $rows;
    }

    /** @param  array<string, string>  $causes */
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
}
