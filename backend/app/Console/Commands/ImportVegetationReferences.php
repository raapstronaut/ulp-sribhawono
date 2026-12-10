<?php

namespace App\Console\Commands;

use App\Services\GoogleSheetValues;
use App\Services\Vegetation\VegetationReferenceParser;
use App\Services\Vegetation\VegetationReferenceValidator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class ImportVegetationReferences extends Command
{
    protected $signature = 'vegetation:references-import
        {--apply : Izinkan penulisan database}
        {--replace : Izinkan mengganti snapshot lama}
        {--expected-growth= : Jumlah referensi pohon yang telah diperiksa}
        {--expected-distances= : Jumlah referensi jarak yang telah diperiksa}';

    protected $description = 'Validasi dan import REF_VEGETASI secara terkendali';

    public function handle(
        GoogleSheetValues $sheets,
        VegetationReferenceParser $parser,
        VegetationReferenceValidator $validator
    ): int {
        $credentials = config('services.google_sheets.credentials_path');
        $spreadsheetId = config('services.google_sheets.spreadsheet_id');

        if (!is_string($credentials) || !is_file($credentials)
            || !is_string($spreadsheetId) || trim($spreadsheetId) === '') {
            $this->error('Konfigurasi Google Sheets belum lengkap.');
            return self::FAILURE;
        }

        try {
            $rows = $sheets->get(
                $credentials,
                $spreadsheetId,
                'REF_VEGETASI!A:ZZ'
            );
        } catch (\Throwable $e) {
            $this->error('Gagal membaca REF_VEGETASI.');
            return self::FAILURE;
        }

        if (count($rows) < 2) {
            $this->error('Snapshot REF_VEGETASI kosong.');
            return self::FAILURE;
        }

        $headers = [
            0 => 'Jenis Pohon',
            1 => 'Pertumbuhan Pohon (cm/hari)',
            2 => 'Status',
            4 => 'Batas Aman Jarak pohon',
            5 => 'Batas bahaya jarak pohon',
            6 => 'Status',
        ];

        foreach ($headers as $column => $expected) {
            if (trim((string) ($rows[0][$column] ?? '')) !== $expected) {
                $this->error('Header salah pada kolom '.($column + 1));
                return self::FAILURE;
            }
        }

        if (trim((string) ($rows[0][3] ?? '')) !== '') {
            $this->error('Kolom pemisah D tidak sesuai.');
            return self::FAILURE;
        }

        foreach ($rows as $index => $row) {
            if (count($row) > 7 || trim((string) ($row[3] ?? '')) !== '') {
                $this->error('Struktur tidak valid pada baris '.($index + 1));
                return self::FAILURE;
            }
        }

        $parsed = $parser->parse($rows);
        $growth = $parsed['growth'];
        $distances = $parsed['distances'];

        $errors = [
            ...$validator->validateGrowth($growth),
            ...$validator->validateDistances($distances),
        ];

        $categories = array_map(
            fn (array $row): string =>
                mb_strtoupper(trim((string) $row['category_raw'])),
            $distances
        );

        sort($categories);

        $required = ['BAIK', 'BURUK', 'CUKUP', 'KURANG'];
        sort($required);

        if ($growth === [] || $categories !== $required) {
            $errors[] = 'Referensi pohon atau empat kategori jarak tidak lengkap.';
        }

        $this->line('Pertumbuhan: '.count($growth).' baris');
        $this->line('Kategori jarak: '.count($distances).' baris');

        if ($errors !== []) {
            foreach (array_slice($errors, 0, 30) as $error) {
                $this->warn($error);
            }

            $this->error('Validasi gagal: '.count($errors).' masalah.');
            return self::FAILURE;
        }

        if (!$this->option('apply')) {
            $this->info('PASS: Preview valid. Database tidak diubah.');
            return self::SUCCESS;
        }

        // Operational database import is a separate, explicitly approved step.
        if (!app()->environment('testing')
            || DB::connection()->getDriverName() !== 'sqlite'
            || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->error('Apply tahap SPS-01A hanya diizinkan pada SQLite in-memory testing.');
            return self::FAILURE;
        }

        $expectedGrowth = filter_var(
            $this->option('expected-growth'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        $expectedDistances = filter_var(
            $this->option('expected-distances'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($expectedGrowth === false || $expectedDistances === false
            || $expectedGrowth !== count($growth)
            || $expectedDistances !== count($distances)) {
            $this->error('Konfirmasi jumlah baris tidak sesuai.');
            return self::FAILURE;
        }

        foreach ([
            'vegetation_growth_references',
            'vegetation_distance_references',
        ] as $table) {
            if (!Schema::hasTable($table)) {
                $this->error("Tabel {$table} belum tersedia.");
                return self::FAILURE;
            }
        }

        try {
            DB::transaction(function () use ($growth, $distances): void {
                $growthTable = 'vegetation_growth_references';
                $distanceTable = 'vegetation_distance_references';

                $oldGrowth = DB::table($growthTable)->count();
                $oldDistances = DB::table($distanceTable)->count();

                if (($oldGrowth > 0 || $oldDistances > 0)
                    && !$this->option('replace')) {
                    throw new \RuntimeException(
                        'Snapshot lama tersedia. --replace diperlukan.'
                    );
                }

                if (DB::table($growthTable)->where('is_verified', true)->exists()
                    || DB::table($distanceTable)->where('is_verified', true)->exists()) {
                    throw new \RuntimeException(
                        'Snapshot terverifikasi tidak boleh diganti otomatis.'
                    );
                }

                $now = now();

                $prepare = static function (array $rows) use ($now): array {
                    return array_map(
                        fn (array $row): array => [
                            ...$row,
                            'is_verified' => false,
                            'imported_at' => $now,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ],
                        $rows
                    );
                };

                DB::table($growthTable)->delete();
                DB::table($distanceTable)->delete();

                foreach (array_chunk($prepare($growth), 500) as $batch) {
                    DB::table($growthTable)->insert($batch);
                }

                DB::table($distanceTable)->insert($prepare($distances));
            });
        } catch (\Throwable $e) {
            $this->error('Import dibatalkan. Snapshot lama dipertahankan.');
            return self::FAILURE;
        }

        $this->info('PASS: Snapshot referensi disimpan.');
        $this->warn('Status semua referensi: BELUM TERVERIFIKASI.');

        return self::SUCCESS;
    }
}