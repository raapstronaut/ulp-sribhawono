<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Ketersediaan skema WP-03 (migration 2026_12_14_000001). Migration ini sengaja belum diterapkan pada
 * database utama sampai disetujui; selama belum ada, Web Admin dan API berjalan pada mode legacy
 * (tanpa P0 lapangan, temuan lapangan, atau klasifikasi limpahan) tanpa galat SQL.
 *
 * Hasil di-cache per proses; tes yang mengubah skema dapat memanggil flush().
 */
final class FieldWorkflowSchema
{
    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready !== null) {
            return self::$ready;
        }

        try {
            return self::$ready = Schema::hasTable('field_findings')
                && Schema::hasColumn('p0_items', 'workflow_version')
                && Schema::hasColumn('work_escalations', 'escalation_kind')
                && Schema::hasColumn('work_order_media', 'field_finding_id');
        } catch (Throwable) {
            return self::$ready = false;
        }
    }

    /** P0 lapangan aktif: skema tersedia DAN rollout guard dinyalakan. */
    public static function fieldP0Enabled(): bool
    {
        return (bool) config('pasila.p0.field_workflow_enabled') && self::ready();
    }

    public static function flush(): void
    {
        self::$ready = null;
    }

    /** Tes: mensimulasikan database yang belum menerima migration WP-03 (false) atau sudah (true). */
    public static function assume(?bool $ready): void
    {
        self::$ready = $ready;
    }
}
