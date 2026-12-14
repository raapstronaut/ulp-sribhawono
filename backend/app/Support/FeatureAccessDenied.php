<?php

namespace App\Support;

use RuntimeException;

/**
 * Fitur belum diaktifkan atau akun tidak berwenang → 403 dengan kode mesin (errors.code).
 */
final class FeatureAccessDenied extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode = 'FORBIDDEN')
    {
        parent::__construct($message);
    }
}
