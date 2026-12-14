<?php

namespace App\Services\Pasila;

use RuntimeException;

/**
 * Penolakan P0 lapangan karena kewenangan (bukan tim POSKO) atau fitur belum diaktifkan
 * (FIELD_P0_DISABLED). API: 403 dengan errors.code; Web Admin: kembali dengan pesan.
 */
class FieldP0AccessDenied extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode = 'FIELD_P0_FORBIDDEN')
    {
        parent::__construct($message);
    }
}
