<?php

namespace Tests\Feature\Operations;

use App\Models\ApkukInternalNeed;
use App\Models\AuditLog;
use App\Models\NetworkAsset;
use App\Models\WorkOrder;
use App\Models\WorkOrderApkukTarget;
use App\Models\WorkOrderLocationTarget;
use App\Services\Apkuk\ApkukNeedPool;
use App\Services\Apkuk\Generation\ApkukShiftGenerator;
use App\Support\InternalAssetSchema;
use Illuminate\Support\Facades\DB;
use ZipArchive;

/**
 * Penutupan gap WP-06/WP-07: registri aset jaringan internal (provenance, identitas stabil),
 * kebutuhan APKUK yang dicatat TL tanpa SPS (pool, generator pratinjau, WO manual, cegah hitung
 * ganda), dan format ekspor Excel/cetak. SQLite :memory: saja.
 */
final class InternalAssetApkukNeedTest extends OperationsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        InternalAssetSchema::flush();
        config(['sps_sync.scheduler_enabled' => false]);
        DB::table('section_pic_source_rows')->insert([
            'penyulang_raw' => 'REOG', 'pemutus_raw' => 'SEC PUGUNG', 'posko_pic_raw' => 'PUGUNG',
            'source_row_number' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        InternalAssetSchema::flush();
        parent::tearDown();
    }

    public function test_network_asset_registry_records_provenance_rejects_conflicts_and_never_edits_sync_data(): void
    {
        $keypoint = $this->keypoint(['nama' => 'FCO REOG 07']);
        $this->keypoint(['nama' => 'FCO GANDA']);
        $this->keypoint(['nama' => 'FCO GANDA', 'penyulang' => 'REOG']);
        $this->keypoint(['nama' => 'FCO JAIPONG 01', 'penyulang' => 'JAIPONG']);
        $keypointsBefore = DB::table('keypoints')->orderBy('id')->get()->toJson();

        $store = fn (array $data) => $this->actingAs($this->admin)->post(route('admin.internal-data.store', 'aset'), $data + ['penyulang_id' => $this->penyulang->id, 'is_active' => 1, 'reason' => 'Pendataan TL']);

        $store(['asset_type' => 'TIANG_TM', 'asset_code' => ' t.reog.99 '])->assertSessionHasNoErrors();
        $pole = NetworkAsset::query()->where('asset_code', 'T.REOG.99')->sole();
        $this->assertSame(NetworkAsset::ORIGIN_INTERNAL, $pole->origin);
        $this->assertNull($pole->source_ref);
        $this->assertSame('ASET:TIANG_TM:T.REOG.99', $pole->targetKey());

        $store(['asset_type' => 'FCO', 'asset_code' => 'FCO REOG 07'])->assertSessionHasNoErrors();
        $fco = NetworkAsset::query()->where('asset_code', 'FCO REOG 07')->sole();
        $this->assertSame([NetworkAsset::ORIGIN_SPS_REF, 'keypoints', (string) $keypoint], [$fco->origin, $fco->source_table, $fco->source_ref]);
        $this->assertSame('KEYPOINT:'.$keypoint, $fco->targetKey(), 'Satu identitas target dengan keypoint SPS.');

        $store(['asset_type' => 'TIANG_TM', 'asset_code' => 'T.REOG.99'])->assertSessionHasErrors('asset_code');
        $store(['asset_type' => 'FCO', 'asset_code' => 'FCO GANDA'])->assertSessionHasErrors('asset_code');
        $store(['asset_type' => 'FCO', 'asset_code' => 'FCO JAIPONG 01'])->assertSessionHasErrors('penyulang_id');
        $store(['asset_type' => 'GARDU', 'asset_code' => 'GD-1', 'latitude' => -5.2])->assertSessionHasErrors('latitude');
        $store(['asset_type' => 'GARDU', 'asset_code' => 'GD-1', 'latitude' => 10, 'longitude' => 10])->assertSessionHasErrors('latitude');
        $this->assertSame($keypointsBefore, DB::table('keypoints')->orderBy('id')->get()->toJson(), 'Data sinkronisasi tidak diubah.');
        $this->assertSame(2, AuditLog::query()->where('entity_type', 'network_asset')->where('action', AuditLog::ACTION_CREATED)->count());

        // Aset internal dipakai WO HARSUS → identitas terkunci, tidak dapat dihapus.
        $payload = ['work_type' => WorkOrder::TYPE_PEKERJAAN_KHUSUS, 'penyulang_id' => $this->penyulang->id, 'field_team_id' => $this->harsusTeam->id, 'work_date' => '2026-10-28', 'due_date' => '2026-10-30'];
        $this->actingAs($this->admin)->get(route('admin.team-work-orders.create', ['team' => 'harsus', 'penyulang_id' => $this->penyulang->id, 'source' => 'internal']))
            ->assertOk()->assertSee('T.REOG.99');
        $this->actingAs($this->admin)->post(route('admin.team-work-orders.store', 'harsus'), $payload + ['network_asset_id' => $pole->id])->assertSessionHasNoErrors();
        $wo = WorkOrder::query()->sole();
        $this->assertSame(WorkOrderLocationTarget::TYPE_ASET_INTERNAL, $wo->locationTarget->target_type);
        $this->assertSame('ASET:TIANG_TM:T.REOG.99', $wo->locationTarget->target_key);

        $this->actingAs($this->admin)->put(route('admin.internal-data.update', ['aset', $pole->id]), ['asset_type' => 'TIANG_TM', 'asset_code' => 'T.REOG.100', 'penyulang_id' => $this->penyulang->id, 'is_active' => 1])->assertSessionHasErrors('asset_code');
        $this->actingAs($this->admin)->delete(route('admin.internal-data.destroy', ['aset', $pole->id]), ['reason' => 'salah input'])->assertSessionHasErrors('delete');
        $this->assertNotNull(NetworkAsset::query()->find($pole->id));

        // Aset internal yang merujuk keypoint memakai kunci yang sama → tidak ada WO aktif ganda lintas sumber.
        $this->actingAs($this->admin)->post(route('admin.team-work-orders.store', 'harsus'), $payload + ['target_id' => $keypoint])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('admin.team-work-orders.store', 'harsus'), $payload + ['network_asset_id' => $fco->id])->assertSessionHasErrors('target');
        $this->assertSame(2, WorkOrder::query()->count());

        // WO non-HARSUS tidak dapat memakai aset internal.
        $this->actingAs($this->admin)->post(route('admin.team-work-orders.store', 'row'), ['work_type' => WorkOrder::ROW_WORK_TYPES[0]] + $payload + ['network_asset_id' => $pole->id])->assertSessionHasErrors('network_asset_id');
    }

    public function test_internal_apkuk_need_without_sps_enters_pool_generator_preview_and_manual_work_order_without_double_counting(): void
    {
        $legacy = $this->apkuk(['no_tiang' => 'F.REOG.000500', 'section' => 'SEC PUGUNG']);
        $apkuksBefore = DB::table('apkuks')->orderBy('id')->get()->toJson();
        $base = ['penyulang_id' => $this->penyulang->id, 'quantity' => 4, 'reason' => 'Temuan patroli TL: tiang tanpa APKUK', 'section_name' => 'SEC PUGUNG'];
        $store = fn (array $data) => $this->actingAs($this->admin)->post(route('admin.internal-data.needs.store'), $data + $base);

        $store(['no_tiang' => 'F.REOG.000700', 'quantity' => 0])->assertSessionHasErrors('quantity');
        $store(['no_tiang' => 'F.REOG.000700', 'reason' => 'x'])->assertSessionHasErrors('reason');
        $store(['no_tiang' => 'F.REOG.000700'])->assertSessionHasNoErrors();
        $store(['no_tiang' => 'f.reog.000700'])->assertSessionHasErrors();
        $this->assertSame(1, ApkukInternalNeed::query()->count(), 'Satu kebutuhan terbuka per tiang.');

        // Tiang dengan laporan SPS lama yang belum dieksekusi wajib konfirmasi penggantian.
        $store(['no_tiang' => 'F.REOG.000500'])->assertSessionHasErrors('supersede_legacy');
        $store(['no_tiang' => 'F.REOG.000500', 'supersede_legacy' => '1'])->assertSessionHasNoErrors();
        $superseding = ApkukInternalNeed::query()->where('no_tiang', 'F.REOG.000500')->sole();
        $this->assertNotEmpty($superseding->superseded_legacy);
        $this->assertSame($apkuksBefore, DB::table('apkuks')->orderBy('id')->get()->toJson(), 'Tidak ada baris SPS palsu dan laporan lama tidak diubah.');

        $pool = app(ApkukNeedPool::class)->evaluate();
        $this->assertSame(2, $pool['eligible']);
        $this->assertSame(['TL', 'TL'], array_column($pool['by_posko'][$this->posko->id], 'source'));

        // Pratinjau generator (read-only): kebutuhan TL masuk; laporan SPS tiang yang sama tidak direncanakan.
        $woBefore = WorkOrder::query()->count();
        $preview = app(ApkukShiftGenerator::class)->dryRun('2026-10-29', 'A');
        $row = collect($preview['summary'])->firstWhere('posko', 'PUGUNG');
        $planned = collect($row['planned']);
        $this->assertSame(2, $planned->where('source', 'TL')->count());
        $this->assertFalse($planned->contains(fn ($p) => ($p['apkuk_id'] ?? null) === $legacy), 'SPS lama tiang yang sama tidak menjadi WO kedua.');
        $this->assertSame($woBefore, WorkOrder::query()->count(), 'Pratinjau tidak menerbitkan WO.');

        // WO manual dari kebutuhan: tanpa baris apkuks, target menunjuk kebutuhan.
        $need = ApkukInternalNeed::query()->where('no_tiang', 'F.REOG.000700')->sole();
        $this->actingAs($this->admin)->get(route('admin.internal-data.needs.work-order', $need->id))->assertOk()->assertSee('data-need-mapping', false);
        $woPayload = ['posko_id' => $this->posko->id, 'field_team_id' => $this->poskoTeam->id, 'work_date' => '2026-10-29', 'shift_code' => 'A'];
        $this->actingAs($this->admin)->post(route('admin.internal-data.needs.work-order.store', $need->id), $woPayload)->assertSessionHasNoErrors();
        $target = WorkOrderApkukTarget::query()->where('apkuk_internal_need_id', $need->id)->sole();
        $this->assertNull($target->apkuk_id);
        $this->assertSame(WorkOrder::TYPE_PEMASANGAN_APKUK, $target->workOrder->work_type);
        $this->assertSame(ApkukInternalNeed::STATUS_DITUGASKAN, $need->fresh()->status);
        $this->assertSame($target->work_order_id, $need->fresh()->follow_up_work_order_id);
        $this->actingAs($this->admin)->post(route('admin.internal-data.needs.work-order.store', $need->id), $woPayload)->assertSessionHasErrors();
        $this->assertSame(1, WorkOrderApkukTarget::query()->where('apkuk_internal_need_id', $need->id)->count());
        $this->assertSame(1, app(ApkukNeedPool::class)->evaluate()['eligible']);

        // Pembatalan hanya untuk kebutuhan terbuka, beralasan, dan diaudit.
        $this->actingAs($this->admin)->post(route('admin.internal-data.needs.cancel', $need->id), ['cancel_reason' => 'Sudah ditugaskan'])->assertSessionHasErrors();
        $this->actingAs($this->admin)->post(route('admin.internal-data.needs.cancel', $superseding->id), ['cancel_reason' => 'Dibatalkan TL'])->assertSessionHasNoErrors();
        $this->assertSame(ApkukInternalNeed::STATUS_DIBATALKAN, $superseding->fresh()->status);
        $this->assertTrue(AuditLog::query()->where('entity_type', 'apkuk_internal_need')->where('action', AuditLog::ACTION_CLOSED)->exists());
        $this->assertSame($apkuksBefore, DB::table('apkuks')->orderBy('id')->get()->toJson());

        $this->actingAs($this->admin)->get(route('admin.internal-data.index', ['tab' => 'apkuk']))->assertOk()->assertSee('data-apkuk-need', false)->assertSee('F.REOG.000700');

        $field = $this->fieldAccount($this->poskoTeam, 'POSKO_NEED');
        $this->actingAs($field)->post(route('admin.internal-data.needs.store'), $base + ['no_tiang' => 'F.REOG.000900'])->assertForbidden();
    }

    public function test_exports_offer_excel_and_print_formats_and_schema_missing_is_explicit(): void
    {
        $this->actingAs($this->admin)->post(route('admin.internal-data.store', 'aset'), ['asset_type' => 'GARDU', 'asset_code' => 'GD-REOG-1', 'penyulang_id' => $this->penyulang->id, 'is_active' => 1])->assertSessionHasNoErrors();

        $response = $this->actingAs($this->admin)->get(route('admin.internal-data.export', ['dataset' => 'assets', 'format' => 'xlsx']))->assertOk();
        $file = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file) === true);
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $this->assertStringContainsString('GD-REOG-1', $sheet);
        $this->assertStringNotContainsString('password', strtolower($sheet));

        $this->actingAs($this->admin)->get(route('admin.internal-data.export', ['dataset' => 'apkuk-needs', 'format' => 'print']))->assertOk()->assertSee('data-print-table', false);
        $this->actingAs($this->admin)->get(route('admin.internal-data.export', ['dataset' => 'apkuk-needs']))->assertOk();

        InternalAssetSchema::assume(false);
        $this->actingAs($this->admin)->get(route('admin.internal-data.index', ['tab' => 'aset']))->assertOk()->assertSee('data-internal-asset-schema-missing', false);
        $this->actingAs($this->admin)->post(route('admin.internal-data.needs.store'), ['penyulang_id' => $this->penyulang->id, 'no_tiang' => 'F.REOG.1', 'quantity' => 1, 'reason' => 'Uji skema'])->assertSessionHasErrors();
        $this->assertSame(0, ApkukInternalNeed::query()->count());
        $this->assertSame(['by_posko' => [], 'held' => [], 'total' => 0, 'eligible' => 0], app(ApkukNeedPool::class)->evaluate());
    }
}
