<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Ketersediaan skema WP-04 (migration 2026_12_15_000001): revisi target, siklus kerja (buka kembali),
 * dan versi laporan. Selama migration belum diterapkan, Web Admin dan API berjalan seperti sebelum WP-04
 * (revisi = 1, siklus = 1, tanpa aksi ganti target/buka kembali/koreksi) tanpa galat SQL.
 *
 * Hasil di-cache per proses; tes dapat memanggil flush() atau assume().
 */
final class WorkOrderManagementSchema
{
    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready !== null) {
            return self::$ready;
        }

        try {
            return self::$ready = Schema::hasTable('work_order_target_revisions')
                && Schema::hasTable('work_order_reopens')
                && Schema::hasColumn('work_orders', 'target_revision')
                && Schema::hasColumn('work_order_reports', 'superseded_by_report_id');
        } catch (Throwable) {
            return self::$ready = false;
        }
    }

    public static function flush(): void
    {
        self::$ready = null;
    }

    /** Tes: mensimulasikan database tanpa (false) atau dengan (true) migration WP-04. */
    public static function assume(?bool $ready): void
    {
        self::$ready = $ready;
    }
}
