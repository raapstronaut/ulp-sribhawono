<?php

namespace Tests\Feature;

use App\Services\GoogleSheetValues;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

final class VegetationReferenceImportTest extends TestCase
{
    private string $credentialFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $migration = require database_path('migrations/2026_12_06_000001_create_vegetation_reference_tables.php');
        $migration->up();
        $this->credentialFile = tempnam(sys_get_temp_dir(), 'sps_import_');
        config()->set('services.google_sheets.credentials_path', $this->credentialFile);
        config()->set('services.google_sheets.spreadsheet_id', 'test-spreadsheet');
    }

    protected function tearDown(): void
    {
        if (isset($this->credentialFile) && is_file($this->credentialFile)) {
            unlink($this->credentialFile);
        }
        parent::tearDown();
    }

    private function sheet(): array
    {
        return [
            ['Jenis Pohon', 'Pertumbuhan Pohon (cm/hari)', 'Status', '', 'Batas Aman Jarak pohon', 'Batas bahaya jarak pohon', 'Status'],
            ['AKASIA', '1', 'Active', '', '100', '3.01', 'Baik'],
            ['BAMBU', '4', 'Active', '', '3', '2.01', 'Cukup'],
            ['CEMARA', '3', 'Active', '', '2', '1.01', 'Kurang'],
            ['KELAPA', '4', 'Active', '', '1', '0.1', 'Buruk'],
        ];
    }

    private function mockSheet(array $rows): void
    {
        $mock = Mockery::mock(GoogleSheetValues::class);
        $mock->shouldReceive('get')->once()
            ->with($this->credentialFile, 'test-spreadsheet', 'REF_VEGETASI!A:ZZ')
            ->andReturn($rows);
        $this->app->instance(GoogleSheetValues::class, $mock);
    }

    private function importOptions(bool $replace = false): array
    {
        return ['--apply' => true, '--replace' => $replace,
            '--expected-growth' => '4', '--expected-distances' => '4'];
    }

    private function seedOld(bool $verified = false): void
    {
        DB::table('vegetation_growth_references')->insert([
            'tree_name_raw' => 'OLD', 'is_verified' => $verified,
        ]);
        DB::table('vegetation_distance_references')->insert(['category_raw' => 'OLD']);
    }

    private function assertOld(): void
    {
        $this->assertDatabaseCount('vegetation_growth_references', 1);
        $this->assertDatabaseCount('vegetation_distance_references', 1);
        $this->assertDatabaseHas('vegetation_growth_references', ['tree_name_raw' => 'OLD']);
        $this->assertDatabaseHas('vegetation_distance_references', ['category_raw' => 'OLD']);
    }

    public function test_preview_never_changes_snapshot(): void
    {
        $this->seedOld();
        $this->mockSheet($this->sheet());
        $this->artisan('vegetation:references-import')->assertExitCode(0);
        $this->assertOld();
    }

    public function test_apply_inserts_unverified_references_with_provenance(): void
    {
        $this->mockSheet($this->sheet());
        $this->artisan('vegetation:references-import', $this->importOptions())->assertExitCode(0);
        $this->assertDatabaseCount('vegetation_growth_references', 4);
        $this->assertDatabaseCount('vegetation_distance_references', 4);
        $this->assertDatabaseHas('vegetation_growth_references', [
            'tree_name_raw' => 'AKASIA', 'source_row_number' => 2, 'is_verified' => false,
        ]);
        $this->assertDatabaseHas('vegetation_distance_references', [
            'category_raw' => 'Buruk', 'source_row_number' => 5, 'is_verified' => false,
        ]);
        $this->assertSame(0, DB::table('vegetation_growth_references')->where('is_verified', true)->count());
        $this->assertSame(0, DB::table('vegetation_distance_references')->where('is_verified', true)->count());
    }

    public function test_mismatched_expected_count_preserves_snapshot(): void
    {
        $this->seedOld();
        $this->mockSheet($this->sheet());
        $options = $this->importOptions(true);
        $options['--expected-growth'] = '5';
        $this->artisan('vegetation:references-import', $options)->assertExitCode(1);
        $this->assertOld();
    }

    public function test_existing_snapshot_requires_replace(): void
    {
        $this->seedOld();
        $this->mockSheet($this->sheet());
        $this->artisan('vegetation:references-import', $this->importOptions())->assertExitCode(1);
        $this->assertOld();
    }

    public function test_replace_unverified_snapshot(): void
    {
        $this->seedOld();
        $this->mockSheet($this->sheet());
        $this->artisan('vegetation:references-import', $this->importOptions(true))->assertExitCode(0);
        $this->assertDatabaseCount('vegetation_growth_references', 4);
        $this->assertDatabaseCount('vegetation_distance_references', 4);
        $this->assertDatabaseMissing('vegetation_growth_references', ['tree_name_raw' => 'OLD']);
    }

    public function test_verified_snapshot_cannot_be_replaced(): void
    {
        $this->seedOld(true);
        $this->mockSheet($this->sheet());
        $this->artisan('vegetation:references-import', $this->importOptions(true))->assertExitCode(1);
        $this->assertOld();
        $this->assertDatabaseHas('vegetation_growth_references', ['tree_name_raw' => 'OLD', 'is_verified' => true]);
    }

    public function test_invalid_header_preserves_snapshot(): void
    {
        $this->seedOld();
        $rows = $this->sheet();
        $rows[0][0] = 'WRONG';
        $this->mockSheet($rows);
        $this->artisan('vegetation:references-import', $this->importOptions(true))->assertExitCode(1);
        $this->assertOld();
    }

    public function test_missing_category_preserves_snapshot(): void
    {
        $this->seedOld();
        $rows = $this->sheet();
        $rows[4] = array_slice($rows[4], 0, 3);
        $this->mockSheet($rows);
        $this->artisan('vegetation:references-import', $this->importOptions(true))->assertExitCode(1);
        $this->assertOld();
    }

    public function test_insert_failure_rolls_back_both_tables(): void
    {
        $this->seedOld();
        DB::unprepared("CREATE TRIGGER reject_distance BEFORE INSERT ON vegetation_distance_references BEGIN SELECT RAISE(ABORT, 'test fault'); END");
        $this->mockSheet($this->sheet());
        $this->artisan('vegetation:references-import', $this->importOptions(true))->assertExitCode(1);
        $this->assertOld();
    }
}