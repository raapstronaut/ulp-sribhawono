<?php

namespace App\Support;

use RuntimeException;

/**
 * Data baru dikirim untuk fitur yang skemanya belum dipasang. Dijawab 503 dengan kode yang jelas,
 * TANPA menyimpan sebagian kiriman, sehingga klien menyimpan outbox dan mengirim ulang nanti
 * (kunci client_request_id yang sama tetap aman). Mencegah server "sukses" sambil membuang data.
 */
final class FeatureSchemaUnavailable extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode)
    {
        parent::__construct($message);
    }
}
