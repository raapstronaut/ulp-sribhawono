<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Ketersediaan skema WP-05 (migration 2026_12_16_000001): run generator ROW, alokasi kuota ROW
 * harian, dan observasi vegetasi internal. Tanpa migration: generator ROW menolak GENERATE
 * (REFUSED), pratinjau tetap jalan tanpa alokasi, dan kiriman yang membawa field vegetasi
 * ditolak 503 VEGETATION_SCHEMA_UNAVAILABLE (tidak dibuang), tanpa galat SQL.
 */
final class InspectionRowSchema
{
    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready !== null) {
            return self::$ready;
        }

        try {
            return self::$ready = Schema::hasTable('row_generation_runs')
                && Schema::hasTable('row_daily_allocations')
                && Schema::hasTable('vegetation_observations');
        } catch (Throwable) {
            return self::$ready = false;
        }
    }

    public static function flush(): void
    {
        self::$ready = null;
    }

    /** Tes: mensimulasikan database tanpa (false) atau dengan (true) migration WP-05. */
    public static function assume(?bool $ready): void
    {
        self::$ready = $ready;
    }
}
