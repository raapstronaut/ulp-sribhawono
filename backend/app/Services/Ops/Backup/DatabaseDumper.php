<?php

namespace App\Services\Ops\Backup;

/** Menulis dump database konsisten ke satu berkas. Implementasi tidak boleh mencetak kredensial. */
interface DatabaseDumper
{
    /**
     * Kesiapan alat dump tanpa menulis apa pun (mis. kecocokan versi client dan server).
     *
     * @return array{ready: bool, detail: string, client_version: ?string, server_version: ?string}
     */
    public function inspect(): array;

    /**
     * @return array{tool: string, format: string}
     *
     * @throws BackupException
     */
    public function dump(string $targetFile): array;
}
