<?php

namespace App\Services\Work;

use RuntimeException;

/**
 * Tindakan tidak sah untuk status saat ini (mis. melapor WO yang sudah selesai).
 * API membalas 409; Web Admin kembali ke halaman sebelumnya dengan pesan galat.
 *
 * `errorCode` dan `context` opsional (WP-04): bila diisi, respons API menambahkan `errors.code`
 * dan `current` tanpa mengubah bentuk lama (`message`, `errors.workflow`).
 */
class WorkflowConflictException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = '',
        public readonly ?string $errorCode = null,
        public readonly array $context = [],
    ) {
        parent::__construct($message);
    }
}
