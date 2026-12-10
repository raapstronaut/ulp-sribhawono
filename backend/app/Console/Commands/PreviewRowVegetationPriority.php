<?php

namespace App\Console\Commands;

use App\Services\Vegetation\RowVegetationRiskPreview;
use Illuminate\Console\Command;

/** Read-only: never writes WO, never runs the ROW generator or scheduler. */
final class PreviewRowVegetationPriority extends Command
{
    protected $signature = 'vegetation:row-priority-preview {--days=30} {--limit=20} {--json}';

    protected $description = 'Read-only ROW vegetation (SPS ID POHON) risk & advisory priority preview';

    public function handle(RowVegetationRiskPreview $preview): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 365]]);
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => RowVegetationRiskPreview::MAX_DETAIL_LIMIT]]);
        if ($days === false || $limit === false) {
            $this->error('Invalid --days (0–365) or --limit (1–'.RowVegetationRiskPreview::MAX_DETAIL_LIMIT.').');

            return self::FAILURE;
        }

        $report = $preview->preview($days, $limit);
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $s = $report['summary'];
        $this->info('ROW vegetation advisory preview (READ-ONLY, generator tidak terpengaruh)');
        $this->table(['Metrik', 'Nilai'], [
            ['Baris sumber dipindai', $s['rows_scanned']],
            ['Baris ditolak (ID POHON)', $s['rejected_rows']],
            ['Kandidat (ID POHON unik)', $s['candidates']],
            ['Identitas/lokasi valid', $s['valid_candidates']],
            ['Data lengkap', $s['data_complete']],
            ['ASSESSED', $s['by_status'][RowVegetationRiskPreview::STATUS_ASSESSED]],
            ['UNKNOWN', $s['by_status'][RowVegetationRiskPreview::STATUS_UNKNOWN]],
            ['NEEDS_REVIEW', $s['by_status'][RowVegetationRiskPreview::STATUS_NEEDS_REVIEW]],
            ['Perlu review (termasuk BURUK)', $s['requires_review']],
            ['Konflik WO ROW aktif', $s['active_row_conflicts']],
            ['Dapat diranking (lane ROW saja)', $s['rankable']],
        ]);
        $this->table(['Kategori jarak kabel', 'Jumlah'], $this->pairs($s['by_cable_category']));
        $this->table(['Priority hint', 'Jumlah'], $this->pairs($s['by_priority_hint']));
        $this->table(['Isu kualitas data', 'Jumlah'], $this->pairs($s['by_issue'] + $s['rejected_by_reason']));
        $this->table(['Tindak lanjut utama', 'Jumlah'], $this->pairs($s['by_follow_up']));
        $this->table(['Alasan tidak diranking', 'Jumlah'], $this->pairs($s['by_ranking_block']));

        $semantics = $report['provenance']['semantics']['cable_distance'];
        $this->line(sprintf(
            'Provenance: %s | jarak kabel=%s (%s) | referensi pertumbuhan %d (verified %d) | jarak %d (verified %d)',
            $report['provenance']['source_table'],
            $semantics['column'] ?? '-', $semantics['status'],
            $report['provenance']['growth_references'], $report['provenance']['growth_references_verified'],
            $report['provenance']['distance_references'], $report['provenance']['distance_references_verified'],
        ));
        $this->line('Kebijakan tautan INSPEKSI: '.$report['inspection_link_policy']['rule'].' (tanpa GPS/label/deskripsi).');

        $ranked = array_map(fn (array $i) => [
            $i['lane_rank'], $i['id_pohon'], $i['penyulang']['kode'] ?? '-', $i['actual_condition']['cable_category'],
            $i['actual_condition']['cable_distance_m'], $i['hypothetical_projection']['hypothetical_cable_category'] ?? '-',
            $i['priority_hint']['value'], $i['provenance']['representative_row_number'],
        ], $report['ranking']['items']);
        $this->info('Ranking advisory lane '.$report['ranking']['lane'].' (maks '.$limit.')');
        $this->table(['#', 'ID POHON', 'Penyulang', 'Kategori', 'Jarak (m)', 'Hipotetis', 'Hint', 'Baris'], $ranked);

        $this->info('Tertahan WO ROW aktif (maks '.$limit.')');
        $this->table(['ID POHON', 'Status', 'Konflik', 'Tindak lanjut'], array_map(fn (array $i) => [
            $i['id_pohon'], $i['status'], $i['operational_guard']['active_row_conflict'], $i['follow_up']['primary'],
        ], $report['active_conflict_sample']));

        $samples = array_map(fn (array $i) => [
            $i['id_pohon'], $i['status'], $i['follow_up']['primary'],
            implode(',', array_merge($i['data_quality']['review_issues'], $i['data_quality']['incomplete_issues'])),
            implode(',', array_filter($i['provenance']['source_row_numbers'], fn ($n) => $n !== null)),
        ], array_merge($report['needs_review_sample'], $report['unknown_sample']));
        $this->info('Contoh NEEDS_REVIEW/UNKNOWN (maks '.$limit.' per status)');
        $this->table(['ID POHON', 'Status', 'Tindak lanjut', 'Alasan', 'Baris sumber'], $samples);

        return self::SUCCESS;
    }

    /** @param array<string, int> $counts */
    private function pairs(array $counts): array
    {
        return array_map(fn ($k, $v) => [$k, $v], array_keys($counts), $counts);
    }
}
