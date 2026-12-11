<?php

namespace Tests\Feature\Operations;

use App\Models\FieldTeam;
use App\Models\Inspection;
use App\Models\InspectionFinding;
use App\Models\Penyulang;
use App\Models\WorkOrder;
use App\Services\Row\RowDailyPreviewPlanner;
use App\Services\Row\RowInspectionPlanService;
use App\Services\Row\RowPlanningReadOnlyPreview;
use App\Services\Vegetation\RowVegetationCandidateAdapter as Adapter;
use App\Services\Vegetation\RowVegetationRiskPreview;
use Illuminate\Support\Facades\DB;

/** Read-only ROW vegetation advisory on SQLite :memory:. */
final class RowVegetationRiskPreviewTest extends OperationsTestCase
{
    private const VERIFIED_CONFIG = [
        'vegetation.sps.cable_distance_column' => 'jarak_pohon_saat_ini_raw',
        'vegetation.sps.cable_distance_evidence' => 'TEST-ONLY: keputusan pemilik SPS fiktif',
    ];

    private function references(bool $verified = true): void
    {
        DB::table('vegetation_growth_references')->insert([
            'tree_name_raw' => 'Akasia', 'growth_cm_per_day_raw' => '3', 'status_raw' => 'ACTIVE',
            'source_row_number' => 2, 'is_verified' => $verified, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([['Baik', '3.01', '100'], ['Cukup', '2.01', '3'], ['Kurang', '1.01', '2'], ['Buruk', '0.1', '1']] as $i => [$category, $lower, $upper]) {
            DB::table('vegetation_distance_references')->insert([
                'category_raw' => $category, 'lower_distance_m_raw' => $lower, 'upper_distance_m_raw' => $upper,
                'source_row_number' => $i + 2, 'is_verified' => $verified, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function tree(string $id, string $distance, array $overrides = []): int
    {
        static $row = 1;
        $row++;

        return $this->vegetation(array_merge([
            'id_pohon_raw' => $id, 'jenis_pohon_raw' => 'Akasia', 'jarak_pohon_saat_ini_raw' => $distance,
            'jarak_pohon_raw' => '9', 'tanggal_periksa_raw' => '2026-10-1', 'id_tiang_raw' => 'T-'.$id,
            'latitude_raw' => '-5,'.(2000 + $row), 'longitude_raw' => '105,7777', 'source_row_number' => $row,
        ], $overrides));
    }

    private function preview(int $limit = 20): array
    {
        return app(RowVegetationRiskPreview::class)->preview(30, $limit);
    }

    private function find(array $report, string $id): ?array
    {
        foreach (array_merge($report['ranking']['items'], $report['unknown_sample'], $report['needs_review_sample']) as $item) {
            if ($item['id_pohon'] === $id) {
                return $item;
            }
        }

        return null;
    }

    public function test_default_semantics_produce_unknown_with_reason_and_no_priority(): void
    {
        $this->references();
        $this->tree('000123', '0,5');
        $report = $this->preview();

        $this->assertSame(1, $report['summary']['candidates']);
        $this->assertSame(1, $report['summary']['valid_candidates']);
        $this->assertSame(1, $report['summary']['by_status']['UNKNOWN']);
        $this->assertSame(0, $report['summary']['rankable']);
        $this->assertSame([], $report['ranking']['items']);
        $item = $report['unknown_sample'][0];
        $this->assertSame('000123', $item['id_pohon']);
        $this->assertContains(Adapter::ISSUE_CABLE_SEMANTICS_UNVERIFIED, $item['data_quality']['incomplete_issues']);
        $this->assertNull($item['actual_condition']['cable_distance_m']);
        $this->assertNull($item['priority_hint']['value']);
        $this->assertSame('UNKNOWN', $item['priority_hint']['status']);
        $this->assertSame('0,5', $item['actual_condition']['raw_unverified']['jarak_pohon_saat_ini']);
        $this->assertSame('UNVERIFIED', $report['provenance']['semantics']['cable_distance']['status']);
        $this->assertTrue($report['read_only']);
        $this->assertFalse($report['affects_generator']);
    }

    public function test_raw_sps_condition_and_section_coverage_are_reported_but_never_used_for_ranking(): void
    {
        $this->references();
        $this->tree('201', '0,5', ['kondisi_raw' => 'Buruk']);
        $this->tree('202', '0,5', ['kondisi_raw' => 'Baik', 'section_raw' => 'LBS X']);
        $this->tree('203', '0,5');
        $report = $this->preview();

        $this->assertSame(['BAHAYA' => 1, 'Baik' => 1, 'Buruk' => 1], $report['summary']['by_sps_kondisi_raw']);
        $this->assertSame(1, $report['summary']['section_raw_present']);
        $this->assertSame(2, $report['summary']['section_raw_missing']);
        // Kondisi mentah "Buruk" tidak menjadi kategori, review, prioritas, atau ranking tanpa DT-8.
        $this->assertSame(0, $report['summary']['requires_review']);
        $this->assertSame(0, $report['summary']['rankable']);
        $this->assertNull($this->find($report, '201')['priority_hint']['value']);
    }

    public function test_verified_mapping_and_references_classify_and_rank_within_lane(): void
    {
        config(self::VERIFIED_CONFIG);
        $this->references();
        $this->tree('000300', '4');      // BAIK, hypothetical 3.1 -> BAIK
        $this->tree('000100', '0,8');    // BURUK
        $this->tree('000200', '1,5');    // KURANG
        $this->tree('000400', '3,005');  // SPS gap -> UNKNOWN, not interpolated
        $this->tree('000500', '0,9', ['jenis_pohon_raw' => 'Jati']); // no growth ref: actual still assessed

        $report = $this->preview();
        $this->assertSame(['000100', '000500', '000200', '000300'], array_column($report['ranking']['items'], 'id_pohon'));
        $top = $report['ranking']['items'][0];
        $this->assertSame('BURUK', $top['actual_condition']['cable_category']);
        $this->assertSame(4, $top['priority_hint']['value']);
        $this->assertSame('ADVISORY', $top['priority_hint']['status']);
        $this->assertTrue($top['requires_review']);
        $this->assertFalse($top['priority_hint']['automatic_dispatch_allowed']);
        $this->assertEqualsWithDelta(0.0, $top['hypothetical_projection']['hypothetical_cable_distance_m'], 1e-9);
        $this->assertSame('ASSUMED_FULL_GROWTH_TOWARD_CABLE_NOT_A_FORECAST', $top['hypothetical_projection']['assumption']);

        $noGrowth = $this->find($report, '000500');
        $this->assertNull($noGrowth['hypothetical_projection']['reference_growth_m']);
        $this->assertContains('GROWTH_REFERENCE_MISSING_AMBIGUOUS_OR_UNVERIFIED', $noGrowth['data_quality']['informational']);

        $gap = $this->find($report, '000400');
        $this->assertSame('UNKNOWN', $gap['status']);
        $this->assertContains('CABLE_DISTANCE_UNCLASSIFIED', $gap['data_quality']['incomplete_issues']);
        $this->assertSame(['1' => 1, '3' => 1, '4' => 2, 'UNKNOWN' => 1], $report['summary']['by_priority_hint']);
        $this->assertNull($report['ranking']['global_order']);
    }

    public function test_unverified_references_stay_unknown_even_with_verified_column(): void
    {
        config(self::VERIFIED_CONFIG);
        $this->references(false);
        $this->tree('000100', '0,8');
        $item = $this->preview()['unknown_sample'][0];
        $this->assertContains('DISTANCE_REFERENCES_INVALID_OR_UNVERIFIED', $item['data_quality']['incomplete_issues']);
        $this->assertNull($item['priority_hint']['value']);
    }

    public function test_batch_handles_rejected_duplicate_ambiguous_invalid_and_incomplete_rows(): void
    {
        config(self::VERIFIED_CONFIG);
        $this->references();
        Penyulang::create(['kode_penyulang' => 'TUA', 'nama_penyulang' => 'TUA', 'is_active' => false]);
        $this->tree('', '0,8');
        $this->tree('   ', '0,8');
        $this->tree('000700', '0,8', ['id_tiang_raw' => 'T-A']);
        $this->tree(' 000700', '0,8', ['id_tiang_raw' => 'T-B']);            // identity conflict
        $this->tree('000800', '0,8', ['id_tiang_raw' => 'T-8']);
        $this->tree('000800', '0,8', ['id_tiang_raw' => 'T-8', 'latitude_raw' => '-5,9']); // measurement conflict
        $this->tree('000900', '0,8', ['latitude_raw' => 'abc']);
        $this->tree('001000', '0,8', ['penyulang_raw' => 'TIDAK ADA']);
        $this->tree('001100', '0,8', ['penyulang_raw' => 'TUA']);
        $this->tree('001200', '0,8', ['tanggal_periksa_raw' => null]);

        $report = $this->preview();
        $s = $report['summary'];
        $this->assertSame(10, $s['rows_scanned']);
        $this->assertSame(2, $s['rejected_rows']);
        $this->assertSame(['ID_POHON_KOSONG' => 2], $s['rejected_by_reason']);
        $this->assertSame(6, $s['candidates']);
        $this->assertSame(2, $s['by_status']['NEEDS_REVIEW']);
        $this->assertSame(4, $s['by_status']['UNKNOWN']);
        $this->assertSame(0, $s['rankable']);
        $this->assertSame(1, $s['by_issue'][Adapter::ISSUE_IDENTITY_CONFLICT]);
        $this->assertSame(1, $s['by_issue'][Adapter::ISSUE_MEASUREMENT_CONFLICT]);
        $this->assertSame(1, $s['by_issue'][Adapter::ISSUE_COORDINATE_INVALID]);
        $this->assertSame(1, $s['by_issue'][Adapter::ISSUE_PENYULANG_UNRESOLVED]);
        $this->assertSame(1, $s['by_issue'][Adapter::ISSUE_PENYULANG_INACTIVE]);
        $this->assertSame(1, $s['by_issue'][Adapter::ISSUE_INSPECTION_DATE_INVALID]);
        $this->assertSame(1, $s['valid_candidates']); // only 001200: identity/location intact
        $conflict = $this->find($report, '000700');
        $this->assertCount(2, $conflict['provenance']['source_row_ids']);
        $this->assertNull($conflict['priority_hint']['value']);
    }

    public function test_queries_scale_with_chunks_not_candidates(): void
    {
        $this->references();
        $count = function (int $chunk): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(RowVegetationRiskPreview::class)->preview(30, 20, $chunk);
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        foreach (range(1, 3) as $i) {
            $this->tree(sprintf('%06d', $i), '0,8');
        }
        $this->tree('000001', '0,8'); // a duplicate group
        $small = $count(RowVegetationRiskPreview::CHUNK);
        foreach (range(4, 40) as $i) {
            $this->tree(sprintf('%06d', $i), '0,8');
        }
        $this->tree('000040', '0,8');

        // Same number of chunks (one per pass): identical query count for 4 or 42 rows.
        $this->assertSame($small, $count(RowVegetationRiskPreview::CHUNK));
        // Smaller chunks: more queries, bounded by 2 passes x (ceil(rows/chunk) + 1), never per candidate.
        $chunked = $count(5);
        $this->assertGreaterThan($small, $chunked);
        $this->assertLessThanOrEqual($small - 4 + 2 * ((int) ceil(42 / 5) + 1), $chunked);
    }

    public function test_one_identity_per_id_pohon_despite_whitespace_and_leading_zero_variants(): void
    {
        config(self::VERIFIED_CONFIG);
        $this->references();
        $this->tree('007001', '0,8', ['id_tiang_raw' => 'T-7']);
        $this->tree(" 007001\t", '0,8', ['id_tiang_raw' => 'T-7', 'latitude_raw' => '-5,2002']);
        $this->tree("007001\n", '0,8', ['id_tiang_raw' => 'T-7', 'latitude_raw' => '-5,2002']);
        $this->tree('7001', '0,8', ['id_tiang_raw' => 'T-7b']);

        $report = $this->preview();
        $this->assertSame(2, $report['summary']['candidates']);
        $zero = $this->find($report, '007001');
        $this->assertCount(3, $zero['provenance']['source_row_ids']);
        $this->assertSame('POHON:007001', $zero['target_key']);
        $this->assertNotNull($this->find($report, '7001'));
    }

    public function test_advisory_is_off_by_default_in_row_v12_preview(): void
    {
        $this->tree('000100', '0,8');
        $this->assertFalse(config('vegetation.row_preview_advisory.enabled'));
        $this->assertNull(app(RowPlanningReadOnlyPreview::class)->preview('2026-10-29')['vegetation_advisory']);
    }

    public function test_follow_up_and_checks_separate_quality_identity_and_ranking(): void
    {
        $this->references();
        $this->tree('000001', '0,8');
        $this->tree('000002', '0,8', ['tanggal_periksa_raw' => '2027-1-1']);
        $this->tree('000003', '0,8', ['id_tiang_raw' => 'A']);
        $this->tree('000003', '0,8', ['id_tiang_raw' => 'B']);
        $report = $this->preview();

        $semanticsOnly = $this->find($report, '000001');
        $this->assertSame(RowVegetationRiskPreview::FOLLOW_UP_AWAIT_DISTANCE_SEMANTICS, $semanticsOnly['follow_up']['primary']);
        $this->assertSame([RowVegetationRiskPreview::FOLLOW_UP_AWAIT_DISTANCE_SEMANTICS], $semanticsOnly['follow_up']['actions']);
        $this->assertTrue($semanticsOnly['checks']['identity_valid']);
        $this->assertFalse($semanticsOnly['checks']['data_complete']);
        $this->assertSame(RowVegetationRiskPreview::BLOCK_RISK_UNKNOWN, $semanticsOnly['checks']['ranking_block_reason']);

        $future = $this->find($report, '000002');
        $this->assertContains(Adapter::ISSUE_INSPECTION_DATE_FUTURE, $future['data_quality']['incomplete_issues']);
        $this->assertContains(RowVegetationRiskPreview::FOLLOW_UP_COMPLETE_DATA, $future['follow_up']['actions']);

        $conflict = $this->find($report, '000003');
        $this->assertSame(RowVegetationRiskPreview::FOLLOW_UP_CLARIFY_SPS, $conflict['follow_up']['primary']);
        $this->assertFalse($conflict['checks']['identity_valid']);
        $this->assertSame(RowVegetationRiskPreview::BLOCK_IDENTITY_OR_DATA_CONFLICT, $conflict['checks']['ranking_block_reason']);
        $this->assertSame(1, $report['summary']['by_follow_up'][RowVegetationRiskPreview::FOLLOW_UP_CLARIFY_SPS]);

        config(self::VERIFIED_CONFIG);
        $buruk = $this->find($this->preview(), '000001');
        $this->assertSame(RowVegetationRiskPreview::FOLLOW_UP_ADMIN_REVIEW_BURUK, $buruk['follow_up']['primary']);
        $this->assertTrue($buruk['checks']['ranking_eligible']);
        $this->assertFalse($buruk['hypothetical_projection']['is_forecast']);
        $this->assertFalse($buruk['hypothetical_projection']['used_for_ranking']);
        $this->assertFalse($buruk['hypothetical_projection']['dispatch_permission']);
        $this->assertFalse($buruk['priority_hint']['automatic_dispatch_allowed']);
    }

    public function test_active_row_wo_guard_holds_tree_and_inspection_is_not_linked_by_gps_or_text(): void
    {
        config(self::VERIFIED_CONFIG);
        $this->references();
        $held = $this->tree('118258', '0,8', ['latitude_raw' => '-5,3000', 'longitude_raw' => '105,3000']);
        $this->tree('118259', '0,9', ['latitude_raw' => '-5,4000', 'longitude_raw' => '105,4000']);

        // WO ROW aktif via the real admin flow keeps the existing guard.
        $this->actingAs($this->admin)->post(route('admin.team-work-orders.store', 'row'), [
            'work_type' => WorkOrder::TYPE_RABAS, 'penyulang_id' => $this->penyulang->id, 'target_id' => $held,
            'target_ref' => '118258', 'work_date' => '2026-10-28', 'due_date' => '2026-10-30',
        ])->assertSessionHasNoErrors();

        // An approved INSPEKSI finding exactly on tree 118259, naming it in text, is NOT linked.
        $inspection = Inspection::create([
            'code' => 'INS-VEG-1', 'field_team_id' => $this->inspeksiTeam->getKey(), 'penyulang_id' => $this->penyulang->getKey(),
            'visited_at' => now()->subDay(), 'has_finding' => true, 'source' => Inspection::SOURCE_ADMIN, 'inspection_type' => Inspection::TYPE_REGULAR,
        ]);
        $finding = InspectionFinding::create([
            'inspection_id' => $inspection->getKey(), 'finding_code' => 'POHON_DEKAT', 'description' => 'Pohon ID POHON 118259 dekat kabel',
            'asset_label' => '118259', 'latitude' => -5.4, 'longitude' => 105.4, 'suggested_team_type' => WorkOrder::TEAM_ROW,
            'validation_status' => InspectionFinding::VALIDATION_DISETUJUI,
        ]);

        $before = DB::table('work_orders')->count();
        $report = $this->preview();
        $this->assertSame($before, DB::table('work_orders')->count());
        $this->assertSame(1, $report['summary']['active_row_conflicts']);
        $this->assertSame(['118258'], array_column($report['active_conflict_sample'], 'id_pohon'));
        $heldItem = $report['active_conflict_sample'][0];
        $this->assertSame(RowVegetationRiskPreview::CONFLICT_SAME_TREE, $heldItem['operational_guard']['active_row_conflict']);
        $this->assertSame(RowVegetationRiskPreview::BLOCK_ACTIVE_ROW_WO, $heldItem['checks']['ranking_block_reason']);
        $this->assertContains(RowVegetationRiskPreview::FOLLOW_UP_HELD_ACTIVE_WO, $heldItem['follow_up']['actions']);
        $this->assertSame(['118259'], array_column($report['ranking']['items'], 'id_pohon'));
        $free = $report['ranking']['items'][0];
        $this->assertNull($free['operational_guard']['active_row_conflict']);
        $this->assertSame('EXPLICIT_ID_POHON_ONLY', $report['inspection_link_policy']['rule']);
        $this->assertArrayNotHasKey('inspection_finding_id', $free);
        $this->assertNull($finding->refresh()->follow_up_work_order_id);
    }

    public function test_row_v12_preview_embeds_advisory_without_changing_generator_plan_or_quota(): void
    {
        config(self::VERIFIED_CONFIG);
        $this->references();
        $this->tree('000100', '0,8');
        $second = FieldTeam::create(['code' => 'ROW-VEG-B', 'name' => 'ROW Veg B', 'role' => 'ROW']);
        $plans = app(RowInspectionPlanService::class);
        foreach (range(1, 12) as $i) {
            $inspection = Inspection::create([
                'code' => 'INS-VEG-Q'.$i, 'field_team_id' => $this->inspeksiTeam->getKey(), 'penyulang_id' => $this->penyulang->getKey(),
                'visited_at' => now()->subDay(), 'has_finding' => true, 'source' => Inspection::SOURCE_ADMIN, 'inspection_type' => Inspection::TYPE_REGULAR,
            ]);
            $f = InspectionFinding::create([
                'inspection_id' => $inspection->getKey(), 'finding_code' => 'POHON_DEKAT', 'description' => 'Q'.$i,
                'latitude' => -5.6 - $i / 1000, 'longitude' => 105.6, 'suggested_team_type' => WorkOrder::TEAM_ROW,
                'validation_status' => InspectionFinding::VALIDATION_DISETUJUI,
            ]);
            $plans->save($f, $this->admin, ($i === 12 ? $second : $this->rowTeam)->getKey(), WorkOrder::TYPE_RABAS);
        }
        $date = '2026-10-29';
        config(['vegetation.row_preview_advisory.enabled' => true]);
        $direct = app(RowDailyPreviewPlanner::class)->preview($date, $plans->assignments());
        $report = app(RowPlanningReadOnlyPreview::class)->preview($date);

        $this->assertSame($direct['rows'], $report['rows']);
        $this->assertSame($direct['held'], $report['held']);
        $this->assertSame(10, collect($report['rows'])->firstWhere('field_team_id', $this->rowTeam->getKey())['new']);
        $this->assertSame(1, $report['held_by_reason']['KUOTA_HARIAN_PENUH']);
        $this->assertFalse($report['generation_enabled']);
        $this->assertSame('000100', $report['vegetation_advisory']['ranking']['items'][0]['id_pohon']);
        $this->assertFalse($report['vegetation_advisory']['affects_generator']);
        $this->assertSame(0, DB::table('work_orders')->count());

        config(['vegetation.row_preview_advisory.enabled' => false]);
        $this->assertNull(app(RowPlanningReadOnlyPreview::class)->preview($date)['vegetation_advisory']);
    }

    public function test_command_prints_bounded_summary_and_rejects_bad_options(): void
    {
        config(self::VERIFIED_CONFIG);
        $this->references();
        foreach (range(1, 5) as $i) {
            $this->tree(sprintf('%06d', $i), '0,'.(4 + $i));
        }
        $this->tree('', '1');

        $this->artisan('vegetation:row-priority-preview', ['--limit' => 2])
            ->expectsOutputToContain('READ-ONLY')
            ->expectsOutputToContain('ROW_VEGETASI_SPS')
            ->expectsOutputToContain('EXPLICIT_ID_POHON_ONLY')
            ->assertSuccessful();

        $this->artisan('vegetation:row-priority-preview', ['--limit' => 2, '--json' => true])->assertSuccessful();
        $report = app(RowVegetationRiskPreview::class)->preview(30, 2);
        $this->assertCount(2, $report['ranking']['items']);
        $this->assertSame(5, $report['ranking']['eligible_total']);
        $this->assertSame(['000001', '000002'], array_column($report['ranking']['items'], 'id_pohon'));
        $this->assertSame(1, $report['summary']['rejected_rows']);

        $this->artisan('vegetation:row-priority-preview', ['--limit' => 101])->assertFailed();
        $this->artisan('vegetation:row-priority-preview', ['--days' => 400])->assertFailed();
        $this->assertSame(0, DB::table('work_orders')->count());
    }
}
