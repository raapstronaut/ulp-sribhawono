<?php

namespace Tests\Feature;

use App\Services\GoogleSheetValues;
use Mockery;
use Tests\TestCase;

final class VegetationReferencePreviewTest extends TestCase
{
    private string $credentialFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->credentialFile = tempnam(sys_get_temp_dir(), 'sps_ref_');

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

    private function validSheet(): array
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

        $mock->shouldReceive('get')
            ->once()
            ->with(
                $this->credentialFile,
                'test-spreadsheet',
                'REF_VEGETASI!A:G'
            )
            ->andReturn($rows);

        $this->app->instance(GoogleSheetValues::class, $mock);
    }

    public function test_valid_reference_preview_succeeds(): void
    {
        $this->mockSheet($this->validSheet());

        $this->artisan('vegetation:references-preview')
            ->expectsOutput('PASS: Struktur dan nilai referensi valid.')
            ->assertExitCode(0);
    }

    public function test_changed_header_is_rejected(): void
    {
        $rows = $this->validSheet();
        $rows[0][0] = 'HEADER SALAH';

        $this->mockSheet($rows);

        $this->artisan('vegetation:references-preview')
            ->expectsOutput('Header REF_VEGETASI tidak sesuai pada kolom 1')
            ->assertExitCode(1);
    }

    public function test_overlapping_distances_are_rejected(): void
    {
        $rows = $this->validSheet();
        $rows[2][5] = '1.5';

        $this->mockSheet($rows);

        $this->artisan('vegetation:references-preview')
            ->assertExitCode(1);
    }
}