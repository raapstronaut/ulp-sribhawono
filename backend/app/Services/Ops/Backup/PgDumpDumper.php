<?php

namespace App\Services\Ops\Backup;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * pg_dump format custom (snapshot konsisten satu transaksi), tanpa owner/privilege agar dapat
 * dipulihkan ke database terisolasi. Password hanya lewat env PGPASSWORD proses anak; tidak pernah
 * menjadi argumen, keluaran, atau pesan galat. Galat proses tidak diteruskan apa adanya.
 */
final class PgDumpDumper implements DatabaseDumper
{
    public function inspect(): array
    {
        $out = ['ready' => false, 'detail' => '', 'client_version' => null, 'server_version' => null];
        $c = config('database.connections.pgsql');
        if (config('database.default') !== 'pgsql' || filled($c['url'] ?? null)) {
            return ['detail' => 'backup database hanya untuk koneksi pgsql tanpa DB_URL'] + $out;
        }
        try {
            $version = Process::timeout(30)->run([$this->binary(), '--version']);
            $client = $version->successful() && preg_match('/(\d+)(?:\.(\d+))?/', $version->output(), $m) === 1 ? $m[0] : null;
        } catch (Throwable) {
            $client = null;
        }
        if ($client === null) {
            return ['detail' => 'pg_dump tidak ditemukan atau tidak dapat dijalankan (atur BACKUP_PG_DUMP)'] + $out;
        }
        try {
            $num = (int) DB::connection('pgsql')->selectOne('show server_version_num')->server_version_num;
        } catch (Throwable) {
            return ['detail' => 'versi server PostgreSQL tidak dapat dibaca', 'client_version' => $client] + $out;
        }
        $server = intdiv($num, 10000).'.'.($num % 10000);
        $ready = self::compatible($client, $num);

        return [
            'ready' => $ready,
            'detail' => "pg_dump {$client} · server {$server}".($ready ? ' · kompatibel' : ' · TIDAK kompatibel: versi mayor pg_dump harus >= server (atur BACKUP_PG_DUMP ke biner yang sesuai)'),
            'client_version' => $client,
            'server_version' => $server,
        ];
    }

    public function dump(string $targetFile): array
    {
        $check = $this->inspect();
        if (! $check['ready']) {
            throw new BackupException($check['detail']);
        }
        $c = config('database.connections.pgsql');
        $env = ['PGPASSWORD' => (string) ($c['password'] ?? ''), 'PGCONNECT_TIMEOUT' => '15'];
        if (filled($c['sslmode'] ?? null)) {
            $env['PGSSLMODE'] = (string) $c['sslmode'];
        }
        try {
            $result = Process::env($env)->timeout(3600)->run([
                $this->binary(), '--format=custom', '--no-owner', '--no-privileges', '--no-password',
                '--host='.$c['host'], '--port='.$c['port'], '--username='.$c['username'],
                '--file='.$targetFile, (string) $c['database'],
            ]);
        } catch (Throwable $e) {
            throw new BackupException('pg_dump gagal ('.class_basename($e).'); rincian tidak ditampilkan.');
        }
        if (! $result->successful() || ! is_file($targetFile) || filesize($targetFile) === 0) {
            throw new BackupException('pg_dump gagal (exit '.$result->exitCode().'); rincian tidak ditampilkan.');
        }

        return ['tool' => 'pg_dump '.$check['client_version'].' (server '.$check['server_version'].')', 'format' => 'pg_dump custom'];
    }

    /** pg_dump hanya dapat men-dump server dengan versi mayor yang sama atau lebih lama. */
    public static function compatible(string $clientVersion, int $serverVersionNum): bool
    {
        return (int) $clientVersion >= intdiv($serverVersionNum, 10000);
    }

    private function binary(): string
    {
        return (string) config('backup.pg_dump_binary', 'pg_dump') ?: 'pg_dump';
    }
}
