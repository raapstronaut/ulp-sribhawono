<?php

namespace App\Console\Commands;

use App\Services\Ops\Backup\BackupVerifier;
use Illuminate\Console\Command;

/** Verifikasi artefak backup (hash dan kelengkapan media). Tidak melakukan restore. */
final class BackupVerifyCommand extends Command
{
    protected $signature = 'ops:backup-verify {backup_id : Folder bkp-* di bawah config backup.root}';

    protected $description = 'Verifikasi artefak backup tanpa restore';

    public function handle(BackupVerifier $verifier): int
    {
        $id = (string) $this->argument('backup_id');
        if (preg_match('/^bkp-\d{8}T\d{6}Z-[0-9a-f]{6}$/', $id) !== 1) {
            $this->error('Format backup_id tidak sah.');

            return self::FAILURE;
        }
        $result = $verifier->verify(config('backup.root').'/'.$id);
        $this->line(($result['ok'] ? 'LULUS' : 'GAGAL').' · status manifest '.($result['status'] ?? '-')." · media diperiksa {$result['checked_media']}");
        foreach (array_slice($result['problems'], 0, 50) as $p) {
            $this->warn($p);
        }
        $this->warn('Lulus verifikasi artefak bukan bukti restore berhasil.');

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
