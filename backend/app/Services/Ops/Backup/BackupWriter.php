<?php

namespace App\Services\Ops\Backup;

use App\Services\Vegetation\ReadOnlySnapshot;
use App\Support\Filesystem\ArtifactPublicationException;
use App\Support\Filesystem\AtomicDirectoryPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Set backup: dump database + salinan media privat yang direferensikan + indeks media + manifest
 * SHA-256. Ditulis ke folder sementara lalu di-rename, sehingga backup setengah jadi tidak pernah
 * tampak sebagai backup. Database hanya dibaca.
 *
 * Konsistensi DB ↔ media TIDAK atomik: dump diambil lebih dulu (snapshot S1), lalu indeks media
 * dibaca pada transaksi read-only terpisah S2 sesudahnya. Aplikasi tidak menimpa atau menghapus
 * media yang sudah tercatat (path UUID baru per unggahan), sehingga media yang direferensikan dump
 * seharusnya ada di indeks S2; media yang tercatat di antara S1 dan S2 ada di indeks tanpa ada di
 * dump. Status COMPLETE hanya bila setiap media tersalin dan cocok dengan ukuran dan SHA-256 di DB.
 */
final class BackupWriter
{
    public const VERSION = 'ops.backup.v2';

    public const COMPLETE = 'COMPLETE';

    /** Ada media yang tidak tersalin atau tidak cocok dengan DB; backup TIDAK lengkap. */
    public const INCOMPLETE_MEDIA = 'INCOMPLETE_MEDIA';

    public const INDEX_COLUMNS = ['table', 'id', 'disk', 'storage_path', 'db_sha256', 'db_size_bytes', 'backup_sha256', 'backup_size_bytes', 'status'];

    /** @param  array<string, int>  $byStatus */
    public static function statusFor(array $byStatus): string
    {
        return array_diff(array_keys(array_filter($byStatus)), [MediaInventory::OK]) === [] ? self::COMPLETE : self::INCOMPLETE_MEDIA;
    }

    public function __construct(
        private readonly MediaInventory $media,
        private readonly BackupVerifier $verifier = new BackupVerifier,
        private readonly AtomicDirectoryPublisher $publisher = new AtomicDirectoryPublisher,
    ) {}

    /** @return array{backup_id: string, dir: string, manifest: array<string, mixed>} */
    public function write(string $root, DatabaseDumper $dumper, ?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now())->utc();
        $id = 'bkp-'.$now->format('Ymd\THis\Z').'-'.bin2hex(random_bytes(3));
        if (! is_dir($root) && ! @mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new BackupException('Folder backup tidak dapat dibuat.');
        }
        $tmp = $root.'/.tmp-'.$id;
        if (! @mkdir($tmp.'/media', 0700, true)) {
            throw new BackupException('Folder sementara backup tidak dapat dibuat.');
        }

        try {
            $db = $dumper->dump($tmp.'/database.dump');
            [$records, $migration] = ReadOnlySnapshot::run(DB::connection(), fn () => [
                $this->media->records(),
                DB::table('migrations')->orderByDesc('id')->value('migration'),
            ]);

            $index = [];
            $status = [];
            $bytes = 0;
            foreach ($records as $r) {
                $copied = $this->copy($r, $tmp.'/media');
                $state = $copied['status'];
                $status[$state] = ($status[$state] ?? 0) + 1;
                $bytes += $copied['size'] ?? 0;
                $index[] = [$r['table'], $r['id'], $r['disk'], $r['storage_path'], (string) $r['sha256'], (string) ($r['size_bytes'] ?? ''),
                    (string) ($copied['sha256'] ?? ''), (string) ($copied['size'] ?? ''), $state];
            }
            ksort($status);
            self::put($tmp.'/media-index.csv', self::csv(self::INDEX_COLUMNS, $index));

            $manifest = [
                'backup_version' => self::VERSION,
                'backup_id' => $id,
                'created_at' => $now->toIso8601String(),
                'database' => [
                    'driver' => (string) config('database.default'),
                    'database' => (string) config('database.connections.'.config('database.default').'.database'),
                    'file' => 'database.dump',
                    'sha256' => hash_file('sha256', $tmp.'/database.dump'),
                    'size_bytes' => filesize($tmp.'/database.dump'),
                    'tool' => $db['tool'],
                    'format' => $db['format'],
                    'latest_migration' => $migration,
                ],
                'media' => [
                    'tables' => MediaInventory::TABLES,
                    'records' => count($records),
                    'bytes' => $bytes,
                    'by_status' => $status,
                    'index_file' => 'media-index.csv',
                    'index_sha256' => hash_file('sha256', $tmp.'/media-index.csv'),
                ],
                'status' => self::statusFor($status),
                'consistency' => [
                    'atomic' => false,
                    'database' => 'pg_dump: satu snapshot transaksi (S1)',
                    'media_index' => 'transaksi read-only terpisah setelah dump selesai (S2)',
                    'note' => 'Dump dan indeks media tidak atomik. Media yang tercatat di antara S1 dan S2 ada di indeks tanpa ada di dump. Saat restore, cocokkan tabel media hasil restore dengan media-index.csv.',
                ],
                'restore_verified' => false,
                'note' => 'Restore hanya ke database terisolasi yang disetujui; jangan ke database utama.',
            ];
            $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
            self::put($tmp.'/manifest.json', $json);
            self::put($tmp.'/manifest.sha256', hash('sha256', $json)."  manifest.json\n");

            // Verifikasi isi sementara sebelum publikasi (terpisah dari galat filesystem). Status media
            // yang tercatat jujur (mis. INCOMPLETE_MEDIA) tetap dipublikasikan; artefak tidak utuh tidak.
            $check = $this->verifier->verify($tmp, $id);
            $broken = BackupVerifier::integrityProblems($check['problems']);
            if ($broken !== []) {
                throw new BackupException('Backup gagal diverifikasi sebelum dipublikasikan ('.implode(', ', array_slice($broken, 0, 3)).'); tidak ada backup yang dibuat.');
            }
            $dir = $root.'/'.$id;
            try {
                $this->publisher->publish($tmp, $dir, 'Backup');
            } catch (ArtifactPublicationException $e) {
                throw new BackupException($e->getMessage(), 0, $e);
            }

            return ['backup_id' => $id, 'dir' => $dir, 'manifest' => $manifest];
        } finally {
            if (is_dir($tmp)) {
                self::removeTree($tmp);
            }
        }
    }

    /**
     * Menyalin satu berkas media dan memeriksanya terhadap catatan DB. Salinan yang tidak utuh
     * (stream parsial, ukuran berbeda) dihapus dan dicatat UNREADABLE.
     *
     * @param  array{disk: string, storage_path: string, sha256: ?string, size_bytes: ?int}  $record
     * @return array{status: string, sha256: ?string, size: ?int}
     */
    private function copy(array $record, string $mediaRoot): array
    {
        $none = ['sha256' => null, 'size' => null];
        if (! MediaInventory::allowedDisk($record['disk'])) {
            return ['status' => MediaInventory::DISK_NOT_ALLOWED] + $none;
        }
        if (! MediaInventory::safePath($record['storage_path'])) {
            return ['status' => MediaInventory::UNSAFE_PATH] + $none;
        }
        $target = $mediaRoot.'/'.$record['disk'].'/'.$record['storage_path'];
        $in = $out = null;
        try {
            $disk = Storage::disk($record['disk']);
            if (! $disk->exists($record['storage_path'])) {
                return ['status' => MediaInventory::MISSING] + $none;
            }
            $sourceSize = (int) $disk->size($record['storage_path']);
            if (! is_dir(dirname($target)) && ! @mkdir(dirname($target), 0700, true) && ! is_dir(dirname($target))) {
                throw new BackupException('Folder media backup tidak dapat dibuat.');
            }
            $in = $disk->readStream($record['storage_path']);
            $out = @fopen($target, 'xb');
            if (! is_resource($in) || ! is_resource($out)) {
                throw new \RuntimeException('stream');
            }
            $copied = stream_copy_to_stream($in, $out);
            $closed = fclose($out);
            $out = null;
            clearstatcache(true, $target);
            if ($copied === false || ! $closed || $copied !== $sourceSize || filesize($target) !== $sourceSize) {
                throw new \RuntimeException('partial');
            }
        } catch (BackupException $e) {
            throw $e;
        } catch (Throwable) {
            if (is_resource($out)) {
                fclose($out);
            }
            if (is_file($target)) {
                @unlink($target);
            }

            return ['status' => MediaInventory::UNREADABLE] + $none;
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }
        }
        $sha = (string) hash_file('sha256', $target);
        $status = match (true) {
            $record['size_bytes'] !== null && $sourceSize !== $record['size_bytes'] => MediaInventory::SIZE_MISMATCH,
            $record['sha256'] === null => MediaInventory::NO_DB_HASH,
            $sha !== $record['sha256'] => MediaInventory::HASH_MISMATCH,
            default => MediaInventory::OK,
        };

        return ['status' => $status, 'sha256' => $sha, 'size' => $sourceSize];
    }

    /** @param  array<int, string>  $columns
     * @param  array<int, array<int, string>>  $rows */
    public static function csv(array $columns, array $rows): string
    {
        $h = fopen('php://temp', 'r+');
        fputcsv($h, $columns, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($h, $row, ',', '"', '');
        }
        rewind($h);
        $content = (string) stream_get_contents($h);
        fclose($h);

        return $content;
    }

    private static function put(string $path, string $content): void
    {
        if (file_put_contents($path, $content) !== strlen($content)) {
            throw new BackupException('Berkas backup tidak tertulis lengkap.');
        }
    }

    public static function removeTree(string $dir): void
    {
        foreach (glob($dir.'/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $path) {
            is_dir($path) ? self::removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
