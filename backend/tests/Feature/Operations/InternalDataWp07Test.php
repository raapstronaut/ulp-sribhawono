<?php

namespace Tests\Feature\Operations;

use App\Models\AuditLog;
use App\Models\Inspection;
use App\Models\InspectionFinding;
use App\Models\Penyulang;
use App\Models\Posko;
use App\Models\SectionAliasDecision;
use App\Models\VegetationTree;
use App\Models\WorkOrder;
use App\Services\Apkuk\SectionAliasRegistry;
use App\Services\Inspection\InspectionCandidatePool;
use App\Support\DataIndependenceSchema;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * WP-07: master internal (POSKO, penyulang + relasi POSKO, identitas pohon), keputusan alias
 * Section, relasi aset, kualitas data, dan ekspor — tanpa SPS. SQLite :memory:.
 */
final class InternalDataWp07Test extends OperationsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DataIndependenceSchema::flush();
        config(['sps_sync.scheduler_enabled' => false]);
    }

    protected function tearDown(): void
    {
        DataIndependenceSchema::flush();
        parent::tearDown();
    }

    public function test_posko_and_penyulang_crud_with_stable_identity_duplicate_prevention_and_audit(): void
    {
        $this->actingAs($this->admin)->post(route('admin.internal-data.store', 'posko'), ['kode_posko' => 'wayjepara', 'nama_posko' => 'WAY JEPARA', 'is_active' => 1, 'reason' => 'POSKO baru'])
            ->assertRedirect(route('admin.internal-data.index', ['tab' => 'posko']));
        $posko = Posko::query()->where('kode_posko', 'WAYJEPARA')->sole();
        $this->assertTrue((bool) $posko->managed_internally);
        $this->actingAs($this->admin)->post(route('admin.internal-data.store', 'posko'), ['kode_posko' => 'WAYJEPARA', 'nama_posko' => 'Ganda'])->assertSessionHasErrors('kode_posko');

        $this->actingAs($this->admin)->post(route('admin.internal-data.store', 'penyulang'), [
            'kode_penyulang' => 'LEMBU', 'nama_penyulang' => 'LEMBU', 'gardu_induk' => 'GI SRIBHAWONO', 'is_active' => 1,
            'posko_ids' => [$posko->id, $this->posko->id], 'reason' => 'Penyulang baru',
        ])->assertRedirect();
        $penyulang = Penyulang::query()->where('kode_penyulang', 'LEMBU')->sole();
        $this->assertEqualsCanonicalizing([$posko->id, $this->posko->id], $penyulang->poskos()->pluck('poskos.id')->all());
        $this->actingAs($this->admin)->post(route('admin.internal-data.store', 'penyulang'), ['kode_penyulang' => 'LEMBU', 'nama_penyulang' => 'x'])->assertSessionHasErrors('kode_penyulang');
        $this->actingAs($this->admin)->post(route('admin.internal-data.store', 'penyulang'), ['kode_penyulang' => 'X1', 'nama_penyulang' => 'x', 'posko_ids' => ['00000000-0000-0000-0000-000000000000']])->assertSessionHasErrors('posko_ids');

        // Penyulang punya relasi (riwayat) → kode stabil, tidak dapat dihapus, hanya nonaktif.
        $this->actingAs($this->admin)->put(route('admin.internal-data.update', ['penyulang', $penyulang->id]), ['kode_penyulang' => 'LEMBU2', 'nama_penyulang' => 'LEMBU', 'posko_ids' => [$posko->id]])->assertSessionHasErrors('kode_penyulang');
        $this->actingAs($this->admin)->delete(route('admin.internal-data.destroy', ['penyulang', $penyulang->id]), ['reason' => 'tidak dipakai'])->assertSessionHasErrors('delete');
        $this->actingAs($this->admin)->put(route('admin.internal-data.update', ['penyulang', $penyulang->id]), ['kode_penyulang' => 'LEMBU', 'nama_penyulang' => 'LEMBU', 'gardu_induk' => 'GI SRIBHAWONO', 'is_active' => 0, 'posko_ids' => [$posko->id, $this->posko->id], 'reason' => 'Dinonaktifkan'])->assertRedirect();
        $this->assertFalse((bool) $penyulang->fresh()->is_active);
        $this->assertSame(1, Penyulang::query()->where('kode_penyulang', 'LEMBU')->count());

        // Data tanpa riwayat boleh dihapus (beralasan).
        $this->actingAs($this->admin)->post(route('admin.internal-data.store', 'posko'), ['kode_posko' => 'SALAH', 'nama_posko' => 'Salah ketik', 'is_active' => 1]);
        $wrong = Posko::query()->where('kode_posko', 'SALAH')->sole();
        $this->actingAs($this->admin)->delete(route('admin.internal-data.destroy', ['posko', $wrong->id]), ['reason' => 'salah ketik'])->assertRedirect();
        $this->assertNull(Posko::query()->find($wrong->id));
        // POSKO dengan tim (riwayat) tidak dapat dihapus.
        $this->actingAs($this->admin)->delete(route('admin.internal-data.destroy', ['posko', $this->posko->id]), ['reason' => 'coba hapus'])->assertSessionHasErrors('delete');

        $actions = AuditLog::query()->whereIn('entity_type', ['posko', 'penyulang'])->pluck('action')->all();
        $this->assertContains(AuditLog::ACTION_CREATED, $actions);
        $this->assertContains(AuditLog::ACTION_DELETED, $actions);
        $this->assertContains(AuditLog::ACTION_DEACTIVATED, $actions);

        $field = $this->fieldAccount($this->poskoTeam, 'POSKO_WP07');
        $this->actingAs($field)->get(route('admin.internal-data.index'))->assertForbidden();
        $this->actingAs($field)->post(route('admin.internal-data.store', 'posko'), ['kode_posko' => 'X', 'nama_posko' => 'X'])->assertForbidden();
    }

    public function test_tree_identity_is_internal_and_never_edits_raw_sps(): void
    {
        $vegetationId = $this->vegetation(['id_pohon_raw' => 'PH-700', 'jarak_aman_raw' => '3']);
        $raw = (array) DB::table('vegetasi_source_rows')->find($vegetationId);
        $this->actingAs($this->admin)->post(route('admin.internal-data.store', 'pohon'), ['id_pohon' => 'PH-700', 'penyulang_id' => $this->penyulang->id, 'label' => 'Mangga', 'is_active' => 1])->assertRedirect();
        $this->actingAs($this->admin)->post(route('admin.internal-data.store', 'pohon'), ['id_pohon' => 'PH-NEW', 'latitude' => -5.1, 'is_active' => 1])->assertSessionHasErrors('latitude');
        $this->actingAs($this->admin)->post(route('admin.internal-data.store', 'pohon'), ['id_pohon' => 'PH-700', 'is_active' => 1])->assertSessionHasErrors('id_pohon');
        $this->actingAs($this->admin)->post(route('admin.internal-data.store', 'pohon'), ['id_pohon' => 'PH-NEW', 'is_active' => 1])->assertRedirect();

        $this->assertSame(VegetationTree::ORIGIN_SPS_REF, VegetationTree::query()->where('id_pohon', 'PH-700')->value('origin'));
        $this->assertSame(VegetationTree::ORIGIN_INTERNAL, VegetationTree::query()->where('id_pohon', 'PH-NEW')->value('origin'));
        $this->assertSame($raw, (array) DB::table('vegetasi_source_rows')->find($vegetationId), 'Baris SPS mentah tidak berubah.');
        $this->actingAs($this->admin)->get(route('admin.internal-data.index', ['tab' => 'pohon']))->assertOk()->assertSee('PH-700')->assertSee('Ada di SPS (referensi)');
    }

    public function test_alias_decision_requires_reference_is_registered_only_and_does_not_move_active_work_orders(): void
    {
        config(['section_aliases.aliases' => [[
            'penyulang' => 'REOG', 'alias' => 'REC PUGUNG', 'canonical' => 'SEC PUGUNG', 'status' => 'USULAN', 'provenance' => ['uji'], 'approval' => null,
        ]]]);
        DB::table('section_pic_source_rows')->insert(['penyulang_raw' => 'REOG', 'pemutus_raw' => 'SEC PUGUNG', 'posko_pic_raw' => 'PUGUNG', 'source_row_number' => 2, 'created_at' => now(), 'updated_at' => now()]);
        $wo = WorkOrder::create(['code' => 'APKUK-WP07-1', 'team_type' => WorkOrder::TEAM_POSKO, 'work_type' => WorkOrder::TYPE_PEMASANGAN_APKUK, 'source' => WorkOrder::SOURCE_ADMIN_MANUAL, 'status' => 'DITUGASKAN', 'posko_id' => $this->posko->id, 'penyulang_id' => $this->penyulang->id, 'work_date' => '2026-10-28', 'shift_code' => 'A']);
        $state = fn () => collect(app(SectionAliasRegistry::class)->evaluate(['SEC PUGUNG' => ['value' => 'SEC PUGUNG', 'feeders' => ['REOG' => true]]])['entries'])->first()['state'];
        $this->assertSame(SectionAliasRegistry::STATE_USULAN, $state(), 'Alias usulan tidak diterapkan otomatis.');

        $this->actingAs($this->admin)->get(route('admin.internal-data.index', ['tab' => 'alias']))->assertOk()->assertSee('data-alias-decision="NONE"', false);
        $this->actingAs($this->admin)->post(route('admin.internal-data.alias'), ['penyulang' => 'REOG', 'alias' => 'REC PUGUNG', 'canonical' => 'SEC PUGUNG', 'decision' => 'APPROVED', 'reference' => ''])->assertSessionHasErrors('reference');
        $this->actingAs($this->admin)->post(route('admin.internal-data.alias'), ['penyulang' => 'REOG', 'alias' => 'BEBAS', 'canonical' => 'SEC PUGUNG', 'decision' => 'APPROVED', 'reference' => 'ND-1'])->assertSessionHasErrors('alias');
        $this->assertSame(0, SectionAliasDecision::query()->count());

        $this->actingAs($this->admin)->post(route('admin.internal-data.alias'), ['penyulang' => 'REOG', 'alias' => 'REC PUGUNG', 'canonical' => 'SEC PUGUNG', 'decision' => 'APPROVED', 'reference' => 'ND-UJI/2026'])->assertRedirect();
        $this->assertSame(SectionAliasRegistry::STATE_AKTIF, $state());
        $this->assertSame([$this->posko->id, 'DITUGASKAN'], [$wo->fresh()->posko_id, $wo->fresh()->status->value], 'WO aktif tidak dipindah.');

        $this->actingAs($this->admin)->post(route('admin.internal-data.alias'), ['penyulang' => 'REOG', 'alias' => 'REC PUGUNG', 'canonical' => 'SEC PUGUNG', 'decision' => 'REVOKED', 'reference' => 'ND-UJI/2026-b'])->assertRedirect();
        $this->assertSame(SectionAliasRegistry::STATE_USULAN, $state());
        $this->actingAs($this->admin)->post(route('admin.internal-data.alias'), ['penyulang' => 'REOG', 'alias' => 'REC PUGUNG', 'canonical' => 'SEC PUGUNG', 'decision' => 'REJECTED', 'reference' => 'ND-UJI/2026-c'])->assertRedirect();
        $this->assertSame(SectionAliasRegistry::STATE_TIDAK_SAH, $state());

        $this->assertSame(['APPROVED', 'REVOKED', 'REJECTED'], SectionAliasDecision::query()->orderBy('created_at')->orderBy('id')->pluck('decision')->all());
        $this->assertSame(3, AuditLog::query()->where('entity_type', 'section_alias')->count());
        $this->expectException(LogicException::class);
        SectionAliasDecision::query()->first()->forceFill(['reference' => 'ubah'])->save();
    }

    public function test_internal_candidates_work_with_sps_off_and_asset_relations_and_quality_show_unlinked_data(): void
    {
        $this->assertSame(0, DB::table('apkuks')->count());
        $inspection = Inspection::create(['code' => 'INS-WP07-1', 'field_team_id' => $this->inspeksiTeam->id, 'penyulang_id' => $this->penyulang->id, 'section_name' => 'SEC PUGUNG', 'visited_at' => now()->subDay(), 'has_finding' => true, 'source' => Inspection::SOURCE_ADMIN, 'inspection_type' => Inspection::TYPE_REGULAR]);
        $finding = InspectionFinding::create(['inspection_id' => $inspection->id, 'finding_code' => 'POHON_DEKAT', 'description' => 'Kebutuhan APKUK dari TL', 'latitude' => -5.4, 'longitude' => 105.4, 'occurred_at' => now()->subDay(),
            'suggested_team_type' => WorkOrder::TEAM_POSKO, 'apkuk_no_tiang' => 'T.REOG.77', 'apkuk_target_quantity' => 2, 'validation_status' => InspectionFinding::VALIDATION_DISETUJUI]);
        $finding->media()->create(['disk' => 'local', 'storage_path' => 'inspections/wp07.jpg', 'sha256' => str_repeat('b', 64), 'mime_type' => 'image/jpeg', 'size_bytes' => 1, 'capture_source' => 'CAMERA', 'captured_at' => now(), 'uploaded_at' => now()]);
        $this->assertSame('KANDIDAT_TERSEDIA', app(InspectionCandidatePool::class)->classify($finding->fresh(['inspection.penyulang', 'followUpWorkOrder']))['state'], 'Kebutuhan internal tanpa baris SPS.');
        $this->assertSame(0, DB::table('apkuks')->count(), 'Tidak ada baris SPS palsu.');

        DB::table('gangguans')->insert(['id_gangguan' => 'J1729001', 'tanggal_kejadian' => '2026-10-01', 'penyulang' => 'REOG', 'no_tiang' => 't.reog.77', 'sumber_data' => 'PLN_PUSAT', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($this->admin)->get(route('admin.internal-data.asset', ['no_tiang' => 't.reog.77']))->assertOk()
            ->assertSee('INS-WP07-1')->assertSee('J1729001')->assertSee('data-relation-group="WO APKUK (tiang)"', false);

        $page = $this->actingAs($this->admin)->get(route('admin.internal-data.index', ['tab' => 'kualitas']))->assertOk()->assertSee('data-sps-scheduler', false)->assertSee('MATI');
        $quality = $page->viewData('quality');
        $this->assertSame(1, $quality['legacy']['Riwayat gangguan SPS']);
        $this->assertSame(0, $quality['incomplete']['Temuan INSPEKSI tanpa keypoint maupun koordinat']);
        $this->assertSame(0, $quality['incomplete']['POSKO aktif tanpa tim POSKO aktif']);
        $this->assertSame(0, $quality['incomplete']['Penyulang aktif tanpa relasi POSKO'] - Penyulang::query()->where('is_active', true)->doesntHave('poskos')->count());
    }

    public function test_exports_follow_filters_and_contain_no_credentials(): void
    {
        WorkOrder::create(['code' => 'ROW-IN', 'team_type' => WorkOrder::TEAM_ROW, 'work_type' => WorkOrder::TYPE_PANGKAS, 'source' => WorkOrder::SOURCE_ADMIN_MANUAL, 'status' => 'DITUGASKAN', 'penyulang_id' => $this->penyulang->id, 'field_team_id' => $this->rowTeam->id, 'work_date' => '2026-10-20']);
        WorkOrder::create(['code' => 'ROW-OUT', 'team_type' => WorkOrder::TEAM_ROW, 'work_type' => WorkOrder::TYPE_PANGKAS, 'source' => WorkOrder::SOURCE_ADMIN_MANUAL, 'status' => 'DITUGASKAN', 'penyulang_id' => $this->penyulang->id, 'work_date' => '2026-09-01']);
        $csv = $this->actingAs($this->admin)->get(route('admin.internal-data.export', ['work-orders', 'from' => '2026-10-01', 'to' => '2026-10-31']))->assertOk()->streamedContent();
        $this->assertStringContainsString('ROW-IN', $csv);
        $this->assertStringNotContainsString('ROW-OUT', $csv);
        $team = $this->actingAs($this->admin)->get(route('admin.internal-data.export', ['team-history', 'from' => '2026-01-01', 'to' => '2026-12-31', 'field_team_id' => $this->rowTeam->id]))->assertOk()->streamedContent();
        $this->assertStringContainsString('ROW-IN', $team);
        $this->assertStringNotContainsString('ROW-OUT', $team);

        $assets = $this->actingAs($this->admin)->get(route('admin.internal-data.export', ['assets']))->assertOk()->streamedContent();
        $this->assertStringContainsString('PUGUNG', $assets);
        foreach ([$csv, $team, $assets] as $content) {
            $this->assertStringNotContainsStringIgnoringCase('password', $content);
            $this->assertStringNotContainsStringIgnoringCase('token', $content);
        }
        $this->actingAs($this->admin)->get(route('admin.internal-data.export', ['vegetation']))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.internal-data.export', ['inspection-findings']))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.internal-data.export', ['tidak-ada']))->assertNotFound();
        $this->actingAs($this->fieldAccount($this->rowTeam, 'ROW_WP07'))->get(route('admin.internal-data.export', ['work-orders']))->assertForbidden();
    }

    public function test_topology_sync_respects_internally_managed_rows_and_schema_missing_blocks_writes(): void
    {
        DB::table('section_pic_source_rows')->insert([
            ['penyulang_raw' => 'REOG', 'pemutus_raw' => 'SEC PUGUNG', 'posko_pic_raw' => 'PUGUNG', 'source_row_number' => 2, 'created_at' => now(), 'updated_at' => now()],
            ['penyulang_raw' => 'BEDANA', 'pemutus_raw' => 'SEC BEDANA', 'posko_pic_raw' => 'PUGUNG', 'source_row_number' => 3, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->penyulang->forceFill(['is_active' => false, 'nama_penyulang' => 'REOG (dikelola TL)', 'managed_internally' => true])->save();
        $this->assertSame(0, $this->penyulang->poskos()->count());

        $this->artisan('topology:sync-core-masters')->assertSuccessful();
        $fresh = $this->penyulang->fresh();
        $this->assertSame([false, 'REOG (dikelola TL)', 0], [(bool) $fresh->is_active, $fresh->nama_penyulang, $fresh->poskos()->count()], 'Sinkronisasi transisi tidak menimpa data TL.');
        $synced = Penyulang::query()->where('kode_penyulang', 'BEDANA')->sole();
        $this->assertTrue((bool) $synced->is_active, 'Penyulang non-internal tetap disinkronkan (sinkronisasi benar-benar berjalan).');
        $this->assertSame(1, $synced->poskos()->count());

        DataIndependenceSchema::assume(false);
        $this->actingAs($this->admin)->post(route('admin.internal-data.store', 'posko'), ['kode_posko' => 'NOSCHEMA', 'nama_posko' => 'X', 'is_active' => 1])->assertSessionHasErrors('workflow');
        $this->assertSame(0, Posko::query()->where('kode_posko', 'NOSCHEMA')->count());
        $this->actingAs($this->admin)->get(route('admin.internal-data.index', ['tab' => 'posko']))->assertOk()->assertSee('data-wp07-schema-missing', false);
        $this->actingAs($this->admin)->get(route('admin.internal-data.index', ['tab' => 'alias']))->assertOk();
        DataIndependenceSchema::assume(null);
    }
}
