<?php

namespace App\Support;

use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Writes a one-off credential file readable only by the current OS user.
 *
 * The file is created exclusively (never overwrites an existing file), access is restricted BEFORE
 * any secret is written (Windows: icacls without inherited ACEs, granting only the current user;
 * elsewhere chmod 0600) and the restriction is verified. Any failure deletes the file and throws,
 * so callers can abort before touching the database.
 */
final class CredentialFile
{
    /** @param  array<int, string>  $lines */
    public static function write(string $directory, string $prefix, array $lines): string
    {
        File::ensureDirectoryExists($directory, 0700);
        self::restrict($directory, true);

        $path = rtrim($directory, '\\/').DIRECTORY_SEPARATOR.$prefix.'-'.now('Asia/Jakarta')->format('Ymd-His').'-'.bin2hex(random_bytes(3)).'.csv';
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            throw new RuntimeException("Berkas kredensial tidak dapat dibuat atau sudah ada: {$path}");
        }
        fclose($handle);

        try {
            self::restrict($path, false);
            if (file_put_contents($path, implode("\n", $lines)."\n", LOCK_EX) === false) {
                throw new RuntimeException("Gagal menulis berkas kredensial: {$path}");
            }
        } catch (Throwable $e) {
            @unlink($path);
            throw $e;
        }

        return $path;
    }

    public static function restrict(string $path, bool $directory): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            if (! @chmod($path, $directory ? 0700 : 0600)) {
                throw new RuntimeException("Gagal membatasi akses berkas: {$path}");
            }

            return;
        }

        $user = self::windowsUser();
        $grant = $directory ? $user.':(OI)(CI)(F)' : $user.':(F)';
        $set = new Process(['icacls', $path, '/inheritance:r', '/grant:r', $grant]);
        $set->run();
        if (! $set->isSuccessful()) {
            throw new RuntimeException("icacls gagal membatasi akses {$path}: ".trim($set->getErrorOutput() ?: $set->getOutput()));
        }

        $principals = self::principals($path);
        $others = array_values(array_filter($principals, fn (string $p) => strcasecmp($p, $user) !== 0));
        if ($principals === [] || $others !== []) {
            throw new RuntimeException("Akses {$path} masih terbuka untuk: ".implode(', ', $others ?: ['(tidak terbaca)']));
        }
    }

    /** @return array<int, string> principals that hold any ACE on the path (Windows). */
    public static function principals(string $path): array
    {
        $show = new Process(['icacls', $path]);
        $show->run();
        $output = str_replace($path, '', $show->getOutput());
        preg_match_all('/^\s*([^\r\n:]+?):\(/m', $output, $matches);

        return array_values(array_unique(array_map('trim', $matches[1])));
    }

    private static function windowsUser(): string
    {
        $who = new Process(['whoami']);
        $who->run();
        $user = trim($who->getOutput());
        if (! $who->isSuccessful() || $user === '') {
            throw new RuntimeException('Tidak dapat menentukan akun Windows saat ini (whoami).');
        }

        return $user;
    }
}
