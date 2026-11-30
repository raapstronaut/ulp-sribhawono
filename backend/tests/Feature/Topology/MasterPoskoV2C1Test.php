<?php

namespace Tests\Feature\Topology;

use App\Models\MasterPoskoSourceRow;
use App\Models\Penyulang;
use App\Models\Posko;
use App\Models\PoskoExternalIdentifier;
use App\Services\Apkuk\SectionPoskoMap;
use App\Services\GoogleSheetValues;
use App\Services\Topology\MasterPoskoSnapshot;
use App\Services\Topology\PoskoIdentityReconciler;
use App\Services\Topology\PoskoIdentityResolver;
use App\Support\PoskoIdentity;
use ArrayObject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MasterPoskoV2C1Test extends TestCase
{
    use RefreshDatabase;

    private string $credentialsPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->credentialsPath = tempnam(sys_get_temp_dir(), 'master-posko-cred');
        file_put_contents($this->credentialsPath, '{}');
        config([
            'services.google_sheets.credentials_path' => $this->credentialsPath,
            'services.google_sheets.spreadsheet_id' => 'synthetic-test-sheet',
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->credentialsPath);
        parent::tearDown();
    }

    public function test_empty_database_bootstraps_exactly_six_legacy_poskos_and_is_idempotent(): void
    {
        $this->stageApprovedSnapshot();

        $first = app(PoskoIdentityReconciler::class)->apply();
        $this->assertTrue($first['success'], implode(' ', $first['errors']));
        $this->assertSame('BOOTSTRAP', $first['mode']);
        $expected = PoskoIdentity::officialPoskos();
        ksort($expected);
        $this->assertSame($expected, Posko::query()->orderBy('kode_posko')->pluck('nama_posko', 'kode_posko')->all());
        $this->assertSame(6, PoskoExternalIdentifier::query()->count());
        $uuids = Posko::query()->pluck('id', 'kode_posko')->all();

        $second = app(PoskoIdentityReconciler::class)->apply();
        $this->assertTrue($second['success']);
        $this->assertSame('PRESERVE_EXISTING', $second['mode']);
        $this->assertStringContainsString('Tidak berubah: PSK001', implode(' ', $second['changes']));
        $this->assertSame($uuids, Posko::query()->pluck('id', 'kode_posko')->all());
        $this->assertSame(6, PoskoExternalIdentifier::query()->count());
    }

    public function test_existing_uuid_foreign_key_legacy_identity_and_active_status_are_preserved(): void
    {
        $poskos = $this->createOfficialPoskos(['PUGUNG' => false]);
        $penyulang = Penyulang::create(['kode_penyulang' => 'REOG', 'nama_penyulang' => 'REOG']);
        DB::table('posko_penyulang')->insert([
            'posko_id' => $poskos['PUGUNG']->id,
            'penyulang_id' => $penyulang->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $before = Posko::query()->orderBy('kode_posko')->get()->mapWithKeys(fn (Posko $posko) => [$posko->kode_posko => [$posko->id, $posko->nama_posko, $posko->is_active]])->all();
        $this->stageApprovedSnapshot('AKTIF SPS');

        $result = app(PoskoIdentityReconciler::class)->apply();

        $this->assertTrue($result['success'], implode(' ', $result['errors']));
        $after = Posko::query()->orderBy('kode_posko')->get()->mapWithKeys(fn (Posko $posko) => [$posko->kode_posko => [$posko->id, $posko->nama_posko, $posko->is_active]])->all();
        $this->assertSame($before, $after);
        $this->assertDatabaseHas('posko_penyulang', ['posko_id' => $poskos['PUGUNG']->id, 'penyulang_id' => $penyulang->id]);
        $this->assertSame('AKTIF SPS', PoskoExternalIdentifier::query()->where('external_code', 'PSK002')->value('status_raw'));
        $this->assertFalse($poskos['PUGUNG']->refresh()->is_active, 'Status SPS tidak boleh mengaktifkan Posko internal.');
    }

    public function test_dry_run_is_read_only_and_reports_bootstrap_diff(): void
    {
        $this->stageApprovedSnapshot();

        $result = app(PoskoIdentityReconciler::class)->dryRun();

        $this->assertTrue($result['success']);
        $this->assertSame('BOOTSTRAP', $result['mode']);
        $this->assertStringContainsString('read-only', $result['message']);
        $this->assertCount(7, $result['changes']);
        $this->assertSame(0, Posko::query()->count());
        $this->assertSame(0, PoskoExternalIdentifier::query()->count());
    }

    public function test_conflicting_external_identifier_aborts_without_partial_write(): void
    {
        $poskos = $this->createOfficialPoskos();
        $this->stageApprovedSnapshot();
        PoskoExternalIdentifier::query()->create([
            'source_system' => PoskoIdentity::SOURCE_SYSTEM,
            'external_code' => 'PSK001',
            'external_name' => 'SRIBAWONO',
            'normalized_name' => 'SRIBAWONO',
            'posko_id' => $poskos['PUGUNG']->id,
        ]);

        $result = app(PoskoIdentityReconciler::class)->apply();

        $this->assertFalse($result['success']);
        $this->assertSame('CONFLICT', $result['mode']);
        $this->assertStringContainsString('UUID berbeda', implode(' ', $result['errors']));
        $this->assertSame(1, PoskoExternalIdentifier::query()->count());
        $this->assertSame($poskos['PUGUNG']->id, PoskoExternalIdentifier::query()->sole()->posko_id);
        $this->assertSame(6, Posko::query()->count());
    }

    public function test_corrupt_six_row_mapping_is_not_resolved_and_core_sync_fails_closed(): void
    {
        $poskos = $this->createOfficialPoskos();
        $this->stageApprovedSnapshot();
        foreach (PoskoIdentity::DEFINITIONS as $code => $definition) {
            $target = match ($code) {
                'PSK001' => $poskos['PUGUNG'],
                'PSK002' => $poskos['SRIBHAWONO'],
                default => $poskos[$definition['legacy_code']],
            };
            PoskoExternalIdentifier::query()->create([
                'source_system' => PoskoIdentity::SOURCE_SYSTEM,
                'external_code' => $code,
                'external_name' => $definition['sps_name'],
                'normalized_name' => PoskoIdentity::normalize($definition['sps_name']),
                'posko_id' => $target->id,
            ]);
        }
        DB::table('section_pic_source_rows')->insert([
            'penyulang_raw' => 'REOG',
            'pemutus_raw' => 'SEC CONFLICT',
            'posko_pic_raw' => 'PSK001',
            'source_row_number' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertNull(app(PoskoIdentityResolver::class)->resolve('PSK001'));
        $this->assertSame(1, Artisan::call('topology:sync-core-masters'));
        $this->assertStringContainsString('mapping belum lengkap atau konflik', Artisan::output());
        $this->assertSame(0, Penyulang::query()->count());
        $this->assertSame(0, DB::table('posko_penyulang')->count());
    }

    /** @return array<string, array{array<int, array<string, mixed>>, string}> */
    public static function invalidSnapshots(): array
    {
        $valid = self::snapshotArrays();

        return [
            'empty' => [[], 'kode yang hilang'],
            'partial' => [array_slice($valid, 0, 5), 'PSK006'],
            'duplicate code' => [[...$valid, $valid[0]], 'duplikat'],
            'duplicate name' => [[...array_slice($valid, 0, 5), ['posko_id_raw' => 'PSK006', 'posko_raw' => 'PUGUNG', 'source_row_number' => 8]], 'duplikat'],
            'wrong code' => [[...array_slice($valid, 0, 5), ['posko_id_raw' => 'PSK999', 'posko_raw' => 'TRIDATU', 'source_row_number' => 8]], 'tidak disetujui'],
            'swapped pair' => [[...array_slice($valid, 0, 4), ['posko_id_raw' => 'PSK005', 'posko_raw' => 'TRIDATU', 'source_row_number' => 7], ['posko_id_raw' => 'PSK006', 'posko_raw' => 'WAY JEPARA', 'source_row_number' => 8]], 'tidak sesuai'],
        ];
    }

    #[DataProvider('invalidSnapshots')]
    public function test_empty_partial_duplicate_wrong_and_swapped_snapshots_are_rejected_before_write(array $rows, string $expected): void
    {
        $result = app(MasterPoskoSnapshot::class)->validate($rows);

        $this->assertFalse($result['valid']);
        $this->assertStringContainsString($expected, implode(' ', $result['errors']));
        $this->assertSame(0, MasterPoskoSourceRow::query()->count());
    }

    public function test_importer_uses_exact_header_replaces_atomically_and_is_idempotent(): void
    {
        $rows = [['POSKO_ID', 'POSKO', 'STATUS']];
        foreach (self::snapshotArrays() as $row) {
            $rows[] = [$row['posko_id_raw'], $row['posko_raw'], 'AKTIF'];
        }
        $reads = new ArrayObject;
        $this->fakeSheets($rows, $reads);

        $this->assertSame(0, Artisan::call('sources:import', ['--only' => ['MASTER_POSKO'], '--replace' => true]), Artisan::output());
        $first = MasterPoskoSourceRow::query()->orderBy('source_row_number')->get()->map->only(['posko_id_raw', 'posko_raw', 'status_raw', 'source_row_number'])->all();
        $this->assertCount(6, $first);
        $this->assertSame(['MASTER_POSKO!A:ZZ'], $reads->getArrayCopy());

        $this->fakeSheets($rows, new ArrayObject);
        $this->assertSame(0, Artisan::call('sources:import', ['--only' => ['MASTER_POSKO'], '--replace' => true]), Artisan::output());
        $this->assertSame($first, MasterPoskoSourceRow::query()->orderBy('source_row_number')->get()->map->only(['posko_id_raw', 'posko_raw', 'status_raw', 'source_row_number'])->all());

        $invalid = $rows;
        array_pop($invalid);
        $this->fakeSheets($invalid, new ArrayObject);
        $this->assertSame(1, Artisan::call('sources:import', ['--only' => ['MASTER_POSKO'], '--replace' => true]));
        $this->assertSame($first, MasterPoskoSourceRow::query()->orderBy('source_row_number')->get()->map->only(['posko_id_raw', 'posko_raw', 'status_raw', 'source_row_number'])->all());
    }

    public function test_resolver_and_section_map_accept_legacy_sps_alias_and_verified_external_code(): void
    {
        $poskos = $this->createOfficialPoskos();
        $this->stageApprovedSnapshot();
        $this->assertTrue(app(PoskoIdentityReconciler::class)->apply()['success']);
        $resolver = app(PoskoIdentityResolver::class);

        $this->assertSame($poskos['SRIBHAWONO']->id, $resolver->resolve('SRIBHAWONO')->id);
        $this->assertSame($poskos['SRIBHAWONO']->id, $resolver->resolve('SRIBAWONO')->id);
        $this->assertSame($poskos['SRIBHAWONO']->id, $resolver->resolve('PSK001')->id);

        Penyulang::create(['kode_penyulang' => 'REOG', 'nama_penyulang' => 'REOG']);
        $map = SectionPoskoMap::fromRows([
            (object) ['penyulang_raw' => 'REOG', 'pemutus_raw' => 'SEC LEGACY', 'posko_pic_raw' => 'SRIBHAWONO'],
            (object) ['penyulang_raw' => null, 'pemutus_raw' => 'SEC SPS', 'posko_pic_raw' => 'SRIBAWONO'],
            (object) ['penyulang_raw' => null, 'pemutus_raw' => 'SEC CODE', 'posko_pic_raw' => 'PSK001'],
        ]);
        foreach (['SEC LEGACY', 'SEC SPS', 'SEC CODE'] as $section) {
            $this->assertSame($poskos['SRIBHAWONO']->id, $map->entry($section)['posko']->id);
        }
    }

    public function test_section_verification_reports_deferred_verified_and_conflict_states(): void
    {
        DB::table('section_pic_source_rows')->insert([
            ['penyulang_raw' => 'REOG', 'pemutus_raw' => 'SEC 1', 'posko_pic_raw' => 'PUGUNG', 'source_row_number' => 2, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->assertSame(0, Artisan::call('pasila:section-references'));
        $this->assertStringContainsString('status=DEFERRED_MASTER_MISSING', Artisan::output());

        Posko::create(['kode_posko' => 'PUGUNG', 'nama_posko' => 'PUGUNG']);
        Penyulang::create(['kode_penyulang' => 'REOG', 'nama_penyulang' => 'REOG']);
        $this->assertSame(0, Artisan::call('pasila:section-references'));
        $this->assertStringContainsString('status=VERIFIED', Artisan::output());

        DB::table('section_pic_source_rows')->insert([
            ['penyulang_raw' => null, 'pemutus_raw' => 'SEC 1', 'posko_pic_raw' => 'UNKNOWN', 'source_row_number' => 3, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->assertSame(0, Artisan::call('pasila:section-references'));
        $this->assertStringContainsString('status=CONFLICT', Artisan::output());
    }

    public function test_core_sync_resolves_verified_external_code_without_overwriting_posko_status(): void
    {
        $poskos = $this->createOfficialPoskos(['PUGUNG' => false]);
        $this->stageApprovedSnapshot();
        $this->assertTrue(app(PoskoIdentityReconciler::class)->apply()['success']);
        DB::table('section_pic_source_rows')->insert([
            'penyulang_raw' => 'REOG',
            'pemutus_raw' => 'SEC 1',
            'posko_pic_raw' => 'PSK001',
            'source_row_number' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(0, Artisan::call('topology:sync-core-masters'), Artisan::output());
        $this->assertDatabaseHas('posko_penyulang', [
            'posko_id' => $poskos['SRIBHAWONO']->id,
            'penyulang_id' => Penyulang::query()->where('kode_penyulang', 'REOG')->value('id'),
        ]);
        $this->assertFalse($poskos['PUGUNG']->refresh()->is_active);
    }

    public function test_v2c1_migration_is_reversible_in_test_database(): void
    {
        $migration = require database_path('migrations/2026_11_30_000002_create_master_posko_identity_tables.php');

        $migration->down();
        $this->assertFalse(Schema::hasTable('master_posko_source_rows'));
        $this->assertFalse(Schema::hasTable('posko_external_identifiers'));

        $migration->up();
        $this->assertTrue(Schema::hasTable('master_posko_source_rows'));
        $this->assertTrue(Schema::hasTable('posko_external_identifiers'));
    }

    /** @return array<string, Posko> */
    private function createOfficialPoskos(array $activeOverrides = []): array
    {
        $result = [];
        foreach (PoskoIdentity::officialPoskos() as $code => $name) {
            $result[$code] = Posko::create([
                'kode_posko' => $code,
                'nama_posko' => $name,
                'is_active' => $activeOverrides[$code] ?? true,
            ]);
        }

        return $result;
    }

    private function stageApprovedSnapshot(string $status = 'AKTIF'): void
    {
        foreach (self::snapshotArrays() as $row) {
            MasterPoskoSourceRow::query()->create([...$row, 'status_raw' => $status]);
        }
    }

    /** @return array<int, array{posko_id_raw: string, posko_raw: string, source_row_number: int}> */
    private static function snapshotArrays(): array
    {
        $rows = [];
        foreach (PoskoIdentity::DEFINITIONS as $code => $definition) {
            $rows[] = ['posko_id_raw' => $code, 'posko_raw' => $definition['sps_name'], 'source_row_number' => count($rows) + 2];
        }

        return $rows;
    }

    private function fakeSheets(array $rows, ArrayObject $reads): void
    {
        $this->app->instance(GoogleSheetValues::class, new class($rows, $reads) extends GoogleSheetValues
        {
            public function __construct(private array $rows, private ArrayObject $reads) {}

            public function get(string $credentialsPath, string $spreadsheetId, string $range, array $params = []): array
            {
                $this->reads[] = $range;

                return $this->rows;
            }
        });
    }
}
