<?php

namespace Tests\Feature\Operations;

use App\Models\WorkOrder;
use App\Services\Apkuk\ApkukSectionService;
use App\Services\Apkuk\SectionPoskoMap;
use App\Services\ApkukCandidateService;
use App\Services\Ml\Shadow\ApkukShadowComparison;
use App\Support\PenyulangName;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * Shadow comparison APKUK (riset): cohort kandidat sama dengan generator, keterkaitan ke Section
 * hanya lewat SectionPoskoMap, alasan tanpa skor, kompatibilitas waktu, dan baca saja.
 */
class ApkukShadowComparisonTest extends OperationsTestCase
{
    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([['REOG', 'SEC PUGUNG', 'PUGUNG'], [null, 'SEC HILIR', 'PUGUNG'], [null, 'SEC BARU', 'PUGUNG']] as $i => [$penyulang, $pemutus, $posko]) {
            DB::table('section_pic_source_rows')->insert([
                'penyulang_raw' => $penyulang, 'pemutus_raw' => $pemutus, 'posko_pic_raw' => $posko,
                'source_row_number' => $i + 2, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        // Baseline: kebutuhan terbesar lalu tertua → tujuh kandidat SEC PUGUNG di depan, SEC HILIR di belakang.
        for ($n = 1; $n <= 7; $n++) {
            $this->ids['pugung'.$n] = $this->apkuk(['section' => 'SEC PUGUNG', 'kurang_bh' => 3, 'tanggal' => sprintf('2026-09-%02d', $n)]);
        }
        $this->ids['hilir1'] = $this->apkuk(['section' => 'SEC HILIR', 'kurang_bh' => 1, 'tanggal' => '2026-10-01']);
        $this->ids['hilir2'] = $this->apkuk(['section' => 'SEC HILIR', 'kurang_bh' => 1, 'tanggal' => '2026-10-02']);
        $this->ids['baru'] = $this->apkuk(['section' => 'SEC BARU']);
        $this->ids['asing'] = $this->apkuk(['section' => 'SEC TIDAK TERDAFTAR']);
        $this->ids['tidak_sah'] = $this->apkuk(['section' => 'SEC PUGUNG', 'kurang_bh' => 0]);
    }

    private static function sectionId(string $section): string
    {
        return ApkukSectionService::normalize($section).'|'.PenyulangName::canonical('REOG');
    }

    /** @return array<string, mixed> bentuk keluaran SectionRiskReplay::score() */
    private function replay(string $scoreAsOf): array
    {
        $score = fn (float $p) => ['section_key' => '', 'penyulang' => 'REOG', 'logistic_regression' => $p, 'frequency_rule' => $p];

        return [
            'model_id' => 'ml-shadow-0123456789abcdef',
            'artifact_sha256' => str_repeat('a', 64),
            'dataset_version' => 'ml01-bsw-2026-10-26-0123456789ab',
            'dataset_content_sha256' => str_repeat('b', 64),
            'training_cutoff' => $scoreAsOf,
            'score_as_of' => $scoreAsOf,
            'sections' => [
                self::sectionId('SEC PUGUNG') => $score(0.2),
                self::sectionId('SEC HILIR') => $score(0.6),
            ],
        ];
    }

    private function compare(string $scoreAsOf, ?CarbonImmutable $observedAt = null): array
    {
        return (new ApkukShadowComparison)->compare(
            app(ApkukCandidateService::class)->evaluate(),
            SectionPoskoMap::load(),
            $this->replay($scoreAsOf),
            $observedAt ?? CarbonImmutable::now(),
        );
    }

    public function test_links_candidates_via_section_mapping_and_reports_unscored_reasons(): void
    {
        $result = $this->compare('2026-10-26');

        $this->assertSame(ApkukShadowComparison::STATUS_COMPARED, $result['status']);
        $this->assertSame(2, $result['provenance']['observation_gap_days']);
        $this->assertSame(12, $result['cohort']['candidates_total']);
        $this->assertSame(11, $result['cohort']['eligible']);
        $this->assertSame(9, $result['cohort']['scored']);
        $this->assertSame([
            ApkukShadowComparison::UNSCORED_INELIGIBLE => 1,
            ApkukShadowComparison::UNSCORED_MAPPING_HELD => 1,
            ApkukShadowComparison::UNSCORED_SECTION_NOT_IN_SNAPSHOT => 1,
        ], $result['cohort']['unscored_by_reason']);

        $reasons = array_column($result['unscored'], 'reason', 'apkuk_id');
        $this->assertSame(ApkukShadowComparison::UNSCORED_INELIGIBLE, $reasons[$this->ids['tidak_sah']]);
        $this->assertSame(ApkukShadowComparison::UNSCORED_MAPPING_HELD, $reasons[$this->ids['asing']]);
        $this->assertSame(ApkukShadowComparison::UNSCORED_SECTION_NOT_IN_SNAPSHOT, $reasons[$this->ids['baru']]);
        $held = collect($result['unscored'])->firstWhere('apkuk_id', $this->ids['asing']);
        $this->assertSame([SectionPoskoMap::REASON_SECTION_TIDAK_DIKENAL], $held['detail']);

        $this->assertCount(1, $result['by_posko']);
        $posko = $result['by_posko'][0];
        $this->assertSame('PUGUNG', $posko['posko']);
        $this->assertSame(2, $posko['distinct_sections']);
        $this->assertSame(6, $posko['k']);
        $this->assertSame(array_map(fn (int $n) => $this->ids['pugung'.$n], range(1, 6)), $posko['baseline_top_k']);

        // Section HILIR berskor lebih tinggi: dua tiangnya masuk top-K shadow; urutan dalam Section tetap baseline.
        foreach (ApkukShadowComparison::SHADOW_MODELS as $model) {
            $shadow = $posko['shadow'][$model];
            $this->assertSame([$this->ids['hilir1'], $this->ids['hilir2'], $this->ids['pugung1'], $this->ids['pugung2'], $this->ids['pugung3'], $this->ids['pugung4']], $shadow['top_k']);
            $this->assertSame(4, $shadow['top_k_overlap_with_baseline']);
            $this->assertSame([$this->ids['hilir1'], $this->ids['hilir2']], $shadow['entering_top_k']);
            $this->assertSame([$this->ids['pugung5'], $this->ids['pugung6']], $shadow['leaving_top_k']);
        }
    }

    public function test_provenance_semantics_and_flags_are_reported(): void
    {
        $result = $this->compare('2026-10-26');

        $this->assertSame('SHADOW_RESEARCH_ONLY', $result['mode']);
        $this->assertFalse($result['training_ready']);
        $this->assertFalse($result['point_in_time_valid']);
        $this->assertFalse($result['operational_approved']);
        $this->assertSame('ml-shadow-0123456789abcdef', $result['provenance']['model_id']);
        $this->assertSame('2026-10-26', $result['provenance']['score_as_of']);
        $this->assertStringContainsString('Bukan probabilitas gangguan per tiang', $result['score_semantics']);
        $this->assertNotEmpty(array_filter($result['limitations'], fn (string $l) => str_contains($l, 'Grain Section-minggu')));
    }

    public function test_incompatible_observation_time_produces_no_ranking(): void
    {
        // Minggu skor terlalu lama, atau di masa depan relatif terhadap observasi kandidat.
        foreach (['2026-09-01', '2026-11-02'] as $scoreAsOf) {
            $result = $this->compare($scoreAsOf);

            $this->assertSame(ApkukShadowComparison::STATUS_INCOMPATIBLE_TIME, $result['status']);
            $this->assertSame([], $result['by_posko'][0]['shadow']);
            $this->assertNotEmpty($result['by_posko'][0]['baseline_top_k']);
        }
    }

    public function test_observation_gap_is_measured_on_wib_dates(): void
    {
        // 25 Okt 18:00 UTC = 26 Okt 01:00 WIB: minggu skor 26 Okt berselisih 0 hari, bukan -1.
        $result = $this->compare('2026-10-26', CarbonImmutable::parse('2026-10-25T18:00:00+00:00'));

        $this->assertSame(0, $result['provenance']['observation_gap_days']);
        $this->assertSame(ApkukShadowComparison::STATUS_COMPARED, $result['status']);
    }

    public function test_comparison_is_read_only(): void
    {
        $writes = [];
        DB::listen(function (QueryExecuted $q) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|create|drop|alter)\b/i', $q->sql) === 1) {
                $writes[] = $q->sql;
            }
        });

        $this->compare('2026-10-26');

        $this->assertSame([], $writes);
        $this->assertSame(0, WorkOrder::query()->count());
    }
}
