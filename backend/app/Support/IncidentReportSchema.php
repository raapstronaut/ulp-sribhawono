<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Ketersediaan skema WP-06 (migration 2026_12_17_000001): laporan gangguan internal, riwayat,
 * dan fotonya. Tanpa migration: halaman tetap tampil (riwayat SPS saja), daftar mobile kosong
 * dengan meta.available=false, dan kiriman baru ditolak 503 INCIDENT_SCHEMA_UNAVAILABLE —
 * tidak pernah diterima lalu dibuang.
 */
final class IncidentReportSchema
{
    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready !== null) {
            return self::$ready;
        }

        try {
            return self::$ready = Schema::hasTable('incident_reports')
                && Schema::hasTable('incident_report_events')
                && Schema::hasTable('incident_report_media');
        } catch (Throwable) {
            return self::$ready = false;
        }
    }

    public static function flush(): void
    {
        self::$ready = null;
    }

    /** Tes: mensimulasikan database tanpa (false) atau dengan (true) migration WP-06. */
    public static function assume(?bool $ready): void
    {
        self::$ready = $ready;
    }

    public static function assertAvailable(): void
    {
        if (! self::ready()) {
            throw new FeatureSchemaUnavailable(
                'Server belum siap menerima laporan gangguan internal. Simpan kiriman ini dan kirim ulang nanti dengan client_request_id yang sama.',
                'INCIDENT_SCHEMA_UNAVAILABLE',
            );
        }
    }
}
