<?php

namespace Tests\Unit;

use App\Support\Demo\OperationalDemoSeeder;
use App\Support\DemoEnvironment;
use RuntimeException;
use Tests\TestCase;

/**
 * The demo guard must refuse every database that is not the isolated
 * database/demo.sqlite under APP_ENV=demo. These tests only flip config and
 * never open the demo file.
 */
class DemoEnvironmentGuardTest extends TestCase
{
    private string $originalEnv;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalEnv = (string) $this->app['env'];
    }

    protected function tearDown(): void
    {
        $this->app['env'] = $this->originalEnv;
        parent::tearDown();
    }

    public function test_testing_environment_is_never_demo(): void
    {
        $this->assertFalse(DemoEnvironment::isIsolated());
        $this->assertSame('APP_ENV bukan "demo".', DemoEnvironment::refusal());
    }

    public function test_demo_env_with_in_memory_sqlite_is_refused(): void
    {
        $this->app['env'] = 'demo';
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);

        $this->assertStringContainsString('file database bukan', (string) DemoEnvironment::refusal());
    }

    public function test_demo_env_with_postgres_is_refused(): void
    {
        $this->app['env'] = 'demo';
        config(['database.default' => 'pgsql']);

        $this->assertSame('koneksi default bukan SQLite.', DemoEnvironment::refusal());
    }

    public function test_demo_env_with_other_sqlite_file_is_refused(): void
    {
        $this->app['env'] = 'demo';
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => database_path('database.sqlite')]);

        $this->assertNotNull(DemoEnvironment::refusal());
    }

    public function test_demo_env_with_url_is_refused(): void
    {
        $this->app['env'] = 'demo';
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => DemoEnvironment::databasePath(),
            'database.connections.sqlite.url' => 'postgres://example.invalid/db',
        ]);

        $this->assertStringContainsString('DB_URL', (string) DemoEnvironment::refusal());
    }

    public function test_demo_env_with_demo_file_path_is_accepted_without_opening_it(): void
    {
        $this->app['env'] = 'demo';
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => str_replace('/', DIRECTORY_SEPARATOR, DemoEnvironment::databasePath()),
        ]);

        $this->assertNull(DemoEnvironment::refusal());
    }

    public function test_command_refuses_outside_demo_and_seeder_throws(): void
    {
        $this->artisan('demo:prepare', ['--check' => true])->assertFailed();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DEMO DITOLAK');
        app(OperationalDemoSeeder::class)->run();
    }
}
