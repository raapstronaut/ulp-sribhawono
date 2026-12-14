<?php

namespace Tests\Feature\Operations;

use App\Enums\WorkOrderStatus;
use App\Models\ApkukGenerationRun;
use App\Models\Inspection;
use App\Models\InspectionFinding;
use App\Models\RowDailyAllocation;
use App\Models\RowGenerationRun;
use App\Models\User;
use App\Models\VegetationObservation;
use App\Models\WorkOrder;
use App\Models\WorkOrderApkukTarget;
use App\Models\WorkOrderMedia;
use App\Models\WorkOrderReport;
use App\Services\Apkuk\Generation\ApkukShiftGenerator;
use App\Services\Inspection\InspectionCandidatePool;
use App\Services\Row\RowDailyGenerator;
use App\Services\Row\RowInspectionPlanService;
use App\Services\ShiftService;
use App\Support\InspectionRowSchema;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use LogicException;
use RuntimeException;

/**
 * WP-05: kolam kandidat INSPEKSI, integrasi generator POSKO, generator ROW harian, dan observasi
 * vegetasi append-only. SQLite :memory: — konkurensi PostgreSQL tidak diuji di sini.
 */
final class InspectionRowWp05Test extends OperationsTestCase
{
    private int $sequence = 0;

    private User $rowAccount;

    protected function setUp(): void
    {
        parent::setUp();
        InspectionRowSchema::flush();
        $this->rowAccount = $this->fieldAccount($this->rowTeam, 'ROW_WP05');
        DB::table('section_pic_source_rows')->insert([
            'penyulang_raw' => 'REOG', 'pemutus_raw' => 'SEC PUGUNG', 'posko_pic_raw' => 'PUGUNG',
            'source_row_number' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        InspectionRowSchema::flush();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- Kolam kandidat

    public function test_candidate_pool_states_follow_validation_classification_and_work_order(): void
    {
        $pool = app(InspectionCandidatePool::class);
        $pending = $this->poskoFinding('F.REOG.1', 2, InspectionFinding::VALIDATION_MENUNGGU);
        $rejected = $this->poskoFinding('F.REOG.2', 2, InspectionFinding::VALIDATION_DITOLAK);
        $correction = $this->poskoFinding('F.REOG.3', 2, InspectionFinding::VALIDATION_PERLU_KOREKSI);
        $candidate = $this->poskoFinding('F.REOG.4', 2);
        $badPole = $this->poskoFinding('DUMMY', 2);
        $rowUnplanned = $this->rowFinding();
        $rowPlanned = $this->rowFinding();
        app(RowInspectionPlanService::class)->save($rowPlanned, $this->admin, $this->rowTeam->id, WorkOrder::TYPE_PANGKAS);
        $harsus = $this->rowFinding(['suggested_team_type' => WorkOrder::TEAM_HARSUS]);
        $noTeam = $this->rowFinding(['suggested_team_type' => null]);
        $assigned = $this->poskoFinding('F.REOG.5', 2);
        $done = $this->poskoFinding('F.REOG.6', 2);
        $cancelled = $this->poskoFinding('F.REOG.7', 2);
        foreach ([[$assigned, WorkOrderStatus::Ditugaskan], [$done, WorkOrderStatus::Selesai], [$cancelled, WorkOrderStatus::Dibatalkan]] as $i => [$finding, $status]) {
            $wo = WorkOrder::create([
                'code' => 'WO-WP05-'.$i, 'team_type' => WorkOrder::TEAM_POSKO, 'work_type' => WorkOrder::TYPE_PEMASANGAN_APKUK,
                'source' => WorkOrder::SOURCE_ADMIN_MANUAL, 'status' => $status, 'posko_id' => $this->posko->id,
                'penyulang_id' => $this->penyulang->id, 'work_date' => '2026-10-28', 'shift_code' => 'A',
            ]);
            $finding->forceFill(['follow_up_work_order_id' => $wo->id])->save();
        }

        $state = fn (InspectionFinding $f) => $pool->classify($f->fresh(['inspection.penyulang', 'followUpWorkOrder']), InspectionCandidatePool::rowPlans()[$f->id] ?? null);
        $this->assertSame('MENUNGGU_VALIDASI', $state($pending)['state']);
        $this->assertSame('DITOLAK', $state($rejected)['state']);
        $this->assertSame('PERLU_KOREKSI', $state($correction)['state']);
        $this->assertSame('KANDIDAT_TERSEDIA', $state($candidate)['state']);
        $this->assertSame(['state' => 'TERTAHAN', 'reason' => 'NO_TIANG_TIDAK_VALID'], $state($badPole));
        $this->assertSame(['state' => 'TERTAHAN', 'reason' => 'KLASIFIKASI_ROW_BELUM_DITETAPKAN'], $state($rowUnplanned));
        $this->assertSame('KANDIDAT_TERSEDIA', $state($rowPlanned)['state']);
        $this->assertSame(['state' => 'TERTAHAN', 'reason' => 'KEYPOINT_BELUM_TERKAIT'], $state($harsus));
        $this->assertSame(['state' => 'TERTAHAN', 'reason' => 'TIM_TUJUAN_BELUM_DITETAPKAN'], $state($noTeam));
        $this->assertSame('SUDAH_DITUGASKAN', $state($assigned)['state']);
        $this->assertSame('SUDAH_DITANGANI', $state($done)['state']);
        $this->assertSame(['state' => 'TERTAHAN', 'reason' => 'WO_TINDAK_LANJUT_DIBATALKAN'], $state($cancelled));

        $this->actingAs($this->admin)->get(route('admin.inspeksi.candidates'))->assertOk()
            ->assertSee('Kolam Kandidat dari Temuan INSPEKSI')
            ->assertSee('data-pool-state="KANDIDAT_TERSEDIA"', false)
            ->assertSee('data-pool-reason="KLASIFIKASI_ROW_BELUM_DITETAPKAN"', false)
            ->assertSee('bukan ranking ML tervalidasi');
        $this->actingAs($this->admin)->get(route('admin.inspeksi.candidates', ['state' => 'KANDIDAT_TERSEDIA']))->assertOk()
            ->assertSee($candidate->id)->assertDontSee('data-pool-finding="'.$pending->id.'"', false);
        $this->assertSame(0, WorkOrder::query()->where('source', WorkOrder::SOURCE_SYSTEM)->count(), 'Kolam kandidat tidak pernah membuat WO.');

        $field = $this->fieldAccount($this->inspeksiTeam, 'INS_WP05');
        $this->actingAs($field)->get(route('admin.inspeksi.candidates'))->assertForbidden();
    }

    public function test_request_correction_removes_finding_from_pool_and_correction_returns_it_to_validation(): void
    {
        $finding = $this->poskoFinding('', null, InspectionFinding::VALIDATION_MENUNGGU, null);
        $this->actingAs($this->admin)->post(route('admin.inspeksi.findings.request-correction', $finding), ['review_note' => 'Nomor tiang belum diisi'])
            ->assertRedirect();
        $this->assertSame(InspectionFinding::VALIDATION_PERLU_KOREKSI, $finding->fresh()->validation_status);
        // Tidak boleh di-ACC selama perlu koreksi.
        $this->actingAs($this->admin)->post(route('admin.inspeksi.findings.approve', $finding), [])->assertSessionHasErrors();
        $this->actingAs($this->admin)->post(route('admin.inspeksi.findings.correct', $finding), [
            'suggested_team_type' => 'POSKO', 'apkuk_no_tiang' => '', 'apkuk_target_quantity' => 2, 'correction_note' => 'Lengkapi tiang',
        ])->assertSessionHasErrors('apkuk_no_tiang');
        $this->actingAs($this->admin)->post(route('admin.inspeksi.findings.correct', $finding), [
            'suggested_team_type' => 'POSKO', 'apkuk_no_tiang' => 'f.reog.99', 'apkuk_target_quantity' => 3, 'correction_note' => 'Data tiang dari foto',
        ])->assertRedirect();
        $fresh = $finding->fresh();
        $this->assertSame([InspectionFinding::VALIDATION_MENUNGGU, 'F.REOG.99', 3], [$fresh->validation_status, $fresh->apkuk_no_tiang, $fresh->apkuk_target_quantity]);
        $this->assertSame(1, $fresh->media()->count(), 'Foto temuan tetap.');
        $this->assertGreaterThanOrEqual(2, DB::table('audit_logs')->where('entity_id', $finding->id)->count());
        $this->actingAs($this->admin)->get(route('admin.inspeksi.show', $finding->inspection_id))->assertOk();
    }

    // ---------------------------------------------------------------- Generator POSKO

    public function test_posko_generator_uses_validated_internal_findings_without_sps_and_never_duplicates_target(): void
    {
        $this->travelTo(Carbon::create(2026, 10, 28, 8, 20, 0, ShiftService::TIMEZONE));
        config(['apkuk.generator.enabled' => true]);
        $internal = $this->poskoFinding('F.REOG.10', 3);
        $this->poskoFinding('F.REOG.11', 3, InspectionFinding::VALIDATION_MENUNGGU);
        $this->poskoFinding('F.REOG.12', 3, InspectionFinding::VALIDATION_DITOLAK);
        $this->poskoFinding('F.REOG.13', 3, InspectionFinding::VALIDATION_PERLU_KOREKSI);
        // Laporan SPS pada tiang yang sama dengan temuan internal tidak boleh menjadi WO kedua.
        $this->apkuk(['no_tiang' => 'F.REOG.10', 'section' => 'SEC PUGUNG']);
        $shift = app(ShiftService::class)->instanceAt();

        $dry = app(ApkukShiftGenerator::class)->dryRun($shift['operational_date'], $shift['code']);
        $pugung = collect($dry['summary'])->firstWhere('posko', 'PUGUNG');
        $this->assertSame(1, $pugung['eligible_inspection']);
        $this->assertSame(['INSPEKSI'], array_column($pugung['planned'], 'source'));
        $this->assertSame(0, WorkOrder::query()->count());

        $run = app(ApkukShiftGenerator::class)->run($shift['operational_date'], $shift['code'], ApkukGenerationRun::MODE_GENERATE, ApkukGenerationRun::TRIGGER_CLI);
        $this->assertContains($run->status, [ApkukGenerationRun::STATUS_COMPLETED]);
        $targets = WorkOrderApkukTarget::query()->get();
        $this->assertCount(1, $targets);
        $this->assertNull($targets[0]->apkuk_id);
        $this->assertSame($internal->id, $targets[0]->inspection_finding_id);
        $wo = $targets[0]->workOrder;
        $this->assertSame(WorkOrder::SOURCE_SYSTEM, $wo->source);
        $this->assertSame($wo->id, $internal->fresh()->follow_up_work_order_id);
        $this->assertSame(1, DB::table('apkuk_quota_ledger_entries')->where('work_order_id', $wo->id)->count());

        $again = app(ApkukShiftGenerator::class)->run($shift['operational_date'], $shift['code'], ApkukGenerationRun::MODE_GENERATE, ApkukGenerationRun::TRIGGER_CLI);
        $this->assertSame(ApkukGenerationRun::STATUS_ALREADY_DONE, $again->status);
        $this->assertSame(1, WorkOrder::query()->count());
    }

    public function test_posko_generator_needs_no_sps_and_internal_candidates_can_be_switched_off(): void
    {
        $this->travelTo(Carbon::create(2026, 10, 28, 8, 20, 0, ShiftService::TIMEZONE));
        $this->poskoFinding('F.REOG.20', 1);
        $shift = app(ShiftService::class)->instanceAt();
        $this->assertSame(0, DB::table('apkuks')->count());

        $pugung = collect(app(ApkukShiftGenerator::class)->dryRun($shift['operational_date'], $shift['code'])['summary'])->firstWhere('posko', 'PUGUNG');
        $this->assertSame(1, $pugung['new_this_run']);

        config(['apkuk.generator.inspection_candidates' => false]);
        $pugung = collect(app(ApkukShiftGenerator::class)->dryRun($shift['operational_date'], $shift['code'])['summary'])->firstWhere('posko', 'PUGUNG');
        $this->assertSame(0, $pugung['new_this_run']);
    }

    // ---------------------------------------------------------------- Generator ROW

    public function test_row_generator_flag_and_scheduler_are_off_by_default(): void
    {
        $this->assertFalse(config('row.generator.enabled'));
        $this->assertFalse(collect(app(Schedule::class)->events())->contains(fn ($event) => str_contains((string) $event->command, 'row:generate-daily')));
        $this->plannedRowFinding();

        $run = app(RowDailyGenerator::class)->run('2026-10-28', RowGenerationRun::MODE_GENERATE, RowGenerationRun::TRIGGER_CLI);
        $this->assertSame(RowGenerationRun::STATUS_REFUSED, $run->status);
        $this->assertStringContainsString('ROW_GENERATOR_ENABLED', (string) $run->message);
        $this->assertSame(0, WorkOrder::query()->count());
        $this->assertSame(0, RowDailyAllocation::query()->count());

        $this->artisan('row:generate-daily', ['--date' => '2026-10-28'])->assertSuccessful();
        $this->assertSame(0, WorkOrder::query()->count());
    }

    public function test_row_generator_caps_ten_system_per_team_keeps_manual_outside_quota_and_is_idempotent(): void
    {
        config(['row.generator.enabled' => true]);
        foreach (range(1, 12) as $i) {
            $this->plannedRowFinding();
        }
        $this->rowFinding(); // tanpa rencana Admin → tertahan
        // Data vegetasi SPS UNKNOWN tidak pernah menjadi kandidat atau diklasifikasi otomatis.
        $this->vegetation(['id_pohon_raw' => 'PH-UNK', 'kondisi_raw' => 'UNKNOWN']);
        WorkOrder::create([
            'code' => 'WO-ROW-MANUAL-WP05', 'team_type' => WorkOrder::TEAM_ROW, 'work_type' => WorkOrder::TYPE_RABAS,
            'source' => WorkOrder::SOURCE_ADMIN_MANUAL, 'status' => WorkOrderStatus::Ditugaskan,
            'field_team_id' => $this->rowTeam->id, 'penyulang_id' => $this->penyulang->id, 'work_date' => '2026-10-28',
        ]);

        $preview = app(RowDailyGenerator::class)->dryRun('2026-10-28');
        $this->assertSame(10, $preview['rows'][0]['new']);
        $this->assertSame(1, $preview['rows'][0]['manual']);
        $this->assertSame(2, $preview['held_by_reason']['KUOTA_HARIAN_PENUH']);
        $this->assertSame(1, $preview['held_by_reason']['BUTUH_JENIS_DAN_TIM_ROW']);
        $this->assertSame(1, WorkOrder::query()->count(), 'Pratinjau tidak menulis.');

        $run = app(RowDailyGenerator::class)->run('2026-10-28', RowGenerationRun::MODE_GENERATE, RowGenerationRun::TRIGGER_CLI);
        $this->assertSame(RowGenerationRun::STATUS_COMPLETED, $run->status, (string) $run->message);
        $system = WorkOrder::query()->where('team_type', WorkOrder::TEAM_ROW)->where('source', WorkOrder::SOURCE_SYSTEM)->get();
        $this->assertCount(10, $system);
        $this->assertSame(10, RowDailyAllocation::query()->sole()->generated_count);
        $this->assertSame(10, InspectionFinding::query()->whereIn('follow_up_work_order_id', $system->pluck('id'))->count());
        $log = $system->first()->statusLogs()->firstOrFail()->payload;
        $this->assertSame([RowDailyGenerator::STRATEGY, $run->id, false], [$log['strategy'], $log['row_generation_run_id'], $log['is_machine_learning']]);
        $this->assertSame(WorkOrder::TYPE_PANGKAS, $system->first()->work_type, 'Jenis kerja dari rencana Admin, bukan tebakan.');
        $this->assertSame(0, DB::table('work_order_location_targets')->where('target_type', 'VEGETASI')->count());

        $again = app(RowDailyGenerator::class)->run('2026-10-28', RowGenerationRun::MODE_GENERATE, RowGenerationRun::TRIGGER_SCHEDULER);
        $this->assertSame(RowGenerationRun::STATUS_ALREADY_DONE, $again->status);
        $this->assertSame(10, WorkOrder::query()->where('source', WorkOrder::SOURCE_SYSTEM)->count());
        $this->assertSame(2, RowGenerationRun::query()->count(), 'Setiap eksekusi tercatat sebagai audit.');

        $this->actingAs($this->admin)->get(route('admin.row.generator', ['work_date' => '2026-10-28']))->assertOk()
            ->assertSee('Sudah digenerate (run #'.$run->id.')')->assertSee('data-row-vegetation-source', false);
    }

    public function test_row_generator_respects_time_window_active_tree_conflict_and_missing_schema(): void
    {
        config(['row.generator.enabled' => true]);
        $this->travelTo(Carbon::create(2026, 10, 28, 8, 10, 0, ShiftService::TIMEZONE));
        $finding = $this->plannedRowFinding();
        $this->assertSame(RowGenerationRun::STATUS_NOT_YET, app(RowDailyGenerator::class)->run('2026-10-28', RowGenerationRun::MODE_GENERATE, RowGenerationRun::TRIGGER_SCHEDULER)->status);
        $this->travelTo(Carbon::create(2026, 10, 29, 8, 5, 0, ShiftService::TIMEZONE));
        $this->assertSame(RowGenerationRun::STATUS_CUTOFF, app(RowDailyGenerator::class)->run('2026-10-28', RowGenerationRun::MODE_GENERATE, RowGenerationRun::TRIGGER_CLI)->status);

        // Titik yang sama sudah punya WO ROW aktif → kandidat tertahan, bukan WO kedua.
        $this->travelTo(Carbon::create(2026, 10, 29, 9, 0, 0, ShiftService::TIMEZONE));
        $manual = WorkOrder::create([
            'code' => 'WO-ROW-ACTIVE', 'team_type' => WorkOrder::TEAM_ROW, 'work_type' => WorkOrder::TYPE_RABAS,
            'source' => WorkOrder::SOURCE_ADMIN_MANUAL, 'status' => WorkOrderStatus::Ditugaskan,
            'field_team_id' => $this->rowTeam->id, 'penyulang_id' => $this->penyulang->id, 'work_date' => '2026-10-29',
        ]);
        $manual->locationTarget()->create([
            'target_type' => 'INSPEKSI', 'source_ref' => 'x', 'target_key' => 'INSPEKSI:x', 'active_target_key' => 'ROW|RABAS|INSPEKSI:x',
            'label' => 'x', 'latitude' => $finding->latitude, 'longitude' => $finding->longitude,
        ]);
        $preview = app(RowDailyGenerator::class)->dryRun('2026-10-29');
        $this->assertSame(1, $preview['held_by_reason']['WO_ROW_AKTIF_DI_TITIK']);
        $run = app(RowDailyGenerator::class)->run('2026-10-29', RowGenerationRun::MODE_GENERATE, RowGenerationRun::TRIGGER_CLI);
        $this->assertSame(RowGenerationRun::STATUS_COMPLETED_EMPTY, $run->status);
        $this->assertSame(1, WorkOrder::query()->count());

        InspectionRowSchema::assume(false);
        $this->expectException(RuntimeException::class);
        app(RowDailyGenerator::class)->run('2026-10-29', RowGenerationRun::MODE_GENERATE, RowGenerationRun::TRIGGER_CLI);
    }

    // ---------------------------------------------------------------- Vegetasi

    public function test_row_report_records_append_only_vegetation_observation_with_unit_and_history(): void
    {
        $vegetationId = $this->vegetation(['id_pohon_raw' => 'PH-001', 'jarak_aman_raw' => '3']);
        $wo = $this->rowTreeWorkOrder($vegetationId, 'PH-001');

        $this->rowReport($wo, 'veg-1', ['vegetation_id_pohon' => 'PH-999', 'vegetation_distance_value' => '2.5', 'vegetation_distance_unit' => 'M'])
            ->assertUnprocessable()->assertJsonValidationErrors('vegetation_id_pohon');
        $this->rowReport($wo, 'veg-2', ['vegetation_distance_value' => '2.5'])
            ->assertUnprocessable()->assertJsonValidationErrors('vegetation_distance_unit');
        $this->assertSame(0, VegetationObservation::query()->count());

        $this->rowReport($wo, 'veg-3', ['vegetation_condition_note' => 'Dahan dipangkas, bebas dari kawat', 'vegetation_distance_value' => '2,5', 'vegetation_distance_unit' => 'm'])
            ->assertCreated();
        $first = VegetationObservation::query()->sole();
        $this->assertSame(['PH-001', VegetationObservation::SOURCE_ROW_REPORT, WorkOrder::TYPE_PANGKAS, '2,5', '2.500', 'M'],
            [$first->id_pohon, $first->source, $first->action_type, $first->distance_raw, $first->distance_value, $first->distance_unit]);
        $this->assertSame($wo->id, $first->work_order_id);
        $this->assertNotNull($first->work_order_report_id);
        $this->assertSame('SPS_RAW', $first->previous_snapshot['origin']);
        $this->assertSame('3', $first->previous_snapshot['rows'][0]['jarak_aman_raw'], 'Nilai SPS disalin mentah, tanpa konversi.');
        $this->assertSame(2, $wo->fresh()->reports()->sole()->media()->count(), 'BEFORE + AFTER ada di laporan.');

        // Retry dengan kunci sama: satu laporan, satu observasi.
        $this->rowReport($wo, 'veg-3', ['vegetation_condition_note' => 'Dahan dipangkas, bebas dari kawat', 'vegetation_distance_value' => '2,5', 'vegetation_distance_unit' => 'm'])
            ->assertCreated()->assertJsonPath('meta.idempotent_replay', true);
        $this->rowReport($wo, 'veg-3', ['vegetation_condition_note' => 'Isi lain', 'vegetation_distance_value' => '2,5', 'vegetation_distance_unit' => 'm'])
            ->assertUnprocessable();
        $this->assertSame(1, VegetationObservation::query()->count());

        // Observasi kedua lewat INSPEKSI membentuk rantai riwayat; yang lama tidak berubah.
        $this->inspectionWithTree('PH-001', 'Tumbuh lagi mendekati kawat', '80', 'CM')->assertCreated();
        $second = VegetationObservation::query()->where('source', VegetationObservation::SOURCE_INSPEKSI)->sole();
        $this->assertSame($first->id, $second->previous_observation_id);
        $this->assertSame('INTERNAL', $second->previous_snapshot['origin']);
        $this->assertSame(['80', 'CM'], [$second->distance_raw, $second->distance_unit]);
        $this->assertNotNull($second->inspection_finding_id);

        $this->expectException(LogicException::class);
        $first->forceFill(['condition_note' => 'diubah'])->save();
    }

    public function test_vegetation_history_is_scoped_to_row_and_inspection_roles_and_legacy_reports_still_work(): void
    {
        $vegetationId = $this->vegetation(['id_pohon_raw' => 'PH-002']);
        $wo = $this->rowTreeWorkOrder($vegetationId, 'PH-002');
        $this->rowReport($wo, 'legacy-1')->assertCreated();
        $this->assertSame(0, VegetationObservation::query()->count(), 'Klien lama tanpa field vegetasi tetap diterima tanpa observasi.');

        $this->inspectionWithTree('PH-002', 'Bambu condong', '1.2', 'M')->assertCreated();
        $this->api($this->rowAccount)->getJson('/api/v1/mobile/vegetation/PH-002/observations')->assertOk()
            ->assertJsonPath('data.0.id_pohon', 'PH-002')->assertJsonPath('data.0.distance_unit', 'M')
            ->assertJsonPath('meta.available', true);
        $posko = $this->fieldAccount($this->poskoTeam, 'POSKO_WP05');
        $this->api($posko)->getJson('/api/v1/mobile/vegetation/PH-002/observations')->assertForbidden();

        $this->actingAs($this->admin)->get(route('admin.vegetation-observations.index', ['id_pohon' => 'PH-002']))->assertOk()
            ->assertSee('Bukan penilaian risiko')->assertSee('DATA SPS LEGACY')->assertSee('1.2 m');
    }

    public function test_without_wp05_schema_reports_and_pages_degrade_safely(): void
    {
        $vegetationId = $this->vegetation(['id_pohon_raw' => 'PH-003']);
        $wo = $this->rowTreeWorkOrder($vegetationId, 'PH-003');
        InspectionRowSchema::assume(false);
        // Data vegetasi tidak boleh dibuang diam-diam: 503 yang dapat dipulihkan, laporan tidak tersimpan.
        $this->rowReport($wo, 'noschema-1', ['vegetation_condition_note' => 'Dipangkas', 'vegetation_distance_value' => '3', 'vegetation_distance_unit' => 'M'])
            ->assertStatus(503)->assertHeader('Retry-After')->assertJsonPath('errors.code.0', 'VEGETATION_SCHEMA_UNAVAILABLE');
        $this->assertSame(0, $wo->fresh()->reports()->count());
        $this->assertSame(0, WorkOrderMedia::query()->count(), 'Foto tidak tersimpan sebagai yatim.');
        $this->inspectionWithTree('PH-003', 'Dekat kawat', '1', 'M')
            ->assertStatus(503)->assertJsonPath('errors.code.0', 'VEGETATION_SCHEMA_UNAVAILABLE');
        $this->assertSame(0, Inspection::query()->count());
        // Klien lama tanpa field vegetasi tetap berjalan.
        $this->rowReport($wo, 'noschema-2')->assertCreated();
        InspectionRowSchema::assume(true);
        $this->assertSame(0, VegetationObservation::query()->count());
        InspectionRowSchema::assume(false);
        $this->actingAs($this->admin)->get(route('admin.vegetation-observations.index'))->assertOk()->assertSee('data-wp05-schema-missing', false);
        $this->actingAs($this->admin)->get(route('admin.row.generator', ['work_date' => '2026-10-28']))->assertOk()->assertSee('belum dipasang');
        $this->artisan('row:generate-daily', ['--date' => '2026-10-28', '--generate' => true])->assertFailed();
    }

    public function test_row_vegetation_contract_rollout_requires_condition_and_distance_for_new_builds_only(): void
    {
        $vegetationId = $this->vegetation(['id_pohon_raw' => 'PH-010']);
        $wo = $this->rowTreeWorkOrder($vegetationId, 'PH-010');

        $this->rowReport($wo, 'c-1', ['vegetation_contract' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('vegetation_condition_note');
        $this->rowReport($wo, 'c-2', ['vegetation_contract' => 1, 'vegetation_condition_note' => 'Dipangkas'])
            ->assertUnprocessable()->assertJsonValidationErrors('vegetation_distance_value');
        $this->assertSame(0, $wo->fresh()->reports()->count());

        config(['row.report.require_vegetation' => true]);
        $this->rowReport($wo, 'c-3')->assertUnprocessable()->assertJsonValidationErrors('vegetation_condition_note');
        config(['row.report.require_vegetation' => false]);

        // Klien lama (tanpa kontrak) tetap diterima pada fase 1.
        $this->rowReport($wo, 'c-4')->assertCreated();
        $this->assertSame(0, VegetationObservation::query()->count());
    }

    public function test_observation_validation_state_follows_finding_validation_and_report_supersession(): void
    {
        $this->inspectionWithTree('PH-020', 'Dekat kawat', '1', 'M')->assertCreated();
        $observation = VegetationObservation::query()->sole();
        $finding = $observation->finding;
        $this->assertSame(VegetationObservation::VALIDATION_BELUM, $observation->validationState(), 'Tersimpan, tetapi belum tervalidasi.');
        $this->assertFalse($observation->isOperationalReference());

        foreach ([
            InspectionFinding::VALIDATION_PERLU_KOREKSI => VegetationObservation::VALIDATION_TIDAK_SAH,
            InspectionFinding::VALIDATION_DITOLAK => VegetationObservation::VALIDATION_TIDAK_SAH,
            InspectionFinding::VALIDATION_DISETUJUI => VegetationObservation::VALIDATION_TERVALIDASI,
        ] as $status => $expected) {
            $finding->forceFill(['validation_status' => $status])->save();
            $this->assertSame($expected, $observation->fresh()->validationState(), $status);
        }

        $rowAccount = $this->fieldAccount($this->rowTeam, 'ROW_VEG_STATE');
        $this->api($rowAccount)->getJson('/api/v1/mobile/vegetation/PH-020/observations')->assertOk()
            ->assertJsonPath('data.0.validation_state', VegetationObservation::VALIDATION_TERVALIDASI);

        $vegetationId = $this->vegetation(['id_pohon_raw' => 'PH-021']);
        $wo = $this->rowTreeWorkOrder($vegetationId, 'PH-021');
        $this->rowReport($wo, 'vs-1', ['vegetation_condition_note' => 'Dipangkas', 'vegetation_distance_value' => '3', 'vegetation_distance_unit' => 'M'])->assertCreated();
        $rowObservation = VegetationObservation::query()->where('id_pohon', 'PH-021')->sole();
        $report = $rowObservation->report;
        $this->assertNotSame(VegetationObservation::VALIDATION_DIGANTI, $rowObservation->validationState());
        $report->forceFill(['verification_status' => WorkOrderReport::VERIFICATION_DITOLAK])->save();
        $this->assertSame(VegetationObservation::VALIDATION_TIDAK_SAH, $rowObservation->fresh()->validationState());
        $report->forceFill(['verification_status' => WorkOrderReport::VERIFICATION_DISETUJUI, 'superseded_at' => now()])->save();
        $this->assertSame(VegetationObservation::VALIDATION_DIGANTI, $rowObservation->fresh()->validationState());
    }

    public function test_forwarded_follow_up_is_not_physical_completion_until_successor_finishes(): void
    {
        $pool = app(InspectionCandidatePool::class);
        $finding = $this->poskoFinding('F.REOG.9', 2);
        $make = fn (string $code, WorkOrderStatus $status, ?string $parent = null) => WorkOrder::create([
            'code' => $code, 'team_type' => WorkOrder::TEAM_POSKO, 'work_type' => WorkOrder::TYPE_PEMASANGAN_APKUK,
            'source' => WorkOrder::SOURCE_ADMIN_MANUAL, 'status' => $status, 'posko_id' => $this->posko->id,
            'penyulang_id' => $this->penyulang->id, 'work_date' => '2026-10-28', 'shift_code' => 'A', 'parent_work_order_id' => $parent,
        ]);
        $forwarded = $make('WO-FWD-1', WorkOrderStatus::SelesaiDiteruskan);
        $finding->forceFill(['follow_up_work_order_id' => $forwarded->id])->save();
        $state = fn () => $pool->classify($finding->fresh(['inspection.penyulang', 'followUpWorkOrder']));

        $this->assertSame(['state' => 'SUDAH_DITUGASKAN', 'reason' => 'DITERUSKAN_BELUM_SELESAI'], $state(), 'Tanpa WO lanjutan.');
        $child = $make('WO-FWD-2', WorkOrderStatus::Ditugaskan, $forwarded->id);
        $this->assertSame(['state' => 'SUDAH_DITUGASKAN', 'reason' => 'DITERUSKAN_BELUM_SELESAI'], $state());
        $child->forceFill(['status' => WorkOrderStatus::Dibatalkan])->save();
        $this->assertSame(['state' => 'TERTAHAN', 'reason' => 'DITERUSKAN_DIBATALKAN'], $state());
        $child->forceFill(['status' => WorkOrderStatus::Selesai])->save();
        $this->assertSame(['state' => 'SUDAH_DITANGANI', 'reason' => null], $state());
    }

    // ---------------------------------------------------------------- Helper

    private function poskoFinding(string $pole, ?int $quantity, string $status = InspectionFinding::VALIDATION_DISETUJUI, ?string $team = WorkOrder::TEAM_POSKO): InspectionFinding
    {
        $finding = $this->rowFinding([
            'suggested_team_type' => $team,
            'apkuk_no_tiang' => $pole === '' ? null : $pole,
            'apkuk_target_quantity' => $quantity,
            'validation_status' => $status,
        ]);
        $finding->media()->create(['disk' => 'local', 'storage_path' => 'inspections/x-'.$finding->id.'.jpg', 'sha256' => str_repeat('a', 64), 'mime_type' => 'image/jpeg', 'size_bytes' => 1, 'capture_source' => 'CAMERA', 'captured_at' => now(), 'uploaded_at' => now()]);

        return $finding;
    }

    private function rowFinding(array $overrides = []): InspectionFinding
    {
        $i = ++$this->sequence;
        $inspection = Inspection::create([
            'code' => 'INS-WP05-'.$i, 'field_team_id' => $this->inspeksiTeam->id, 'penyulang_id' => $this->penyulang->id,
            'section_name' => 'SEC PUGUNG', 'visited_at' => now()->subDay(), 'has_finding' => true,
            'source' => Inspection::SOURCE_ADMIN, 'inspection_type' => Inspection::TYPE_REGULAR,
        ]);

        return InspectionFinding::create(array_merge([
            'inspection_id' => $inspection->id, 'finding_code' => 'POHON_DEKAT', 'description' => 'Temuan WP05 nomor '.$i,
            'latitude' => -5.41 - ($i / 1000), 'longitude' => 105.42 + ($i / 1000), 'occurred_at' => now()->subDay(),
            'suggested_team_type' => WorkOrder::TEAM_ROW, 'validation_status' => InspectionFinding::VALIDATION_DISETUJUI,
        ], $overrides));
    }

    private function plannedRowFinding(): InspectionFinding
    {
        $finding = $this->rowFinding();
        app(RowInspectionPlanService::class)->save($finding, $this->admin, $this->rowTeam->id, WorkOrder::TYPE_PANGKAS);

        return $finding;
    }

    private function rowTreeWorkOrder(int $vegetationId, string $idPohon): WorkOrder
    {
        $this->flushHeaders();
        $this->actingAs($this->admin)->post(route('admin.team-work-orders.store', 'row'), [
            'work_type' => WorkOrder::TYPE_PANGKAS, 'penyulang_id' => $this->penyulang->id, 'target_id' => $vegetationId,
            'target_ref' => $idPohon, 'field_team_id' => $this->rowTeam->id, 'work_date' => '2026-10-28', 'due_date' => '2026-10-30',
        ])->assertSessionHasNoErrors();

        return WorkOrder::query()->where('team_type', WorkOrder::TEAM_ROW)->latest('created_at')->firstOrFail();
    }

    private function rowReport(WorkOrder $wo, string $key, array $extra = []): TestResponse
    {
        return $this->api($this->rowAccount)->post("/api/v1/mobile/work-orders/{$wo->id}/reports", array_merge([
            'client_request_id' => $key, 'report_type' => 'PEKERJAAN_SELESAI', 'notes' => 'Pemangkasan selesai',
            'latitude' => -5.2222, 'longitude' => 105.7777, 'personnel_names' => ['Joko ROW'],
            'photos_before' => [$this->photo('before.jpg')], 'photos_after' => [$this->photo('after.jpg')],
        ], $extra), ['Accept' => 'application/json']);
    }

    private function inspectionWithTree(string $idPohon, string $note, string $distance, string $unit): TestResponse
    {
        $account = User::query()->where('username', 'INS_TREE')->first() ?? $this->fieldAccount($this->inspeksiTeam, 'INS_TREE');

        return $this->api($account)->post('/api/v1/mobile/inspections', [
            'client_request_id' => 'ins-'.$idPohon.'-'.(++$this->sequence),
            'penyulang_id' => $this->penyulang->id, 'visited_at' => now()->subHour()->toIso8601String(),
            'latitude' => -5.2222, 'longitude' => 105.7777, 'personnel_names' => ['Rina Inspeksi'],
            'findings' => [[
                'finding_code' => 'POHON_DEKAT', 'description' => 'Pohon mendekati jaringan', 'latitude' => -5.2222, 'longitude' => 105.7777,
                'suggested_team_type' => 'ROW', 'vegetation_id_pohon' => $idPohon, 'vegetation_condition_note' => $note,
                'vegetation_distance_value' => $distance, 'vegetation_distance_unit' => $unit,
                'photos' => [$this->photo('temuan.jpg')],
            ]],
        ], ['Accept' => 'application/json']);
    }

    private function api(User $account): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$account->createToken('HP', ['field'])->plainTextToken)->withHeader('Accept', 'application/json');
    }
}
