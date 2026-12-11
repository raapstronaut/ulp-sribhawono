<?php

namespace App\Console\Commands;

use App\Services\Ops\Backup\BackupException;
use App\Services\Ops\Backup\BackupWriter;
use App\Services\Ops\Backup\DatabaseDumper;
use App\Services\Ops\Backup\MediaInventory;
use App\Services\Ops\Backup\RetentionPolicy;
use App\Services\Vegetation\ReadOnlySnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Backup database + media privat. Bawaan: rencana (dry-run) tanpa menulis apa pun. Eksekusi hanya
 * dengan --execute DAN --confirm-database=<nama database aktif>, agar backup fisik database utama
 * tidak terjadi tanpa sengaja. Tidak ada penghapusan backup: retensi hanya ditampilkan (USULAN).
 */
final class BackupCommand extends Command
{
    protected $signature = 'ops:backup
        {--execute : Jalankan backup (tanpa ini hanya rencana)}
        {--confirm-database= : Wajib sama dengan nama database aktif saat --execute}';

    protected $description = 'Backup database dan media privat dengan manifest SHA-256 (bawaan: dry-run)';

    public function handle(MediaInventory $inventory, BackupWriter $writer, DatabaseDumper $dumper): int
    {
        $database = (string) config('database.connections.'.config('database.default').'.database');
        $root = (string) config('backup.root');
        [$records] = ReadOnlySnapshot::run(DB::connection(), fn () => [$inventory->records()]);
        $this->line('Database: '.config('database.default').' · '.$database);
        $this->line('Media: '.count($records).' catatan dari '.implode(', ', MediaInventory::TABLES));
        $this->line('Tujuan: '.$root);
        $tool = $dumper->inspect();
        $this->line('Alat dump: '.($tool['ready'] ? 'SIAP' : 'TIDAK SIAP').' · '.$tool['detail']);

        $existing = [];
        foreach (glob($root.'/bkp-*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (preg_match('/^bkp-(\d{8}T\d{6}Z)-/', basename($dir), $m) === 1) {
                $existing[basename($dir)] = CarbonImmutable::createFromFormat('Ymd\THis\Z', $m[1], 'UTC');
            }
        }
        $r = config('backup.retention');
        $plan = RetentionPolicy::plan($existing, (int) $r['keep_daily'], (int) $r['keep_weekly'], (int) $r['keep_monthly'], CarbonImmutable::now());
        $this->line("Retensi ({$r['status']}): simpan ".count($plan['keep']).' · akan dipangkas '.count($plan['prune']).' (tidak dihapus otomatis)');

        if (! $this->option('execute')) {
            $this->info('Dry-run: tidak ada yang ditulis. Eksekusi: --execute --confirm-database=<nama database>.');

            return $tool['ready'] ? self::SUCCESS : self::FAILURE;
        }
        if (! $tool['ready']) {
            $this->error('Ditolak: alat dump belum siap.');

            return self::FAILURE;
        }
        if ((string) $this->option('confirm-database') !== $database) {
            $this->error('Ditolak: --confirm-database tidak sama dengan database aktif.');

            return self::FAILURE;
        }

        try {
            $result = $writer->write($root, $dumper);
        } catch (BackupException $e) {
            $this->error('Backup gagal: '.$e->getMessage());

            return self::FAILURE;
        }
        $m = $result['manifest'];
        $this->info("Backup {$result['backup_id']} · status {$m['status']} · media ".json_encode($m['media']['by_status']));
        $this->warn('Restore belum terverifikasi. Jalankan ops:backup-verify dan uji restore di database terisolasi yang disetujui.');

        if ($m['status'] !== BackupWriter::COMPLETE) {
            $this->error('Backup TIDAK lengkap: ada media yang tidak tersalin atau tidak cocok dengan database.');
        }

        return $m['status'] === BackupWriter::COMPLETE ? self::SUCCESS : self::FAILURE;
    }
}
