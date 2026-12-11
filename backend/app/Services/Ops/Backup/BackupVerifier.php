<?php

namespace App\Services\Ops\Backup;

use Throwable;

/**
 * Verifikasi artefak backup tanpa restore: hash manifest, hash dan ukuran dump, hash indeks media,
 * kesesuaian status manifest dengan indeks, dan setiap salinan media (ada, ukuran, SHA-256). Artefak
 * rusak menghasilkan kode masalah, tidak pernah exception. Lulus verifikasi BUKAN bukti restore
 * berhasil; restore harus diuji terpisah di database terisolasi.
 */
final class BackupVerifier
{
    /**
     * Masalah yang hanya melaporkan status media yang sudah dicatat jujur di manifest (media tidak
     * tersalin atau berbeda dari DB). Selain ini, masalah berarti artefak backup tidak utuh.
     */
    public const MEDIA_STATUS_PREFIXES = ['MEDIA_TIDAK_TERSALIN', 'MEDIA_BERBEDA_DARI_HASH_DB', 'MEDIA_BERBEDA_DARI_UKURAN_DB', 'MEDIA_TANPA_HASH_DB'];

    /**
     * Masalah integritas (bukan status media) dari hasil verify().
     *
     * @param  array<int, string>  $problems
     * @return array<int, string>
     */
    public static function integrityProblems(array $problems): array
    {
        return array_values(array_filter($problems, fn (string $p) => ! in_array(strtok($p, ' '), self::MEDIA_STATUS_PREFIXES, true)));
    }

    /**
     * @return array{ok: bool, backup_id: ?string, status: ?string, checked_media: int, problems: array<int, string>, restore_verified: false}
     */
    public function verify(string $dir, ?string $expectedId = null): array
    {
        $fail = fn (string $code) => ['ok' => false, 'backup_id' => null, 'status' => null, 'checked_media' => 0, 'problems' => [$code], 'restore_verified' => false];
        try {
            $json = @file_get_contents($dir.'/manifest.json');
            $sha = @file_get_contents($dir.'/manifest.sha256');
            if ($json === false || $sha === false || strtok($sha, ' ') !== hash('sha256', $json)) {
                return $fail('MANIFEST_RUSAK_ATAU_HILANG');
            }
            $m = json_decode($json, true);
            if (! is_array($m) || ($m['backup_version'] ?? null) !== BackupWriter::VERSION) {
                return $fail('VERSI_MANIFEST_TIDAK_DIKENAL');
            }
            if (($m['backup_id'] ?? null) !== ($expectedId ?? basename($dir))) {
                return $fail('ID_BACKUP_TIDAK_SESUAI_FOLDER');
            }

            return $this->contents($dir, $m);
        } catch (Throwable) {
            return $fail('ARTEFAK_TIDAK_DAPAT_DIBACA');
        }
    }

    /**
     * @param  array<string, mixed>  $m
     * @return array{ok: bool, backup_id: ?string, status: ?string, checked_media: int, problems: array<int, string>, restore_verified: false}
     */
    private function contents(string $dir, array $m): array
    {
        $problems = [];
        $dump = $dir.'/database.dump';
        if (! is_file($dump) || filesize($dump) !== ($m['database']['size_bytes'] ?? null) || hash_file('sha256', $dump) !== ($m['database']['sha256'] ?? null)) {
            $problems[] = 'DUMP_DATABASE_HILANG_ATAU_RUSAK';
        }
        $checked = 0;
        $index = $dir.'/media-index.csv';
        if (! is_file($index) || hash_file('sha256', $index) !== ($m['media']['index_sha256'] ?? null)) {
            $problems[] = 'INDEKS_MEDIA_HILANG_ATAU_RUSAK';
        } else {
            $byStatus = [];
            $rows = 0;
            $h = fopen($index, 'r');
            $header = fgetcsv($h, null, ',', '"', '');
            if ($header !== BackupWriter::INDEX_COLUMNS) {
                $problems[] = 'INDEKS_MEDIA_HILANG_ATAU_RUSAK';
            } else {
                while (($row = fgetcsv($h, null, ',', '"', '')) !== false) {
                    if (count($row) !== count($header)) {
                        $problems[] = 'INDEKS_MEDIA_HILANG_ATAU_RUSAK';
                        break;
                    }
                    $r = array_combine($header, $row);
                    $rows++;
                    $byStatus[$r['status']] = ($byStatus[$r['status']] ?? 0) + 1;
                    $ref = "{$r['table']}:{$r['id']}";
                    if (in_array($r['status'], MediaInventory::NOT_COPIED, true)) {
                        $problems[] = "MEDIA_TIDAK_TERSALIN ({$r['status']}) {$ref}";

                        continue;
                    }
                    $checked++;
                    $file = $dir.'/media/'.$r['disk'].'/'.$r['storage_path'];
                    if (! MediaInventory::safeDiskName($r['disk']) || ! MediaInventory::safePath($r['storage_path']) || ! is_file($file)) {
                        $problems[] = "MEDIA_HILANG_DI_BACKUP {$ref}";
                    } elseif ((string) filesize($file) !== $r['backup_size_bytes'] || hash_file('sha256', $file) !== $r['backup_sha256']) {
                        $problems[] = "MEDIA_RUSAK_DI_BACKUP {$ref}";
                    } elseif ($r['status'] !== MediaInventory::OK) {
                        $problems[] = match ($r['status']) {
                            MediaInventory::HASH_MISMATCH => "MEDIA_BERBEDA_DARI_HASH_DB {$ref}",
                            MediaInventory::SIZE_MISMATCH => "MEDIA_BERBEDA_DARI_UKURAN_DB {$ref}",
                            MediaInventory::NO_DB_HASH => "MEDIA_TANPA_HASH_DB {$ref}",
                            default => "STATUS_MEDIA_TIDAK_DIKENAL {$ref}",
                        };
                    }
                }
            }
            fclose($h);
            ksort($byStatus);
            $claimed = (array) ($m['media']['by_status'] ?? []);
            ksort($claimed);
            if ($rows !== ($m['media']['records'] ?? null) || $byStatus !== $claimed || ($m['status'] ?? null) !== BackupWriter::statusFor($byStatus)) {
                $problems[] = 'STATUS_MANIFEST_TIDAK_SESUAI_INDEKS';
            }
        }

        return ['ok' => $problems === [] && ($m['status'] ?? null) === BackupWriter::COMPLETE, 'backup_id' => $m['backup_id'], 'status' => $m['status'] ?? null,
            'checked_media' => $checked, 'problems' => array_values(array_unique($problems)), 'restore_verified' => false];
    }
}
