<?php

namespace Tests\Feature\Ml;

use App\Services\Apkuk\SectionPoskoMap;
use App\Services\Ml\Capture\PointInTimeCapture;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Operations\OperationsTestCase;

/**
 * Fondasi capture point-in-time: waktu observasi nyata, manifest SHA-256, perubahan antar-capture,
 * capture rusak tidak dipakai sebagai pembanding, minimisasi data, dan tanpa tulis database.
 */
class PointInTimeCaptureTest extends OperationsTestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ulp-pit-test-'.uniqid();
        mkdir($this->storage.'/app/private', 0700, true);
        $this->app->useStoragePath($this->storage);

        foreach ([['REOG', 'RECLOSER A', 'PUGUNG'], [null, 'RECLOSER B', 'PUGUNG']] as $i => [$penyulang, $pemutus, $posko]) {
            DB::table('section_pic_source_rows')->insert([
                'penyulang_raw' => $penyulang, 'pemutus_raw' => $pemutus, 'posko_pic_raw' => $posko,
                'source_row_number' => $i + 2, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        foreach ([['G-1', 'BINATANG', 'RECLOSER A'], ['G-2', 'PETIR', 'Recloser  b'], ['G-3', '=HYPERLINK("x")', 'RECLOSER X']] as [$id, $cause, $keypoint]) {
            DB::table('gangguans')->insert([
                'id_gangguan' => $id, 'tanggal_kejadian' => '2026-10-01', 'lepas' => '10:15', 'penyebab' => $cause, 'keypoint_pusat' => $keypoint,
                'penyulang' => 'REOG', 'sumber_data' => 'PLN_PUSAT', 'no_tiang' => 'F.REOG.000001',
                'uraian_penyebab' => 'Uraian bebas Pak Rahasia', 'foto_gangguan_url' => 'https://foto.example/rahasia.jpg',
                'last_synced_at' => '2026-10-02 03:00:00', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->apkuk(['petugas' => 'Budi Rahasia Petugas', 'section' => 'RECLOSER A']);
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

    /** @return array{capture_id: string, dir: string, manifest: array<string, mixed>, publish_attempts: int} */
    private function capture(): array
    {
        $capture = app(PointInTimeCapture::class);

        return $capture->write($this->storage, $capture->collect(SectionPoskoMap::load()), CarbonImmutable::now());
    }

    public function test_first_capture_records_real_observation_time_and_hashes_without_db_writes(): void
    {
        $writes = [];
        DB::listen(function (QueryExecuted $q) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|create|drop|alter)\b/i', $q->sql) === 1) {
                $writes[] = $q->sql;
            }
        });

        $result = $this->capture();
        $m = $result['manifest'];

        $this->assertSame([], $writes);
        $this->assertSame(now()->utc()->toIso8601String(), $m['observed_at']);
        $this->assertSame($m['observed_at'], $m['availability_proven_from']);
        $this->assertFalse($m['retroactive']);
        $this->assertFalse($m['training_ready']);
        $this->assertFalse($m['operational_approved']);
        $this->assertNull($m['previous']);
        $this->assertNull($m['changes']);
        $this->assertMatchesRegularExpression('/^pit-\d{8}T\d{6}Z-[0-9a-f]{12}$/', $result['capture_id']);
        $this->assertSame('2026-10-02T03:00:00+00:00', $m['sources']['gangguans']['source_last_synced_at_max']);
        $this->assertSame(['RESOLVED_KEYPOINT_PUSAT' => 2, 'UNKNOWN_SECTION' => 1], $m['coverage']['events_section_resolution']);

        $json = file_get_contents($result['dir'].'/manifest.json');
        $this->assertSame(hash('sha256', $json), strtok(file_get_contents($result['dir'].'/manifest.sha256'), ' '));
        foreach (PointInTimeCapture::FILES as $name => $columns) {
            $content = file_get_contents($result['dir'].'/'.$name);
            $this->assertSame($m['files'][$name]['sha256'], hash('sha256', $content));
            $this->assertStringStartsWith(implode(',', $columns)."\n", $content);
            $this->assertStringNotContainsString('Rahasia', $content);
            $this->assertStringNotContainsString('foto.example', $content);
        }
        // Awalan formula dinetralkan.
        $this->assertStringContainsString("'=HYPERLINK", file_get_contents($result['dir'].'/events.csv'));
        $this->assertNotNull(app(PointInTimeCapture::class)->verify($result['dir']));
        // Penulisan atomik: tidak ada folder sementara tersisa.
        $this->assertSame([], glob($this->storage.'/'.PointInTimeCapture::DIR.'/.tmp-*') ?: []);
    }

    public function test_partial_capture_folder_is_never_used_as_baseline(): void
    {
        // Simulasi capture lama yang terputus sebelum manifest ditulis.
        $partial = $this->storage.'/'.PointInTimeCapture::DIR.'/pit-20260101T000000Z-000000000000';
        mkdir($partial, 0700, true);
        file_put_contents($partial.'/events.csv', "event_id\n");

        $result = $this->capture();

        $this->assertNull($result['manifest']['previous']);
        $this->assertSame($result['capture_id'], app(PointInTimeCapture::class)->latest($this->storage)['manifest']['capture_id']);
    }

    public function test_second_capture_reports_cause_section_and_apkuk_changes(): void
    {
        $first = $this->capture();

        $this->travelTo(Carbon::now()->addHour());
        DB::table('gangguans')->where('id_gangguan', 'G-2')->update(['penyebab' => 'BINATANG', 'updated_at' => now()]);
        DB::table('gangguans')->where('id_gangguan', 'G-1')->update(['keypoint_pusat' => 'RECLOSER B', 'updated_at' => now()]);
        DB::table('apkuks')->update(['kurang_bh' => 1, 'updated_at' => now()]);
        DB::table('gangguans')->insert(['id_gangguan' => 'G-4', 'tanggal_kejadian' => '2026-10-05', 'penyebab' => 'BINATANG', 'keypoint_pusat' => 'RECLOSER A',
            'penyulang' => 'REOG', 'sumber_data' => 'PLN_PUSAT', 'last_synced_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $second = $this->capture();
        $m = $second['manifest'];
        $diff = json_decode(file_get_contents($second['dir'].'/diff.json'), true);

        $this->assertSame($first['capture_id'], $m['previous']['capture_id']);
        $this->assertTrue($m['previous']['verified']);
        $this->assertFalse($m['previous']['unchanged']);
        $this->assertSame(['G-4'], $diff['events.csv']['added']);
        $this->assertSame([['key' => 'G-2', 'from' => 'OTHER', 'to' => 'BINATANG']], $diff['events.csv']['cause_class_changed']);
        $this->assertSame('G-1', $diff['events.csv']['section_changed'][0]['key']);
        $this->assertSame(1, $m['changes']['apkuk.csv']['kurang_bh_changed']);
        // Kejadian yang tidak berubah (termasuk nilai berawalan formula) tidak dilaporkan berubah.
        $this->assertSame(1, $m['changes']['events.csv']['cause_class_changed']);
        $this->assertSame(0, $m['changes']['events.csv']['event_date_changed']);
        $this->assertGreaterThan($first['manifest']['observed_at'], $m['observed_at']);
    }

    public function test_tampered_previous_capture_is_not_used_as_baseline(): void
    {
        $first = $this->capture();
        file_put_contents($first['dir'].'/events.csv', "event_id\nPALSU\n");
        $this->assertNull(app(PointInTimeCapture::class)->verify($first['dir']));

        $this->travelTo(Carbon::now()->addMinute());
        $second = $this->capture();

        $this->assertNull($second['manifest']['previous']);
        $this->assertNull($second['manifest']['changes']);
    }

    public function test_command_dry_run_writes_nothing_and_run_writes_private_capture(): void
    {
        $this->artisan('ml:capture-pit', ['--dry-run' => true])->assertSuccessful()->expectsOutputToContain('Dry-run');
        $this->assertSame([], glob($this->storage.'/'.PointInTimeCapture::DIR.'/pit-*') ?: []);

        $this->artisan('ml:capture-pit')->assertSuccessful()->expectsOutputToContain('tidak berlaku surut');
        $this->assertCount(1, glob($this->storage.'/'.PointInTimeCapture::DIR.'/pit-*', GLOB_ONLYDIR));
    }

    /**
     * @param  array<int, array{ok: bool, error: ?string}|'real'|callable>  $script  hasil per percobaan rename
     * @return array{0: PointInTimeCapture, 1: \ArrayObject}
     */
    private function scripted(array $script): array
    {
        $log = new \ArrayObject(['renames' => 0, 'sleeps' => []]);
        $capture = app(PointInTimeCapture::class)->withFilesystem(
            function (string $from, string $to) use (&$script, $log): array {
                $log['renames']++;
                $step = array_shift($script) ?? 'real';
                if ($step === 'real') {
                    $message = null;
                    set_error_handler(function (int $level, string $text) use (&$message): bool {
                        $message = $text;

                        return true;
                    });
                    try {
                        $ok = rename($from, $to);
                    } finally {
                        restore_error_handler();
                    }

                    return ['ok' => $ok, 'error' => $message];
                }

                return is_callable($step) ? $step($from, $to) : $step;
            },
            function (int $ms) use ($log): void {
                $sleeps = $log['sleeps'];
                $sleeps[] = $ms;
                $log['sleeps'] = $sleeps;
            },
        );

        return [$capture, $log];
    }

    private function writeWith(PointInTimeCapture $capture): array
    {
        return $capture->write($this->storage, $capture->collect(SectionPoskoMap::load()), CarbonImmutable::now());
    }

    private function tmpLeft(): array
    {
        return glob($this->storage.'/'.PointInTimeCapture::DIR.'/.tmp-*') ?: [];
    }

    private function published(): array
    {
        return glob($this->storage.'/'.PointInTimeCapture::DIR.'/pit-*', GLOB_ONLYDIR) ?: [];
    }

    public function test_transient_rename_failure_is_retried_with_bounded_backoff(): void
    {
        $denied = ['ok' => false, 'error' => 'rename(a,b): Access is denied (code: 5)'];
        [$capture, $log] = $this->scripted([$denied, ['ok' => false, 'error' => 'rename(a,b): The process cannot access the file because it is being used by another process (code: 32)'], 'real']);

        $result = $this->writeWith($capture);

        // Dua kegagalan buatan; rename nyata berikutnya boleh kena kegagalan sementara OS juga.
        $this->assertGreaterThanOrEqual(3, $log['renames']);
        $this->assertSame([50, 100], array_slice($log['sleeps'], 0, 2));
        $this->assertSame($log['renames'], $result['publish_attempts']);
        $this->assertNotNull(app(PointInTimeCapture::class)->verify($result['dir']));
        $this->assertSame([], $this->tmpLeft());
    }

    public function test_transient_failure_that_never_clears_fails_closed_after_the_limit(): void
    {
        $first = $this->capture();
        $this->travelTo(Carbon::now()->addMinute());
        [$capture, $log] = $this->scripted(array_fill(0, 10, ['ok' => false, 'error' => 'rename(a,b): Access is denied (code: 5)']));

        try {
            $this->writeWith($capture);
            $this->fail('Kegagalan berulang harus menjadi error.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('batas percobaan habis', $e->getMessage());
            $this->assertStringContainsString('percobaan 5/5', $e->getMessage());
        }
        $this->assertSame(PointInTimeCapture::PUBLISH_ATTEMPTS, $log['renames']);
        $this->assertSame([50, 100, 150, 200], $log['sleeps']);
        $this->assertSame([], $this->tmpLeft());
        // Capture valid sebelumnya tetap utuh dan tetap menjadi baseline.
        $this->assertSame([$first['dir']], $this->published());
        $this->assertSame($first['capture_id'], app(PointInTimeCapture::class)->latest($this->storage)['manifest']['capture_id']);
    }

    public function test_permanent_rename_failure_is_not_retried(): void
    {
        [$capture, $log] = $this->scripted([['ok' => false, 'error' => 'rename(C:\\x\\a,C:\\x\\b): The system cannot find the path specified (code: 3)']]);

        try {
            $this->writeWith($capture);
            $this->fail('Kegagalan permanen harus menjadi error.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('permanen, percobaan 1/5', $e->getMessage());
        }
        $this->assertSame(1, $log['renames']);
        $this->assertSame([], $log['sleeps']);
        $this->assertSame([], $this->published());
        $this->assertSame([], $this->tmpLeft());
    }

    public function test_destination_appearing_during_publish_is_never_overwritten(): void
    {
        $marker = null;
        [$capture, $log] = $this->scripted([function (string $from, string $to) use (&$marker): array {
            // Proses lain mempublikasikan tujuan yang sama di antara pengecekan dan rename.
            mkdir($to, 0700);
            $marker = $to.'/milik-proses-lain.txt';
            file_put_contents($marker, 'jangan ditimpa');

            return ['ok' => false, 'error' => 'rename(a,b): Access is denied (code: 5)'];
        }]);

        try {
            $this->writeWith($capture);
            $this->fail('Tujuan yang sudah ada harus menolak publikasi.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('sudah ada dan tidak ditimpa', $e->getMessage());
        }
        $this->assertSame(1, $log['renames']);
        $this->assertSame('jangan ditimpa', file_get_contents($marker));
        $this->assertSame([], $this->tmpLeft());
    }

    public function test_invalid_manifest_is_rejected_and_skipped_as_baseline(): void
    {
        $first = $this->capture();
        $manifest = json_decode(file_get_contents($first['dir'].'/manifest.json'), true);
        $manifest['capture_version'] = 'palsu';
        $json = json_encode($manifest);
        file_put_contents($first['dir'].'/manifest.json', $json);
        // Hash diperbarui agar hanya isi manifest yang tidak sah, bukan checksum-nya.
        file_put_contents($first['dir'].'/manifest.sha256', hash('sha256', $json)."  manifest.json\n");

        $this->assertNull(app(PointInTimeCapture::class)->verify($first['dir']));
        $this->assertNull(app(PointInTimeCapture::class)->latest($this->storage));
        $this->assertTrue(PointInTimeCapture::isTransientRenameError('Access is denied (code: 5)'));
        $this->assertFalse(PointInTimeCapture::isTransientRenameError('Permission denied'));
    }
}
