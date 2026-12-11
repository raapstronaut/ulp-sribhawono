<?php

namespace Tests\Feature\Ops;

use App\Services\Admin\ProductionPreflight;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Preflight produksi: baca saja, status terpisah, tanpa membocorkan secret. */
class ProductionPreflightTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{status: string, detail: string}> */
    private function checks(): array
    {
        return collect(app(ProductionPreflight::class)->run()['checks'])->keyBy('key')->all();
    }

    public function test_development_only_requirements_are_not_applicable_rather_than_failures(): void
    {
        config(['app.debug' => true, 'app.url' => 'http://localhost', 'session.secure' => false]);
        $checks = $this->checks();

        $this->assertSame(ProductionPreflight::NOT_APPLICABLE, $checks['app.env_debug']['status']);
        $this->assertSame(ProductionPreflight::NOT_APPLICABLE, $checks['app.url']['status']);
        $this->assertSame(ProductionPreflight::NOT_APPLICABLE, $checks['session.cookie']['status']);
        $this->assertSame(ProductionPreflight::UNVERIFIED, $checks['app.tls_termination']['status']);
        $this->assertSame(ProductionPreflight::UNVERIFIED, $checks['scheduler.runner']['status']);
        $this->assertSame(ProductionPreflight::PASS, $checks['db.connectivity']['status']);
    }

    public function test_production_misconfiguration_fails(): void
    {
        $this->app['env'] = 'production';
        config(['app.debug' => true, 'app.url' => 'http://192.168.1.20:8000', 'session.secure' => false, 'cache.default' => 'array', 'app.key' => '']);
        $checks = $this->checks();

        foreach (['app.env_debug', 'app.url', 'session.cookie', 'cache.store', 'app.key', 'db.driver'] as $key) {
            $this->assertSame(ProductionPreflight::FAIL, $checks[$key]['status'], $key);
        }
    }

    public function test_database_session_driver_without_sessions_table_fails_even_in_development(): void
    {
        config(['session.driver' => 'database', 'session.table' => 'sessions_tidak_ada']);
        $check = $this->checks()['session.driver'];

        $this->assertSame(ProductionPreflight::FAIL, $check['status']);
        $this->assertStringContainsString('tabel sesi tidak ada', $check['detail']);
    }

    public function test_vite_manifest_must_be_valid_and_contain_layout_entries_and_files(): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ulp-vite-'.uniqid();
        mkdir($dir.'/assets', 0700, true);
        try {
            $this->assertFalse(ProductionPreflight::viteManifest($dir)['ok']);
            file_put_contents($dir.'/manifest.json', '{rusak');
            $this->assertStringContainsString('tidak sah', ProductionPreflight::viteManifest($dir)['detail']);
            file_put_contents($dir.'/manifest.json', json_encode(['resources/js/app.js' => ['file' => 'assets/app.js']]));
            file_put_contents($dir.'/assets/app.js', '');
            $this->assertStringContainsString('resources/css/app.css', ProductionPreflight::viteManifest($dir)['detail']);
            file_put_contents($dir.'/manifest.json', json_encode([
                'resources/js/app.js' => ['file' => 'assets/app.js', 'css' => ['assets/hilang.css']],
                'resources/css/app.css' => ['file' => 'assets/app.css'],
            ]));
            file_put_contents($dir.'/assets/app.css', '');
            $this->assertStringContainsString('berkas hilang: 1', ProductionPreflight::viteManifest($dir)['detail']);
            file_put_contents($dir.'/assets/hilang.css', '');
            $this->assertTrue(ProductionPreflight::viteManifest($dir)['ok']);
        } finally {
            array_map('unlink', glob($dir.'/assets/*') ?: []);
            @unlink($dir.'/manifest.json');
            @rmdir($dir.'/assets');
            @rmdir($dir);
        }
    }

    public function test_unverified_is_never_production_ready_and_exit_zero_is_not_readiness(): void
    {
        $result = app(ProductionPreflight::class)->run();

        $this->assertFalse($result['production_ready']);
        $this->assertSame('cli', collect($result['checks'])->firstWhere('key', 'php.upload_limits')['scope']);
        $this->assertSame(ProductionPreflight::UNVERIFIED, collect($result['checks'])->firstWhere('key', 'php.http_server')['status']);
        // Koneksi tes bukan pgsql: alat backup tidak siap → FAIL, bukan dilewati.
        $this->assertSame(ProductionPreflight::FAIL, collect($result['checks'])->firstWhere('key', 'backup.pg_dump')['status']);
        $this->artisan('ops:preflight')->expectsOutputToContain('Siap produksi: TIDAK');
        $this->artisan('ops:preflight', ['--strict' => true])->assertFailed();
    }

    public function test_activated_generator_is_flagged_for_manual_approval_check(): void
    {
        config(['apkuk.generator.enabled' => true]);

        $this->assertSame(ProductionPreflight::UNVERIFIED, $this->checks()['guard.apkuk.generator.enabled']['status']);
    }

    public function test_output_never_contains_secrets(): void
    {
        $key = 'base64:'.base64_encode(str_repeat('k', 32));
        config(['app.key' => $key, 'database.connections.pgsql.password' => 'S3cretDbPw!', 'database.connections.pgsql.url' => 'postgres://u:S3cretDbPw!@db.example/x']);

        $this->artisan('ops:preflight', ['--json' => true])->doesntExpectOutputToContain('S3cretDbPw')->doesntExpectOutputToContain(substr($key, 7));
        $this->assertSame(ProductionPreflight::PASS, $this->checks()['app.key']['status']);
    }

    public function test_trusted_proxies_are_configurable_and_default_keeps_previous_behaviour(): void
    {
        Route::get('/_test/proxy', fn () => response()->json(['ip' => request()->ip()]));
        $headers = ['X-Forwarded-For' => '203.0.113.9'];

        // Bawaan '*': header dari klien dipercaya (perilaku sebelumnya).
        $this->getJson('/_test/proxy', $headers)->assertExactJson(['ip' => '203.0.113.9']);

        // Daftar eksplisit: klien langsung (bukan proxy terdaftar) tidak dapat memalsukan IP.
        config(['app.trusted_proxies' => '10.0.0.1']);
        $this->getJson('/_test/proxy', $headers)->assertExactJson(['ip' => '127.0.0.1']);

        // Dari proxy terdaftar, IP klien asli tetap terbaca.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->getJson('/_test/proxy', $headers)->assertExactJson(['ip' => '203.0.113.9']);
    }
}
