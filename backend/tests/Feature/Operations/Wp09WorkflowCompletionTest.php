<?php

namespace Tests\Feature\Operations;

use App\Enums\WorkOrderStatus;
use App\Models\ApkukInternalNeed;
use App\Models\AuditLog;
use App\Models\NetworkAsset;
use App\Models\User;
use App\Models\VegetationObservation;
use App\Models\VegetationTree;
use App\Models\WorkOrder;
use App\Models\WorkOrderApkukTarget;
use App\Models\WorkOrderLocationTarget;
use App\Models\WorkOrderReport;
use App\Services\Admin\WorkOrderAnalyticsService;
use App\Services\Apkuk\ApkukNeedPool;
use App\Services\Ml\Validation\MlValidationGate;
use App\Support\InternalAssetSchema;
use App\Support\WorkOrderManagementSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * WP-09: penutupan gap lintas modul (kebutuhan APKUK internal sampai realisasi, pohon internal
 * sebagai target ROW, observasi kondisi oleh TL, relasi aset internal, dashboard tanpa WO uji,
 * gerbang ML tanpa realisasi palsu, peta stream + layer aset internal). SQLite :memory: saja.
 */
final class Wp09WorkflowCompletionTest extends OperationsTestCase
{
    private User $poskoAccount;

    protected function setUp(): void
    {
        parent::setUp();
        InternalAssetSchema::flush();
        WorkOrderManagementSchema::flush();
        DB::table('section_pic_source_rows')->insert([
            'penyulang_raw' => 'REOG', 'pemutus_raw' => 'SEC PUGUNG', 'posko_pic_raw' => 'PUGUNG',
            'source_row_number' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->poskoAccount = $this->fieldAccount($this->poskoTeam, 'posko_wp09');
    }

    protected function tearDown(): void
    {
        InternalAssetSchema::flush();
        WorkOrderManagementSchema::flush();
        parent::tearDown();
    }

    public function test_internal_apkuk_need_realization_follows_field_report_correction_and_reopen_without_double_counting(): void
    {
        $apkuksBefore = DB::table('apkuks')->count();
        $this->web()->post(route('admin.internal-data.needs.store'), [
            'penyulang_id' => $this->penyulang->id, 'no_tiang' => 'F.REOG.000710', 'quantity' => 4,
            'reason' => 'Patroli TL: tiang tanpa APKUK', 'section_name' => 'SEC PUGUNG',
        ])->assertSessionHasNoErrors();
        $need = ApkukInternalNeed::query()->sole();
        $this->assertSame('MENUNGGU_PENUGASAN', $need->realization()['state']);

        $this->web()->post(route('admin.internal-data.needs.work-order.store', $need->id), [
            'posko_id' => $this->posko->id, 'field_team_id' => $this->poskoTeam->id, 'work_date' => '2026-10-28', 'shift_code' => 'A',
        ])->assertSessionHasNoErrors();
        $wo = WorkOrder::query()->sole();
        $this->assertSame(WorkOrder::SOURCE_ADMIN_MANUAL, $wo->source, 'WO dari kebutuhan TL adalah penugasan manual, bukan kuota rutin SYSTEM.');
        $this->assertSame('DALAM_PENGERJAAN', $need->fresh()->realization()['state']);

        // Detail WO menyebut sumber kebutuhan TL, bukan baris SPS.
        $this->web()->get(route('admin.work-orders.show', $wo))->assertOk()
            ->assertSee('kebutuhan APKUK internal TL')->assertSee('data-wo-source-need', false)->assertDontSee('baris apkuks #');

        // Petugas melapor pemasangan sebagian lewat aplikasi; retry dengan client_request_id sama tidak menggandakan.
        $this->report($wo, 'need-siklus-1', ['installed_quantity' => 3])->assertCreated();
        $this->report($wo, 'need-siklus-1', ['installed_quantity' => 3])->assertCreated();
        $this->assertSame(1, WorkOrderReport::query()->where('work_order_id', $wo->id)->count());
        $real = $need->fresh()->realization();
        $this->assertSame(['TEREALISASI_SEBAGIAN', 3, 1], [$real['state'], $real['installed'], $real['remaining']]);
        $this->assertSame(0, app(ApkukNeedPool::class)->evaluate()['eligible'], 'Kebutuhan yang sudah dikerjakan tidak kembali ke kolam.');

        // Koreksi TL atas jumlah terpasang langsung tercermin, tanpa versi ganda.
        $report = WorkOrderReport::query()->where('work_order_id', $wo->id)->sole();
        $this->web()->from(route('admin.work-orders.show', $wo))->post(route('admin.work-orders.reports.correct', [$wo, $report]), ['installed_quantity' => 4, 'reason' => 'Salah input jumlah'])->assertSessionHasNoErrors();
        $real = $need->fresh()->realization();
        $this->assertSame(['TEREALISASI', 4, 0], [$real['state'], $real['installed'], $real['remaining']]);

        // Buka kembali: siklus baru, tiang kembali terkunci, kebutuhan tetap satu dan tidak masuk kolam.
        $this->web()->from(route('admin.work-orders.show', $wo))->post(route('admin.work-orders.reopen', $wo), ['work_date' => '2026-10-28', 'shift_code' => 'A', 'reason' => 'Ternyata belum lengkap'])->assertSessionHasNoErrors();
        $this->assertSame('DALAM_PENGERJAAN', $need->fresh()->realization()['state']);
        $this->web()->post(route('admin.internal-data.needs.store'), [
            'penyulang_id' => $this->penyulang->id, 'no_tiang' => 'F.REOG.000710', 'quantity' => 1, 'reason' => 'Coba catat ulang',
        ])->assertSessionHasErrors('no_tiang');
        $this->report($wo, 'need-siklus-2', ['installed_quantity' => 4])->assertCreated();
        $this->assertSame('TEREALISASI', $need->fresh()->realization()['state']);
        $this->assertSame(1, WorkOrder::query()->where('status', WorkOrderStatus::Selesai->value)->count(), 'Reopen tidak menghitung WO selesai ganda.');
        $this->assertSame(1, ApkukInternalNeed::query()->count());
        $this->assertSame($apkuksBefore, DB::table('apkuks')->count(), 'Tanpa baris SPS.');

        $this->web()->get(route('admin.internal-data.index', ['tab' => 'apkuk']))->assertOk()->assertSee('data-need-realization="TEREALISASI"', false);
        $csv = $this->web()->get(route('admin.internal-data.export', ['dataset' => 'apkuk-needs', 'from' => '2026-10-01', 'to' => '2026-10-31']))->assertOk()->streamedContent();
        $this->assertStringContainsString('realisasi', $csv);
        $this->assertStringContainsString('TEREALISASI', $csv);
    }

    public function test_cancelled_need_work_order_is_reported_and_tl_can_record_a_new_need(): void
    {
        $this->web()->post(route('admin.internal-data.needs.store'), [
            'penyulang_id' => $this->penyulang->id, 'no_tiang' => 'F.REOG.000720', 'quantity' => 2, 'reason' => 'Patroli TL', 'section_name' => 'SEC PUGUNG',
        ])->assertSessionHasNoErrors();
        $need = ApkukInternalNeed::query()->sole();
        $this->web()->post(route('admin.internal-data.needs.work-order.store', $need->id), [
            'posko_id' => $this->posko->id, 'work_date' => '2026-10-28', 'shift_code' => 'A',
        ])->assertSessionHasNoErrors();
        $wo = WorkOrder::query()->sole();
        $this->web()->post(route('admin.work-orders.cancel', $wo), ['cancel_reason' => 'Akses jalan tertutup banjir'])->assertSessionHasNoErrors();
        $this->assertSame(WorkOrderStatus::Dibatalkan, $wo->fresh()->status);
        $this->assertSame('WO_DIBATALKAN', $need->fresh()->realization()['state']);
        $this->assertNull(WorkOrderApkukTarget::query()->where('work_order_id', $wo->id)->value('active_target_key'));

        $this->web()->post(route('admin.internal-data.needs.store'), [
            'penyulang_id' => $this->penyulang->id, 'no_tiang' => 'F.REOG.000720', 'quantity' => 2, 'reason' => 'Dicatat ulang setelah WO batal', 'section_name' => 'SEC PUGUNG',
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, ApkukInternalNeed::query()->count());
        $this->assertSame(1, app(ApkukNeedPool::class)->evaluate()['eligible']);
    }

    public function test_internal_tree_can_be_row_target_sharing_identity_with_sps_and_tl_records_condition_observations(): void
    {
        $tree = VegetationTree::create(['id_pohon' => 'PH-INT-01', 'penyulang_id' => $this->penyulang->id, 'label' => 'Mangga', 'no_tiang_terdekat' => 'F.REOG.000123', 'latitude' => -5.21, 'longitude' => 105.71, 'origin' => VegetationTree::ORIGIN_INTERNAL, 'is_active' => true]);
        $spsSame = $this->vegetation(['id_pohon_raw' => 'PH-INT-01']);

        $this->web()->get(route('admin.team-work-orders.create', ['team' => 'row', 'source' => 'internal', 'penyulang_id' => $this->penyulang->id]))
            ->assertOk()->assertSee('Identitas pohon internal TL')->assertSee('PH-INT-01');
        $payload = ['work_type' => WorkOrder::TYPE_PANGKAS, 'penyulang_id' => $this->penyulang->id, 'field_team_id' => $this->rowTeam->id, 'work_date' => '2026-10-28', 'due_date' => '2026-10-30'];
        $this->web()->post(route('admin.team-work-orders.store', 'row'), $payload + ['vegetation_tree_id' => $tree->id, 'target_ref' => 'PH-INT-01'])->assertSessionHasNoErrors();
        $target = WorkOrderLocationTarget::query()->sole();
        $this->assertSame(['VEGETASI', 'POHON:PH-INT-01', 'POHON_INTERNAL'], [$target->target_type, $target->target_key, $target->snapshot['origin']]);

        // Pohon yang sama lewat baris SPS ditolak karena kunci target aktif yang sama.
        $this->web()->post(route('admin.team-work-orders.store', 'row'), $payload + ['target_id' => $spsSame, 'target_ref' => 'PH-INT-01'])->assertSessionHasErrors();
        $this->assertSame(1, WorkOrder::query()->count());
        // HARSUS tidak boleh memakai pohon internal; ID yang ambigu lintas penyulang tidak disatukan.
        $this->web()->post(route('admin.team-work-orders.store', 'harsus'), ['work_type' => WorkOrder::TYPE_PEKERJAAN_KHUSUS, 'penyulang_id' => $this->penyulang->id, 'work_date' => '2026-10-28', 'due_date' => '2026-10-30', 'vegetation_tree_id' => $tree->id])->assertSessionHasErrors('vegetation_tree_id');
        $ambiguous = VegetationTree::create(['id_pohon' => 'PH-INT-02', 'penyulang_id' => $this->penyulang->id, 'origin' => VegetationTree::ORIGIN_INTERNAL, 'is_active' => true]);
        $this->vegetation(['id_pohon_raw' => 'PH-INT-02', 'penyulang_raw' => 'JAIPONG']);
        $this->web()->post(route('admin.team-work-orders.store', 'row'), $payload + ['vegetation_tree_id' => $ambiguous->id])->assertSessionHasErrors('vegetation_tree_id');

        // Observasi kondisi oleh TL: append-only, teratribusi, tanpa klasifikasi risiko, tanpa WO.
        $woCount = WorkOrder::query()->count();
        $this->web()->get(route('admin.vegetation-observations.index', ['id_pohon' => 'PH-INT-01']))->assertOk()->assertSee('data-tl-observation-form', false);
        $observe = fn (array $data) => $this->web()->post(route('admin.vegetation-observations.store'), $data + ['id_pohon' => 'PH-INT-01', 'observed_at' => '2026-10-28T08:15', 'condition_note' => 'Dahan mendekati JTM']);
        $observe(['distance_value' => '1,5'])->assertSessionHasErrors();
        $observe(['observed_at' => '2026-10-29T08:15'])->assertSessionHasErrors('observed_at');
        $observe(['id_pohon' => 'PH-TIDAK-ADA'])->assertSessionHasErrors('id_pohon');
        $observe(['distance_value' => '1,5', 'distance_unit' => 'M'])->assertSessionHasNoErrors();
        $observe(['condition_note' => 'Sudah dipangkas sebagian'])->assertSessionHasNoErrors();
        [$first, $second] = VegetationObservation::query()->where('id_pohon', 'PH-INT-01')->orderBy('created_at')->orderBy('id')->get()->sortBy(fn ($o) => $o->previous_observation_id === null ? 0 : 1)->values()->all();
        $this->assertSame([VegetationObservation::SOURCE_TL, VegetationObservation::VALIDATION_TERVALIDASI, '1.5', 'M'], [$first->source, $first->validationState(), $first->distance_raw === null ? null : str_replace(',', '.', $first->distance_raw), $first->distance_unit]);
        $this->assertSame('SPS_RAW', $first->previous_snapshot['origin']);
        $this->assertSame($first->id, $second->previous_observation_id);
        $this->assertSame($woCount, WorkOrder::query()->count());
        $this->assertSame(2, AuditLog::query()->where('entity_type', 'vegetation_observation')->count());
        $this->web()->get(route('admin.vegetation-observations.index', ['id_pohon' => 'PH-INT-01']))->assertOk()->assertSee('Dicatat TL Teknik');
        $this->web()->get(route('admin.internal-data.asset', ['id_pohon' => 'PH-INT-01']))->assertOk()->assertSee($target->workOrder->code);

        $field = $this->fieldAccount($this->rowTeam, 'row_wp09');
        $this->app['auth']->forgetGuards();
        $this->actingAs($field)->post(route('admin.vegetation-observations.store'), ['id_pohon' => 'PH-INT-01', 'observed_at' => '2026-10-28T08:15', 'condition_note' => 'Coba dari akun lapangan'])->assertForbidden();
    }

    public function test_internal_asset_relations_show_harsus_history_and_map_streams_internal_asset_layer(): void
    {
        $pole = NetworkAsset::create(['asset_type' => 'TIANG_TM', 'asset_code' => 'T.REOG.501', 'penyulang_id' => $this->penyulang->id, 'latitude' => -5.21, 'longitude' => 105.71, 'origin' => NetworkAsset::ORIGIN_INTERNAL, 'is_active' => true]);
        NetworkAsset::create(['asset_type' => 'GARDU', 'asset_code' => 'GD-TANPA-KOORDINAT', 'penyulang_id' => $this->penyulang->id, 'origin' => NetworkAsset::ORIGIN_INTERNAL, 'is_active' => true]);
        $this->web()->post(route('admin.team-work-orders.store', 'harsus'), ['work_type' => WorkOrder::TYPE_PEKERJAAN_KHUSUS, 'penyulang_id' => $this->penyulang->id, 'field_team_id' => $this->harsusTeam->id, 'work_date' => '2026-10-28', 'due_date' => '2026-10-30', 'network_asset_id' => $pole->id])->assertSessionHasNoErrors();
        $wo = WorkOrder::query()->sole();

        $this->web()->get(route('admin.internal-data.asset', ['no_tiang' => 'T.REOG.501']))->assertOk()
            ->assertSee('WO pada aset internal (HARSUS)')->assertSee($wo->code);

        $response = $this->web()->get(route('admin.maps.data'))->assertOk();
        $this->assertInstanceOf(StreamedResponse::class, $response->baseResponse);
        $response->assertJsonPath('assets_internal.0.code', 'T.REOG.501')
            ->assertJsonPath('assets_internal.0.detail_url', '/admin/data-internal/aset?no_tiang=T.REOG.501')
            ->assertJsonPath('meta.asset_internal_mapped', 1)
            ->assertJsonPath('meta.asset_internal_unmapped', 1);
        $this->web()->get(route('admin.maps.index'))->assertOk()->assertSee('id="maps-layer-internal-asset" type="checkbox" class', false)->assertDontSee('id="maps-layer-internal-asset" type="checkbox" checked', false);
    }

    public function test_dashboard_separates_integration_test_work_orders_and_lists_tl_queues(): void
    {
        $real = $this->createApkukWorkOrder($this->apkuk());
        $test = $this->createApkukWorkOrder($this->apkuk());
        $test->forceFill(['notes' => 'UJI INTEGRASI 10/12/2026 â€” simulasi, BUKAN pekerjaan lapangan nyata.'])->save();
        $this->travelTo(now()->addDays(3));

        $this->web()->getJson(route('admin.dashboard'))->assertOk()
            ->assertJsonPath('kpis.terlambat', 1)
            ->assertJsonPath('kpis.active', 1)
            ->assertJsonPath('kpis.test_active', 1)
            ->assertJsonPath('kpis.test_overdue', 1)
            ->assertJsonPath('queue.p0_waiting_acc', 0);
        $this->web()->get(route('admin.dashboard'))->assertOk()
            ->assertSee('data-tl-queue', false)->assertSee('data-test-work-orders="1"', false)
            ->assertSee('data-queue-item="incidents_waiting_validation"', false)
            ->assertSee(route('admin.p0.index', ['stage' => 'MENUNGGU_ACC']), false);
        $this->assertNotNull($real->fresh());

        $stats = app(WorkOrderAnalyticsService::class)->summarize(['from' => '2026-10-01', 'to' => '2026-11-30']);
        $this->assertSame([1, 1], [$stats['performance']['total'], $stats['test_excluded']]);
        $this->web()->get(route('admin.analytics.index', ['from' => '2026-10-01', 'to' => '2026-11-30']))->assertOk()->assertSee('data-analytics-test-excluded="1"', false);
    }

    public function test_ml_gate_counts_only_physical_completions_and_navigation_marks_subpages_active(): void
    {
        $done = $this->createApkukWorkOrder($this->apkuk());
        $done->forceFill(['status' => WorkOrderStatus::Selesai, 'completed_at' => now()])->save();
        $forwarded = $this->createApkukWorkOrder($this->apkuk());
        $forwarded->forceFill(['status' => WorkOrderStatus::SelesaiDiteruskan, 'completed_at' => now()])->save();
        $test = $this->createApkukWorkOrder($this->apkuk());
        $test->forceFill(['status' => WorkOrderStatus::Selesai, 'completed_at' => now(), 'notes' => 'UJI INTEGRASI simulasi'])->save();

        $work = app(MlValidationGate::class)->evaluate(storage_path())['criteria']['maintenance_history']['evidence'];
        $this->assertSame([1, 1, 1], [$work['completed_total'], $work['forwarded_excluded'], $work['test_excluded']]);

        $this->assertActiveMenu($this->web()->get(route('admin.team-work-orders.create', 'row')), 'ROW');
        $this->assertActiveMenu($this->web()->get(route('admin.team-work-orders.create', 'harsus')), 'HARSUS');
        $this->assertActiveMenu($this->web()->get(route('admin.work-orders.index')), 'POSKO');
        $this->assertActiveMenu($this->web()->get(route('admin.inspeksi.candidates')), 'INSPEKSI');
        $this->assertActiveMenu($this->web()->get(route('admin.vegetation-observations.index')), 'ROW');
    }

    private function assertActiveMenu(TestResponse $response, string $label): void
    {
        $html = $response->assertOk()->getContent();
        preg_match('/<a [^>]*title="'.preg_quote($label, '/').'"[^>]*>/', $html, $anchor);
        $this->assertStringContainsString('aria-current="page"', $anchor[0] ?? '', "Menu {$label} harus aktif: ".($anchor[0] ?? 'tidak ditemukan'));
    }

    private function web(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->flushHeaders()->actingAs($this->admin);
    }

    private function report(WorkOrder $wo, string $key, array $override = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$this->poskoAccount->createToken('HP', ['field'])->plainTextToken)->withHeader('Accept', 'application/json')
            ->post("/api/v1/mobile/work-orders/{$wo->id}/reports", array_merge([
                'client_request_id' => $key, 'report_type' => WorkOrderReport::TYPE_PEMASANGAN_SELESAI, 'installed_quantity' => 2, 'notes' => 'APKUK dipasang',
                'latitude' => -5.2001, 'longitude' => 105.7001, 'personnel_ids' => [$this->poskoPerson->id],
                'photos_before' => [$this->photo('before.jpg')], 'photos_after' => [$this->photo('after.jpg')],
            ], $override), ['Accept' => 'application/json']);
    }
}
