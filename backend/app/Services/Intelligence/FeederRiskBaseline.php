<?php

namespace App\Services\Intelligence;

use App\Models\Penyulang;
use App\Services\Incident\IncidentReader;
use App\Services\Ml\Dataset\DatasetParameters;
use App\Support\PenyulangName;
use Carbon\CarbonImmutable;

/**
 * WP-08 D2 — baseline statistik transparan kemungkinan gangguan per penyulang.
 *
 * Yang dihitung (semuanya dari kejadian tervalidasi IncidentReader::validatedEvents, tanpa hitung ganda):
 * 1. Frekuensi historis: jumlah kejadian per penyulang dalam jendela pengamatan sebelum `as_of`.
 * 2. Indeks risiko relatif = (n + 1) / (rata-rata n antar-penyulang + 1). 1,0 = rata-rata ULP.
 *    Ini PERINGKAT RELATIF, bukan probabilitas. Tidak pernah ditampilkan sebagai persen.
 * 3. Rata-rata historis per horizon (DatasetParameters::horizonDays, default 30 hari) = laju bulanan
 *    × horizon. Ini ekspektasi bila laju lalu berlanjut, bukan ramalan terkalibrasi.
 * 4. Probabilitas terkalibrasi: TIDAK TERSEDIA. Belum ada kalibrasi dan acceptance criteria yang
 *    disahkan (MlValidationGate: acceptance_checklist UNDEFINED, operational_approved false).
 *
 * Uji mundur retrospektif (pembagian menurut tanggal kejadian): peringkat dihitung hanya dari
 * kejadian bertanggal sebelum cutoff C = as_of − 90 hari, lalu dibandingkan dengan kejadian pada
 * [C, as_of]. Data dibaca dari kondisi database SAAT INI (termasuk penyebab, koreksi, dan backfill
 * yang tercatat sesudah C), jadi ini BUKAN evaluasi point-in-time dan tidak diklaim bebas kebocoran;
 * yang dijamin hanya tidak ada kejadian bertanggal ≥ C di data peringkat.
 */
final class FeederRiskBaseline
{
    public const VERSION = 'wp08.feeder_risk_baseline.v1';

    public const OBSERVATION_DAYS = 365;

    public const RECENT_DAYS = 90;

    public const BACKTEST_EVAL_DAYS = 90;

    /** Minimal kejadian pada periode evaluasi agar uji mundur dilaporkan; usulan development. */
    public const MIN_BACKTEST_EVENTS = 30;

    public const ABOVE_AVERAGE = 1.25;

    public const BELOW_AVERAGE = 0.8;

    public function __construct(private readonly IncidentReader $incidents) {}

    /**
     * @return array<string, mixed>
     */
    public function evaluate(CarbonImmutable $asOf, ?string $penyulangId = null): array
    {
        $asOf = $asOf->startOfDay();
        $horizon = (new DatasetParameters)->horizonDays;
        $from = $asOf->subDays(self::OBSERVATION_DAYS - 1);
        $events = $this->incidents->validatedEvents($from->toDateString(), $asOf->toDateString());
        $first = collect($events)->min('date');
        // Jendela efektif: tidak menganggap bulan sebelum data pertama sebagai bulan tanpa gangguan.
        $effectiveDays = $first === null ? 0 : (int) CarbonImmutable::parse($first)->diffInDays($asOf) + 1;
        $months = max(1.0, $effectiveDays / 30.4375);

        $feeders = $this->feeders();
        $rows = [];
        foreach ($feeders as $key => $model) {
            $rows[$key] = ['key' => $key, 'penyulang_id' => $model?->getKey(), 'name' => $model?->nama_penyulang ?? $key, 'events' => 0, 'recent' => 0, 'cause_unknown' => 0, 'by_source' => ['LEGACY_SPS' => 0, 'INTERNAL_VALIDATED' => 0], 'causes' => []];
        }
        $recentFrom = $asOf->subDays(self::RECENT_DAYS - 1)->toDateString();
        foreach ($events as $event) {
            $key = $event['penyulang'] !== '' ? $event['penyulang'] : '(tanpa penyulang)';
            $rows[$key] ??= ['key' => $key, 'penyulang_id' => null, 'name' => $key, 'events' => 0, 'recent' => 0, 'cause_unknown' => 0, 'by_source' => ['LEGACY_SPS' => 0, 'INTERNAL_VALIDATED' => 0], 'causes' => []];
            $rows[$key]['events']++;
            $rows[$key]['by_source'][$event['source']]++;
            $rows[$key]['recent'] += $event['date'] >= $recentFrom ? 1 : 0;
            if ($event['cause'] === null) {
                $rows[$key]['cause_unknown']++;
            } else {
                $rows[$key]['causes'][$event['cause']] = ($rows[$key]['causes'][$event['cause']] ?? 0) + 1;
            }
        }

        $mean = $rows === [] ? 0.0 : array_sum(array_column($rows, 'events')) / count($rows);
        foreach ($rows as &$row) {
            arsort($row['causes']);
            $row['top_causes'] = array_slice($row['causes'], 0, 3, true);
            unset($row['causes']);
            $row['monthly_rate'] = round($row['events'] / $months, 2);
            $row['per_horizon'] = round($row['events'] / $months * ($horizon / 30.4375), 2);
            $row['relative_index'] = round(($row['events'] + 1) / ($mean + 1), 2);
            $row['band'] = match (true) {
                $row['relative_index'] >= self::ABOVE_AVERAGE => 'DI_ATAS_RATA_RATA',
                $row['relative_index'] <= self::BELOW_AVERAGE => 'DI_BAWAH_RATA_RATA',
                default => 'SEKITAR_RATA_RATA',
            };
            $row['factors'] = $this->factors($row, $mean);
        }
        unset($row);
        $rows = array_values($rows);
        usort($rows, fn ($a, $b) => ($b['relative_index'] <=> $a['relative_index']) ?: strcmp($a['key'], $b['key']));
        foreach ($rows as $i => &$row) {
            $row['rank'] = $i + 1;
        }
        unset($row);
        if ($penyulangId !== null) {
            $rows = array_values(array_filter($rows, fn ($r) => $r['penyulang_id'] === $penyulangId));
        }

        return [
            'version' => self::VERSION,
            'status' => 'PREVIEW',
            'as_of' => $asOf->toDateString(),
            'observation' => ['from' => $from->toDateString(), 'to' => $asOf->toDateString(), 'effective_days' => $effectiveDays, 'first_event' => $first, 'events' => count($events)],
            'horizon_days' => $horizon,
            'mean_events' => round($mean, 2),
            'rows' => $rows,
            'probability' => [
                'status' => 'TIDAK_TERSEDIA',
                'reason' => 'Belum ada kalibrasi probabilitas yang disahkan; acceptance criteria ML-0 belum ditetapkan dan gerbang validasi ML belum operasional. Angka yang ditampilkan adalah frekuensi dan indeks relatif.',
            ],
            'backtest' => $this->backtest($asOf),
        ];
    }

    /**
     * Uji mundur deskriptif. Peringkat dari data sebelum cutoff; kejadian sesudah cutoff hanya
     * dipakai sebagai pembanding. Spearman dihitung pada penyulang yang sama di kedua periode.
     *
     * @return array<string, mixed>
     */
    public function backtest(CarbonImmutable $asOf): array
    {
        $cutoff = $asOf->subDays(self::BACKTEST_EVAL_DAYS - 1)->startOfDay();
        $trainFrom = $cutoff->subDays(self::OBSERVATION_DAYS);
        $train = $this->incidents->validatedEvents($trainFrom->toDateString(), $cutoff->subDay()->toDateString());
        $eval = $this->incidents->validatedEvents($cutoff->toDateString(), $asOf->toDateString());
        $leak = collect($train)->contains(fn ($e) => $e['date'] >= $cutoff->toDateString());

        $keys = array_keys($this->feeders());
        $count = function (array $events) use ($keys): array {
            $c = array_fill_keys($keys, 0);
            foreach ($events as $e) {
                if (array_key_exists($e['penyulang'], $c)) {
                    $c[$e['penyulang']]++;
                }
            }

            return $c;
        };
        $trainCounts = $count($train);
        $evalCounts = $count($eval);
        $base = [
            'cutoff' => $cutoff->toDateString(),
            'train' => ['from' => $trainFrom->toDateString(), 'to' => $cutoff->subDay()->toDateString(), 'events' => count($train)],
            'evaluation' => ['from' => $cutoff->toDateString(), 'to' => $asOf->toDateString(), 'events' => count($eval)],
            'date_split_violation' => $leak,
            'point_in_time' => false,
            'retrospective_note' => 'Pembagian menurut tanggal kejadian sudah benar, tetapi data dibaca dari kondisi database saat ini (termasuk koreksi dan backfill yang tercatat sesudah cutoff). Ini uji mundur retrospektif, bukan point-in-time, sehingga tidak dapat diklaim bebas kebocoran.',
            'feeders' => count($keys),
        ];
        if (count($eval) < self::MIN_BACKTEST_EVENTS || count($train) === 0 || count($keys) < 3) {
            return $base + ['status' => 'DATA_TIDAK_MEMADAI', 'spearman' => null, 'top5_overlap' => null, 'min_eval_events' => self::MIN_BACKTEST_EVENTS];
        }
        arsort($trainCounts);
        arsort($evalCounts);
        $topTrain = array_slice(array_keys($trainCounts), 0, 5);
        $topEval = array_slice(array_keys($evalCounts), 0, 5);

        return $base + [
            'status' => 'DESKRIPTIF',
            'spearman' => self::spearman($trainCounts, $evalCounts),
            'top5_overlap' => count(array_intersect($topTrain, $topEval)),
            'top5_train' => $topTrain,
            'top5_eval' => $topEval,
            'note' => 'Uji mundur satu periode; bukan validasi model dan bukan kalibrasi. Tidak dipakai untuk menyetel ulang parameter.',
        ];
    }

    /**
     * Korelasi peringkat Spearman dengan peringkat rata-rata untuk nilai sama.
     *
     * @param  array<string, int>  $a
     * @param  array<string, int>  $b
     */
    public static function spearman(array $a, array $b): ?float
    {
        $keys = array_values(array_intersect(array_keys($a), array_keys($b)));
        $n = count($keys);
        if ($n < 3) {
            return null;
        }
        $ra = self::ranks(array_map(fn ($k) => $a[$k], $keys));
        $rb = self::ranks(array_map(fn ($k) => $b[$k], $keys));
        $ma = array_sum($ra) / $n;
        $mb = array_sum($rb) / $n;
        $num = $da = $db = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $num += ($ra[$i] - $ma) * ($rb[$i] - $mb);
            $da += ($ra[$i] - $ma) ** 2;
            $db += ($rb[$i] - $mb) ** 2;
        }

        return $da == 0.0 || $db == 0.0 ? null : round($num / sqrt($da * $db), 3);
    }

    /** @param array<int, int|float> $values @return array<int, float> */
    private static function ranks(array $values): array
    {
        $order = $values;
        asort($order);
        $ranks = [];
        $keys = array_keys($order);
        for ($i = 0; $i < count($keys);) {
            $j = $i;
            while ($j + 1 < count($keys) && $order[$keys[$j + 1]] == $order[$keys[$i]]) {
                $j++;
            }
            $rank = ($i + $j) / 2 + 1;
            for ($k = $i; $k <= $j; $k++) {
                $ranks[$keys[$k]] = $rank;
            }
            $i = $j + 1;
        }
        ksort($ranks);

        return array_values($ranks);
    }

    /** @return array<string, ?Penyulang> kunci canonical → penyulang aktif */
    private function feeders(): array
    {
        $out = [];
        foreach (Penyulang::query()->where('is_active', true)->orderBy('kode_penyulang')->get() as $p) {
            $key = PenyulangName::canonical($p->kode_penyulang);
            if ($key !== '') {
                $out[$key] = $p;
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $row @return array<int, string> */
    private function factors(array $row, float $mean): array
    {
        $factors = [sprintf('%d kejadian tervalidasi dalam jendela pengamatan (rata-rata penyulang %.1f).', $row['events'], $mean)];
        $factors[] = sprintf('%d kejadian dalam %d hari terakhir.', $row['recent'], self::RECENT_DAYS);
        if ($row['top_causes'] !== []) {
            $factors[] = 'Penyebab tercatat terbanyak: '.implode(', ', array_map(fn ($c, $n) => "{$c} ({$n})", array_keys($row['top_causes']), $row['top_causes'])).'.';
        }
        if ($row['cause_unknown'] > 0) {
            $factors[] = "{$row['cause_unknown']} kejadian tanpa penyebab (tidak ditebak).";
        }
        if ($row['by_source']['INTERNAL_VALIDATED'] > 0) {
            $factors[] = "{$row['by_source']['INTERNAL_VALIDATED']} kejadian dari laporan internal tervalidasi TL.";
        }

        return $factors;
    }
}
