<?php

namespace App\Services\Personnel;

/**
 * Parses a PETUGAS_BOS_RAW value grid (header row first) into canonical raw
 * records using an explicit contract. Values stay raw strings (leading zeros
 * kept). The whole snapshot is rejected when headers or row count do not
 * validate, so a partial or shifted sheet can never be matched.
 */
final class SpsPersonnelRowParser
{
    /**
     * @param  array<int, array<int, mixed>>  $grid
     * @return array{valid: bool, errors: array<int, string>, records: array<int, array<string, mixed>>, data_rows: int}
     */
    public function parse(array $grid, SpsPersonnelSourceContract $contract, ?int $expectedRows = null): array
    {
        $errors = $contract->problems();
        $grid = array_values($grid);
        $header = array_map(fn ($h) => self::headerKey($h), (array) ($grid[0] ?? []));
        if ($header === [] || array_filter($header) === []) {
            $errors[] = 'Baris header PETUGAS_BOS_RAW kosong atau tidak ditemukan.';
        }
        $positions = [];
        foreach ($header as $index => $key) {
            if ($key !== '') {
                $positions[$key][] = $index;
            }
        }
        $map = [];
        foreach ($contract->columns() as $field => $headerText) {
            $hits = $positions[self::headerKey($headerText)] ?? [];
            if (count($hits) !== 1) {
                $errors[] = count($hits) === 0
                    ? "Header '{$headerText}' untuk field '{$field}' tidak ditemukan."
                    : "Header '{$headerText}' muncul lebih dari sekali.";

                continue;
            }
            $map[$field] = $hits[0];
        }

        $records = [];
        foreach (array_slice($grid, 1) as $offset => $row) {
            $row = array_values((array) $row);
            $values = [];
            foreach ($map as $field => $index) {
                $value = $row[$index] ?? null;
                $values[$field] = is_scalar($value) && ! is_bool($value) ? (string) $value : null;
            }
            if (array_filter($values, fn ($v) => $v !== null && trim($v) !== '') === []) {
                continue; // fully blank line
            }
            $records[] = $values + array_fill_keys(SpsPersonnelSourceContract::FIELDS, null) + [
                'source_row_number' => $offset + 2,
            ];
        }

        if ($errors === [] && $records === []) {
            $errors[] = 'Snapshot PETUGAS_BOS_RAW tidak berisi data; snapshot kosong tidak diterima.';
        }
        if ($expectedRows !== null && count($records) !== $expectedRows) {
            $errors[] = 'Jumlah baris data '.count($records)." tidak sama dengan jumlah yang diharapkan {$expectedRows}.";
        }

        return [
            'valid' => $errors === [],
            'errors' => $errors,
            'records' => $errors === [] ? $records : [],
            'data_rows' => count($records),
        ];
    }

    private static function headerKey(mixed $value): string
    {
        return is_string($value) ? mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', $value))) : '';
    }
}
