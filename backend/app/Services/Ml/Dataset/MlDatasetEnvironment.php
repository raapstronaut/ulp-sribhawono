<?php

namespace App\Services\Ml\Dataset;

use App\Support\DemoEnvironment;
use App\Support\GladiEnvironment;
use App\Support\LocalOperationalDatabase;

/**
 * Guard lingkungan extractor ML-01 (temuan review F). Lebih ketat dari LocalOperationalDatabase:
 * guard itu sengaja mengizinkan lingkungan gladi/demo terisolasi untuk provisioning, sedangkan
 * dataset hanya boleh dibaca dari:
 *
 * - database utama yang disetujui: APP_ENV=local, PostgreSQL 127.0.0.1:5432/ulp_sribhawono_dev,
 *   skema public (diverifikasi juga ke server), tanpa DB_URL; atau
 * - SQLite :memory: untuk test otomatis (APP_ENV=testing).
 *
 * Gladi, demo, Neon/Railway, produksi, dan koneksi lain selalu ditolak.
 */
final class MlDatasetEnvironment
{
    public static function refusal(): ?string
    {
        $env = (string) app()->environment();
        if (GladiEnvironment::isIsolated() || DemoEnvironment::isIsolated()) {
            return 'lingkungan gladi/demo tidak boleh menjadi sumber dataset ML.';
        }
        if (! in_array($env, ['local', 'testing'], true)) {
            return "APP_ENV {$env} tidak diizinkan; hanya local (database utama) atau testing (SQLite :memory:).";
        }
        if (($refusal = LocalOperationalDatabase::verify()) !== null) {
            return $refusal;
        }
        if ($env === 'local' && ($refusal = LocalOperationalDatabase::serverRefusal('public')) !== null) {
            return $refusal;
        }

        return null;
    }
}
