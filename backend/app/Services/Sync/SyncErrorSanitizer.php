<?php

namespace App\Services\Sync;

/**
 * Menyaring pesan error sebelum dicatat di run log atau keluaran cron: URL database, kredensial
 * di URL/query, token Bearer, pasangan password/secret/token=..., kunci privat, alamat email,
 * dan path absolut diganti penanda. Dibatasi 500 karakter.
 */
final class SyncErrorSanitizer
{
    public const MAX = 500;

    public static function clean(?string $message): ?string
    {
        if ($message === null) {
            return null;
        }
        $clean = trim((string) preg_replace('/\s+/u', ' ', self::redact($message)));

        return mb_strimwidth($clean, 0, self::MAX, '…');
    }

    /** Hanya mengganti pola rahasia; format, baris, dan panjang pesan tetap (untuk keluaran konsol). */
    public static function redact(string $message): string
    {
        $rules = [
            '/-----BEGIN [A-Z ]+-----.*?(-----END [A-Z ]+-----|$)/s' => '[kunci]',
            '#\b(postgres(?:ql)?|mysql|sqlite|redis|mongodb(?:\+srv)?)://\S+#i' => '[url-database]',
            '#\b(https?://)[^/\s:@]+:[^/\s@]+@#i' => '$1[kredensial]@',
            '/([?&](?:key|api_key|token|access_token|refresh_token|password|secret|signature|sig)=)[^&\s"\']+/i' => '$1[disaring]',
            '/\bBearer\s+[A-Za-z0-9._~+\/=-]+/i' => 'Bearer [disaring]',
            '/\b(password|passwd|pwd|secret|token|api[_-]?key|private[_-]?key|client[_-]?secret)(["\']?\s*[=:]\s*["\']?)[^\s,;"\'}]+/i' => '$1$2[disaring]',
            '/\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/i' => '[email]',
            '#\b[A-Za-z]:[\\\\/][^\s"\'<>|]*#' => '[path]',
            '#(?<![\w.])/(?:home|Users|var|srv|app|opt|etc|tmp|root)/[^\s"\'<>|]*#' => '[path]',
        ];

        return preg_replace(array_keys($rules), array_values($rules), $message) ?? '[pesan tidak dapat disaring]';
    }
}
