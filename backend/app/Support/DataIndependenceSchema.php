<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Ketersediaan skema WP-07 (migration 2026_12_18_000001): penanda master yang dikelola internal,
 * keputusan alias Section, dan identitas pohon internal. Tanpa migration: halaman baca tetap
 * tampil, aksi tulis ditolak 503 DATA_INDEPENDENCE_SCHEMA_UNAVAILABLE, dan registri alias tetap
 * memakai config saja.
 */
final class DataIndependenceSchema
{
    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready !== null) {
            return self::$ready;
        }

        try {
            return self::$ready = Schema::hasTable('section_alias_decisions')
                && Schema::hasTable('vegetation_trees')
                && Schema::hasColumn('poskos', 'managed_internally')
                && Schema::hasColumn('penyulangs', 'managed_internally');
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
            throw new FeatureSchemaUnavailable('Skema data internal (WP-07) belum dipasang di server ini.', 'DATA_INDEPENDENCE_SCHEMA_UNAVAILABLE');
        }
    }
}
