<?php

namespace App\Services\Ml\Dataset;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Menyusun baris dataset Section × minggu untuk target "terjadi gangguan BINATANG".
 * Murni (tanpa database) sehingga aturan cut-off dapat diuji langsung.
 *
 * Definisi cut-off per baris (as_of_date = Senin awal minggu, tanggal WIB):
 * - FITUR hanya dari kejadian dengan tanggal < as_of_date (ketat). Kejadian pada as_of_date
 *   sudah termasuk jendela label, tidak pernah fitur.
 * - LABEL = 1 bila ada gangguan BINATANG pada [as_of_date, as_of_date + horizon).
 * - Label hanya diisi bila seluruh jendela label berada pada periode yang labelnya MATANG
 *   (porsi gangguan tanpa penyebab per bulan ≤ ambang, bulan memiliki kejadian, berurutan dari
 *   awal histori). Selain itu label = null dengan status IMMATURE. Tidak pernah ditebak 0.
 * - Jendela label tanpa BINATANG tetapi berisi gangguan tanpa penyebab → null, AMBIGUOUS.
 * - Jendela label tanpa BINATANG terpetakan tetapi ada kejadian BINATANG/tanpa penyebab yang
 *   Section-nya TIDAK terpetakan pada penyulang yang sama → null, AMBIGUOUS_UNRESOLVED: kejadian
 *   itu bisa saja terjadi di Section ini, sehingga 0 tidak dapat dibuktikan.
 *
 * BATAS (temuan review A): "tanggal < as_of_date" hanya memisahkan berdasarkan TANGGAL KEJADIAN.
 * Sumber tidak mencatat kapan penyebab dan Section kejadian diketahui, sehingga fitur dapat
 * memakai informasi yang secara operasional belum tersedia pada as_of_date. Karena itu dataset
 * berjenis RETROSPECTIVE_RESEARCH (point_in_time_valid = false), bukan dataset operasional.
 */
final class SectionWeekDatasetBuilder
{
    public const CAUSE_BINATANG = 'BINATANG';

    public const CAUSE_OTHER = 'OTHER';

    public const CAUSE_UNLABELED = 'UNLABELED';

    public const LABEL_MATURE = 'MATURE';

    public const LABEL_IMMATURE = 'IMMATURE';

    public const LABEL_AMBIGUOUS = 'AMBIGUOUS';

    public const LABEL_AMBIGUOUS_UNRESOLVED = 'AMBIGUOUS_UNRESOLVED';

    /**
     * @param  array<int, array{event_id: string, date: string, cause: string, section_id: ?string, penyulang?: ?string}>  $events  Kejadian yang lolos filter sumber.
     * @param  array<int, array{section_id: string, section_key: string, penyulang: string}>  $sections
     * @param  string  $dataThrough  Tanggal terakhir yang tercakup snapshot sumber (Y-m-d).
     * @return array{rows: array<int, array<string, mixed>>, label_maturity: array<string, mixed>, summary: array<string, mixed>}
     */
    public function build(array $events, array $sections, string $dataThrough, DatasetParameters $params): array
    {
        foreach ($events as $event) {
            if (! in_array($event['cause'], [self::CAUSE_BINATANG, self::CAUSE_OTHER, self::CAUSE_UNLABELED], true)) {
                throw new InvalidArgumentException("Kelas penyebab tidak dikenal: {$event['cause']}");
            }
        }
        if ($events === []) {
            return ['rows' => [], 'label_maturity' => ['months' => [], 'mature_through' => null], 'summary' => ['rows' => 0]];
        }

        $through = CarbonImmutable::parse($dataThrough)->startOfDay();
        $historyStart = CarbonImmutable::parse(min(array_column($events, 'date')))->startOfDay();
        $maturity = $this->labelMaturity($events, $historyStart, $through, $params->maxUnlabeledShare);
        $matureThrough = $maturity['mature_through'] !== null ? CarbonImmutable::parse($maturity['mature_through']) : null;

        // Indeks kejadian per section, urut tanggal (kejadian tanpa section tidak dapat dipakai di grain ini).
        $bySection = [];
        foreach ($events as $event) {
            if ($event['section_id'] !== null) {
                $bySection[$event['section_id']][] = $event;
            }
        }
        foreach ($bySection as &$list) {
            usort($list, fn (array $a, array $b) => [$a['date'], $a['event_id']] <=> [$b['date'], $b['event_id']]);
        }
        unset($list);

        // Kejadian yang mungkin BINATANG tetapi Section-nya tidak terpetakan, per penyulang kanonik.
        // Tidak dipakai sebagai fitur; hanya mencegah label 0 yang tidak dapat dibuktikan.
        $sectionPenyulangs = array_flip(array_column($sections, 'penyulang'));
        $unresolvedByPenyulang = [];
        $unattributable = 0;
        foreach ($events as $event) {
            if ($event['section_id'] !== null || $event['cause'] === self::CAUSE_OTHER) {
                continue;
            }
            $penyulang = (string) ($event['penyulang'] ?? '');
            if ($penyulang !== '' && isset($sectionPenyulangs[$penyulang])) {
                $unresolvedByPenyulang[$penyulang][] = $event['date'];
            } elseif ($event['cause'] === self::CAUSE_BINATANG) {
                $unattributable++;
            }
        }
        ksort($unresolvedByPenyulang);

        usort($sections, fn (array $a, array $b) => $a['section_id'] <=> $b['section_id']);

        $firstAsOf = $historyStart->isMonday() ? $historyStart : $historyStart->next(CarbonImmutable::MONDAY);
        $rows = [];
        foreach ($sections as $section) {
            $list = $bySection[$section['section_id']] ?? [];
            for ($asOf = $firstAsOf; $asOf->lte($through); $asOf = $asOf->addDays(7)) {
                $rows[] = $this->row($section, $list, $unresolvedByPenyulang[$section['penyulang']] ?? [], $asOf, $historyStart, $matureThrough, $params);
            }
        }

        $mature = array_filter($rows, fn (array $r) => $r['label_status'] === self::LABEL_MATURE);
        $positives = count(array_filter($mature, fn (array $r) => $r['label'] === 1));
        $statusCounts = array_count_values(array_column($rows, 'label_status'));
        ksort($statusCounts);

        return [
            'rows' => $rows,
            'label_maturity' => $maturity,
            'summary' => [
                'rows' => count($rows),
                'sections' => count($sections),
                'first_as_of' => $firstAsOf->toDateString(),
                'last_as_of' => $rows === [] ? null : max(array_column($rows, 'as_of_date')),
                'history_start' => $historyStart->toDateString(),
                'data_through' => $through->toDateString(),
                'label_status_counts' => $statusCounts,
                'mature_rows' => count($mature),
                'mature_positive_rows' => $positives,
                'mature_positive_rate' => count($mature) > 0 ? round($positives / count($mature), 4) : null,
                'mature_rows_with_complete_features' => count(array_filter($mature, fn (array $r) => $r['feature_window_complete'])),
                'sections_with_mature_positive' => count(array_unique(array_column(array_filter($mature, fn (array $r) => $r['label'] === 1), 'section_id'))),
                'unresolved_binatang_or_unlabeled_events_by_penyulang' => array_map('count', $unresolvedByPenyulang),
                'unresolved_binatang_events_unattributable' => $unattributable,
            ],
        ];
    }

    /**
     * @param  array{section_id: string, section_key: string, penyulang: string}  $section
     * @param  array<int, array{event_id: string, date: string, cause: string, section_id: ?string}>  $events  Kejadian section ini, urut tanggal.
     * @param  array<int, string>  $unresolvedDates  Tanggal kejadian BINATANG/tanpa penyebab tak terpetakan pada penyulang Section ini.
     * @return array<string, mixed>
     */
    private function row(array $section, array $events, array $unresolvedDates, CarbonImmutable $asOf, CarbonImmutable $historyStart, ?CarbonImmutable $matureThrough, DatasetParameters $params): array
    {
        $asOfDate = $asOf->toDateString();
        $windows = $params->featureWindows;
        sort($windows);

        $row = [
            'section_id' => $section['section_id'],
            'section_key' => $section['section_key'],
            'penyulang' => $section['penyulang'],
            'as_of_date' => $asOfDate,
            'iso_week' => $asOf->format('o-\WW'),
            'month' => (int) $asOf->format('n'),
            'feature_window_complete' => $asOf->subDays($params->longestFeatureWindow())->gte($historyStart),
        ];

        foreach ($windows as $days) {
            $from = $asOf->subDays($days)->toDateString();
            $row["binatang_{$days}d"] = self::countBetween($events, $from, $asOfDate, [self::CAUSE_BINATANG]);
            $row["all_causes_{$days}d"] = self::countBetween($events, $from, $asOfDate, [self::CAUSE_BINATANG, self::CAUSE_OTHER, self::CAUSE_UNLABELED]);
        }

        $lastBinatang = null;
        foreach ($events as $event) {
            if ($event['date'] >= $asOfDate) {
                break;
            }
            if ($event['cause'] === self::CAUSE_BINATANG) {
                $lastBinatang = $event['date'];
            }
        }
        $row['days_since_last_binatang'] = $lastBinatang === null ? null : (int) CarbonImmutable::parse($lastBinatang)->diffInDays($asOf);

        $labelEnd = $asOf->addDays($params->horizonDays); // eksklusif
        $lastLabelDay = $labelEnd->subDay();
        $inWindow = array_filter($events, fn (array $e) => $e['date'] >= $asOfDate && $e['date'] < $labelEnd->toDateString());
        $binatang = count(array_filter($inWindow, fn (array $e) => $e['cause'] === self::CAUSE_BINATANG));
        $unlabeled = count(array_filter($inWindow, fn (array $e) => $e['cause'] === self::CAUSE_UNLABELED));
        $unresolved = count(array_filter($unresolvedDates, fn (string $d) => $d >= $asOfDate && $d < $labelEnd->toDateString()));

        if ($matureThrough === null || $lastLabelDay->gt($matureThrough)) {
            $row += ['label' => null, 'label_event_count' => null, 'label_status' => self::LABEL_IMMATURE];
        } elseif ($binatang > 0) {
            $row += ['label' => 1, 'label_event_count' => $binatang, 'label_status' => self::LABEL_MATURE];
        } elseif ($unlabeled > 0) {
            $row += ['label' => null, 'label_event_count' => null, 'label_status' => self::LABEL_AMBIGUOUS];
        } elseif ($unresolved > 0) {
            $row += ['label' => null, 'label_event_count' => null, 'label_status' => self::LABEL_AMBIGUOUS_UNRESOLVED];
        } else {
            $row += ['label' => 0, 'label_event_count' => 0, 'label_status' => self::LABEL_MATURE];
        }

        return $row;
    }

    /**
     * Jumlah kejadian dengan from ≤ tanggal < to (to eksklusif = cut-off fitur).
     *
     * @param  array<int, array{date: string, cause: string}>  $events
     * @param  array<int, string>  $causes
     */
    public static function countBetween(array $events, string $from, string $to, array $causes): int
    {
        $n = 0;
        foreach ($events as $event) {
            if ($event['date'] >= $from && $event['date'] < $to && in_array($event['cause'], $causes, true)) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * Kematangan label per bulan kalender. Matang = bulan sudah berakhir pada data_through, memiliki
     * minimal satu kejadian, dan porsi tanpa penyebab ≤ ambang; berurutan dari bulan pertama (bulan
     * setelah bulan tidak matang pertama ikut tidak matang).
     *
     * Bulan TANPA kejadian tidak dianggap matang: sumber tidak membuktikan cakupan pencatatan
     * (last_synced_at hanya waktu sinkronisasi), sehingga "tidak ada kejadian" tidak dapat
     * dibedakan dari "tidak tercatat". Statusnya COVERAGE_UNKNOWN.
     *
     * @param  array<int, array{date: string, cause: string}>  $events
     * @return array{months: array<string, array{events: int, unlabeled: int, unlabeled_share: ?float, status: string, mature: bool}>, mature_through: ?string, max_unlabeled_share: float}
     */
    private function labelMaturity(array $events, CarbonImmutable $historyStart, CarbonImmutable $through, float $maxShare): array
    {
        $months = [];
        for ($m = $historyStart->startOfMonth(); $m->lte($through); $m = $m->addMonth()) {
            $months[$m->format('Y-m')] = ['events' => 0, 'unlabeled' => 0];
        }
        foreach ($events as $event) {
            $key = substr($event['date'], 0, 7);
            if (isset($months[$key])) {
                $months[$key]['events']++;
                $months[$key]['unlabeled'] += $event['cause'] === self::CAUSE_UNLABELED ? 1 : 0;
            }
        }

        $matureThrough = null;
        $stillMature = true;
        foreach ($months as $key => &$month) {
            $end = CarbonImmutable::parse($key.'-01')->endOfMonth()->startOfDay();
            $month['unlabeled_share'] = $month['events'] > 0 ? round($month['unlabeled'] / $month['events'], 4) : null;
            $month['status'] = match (true) {
                ! $end->lte($through) => 'NOT_ENDED',
                $month['events'] === 0 => 'COVERAGE_UNKNOWN',
                $month['unlabeled_share'] > $maxShare => 'UNLABELED_ABOVE_THRESHOLD',
                default => 'OK',
            };
            $stillMature = $stillMature && $month['status'] === 'OK';
            $month['mature'] = $stillMature;
            if ($stillMature) {
                $matureThrough = $end->toDateString();
            }
        }
        unset($month);

        return ['months' => $months, 'mature_through' => $matureThrough, 'max_unlabeled_share' => $maxShare];
    }
}
