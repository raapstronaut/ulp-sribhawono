<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Services\Admin\OperationalReadiness;
use App\Services\Admin\ServerHealthProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Regresi insiden 10/12/2026: server LAN via `php artisan serve` kehilangan TEMP/TMP sehingga semua
 * laporan berfoto ditolak 422 "failed to upload", sementara Dashboard tetap menampilkan siap.
 */
class ServerHealthProbeTest extends TestCase
{
    use RefreshDatabase;

    /** @param  array<string, string>  $ini */
    private function probe(array $ini = []): ServerHealthProbe
    {
        return new class($ini) extends ServerHealthProbe
        {
            /** @param  array<string, string>  $overrides */
            public function __construct(private readonly array $overrides) {}

            protected function ini(string $key): string
            {
                return $this->overrides[$key] ?? parent::ini($key);
            }
        };
    }

    private function itemsNotOk(): array
    {
        return collect(app(OperationalReadiness::class)->check()['items'])
            ->reject(fn (array $item) => $item['ok'])->pluck('key')->filter(fn (string $key) => str_starts_with($key, 'server.'))->values()->all();
    }

    public function test_healthy_test_process_passes_every_server_check(): void
    {
        $probe = new ServerHealthProbe;

        $this->assertTrue($probe->uploadTemp()['ok']);
        $this->assertTrue($probe->mediaStorage()['ok']);
        $this->assertSame(['ok' => true, 'pending' => [], 'error' => null], $probe->migrations());
        $this->assertSame([], $this->itemsNotOk());
    }

    public function test_unwritable_or_missing_upload_temp_dir_fails_and_is_shown_on_dashboard(): void
    {
        $missing = storage_path('framework/testing/tidak-ada-'.uniqid());
        $this->assertFalse($this->probe(['upload_tmp_dir' => $missing])->uploadTemp()['ok']);

        // Path yang berupa file, bukan folder.
        $file = tempnam(sys_get_temp_dir(), 'ulp');
        try {
            $this->assertFalse($this->probe(['upload_tmp_dir' => $file])->uploadTemp()['ok']);
        } finally {
            @unlink($file);
        }

        $this->assertFalse($this->probe(['file_uploads' => '0'])->uploadTemp()['ok']);

        $this->app->instance(ServerHealthProbe::class, $this->probe(['upload_tmp_dir' => $missing]));
        $this->assertSame(['server.upload_temp'], $this->itemsNotOk());
        $this->assertSame('partial', app(OperationalReadiness::class)->check()['state']);

        $this->actingAs(User::factory()->admin()->create())->get('/admin/dashboard')->assertOk()
            ->assertSee('data-readiness-item="server.upload_temp" data-readiness-ok="0"', false)
            ->assertSee('Semua laporan berfoto dari aplikasi ditolak 422')
            ->assertSee('backend/scripts/serve-lan.ps1');
    }

    public function test_upload_limits_below_the_mobile_contract_minimum_fail(): void
    {
        $this->assertTrue($this->probe(['upload_max_filesize' => '2M', 'post_max_size' => '8M', 'max_file_uploads' => '20'])->uploadLimits()['ok']);
        $this->assertTrue($this->probe(['upload_max_filesize' => '10M', 'post_max_size' => '0', 'max_file_uploads' => '30'])->uploadLimits()['ok']);

        $this->assertFalse($this->probe(['upload_max_filesize' => '1M', 'post_max_size' => '8M', 'max_file_uploads' => '20'])->uploadLimits()['ok']);
        $this->assertFalse($this->probe(['upload_max_filesize' => '2M', 'post_max_size' => '4M', 'max_file_uploads' => '20'])->uploadLimits()['ok']);
        $this->assertFalse($this->probe(['upload_max_filesize' => '2M', 'post_max_size' => '8M', 'max_file_uploads' => '1'])->uploadLimits()['ok']);

        $this->app->instance(ServerHealthProbe::class, $this->probe(['upload_max_filesize' => '10M', 'post_max_size' => '32M', 'max_file_uploads' => '30']));
        $detail = collect(app(OperationalReadiness::class)->check()['items'])->firstWhere('key', 'server.upload_limits')['detail'];
        $this->assertSame('per foto 10 MB · per kirim 32 MB · maks 30 file (aturan aplikasi 10 MB/foto)', $detail);
    }

    public function test_ini_byte_values_are_parsed_like_php(): void
    {
        $this->assertSame(2 * 1024 * 1024, ServerHealthProbe::iniBytes('2M'));
        $this->assertSame(512 * 1024, ServerHealthProbe::iniBytes('512k'));
        $this->assertSame(1024 ** 3, ServerHealthProbe::iniBytes(' 1G '));
        $this->assertSame(8388608, ServerHealthProbe::iniBytes('8388608'));
        $this->assertSame(0, ServerHealthProbe::iniBytes(''));
        $this->assertSame(0, ServerHealthProbe::iniBytes('abc'));
    }

    public function test_missing_or_undefined_media_disk_fails(): void
    {
        config(['filesystems.disks.local.root' => storage_path('framework/testing/tidak-ada-'.uniqid())]);
        $result = (new ServerHealthProbe)->mediaStorage();
        $this->assertFalse($result['ok']);
        $this->assertSame('local', $result['disk']);

        config(['filesystems.media_disk' => 'tidak_terdefinisi']);
        $this->assertSame(['ok' => false, 'disk' => 'tidak_terdefinisi', 'driver' => null, 'error' => 'Disk tidak terdefinisi di config/filesystems.php.'], (new ServerHealthProbe)->mediaStorage());
        $this->assertContains('server.media_storage', $this->itemsNotOk());
    }

    public function test_probes_leave_no_files_behind(): void
    {
        $dir = storage_path('framework/testing/probe-'.uniqid());
        mkdir($dir, 0700, true);
        try {
            $this->assertTrue($this->probe(['upload_tmp_dir' => $dir])->uploadTemp()['ok']);
            config(['filesystems.disks.local.root' => $dir]);
            $this->assertTrue((new ServerHealthProbe)->mediaStorage()['ok']);
            $this->assertSame(['.', '..'], scandir($dir));
        } finally {
            array_map('unlink', glob($dir.'/*') ?: []);
            rmdir($dir);
        }

        // Disk non-local (mis. S3): probe ditulis lalu dihapus lewat Storage.
        config(['filesystems.disks.remote_probe' => ['driver' => 's3'], 'filesystems.media_disk' => 'remote_probe']);
        Storage::fake('remote_probe');
        $this->assertSame(['ok' => true, 'disk' => 'remote_probe', 'driver' => 's3', 'error' => null], (new ServerHealthProbe)->mediaStorage());
        $this->assertSame([], Storage::disk('remote_probe')->allFiles());
    }

    public function test_failures_never_show_exception_details_on_the_dashboard(): void
    {
        $secret = 'host=10.9.8.7 port=5432 database=rahasia_prod password=bocor';
        Storage::extend('meledak', fn () => throw new RuntimeException($secret));
        config(['filesystems.disks.meledak' => ['driver' => 'meledak'], 'filesystems.media_disk' => 'meledak']);
        $this->app->instance('migrator', new class($secret)
        {
            public function __construct(private readonly string $secret) {}

            /** Setiap pemanggilan migrator gagal dengan pesan yang memuat detail koneksi. */
            public function __call(string $method, array $arguments): never
            {
                throw new RuntimeException($this->secret);
            }
        });

        Log::spy();
        $probe = new ServerHealthProbe;
        $this->assertSame('RuntimeException (rincian di log server)', $probe->mediaStorage()['error']);
        $this->assertSame(['ok' => false, 'pending' => [], 'error' => 'RuntimeException (rincian di log server)'], $probe->migrations());

        $this->actingAs(User::factory()->admin()->create())->get('/admin/dashboard')->assertOk()
            ->assertSee('data-readiness-item="server.media_storage" data-readiness-ok="0"', false)
            ->assertSee('data-readiness-item="server.migrations" data-readiness-ok="0"', false)
            ->assertDontSee('10.9.8.7')->assertDontSee('rahasia_prod')->assertDontSee('bocor');

        // Log server tidak memuat pesan exception sama sekali: hanya konteks allowlist.
        Log::shouldHaveReceived('warning')->withArgs(function (string $event, array $context): bool {
            if (! str_ends_with($event, '_probe_failed')) {
                return false;
            }
            $this->assertSame([], array_diff(array_keys($context), ['check', 'exception', 'code', 'at', 'previous', 'disk', 'driver']));
            foreach (['bocor', 'rahasia_prod', '10.9.8.7', 'password'] as $leak) {
                $this->assertStringNotContainsString($leak, json_encode($context));
            }

            return true;
        })->atLeast()->times(2);
    }

    public function test_diagnostics_keep_only_short_error_codes_never_free_text(): void
    {
        $sqlState = ServerHealthProbe::diagnostics('migrations', new \PDOException('x', 0));
        $this->assertSame('0', $sqlState['code']);
        $withText = new class('host=db password=bocor') extends RuntimeException
        {
            public function __construct(string $m)
            {
                parent::__construct($m);
                $this->code = 'password=bocor';
            }
        };
        $this->assertSame('-', ServerHealthProbe::diagnostics('media', $withText)['code']);
        $this->assertStringNotContainsString('bocor', json_encode(ServerHealthProbe::diagnostics('media', $withText)));
    }

    public function test_pending_migration_is_named_on_the_dashboard(): void
    {
        $name = DB::table('migrations')->orderByDesc('id')->value('migration');
        DB::table('migrations')->where('migration', $name)->delete();

        $this->assertSame([$name], (new ServerHealthProbe)->migrations()['pending']);
        $this->assertSame(['server.migrations'], $this->itemsNotOk());

        $this->actingAs(User::factory()->admin()->create())->get('/admin/dashboard')->assertOk()
            ->assertSee('1 belum dijalankan: '.$name)
            ->assertSee('Jalankan migration hanya setelah disetujui.');
    }
}
