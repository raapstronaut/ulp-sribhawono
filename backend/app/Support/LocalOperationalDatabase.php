<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Write guard for provisioning commands: only the verified local development PostgreSQL
 * (127.0.0.1:5432/ulp_sribhawono_dev, APP_ENV=local, schema public, no URL), the isolated rehearsal
 * schema (GladiEnvironment), the isolated demo SQLite, or the in-memory test database.
 * Neon/Railway/production and any URL-configured connection are refused.
 *
 * verify() checks the configuration FIRST and then asks the PostgreSQL server itself which database,
 * address, port and schema it is serving, before the caller runs any other query.
 */
final class LocalOperationalDatabase
{
    public const DATABASE = 'ulp_sribhawono_dev';

    public const PORT = '5432';

    public const LOOPBACK = ['127.0.0.1', 'localhost', '::1'];

    public static function verify(): ?string
    {
        return self::refusal() ?? self::serverRefusal();
    }

    public static function refusal(): ?string
    {
        $env = (string) app()->environment();
        $connection = (string) config('database.default');
        $db = (array) config("database.connections.{$connection}", []);
        if (filled($db['url'] ?? null) || (string) getenv('DB_URL') !== '' || (string) getenv('DATABASE_URL') !== '') {
            return 'DB_URL/DATABASE_URL terisi; hanya database lokal yang diizinkan.';
        }
        if ($env === 'testing') {
            return $connection === 'sqlite' && ($db['database'] ?? null) === ':memory:' ? null : 'testing hanya di SQLite :memory:.';
        }
        if (DemoEnvironment::isIsolated() || GladiEnvironment::isIsolated()) {
            return null;
        }
        if ($env !== 'local') {
            return 'APP_ENV bukan local.';
        }
        if (($db['driver'] ?? null) !== 'pgsql'
            || ! in_array((string) ($db['host'] ?? ''), self::LOOPBACK, true)
            || (string) ($db['port'] ?? '') !== self::PORT
            || ($db['database'] ?? null) !== self::DATABASE) {
            return 'koneksi bukan PostgreSQL lokal 127.0.0.1:5432/'.self::DATABASE.'.';
        }
        if (trim((string) ($db['search_path'] ?? 'public')) !== 'public') {
            return 'search_path lokal harus public.';
        }

        return null;
    }

    /**
     * What the PostgreSQL server reports about itself must match the configuration (catches port
     * forwards/tunnels to another server and Neon). Non-pgsql connections have nothing to ask.
     */
    public static function serverRefusal(?string $expectedSchema = null): ?string
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'pgsql') {
            return null;
        }
        try {
            $server = $connection->selectOne("select current_database() as db, host(inet_server_addr()) as addr, current_setting('port') as port, current_schema() as schema, current_setting('neon.tenant_id', true) as neon");
        } catch (Throwable $e) {
            return 'identitas server PostgreSQL tidak dapat dibaca: '.$e->getMessage();
        }
        $expectedSchema ??= GladiEnvironment::isIsolated() ? GladiEnvironment::SCHEMA : 'public';

        return match (true) {
            filled($server->neon) => 'server melaporkan diri sebagai Neon.',
            $server->db !== self::DATABASE => "server melayani database {$server->db}, bukan ".self::DATABASE.'.',
            $server->addr !== null && ! in_array($server->addr, ['127.0.0.1', '::1'], true) => "server mendengarkan di {$server->addr}, bukan loopback.",
            (string) $server->port !== self::PORT => "server berjalan di port {$server->port}, bukan ".self::PORT.'.',
            $server->schema !== $expectedSchema => 'skema aktif '.($server->schema ?? '(tidak ada)').", bukan {$expectedSchema}.",
            default => null,
        };
    }

    /** @return array<string, string> configuration only: safe to call before verify(). */
    public static function identity(): array
    {
        $connection = (string) config('database.default');
        $db = (array) config("database.connections.{$connection}", []);

        return [
            'app_env' => (string) app()->environment(),
            'connection' => $connection,
            'host' => (string) ($db['host'] ?? '-'),
            'database' => (string) ($db['database'] ?? '-'),
            'search_path' => (string) ($db['search_path'] ?? '-'),
        ];
    }
}
