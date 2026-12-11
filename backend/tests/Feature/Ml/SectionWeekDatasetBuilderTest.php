<?php

namespace Tests\Feature\Ml;

use App\Services\Ml\Dataset\DatasetParameters;
use App\Services\Ml\Dataset\SectionWeekDatasetBuilder as B;
use App\Services\Ml\Dataset\TemporalEvaluationContract;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Aturan cut-off dataset ML-01 (tanpa database). Catatan: pemisahan di sini berdasarkan TANGGAL
 * KEJADIAN; ketersediaan informasi point-in-time tidak dapat dibuktikan dari sumber (lihat manifest).
 */
class SectionWeekDatasetBuilderTest extends TestCase
{
    private const SECTION = ['section_id' => 'RECLOSER A|REOG', 'section_key' => 'RECLOSER A', 'penyulang' => 'REOG'];

    private function event(string $id, string $date, string $cause = B::CAUSE_BINATANG, ?string $section = 'RECLOSER A|REOG', string $penyulang = 'REOG'): array
    {
        return ['event_id' => $id, 'date' => $date, 'cause' => $cause, 'section_id' => $section, 'penyulang' => $penyulang];
    }

    /** Histori matang Januari–Maret 2026 (satu gangguan lain per bulan agar tiap bulan punya data). */
    private function baseline(): array
    {
        return [$this->event('base-jan', '2026-01-01', B::CAUSE_OTHER), $this->event('base-feb', '2026-02-01', B::CAUSE_OTHER), $this->event('base-mar', '2026-03-01', B::CAUSE_OTHER)];
    }

    private function rowAt(array $rows, string $asOf): array
    {
        foreach ($rows as $row) {
            if ($row['as_of_date'] === $asOf) {
                return $row;
            }
        }
        $this->fail("Baris {$asOf} tidak ada.");
    }

    public function test_features_use_only_events_strictly_before_as_of_and_label_window_is_half_open(): void
    {
        $asOf = '2026-03-02'; // Senin
        $events = array_merge($this->baseline(), [
            $this->event('on-asof', '2026-03-02'),       // label, bukan fitur
            $this->event('day-before', '2026-03-01'),    // fitur 30d
            $this->event('edge-30', '2026-01-31'),       // as_of - 30 → masih di [as_of-30, as_of)
            $this->event('edge-31', '2026-01-30'),       // hanya 90d
            $this->event('label-end', '2026-04-01'),     // as_of + 30 → di luar label (eksklusif)
        ]);

        $built = (new B)->build($events, [self::SECTION], '2026-04-30', new DatasetParameters);
        $row = $this->rowAt($built['rows'], $asOf);

        $this->assertSame(2, $row['binatang_30d']);   // day-before, edge-30
        $this->assertSame(3, $row['binatang_90d']);   // + edge-31
        $this->assertSame(1, $row['label']);
        $this->assertSame(1, $row['label_event_count']); // on-asof saja; label-end tidak masuk
        $this->assertSame(1, $row['days_since_last_binatang']);
        $this->assertSame(B::LABEL_MATURE, $row['label_status']);
    }

    public function test_changing_any_event_on_or_after_as_of_never_changes_that_rows_features(): void
    {
        $events = $this->baseline();
        foreach (['2026-01-10', '2026-01-25', '2026-02-03', '2026-02-17', '2026-03-05', '2026-03-20'] as $i => $date) {
            $events[] = $this->event("e{$i}", $date, $i % 2 ? B::CAUSE_BINATANG : B::CAUSE_OTHER);
        }
        $params = new DatasetParameters;
        $original = (new B)->build($events, [self::SECTION], '2026-04-30', $params)['rows'];
        $featureColumns = ['binatang_30d', 'all_causes_30d', 'binatang_90d', 'all_causes_90d', 'days_since_last_binatang', 'feature_window_complete'];

        foreach ($original as $row) {
            // Masa depan diputarbalik total: hapus semua kejadian >= as_of lalu tambah banjir BINATANG.
            $future = array_values(array_filter($events, fn (array $e) => $e['date'] < $row['as_of_date']));
            for ($d = 0; $d < 40; $d++) {
                $future[] = $this->event("flood{$d}", CarbonImmutable::parse($row['as_of_date'])->addDays($d)->toDateString());
            }
            $mutated = $this->rowAt((new B)->build($future, [self::SECTION], '2026-04-30', $params)['rows'], $row['as_of_date']);

            foreach ($featureColumns as $column) {
                $this->assertSame($row[$column], $mutated[$column], "Fitur {$column} pada {$row['as_of_date']} bocor dari masa depan.");
            }
        }
    }

    public function test_label_is_null_while_its_window_is_not_mature_never_a_guessed_zero(): void
    {
        $events = array_merge($this->baseline(), [
            // April: 1 dari 2 kejadian tanpa penyebab → 50% > 5% → April dan sesudahnya tidak matang.
            $this->event('apr-ok', '2026-04-10', B::CAUSE_OTHER),
            $this->event('apr-unlabeled', '2026-04-20', B::CAUSE_UNLABELED),
            // Mei bersih, tetapi tetap tidak matang karena April sudah tidak matang (berurutan).
            $this->event('mei', '2026-05-10', B::CAUSE_OTHER),
        ]);
        $built = (new B)->build($events, [self::SECTION], '2026-05-31', new DatasetParameters);

        $this->assertSame('2026-03-31', $built['label_maturity']['mature_through']);
        $this->assertFalse($built['label_maturity']['months']['2026-05']['mature']);
        // Jendela 02/03 s.d. 31/03 matang; jendela 09/03 melewati 31/03 → IMMATURE.
        $this->assertSame([0, B::LABEL_MATURE], [$this->rowAt($built['rows'], '2026-03-02')['label'], $this->rowAt($built['rows'], '2026-03-02')['label_status']]);
        foreach ($built['rows'] as $row) {
            if ($row['as_of_date'] >= '2026-03-09') {
                $this->assertNull($row['label']);
                $this->assertSame(B::LABEL_IMMATURE, $row['label_status']);
            }
        }
    }

    public function test_month_not_yet_finished_at_data_through_is_not_mature(): void
    {
        $built = (new B)->build($this->baseline(), [self::SECTION], '2026-03-15', new DatasetParameters);

        $this->assertSame('2026-02-28', $built['label_maturity']['mature_through']);
        $this->assertFalse($built['label_maturity']['months']['2026-03']['mature']);
    }

    public function test_unlabeled_event_in_label_window_makes_negative_ambiguous_but_not_a_positive(): void
    {
        $params = new DatasetParameters(maxUnlabeledShare: 0.5);
        $events = array_merge($this->baseline(), [$this->event('u', '2026-02-10', B::CAUSE_UNLABELED)]);
        $row = $this->rowAt((new B)->build($events, [self::SECTION], '2026-03-31', $params)['rows'], '2026-02-09');
        $this->assertSame([null, B::LABEL_AMBIGUOUS], [$row['label'], $row['label_status']]);

        $events[] = $this->event('b', '2026-02-12');
        $row = $this->rowAt((new B)->build($events, [self::SECTION], '2026-03-31', $params)['rows'], '2026-02-09');
        $this->assertSame([1, B::LABEL_MATURE], [$row['label'], $row['label_status']]);
    }

    public function test_unresolved_events_count_toward_maturity_but_never_toward_any_section(): void
    {
        $events = array_merge($this->baseline(), [$this->event('nosec', '2026-02-10', B::CAUSE_BINATANG, null)]);
        $rows = (new B)->build($events, [self::SECTION], '2026-03-31', new DatasetParameters)['rows'];

        $this->assertSame(0, array_sum(array_column($rows, 'label_event_count')));
        $this->assertSame(0, array_sum(array_column($rows, 'binatang_90d')));
    }

    public function test_rows_start_on_first_monday_and_flag_incomplete_feature_windows(): void
    {
        $rows = (new B)->build($this->baseline(), [self::SECTION], '2026-04-30', new DatasetParameters)['rows'];

        $this->assertSame('2026-01-05', $rows[0]['as_of_date']);
        $this->assertSame(1, CarbonImmutable::parse($rows[0]['as_of_date'])->dayOfWeekIso);
        $this->assertFalse($this->rowAt($rows, '2026-03-30')['feature_window_complete']); // 30/03 - 90 = 30/12/2025
        $this->assertTrue($this->rowAt($rows, '2026-04-06')['feature_window_complete']);  // 06/04 - 90 = 06/01/2026
    }

    public function test_unknown_cause_class_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new B)->build([$this->event('x', '2026-01-01', 'HEWAN')], [self::SECTION], '2026-03-31', new DatasetParameters);
    }

    public function test_parameters_are_validated(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DatasetParameters(horizonDays: 3);
    }

    // --- Temuan B: kejadian tak terpetakan tidak boleh diam-diam membuat Section negatif -------

    public function test_unresolved_binatang_on_same_penyulang_turns_negative_into_ambiguous_unresolved(): void
    {
        $other = ['section_id' => 'RECLOSER B|REOG', 'section_key' => 'RECLOSER B', 'penyulang' => 'REOG'];
        $elsewhere = ['section_id' => 'RECLOSER C|ZAPIN', 'section_key' => 'RECLOSER C', 'penyulang' => 'ZAPIN'];
        $events = array_merge($this->baseline(), [
            $this->event('pos', '2026-03-03'),                                        // terpetakan ke RECLOSER A
            $this->event('unres', '2026-03-04', B::CAUSE_BINATANG, null, 'REOG'),     // keypoint tak terpetakan
            $this->event('unres-other', '2026-03-05', B::CAUSE_OTHER, null, 'REOG'),  // penyebab lain: tidak relevan
        ]);

        $built = (new B)->build($events, [self::SECTION, $other, $elsewhere], '2026-04-30', new DatasetParameters);
        $rowFor = fn (string $id) => current(array_filter($built['rows'], fn ($r) => $r['section_id'] === $id && $r['as_of_date'] === '2026-03-02'));

        $this->assertSame(1, $rowFor('RECLOSER A|REOG')['label']);                     // positif tetap positif
        $this->assertNull($rowFor('RECLOSER B|REOG')['label']);                        // bukan 0 yang ditebak
        $this->assertSame(B::LABEL_AMBIGUOUS_UNRESOLVED, $rowFor('RECLOSER B|REOG')['label_status']);
        $this->assertSame(0, $rowFor('RECLOSER C|ZAPIN')['label']);                    // penyulang lain tidak terdampak
        $this->assertSame(['REOG' => 1], $built['summary']['unresolved_binatang_or_unlabeled_events_by_penyulang']);
    }

    public function test_unresolved_binatang_on_unknown_penyulang_is_reported_not_silently_dropped(): void
    {
        $events = array_merge($this->baseline(), [$this->event('lost', '2026-03-04', B::CAUSE_BINATANG, null, 'TIDAK ADA')]);

        $built = (new B)->build($events, [self::SECTION], '2026-04-30', new DatasetParameters);

        $this->assertSame(1, $built['summary']['unresolved_binatang_events_unattributable']);
    }

    // --- Temuan C: bulan tanpa kejadian bukan bukti cakupan lengkap ----------------------------

    public function test_month_without_any_event_is_coverage_unknown_and_stops_maturity(): void
    {
        // Januari dan Maret berisi kejadian, Februari kosong.
        $events = [$this->event('jan', '2026-01-05', B::CAUSE_OTHER), $this->event('mar', '2026-03-05', B::CAUSE_OTHER)];

        $built = (new B)->build($events, [self::SECTION], '2026-04-30', new DatasetParameters);

        $months = $built['label_maturity']['months'];
        $this->assertSame('COVERAGE_UNKNOWN', $months['2026-02']['status']);
        $this->assertNull($months['2026-02']['unlabeled_share']);
        $this->assertFalse($months['2026-02']['mature']);
        $this->assertFalse($months['2026-03']['mature']);          // berurutan: berhenti di bulan kosong
        $this->assertSame('2026-01-31', $built['label_maturity']['mature_through']);
    }

    // --- Temuan D: evaluasi temporal dengan purge ---------------------------------------------

    public function test_evaluation_contract_purges_overlapping_label_windows_and_forbids_random_split(): void
    {
        $events = [];
        for ($d = CarbonImmutable::parse('2025-10-01'); $d->lt(CarbonImmutable::parse('2026-09-01')); $d = $d->addDays(9)) {
            $events[] = $this->event('e'.$d->format('Ymd'), $d->toDateString(), $d->day % 2 === 0 ? B::CAUSE_BINATANG : B::CAUSE_OTHER);
        }
        $params = new DatasetParameters;
        $built = (new B)->build($events, [self::SECTION], '2026-09-30', $params);

        $contract = (new TemporalEvaluationContract)->build($built['rows'], $params);

        $this->assertFalse($contract['random_split_allowed']);
        $this->assertSame(30, $contract['gap_days']);
        $this->assertNotEmpty($contract['folds']);
        $previousTestStart = null;
        foreach ($contract['folds'] as $fold) {
            $testStart = $fold['test_as_of']['from'];
            // Jendela label baris latih terakhir [as_of, as_of+30) berakhir sebelum/tepat di awal uji.
            $this->assertLessThanOrEqual($testStart, TemporalEvaluationContract::labelEnd($fold['train_as_of']['to'], $params));
            // Baris yang di-purge memang tumpang tindih dan tidak ada di latih maupun uji.
            foreach ($fold['purged_as_of'] as $purged) {
                $this->assertGreaterThan($fold['train_as_of']['to'], $purged);
                $this->assertLessThan($testStart, $purged);
                $this->assertGreaterThan($testStart, TemporalEvaluationContract::labelEnd($purged, $params));
            }
            $this->assertNotEmpty($fold['purged_as_of']);
            if ($previousTestStart !== null) {
                $this->assertGreaterThan($previousTestStart, $testStart);   // urut maju, bukan acak
            }
            $previousTestStart = $testStart;
        }
    }

    public function test_evaluation_contract_uses_only_mature_rows_with_complete_features(): void
    {
        $params = new DatasetParameters;
        $built = (new B)->build($this->baseline(), [self::SECTION], '2026-04-30', $params);

        $contract = (new TemporalEvaluationContract)->build($built['rows'], $params);

        // Histori 3 bulan: jendela fitur 90 hari belum lengkap, jadi tidak ada fold yang sah.
        $this->assertSame(0, $contract['eligible_as_of_weeks']);
        $this->assertFalse($contract['sufficient']);
    }
}
