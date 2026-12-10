<?php

namespace App\Services\Vegetation;

final class VegetationReferenceValidator
{
    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, string>
     */
    public function validateGrowth(array $rows): array
    {
        $errors = [];
        $activeNames = [];

        foreach ($rows as $index => $row) {
            $line = $row['source_row_number'] ?? ($index + 2);
            $name = mb_strtoupper(trim((string) ($row['tree_name_raw'] ?? '')));
            $growth = trim((string) ($row['growth_cm_per_day_raw'] ?? ''));
            $status = mb_strtoupper(trim((string) ($row['status_raw'] ?? '')));

            if ($name === '') {
                $errors[] = "Baris {$line}: nama pohon kosong.";
            }

            if ($growth === '' || !is_numeric($growth) || !is_finite((float) $growth) || (float) $growth < 0) {
                $errors[] = "Baris {$line}: pertumbuhan tidak valid.";
            }

            if (!in_array($status, ['ACTIVE', 'INACTIVE'], true)) {
                $errors[] = "Baris {$line}: status tidak dikenal.";
            }

            if ($name !== '' && $status === 'ACTIVE') {
                if (isset($activeNames[$name])) {
                    $errors[] = "Baris {$line}: duplikat jenis pohon aktif {$name}.";
                }

                $activeNames[$name] = true;
            }
        }

        return $errors;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, string>
     */
    public function validateDistances(array $rows): array
    {
        $errors = [];
        $ranges = [];
        $categories = [];

        foreach ($rows as $index => $row) {
            $line = $row['source_row_number'] ?? ($index + 2);
            $upperRaw = trim((string) ($row['upper_distance_m_raw'] ?? ''));
            $lowerRaw = trim((string) ($row['lower_distance_m_raw'] ?? ''));
            $category = mb_strtoupper(trim((string) ($row['category_raw'] ?? '')));

            if (!in_array($category, ['BAIK', 'CUKUP', 'KURANG', 'BURUK'], true)) {
                $errors[] = "Baris {$line}: kategori jarak tidak dikenal.";
                continue;
            }

            if (isset($categories[$category])) {
                $errors[] = "Baris {$line}: kategori {$category} duplikat.";
            }

            $categories[$category] = true;

            if (!is_numeric($upperRaw) || !is_numeric($lowerRaw)) {
                $errors[] = "Baris {$line}: batas jarak bukan angka.";
                continue;
            }

            $upper = (float) $upperRaw;
            $lower = (float) $lowerRaw;

            if (!is_finite($lower) || !is_finite($upper) || $lower < 0 || $upper < $lower) {
                $errors[] = "Baris {$line}: rentang jarak tidak valid.";
                continue;
            }

            foreach ($ranges as $existing) {
                if ($lower <= $existing['upper'] && $upper >= $existing['lower']) {
                    $errors[] = "Baris {$line}: rentang {$category} bertabrakan dengan {$existing['category']}.";
                }
            }

            $ranges[] = [
                'lower' => $lower,
                'upper' => $upper,
                'category' => $category,
            ];
        }

        return $errors;
    }
}