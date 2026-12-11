<?php

namespace Tests\Feature\Ops;

use App\Services\Ops\Backup\BackupException;
use App\Services\Ops\Backup\BackupVerifier;
use App\Services\Ops\Backup\BackupWriter;
use App\Services\Ops\Backup\DatabaseDumper;
use App\Services\Ops\Backup\MediaInventory;
use App\Services\Ops\Backup\PgDumpDumper;
use App\Services\Ops\Backup\RetentionPolicy;
use App\Support\Filesystem\AtomicDirectoryPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Operations\OperationsTestCase;

/**
 * Fondasi backup & recovery dengan fixture sintetis: tidak ada pg_dump nyata, tidak ada restore,
 * database hanya dibaca. Media hilang/rusak terdeteksi; artefak rusak ditolak verifikasi.
 */
class BackupFoundationTest extends OperationsTestCase
{
    private string $root;

    /** @var array<string, string> label => id media */
    private array $media = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ulp-backup-test-'.uniqid();
        config(['backup.root' => $this->root]);
        config(['backup.media_disks' => ['local']]);
        $this->app->instance(DatabaseDumper::class, new class implements DatabaseDumper
        {
            public bool $ready = true;

            public function inspect(): array
            {
                return ['ready' => $this->ready, 'detail' => $this->ready ? 'sintetis' : 'pg_dump 17.12 · server 18.7 · TIDAK kompatibel', 'client_version' => null, 'server_version' => null];
            }

            public function dump(string $targetFile): array
            {
                file_put_contents($targetFile, 'SINTETIS-DUMP');

                return ['tool' => 'fake', 'format' => 'sintetis'];
            }
        });

        $wo = $this->createApkukWorkOrder($this->apkuk());
        foreach (['ok' => 'isi-ok', 'missing' => null, 'corrupt' => 'isi-asli'] as $label => $content) {
            $path = 'work-orders/'.Str::uuid().'.jpg';
            if ($content !== null) {
                Storage::disk('local')->put($path, $label === 'corrupt' ? 'isi-diubah' : $content);
            }
            $this->media[$label] = (string) Str::uuid();
            DB::table('work_order_media')->insert([
                'id' => $this->media[$label], 'work_order_id' => $wo->id, 'photo_type' => 'BEFORE', 'capture_source' => 'CAMERA',
                'disk' => 'local', 'storage_path' => $path, 'sha256' => hash('sha256', $content ?? 'x'), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    protected function tearDown(): void
    {
        BackupWriter::removeTree($this->root);
        parent::tearDown();
    }

    public function test_media_audit_detects_missing_and_corrupt_files_read_only(): void
    {
        $writes = [];
        DB::listen(function (QueryExecuted $q) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete)\b/i', $q->sql) === 1) {
                $writes[] = $q->sql;
            }
        });
        $audit = app(MediaInventory::class)->audit(true);

        $this->assertSame([], $writes);
        $this->assertSame([MediaInventory::HASH_MISMATCH => 1, MediaInventory::MISSING => 1, MediaInventory::OK => 1], $audit['by_status']);
        $this->artisan('ops:media-audit', ['--hash' => true])->assertFailed();
        $this->assertFalse(MediaInventory::safePath('../etc/passwd'));
        $this->assertFalse(MediaInventory::safePath('C:/x.jpg'));
    }

    public function test_backup_dry_run_is_default_and_execute_requires_database_confirmation(): void
    {
        $this->artisan('ops:backup')->assertSuccessful()->expectsOutputToContain('Dry-run');
        $this->assertDirectoryDoesNotExist($this->root);

        $this->artisan('ops:backup', ['--execute' => true, '--confirm-database' => 'salah'])->assertFailed();
        $this->assertDirectoryDoesNotExist($this->root);
    }

    public function test_backup_writes_manifest_and_verifier_detects_tampering(): void
    {
        $result = app(BackupWriter::class)->write($this->root, app(DatabaseDumper::class), CarbonImmutable::parse('2026-12-11T01:00:00Z'));
        $m = $result['manifest'];

        $this->assertSame(BackupWriter::INCOMPLETE_MEDIA, $m['status']);
        $this->assertFalse($m['consistency']['atomic']);
        $this->assertFalse($m['restore_verified']);
        $this->assertSame(3, $m['media']['records']);
        $this->assertSame([], glob($this->root.'/.tmp-*') ?: []);
        $this->assertStringNotContainsString((string) config('database.connections.pgsql.password'), json_encode($m) ?: '');

        $verify = app(BackupVerifier::class)->verify($result['dir']);
        $this->assertFalse($verify['ok']);
        $this->assertContains('MEDIA_TIDAK_TERSALIN (MISSING) work_order_media:'.$this->media['missing'], $verify['problems']);
        $this->assertContains('MEDIA_BERBEDA_DARI_HASH_DB work_order_media:'.$this->media['corrupt'], $verify['problems']);
        $this->assertSame(2, $verify['checked_media']);

        // Salinan media di backup dirusak → terdeteksi.
        $okPath = DB::table('work_order_media')->where('id', $this->media['ok'])->value('storage_path');
        file_put_contents($result['dir'].'/media/local/'.$okPath, 'rusak');
        $this->assertContains('MEDIA_RUSAK_DI_BACKUP work_order_media:'.$this->media['ok'], app(BackupVerifier::class)->verify($result['dir'])['problems']);

        // Dump dirusak → terdeteksi; manifest diubah → ditolak.
        file_put_contents($result['dir'].'/database.dump', 'X');
        $this->assertContains('DUMP_DATABASE_HILANG_ATAU_RUSAK', app(BackupVerifier::class)->verify($result['dir'])['problems']);
        file_put_contents($result['dir'].'/manifest.json', '{}');
        $this->assertSame(['MANIFEST_RUSAK_ATAU_HILANG'], app(BackupVerifier::class)->verify($result['dir'])['problems']);
    }

    public function test_backup_publication_retries_transient_errors_and_fails_closed_on_permanent_ones(): void
    {
        DB::table('work_order_media')->whereIn('id', [$this->media['missing'], $this->media['corrupt']])->delete();
        $calls = 0;
        $flaky = new AtomicDirectoryPublisher(function (string $from, string $to) use (&$calls): array {
            return ++$calls === 1 ? ['ok' => false, 'error' => 'Access is denied (code: 5)'] : ['ok' => rename($from, $to), 'error' => null];
        }, fn (int $ms) => null);
        $result = (new BackupWriter(app(MediaInventory::class), new BackupVerifier, $flaky))->write($this->root, app(DatabaseDumper::class));
        $this->assertSame(2, $calls);
        $this->assertTrue(app(BackupVerifier::class)->verify($result['dir'])['ok']);

        $broken = new AtomicDirectoryPublisher(fn (string $from, string $to) => ['ok' => false, 'error' => 'No such file or directory (code: 2)'], fn (int $ms) => null);
        try {
            (new BackupWriter(app(MediaInventory::class), new BackupVerifier, $broken))->write($this->root, app(DatabaseDumper::class));
            $this->fail('Harus gagal.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('permanen, percobaan 1/5', $e->getMessage());
            $this->assertStringNotContainsString($this->root, $e->getMessage());
        }
        // Hanya backup pertama yang ada; tidak ada folder sementara tersisa.
        $this->assertSame([$result['backup_id']], array_values(array_diff(scandir($this->root), ['.', '..'])));
    }

    public function test_integrity_problems_are_separated_from_honest_media_status(): void
    {
        $this->assertSame(['DUMP_DATABASE_HILANG_ATAU_RUSAK', 'MEDIA_RUSAK_DI_BACKUP w:1'], BackupVerifier::integrityProblems([
            'MEDIA_TIDAK_TERSALIN (MISSING) w:2', 'DUMP_DATABASE_HILANG_ATAU_RUSAK', 'MEDIA_BERBEDA_DARI_HASH_DB w:3', 'MEDIA_RUSAK_DI_BACKUP w:1', 'MEDIA_TANPA_HASH_DB w:4',
        ]));
    }

    public function test_clean_backup_verifies(): void
    {
        DB::table('work_order_media')->whereIn('id', [$this->media['missing'], $this->media['corrupt']])->delete();
        $result = app(BackupWriter::class)->write($this->root, app(DatabaseDumper::class));

        $this->assertSame(BackupWriter::COMPLETE, $result['manifest']['status']);
        $this->assertTrue(app(BackupVerifier::class)->verify($result['dir'])['ok']);
        $this->artisan('ops:backup-verify', ['backup_id' => $result['backup_id']])->assertSuccessful()->expectsOutputToContain('bukan bukti restore');
    }

    public function test_disallowed_disk_unsafe_path_and_size_mismatch_are_never_complete(): void
    {
        $wo = DB::table('work_order_media')->value('work_order_id');
        $okPath = DB::table('work_order_media')->where('id', $this->media['ok'])->value('storage_path');
        DB::table('work_order_media')->whereIn('id', [$this->media['missing'], $this->media['corrupt']])->delete();
        DB::table('work_order_media')->where('id', $this->media['ok'])->update(['size_bytes' => 999]);
        foreach (['../luar' => ['local', '../../.env'], 'disk' => ['public', 'work-orders/lain-a.jpg'], 'traversal-disk' => ['..', 'work-orders/lain-b.jpg']] as $label => [$disk, $path]) {
            DB::table('work_order_media')->insert([
                'id' => (string) Str::uuid(), 'work_order_id' => $wo, 'photo_type' => 'BEFORE', 'capture_source' => 'CAMERA',
                'disk' => $disk, 'storage_path' => $path, 'sha256' => hash('sha256', 'x'), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $result = app(BackupWriter::class)->write($this->root, app(DatabaseDumper::class));
        $m = $result['manifest'];

        $this->assertSame(BackupWriter::INCOMPLETE_MEDIA, $m['status']);
        $this->assertSame([MediaInventory::DISK_NOT_ALLOWED => 2, MediaInventory::SIZE_MISMATCH => 1, MediaInventory::UNSAFE_PATH => 1], $m['media']['by_status']);
        $this->assertSame(['local'], array_map('basename', glob($result['dir'].'/media/*', GLOB_ONLYDIR)));
        $verify = app(BackupVerifier::class)->verify($result['dir']);
        $this->assertFalse($verify['ok']);
        $this->assertContains('MEDIA_BERBEDA_DARI_UKURAN_DB work_order_media:'.$this->media['ok'], $verify['problems']);
        $this->artisan('ops:backup', ['--execute' => true, '--confirm-database' => (string) config('database.connections.'.config('database.default').'.database')])
            ->assertFailed()->expectsOutputToContain('TIDAK lengkap');
    }

    public function test_verifier_rejects_malformed_index_and_forged_complete_status_without_exceptions(): void
    {
        $result = app(BackupWriter::class)->write($this->root, app(DatabaseDumper::class));
        $dir = $result['dir'];
        $reseal = function (callable $change) use ($dir): void {
            $m = json_decode((string) file_get_contents($dir.'/manifest.json'), true);
            $m = $change($m);
            $m['media']['index_sha256'] = hash_file('sha256', $dir.'/media-index.csv');
            $json = json_encode($m, JSON_PRETTY_PRINT)."\n";
            file_put_contents($dir.'/manifest.json', $json);
            file_put_contents($dir.'/manifest.sha256', hash('sha256', $json)."  manifest.json\n");
        };

        // Manifest dipalsukan menjadi COMPLETE walau indeks memuat media bermasalah.
        $reseal(fn (array $m) => ['status' => BackupWriter::COMPLETE, 'media' => ['by_status' => [MediaInventory::OK => 3]] + $m['media']] + $m);
        $verify = app(BackupVerifier::class)->verify($dir);
        $this->assertFalse($verify['ok']);
        $this->assertContains('STATUS_MANIFEST_TIDAK_SESUAI_INDEKS', $verify['problems']);

        // Indeks rusak (kolom tidak lengkap, baris berisi array) dengan hash yang disegel ulang.
        file_put_contents($dir.'/media-index.csv', "table,id\nwork_order_media\n");
        $reseal(fn (array $m) => $m);
        $this->assertContains('INDEKS_MEDIA_HILANG_ATAU_RUSAK', app(BackupVerifier::class)->verify($dir)['problems']);

        // Folder diganti nama → ID tidak sesuai.
        rename($dir, $this->root.'/bkp-20200101T000000Z-abcdef');
        $this->assertSame(['ID_BACKUP_TIDAK_SESUAI_FOLDER'], app(BackupVerifier::class)->verify($this->root.'/bkp-20200101T000000Z-abcdef')['problems']);
    }

    public function test_incompatible_dump_tool_blocks_backup_and_fails_dry_run(): void
    {
        app(DatabaseDumper::class)->ready = false;

        $this->artisan('ops:backup')->assertFailed()->expectsOutputToContain('TIDAK SIAP');
        $this->artisan('ops:backup', ['--execute' => true, '--confirm-database' => (string) config('database.connections.'.config('database.default').'.database')])->assertFailed();
        $this->assertDirectoryDoesNotExist($this->root);

        $this->assertFalse(PgDumpDumper::compatible('17.12', 180007));
        $this->assertTrue(PgDumpDumper::compatible('18.7', 180007));
        $this->assertTrue(PgDumpDumper::compatible('18.1', 170012));
        // Koneksi bukan pgsql (tes SQLite): ditolak tanpa menjalankan proses dan tanpa exception.
        $this->assertFalse((new PgDumpDumper)->inspect()['ready']);
    }

    public function test_retention_plan_keeps_daily_weekly_monthly_and_never_deletes(): void
    {
        $now = CarbonImmutable::parse('2026-12-11T12:00:00Z');
        $backups = [];
        for ($d = 0; $d < 60; $d++) {
            $backups['bkp-'.$d] = $now->subDays($d);
        }
        $plan = RetentionPolicy::plan($backups, 7, 4, 3, $now);

        foreach (range(0, 6) as $d) {
            $this->assertContains('bkp-'.$d, $plan['keep']);
        }
        $this->assertContains('bkp-59', $plan['prune']);
        $this->assertLessThan(60, count($plan['keep']));
        $this->assertSame(60, count($plan['keep']) + count($plan['prune']));
    }
}
