<?php

namespace App\Services\Ops\Backup;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Inventaris media privat seluruh modul: setiap baris tabel media dibandingkan dengan berkas di disk
 * (ada, ukuran, SHA-256). Baca saja: tidak mengubah database maupun berkas. Dipakai audit media,
 * backup (daftar berkas yang disalin), dan verifikasi backup.
 */
final class MediaInventory
{
    /** Tabel yang menyimpan referensi berkas media (kolom disk, storage_path, sha256, size_bytes). */
    public const TABLES = ['work_order_media', 'inspection_finding_media', 'pasila_finding_media'];

    public const OK = 'OK';

    public const MISSING = 'MISSING';

    public const SIZE_MISMATCH = 'SIZE_MISMATCH';

    public const HASH_MISMATCH = 'HASH_MISMATCH';

    public const NO_DB_HASH = 'NO_DB_HASH';

    public const UNREADABLE = 'UNREADABLE';

    /** Nama disk di luar config backup.media_disks atau tidak sah; berkas tidak dibaca. */
    public const DISK_NOT_ALLOWED = 'DISK_NOT_ALLOWED';

    /** storage_path absolut, traversal, atau byte nol; berkas tidak dibaca. */
    public const UNSAFE_PATH = 'UNSAFE_PATH';

    /** Status yang berarti tidak ada salinan berkas di backup. */
    public const NOT_COPIED = [self::MISSING, self::UNREADABLE, self::DISK_NOT_ALLOWED, self::UNSAFE_PATH];

    /**
     * Baris media dari database. Panggil di dalam ReadOnlySnapshot bila dipakai untuk backup.
     *
     * @return array<int, array{table: string, id: string, disk: string, storage_path: string, sha256: ?string, size_bytes: ?int}>
     */
    public function records(): array
    {
        $out = [];
        foreach (self::TABLES as $table) {
            foreach (DB::table($table)->orderBy('id')->get(['id', 'disk', 'storage_path', 'sha256', 'size_bytes']) as $r) {
                $out[] = ['table' => $table, 'id' => (string) $r->id, 'disk' => (string) $r->disk, 'storage_path' => (string) $r->storage_path,
                    'sha256' => $r->sha256 !== null ? strtolower((string) $r->sha256) : null, 'size_bytes' => $r->size_bytes !== null ? (int) $r->size_bytes : null];
            }
        }

        return $out;
    }

    /**
     * Memeriksa satu berkas terhadap catatannya.
     *
     * @param  array{disk: string, storage_path: string, sha256: ?string, size_bytes: ?int}  $record
     * @return array{status: string, actual_sha256: ?string, actual_size: ?int}
     */
    public function check(array $record, bool $hash): array
    {
        if (! self::allowedDisk($record['disk'])) {
            return ['status' => self::DISK_NOT_ALLOWED, 'actual_sha256' => null, 'actual_size' => null];
        }
        if (! self::safePath($record['storage_path'])) {
            return ['status' => self::UNSAFE_PATH, 'actual_sha256' => null, 'actual_size' => null];
        }
        try {
            $disk = Storage::disk($record['disk']);
            if (! $disk->exists($record['storage_path'])) {
                return ['status' => self::MISSING, 'actual_sha256' => null, 'actual_size' => null];
            }
            $size = (int) $disk->size($record['storage_path']);
            if ($record['size_bytes'] !== null && $size !== $record['size_bytes']) {
                return ['status' => self::SIZE_MISMATCH, 'actual_sha256' => null, 'actual_size' => $size];
            }
            if (! $hash) {
                return ['status' => self::OK, 'actual_sha256' => null, 'actual_size' => $size];
            }
            $stream = $disk->readStream($record['storage_path']);
            if (! is_resource($stream)) {
                return ['status' => self::UNREADABLE, 'actual_sha256' => null, 'actual_size' => $size];
            }
            $ctx = hash_init('sha256');
            hash_update_stream($ctx, $stream);
            fclose($stream);
            $actual = hash_final($ctx);
            $status = $record['sha256'] === null ? self::NO_DB_HASH : ($actual === $record['sha256'] ? self::OK : self::HASH_MISMATCH);

            return ['status' => $status, 'actual_sha256' => $actual, 'actual_size' => $size];
        } catch (Throwable) {
            return ['status' => self::UNREADABLE, 'actual_sha256' => null, 'actual_size' => null];
        }
    }

    /**
     * @return array{records: int, by_status: array<string, int>, by_table: array<string, int>, problems: array<int, array<string, mixed>>, hashed: bool}
     */
    public function audit(bool $hash, int $problemLimit = 50): array
    {
        $byStatus = [];
        $byTable = [];
        $problems = [];
        $records = $this->records();
        foreach ($records as $record) {
            $result = $this->check($record, $hash);
            $byStatus[$result['status']] = ($byStatus[$result['status']] ?? 0) + 1;
            $byTable[$record['table']] = ($byTable[$record['table']] ?? 0) + 1;
            if ($result['status'] !== self::OK && count($problems) < $problemLimit) {
                // Tanpa path lengkap: cukup tabel, id, dan status untuk ditindaklanjuti Admin.
                $problems[] = ['table' => $record['table'], 'id' => $record['id'], 'status' => $result['status']];
            }
        }
        ksort($byStatus);

        return ['records' => count($records), 'by_status' => $byStatus, 'by_table' => $byTable, 'problems' => $problems, 'hashed' => $hash];
    }

    /** Nama disk sederhana yang terdaftar di config backup.media_disks. */
    public static function allowedDisk(string $disk): bool
    {
        return self::safeDiskName($disk) && in_array($disk, (array) config('backup.media_disks', []), true);
    }

    /** Nama disk aman dipakai sebagai satu segmen folder (tanpa pemisah path atau titik). */
    public static function safeDiskName(string $disk): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/', $disk) === 1;
    }

    /** Path relatif saja; tanpa traversal, path absolut, atau byte nol. */
    public static function safePath(string $path): bool
    {
        return $path !== '' && ! str_contains($path, "\0") && ! str_starts_with($path, '/') && ! str_starts_with($path, '\\')
            && preg_match('/^[A-Za-z]:/', $path) !== 1 && ! in_array('..', preg_split('#[/\\\\]#', $path), true);
    }
}
