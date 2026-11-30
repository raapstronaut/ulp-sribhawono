<?php

namespace App\Services\Topology;

use App\Support\PoskoIdentity;

final class MasterPoskoSnapshot
{
    /**
     * @param  iterable<int, array<string, mixed>|object>  $rows
     * @return array{valid: bool, errors: list<string>, rows: array<string, array{external_code: string, external_name: string, status_raw: ?string, source_row_number: ?int}>}
     */
    public function validate(iterable $rows): array
    {
        $accepted = [];
        $names = [];
        $errors = [];

        foreach ($rows as $offset => $row) {
            $value = fn (string $key) => is_array($row) ? ($row[$key] ?? null) : ($row->{$key} ?? null);
            $code = PoskoIdentity::normalize((string) $value('posko_id_raw'));
            $name = PoskoIdentity::normalize((string) $value('posko_raw'));
            $sourceRow = $value('source_row_number');
            $label = 'baris '.($sourceRow ?? ($offset + 2));

            if ($code === '' || $name === '') {
                $errors[] = "{$label}: POSKO_ID dan POSKO wajib terisi.";

                continue;
            }
            if (isset($accepted[$code])) {
                $errors[] = "{$label}: POSKO_ID {$code} duplikat.";

                continue;
            }
            if (isset($names[$name])) {
                $errors[] = "{$label}: nama POSKO {$name} duplikat.";

                continue;
            }
            $definition = PoskoIdentity::DEFINITIONS[$code] ?? null;
            if ($definition === null) {
                $errors[] = "{$label}: POSKO_ID {$code} tidak disetujui.";

                continue;
            }
            if ($name !== $definition['sps_name']) {
                $errors[] = "{$label}: pasangan {$code}/{$name} tidak sesuai; diharapkan {$code}/{$definition['sps_name']}.";

                continue;
            }

            $status = $value('status_raw');
            $accepted[$code] = [
                'external_code' => $code,
                'external_name' => $name,
                'status_raw' => $status === null ? null : trim((string) $status),
                'source_row_number' => $sourceRow === null ? null : (int) $sourceRow,
            ];
            $names[$name] = true;
        }

        $missing = array_values(array_diff(array_keys(PoskoIdentity::DEFINITIONS), array_keys($accepted)));
        if ($missing !== []) {
            $errors[] = 'Snapshot harus tepat enam Posko; kode yang hilang: '.implode(', ', $missing).'.';
        }
        if (count($accepted) !== count(PoskoIdentity::DEFINITIONS)) {
            $errors[] = 'Snapshot MASTER_POSKO tidak lengkap atau rusak (diterima '.count($accepted).' dari 6 baris).';
        }

        ksort($accepted);

        return ['valid' => $errors === [], 'errors' => array_values(array_unique($errors)), 'rows' => $accepted];
    }
}
