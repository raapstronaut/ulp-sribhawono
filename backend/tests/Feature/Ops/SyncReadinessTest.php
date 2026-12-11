<?php

namespace Tests\Feature\Ops;

use App\Services\Apkuk\SectionPoskoMap;
use App\Services\Ml\Capture\PointInTimeCapture;
use App\Services\Ops\SyncReadiness;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Operations\OperationsTestCase;

/**
 * Kesiapan sinkronisasi: belum pernah sync, berhasil, gagal, mungkin stale, scheduler tidak pernah
 * dianggap berjalan, serta capture point-in-time terbaru dan integritasnya. Semuanya baca saja.
 */
class SyncReadinessTest extends OperationsTestCase
{
    private string $storage;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ulp-sync-test-'.uniqid();
        mkdir($this->storage.'/app/private', 0700, true);
        mkdir($this->storage.'/logs', 0700, true);
        $this->now = CarbonImmutable::parse('2026-12-11 12:00:00', 'UTC');
    }

    protected function tearDown(): void
    {
        $this->deleteTree($this->storage);
        parent::tearDown();
    }

    private function deleteTree(string $dir): void
    {
        foreach (glob($dir.'/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $path) {
            is_dir($path) ? $this->deleteTree($path) : unlink($path);
        }
        @rmdir($dir);
    }

    /** @return array<string, mixed> */
    private function check(): array
    {
        return app(SyncReadiness::class)->check($this->now, $this->storage);
    }

    private function syncRun(string $status, string $finishedAt, ?string $stage = null): void
    {
        DB::table('apkuk_sync_runs')->insert([
            'status' => $status, 'failure_stage' => $stage, 'failure_reason' => $stage ? 'rahasia: host=db.internal password=x' : null,
            'started_at' => $finishedAt, 'finished_at' => $finishedAt, 'created_at' => $finishedAt, 'updated_at' => $finishedAt,
        ]);
    }

    public function test_empty_database_reports_never_synced_and_unverified_scheduler(): void
    {
        $r = $this->check();

        foreach (['apkuk', 'gangguan', 'keypoint'] as $source) {
            $this->assertSame(SyncReadiness::NEVER_SYNCED, $r['sources'][$source]['status']);
            $this->assertNull($r['sources'][$source]['freshness']);
        }
        $this->assertSame('UNVERIFIED', $r['scheduler']['status']);
        $this->assertSame(['gangguan' => null, 'apkuk' => null, 'keypoint' => null], $r['scheduler']['last_scheduler_log_write']);
        $this->assertSame('NO_CAPTURE', $r['capture']['status']);
        $this->assertSame('USULAN', $r['thresholds']['status']);
    }

    public function test_success_failure_and_staleness_are_distinguished(): void
    {
        $this->syncRun('SUCCESS', '2026-12-11 11:30:00');
        $this->assertSame(SyncReadiness::LAST_SUCCEEDED, $this->check()['sources']['apkuk']['status']);
        $this->assertSame(SyncReadiness::FRESH, $this->check()['sources']['apkuk']['freshness']);

        $this->syncRun('FAILED', '2026-12-11 11:45:00', 'SOURCE_READ');
        $apkuk = $this->check()['sources']['apkuk'];
        $this->assertSame(SyncReadiness::LAST_FAILED, $apkuk['status']);
        $this->assertSame('SOURCE_READ', $apkuk['last_run']['failure_stage']);
        // Umur dihitung dari keberhasilan terakhir, bukan dari kegagalan.
        $this->assertSame('2026-12-11T11:30:00+00:00', $apkuk['last_success_or_sync_at']);
        $this->assertSame(30, $apkuk['age_minutes']);
        $this->assertStringNotContainsString('password', json_encode($this->check()));

        DB::table('gangguans')->insert([
            'id_gangguan' => 'G-1', 'tanggal_kejadian' => '2026-12-10', 'sumber_data' => 'PLN_PUSAT',
            'last_synced_at' => '2026-12-11 08:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);
        config(['ops_monitoring.stale_after_minutes.gangguan' => 120]);
        $gangguan = $this->check()['sources']['gangguan'];
        $this->assertSame(SyncReadiness::LAST_RESULT_UNKNOWN, $gangguan['status']);
        $this->assertSame(SyncReadiness::POSSIBLY_STALE, $gangguan['freshness']);
        config(['ops_monitoring.stale_after_minutes.gangguan' => 300]);
        $this->assertSame(SyncReadiness::FRESH, $this->check()['sources']['gangguan']['freshness']);
    }

    public function test_future_timestamps_and_invalid_thresholds_are_reported_not_hidden(): void
    {
        $this->syncRun('SUCCESS', '2026-12-11 13:00:00');
        $apkuk = $this->check()['sources']['apkuk'];
        $this->assertSame(SyncReadiness::FUTURE_TIMESTAMP, $apkuk['freshness']);
        $this->assertSame(-60, $apkuk['age_minutes']);

        DB::table('apkuk_sync_runs')->delete();
        $this->syncRun('SUCCESS', '2026-12-11 12:03:00'); // dalam toleransi selisih jam
        $this->assertSame(SyncReadiness::FRESH, $this->check()['sources']['apkuk']['freshness']);

        foreach (['abc', '0', '-5', '', '1.5'] as $invalid) {
            config(['ops_monitoring.stale_after_minutes.apkuk' => $invalid]);
            $this->assertSame(SyncReadiness::INVALID_THRESHOLD, $this->check()['sources']['apkuk']['freshness'], var_export($invalid, true));
        }
        $this->assertSame(30, SyncReadiness::threshold('30'));

        file_put_contents($this->storage.'/logs/apkuk-sync.log', "x\n");
        touch($this->storage.'/logs/apkuk-sync.log', $this->now->addDay()->getTimestamp());
        $scheduler = $this->check()['scheduler'];
        $this->assertSame('UNVERIFIED', $scheduler['status']);
        $this->assertStringContainsString('masa depan', $scheduler['note']);
    }

    public function test_scheduler_log_is_reported_as_evidence_but_never_as_running(): void
    {
        file_put_contents($this->storage.'/logs/gangguan-sync.log', "SYNC BERHASIL.\n");
        touch($this->storage.'/logs/gangguan-sync.log', $this->now->subMinutes(5)->getTimestamp());

        $scheduler = $this->check()['scheduler'];
        $this->assertSame('UNVERIFIED', $scheduler['status']);
        $this->assertSame('2026-12-11T11:55:00+00:00', $scheduler['last_scheduler_log_write']['gangguan']);
        $this->assertStringContainsString('bukan heartbeat', $scheduler['note']);
    }

    public function test_latest_capture_integrity_is_verified_and_corruption_detected(): void
    {
        $capture = app(PointInTimeCapture::class);
        $written = $capture->write($this->storage, $capture->collect(SectionPoskoMap::load()), CarbonImmutable::now());

        $r = $this->check()['capture'];
        $this->assertSame('LATEST_VERIFIED', $r['status']);
        $this->assertSame($written['capture_id'], $r['latest_valid']['capture_id']);

        $file = glob($written['dir'].'/*.csv')[0];
        file_put_contents($file, "dirusak\n", FILE_APPEND);
        $r = $this->check()['capture'];
        $this->assertSame('LATEST_CORRUPT', $r['status']);
        $this->assertNull($r['latest_valid']);
    }

    public function test_command_is_read_only_and_never_runs_a_sync(): void
    {
        $this->syncRun('SUCCESS', '2026-12-11 11:30:00');
        $writes = [];
        DB::listen(function (QueryExecuted $q) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|create|drop|alter)\b/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });

        $this->assertSame(0, Artisan::call('ops:sync-status', ['--json' => true]));
        $out = json_decode(Artisan::output(), true);

        $this->assertSame(SyncReadiness::LAST_SUCCEEDED, $out['sources']['apkuk']['status']);
        $this->assertSame([], $writes);
        $this->assertSame(1, DB::table('apkuk_sync_runs')->count());
    }
}
