<?php

namespace App\Services\Ops\Backup;

use RuntimeException;

/** Kegagalan backup dengan pesan aman (tanpa host, kredensial, atau URL database). */
final class BackupException extends RuntimeException {}
