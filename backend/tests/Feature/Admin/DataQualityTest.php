<?php

namespace Tests\Feature\Admin;

use App\Enums\WorkOrderStatus;
use App\Models\Penyulang;
use App\Models\Posko;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Apkuk\Generation\ApkukShiftGenerator;
use App\Services\Apkuk\SectionAliasRegistry;
use App\Services\Apkuk\SectionPoskoMap;
use App\Services\ApkukCandidateService;
use App\Services\DataQuality\ApkukDataQuality;
use App\Services\DataQuality\VegetationDataQuality;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Operations\OperationsTestCase;

/**
 * Admin → Kualitas Data (Sprint 08): klasifikasi APKUK, simulasi alias Section baca saja, dan
 * kualitas data vegetasi. Semua data sintetis; halaman tidak boleh menulis apa pun.
 */
class DataQualityTest extends OperationsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['section_aliases.aliases' => [[
            'penyulang' => 'REOG', 'alias' => 'REC UJI', 'canonical' => 'RECLOSER UJI', 'status' => 'USULAN',
            'provenance' => ['Bukti sintetis untuk pengujian'], 'approval' => null,
        ]]]);
        Posko::create(['kode_posko' => 'JABUNG', 'nama_posko' => 'JABUNG']);
        foreach ([['SEC 1', 'PUGUNG'], ['RECLOSER UJI', 'JABUNG']] as $i => [$section, $posko]) {
            DB::table('section_pic_source_rows')->insert(['penyulang_raw' => 'REOG', 'pemutus_raw' => $section, 'posko_pic_raw' => $posko,
                'source_row_number' => $i + 2, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** @param  array<string, string>  $query */
    private function page(array $query = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->admin)->get(route('admin.data-quality.index', $query));
    }

    /** @return array<int, array<string, mixed>> */
    private function classified(): array
    {
        return (new ApkukDataQuality)->classify(app(ApkukCandidateService::class)->evaluate(), SectionPoskoMap::load(), ApkukDataQuality::simulatedMap());
    }

    private function writes(callable $fn): array
    {
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|create|drop|alter)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        $fn();

        return $writes;
    }

    public function test_only_admin_can_open_the_page(): void
    {
        auth()->logout();
        $this->get(route('admin.data-quality.index'))->assertRedirect(route('login'));
        $this->page([], $this->fieldAccount($this->poskoTeam, 'posko_hp'))->assertForbidden();
        $this->page()->assertOk()->assertSee('Kualitas Data Operasional');
    }

    public function test_stat_card_formats_raw_numbers_once_and_preserves_numeric_text(): void
    {
        $integer = view('components.admin.stat-card', ['label' => 'Laporan', 'value' => 4731])->render();
        $decimal = view('components.admin.stat-card', ['label' => 'Rasio', 'value' => 12.5])->render();
        $formattedText = view('components.admin.stat-card', ['label' => 'Tampilan', 'value' => '4.731'])->render();

        $this->assertStringContainsString('4.731', $integer);
        $this->assertStringContainsString('12,5', $decimal);
        $this->assertStringContainsString('4.731', $formattedText);
        $this->assertStringNotContainsString('4.731,0', $formattedText);
    }

    public function test_apkuk_rows_are_classified_without_treating_need_zero_as_a_definite_error(): void
    {
        $eligible = $this->apkuk(['no_tiang' => 'T-ELIGIBLE']);
        $held = $this->apkuk(['no_tiang' => 'T-HELD', 'section' => 'SECTION ASING']);
        $alias = $this->apkuk(['no_tiang' => 'T-ALIAS', 'section' => 'REC UJI']);
        $needZero = $this->apkuk(['no_tiang' => 'T-NOL', 'kurang_bh' => 0]);
        $conflict = $this->apkuk(['no_tiang' => 'T-KONFLIK', 'status' => 'SELESAI', 'kurang_bh' => 2]);
        $bound = $this->apkuk(['no_tiang' => 'T-WO']);
        $this->createApkukWorkOrder($bound);

        $rows = collect($this->classified())->keyBy('apkuk_id');

        $this->assertSame(ApkukDataQuality::ELIGIBLE, $rows[$eligible]['class']);
        $this->assertSame('PUGUNG', $rows[$eligible]['posko']);
        $this->assertSame(ApkukDataQuality::MAPPING_VERIFIED, $rows[$eligible]['mapping_status']);

        $this->assertSame(ApkukDataQuality::HELD_MAPPING, $rows[$held]['class']);
        $this->assertSame(SectionPoskoMap::REASON_SECTION_TIDAK_DIKENAL, $rows[$held]['reason']);
        $this->assertNull($rows[$held]['posko_if_alias_approved']);

        // Alias USULAN: tetap tertahan, POSKO hanya tampil sebagai "bila disahkan".
        $this->assertSame(ApkukDataQuality::HELD_MAPPING, $rows[$alias]['class']);
        $this->assertNull($rows[$alias]['posko']);
        $this->assertSame('JABUNG', $rows[$alias]['posko_if_alias_approved']);
        $this->assertSame(ApkukDataQuality::MAPPING_ALIAS_PROPOSED, $rows[$alias]['mapping_status']);

        $this->assertSame(ApkukDataQuality::NEED_ANOMALY, $rows[$needZero]['class']);
        $this->assertSame('BELUM_EKSEKUSI_KEBUTUHAN_NOL', $rows[$needZero]['anomaly']);
        $this->assertSame(ApkukCandidateService::ISSUE_STATUS_BERTENTANGAN, $rows[$conflict]['anomaly']);

        $this->assertSame(ApkukDataQuality::BOUND_WO, $rows[$bound]['class']);
        $this->assertNotNull($rows[$bound]['active_work_order']);

        $summary = ApkukDataQuality::summarize($rows->values()->all());
        $this->assertSame(3, $summary['eligible_total']); // eligible + 2 tertahan mapping
        $this->assertSame(['PUGUNG' => 1], $summary['eligible_by_posko']);
        $this->assertSame(1, $summary['anomalies_on_latest']['BELUM_EKSEKUSI_KEBUTUHAN_NOL']);
    }

    public function test_apkuk_drill_down_filters_and_paginates_on_the_server(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->apkuk(['no_tiang' => sprintf('T-NOL-%02d', $i), 'kurang_bh' => 0]);
        }
        $this->apkuk(['no_tiang' => 'T-ELIGIBLE']);

        $first = $this->page(['tab' => 'apkuk', 'class' => ApkukDataQuality::NEED_ANOMALY])->assertOk();
        $this->assertSame(30, $first->viewData('paginator')->total());
        $this->assertCount(25, $first->viewData('paginator')->items());
        $first->assertDontSee('T-ELIGIBLE');

        $second = $this->page(['tab' => 'apkuk', 'class' => ApkukDataQuality::NEED_ANOMALY, 'page' => '2'])->assertOk();
        $this->assertCount(5, $second->viewData('paginator')->items());

        $this->assertSame(1, $this->page(['tab' => 'apkuk', 'q' => 't-eligible'])->viewData('paginator')->total());
        $this->assertSame(0, $this->page(['tab' => 'apkuk', 'posko' => 'JABUNG'])->viewData('paginator')->total());

        // Nilai filter tak dikenal diabaikan, bukan error.
        $this->page(['tab' => 'tidak-ada', 'class' => 'X', 'page' => '-3'])->assertOk()->assertViewHas('tab', 'apkuk');
    }

    public function test_mapping_simulation_is_read_only_and_never_activates_the_alias(): void
    {
        $this->apkuk(['no_tiang' => 'T-ALIAS-1', 'section' => 'REC UJI']);
        $this->apkuk(['no_tiang' => 'T-ALIAS-2', 'section' => 'REC UJI']);
        $this->apkuk(['no_tiang' => 'T-ELIGIBLE']);
        $tables = ['work_orders', 'apkuk_shift_allocations', 'apkuk_generation_runs', 'apkuks', 'audit_logs'];
        $before = collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()]);

        $writes = $this->writes(function () use (&$response): void {
            $response = $this->page(['tab' => 'mapping'])->assertOk();
        });

        $this->assertSame([], $writes);
        $this->assertEquals($before, collect($tables)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()]));
        $simulation = $response->viewData('simulation');
        $this->assertTrue($simulation['read_only']);
        $alias = $simulation['aliases'][0];
        $this->assertSame('USULAN', $alias['config_status']);
        $this->assertSame('JABUNG', $alias['proposed_posko']);
        $this->assertSame(2, $alias['held_now']);
        $this->assertSame(2, $alias['released_if_approved']);
        $jabung = collect($simulation['distribution'])->firstWhere('posko', 'JABUNG');
        $this->assertSame(0, $jabung['eligible_now']);
        $this->assertSame(2, $jabung['eligible_if_approved']);
        $this->assertSame(2, $jabung['planned_if_approved']);
        $response->assertDontSee('Setujui')->assertDontSee('section-aliases', false);

        // Registry aplikasi tetap tanpa alias aktif; kandidat tetap tertahan untuk generator.
        $this->assertFalse(app(SectionAliasRegistry::class)->isSimulating());
        $this->assertSame(1, collect($this->classified())->where('class', ApkukDataQuality::ELIGIBLE)->count());
    }

    public function test_mapping_simulation_caps_the_plan_at_free_slots(): void
    {
        for ($i = 0; $i < 9; $i++) {
            $this->apkuk(['no_tiang' => 'T-A-'.$i, 'section' => 'REC UJI']);
        }
        $jabung = collect($this->page(['tab' => 'mapping'])->viewData('simulation')['distribution'])->firstWhere('posko', 'JABUNG');

        $this->assertSame(9, $jabung['eligible_if_approved']);
        $this->assertSame(6, $jabung['free_slots']);
        $this->assertSame(6, $jabung['planned_if_approved']);
    }

    public function test_vegetation_quality_keeps_risk_unknown_and_reports_raw_values_only(): void
    {
        DB::table('asset_source_rows')->insert([
            ['id_aset_raw' => 'TIANG-A', 'penyulang_raw' => 'REOG', 'section_raw' => 'SEC 1', 'source_row_number' => 2, 'created_at' => now(), 'updated_at' => now()],
            ['id_aset_raw' => 'TIANG-B', 'penyulang_raw' => 'REOG', 'section_raw' => null, 'source_row_number' => 3, 'created_at' => now(), 'updated_at' => now()],
            ['id_aset_raw' => 'TIANG-C', 'penyulang_raw' => 'REOG', 'section_raw' => 'SEC 1', 'source_row_number' => 4, 'created_at' => now(), 'updated_at' => now()],
            ['id_aset_raw' => 'TIANG-C', 'penyulang_raw' => 'REOG', 'section_raw' => 'SEC LAIN', 'source_row_number' => 5, 'created_at' => now(), 'updated_at' => now()],
            ['id_aset_raw' => 'TIANG-D', 'penyulang_raw' => 'REOG', 'section_raw' => 'SEC TAK DIKENAL', 'source_row_number' => 6, 'created_at' => now(), 'updated_at' => now()],
        ]);
        foreach (['A' => 'TIANG-A', 'B' => 'TIANG-B', 'C' => 'TIANG-C', 'D' => 'TIANG-D', 'E' => 'TIANG-X'] as $id => $pole) {
            $this->vegetation(['id_pohon_raw' => 'PH-'.$id, 'id_tiang_raw' => $pole, 'kondisi_raw' => 'Baik', 'jarak_aman_raw' => '100',
                'pertumbuhan_pohon_raw' => '1', 'jarak_pohon_saat_ini_raw' => '3,5']);
        }
        $this->vegetation(['id_pohon_raw' => 'PH-A', 'id_tiang_raw' => 'TIANG-A']); // ID ganda

        $report = (new VegetationDataQuality)->report();

        $this->assertSame(6, $report['trees']);
        $this->assertSame(4, $report['unique_ids']);
        $this->assertSame(2, $report['location'][VegetationDataQuality::IDENTITY_DUPLICATE]);
        $this->assertSame(1, $report['location'][VegetationDataQuality::SECTION_NONE]);
        $this->assertSame(1, $report['location'][VegetationDataQuality::SECTION_AMBIGUOUS]);
        $this->assertSame(1, $report['location'][VegetationDataQuality::SECTION_NOT_IN_PIC]);
        $this->assertSame(1, $report['location'][VegetationDataQuality::POLE_UNMATCHED]);
        $this->assertSame(0, $report['location'][VegetationDataQuality::SECTION_PIC_OK]);
        $this->assertSame(5, $report['distance']['jarak_pohon_saat_ini_numeric']);
        $this->assertSame(['100' => 5, '(kosong)' => 1], $report['dt8_observed']['jarak_aman_raw']);

        // Tanpa DT-8 dan referensi terverifikasi: semua UNKNOWN, tidak ada kandidat ROW sah, tidak ada "LOW".
        $this->assertSame(6, $report['risk']['unknown']);
        $this->assertSame(0, $report['risk']['row_candidates_valid']);
        $this->assertSame(['UNKNOWN'], array_values(array_unique(array_column($report['rows'], 'risk'))));
        $this->assertStringNotContainsString('LOW', json_encode($report));
    }

    public function test_vegetation_section_pic_and_pagination_without_sending_all_trees(): void
    {
        DB::table('asset_source_rows')->insert(['id_aset_raw' => 'TIANG-A', 'penyulang_raw' => 'REOG', 'section_raw' => 'SEC 1', 'source_row_number' => 2, 'created_at' => now(), 'updated_at' => now()]);
        for ($i = 0; $i < 30; $i++) {
            $this->vegetation(['id_pohon_raw' => sprintf('PH-%02d', $i), 'id_tiang_raw' => 'TIANG-A']);
        }

        $writes = $this->writes(function () use (&$response): void {
            $response = $this->page(['tab' => 'vegetasi', 'posko' => 'PUGUNG'])->assertOk();
        });

        $this->assertSame([], $writes);
        $this->assertSame(30, $response->viewData('vegetation')['location'][VegetationDataQuality::SECTION_PIC_OK]);
        $this->assertSame(30, $response->viewData('paginator')->total());
        $this->assertCount(25, $response->viewData('paginator')->items());
        $response->assertSee('PH-00')->assertDontSee('PH-29');
        $this->assertSame(0, $this->page(['tab' => 'vegetasi', 'posko' => 'JABUNG'])->viewData('paginator')->total());
    }

    public function test_apkuk_page_writes_nothing(): void
    {
        $this->apkuk(['kurang_bh' => 0]);
        $this->apkuk();
        $writes = $this->writes(fn () => $this->page(['tab' => 'apkuk'])->assertOk());

        $this->assertSame([], $writes);
        $this->assertSame(0, WorkOrder::query()->count());
    }

    public function test_classification_matches_generator_dry_run(): void
    {
        foreach (range(1, 3) as $i) {
            $this->apkuk(['no_tiang' => 'T-OK-'.$i]);
        }
        $this->apkuk(['no_tiang' => 'T-HELD', 'section' => 'SECTION ASING']);
        $this->apkuk(['no_tiang' => 'T-ALIAS', 'section' => 'REC UJI']);
        $this->apkuk(['no_tiang' => 'T-NOL', 'kurang_bh' => 0]);

        $dry = app(ApkukShiftGenerator::class)->dryRun('2026-10-28', 'A');
        $summary = ApkukDataQuality::summarize($this->classified());

        $this->assertSame(collect($dry['summary'])->mapWithKeys(fn ($r) => [$r['posko'] => $r['eligible_candidates']])->filter()->all(), $summary['eligible_by_posko']);
        $this->assertSame(count($dry['held']), $summary['by_class'][ApkukDataQuality::HELD_MAPPING] + $summary['by_class'][ApkukDataQuality::HELD_CONFLICT]);
        $this->assertSame($dry['breakdown']['eligible'], $summary['eligible_total']);
    }

    public function test_vegetation_ownership_requires_matching_unique_pole_penyulang(): void
    {
        Penyulang::create(['kode_penyulang' => 'KECAK', 'nama_penyulang' => 'KECAK']);
        DB::table('asset_source_rows')->insert([
            ['id_aset_raw' => 'TIANG-K', 'penyulang_raw' => 'KECAK', 'section_raw' => 'SEC 1', 'source_row_number' => 2, 'created_at' => now(), 'updated_at' => now()],
            ['id_aset_raw' => 'TIANG-2', 'penyulang_raw' => 'REOG', 'section_raw' => 'SEC 1', 'source_row_number' => 3, 'created_at' => now(), 'updated_at' => now()],
            ['id_aset_raw' => 'TIANG-2', 'penyulang_raw' => 'KECAK', 'section_raw' => 'SEC 1', 'source_row_number' => 4, 'created_at' => now(), 'updated_at' => now()],
            ['id_aset_raw' => 'TIANG-OK', 'penyulang_raw' => 'REOG', 'section_raw' => 'SEC 1', 'source_row_number' => 5, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->vegetation(['id_pohon_raw' => 'PH-K', 'id_tiang_raw' => 'TIANG-K']);   // pohon REOG, tiang KECAK
        $this->vegetation(['id_pohon_raw' => 'PH-2', 'id_tiang_raw' => 'TIANG-2']);   // tiang di dua penyulang
        $this->vegetation(['id_pohon_raw' => 'PH-OK', 'id_tiang_raw' => 'TIANG-OK']);

        $report = (new VegetationDataQuality)->report();

        $this->assertSame(2, $report['location'][VegetationDataQuality::POLE_PENYULANG_MISMATCH]);
        $this->assertSame(1, $report['location'][VegetationDataQuality::SECTION_PIC_OK]);
        $this->assertSame(['asset_ids' => 3, 'asset_ids_with_multiple_rows' => 1, 'asset_ids_with_multiple_penyulang' => 1], $report['identity']);
        $rows = collect($report['rows'])->keyBy('id_pohon');
        $this->assertNull($rows['PH-K']['posko_pic'], 'POSKO tidak boleh diturunkan dari tiang penyulang lain.');
        $this->assertSame('PUGUNG', $rows['PH-OK']['posko_pic']);
    }

    public function test_vegetation_keeps_only_the_requested_page_and_summary_stays_complete(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->vegetation(['id_pohon_raw' => sprintf('PH-%02d', $i), 'id_tiang_raw' => 'TIDAK-ADA']);
        }

        $report = (new VegetationDataQuality)->report([], 2, 10);

        $this->assertCount(10, $report['rows']);
        $this->assertSame('PH-10', $report['rows'][0]['id_pohon']);
        $this->assertSame(30, $report['rows_total']);
        $this->assertSame(30, $report['location'][VegetationDataQuality::POLE_UNMATCHED]);
        $this->assertSame([], (new VegetationDataQuality)->report([], 9, 10)['rows']);
    }

    public function test_cancelled_row_work_order_is_not_counted_as_work(): void
    {
        $tree = $this->vegetation(['id_pohon_raw' => '118258']);
        $this->actingAs($this->admin)->post(route('admin.team-work-orders.store', 'row'), [
            'work_type' => WorkOrder::TYPE_RABAS, 'penyulang_id' => $this->penyulang->id, 'target_id' => $tree, 'target_ref' => '118258',
            'work_date' => '2026-10-28', 'due_date' => '2026-10-30',
        ])->assertSessionHasNoErrors();
        $wo = WorkOrder::query()->sole();

        $active = (new VegetationDataQuality)->report()['row_work'];
        $this->assertSame([1, 0, 0], [$active['work_orders_active'], $active['work_orders_completed'], $active['work_orders_cancelled']]);
        $this->assertSame(1, $active['trees_with_active_row_work_order']);

        $wo->forceFill(['status' => WorkOrderStatus::Dibatalkan])->save();
        $cancelled = (new VegetationDataQuality)->report()['row_work'];
        $this->assertSame([0, 0, 1], [$cancelled['work_orders_active'], $cancelled['work_orders_completed'], $cancelled['work_orders_cancelled']]);
        $this->assertSame(0, $cancelled['trees_with_active_row_work_order']);
    }
}
