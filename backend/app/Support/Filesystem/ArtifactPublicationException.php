<?php

namespace App\Support\Filesystem;

use RuntimeException;

/**
 * Kegagalan filesystem saat memublikasikan artefak yang sudah terverifikasi. Terpisah dari kegagalan
 * verifikasi (manifest/SHA-256), yang dilempar oleh penulis artefak masing-masing sebelum publikasi.
 */
final class ArtifactPublicationException extends RuntimeException
{
    /** Tujuan sudah ada (sebelum atau muncul saat rename); tidak pernah ditimpa. */
    public const DESTINATION_EXISTS = 'DESTINATION_EXISTS';

    /** Galat yang tidak aman diulang; tidak dicoba lagi. */
    public const PERMANENT = 'PERMANENT';

    /** Galat sementara Windows yang tidak pulih dalam batas percobaan. */
    public const TRANSIENT_EXHAUSTED = 'TRANSIENT_EXHAUSTED';

    public function __construct(string $message, public readonly string $reason, public readonly int $attempts)
    {
        parent::__construct($message);
    }
}
