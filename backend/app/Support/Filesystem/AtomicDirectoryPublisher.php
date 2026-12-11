<?php

namespace App\Support\Filesystem;

/**
 * Publikasi atomik folder sementara yang sudah diverifikasi pemanggil menjadi folder artefak akhir.
 * Dipakai capture PIT, backup, dan snapshot dataset ML.
 *
 * - Tujuan yang sudah ada tidak pernah ditimpa (di POSIX rename() dapat mengganti folder kosong).
 * - Hanya galat yang aman diulang yang di-retry, terbatas ATTEMPTS dengan jeda linear
 *   (BACKOFF_MS · n): Windows "Access is denied" (code 5) / "used by another process" (code 32),
 *   selagi folder sementara masih ada dan tujuan belum ada. Galat lain langsung gagal (fail-closed).
 * - Pesan OS ditangkap dengan handler lokal (handler error Laravel menelan peringatan @rename) dan
 *   path absolut dibuang dari pesan. Penyebab galat sementara (proses pemegang handle) tidak
 *   ditebak.
 * - Pembersihan folder sementara tetap tanggung jawab pemanggil (blok finally).
 */
final class AtomicDirectoryPublisher
{
    public const ATTEMPTS = 5;

    public const BACKOFF_MS = 50;

    /**
     * @param  (\Closure(string, string): array{ok: bool, error: ?string})|null  $renamer  seam uji
     * @param  (\Closure(int): void)|null  $sleeper  seam uji; menerima milidetik
     */
    public function __construct(private readonly ?\Closure $renamer = null, private readonly ?\Closure $sleeper = null) {}

    /**
     * @param  string  $label  nama artefak untuk pesan, mis. "Capture"
     * @return int jumlah percobaan sampai berhasil
     *
     * @throws ArtifactPublicationException
     */
    public function publish(string $tmp, string $dir, string $label): int
    {
        $rename = $this->renamer ?? self::rename(...);
        $sleep = $this->sleeper ?? static fn (int $ms) => usleep($ms * 1000);

        for ($attempt = 1; ; $attempt++) {
            if (file_exists($dir)) {
                throw new ArtifactPublicationException("{$label} tidak dipublikasikan: tujuan ".basename($dir).' sudah ada dan tidak ditimpa.',
                    ArtifactPublicationException::DESTINATION_EXISTS, $attempt - 1);
            }
            $result = $rename($tmp, $dir);
            if ($result['ok']) {
                return $attempt;
            }
            $error = (string) $result['error'];
            if (file_exists($dir)) {
                throw new ArtifactPublicationException("{$label} tidak dipublikasikan: tujuan ".basename($dir).' muncul saat rename, sudah ada dan tidak ditimpa.',
                    ArtifactPublicationException::DESTINATION_EXISTS, $attempt);
            }
            $transient = is_dir($tmp) && self::isTransient($error);
            if (! $transient || $attempt >= self::ATTEMPTS) {
                throw new ArtifactPublicationException(sprintf(
                    '%s gagal dipindahkan (%s, percobaan %d/%d): %s; tidak ada %s yang dibuat.',
                    $label, $transient ? 'sementara, batas percobaan habis' : 'permanen', $attempt, self::ATTEMPTS,
                    self::safeMessage($error, $tmp, $dir), strtolower($label),
                ), $transient ? ArtifactPublicationException::TRANSIENT_EXHAUSTED : ArtifactPublicationException::PERMANENT, $attempt);
            }
            $sleep(self::BACKOFF_MS * $attempt);
        }
    }

    public static function isTransient(string $error): bool
    {
        return preg_match('/\(code: (5|32)\)|Access is denied|being used by another process/i', $error) === 1;
    }

    /** @return array{ok: bool, error: ?string} */
    private static function rename(string $from, string $to): array
    {
        $message = null;
        set_error_handler(static function (int $level, string $text) use (&$message): bool {
            $message = $text;

            return true;
        });
        try {
            $ok = rename($from, $to);
        } finally {
            restore_error_handler();
        }

        return ['ok' => $ok, 'error' => $ok ? null : ($message ?? 'rename gagal tanpa pesan OS')];
    }

    /** Pesan OS tanpa path absolut (hanya nama folder). */
    private static function safeMessage(string $error, string $tmp, string $dir): string
    {
        $paths = [$tmp, $dir, str_replace('/', '\\', $tmp), str_replace('/', '\\', $dir), dirname($tmp), str_replace('/', '\\', dirname($tmp))];

        return str_replace($paths, [basename($tmp), basename($dir), basename($tmp), basename($dir), '…', '…'], $error);
    }
}
