<?php

namespace App\Console\Commands;

use App\Services\GoogleSheetValues;
use App\Services\Vegetation\VegetationReferenceParser;
use App\Services\Vegetation\VegetationReferenceValidator;
use Illuminate\Console\Command;

final class PreviewVegetationReferences extends Command
{
    protected $signature = 'vegetation:references-preview';

    protected $description =
        'Validasi read-only REF_VEGETASI dari SPS tanpa mengubah database';

    public function handle(
        GoogleSheetValues $sheets,
        VegetationReferenceParser $parser,
        VegetationReferenceValidator $validator
    ): int {
        $credentials = config('services.google_sheets.credentials_path');
        $spreadsheetId = config('services.google_sheets.spreadsheet_id');

        if (
            ! is_string($credentials) ||
            ! is_file($credentials) ||
            ! is_string($spreadsheetId) ||
            trim($spreadsheetId) === ''
        ) {
            $this->error('Konfigurasi Google Sheets belum lengkap.');

            return self::FAILURE;
        }

        try {
            $rows = $sheets->get(
                $credentials,
                $spreadsheetId,
                'REF_VEGETASI!A:G'
            );
        } catch (\Throwable $e) {
            $this->error('Gagal membaca REF_VEGETASI.');

            return self::FAILURE;
        }

        if (count($rows) < 2) {
            $this->error('REF_VEGETASI kosong atau tidak lengkap.');

            return self::FAILURE;
        }

        $expected = [
            0 => 'Jenis Pohon',
            1 => 'Pertumbuhan Pohon (cm/hari)',
            2 => 'Status',
            4 => 'Batas Aman Jarak pohon',
            5 => 'Batas bahaya jarak pohon',
            6 => 'Status',
        ];

        foreach ($expected as $column => $header) {
            if (trim((string) ($rows[0][$column] ?? '')) !== $header) {
                $this->error(
                    "Header REF_VEGETASI tidak sesuai pada kolom "
                    . ($column + 1)
                );

                return self::FAILURE;
            }
        }

        foreach ($rows as $index => $row) {
            if (count($row) > 7) {
                $this->error(
                    'Baris '.($index + 1).' melebihi tujuh kolom.'
                );

                return self::FAILURE;
            }
        }

        $result = $parser->parse($rows);

        $errors = [
            ...$validator->validateGrowth($result['growth']),
            ...$validator->validateDistances($result['distances']),
        ];

        $this->info('=== REF_VEGETASI READ-ONLY ===');
        $this->line(
            'Referensi pertumbuhan: '.count($result['growth'])
        );
        $this->line(
            'Referensi jarak: '.count($result['distances'])
        );

        if ($result['growth'] === [] || count($result['distances']) !== 4) {
            $errors[] = 'Jumlah kelompok referensi tidak lengkap.';
        }

        if ($errors !== []) {
            foreach (array_slice($errors, 0, 30) as $error) {
                $this->warn($error);
            }

            $this->error(
                'Validasi gagal: '.count($errors).' masalah.'
            );

            return self::FAILURE;
        }

        $this->info('PASS: Struktur dan nilai referensi valid.');
        $this->info('Tidak ada penulisan database.');

        return self::SUCCESS;
    }
}