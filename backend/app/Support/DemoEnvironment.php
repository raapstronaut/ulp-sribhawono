<?php

namespace App\Support;

use RuntimeException;

/**
 * Identity check for the isolated OPERATIONAL DEMO database.
 *
 * Demo = APP_ENV "demo" + the default connection is SQLite + its file is
 * exactly database/demo.sqlite + no DB_URL/DATABASE_URL. Anything else (local
 * PostgreSQL dev, Neon, Railway, the default database.sqlite) is NOT demo and
 * every demo-only write path refuses it.
 */
final class DemoEnvironment
{
    public const ENV = 'demo';

    public static function databasePath(): string
    {
        return database_path('demo.sqlite');
    }

    public static function isIsolated(): bool
    {
        return self::refusal() === null;
    }

    public static function assertIsolated(): void
    {
        if (($reason = self::refusal()) !== null) {
            throw new RuntimeException('DEMO DITOLAK: '.$reason);
        }
    }

    public static function refusal(): ?string
    {
        if ((string) app()->environment() !== self::ENV) {
            return 'APP_ENV bukan "demo".';
        }
        $connection = (string) config('database.default');
        $db = (array) config("database.connections.{$connection}", []);
        if ($connection !== 'sqlite' || ($db['driver'] ?? null) !== 'sqlite') {
            return 'koneksi default bukan SQLite.';
        }
        if (filled($db['url'] ?? null) || (string) getenv('DB_URL') !== '' || (string) getenv('DATABASE_URL') !== '') {
            return 'DB_URL/DATABASE_URL terisi; demo hanya memakai file SQLite lokal.';
        }
        if (! self::samePath((string) ($db['database'] ?? ''), self::databasePath())) {
            return 'file database bukan '.self::databasePath().'.';
        }

        return null;
    }

    /** @return array<string, mixed> */
    public static function identity(): array
    {
        $path = self::databasePath();

        return [
            'app_env' => (string) app()->environment(),
            'connection' => (string) config('database.default'),
            'database' => (string) config('database.connections.'.config('database.default').'.database'),
            'expected_database' => $path,
            'file_exists' => is_file($path),
            'file_bytes' => is_file($path) ? filesize($path) : 0,
            'isolated' => self::isIsolated(),
        ];
    }

    private static function samePath(string $configured, string $expected): bool
    {
        if ($configured === '' || $configured === ':memory:') {
            return false;
        }
        $a = realpath($configured);
        $b = realpath($expected);
        if ($a !== false && $b !== false) {
            return self::norm($a) === self::norm($b);
        }

        return self::norm($configured) === self::norm($expected);
    }

    private static function norm(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        return DIRECTORY_SEPARATOR === '\\' ? mb_strtolower($path) : $path;
    }
}
