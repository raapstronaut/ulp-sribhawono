<?php

namespace App\Services\Admin;

use App\Services\Work\MediaStore;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pemeriksaan nyata terhadap PROSES server yang sedang melayani request (bukan konfigurasi di
 * atas kertas): apakah PHP dapat menerima unggahan foto, apakah disk media dapat ditulisi, dan
 * apakah semua migration sudah dijalankan.
 *
 * Latar: server LAN yang dijalankan `php artisan serve` di Windows kehilangan TEMP/TMP (env tidak
 * diteruskan ke server anak), sehingga SEMUA laporan berfoto ditolak 422 "failed to upload"
 * tanpa tanda apa pun di Web Admin. Probe ini membuat kondisi itu terlihat di Dashboard.
 *
 * Satu-satunya efek samping: file kosong sementara dibuat lalu langsung dihapus di folder temp
 * unggahan dan di root disk media. Tidak menyentuh database selain membaca tabel migrations.
 */
class ServerHealthProbe
{
    /** Batas minimum yang dijanjikan ke aplikasi (docs/MOBILE_API_GUIDE.md §9: foto dikompres, total < 7 MB). */
    public const MIN_FILE_BYTES = 2 * 1024 * 1024;

    public const MIN_POST_BYTES = 8 * 1024 * 1024;

    /** Laporan penyelesaian wajib minimal satu foto BEFORE dan satu AFTER. */
    public const MIN_FILE_UPLOADS = 2;

    /** @return array{ok: bool, path: string, file_uploads: bool} */
    public function uploadTemp(): array
    {
        $dir = $this->uploadTempDir();
        $fileUploads = filter_var($this->ini('file_uploads'), FILTER_VALIDATE_BOOLEAN);

        return ['ok' => $fileUploads && self::canCreateFileIn($dir), 'path' => $dir, 'file_uploads' => $fileUploads];
    }

    /** @return array{ok: bool, file_bytes: int, post_bytes: int, max_files: int, app_file_bytes: int} */
    public function uploadLimits(): array
    {
        $file = self::iniBytes($this->ini('upload_max_filesize'));
        $post = self::iniBytes($this->ini('post_max_size'));
        $files = (int) $this->ini('max_file_uploads');

        return [
            // post_max_size 0 = tanpa batas.
            'ok' => $file >= self::MIN_FILE_BYTES && ($post === 0 || $post >= self::MIN_POST_BYTES) && $files >= self::MIN_FILE_UPLOADS,
            'file_bytes' => $file,
            'post_bytes' => $post,
            'max_files' => $files,
            'app_file_bytes' => MediaStore::MAX_KILOBYTES * 1024,
        ];
    }

    /** @return array{ok: bool, disk: string, driver: ?string, error: ?string} */
    public function mediaStorage(): array
    {
        $disk = app(MediaStore::class)->disk();
        $config = config("filesystems.disks.{$disk}");
        if (! is_array($config)) {
            return ['ok' => false, 'disk' => $disk, 'driver' => null, 'error' => 'Disk tidak terdefinisi di config/filesystems.php.'];
        }
        $driver = (string) ($config['driver'] ?? '');

        if ($driver === 'local') {
            $root = (string) ($config['root'] ?? '');
            $ok = $root !== '' && is_dir($root) && self::canCreateFileIn($root);

            return ['ok' => $ok, 'disk' => $disk, 'driver' => $driver, 'error' => $ok ? null : 'Folder root disk tidak ada atau tidak dapat ditulisi.'];
        }

        $probe = '.readiness/probe-'.Str::uuid().'.txt';
        $written = false;
        try {
            $written = Storage::disk($disk)->put($probe, '') !== false;

            return ['ok' => $written, 'disk' => $disk, 'driver' => $driver, 'error' => $written ? null : 'Disk menolak penulisan.'];
        } catch (Throwable $e) {
            return ['ok' => false, 'disk' => $disk, 'driver' => $driver, 'error' => self::safeError('media', $e, ['disk' => $disk, 'driver' => $driver])];
        } finally {
            if ($written) {
                // File probe tidak boleh tertinggal walau penghapusan pertama gagal di tengah jalan.
                try {
                    Storage::disk($disk)->delete($probe);
                } catch (Throwable $e) {
                    Log::warning('readiness.media_probe_cleanup_failed', ['disk' => $disk, 'path' => $probe, 'exception' => $e::class]);
                }
            }
        }
    }

    /** @return array{ok: bool, pending: array<int, string>, error: ?string} */
    public function migrations(): array
    {
        try {
            /** @var Migrator $migrator */
            $migrator = app('migrator');
            $files = array_keys($migrator->getMigrationFiles(array_merge([database_path('migrations')], $migrator->paths())));
            $ran = $migrator->repositoryExists() ? $migrator->getRepository()->getRan() : [];
            $pending = array_values(array_diff($files, $ran));
            sort($pending);

            return ['ok' => $pending === [], 'pending' => $pending, 'error' => null];
        } catch (Throwable $e) {
            return ['ok' => false, 'pending' => [], 'error' => self::safeError('migrations', $e)];
        }
    }

    protected function uploadTempDir(): string
    {
        $configured = $this->ini('upload_tmp_dir');

        return $configured !== '' ? $configured : sys_get_temp_dir();
    }

    /** Kunci konteks diagnostik yang boleh dicatat (nilai konfigurasi non-rahasia). */
    private const LOG_CONTEXT_ALLOWLIST = ['disk', 'driver'];

    /**
     * Pesan exception TIDAK ditampilkan di Dashboard dan TIDAK dicatat ke log: QueryException memuat
     * host, port, nama database, dan SQL; exception storage/koneksi dapat memuat endpoint atau
     * kredensial. Log hanya berisi kode pemeriksaan, kelas exception, kode galat (mis. SQLSTATE),
     * lokasi lempar, kelas exception sebelumnya, dan konteks yang ada di allowlist.
     *
     * @param  array<string, mixed>  $context
     */
    private static function safeError(string $check, Throwable $e, array $context = []): string
    {
        $allowed = array_intersect_key($context, array_flip(self::LOG_CONTEXT_ALLOWLIST));
        Log::warning("readiness.{$check}_probe_failed", self::diagnostics($check, $e) + array_map(
            fn (mixed $v) => is_scalar($v) || $v === null ? $v : get_debug_type($v),
            $allowed,
        ));

        return class_basename($e).' (rincian di log server)';
    }

    /**
     * @return array{check: string, exception: string, code: string, at: string, previous: ?string}
     */
    public static function diagnostics(string $check, Throwable $e): array
    {
        $code = (string) $e->getCode();

        return [
            'check' => $check,
            'exception' => $e::class,
            // Kode galat hanya bila berbentuk kode pendek (angka/SQLSTATE), bukan teks bebas.
            'code' => preg_match('/^[A-Z0-9]{1,10}$/i', $code) ? $code : '-',
            'at' => basename($e->getFile()).':'.$e->getLine(),
            'previous' => $e->getPrevious() !== null ? $e->getPrevious()::class : null,
        ];
    }

    protected function ini(string $key): string
    {
        return (string) ini_get($key);
    }

    /** Nilai ini PHP (mis. "2M", "512K", "1G", "8388608") dalam byte. */
    public static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || ! preg_match('/^(\d+)\s*([KMG]?)$/i', $value, $m)) {
            return 0;
        }

        return (int) $m[1] * match (strtoupper($m[2])) {
            'G' => 1024 ** 3,
            'M' => 1024 ** 2,
            'K' => 1024,
            default => 1,
        };
    }

    /**
     * Uji tulis yang sesungguhnya. is_writable() pada folder Windows hanya membaca atribut
     * read-only dan mengabaikan ACL, jadi tidak dapat dipercaya. tempnam() jatuh ke folder temp
     * sistem bila folder tujuan tidak dapat ditulisi; hasil di folder lain dianggap gagal.
     */
    private static function canCreateFileIn(string $dir): bool
    {
        $real = $dir !== '' ? realpath($dir) : false;
        if ($real === false || ! is_dir($real)) {
            return false;
        }

        $file = @tempnam($real, 'ulp');
        if ($file === false) {
            return false;
        }
        $inside = realpath(dirname($file)) === $real;
        @unlink($file);

        return $inside;
    }
}
