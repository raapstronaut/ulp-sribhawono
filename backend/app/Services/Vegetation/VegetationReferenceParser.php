<?php

namespace App\Services\Vegetation;

final class VegetationReferenceParser
{
    /**
     * Memisahkan dua kelompok data dalam REF_VEGETASI.
     *
     * Kolom A-C: jenis pohon, pertumbuhan, status.
     * Kolom D: pemisah.
     * Kolom E-G: batas atas, batas bawah, kategori.
     *
     * Baris pertama adalah header.
     *
     * @param array<int, array<int, mixed>> $sheetRows
     * @return array{
     *     growth: array<int, array<string, mixed>>,
     *     distances: array<int, array<string, mixed>>
     * }
     */
    public function parse(array $sheetRows): array
    {
        $growth = [];
        $distances = [];

        foreach ($sheetRows as $index => $row) {
            if ($index === 0) {
                continue;
            }

            $line = $index + 1;

            $cell = static fn (int $column): string =>
                trim((string) ($row[$column] ?? ''));

            $treeName = $cell(0);
            $growthValue = $cell(1);
            $growthStatus = $cell(2);

            $upperDistance = $cell(4);
            $lowerDistance = $cell(5);
            $distanceCategory = $cell(6);

            if (
                $treeName !== '' ||
                $growthValue !== '' ||
                $growthStatus !== ''
            ) {
                $growth[] = [
                    'tree_name_raw' => $treeName,
                    'growth_cm_per_day_raw' => $growthValue,
                    'status_raw' => $growthStatus,
                    'source_row_number' => $line,
                ];
            }

            if (
                $upperDistance !== '' ||
                $lowerDistance !== '' ||
                $distanceCategory !== ''
            ) {
                $distances[] = [
                    'upper_distance_m_raw' => $upperDistance,
                    'lower_distance_m_raw' => $lowerDistance,
                    'category_raw' => $distanceCategory,
                    'source_row_number' => $line,
                ];
            }
        }

        return [
            'growth' => $growth,
            'distances' => $distances,
        ];
    }
}