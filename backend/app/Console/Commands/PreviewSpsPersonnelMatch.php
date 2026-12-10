<?php

namespace App\Console\Commands;

use App\Services\Personnel\PersonnelMatchingEngine;
use App\Services\Personnel\PersonnelMatchPreview;
use App\Services\Personnel\SpsPersonnelSourceContract;
use Illuminate\Console\Command;

/**
 * Read-only PETUGAS_BOS_RAW matching preview from a local CSV export.
 * No Google call, no staging write, no account/role/assignment change.
 */
final class PreviewSpsPersonnelMatch extends Command
{
    protected $signature = 'personnel:sps-match-preview
        {--csv= : CSV export of PETUGAS_BOS_RAW (header row first)}
        {--map=* : Explicit field=HEADER mapping (identity, name, role, team, posko, status); overrides config, recorded as unverified}
        {--active=* : Source status values meaning active (with --map)}
        {--inactive=* : Source status values meaning inactive (with --map)}
        {--expected-rows= : Reject the snapshot unless it has exactly this many data rows}
        {--limit=20 : Detail rows per status (1-100)}
        {--json}';

    protected $description = 'Read-only SPS BOS personnel (PETUGAS_BOS_RAW) canonical matching preview';

    public function handle(PersonnelMatchPreview $preview): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => PersonnelMatchPreview::MAX_DETAIL_LIMIT]]);
        $expected = $this->option('expected-rows') === null ? null
            : filter_var($this->option('expected-rows'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($limit === false || $expected === false) {
            $this->error('Invalid --limit (1–100) or --expected-rows (>= 1).');

            return self::FAILURE;
        }

        $contract = $this->contract();
        if ($contract === null) {
            return self::FAILURE;
        }
        if ($contract->problems() !== []) {
            $this->error('BLOCKED: kontrak PETUGAS_BOS_RAW belum lengkap. Header sumber belum terverifikasi; tidak ada yang ditebak.');
            foreach ($contract->problems() as $problem) {
                $this->line(' - '.$problem);
            }

            return self::FAILURE;
        }

        $path = (string) $this->option('csv');
        if ($path === '' || ! is_file($path) || ! is_readable($path)) {
            $this->error('File --csv tidak ditemukan atau tidak dapat dibaca.');

            return self::FAILURE;
        }

        $report = $preview->preview($this->readCsv($path), $contract, $expected, $limit);
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return $report['valid_snapshot'] ? self::SUCCESS : self::FAILURE;
        }

        $this->info('PETUGAS_BOS_RAW matching preview (READ-ONLY; tanpa akun, role, akses, atau assignment)');
        $this->line('Kontrak: '.$report['provenance']['contract']['origin'].' | baris data: '.$report['provenance']['data_rows']
            .' | sha256: '.substr($report['provenance']['snapshot_sha256'], 0, 16));
        if (! $report['valid_snapshot']) {
            $this->error('Snapshot ditolak seluruhnya:');
            foreach ($report['errors'] as $error) {
                $this->line(' - '.$error);
            }

            return self::FAILURE;
        }

        $s = $report['summary'];
        $this->table(['Status', 'Jumlah'], array_map(fn ($k, $v) => [$k, $v], array_keys($s['by_status']), $s['by_status']));
        $this->table(['Isu', 'Jumlah'], array_map(fn ($k, $v) => [$k, $v], array_keys($s['by_issue']), $s['by_issue']));
        $this->table(['Metrik', 'Nilai'], [
            ['Identitas dievaluasi', $s['identities_evaluated']],
            ['MATCHED yang punya akun login', $s['matched_with_login_account']],
            ['Personel existing tidak ada di sumber (tidak diubah)', $s['existing_not_in_source']],
            ['Personel existing tanpa kode (tidak dapat dicocokkan stabil)', $s['existing_without_code']],
        ]);
        foreach (PersonnelMatchingEngine::STATUSES as $status) {
            if ($report['samples'][$status] === []) {
                continue;
            }
            $this->info("Contoh {$status} (maks {$limit})");
            $this->table(['Identitas', 'Nama', 'Isu', 'Aksi', 'Baris'], array_map(fn (array $i) => [
                $i['identity'] ?? '-', $i['name'] ?? '-', implode(',', $i['issues']), $i['proposed_action'],
                implode(',', array_filter($i['provenance']['source_row_numbers'], fn ($n) => $n !== null)),
            ], $report['samples'][$status]));
        }

        return self::SUCCESS;
    }

    private function contract(): ?SpsPersonnelSourceContract
    {
        $maps = (array) $this->option('map');
        if ($maps === []) {
            return SpsPersonnelSourceContract::fromConfig();
        }
        $columns = [];
        foreach ($maps as $map) {
            [$field, $header] = array_pad(explode('=', (string) $map, 2), 2, null);
            $field = trim((string) $field);
            if (! in_array($field, SpsPersonnelSourceContract::FIELDS, true) || trim((string) $header) === '' || isset($columns[$field])) {
                $this->error("Mapping tidak valid: '{$map}'. Format field=HEADER, field: ".implode(', ', SpsPersonnelSourceContract::FIELDS).'.');

                return null;
            }
            $columns[$field] = $header;
        }

        return new SpsPersonnelSourceContract($columns, (array) $this->option('active'), (array) $this->option('inactive'), null, true);
    }

    /** @return array<int, array<int, string|null>> */
    private function readCsv(string $path): array
    {
        $grid = [];
        $handle = fopen($path, 'rb');
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $grid[] = $row;
        }
        fclose($handle);
        if (isset($grid[0][0]) && is_string($grid[0][0])) {
            $grid[0][0] = preg_replace('/^\xEF\xBB\xBF/', '', $grid[0][0]); // UTF-8 BOM
        }

        return $grid;
    }
}
