<?php

namespace App\Services\Sync;

use Illuminate\Support\Facades\DB;

/**
 * Kunci transaksi PostgreSQL per sumber untuk penulisan gangguan:sync / keypoint:sync. Scheduler
 * sudah memakai withoutOverlapping, tetapi eksekusi manual tidak; kunci ini memastikan dua
 * penulisan sumber yang sama tidak berjalan bersamaan. Bila tidak didapat dalam LOCK_TIMEOUT,
 * transaksi gagal tanpa perubahan. SQLite (test) tidak mengenal kunci ini.
 */
final class SourceSyncLock
{
    public const KEYS = ['GANGGUAN' => 7_202_612_110_001, 'KEYPOINT' => 7_202_612_110_002];

    public const LOCK_TIMEOUT = '10s';

    public static function exclusive(string $source): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement("SET LOCAL lock_timeout = '".self::LOCK_TIMEOUT."'");
        DB::select('select pg_advisory_xact_lock(?)', [self::KEYS[$source]]);
    }
}
