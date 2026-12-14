<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Ketersediaan skema aset jaringan internal + kebutuhan APKUK internal
 * (migration 2026_12_19_000001). Tanpa migration: halaman baca tetap tampil, aksi tulis ditolak
 * 503 INTERNAL_ASSET_SCHEMA_UNAVAILABLE, dan kolam kandidat/generator berjalan seperti sebelumnya.
 */
final class InternalAssetSchema
{
    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready !== null) {
            return self::$ready;
        }

        try {
            return self::$ready = Schema::hasTable('network_assets')
                && Schema::hasTable('apkuk_internal_needs')
                && Schema::hasColumn('work_order_apkuk_targets', 'apkuk_internal_need_id');
        } catch (Throwable) {
            return self::$ready = false;
        }
    }

    public static function flush(): void
    {
        self::$ready = null;
    }

    public static function assume(?bool $ready): void
    {
        self::$ready = $ready;
    }

    public static function assertAvailable(): void
    {
        if (! self::ready()) {
            throw new FeatureSchemaUnavailable('Skema aset internal dan kebutuhan APKUK internal belum dipasang di server ini.', 'INTERNAL_ASSET_SCHEMA_UNAVAILABLE');
        }
    }
}
