<?php

namespace App\Console\Commands;

use App\Support\Demo\OperationalDemoSeeder;
use App\Support\DemoEnvironment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Prepares the isolated OPERATIONAL DEMO database (database/demo.sqlite) under
 * APP_ENV=demo. Refuses every other database (local PostgreSQL dev, Neon,
 * Railway, database.sqlite). Never runs migrate:fresh; --rebuild only deletes
 * the verified demo file itself. Never enables scheduler or WO generator.
 */
final class PrepareOperationalDemo extends Command
{
    protected $signature = 'demo:prepare
        {--rebuild : Hapus file database/demo.sqlite (hanya file demo terverifikasi) lalu bangun ulang}
        {--reset-passwords : Set ulang password akun demo dari DEMO_PASSWORD}
        {--check : Hanya tampilkan identitas database demo, tanpa menulis}';

    protected $description = 'Siapkan database demo operasional terisolasi (SQLite) dengan data sintetis berlabel DEMO';

    public function handle(): int
    {
        $this->identity();
        if (($reason = DemoEnvironment::refusal()) !== null) {
            $this->error('DITOLAK: '.$reason.' Jalankan dengan APP_ENV=demo (file .env.demo). Tidak ada yang ditulis.');

            return self::FAILURE;
        }
        if ($this->option('check')) {
            $this->info('Identitas database demo terverifikasi. Mode --check: tidak ada yang ditulis.');

            return self::SUCCESS;
        }

        $path = DemoEnvironment::databasePath();
        if ($this->option('rebuild') && is_file($path)) {
            DB::disconnect();
            foreach ([$path, $path.'-wal', $path.'-shm', $path.'-journal'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            // Only the demo-owned media folders; never storage/app/private (dev media).
            foreach ([storage_path('app/demo'), storage_path('app/demo-seed-photos')] as $dir) {
                if (is_dir($dir)) {
                    File::deleteDirectory($dir);
                }
            }
            $this->warn('File demo lama dan media demo dihapus: '.$path);
        }
        if (! is_file($path)) {
            touch($path);
            $this->line('File demo baru dibuat: '.$path);
        }

        DemoEnvironment::assertIsolated(); // re-verify immediately before writing
        $this->info('Migrasi (tanpa fresh) ke database demo...');
        if ($this->call('migrate', ['--force' => true]) !== self::SUCCESS) {
            $this->error('Migrasi gagal.');

            return self::FAILURE;
        }

        DemoEnvironment::assertIsolated();
        try {
            $result = (new OperationalDemoSeeder((bool) $this->option('reset-passwords')))->run();
        } catch (Throwable $e) {
            $this->error('Seeder demo gagal: '.$e->getMessage());

            return self::FAILURE;
        }
        foreach ($result['log'] as $line) {
            $this->line(' • '.$line);
        }
        foreach ($result['warnings'] as $line) {
            $this->warn(' ! '.$line);
        }
        $this->info('Akun demo: '.implode(', ', array_keys(OperationalDemoSeeder::ACCOUNTS)).'. Password = nilai DEMO_PASSWORD di .env.demo (tidak dicetak).');
        $this->info('Generator WO & scheduler tetap nonaktif. Selesai.');

        return self::SUCCESS;
    }

    private function identity(): void
    {
        $id = DemoEnvironment::identity();
        $this->table(['Identitas', 'Nilai'], array_map(fn ($k, $v) => [$k, is_bool($v) ? ($v ? 'ya' : 'tidak') : (string) $v], array_keys($id), $id));
    }
}
