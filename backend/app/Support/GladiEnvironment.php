<?php

namespace App\Support;

/**
 * Identity of the isolated REHEARSAL (gladi bersih) environment.
 *
 * Gladi = APP_ENV "gladi" + local PostgreSQL 127.0.0.1:5432/ulp_sribhawono_dev + search_path that
 * is EXACTLY the schema "gladi_bersih" (no public fallback) + no DB_URL/DATABASE_URL. Its tables
 * hold a copy of the real SPS/master data; WOs, findings and reports created there never touch
 * the operational history in schema public.
 */
final class GladiEnvironment
{
    public const ENV = 'gladi';

    public const SCHEMA = 'gladi_bersih';

    public static function isIsolated(): bool
    {
        return self::refusal() === null;
    }

    public static function refusal(): ?string
    {
        if ((string) app()->environment() !== self::ENV) {
            return 'APP_ENV bukan "gladi".';
        }
        $connection = (string) config('database.default');
        $db = (array) config("database.connections.{$connection}", []);
        if (filled($db['url'] ?? null) || (string) getenv('DB_URL') !== '' || (string) getenv('DATABASE_URL') !== '') {
            return 'DB_URL/DATABASE_URL terisi; gladi hanya memakai PostgreSQL lokal.';
        }
        if (($db['driver'] ?? null) !== 'pgsql'
            || ! in_array((string) ($db['host'] ?? ''), LocalOperationalDatabase::LOOPBACK, true)
            || (string) ($db['port'] ?? '') !== LocalOperationalDatabase::PORT
            || ($db['database'] ?? null) !== LocalOperationalDatabase::DATABASE) {
            return 'koneksi bukan PostgreSQL lokal 127.0.0.1:5432/'.LocalOperationalDatabase::DATABASE.'.';
        }
        if (trim((string) ($db['search_path'] ?? '')) !== self::SCHEMA) {
            return 'DB_SEARCH_PATH harus tepat "'.self::SCHEMA.'" (tanpa public).';
        }

        return null;
    }
}
