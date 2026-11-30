#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Models\MasterPoskoSourceRow;
use App\Models\Posko;
use App\Models\PoskoExternalIdentifier;
use App\Services\GoogleSheetValues;
use App\Services\Topology\PoskoIdentityReconciler;
use App\Services\Topology\PoskoIdentityResolver;
use App\Support\PoskoIdentity;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const V2C1_LOCK_KEY = 861_724_031;
const V2C1_DATABASE_PREFIX = 'ulp_sribhawono_v2c1_test_';

/** @throws RuntimeException */
function ensure(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function runtimeEnvironment(array $overrides): array
{
    $environment = getenv();
    ensure(is_array($environment), 'Tidak dapat membaca environment proses.');

    return array_replace($environment, $overrides);
}

function applyEnvironment(array $values): void
{
    foreach ($values as $key => $value) {
        $string = (string) $value;
        putenv("{$key}={$string}");
        $_ENV[$key] = $string;
        $_SERVER[$key] = $string;
    }
}

/**
 * Bootstrap Laravel tanpa membaca repository .env: environment path diarahkan ke direktori kosong
 * sebelum Console Kernel menjalankan LoadEnvironmentVariables.
 */
function bootLaravel(string $backendPath, array $environment): array
{
    applyEnvironment($environment);
    require_once $backendPath.'/vendor/autoload.php';

    $emptyEnvironmentPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'v2c1-empty-env-'.bin2hex(random_bytes(8));
    ensure(mkdir($emptyEnvironmentPath, 0700), 'Gagal membuat environment directory sementara.');

    /** @var Illuminate\Foundation\Application $app */
    $app = require $backendPath.'/bootstrap/app.php';
    $app->useEnvironmentPath($emptyEnvironmentPath);
    $app->loadEnvironmentFrom('.env');
    $app->make(Kernel::class)->bootstrap();

    return [$app, $emptyEnvironmentPath];
}

function removeDirectory(string $path): void
{
    if (is_dir($path)) {
        @rmdir($path);
    }
}

function quoteIdentifier(string $identifier): string
{
    return '"'.str_replace('"', '""', $identifier).'"';
}

function pdo(string $host, int $port, string $database, string $user, string $password): PDO
{
    return new PDO(
        "pgsql:host={$host};port={$port};dbname={$database};sslmode=disable",
        $user,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
    );
}

function mappingSnapshot(): array
{
    return PoskoExternalIdentifier::query()
        ->where('source_system', PoskoIdentity::SOURCE_SYSTEM)
        ->orderBy('external_code')
        ->get(['external_code', 'posko_id', 'external_name', 'status_raw', 'source_row_number'])
        ->map(fn (PoskoExternalIdentifier $row) => $row->getAttributes())
        ->all();
}

function childApply(array $options, string $backendPath): never
{
    $required = ['V2C1_CHILD_TOKEN', 'V2C1_PG_HOST', 'V2C1_PG_PORT', 'V2C1_PG_DATABASE', 'V2C1_PG_USER'];
    foreach ($required as $key) {
        ensure((string) getenv($key) !== '', "Child environment {$key} tidak tersedia.");
    }
    ensure(hash_equals((string) getenv('V2C1_CHILD_TOKEN'), (string) ($options['child-token'] ?? '')), 'Child token tidak cocok.');

    [$app, $emptyEnvironmentPath] = bootLaravel($backendPath, runtimeEnvironment([]));
    try {
        $result = $app->make(PoskoIdentityReconciler::class)->apply();
        fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL);
        exit($result['success'] ? 0 : 1);
    } finally {
        DB::disconnect('pgsql');
        removeDirectory($emptyEnvironmentPath);
    }
}

function usage(string $script): string
{
    return <<<TEXT
MASTER_POSKO V2C.1 PostgreSQL isolated test (tidak memakai .env atau Google Sheets live)

Plan only (default, tidak terhubung ke PostgreSQL):
  php {$script}

Execute setelah target lokal diverifikasi dan disetujui:
  set V2C1_PG_PASSWORD=<password PostgreSQL lokal>
  php {$script} --execute --host=127.0.0.1 --port=5432 --user=postgres \
      --admin-database=postgres --database=ulp_sribhawono_v2c1_test_<suffix> \
      --confirm=ulp_sribhawono_v2c1_test_<suffix>

Guard:
  - host wajib localhost/loopback;
  - nama database wajib diawali "ulp_sribhawono_v2c1_test_";
  - database target wajib belum ada dan --confirm harus sama persis;
  - bootstrap/cache/config.php wajib tidak ada;
  - database dibuat khusus test dan selalu di-drop pada cleanup;
  - script tidak membaca repository .env dan tidak menghubungi Google Sheets.
TEXT;
}

$backendPath = dirname(__DIR__);
$options = getopt('', [
    'execute',
    'host:',
    'port::',
    'user:',
    'admin-database::',
    'database:',
    'confirm:',
    'child-apply',
    'child-token:',
]);

if (isset($options['child-apply'])) {
    childApply($options, $backendPath);
}

if (! isset($options['execute'])) {
    fwrite(STDOUT, usage($argv[0]).PHP_EOL);
    exit(0);
}

$host = (string) ($options['host'] ?? '');
$port = (int) ($options['port'] ?? 5432);
$user = (string) ($options['user'] ?? '');
$adminDatabase = (string) ($options['admin-database'] ?? 'postgres');
$database = (string) ($options['database'] ?? '');
$confirm = (string) ($options['confirm'] ?? '');
$password = (string) (getenv('V2C1_PG_PASSWORD') ?: '');

ensure(in_array($host, ['127.0.0.1', 'localhost', '::1'], true), 'Ditolak: host harus PostgreSQL lokal/loopback.');
ensure($port >= 1 && $port <= 65535, 'Port PostgreSQL tidak valid.');
ensure($user !== '', '--user wajib diisi eksplisit.');
ensure($adminDatabase !== '' && $adminDatabase !== $database, 'Admin database harus berbeda dari database test.');
ensure((bool) preg_match('/^'.preg_quote(V2C1_DATABASE_PREFIX, '/').'[a-z0-9_]+$/', $database), 'Nama database test tidak memenuhi prefix/format yang diwajibkan.');
ensure(hash_equals($database, $confirm), '--confirm harus sama persis dengan --database.');
ensure(! file_exists($backendPath.'/bootstrap/cache/config.php'), 'Config cache aktif; hapus dengan prosedur aman sebelum test.');
ensure(extension_loaded('pdo_pgsql'), 'Extension pdo_pgsql tidak tersedia.');
ensure(function_exists('proc_open'), 'proc_open diperlukan untuk uji dua apply konkuren.');

$admin = null;
$app = null;
$emptyEnvironmentPath = null;
$databaseCreated = false;
$exitCode = 1;
$credentialPath = null;

try {
    $admin = pdo($host, $port, $adminDatabase, $user, $password);
    $server = $admin->query('SELECT current_database() AS database, current_user AS username, inet_server_addr() AS address, inet_server_port() AS port, pg_is_in_recovery() AS in_recovery, version() AS version')->fetch();
    ensure($server !== false, 'Tidak dapat memverifikasi server PostgreSQL.');
    ensure($server['database'] === $adminDatabase, 'Admin database hasil koneksi tidak sesuai parameter.');
    ensure(! (bool) $server['in_recovery'], 'Server read-only/in recovery; test dibatalkan.');

    $exists = $admin->prepare('SELECT 1 FROM pg_database WHERE datname = :database');
    $exists->execute(['database' => $database]);
    ensure($exists->fetchColumn() === false, 'Database target sudah ada; script tidak akan memakai atau menghapusnya.');

    fwrite(STDOUT, "VERIFIED_TARGET host={$host} port={$port} admin_db={$adminDatabase} user={$server['username']} server_addr=".($server['address'] ?? 'local-socket').PHP_EOL);
    fwrite(STDOUT, "CREATE_ISOLATED_DATABASE {$database}".PHP_EOL);
    $admin->exec('CREATE DATABASE '.quoteIdentifier($database).' TEMPLATE template0 ENCODING \'UTF8\'');
    $databaseCreated = true;

    $environment = runtimeEnvironment([
        'APP_ENV' => 'testing',
        'APP_DEBUG' => 'false',
        'APP_KEY' => 'base64:'.base64_encode(str_repeat("\0", 32)),
        'LOG_CHANNEL' => 'stderr',
        'CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'array',
        'QUEUE_CONNECTION' => 'sync',
        'DB_CONNECTION' => 'pgsql',
        'DB_URL' => '',
        'DB_HOST' => $host,
        'DB_PORT' => (string) $port,
        'DB_DATABASE' => $database,
        'DB_USERNAME' => $user,
        'DB_PASSWORD' => $password,
        'DB_SEARCH_PATH' => 'public',
        'DB_SSLMODE' => 'disable',
        'GOOGLE_SHEETS_CREDENTIALS_PATH' => '',
        'GOOGLE_SHEETS_SPREADSHEET_ID' => '',
        'APKUK_GENERATOR_ENABLED' => 'false',
        'PASILA_OPENER_ENABLED' => 'false',
        'V2C1_PG_HOST' => $host,
        'V2C1_PG_PORT' => (string) $port,
        'V2C1_PG_DATABASE' => $database,
        'V2C1_PG_USER' => $user,
        'V2C1_PG_PASSWORD' => $password,
    ]);
    [$app, $emptyEnvironmentPath] = bootLaravel($backendPath, $environment);

    ensure(DB::getDriverName() === 'pgsql', 'Laravel tidak memakai driver pgsql.');
    ensure(DB::scalar('SELECT current_database()') === $database, 'Laravel terhubung ke database yang salah.');

    fwrite(STDOUT, "TEST migration up/down...".PHP_EOL);
    ensure(Artisan::call('migrate', ['--force' => true]) === 0, 'Migration up gagal: '.Artisan::output());
    $v2cMigration = require $backendPath.'/database/migrations/2026_11_30_000002_create_master_posko_identity_tables.php';
    $v2cMigration->down();
    ensure(! Schema::hasTable('master_posko_source_rows') && ! Schema::hasTable('posko_external_identifiers'), 'Migration down tidak menghapus kedua tabel V2C.1.');
    $v2cMigration->up();
    ensure(Schema::hasTable('master_posko_source_rows') && Schema::hasTable('posko_external_identifiers'), 'Migration up ulang tidak membuat kedua tabel V2C.1.');

    foreach (PoskoIdentity::DEFINITIONS as $code => $definition) {
        MasterPoskoSourceRow::query()->create([
            'posko_id_raw' => $code,
            'posko_raw' => $definition['sps_name'],
            'status_raw' => 'AKTIF',
            'source_row_number' => MasterPoskoSourceRow::query()->count() + 2,
            'imported_at' => now(),
        ]);
    }

    fwrite(STDOUT, "TEST dry-run read-only...".PHP_EOL);
    $beforeDryRun = [Posko::query()->count(), PoskoExternalIdentifier::query()->count(), mappingSnapshot()];
    $dryRun = $app->make(PoskoIdentityReconciler::class)->dryRun();
    ensure($dryRun['success'] && $dryRun['mode'] === 'BOOTSTRAP', 'Dry-run bootstrap gagal.');
    ensure($beforeDryRun === [Posko::query()->count(), PoskoExternalIdentifier::query()->count(), mappingSnapshot()], 'Dry-run menulis database.');

    fwrite(STDOUT, "TEST bootstrap, mapping, UUID/status preservation, idempotency...".PHP_EOL);
    $bootstrap = $app->make(PoskoIdentityReconciler::class)->apply();
    ensure($bootstrap['success'] && $bootstrap['mode'] === 'BOOTSTRAP', 'Apply bootstrap gagal.');
    ensure(Posko::query()->count() === 6 && PoskoExternalIdentifier::query()->count() === 6, 'Bootstrap tidak menghasilkan tepat enam Posko/mapping.');
    $uuidBefore = Posko::query()->orderBy('kode_posko')->pluck('id', 'kode_posko')->all();
    $identityBefore = Posko::query()->orderBy('kode_posko')->get()
        ->mapWithKeys(fn (Posko $posko) => [$posko->kode_posko => [$posko->id, $posko->nama_posko, $posko->is_active]])
        ->all();
    $expectedMappings = [];
    foreach (PoskoIdentity::DEFINITIONS as $externalCode => $definition) {
        $expectedMappings[$externalCode] = $uuidBefore[$definition['legacy_code']];
    }
    $actualMappings = PoskoExternalIdentifier::query()->orderBy('external_code')->pluck('posko_id', 'external_code')->all();
    ensure($actualMappings === $expectedMappings, 'Mapping PSK001-PSK006 tidak menunjuk UUID Posko resmi yang tepat.');
    Posko::query()->where('kode_posko', 'PUGUNG')->update(['is_active' => false]);
    $identityBefore['PUGUNG'][2] = false;
    $idempotent = $app->make(PoskoIdentityReconciler::class)->apply();
    ensure($idempotent['success'] && $idempotent['mode'] === 'PRESERVE_EXISTING', 'Apply idempoten gagal.');
    ensure($uuidBefore === Posko::query()->orderBy('kode_posko')->pluck('id', 'kode_posko')->all(), 'UUID berubah setelah rekonsiliasi ulang.');
    $identityAfter = Posko::query()->orderBy('kode_posko')->get()
        ->mapWithKeys(fn (Posko $posko) => [$posko->kode_posko => [$posko->id, $posko->nama_posko, $posko->is_active]])
        ->all();
    ensure($identityAfter === $identityBefore, 'UUID, kode, nama, atau is_active Posko existing berubah.');

    fwrite(STDOUT, "TEST foreign key restrict...".PHP_EOL);
    $restrictWorked = false;
    try {
        Posko::query()->where('kode_posko', 'SRIBHAWONO')->delete();
    } catch (Throwable) {
        $restrictWorked = true;
    }
    ensure($restrictWorked && Posko::query()->where('kode_posko', 'SRIBHAWONO')->exists(), 'FK mapping tidak restrictOnDelete.');

    fwrite(STDOUT, "TEST unique external code and one-code-per-Posko constraints...".PHP_EOL);
    $duplicateCodeRejected = false;
    $syntheticPosko = Posko::query()->create([
        'kode_posko' => 'V2C1-UNIQUE-TEST',
        'nama_posko' => 'V2C1 UNIQUE TEST',
        'is_active' => false,
    ]);
    try {
        PoskoExternalIdentifier::query()->create([
            'source_system' => PoskoIdentity::SOURCE_SYSTEM,
            'external_code' => 'PSK001',
            'external_name' => 'SRIBAWONO',
            'normalized_name' => 'SRIBAWONO',
            'posko_id' => $syntheticPosko->id,
        ]);
    } catch (Throwable) {
        $duplicateCodeRejected = true;
    } finally {
        $syntheticPosko->delete();
    }
    ensure($duplicateCodeRejected, 'Unique constraint source_system/external_code tidak menolak duplikat.');

    $duplicatePoskoRejected = false;
    try {
        PoskoExternalIdentifier::query()->create([
            'source_system' => PoskoIdentity::SOURCE_SYSTEM,
            'external_code' => 'PSK999',
            'external_name' => 'SYNTHETIC',
            'normalized_name' => 'SYNTHETIC',
            'posko_id' => $uuidBefore['SRIBHAWONO'],
        ]);
    } catch (Throwable) {
        $duplicatePoskoRejected = true;
    }
    ensure($duplicatePoskoRejected && PoskoExternalIdentifier::query()->count() === 6, 'Unique constraint source_system/posko_id tidak terjaga.');

    fwrite(STDOUT, "TEST atomic rollback on write-time conflict...".PHP_EOL);
    PoskoExternalIdentifier::query()->delete();
    DB::unprepared("CREATE FUNCTION v2c1_force_psk006_failure() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN IF NEW.external_code = 'PSK006' THEN RAISE EXCEPTION 'synthetic PSK006 failure'; END IF; RETURN NEW; END; \$\$");
    DB::unprepared('CREATE TRIGGER v2c1_force_psk006_failure BEFORE INSERT OR UPDATE ON posko_external_identifiers FOR EACH ROW EXECUTE FUNCTION v2c1_force_psk006_failure()');
    $forcedFailure = $app->make(PoskoIdentityReconciler::class)->apply();
    ensure(! $forcedFailure['success'], 'Synthetic write conflict tidak menggagalkan apply.');
    ensure(PoskoExternalIdentifier::query()->count() === 0, 'Partial mapping tertinggal; rollback transaksi gagal.');
    DB::unprepared('DROP TRIGGER v2c1_force_psk006_failure ON posko_external_identifiers');
    DB::unprepared('DROP FUNCTION v2c1_force_psk006_failure()');
    ensure($app->make(PoskoIdentityReconciler::class)->apply()['success'], 'Pemulihan mapping setelah rollback gagal.');

    fwrite(STDOUT, "TEST conflicting external code cannot remap...".PHP_EOL);
    PoskoExternalIdentifier::query()->delete();
    $poskos = Posko::query()->get()->keyBy('kode_posko');
    foreach (PoskoIdentity::DEFINITIONS as $code => $definition) {
        $targetCode = match ($code) {
            'PSK001' => 'PUGUNG',
            'PSK002' => 'SRIBHAWONO',
            default => $definition['legacy_code'],
        };
        PoskoExternalIdentifier::query()->create([
            'source_system' => PoskoIdentity::SOURCE_SYSTEM,
            'external_code' => $code,
            'external_name' => $definition['sps_name'],
            'normalized_name' => PoskoIdentity::normalize($definition['sps_name']),
            'status_raw' => 'AKTIF',
            'source_row_number' => array_search($code, array_keys(PoskoIdentity::DEFINITIONS), true) + 2,
            'posko_id' => $poskos[$targetCode]->id,
        ]);
    }
    $conflictBefore = mappingSnapshot();
    $conflict = $app->make(PoskoIdentityReconciler::class)->apply();
    ensure(! $conflict['success'] && $conflictBefore === mappingSnapshot(), 'Mapping konflik dipindahkan atau ditulis sebagian.');
    ensure($app->make(PoskoIdentityResolver::class)->resolve('PSK001') === null, 'Resolver menerima mapping konflik PSK001.');
    PoskoExternalIdentifier::query()->delete();
    ensure($app->make(PoskoIdentityReconciler::class)->apply()['success'], 'Pemulihan mapping resmi gagal.');

    fwrite(STDOUT, "TEST concurrent apply and PostgreSQL advisory lock...".PHP_EOL);
    $lockConnection = pdo($host, $port, $database, $user, $password);
    $lockConnection->beginTransaction();
    $lockConnection->query('SELECT pg_advisory_xact_lock('.V2C1_LOCK_KEY.')');
    $childToken = bin2hex(random_bytes(24));
    $childEnvironment = array_replace($environment, ['V2C1_CHILD_TOKEN' => $childToken]);
    $children = [];
    for ($i = 0; $i < 2; $i++) {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, __FILE__, '--child-apply', '--child-token='.$childToken],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $backendPath,
            $childEnvironment,
        );
        ensure(is_resource($process), 'Gagal memulai child apply.');
        fclose($pipes[0]);
        $children[] = [$process, $pipes];
    }

    $waiting = 0;
    for ($attempt = 0; $attempt < 150 && $waiting < 2; $attempt++) {
        usleep(100_000);
        $statement = $admin->prepare("SELECT count(*) FROM pg_stat_activity WHERE datname = :database AND wait_event_type = 'Lock' AND wait_event = 'advisory'");
        $statement->execute(['database' => $database]);
        $waiting = (int) $statement->fetchColumn();
    }
    ensure($waiting >= 2, 'Dua child apply tidak teramati menunggu advisory lock.');
    $lockConnection->commit();
    $lockConnection = null;

    foreach ($children as [$process, $pipes]) {
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        ensure($code === 0, 'Concurrent child apply gagal: '.$stdout.' '.$stderr);
    }
    ensure($uuidBefore === Posko::query()->orderBy('kode_posko')->pluck('id', 'kode_posko')->all(), 'Concurrent apply mengubah UUID.');
    ensure(PoskoExternalIdentifier::query()->count() === 6, 'Concurrent apply menggandakan/menghilangkan mapping.');

    fwrite(STDOUT, "TEST synthetic SECTION_PIC_RAW import, core sync, post-sync verification...".PHP_EOL);
    $credentialPath = tempnam(sys_get_temp_dir(), 'v2c1-sheet-fake-');
    ensure($credentialPath !== false, 'Gagal membuat fake credential file.');
    ensure(file_put_contents($credentialPath, '{}') !== false, 'Gagal menulis fake credential file.');
    config([
        'services.google_sheets.credentials_path' => $credentialPath,
        'services.google_sheets.spreadsheet_id' => 'synthetic-v2c1-only',
    ]);
    $app->instance(GoogleSheetValues::class, new class extends GoogleSheetValues
    {
        public function get(string $credentialsPath, string $spreadsheetId, string $range, array $params = []): array
        {
            ensure($range === 'SECTION_PIC_RAW!A:ZZ', 'Importer mencoba range selain SECTION_PIC_RAW sintetis.');

            return [
                ['PENYULANG', 'PEMUTUS', 'POSKO PIC'],
                ['REOG', 'SEC V2C1 POSTGRES', 'PSK001'],
            ];
        }
    });
    ensure(Artisan::call('sources:import', ['--only' => ['SECTION_PIC_RAW'], '--replace' => true]) === 0, 'Import SECTION_PIC_RAW sintetis gagal: '.Artisan::output());
    ensure(str_contains(Artisan::output(), 'DEFERRED_MASTER_MISSING'), 'Import sebelum core sync tidak melaporkan deferred master.');
    ensure(Artisan::call('topology:sync-core-masters') === 0, 'Core topology sync gagal: '.Artisan::output());
    ensure(Artisan::call('pasila:section-references') === 0, 'Post-sync Section verification gagal.');
    ensure(str_contains(Artisan::output(), 'status=VERIFIED') && str_contains(Artisan::output(), 'terverifikasi=1'), 'Post-sync Section tidak VERIFIED.');
    @unlink($credentialPath);
    $credentialPath = null;

    fwrite(STDOUT, "PASS seluruh PostgreSQL isolated checks V2C.1".PHP_EOL);
    $exitCode = 0;
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL '.$e->getMessage().PHP_EOL);
} finally {
    if (is_string($credentialPath)) {
        @unlink($credentialPath);
    }
    if ($app !== null) {
        try {
            DB::disconnect('pgsql');
        } catch (Throwable) {
            // Cleanup dilanjutkan melalui admin connection.
        }
    }
    if (is_string($emptyEnvironmentPath)) {
        removeDirectory($emptyEnvironmentPath);
    }
    if ($databaseCreated && $admin instanceof PDO) {
        try {
            $terminate = $admin->prepare('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = :database AND pid <> pg_backend_pid()');
            $terminate->execute(['database' => $database]);
            $admin->exec('DROP DATABASE '.quoteIdentifier($database));
            fwrite(STDOUT, "DROP_ISOLATED_DATABASE {$database}".PHP_EOL);
        } catch (Throwable $cleanupError) {
            fwrite(STDERR, 'CLEANUP FAILURE: '.$cleanupError->getMessage().PHP_EOL);
            $exitCode = 1;
        }
    }
}

exit($exitCode);
