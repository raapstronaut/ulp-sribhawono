<?php

namespace Tests\Feature\Operations;

use App\Models\JtmSourceRow;
use App\Services\GoogleSheetValues;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

final class JtmSourceImportTest extends OperationsTestCase
{
    private const HEADER = [
        'NO', 'ID JTM', 'PENYULANG',
        'ID AWAL', 'NAMA AWAL',
        'LATITUDE AWAL', 'LONGITUDE AWAL',
        'ID AKHIR', 'NAMA AKHIR',
        'LATITUDE AKHIR', 'LONGITUDE AKHIR',
        'JENIS JARINGAN', 'JENIS PENGHANTAR',
        'PANJANG JENIS PENGHANTAR', 'JARAK',
        'FILE PENYULANG', 'BARIS EXCEL',
        'TANGGAL SNAPSHOT',
    ];

    private string $credentialsPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->credentialsPath = tempnam(sys_get_temp_dir(), 'jtm-test');
        file_put_contents($this->credentialsPath, '{}');

        config([
            'services.google_sheets.credentials_path' => $this->credentialsPath,
            'services.google_sheets.spreadsheet_id' => 'sheet-test',
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->credentialsPath);

        parent::tearDown();
    }

    private function row(
        string $number = '1',
        string $start = 'A001',
        string $end = 'A002'
    ): array {
        return [
            $number, 'JTM001', 'BAUNG 2',
            $start, 'TIANG AWAL', '-5.25488', '105.51600',
            $end, 'TIANG AKHIR', '-5.25455', '105.51567',
            'SUTM', 'AAAC', '150', '51.78',
            'BAUNG 2', '6', '2026-11-29',
        ];
    }

    private function fakeRows(array $rows): void
    {
        $fake = \Mockery::mock(GoogleSheetValues::class);

        $fake->shouldReceive('get')
            ->with(
                $this->credentialsPath,
                'sheet-test',
                'JTM_RAW!A:ZZ'
            )
            ->andReturn($rows);

        $this->app->instance(GoogleSheetValues::class, $fake);
    }

    private function runImport(
        string $expected = '1',
        bool $replace = false
    ): int {
        return Artisan::call('sources:import', [
            '--only' => ['JTM_RAW'],
            '--jtm-expected-rows' => $expected,
            '--replace' => $replace,
        ]);
    }

    public function test_import_preserves_all_source_columns(): void
    {
        $row = $this->row();
        $this->fakeRows([self::HEADER, $row]);

        $this->assertSame(0, $this->runImport(), Artisan::output());

        $record = JtmSourceRow::query()->sole();

        $columns = array_slice($record->getFillable(), 0, 18);

        $this->assertSame(
            $row,
            array_map(fn ($column) => $record->{$column}, $columns)
        );

        $this->assertSame(2, $record->source_row_number);
    }

    public function test_repeated_network_id_is_allowed(): void
    {
        $this->fakeRows([
            self::HEADER,
            $this->row('1', 'A001', 'A002'),
            $this->row('2', 'A002', 'A003'),
        ]);

        $this->assertSame(0, $this->runImport('2'), Artisan::output());
        $this->assertSame(2, JtmSourceRow::query()->count());

        $this->assertSame(
            1,
            JtmSourceRow::query()->distinct()->count('id_jtm_raw')
        );
    }

    public function test_replace_is_idempotent(): void
    {
        $this->fakeRows([self::HEADER, $this->row()]);

        $this->assertSame(0, $this->runImport());
        $this->assertSame(0, $this->runImport('1', true));
        $this->assertSame(1, JtmSourceRow::query()->count());
    }

    public function test_existing_snapshot_requires_explicit_replace(): void
    {
        $this->fakeRows([self::HEADER, $this->row()]);

        $this->assertSame(0, $this->runImport());
        $this->assertSame(1, $this->runImport());
        $this->assertSame(1, JtmSourceRow::query()->count());
    }

    public function test_missing_expected_count_is_rejected(): void
    {
        $fake = \Mockery::mock(GoogleSheetValues::class);
        $fake->shouldNotReceive('get');
        $this->app->instance(GoogleSheetValues::class, $fake);

        $this->assertSame(1, Artisan::call('sources:import', [
            '--only' => ['JTM_RAW'],
        ]));

        $this->assertSame(0, JtmSourceRow::query()->count());
    }

    public function test_truncated_snapshot_preserves_previous_rows(): void
    {
        $this->fakeRows([self::HEADER, $this->row()]);
        $this->assertSame(0, $this->runImport());

        $before = JtmSourceRow::query()->get()->toArray();

        $this->fakeRows([
            self::HEADER,
            $this->row('2', 'B001', 'B002'),
        ]);

        $this->assertSame(1, $this->runImport('2', true));
        $this->assertSame($before, JtmSourceRow::query()->get()->toArray());
    }

    public function test_invalid_header_preserves_previous_rows(): void
    {
        $this->fakeRows([self::HEADER, $this->row()]);
        $this->assertSame(0, $this->runImport());

        $before = JtmSourceRow::query()->get()->toArray();

        $header = self::HEADER;
        $header[3] = 'WRONG HEADER';

        $this->fakeRows([$header, $this->row()]);

        $this->assertSame(1, $this->runImport('1', true));
        $this->assertSame($before, JtmSourceRow::query()->get()->toArray());
    }

    public function test_extra_data_column_is_rejected(): void
    {
        $this->fakeRows([
            self::HEADER,
            [...$this->row(), 'EXTRA'],
        ]);

        $this->assertSame(1, $this->runImport());
        $this->assertSame(0, JtmSourceRow::query()->count());
    }

    public function test_import_does_not_modify_other_sources(): void
    {
        $tables = [
            'asset_source_rows',
            'vegetasi_source_rows',
            'section_pic_source_rows',
            'apkuks',
            'work_orders',
            'poskos',
        ];

        $snapshot = fn () => array_map(
            fn ($table) => DB::table($table)->orderBy('id')->get()->toJson(),
            $tables
        );

        $before = $snapshot();

        $this->fakeRows([self::HEADER, $this->row()]);

        $this->assertSame(0, $this->runImport(), Artisan::output());
        $this->assertSame($before, $snapshot());
    }
}
