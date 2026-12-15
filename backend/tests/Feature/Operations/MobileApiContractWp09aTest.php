<?php

namespace Tests\Feature\Operations;

use App\Models\Inspection;
use App\Models\InspectionFinding;
use App\Models\User;
use App\Models\VegetationTree;
use App\Models\WorkEscalation;
use App\Models\WorkOrder;
use App\Support\FieldWorkflowSchema;
use App\Support\IncidentReportSchema;
use App\Support\InspectionRowSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * WP-09A: penyelarasan kontrak API mobile (B1–B5). Semua tambahan aditif; field lama tetap.
 * SQLite :memory: (OperationsTestCase), tanpa transaksi pada DB development.
 */
final class MobileApiContractWp09aTest extends OperationsTestCase
{
    private User $poskoUser;

    private User $harsusUser;

    private User $rowUser;

    private User $inspeksiUser;

    protected function setUp(): void
    {
        parent::setUp();
        FieldWorkflowSchema::flush();
        IncidentReportSchema::flush();
        InspectionRowSchema::flush();
        $this->poskoUser = $this->fieldAccount($this->poskoTeam, 'posko_09a');
        $this->harsusUser = $this->fieldAccount($this->harsusTeam, 'harsus_09a');
        $this->rowUser = $this->fieldAccount($this->rowTeam, 'row_09a');
        $this->inspeksiUser = $this->fieldAccount($this->inspeksiTeam, 'ins_09a');
    }

    protected function tearDown(): void
    {
        FieldWorkflowSchema::flush();
        IncidentReportSchema::flush();
        InspectionRowSchema::flush();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- B1

    public function test_b1_escalation_relations_are_additive_legacy_kind_stays_null_and_cross_team_detail_stays_404(): void
    {
        $source = $this->createApkukWorkOrder($this->apkuk(['no_tiang' => 'F.REOG.009001']));
        $this->api($this->poskoUser)->postJson("/api/v1/mobile/work-orders/{$source->id}/escalations", [
            'client_request_id' => 'b1-legacy', 'target_team_type' => 'HARSUS', 'target_work_type' => 'PEKERJAAN_KHUSUS',
            'reason_code' => 'BUTUH_PADAM', 'note' => 'Tiang miring perlu pemadaman',
        ])->assertCreated();

        // Sebelum ACC: belum ada WO anak.
        $this->api($this->poskoUser)->getJson("/api/v1/mobile/work-orders/{$source->id}")->assertOk()
            ->assertJsonPath('data.escalations.0.status', WorkEscalation::STATUS_MENUNGGU_ACC)
            ->assertJsonPath('data.escalations.0.escalation_kind', null)
            ->assertJsonPath('data.escalations.0.child_work_order_id', null)
            ->assertJsonPath('data.escalations.0.child_work_order', null)
            ->assertJsonPath('data.parent_work_order', null);

        $this->approve(WorkEscalation::query()->sole(), $this->harsusTeam->id);
        $child = WorkOrder::query()->where('team_type', WorkOrder::TEAM_HARSUS)->sole();

        $parent = $this->api($this->poskoUser)->getJson("/api/v1/mobile/work-orders/{$source->id}")->assertOk()
            // Kompatibilitas: field lama tetap ada.
            ->assertJsonStructure(['data' => ['escalations' => [['id', 'status', 'target_team_type', 'target_work_type', 'review_note']]]])
            ->assertJsonPath('data.escalations.0.escalation_kind', null)
            ->assertJsonPath('data.escalations.0.child_work_order_id', $child->id)
            ->assertJsonPath('data.escalations.0.child_work_order.code', $child->code)
            ->assertJsonPath('data.escalations.0.child_work_order.team_type', 'HARSUS')
            ->assertJsonPath('data.escalations.0.child_work_order.status', 'DITUGASKAN')
            ->assertJsonPath('data.escalations.0.child_work_order.accessible', false);
        $this->assertSame(['id', 'code', 'team_type', 'work_type', 'status', 'status_label', 'accessible'], array_keys($parent->json('data.escalations.0.child_work_order')), 'Ringkasan lintas tim tanpa target, laporan, atau media.');

        // Relasi tidak membuka akses: POSKO tetap 404 pada WO anak HARSUS, HARSUS 404 pada WO induk.
        $this->api($this->poskoUser)->getJson("/api/v1/mobile/work-orders/{$child->id}")->assertNotFound();
        $this->api($this->harsusUser)->getJson("/api/v1/mobile/work-orders/{$source->id}")->assertNotFound();

        $this->api($this->harsusUser)->getJson("/api/v1/mobile/work-orders/{$child->id}")->assertOk()
            ->assertJsonPath('data.parent_work_order.id', $source->id)
            ->assertJsonPath('data.parent_work_order.code', $source->code)
            ->assertJsonPath('data.parent_work_order.team_type', 'POSKO')
            ->assertJsonPath('data.parent_work_order.status', 'SELESAI_DITERUSKAN')
            ->assertJsonPath('data.parent_work_order.accessible', false)
            ->assertJsonPath('data.parent_work_order.escalation_kind', null)
            ->assertJsonPath('data.escalations', []);

        // Daftar feed tidak membawa relasi (hanya detail).
        $this->assertArrayNotHasKey('parent_work_order', $this->api($this->harsusUser)->getJson('/api/v1/mobile/work-feed')->json('data.0'));
    }

    public function test_b1_escalation_kind_is_reported_from_the_database_when_flag_on_and_hidden_without_schema(): void
    {
        config(['pasila.p0.field_workflow_enabled' => true]);
        $source = $this->createApkukWorkOrder($this->apkuk(['no_tiang' => 'F.REOG.009002']));
        $this->api($this->poskoUser)->postJson("/api/v1/mobile/work-orders/{$source->id}/escalations", [
            'client_request_id' => 'b1-utama', 'target_team_type' => 'HARSUS', 'target_work_type' => 'PEKERJAAN_KHUSUS',
            'reason_code' => 'BUTUH_PADAM', 'note' => 'Perlu pemadaman', 'escalation_kind' => 'UTAMA',
        ])->assertCreated()->assertJsonPath('data.escalation_kind', 'UTAMA');

        $this->api($this->poskoUser)->getJson("/api/v1/mobile/work-orders/{$source->id}")->assertOk()
            ->assertJsonPath('data.escalations.0.escalation_kind', 'UTAMA')
            ->assertJsonPath('data.escalations.0.child_work_order', null);

        FieldWorkflowSchema::assume(false);
        $this->api($this->poskoUser)->getJson("/api/v1/mobile/work-orders/{$source->id}")->assertOk()
            ->assertJsonPath('data.escalations.0.escalation_kind', null);
    }

    // ---------------------------------------------------------------- B2

    public function test_b2_target_identity_for_sps_tree_internal_tree_location_apkuk_and_asset_targets(): void
    {
        $sps = $this->rowWorkOrder(['target_id' => $this->vegetation(), 'target_ref' => 'PH-001']);
        $tree = VegetationTree::create(['id_pohon' => 'PH-INT-9', 'penyulang_id' => $this->penyulang->id, 'origin' => VegetationTree::ORIGIN_INTERNAL, 'is_active' => true, 'latitude' => -5.3, 'longitude' => 105.6]);
        $internal = $this->rowWorkOrder(['vegetation_tree_id' => $tree->id, 'target_ref' => 'PH-INT-9']);

        // Lokasi dari limpahan POSKO → ROW: bukan pohon, ID POHON tidak dikarang.
        $source = $this->createApkukWorkOrder($this->apkuk(['no_tiang' => 'F.REOG.009003']));
        $this->api($this->poskoUser)->postJson("/api/v1/mobile/work-orders/{$source->id}/escalations", [
            'client_request_id' => 'b2-row', 'target_team_type' => 'ROW', 'target_work_type' => 'RABAS',
            'reason_code' => 'BUTUH_PADAM', 'note' => 'Ranting menyentuh jaringan',
        ])->assertCreated();
        $this->approve(WorkEscalation::query()->sole(), $this->rowTeam->id);
        $location = WorkOrder::query()->where('team_type', WorkOrder::TEAM_ROW)->where('source', WorkOrder::SOURCE_ESCALATION)->sole();

        $feed = collect($this->api($this->rowUser)->getJson('/api/v1/mobile/work-feed')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(['type' => 'POHON', 'id_pohon' => 'PH-001', 'tree_origin' => 'SPS', 'report_requires_id_pohon' => false], array_intersect_key($feed[$sps->id]['target'], array_flip(['type', 'id_pohon', 'tree_origin', 'report_requires_id_pohon'])));
        $this->assertSame(['type' => 'POHON', 'id_pohon' => 'PH-INT-9', 'tree_origin' => 'INTERNAL', 'report_requires_id_pohon' => false], array_intersect_key($feed[$internal->id]['target'], array_flip(['type', 'id_pohon', 'tree_origin', 'report_requires_id_pohon'])));
        $this->assertSame(['type' => 'LOKASI', 'id_pohon' => null, 'tree_origin' => null, 'report_requires_id_pohon' => true], array_intersect_key($feed[$location->id]['target'], array_flip(['type', 'id_pohon', 'tree_origin', 'report_requires_id_pohon'])));
        // Field lama tetap; snapshot mentah tidak diekspos.
        $this->assertArrayHasKey('label', $feed[$sps->id]['target']);
        $this->assertArrayNotHasKey('snapshot', $feed[$sps->id]['target']);
        $this->assertArrayNotHasKey('target_key', $feed[$sps->id]['target']);

        $this->api($this->rowUser)->getJson("/api/v1/mobile/work-orders/{$internal->id}")->assertOk()
            ->assertJsonPath('data.target.type', 'POHON')->assertJsonPath('data.target.id_pohon', 'PH-INT-9');

        // Penanda sejalan dengan aturan server yang tidak diubah.
        $vegetation = ['vegetation_contract' => 1, 'vegetation_condition_note' => 'Sudah dirabas', 'vegetation_distance_value' => '2', 'vegetation_distance_unit' => 'M'];
        $this->rowReport($location, 'b2-loc-1', $vegetation)->assertUnprocessable()->assertJsonValidationErrors('vegetation_id_pohon');
        $this->rowReport($sps, 'b2-sps-1', $vegetation + ['vegetation_id_pohon' => 'PH-LAIN'])->assertUnprocessable()->assertJsonValidationErrors('vegetation_id_pohon');
        $this->rowReport($sps, 'b2-sps-2', $vegetation)->assertCreated();

        // Tim lain: APKUK dan aset.
        $this->api($this->poskoUser)->getJson("/api/v1/mobile/work-orders/{$source->id}")->assertOk()
            ->assertJsonPath('data.target.type', 'TIANG_APKUK')->assertJsonPath('data.target.report_requires_id_pohon', null);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->admin)->post(route('admin.team-work-orders.store', 'harsus'), [
            'work_type' => WorkOrder::TYPE_PEKERJAAN_KHUSUS, 'penyulang_id' => $this->penyulang->id, 'target_id' => $this->keypoint(),
            'field_team_id' => $this->harsusTeam->id, 'work_date' => '2026-10-28', 'due_date' => '2026-10-30',
        ])->assertSessionHasNoErrors();
        $asset = WorkOrder::query()->where('team_type', WorkOrder::TEAM_HARSUS)->sole();
        $this->api($this->harsusUser)->getJson("/api/v1/mobile/work-orders/{$asset->id}")->assertOk()
            ->assertJsonPath('data.target.type', 'ASET')->assertJsonPath('data.target.id_pohon', null);
    }

    // ---------------------------------------------------------------- B3

    public function test_b3_inspection_history_shows_validation_summary_without_mixing_submission_and_follow_up(): void
    {
        $mixed = $this->inspection('ins-b3-1', [InspectionFinding::VALIDATION_MENUNGGU, InspectionFinding::VALIDATION_PERLU_KOREKSI, InspectionFinding::VALIDATION_DISETUJUI, InspectionFinding::VALIDATION_DITOLAK]);
        InspectionFinding::query()->where('inspection_id', $mixed->id)->where('validation_status', InspectionFinding::VALIDATION_PERLU_KOREKSI)->update(['validation_note' => 'Lengkapi foto dari sisi jalan']);
        $done = $this->inspection('ins-b3-2', [InspectionFinding::VALIDATION_DISETUJUI]);
        $wo = $this->createApkukWorkOrder($this->apkuk());
        InspectionFinding::query()->where('inspection_id', $done->id)->update(['follow_up_work_order_id' => $wo->id]);
        $nil = $this->inspection(null, []);
        $other = $this->inspection('ins-lain', [InspectionFinding::VALIDATION_MENUNGGU], $this->rowTeam->id);

        $items = collect($this->api($this->inspeksiUser)->getJson('/api/v1/mobile/inspections')->assertOk()->json('data'))->keyBy('id');
        $this->assertFalse($items->has($other->id), 'Kunjungan tim lain tidak tampil.');
        $this->assertSame(['id', 'code', 'visited_at', 'has_finding', 'finding_count'], array_slice(array_keys($items[$mixed->id]), 0, 5), 'Field lama tetap.');
        $this->assertSame('ins-b3-1', $items[$mixed->id]['client_request_id']);
        $this->assertSame('DITERIMA', $items[$mixed->id]['submission_status']);
        $this->assertSame(['MENUNGGU_VALIDASI' => 1, 'PERLU_KOREKSI' => 1, 'DISETUJUI' => 1, 'DITOLAK' => 1], $items[$mixed->id]['findings_by_validation_status']);
        $this->assertSame('PERLU_KOREKSI', $items[$mixed->id]['validation_summary']);
        $this->assertSame(0, $items[$mixed->id]['findings_with_follow_up']);
        $this->assertSame('SELESAI_DIVALIDASI', $items[$done->id]['validation_summary']);
        $this->assertSame(1, $items[$done->id]['findings_with_follow_up']);
        $this->assertNull($items[$nil->id]['client_request_id'], 'Kunjungan input Admin tanpa kunci: null.');
        $this->assertSame('TANPA_TEMUAN', $items[$nil->id]['validation_summary']);
        $this->assertSame(['MENUNGGU_VALIDASI' => 0, 'PERLU_KOREKSI' => 0, 'DISETUJUI' => 0, 'DITOLAK' => 0], $items[$nil->id]['findings_by_validation_status']);

        // Tanpa N+1: jumlah query sama untuk 3 dan 8 kunjungan.
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->api($this->inspeksiUser)->getJson('/api/v1/mobile/inspections')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $before = $queries();
        foreach (range(1, 5) as $n) {
            $this->inspection('ins-more-'.$n, [InspectionFinding::VALIDATION_MENUNGGU, InspectionFinding::VALIDATION_DISETUJUI]);
        }
        $this->assertSame($before, $queries());

        // Detail read-only per kunjungan: status per temuan + catatan TL; tindak lanjut boolean saja.
        $detail = $this->api($this->inspeksiUser)->getJson("/api/v1/mobile/inspections/{$mixed->id}")->assertOk()
            ->assertJsonPath('data.client_request_id', 'ins-b3-1')
            ->assertJsonPath('data.submission_status', 'DITERIMA')
            ->assertJsonPath('data.validation_summary', 'PERLU_KOREKSI')
            ->assertJsonPath('data.findings_by_validation_status.PERLU_KOREKSI', 1)
            ->json('data.findings');
        $correction = collect($detail)->firstWhere('validation_status', 'PERLU_KOREKSI');
        $this->assertSame(['Perlu koreksi', 'Lengkapi foto dari sisi jalan', false], [$correction['validation_label'], $correction['validation_note'], $correction['has_follow_up_work_order']]);
        $this->assertArrayNotHasKey('follow_up_work_order_id', $correction);
        $this->api($this->inspeksiUser)->getJson("/api/v1/mobile/inspections/{$done->id}")->assertOk()
            ->assertJsonPath('data.findings.0.has_follow_up_work_order', true);
        // Kunjungan tim lain dan ID tidak sah: 404 (tidak membocorkan keberadaan).
        $this->api($this->inspeksiUser)->getJson("/api/v1/mobile/inspections/{$other->id}")->assertNotFound();
        $this->api($this->inspeksiUser)->getJson('/api/v1/mobile/inspections/bukan-uuid')->assertNotFound();

        // Rekonsiliasi lama tidak berubah bentuk (kontrak minimal tetap).
        $this->assertArrayNotHasKey('validation_summary', $this->api($this->inspeksiUser)->getJson('/api/v1/mobile/inspections/by-client-request-id/ins-b3-1')->assertOk()->json('data'));

        // Role lain tetap 403.
        $this->api($this->poskoUser)->getJson('/api/v1/mobile/inspections')->assertForbidden();
        $this->api($this->rowUser)->getJson("/api/v1/mobile/inspections/{$mixed->id}")->assertForbidden();
        $this->api($this->rowUser)->getJson('/api/v1/mobile/inspections/by-client-request-id/ins-b3-1')->assertForbidden();
    }

    // ---------------------------------------------------------------- B4

    public function test_b4_bootstrap_features_follow_runtime_config_schema_and_role_without_exposing_env(): void
    {
        $features = fn (User $u) => $this->api($u)->getJson('/api/v1/mobile/bootstrap')->assertOk()
            ->assertJsonStructure(['data' => ['team', 'personnel', 'reference_codes', 'shifts', 'penyulangs', 'features']])->json('data.features');
        config(['incident.reporting.enabled' => false, 'pasila.p0.field_workflow_enabled' => false, 'row.report.require_vegetation' => false]);

        $posko = $features($this->poskoUser);
        $this->assertSame(['incident_reporting', 'field_p0', 'escalation_kind', 'vegetation_observation', 'row_report_vegetation_required'], array_keys($posko));
        $this->assertSame(['available' => false, 'role_allowed' => true, 'schema_ready' => true, 'flag_enabled' => false], $posko['incident_reporting']);
        $this->assertFalse($posko['field_p0']['available']);
        $this->assertFalse($posko['vegetation_observation']['role_allowed']);

        config(['incident.reporting.enabled' => true, 'pasila.p0.field_workflow_enabled' => true]);
        $posko = $features($this->poskoUser);
        $this->assertTrue($posko['incident_reporting']['available']);
        $this->assertTrue($posko['field_p0']['available']);
        $this->assertTrue($posko['escalation_kind']['available']);

        $harsus = $features($this->harsusUser);
        $this->assertSame([false, true], [$harsus['incident_reporting']['available'], $harsus['escalation_kind']['available']]);
        $this->assertFalse($harsus['field_p0']['role_allowed']);

        $row = $features($this->rowUser);
        $this->assertSame(['available' => true, 'role_allowed' => true, 'schema_ready' => true, 'flag_enabled' => null], $row['vegetation_observation']);
        $this->assertFalse($row['row_report_vegetation_required']['available']);
        config(['row.report.require_vegetation' => true]);
        $this->assertTrue($features($this->rowUser)['row_report_vegetation_required']['available']);
        $this->assertTrue($features($this->inspeksiUser)['vegetation_observation']['available']);

        // Skema belum ada: available false walau flag menyala.
        IncidentReportSchema::assume(false);
        FieldWorkflowSchema::assume(false);
        InspectionRowSchema::assume(false);
        $posko = $features($this->poskoUser);
        $this->assertSame([false, false, true], [$posko['incident_reporting']['available'], $posko['incident_reporting']['schema_ready'], $posko['incident_reporting']['flag_enabled']]);
        $this->assertFalse($posko['escalation_kind']['available']);
        $this->assertFalse($features($this->rowUser)['vegetation_observation']['available']);

        $raw = $this->api($this->poskoUser)->getJson('/api/v1/mobile/bootstrap')->getContent();
        foreach (['APP_KEY', 'DB_PASSWORD', 'INCIDENT_REPORTING_ENABLED', 'base64:'] as $secret) {
            $this->assertStringNotContainsString($secret, $raw);
        }
    }

    // ---------------------------------------------------------------- B5

    public function test_b5_incident_reconciliation_reports_submission_status_for_create_recovery_and_correction(): void
    {
        config(['incident.reporting.enabled' => true]);
        $id = $this->api($this->poskoUser)->post('/api/v1/mobile/incidents', [
            'client_request_id' => 'gg-b5', 'penyulang_id' => $this->penyulang->id, 'occurred_at' => '2026-10-28 07:00',
            'description' => 'Penyulang trip, padam sebagian', 'photos' => [$this->photo('kejadian.jpg')],
        ])->assertCreated()->json('data.id');

        $created = $this->api($this->poskoUser)->getJson('/api/v1/mobile/incidents/by-client-request-id/gg-b5')->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.client_request_id', 'gg-b5')
            ->assertJsonPath('data.reconciled_client_request_id', 'gg-b5')
            ->assertJsonPath('data.submission_status', 'DITERIMA')
            ->assertJsonPath('data.matched_event_type', 'CREATED')
            ->assertJsonPath('data.validation_status', 'MENUNGGU')
            ->assertJsonPath('data.recovery_status', 'BELUM_PULIH');
        $this->assertArrayNotHasKey('matched_event', $created->json('data'), 'Bentuk lama untuk laporan baru: tanpa matched_event.');

        $this->api($this->poskoUser)->post("/api/v1/mobile/incidents/{$id}/recovery", ['client_request_id' => 'gg-b5-pulih', 'recovered_at' => '2026-10-28 08:30'])->assertOk();
        $this->api($this->poskoUser)->getJson('/api/v1/mobile/incidents/by-client-request-id/gg-b5-pulih')->assertOk()
            ->assertJsonPath('data.client_request_id', 'gg-b5')
            ->assertJsonPath('data.reconciled_client_request_id', 'gg-b5-pulih')
            ->assertJsonPath('data.submission_status', 'DITERIMA')
            ->assertJsonPath('data.matched_event.event_type', 'RECOVERY_UPDATED')
            ->assertJsonPath('data.matched_event_type', 'RECOVERY_UPDATED')
            ->assertJsonPath('data.recovery_status', 'PULIH');

        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->admin)->post(route('admin.incidents.request-correction', $id), ['note' => 'Lengkapi nomor tiang'])->assertRedirect();
        $this->api($this->poskoUser)->post("/api/v1/mobile/incidents/{$id}/corrections", ['client_request_id' => 'gg-b5-kor', 'no_tiang' => 'T.REOG.12', 'note' => 'Tiang ditambahkan'])->assertOk();
        $this->api($this->poskoUser)->getJson('/api/v1/mobile/incidents/by-client-request-id/gg-b5-kor')->assertOk()
            ->assertJsonPath('data.submission_status', 'DITERIMA')
            ->assertJsonPath('data.matched_event.event_type', 'CORRECTED')
            ->assertJsonPath('data.matched_event_type', 'CORRECTED')
            ->assertJsonPath('data.validation_status', 'MENUNGGU');

        // 404 tetap: kunci tidak dikenal, role lain, dan skema belum ada.
        $this->api($this->poskoUser)->getJson('/api/v1/mobile/incidents/by-client-request-id/tidak-ada')->assertNotFound();
        $this->api($this->harsusUser)->getJson('/api/v1/mobile/incidents/by-client-request-id/gg-b5')->assertForbidden();
        IncidentReportSchema::assume(false);
        $this->api($this->poskoUser)->getJson('/api/v1/mobile/incidents/by-client-request-id/gg-b5')->assertNotFound();
    }

    // ---------------------------------------------------------------- helpers

    private function approve(WorkEscalation $escalation, string $teamId): void
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->admin)->post(route('admin.reviews.escalations.approve', $escalation), [
            'field_team_id' => $teamId, 'work_date' => '2026-10-28', 'due_date' => '2026-10-29', 'review_note' => 'Disetujui',
        ])->assertSessionHasNoErrors();
    }

    /** @param array<string, mixed> $target */
    private function rowWorkOrder(array $target): WorkOrder
    {
        $before = WorkOrder::query()->pluck('id')->all();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->admin)->post(route('admin.team-work-orders.store', 'row'), $target + [
            'work_type' => WorkOrder::TYPE_PANGKAS, 'penyulang_id' => $this->penyulang->id,
            'field_team_id' => $this->rowTeam->id, 'work_date' => '2026-10-28', 'due_date' => '2026-10-30',
        ])->assertSessionHasNoErrors();

        return WorkOrder::query()->whereNotIn('id', $before)->sole();
    }

    /** @param array<string, mixed> $extra */
    private function rowReport(WorkOrder $wo, string $key, array $extra): TestResponse
    {
        return $this->api($this->rowUser)->post("/api/v1/mobile/work-orders/{$wo->id}/reports", array_merge([
            'client_request_id' => $key, 'report_type' => 'PEKERJAAN_SELESAI', 'notes' => 'Pekerjaan selesai',
            'latitude' => -5.2222, 'longitude' => 105.7777, 'personnel_names' => ['Joko ROW'],
            'photos_before' => [$this->photo('before.jpg')], 'photos_after' => [$this->photo('after.jpg')],
        ], $extra));
    }

    /** @param array<int, string> $statuses */
    private function inspection(?string $key, array $statuses, ?string $teamId = null): Inspection
    {
        static $n = 0;
        $n++;
        $inspection = Inspection::create([
            'code' => 'INS-09A-'.$n, 'field_team_id' => $teamId ?? $this->inspeksiTeam->id, 'penyulang_id' => $this->penyulang->id,
            'section_name' => 'SEC PUGUNG', 'visited_at' => now()->subHours($n), 'has_finding' => $statuses !== [],
            'source' => $key === null ? Inspection::SOURCE_ADMIN : Inspection::SOURCE_MOBILE, 'inspection_type' => Inspection::TYPE_REGULAR,
            'client_request_id' => $key,
        ]);
        foreach ($statuses as $i => $status) {
            InspectionFinding::create([
                'inspection_id' => $inspection->id, 'finding_code' => 'POHON_DEKAT', 'description' => 'Temuan '.$n.'-'.$i,
                'latitude' => -5.41, 'longitude' => 105.42, 'occurred_at' => now()->subDay(),
                'suggested_team_type' => WorkOrder::TEAM_ROW, 'validation_status' => $status,
            ]);
        }

        return $inspection;
    }

    private function api(User $account): static
    {
        $this->app['auth']->forgetGuards();

        return $this->flushHeaders()->withHeader('Authorization', 'Bearer '.$account->createToken('HP', ['field'])->plainTextToken)->withHeader('Accept', 'application/json');
    }
}
