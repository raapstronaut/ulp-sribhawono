<?php

namespace Tests\Feature\Operations;

use App\Enums\WorkOrderStatus;
use App\Models\ApkukQuotaLedgerEntry;
use App\Models\ApkukShiftAllocation;
use App\Models\AuditLog;
use App\Models\FieldFinding;
use App\Models\FieldTeam;
use App\Models\P0Item;
use App\Models\PasilaSession;
use App\Models\Penyulang;
use App\Models\Posko;
use App\Models\ReferenceCode;
use App\Models\User;
use App\Models\WorkEscalation;
use App\Models\WorkOrder;
use App\Models\WorkOrderLocationTarget;
use App\Models\WorkOrderMedia;
use App\Models\WorkOrderReport;
use App\Models\WorkOrderStatusLog;
use App\Services\Pasila\PasilaReadinessGate;
use App\Services\Pasila\PasilaShiftOpener;
use App\Services\ShiftService;
use App\Support\FieldWorkflowSchema;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * WP-03 — P0 lapangan POSKO, konversi P0 tidak tuntas menjadi temuan, dan limpahan UTAMA/INDEPENDEN.
 * Data simulasi pada database uji terisolasi (SQLite in-memory); tidak menyentuh database bisnis.
 *
 * Waktu uji: 29 Okt 2026 09:00 WIB (Shift A hari operasional 29). PUGUNG memegang LBSM BEDANA (BEDANA)
 * dan LBSM GUNUNG MAS (REOG); WAY JEPARA memegang REC BRAJA DEWA.
 */
class FieldP0WorkflowTest extends OperationsTestCase
{
    private Posko $wayJepara;

    private FieldTeam $wayJeparaTeam;

    private User $pugungAccount;

    private PasilaSession $session;

    private WorkOrder $daily;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::create(2026, 10, 29, 9, 0, 0, ShiftService::TIMEZONE));
        FieldWorkflowSchema::flush();
        config(['pasila.opener.enabled' => true, 'pasila.p0.field_workflow_enabled' => true]);
        $this->wayJepara = Posko::create(['kode_posko' => 'WAY JEPARA', 'nama_posko' => 'WAY JEPARA']);
        Penyulang::create(['kode_penyulang' => 'BEDANA', 'nama_penyulang' => 'BEDANA']);
        $this->wayJeparaTeam = FieldTeam::create(['code' => 'POSKO-WJ', 'name' => 'Tim Way Jepara', 'role' => 'POSKO', 'posko_id' => $this->wayJepara->id]);
        foreach ([['REOG', 'LBSM GUNUNG MAS', 'PUGUNG'], [null, 'REC BRAJA DEWA', 'WAY JEPARA'], ['BEDANA', 'LBSM BEDANA', 'PUGUNG']] as $i => [$p, $s, $k]) {
            DB::table('section_pic_source_rows')->insert(['penyulang_raw' => $p, 'pemutus_raw' => $s, 'posko_pic_raw' => $k, 'source_row_number' => $i + 2, 'created_at' => now(), 'updated_at' => now()]);
        }
        ReferenceCode::create(['category' => ReferenceCode::CATEGORY_PASILA_FINDING, 'code' => 'POHON_DEKAT_JTM', 'label' => 'Pohon dekat JTM']);

        $this->seedGeneratorReadinessForCurrentShift();
        app(PasilaShiftOpener::class)->openCurrent(PasilaSession::TRIGGER_CLI);
        $this->session = PasilaSession::query()->where('posko_id', $this->posko->id)->with('shiftInstance')->sole();
        $this->pugungAccount = $this->fieldAccount($this->poskoTeam, 'posko_pugung_app');

        $this->actingAs($this->admin)->post(route('admin.work-orders.store'), [
            'apkuk_id' => $this->apkuk(['section' => 'LBSM GUNUNG MAS']),
            'posko_id' => $this->posko->id,
            'work_date' => '2026-10-29',
            'shift_code' => 'A',
        ])->assertSessionHasNoErrors();
        $this->daily = WorkOrder::query()->apkuk()->sole();
    }

    protected function tearDown(): void
    {
        FieldWorkflowSchema::flush();
        parent::tearDown();
    }

    public function test_rollout_guard_is_off_by_default_and_blocks_only_mutations(): void
    {
        config(['pasila.p0.field_workflow_enabled' => false]);
        $this->startDaily();

        $this->createP0(['client_request_id' => 'p0-off'])->assertForbidden()->assertJsonPath('errors.code.0', 'FIELD_P0_DISABLED');
        $this->api($this->pugungAccount)->postJson('/api/v1/mobile/p0', [])->assertForbidden()->assertJsonPath('errors.code.0', 'FIELD_P0_DISABLED');
        $this->assertSame(0, P0Item::query()->count());
        // Baca dan rekonsiliasi tetap tersedia: 404 = belum ada kiriman dengan kunci ini, bukan kegagalan.
        $this->api($this->pugungAccount)->getJson('/api/v1/mobile/p0')->assertOk()->assertJsonPath('data', []);
        $this->api($this->pugungAccount)->getJson('/api/v1/mobile/p0/by-client-request-id/p0-off')->assertNotFound();
        // Klasifikasi limpahan juga di balik flag; tanpa jenis, perilaku lama tetap berlaku.
        $this->escalate($this->daily, ['client_request_id' => 'esc-off', 'escalation_kind' => 'INDEPENDEN'])->assertUnprocessable()->assertJsonValidationErrors('escalation_kind');
        $this->escalate($this->daily, ['client_request_id' => 'esc-legacy'])->assertCreated()->assertJsonPath('data.escalation_kind', null);
        $this->assertFalse((bool) config('pasila.p0.field_workflow_enabled'));
    }

    public function test_field_p0_from_a_daily_work_order_needs_no_acc_and_stays_outside_quota(): void
    {
        $this->createP0(['client_request_id' => 'p0-belum-mulai'])->assertUnprocessable()->assertJsonValidationErrors('source_id');
        $this->startDaily();
        $before = $this->quotaState();

        $response = $this->createP0(['client_request_id' => 'p0-wo-1'])->assertCreated()
            ->assertJsonPath('meta.idempotent_replay', false)
            ->assertJsonPath('data.pasila_session', null)
            ->assertJsonPath('data.source_type', P0Item::SOURCE_WORK_ORDER)
            ->assertJsonPath('data.source_work_order.code', $this->daily->code)
            ->assertJsonPath('data.workflow_version', P0Item::WORKFLOW_FIELD_V1)
            ->assertJsonPath('data.stage', P0Item::STAGE_AKTIF);
        $item = P0Item::query()->sole();
        $wo = $item->workOrder;

        $this->assertSame([P0Item::ORIGIN_FIELD, P0Item::APPROVAL_TIDAK_PERLU, null, $this->daily->id, $this->poskoTeam->id, '2026-10-29', 'A', 'LBSM GUNUNG MAS'],
            [$item->origin, $item->approval_status, $item->pasila_session_id, $item->source_work_order_id, $item->field_team_id, $item->operational_date->toDateString(), $item->shift_code, $item->section_name]);
        $this->assertStringStartsWith('P0L-20261029A-PUGUNG-', $item->code);
        $this->assertSame([WorkOrder::TYPE_P0, WorkOrder::SOURCE_FIELD_P0, WorkOrderStatus::Ditugaskan, $this->poskoTeam->id, $this->daily->id, 'A'],
            [$wo->work_type, $wo->source, $wo->status, $wo->field_team_id, $wo->parent_work_order_id, $wo->shift_code]);
        $target = $wo->locationTarget;
        $this->assertSame([WorkOrderLocationTarget::TYPE_TEMUAN_LAPANGAN, 'P0L:'.$item->id, 'POSKO|P0|P0L:'.$item->id], [$target->target_type, $target->target_key, $target->active_target_key]);
        $this->assertSame(WorkOrderStatus::Dikerjakan, $this->daily->refresh()->status, 'WO harian tetap berjalan.');
        $this->assertSame(1, AuditLog::query()->where('entity_type', 'p0_item')->where('action', AuditLog::ACTION_CREATED)->count());

        // Di luar kuota APKUK: tidak ada alokasi/ledger, jumlah WO APKUK tidak berubah, gerbang PASILA sama.
        $this->assertSame($before, $this->quotaState());

        // Retry identik → record sama; isi berbeda dengan kunci sama → 422 yang jelas.
        $this->createP0(['client_request_id' => 'p0-wo-1'])->assertCreated()->assertJsonPath('meta.idempotent_replay', true)->assertJsonPath('data.id', $item->id);
        $this->createP0(['client_request_id' => 'p0-wo-1', 'description' => 'Isi lain untuk kunci yang sama'])->assertUnprocessable()->assertJsonValidationErrors('client_request_id');
        $this->assertSame(1, P0Item::query()->count());
        $this->assertSame(2, WorkOrder::query()->count());

        // Rekonsiliasi: hanya tim pengirim; diterima ≠ diverifikasi.
        $this->api($this->pugungAccount)->getJson('/api/v1/mobile/p0/by-client-request-id/p0-wo-1')->assertOk()
            ->assertJsonPath('data.submission_status', 'DITERIMA')->assertJsonPath('data.id', $item->id)->assertJsonPath('data.stage', P0Item::STAGE_AKTIF);
        $other = $this->fieldAccount(FieldTeam::create(['code' => 'POSKO-PUGUNG-B', 'name' => 'Tim Pugung B', 'role' => 'POSKO', 'posko_id' => $this->posko->id]), 'posko_pugung_b');
        $this->api($other)->getJson('/api/v1/mobile/p0/by-client-request-id/p0-wo-1')->assertNotFound();
        $this->api($other)->postJson('/api/v1/mobile/p0', $this->p0Payload(['client_request_id' => 'p0-wo-1']))->assertUnprocessable();

        // Tidak ada P0 dari WO tim lain, dari non-POSKO, atau dari sumber yang tidak dikenal.
        $this->api($this->fieldAccount($this->wayJeparaTeam, 'posko_wj'))->postJson('/api/v1/mobile/p0', $this->p0Payload(['client_request_id' => 'p0-wj']))->assertUnprocessable()->assertJsonValidationErrors('source_id');
        $this->api($this->fieldAccount($this->harsusTeam, 'harsus_app'))->postJson('/api/v1/mobile/p0', $this->p0Payload(['client_request_id' => 'p0-harsus']))->assertForbidden();
        $this->createP0(['client_request_id' => 'p0-src', 'source_type' => 'PASILA_FINDING'])->assertUnprocessable()->assertJsonValidationErrors('source_type');
        $this->assertSame(1, P0Item::query()->count());

        // Daftar/detail mobile: P0 lapangan terlihat oleh tim; work-feed menandai tanpa sesi PASILA.
        $this->api($this->pugungAccount)->getJson('/api/v1/mobile/p0')->assertOk()->assertJsonPath('data.0.id', $item->id)->assertJsonPath('data.0.pasila_session', null);
        $this->api($this->pugungAccount)->getJson("/api/v1/mobile/work-orders/{$wo->id}")->assertOk()
            ->assertJsonPath('data.p0.pasila_session_code', null)->assertJsonPath('data.p0.source_work_order_id', $this->daily->id);
    }

    public function test_field_p0_from_a_pasila_session_uses_the_session_window_and_section_ownership(): void
    {
        $inside = $this->session->shiftInstance->starts_at->copy()->addMinutes(20)->toIso8601String();
        $this->createP0(['client_request_id' => 'p0-psl', 'source_type' => P0Item::SOURCE_PASILA_SESSION, 'source_id' => $this->session->id, 'section' => 'LBSM BEDANA', 'occurred_at' => $inside])
            ->assertCreated()->assertJsonPath('data.pasila_session.code', $this->session->code);
        $item = P0Item::query()->sole();
        $this->assertSame([$this->session->id, 'LBSM BEDANA', 'BEDANA', null], [$item->pasila_session_id, $item->section_name, $item->penyulang->kode_penyulang, $item->source_work_order_id]);

        $outside = $this->session->shiftInstance->starts_at->copy()->subMinutes(5)->toIso8601String();
        $this->createP0(['client_request_id' => 'p0-psl-2', 'source_type' => P0Item::SOURCE_PASILA_SESSION, 'source_id' => $this->session->id, 'section' => 'LBSM BEDANA', 'occurred_at' => $outside])
            ->assertUnprocessable()->assertJsonValidationErrors('occurred_at');
        $this->createP0(['client_request_id' => 'p0-psl-3', 'source_type' => P0Item::SOURCE_PASILA_SESSION, 'source_id' => $this->session->id, 'section' => 'REC BRAJA DEWA'])
            ->assertUnprocessable()->assertJsonValidationErrors('section');
        $wjSession = PasilaSession::query()->where('posko_id', $this->wayJepara->id)->sole();
        $this->createP0(['client_request_id' => 'p0-psl-4', 'source_type' => P0Item::SOURCE_PASILA_SESSION, 'source_id' => $wjSession->id, 'section' => 'REC BRAJA DEWA'])
            ->assertUnprocessable()->assertJsonValidationErrors('source_id');
        $this->assertSame(1, P0Item::query()->count());

        // P0 tidak membuka atau menutup PASILA; sesi tetap terbuka.
        $this->assertSame($this->session->status, $this->session->refresh()->status);
        $this->flushHeaders();
        $this->actingAs($this->admin)->get(route('admin.pasila.show', ['posko' => $this->posko, 'work_date' => '2026-10-29', 'shift_code' => 'A']))->assertOk()->assertSee($item->code);
    }

    public function test_tl_teknik_verifies_with_before_and_after_and_rejection_keeps_evidence_without_replacement(): void
    {
        $item = $this->fieldP0();
        $wo = $item->workOrder;
        $this->api($this->pugungAccount)->postJson("/api/v1/mobile/work-orders/{$wo->id}/start")->assertOk();
        $this->report($wo, 'p0-rep-1', ['photos_after' => []])->assertUnprocessable()->assertJsonValidationErrors('photos');
        $this->report($wo, 'p0-rep-1')->assertCreated()->assertJsonPath('data.work_order.status', 'MENUNGGU_VERIFIKASI');
        $this->assertSame(P0Item::STAGE_MENUNGGU_VERIFIKASI, $item->refresh()->stage());

        // Petugas lapangan tidak dapat memverifikasi laporannya sendiri (rute Admin).
        $report = WorkOrderReport::query()->where('work_order_id', $wo->id)->sole();
        $this->flushHeaders();
        $this->actingAs($this->pugungAccount)->post(route('admin.reviews.reports.approve', $report))->assertForbidden();

        $this->actingAs($this->admin)->post(route('admin.reviews.reports.reject', $report), ['review_note' => 'Foto AFTER kurang jelas'])->assertSessionHasNoErrors();
        $this->assertSame([WorkOrderStatus::Ditugaskan, P0Item::STAGE_AKTIF, 2], [$wo->refresh()->status, $item->refresh()->stage(), WorkOrderMedia::query()->where('work_order_id', $wo->id)->count()]);
        $this->assertSame(1, P0Item::query()->count(), 'Penolakan hasil tidak mewajibkan atau membuat P0 pengganti.');

        $this->api($this->pugungAccount)->postJson("/api/v1/mobile/work-orders/{$wo->id}/start")->assertOk();
        $this->report($wo, 'p0-rep-2')->assertCreated();
        $second = WorkOrderReport::query()->where('client_request_id', 'p0-rep-2')->sole();
        $this->flushHeaders();
        $this->actingAs($this->admin)->post(route('admin.reviews.reports.approve', $second))->assertSessionHasNoErrors();
        $this->assertSame([WorkOrderStatus::Selesai, P0Item::STAGE_SELESAI, 4], [$wo->refresh()->status, $item->refresh()->stage(), WorkOrderMedia::query()->where('work_order_id', $wo->id)->count()]);
    }

    public function test_unfinished_p0_becomes_one_finding_atomically_and_idempotently(): void
    {
        $item = $this->fieldP0();
        $wo = $item->workOrder;
        $this->api($this->pugungAccount)->postJson("/api/v1/mobile/work-orders/{$wo->id}/start")->assertOk();

        $this->toFinding($item, ['client_request_id' => 'tmn-1', 'reason' => 'pendek'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $response = $this->toFinding($item, ['client_request_id' => 'tmn-1'])->assertCreated()
            ->assertJsonPath('meta.idempotent_replay', false)
            ->assertJsonPath('data.validation_status', FieldFinding::VALIDATION_MENUNGGU)
            ->assertJsonPath('data.photo_counts.before', 1);
        $finding = FieldFinding::query()->sole();

        $this->assertSame([$item->id, $wo->id, $this->daily->id, null, $this->posko->id, $this->poskoTeam->id, '2026-10-29', 'A', 'LBSM GUNUNG MAS'],
            [$finding->p0_item_id, $finding->source_work_order_id, $finding->origin_work_order_id, $finding->pasila_session_id, $finding->posko_id, $finding->field_team_id, $finding->operational_date->toDateString(), $finding->shift_code, $finding->section_name]);
        $wo->refresh();
        $this->assertSame([WorkOrderStatus::SelesaiDiteruskan, null, null], [$wo->status, $wo->completed_at, $wo->locationTarget->active_target_key]);
        $this->assertSame([P0Item::STAGE_MENJADI_TEMUAN, 1], [$item->refresh()->stage(), WorkOrderMedia::query()->where('field_finding_id', $finding->id)->count()]);
        $log = WorkOrderStatusLog::query()->where('work_order_id', $wo->id)->where('action', WorkOrderStatusLog::ACTION_P0_CONVERTED_TO_FINDING)->sole();
        $this->assertSame([$finding->id, false], [$log->payload['field_finding_id'], $log->payload['physical_completion']]);

        // Replay identik: sama, tanpa media ganda. Kunci lain → 409, tidak ada temuan ganda.
        $this->toFinding($item, ['client_request_id' => 'tmn-1'])->assertCreated()->assertJsonPath('meta.idempotent_replay', true)->assertJsonPath('data.id', $finding->id);
        $this->toFinding($item, ['client_request_id' => 'tmn-2'])->assertConflict();
        $this->assertSame([1, 1], [FieldFinding::query()->count(), WorkOrderMedia::query()->where('field_finding_id', $finding->id)->count()]);
        $this->api($this->pugungAccount)->getJson("/api/v1/mobile/p0/{$item->id}/findings/by-client-request-id/tmn-1")->assertOk()->assertJsonPath('data.id', $finding->id);
        $this->api($this->pugungAccount)->getJson("/api/v1/mobile/p0/{$item->id}/findings/by-client-request-id/tmn-x")->assertNotFound();

        // Klien lama: tahap legacy tidak aktif; filter MENJADI_TEMUAN dan SELESAI_DITERUSKAN terpisah.
        $this->api($this->pugungAccount)->getJson('/api/v1/mobile/p0')->assertOk()
            ->assertJsonPath('data.0.stage', P0Item::STAGE_TIDAK_DILANJUTKAN)->assertJsonPath('data.0.monitoring_stage', P0Item::STAGE_MENJADI_TEMUAN)
            ->assertJsonPath('data.0.field_finding.code', $finding->code);
        $this->api($this->pugungAccount)->getJson('/api/v1/mobile/p0?stage=MENJADI_TEMUAN')->assertOk()->assertJsonCount(1, 'data');
        $this->api($this->pugungAccount)->getJson('/api/v1/mobile/p0?stage=SELESAI_DITERUSKAN')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_completed_or_other_posko_p0_cannot_be_converted(): void
    {
        $item = $this->fieldP0();
        $this->toFinding($item, ['client_request_id' => 'tmn-wj'], $this->fieldAccount($this->wayJeparaTeam, 'posko_wj'))->assertNotFound();
        $item->workOrder->forceFill(['status' => WorkOrderStatus::Selesai])->save();
        $this->toFinding($item, ['client_request_id' => 'tmn-done'])->assertConflict();
        $this->assertSame(0, FieldFinding::query()->count());
    }

    public function test_tl_teknik_validates_a_finding_into_exactly_one_follow_up(): void
    {
        $finding = $this->convertedFinding();
        $this->flushHeaders();
        $admin = $this->actingAs($this->admin);
        $admin->get(route('admin.reviews.index', ['category' => 'field_findings']))->assertOk()->assertSee($finding->code)->assertSee('Temuan lapangan POSKO');

        $admin->post(route('admin.reviews.field-findings.reject', $finding), ['review_note' => 'x'])->assertSessionHasErrors('review_note');
        $admin->post(route('admin.reviews.field-findings.approve', $finding), ['team_type' => 'ROW', 'work_type' => WorkOrder::TYPE_PANGKAS, 'work_date' => '2026-10-29', 'due_date' => '2026-10-30'])
            ->assertSessionHasNoErrors();
        $finding->refresh();
        $child = $finding->followUpWorkOrder;
        $this->assertSame([FieldFinding::VALIDATION_DISETUJUI, 'ROW', WorkOrder::SOURCE_FIELD_FINDING, $finding->source_work_order_id, WorkOrderLocationTarget::TYPE_WORK_ORDER],
            [$finding->validation_status, $finding->follow_up_team_type, $child->source, $child->parent_work_order_id, $child->locationTarget->target_type]);
        $this->assertSame('FF:'.$finding->id, $child->locationTarget->target_key);
        $admin->post(route('admin.reviews.field-findings.approve', $finding), ['team_type' => 'HARSUS', 'work_type' => WorkOrder::TYPE_PEKERJAAN_KHUSUS, 'work_date' => '2026-10-29', 'due_date' => '2026-10-30'])
            ->assertSessionHasErrors('workflow');
        $this->assertSame(1, WorkOrder::query()->where('source', WorkOrder::SOURCE_FIELD_FINDING)->count());
        $admin->get(route('admin.p0.show', $finding->p0Item))->assertOk()->assertSee($child->code)->assertSee('P0 tidak tuntas');
    }

    public function test_finding_follow_up_to_posko_issues_a_new_p0_without_carry_over(): void
    {
        $finding = $this->convertedFinding();
        $this->flushHeaders();
        $this->actingAs($this->admin)->post(route('admin.reviews.field-findings.approve', $finding), ['team_type' => 'POSKO', 'work_date' => '2026-10-29', 'shift_code' => 'B'])
            ->assertSessionHasNoErrors();
        $followUp = P0Item::query()->where('field_finding_id', $finding->id)->sole();
        $this->assertSame([P0Item::SOURCE_FIELD_FINDING, P0Item::APPROVAL_TIDAK_PERLU, 'B', WorkOrder::SOURCE_FIELD_FINDING, null],
            [$followUp->source_type, $followUp->approval_status, $followUp->workOrder->shift_code, $followUp->workOrder->source, $followUp->pasila_session_id]);
        $this->assertSame(P0Item::STAGE_MENJADI_TEMUAN, $finding->p0Item->stage(), 'P0 asal tetap tercatat sebagai temuan.');

        $other = $this->convertedFinding('tmn-reject', 'p0-reject');
        $this->actingAs($this->admin)->post(route('admin.reviews.field-findings.reject', $other), ['review_note' => 'Sudah ditangani pihak lain'])->assertSessionHasNoErrors();
        $this->assertSame([FieldFinding::VALIDATION_DITOLAK, null], [$other->refresh()->validation_status, $other->follow_up_work_order_id]);
        $this->assertSame(1, AuditLog::query()->where('entity_type', 'field_finding')->where('action', AuditLog::ACTION_REJECTED)->count());
    }

    public function test_independent_escalation_leaves_the_parent_and_main_escalation_forwards_it(): void
    {
        $this->startDaily();
        $this->escalate($this->daily, ['client_request_id' => 'esc-ind-1', 'escalation_kind' => 'INDEPENDEN', 'latitude' => -5.3, 'longitude' => 105.8, 'asset_label' => 'Tiang miring'])
            ->assertCreated()->assertJsonPath('data.escalation_kind', 'INDEPENDEN');
        $this->escalate($this->daily, ['client_request_id' => 'esc-ind-2', 'escalation_kind' => 'INDEPENDEN', 'note' => 'Temuan kedua di titik lain'])->assertCreated();
        $this->escalate($this->daily, ['client_request_id' => 'esc-ind-1', 'escalation_kind' => 'INDEPENDEN', 'latitude' => -5.3, 'longitude' => 105.8, 'asset_label' => 'Tiang miring'])
            ->assertCreated()->assertJsonPath('meta.idempotent_replay', true);
        $this->api($this->pugungAccount)->getJson("/api/v1/mobile/work-orders/{$this->daily->id}/escalations/by-client-request-id/esc-ind-1")->assertOk()
            ->assertJsonPath('data.submission_status', 'DITERIMA')->assertJsonPath('data.status', WorkEscalation::STATUS_MENUNGGU_ACC);
        $this->assertSame(2, WorkEscalation::query()->count());

        // Laporan WO induk tetap bisa diselesaikan; INDEPENDEN masih dapat diproses sesudahnya.
        $this->report($this->daily, 'daily-done', ['report_type' => WorkOrderReport::TYPE_PEMASANGAN_SELESAI, 'installed_quantity' => 3])->assertCreated();
        $this->flushHeaders();
        $dailyReport = WorkOrderReport::query()->where('client_request_id', 'daily-done')->sole();
        if ($dailyReport->verification_status === WorkOrderReport::VERIFICATION_MENUNGGU) {
            $this->actingAs($this->admin)->post(route('admin.reviews.reports.approve', $dailyReport))->assertSessionHasNoErrors();
        }
        $this->assertSame(WorkOrderStatus::Selesai, $this->daily->refresh()->status);

        $independent = WorkEscalation::query()->where('client_request_id', 'esc-ind-1')->sole();
        $this->actingAs($this->admin)->post(route('admin.reviews.escalations.approve', $independent), ['work_date' => '2026-10-29', 'due_date' => '2026-10-30'])->assertSessionHasNoErrors();
        $independent->refresh();
        $child = $independent->childWorkOrder;
        $this->assertSame([WorkEscalation::STATUS_DISETUJUI, WorkOrderStatus::Selesai, WorkOrderLocationTarget::TYPE_WORK_ORDER, '-5.3000000', 'Tiang miring'],
            [$independent->status, $this->daily->refresh()->status, $child->locationTarget->target_type, (string) $child->locationTarget->latitude, $child->locationTarget->label]);
        $this->actingAs($this->admin)->get(route('admin.work-orders.show', $this->daily))->assertOk()->assertSee('Temuan tambahan independen')->assertSee('WO induk tidak berubah');

        // UTAMA pada WO lain: induk Selesai Diteruskan hanya bila child berhasil dibuat.
        $item = $this->fieldP0('p0-utama');
        $this->api($this->pugungAccount)->postJson("/api/v1/mobile/work-orders/{$item->work_order_id}/start")->assertOk();
        $this->escalate($item->workOrder, ['client_request_id' => 'esc-utama', 'escalation_kind' => 'UTAMA'])->assertCreated();
        $this->escalate($item->workOrder, ['client_request_id' => 'esc-utama-2', 'escalation_kind' => 'UTAMA'])->assertUnprocessable();
        $main = WorkEscalation::query()->where('client_request_id', 'esc-utama')->sole();
        $this->flushHeaders();
        $this->actingAs($this->admin)->post(route('admin.reviews.escalations.approve', $main), ['work_date' => '2026-10-29', 'due_date' => '2026-10-30', 'field_team_id' => $this->rowTeam->id])
            ->assertSessionHasErrors('field_team_id');
        $this->assertSame([WorkOrderStatus::Dikerjakan, WorkEscalation::STATUS_MENUNGGU_ACC], [$item->workOrder->refresh()->status, $main->refresh()->status], 'Gagal membuat child → induk tidak terminal.');
        $this->actingAs($this->admin)->post(route('admin.reviews.escalations.approve', $main), ['work_date' => '2026-10-29', 'due_date' => '2026-10-30'])->assertSessionHasNoErrors();
        $this->assertSame(WorkOrderStatus::SelesaiDiteruskan, $item->workOrder->refresh()->status);
        $this->assertSame(P0Item::STAGE_SELESAI_DITERUSKAN, $item->refresh()->stage(), 'Limpahan bukan konversi menjadi temuan.');
    }

    public function test_legacy_escalation_without_kind_is_classified_at_acc_not_guessed(): void
    {
        $this->startDaily();
        $this->escalate($this->daily, ['client_request_id' => 'esc-lama'])->assertCreated()->assertJsonPath('data.escalation_kind', null);
        $escalation = WorkEscalation::query()->sole();
        $this->assertNull($escalation->escalation_kind);
        $this->flushHeaders();
        $this->actingAs($this->admin)->get(route('admin.reviews.index', ['category' => 'escalations']))->assertOk()->assertSee('Legacy (belum diklasifikasi)')->assertSee('limpahan lama tidak ditebak');

        $this->actingAs($this->admin)->post(route('admin.reviews.escalations.approve', $escalation), ['work_date' => '2026-10-29', 'due_date' => '2026-10-30'])->assertSessionHasErrors('escalation_kind');
        $this->assertSame([WorkOrderStatus::Dikerjakan, null], [$this->daily->refresh()->status, $escalation->refresh()->escalation_kind]);
        $this->actingAs($this->admin)->post(route('admin.reviews.escalations.approve', $escalation), ['work_date' => '2026-10-29', 'due_date' => '2026-10-30', 'escalation_kind' => 'UTAMA'])->assertSessionHasNoErrors();
        $this->assertSame([WorkEscalation::KIND_UTAMA, WorkOrderStatus::SelesaiDiteruskan], [$escalation->refresh()->escalation_kind, $this->daily->refresh()->status]);
    }

    public function test_with_the_flag_off_legacy_escalation_acc_keeps_the_old_behaviour(): void
    {
        $this->startDaily();
        $this->escalate($this->daily, ['client_request_id' => 'esc-flag-off'])->assertCreated();
        config(['pasila.p0.field_workflow_enabled' => false]);
        $escalation = WorkEscalation::query()->sole();
        $this->flushHeaders();
        $this->actingAs($this->admin)->get(route('admin.reviews.index', ['category' => 'escalations']))->assertOk()->assertDontSee('limpahan lama tidak ditebak');
        $this->actingAs($this->admin)->post(route('admin.reviews.escalations.approve', $escalation), ['work_date' => '2026-10-29', 'due_date' => '2026-10-30'])->assertSessionHasNoErrors();
        $this->assertSame([null, WorkOrderStatus::SelesaiDiteruskan], [$escalation->refresh()->escalation_kind, $this->daily->refresh()->status], 'Flag mati: tidak ada klasifikasi tebakan.');
    }

    public function test_cancelled_source_cannot_raise_an_independent_escalation(): void
    {
        $this->startDaily();
        $this->daily->forceFill(['status' => WorkOrderStatus::Dibatalkan])->save();
        $this->escalate($this->daily, ['client_request_id' => 'esc-batal', 'escalation_kind' => 'INDEPENDEN'])->assertConflict();
        $this->assertSame(0, WorkEscalation::query()->count());
    }

    public function test_admin_sees_sources_overdue_p0_and_reconciliation_for_field_records(): void
    {
        $item = $this->fieldP0();
        $finding = $this->convertedFinding('tmn-adm', 'p0-adm');
        $this->flushHeaders();
        $admin = $this->actingAs($this->admin);
        $admin->get(route('admin.p0.index'))->assertOk()->assertSee('data-p0-source-kind="WO_HARIAN"', false)->assertSee($this->daily->code)
            ->assertDontSee('Admin wajib membuat P0 manual pengganti')->assertDontSee('P0 hanya dibuat dari temuan PASILA');
        $admin->get(route('admin.p0.show', $item))->assertOk()->assertSee('WO harian sumber')->assertSee('P0 lapangan (WP-03)')->assertDontSee('pengganti masih wajib');
        $admin->get(route('admin.pasila.index'))->assertOk()->assertDontSee('hanya diterbitkan Admin');

        $this->travelTo(Carbon::create(2026, 10, 29, 17, 0, 0, ShiftService::TIMEZONE));
        $this->assertTrue($item->refresh()->isOverdue());
        $admin->get(route('admin.p0.index'))->assertOk()->assertSee('P0 belum tertangani')->assertSee('data-p0-overdue-list="1"', false);
        $this->assertSame([WorkOrderStatus::Ditugaskan, 'A'], [$item->workOrder->refresh()->status, $item->workOrder->shift_code], 'Tidak ada carry-over otomatis.');
        $this->assertSame(1, FieldFinding::query()->count(), 'Tidak ada temuan otomatis di akhir shift.');

        $admin->get(route('admin.submission-reconciliation.index', ['client_request_id' => 'p0-wo-1']))->assertOk()->assertSee('P0 lapangan POSKO')->assertSee($item->code);
        $admin->get(route('admin.submission-reconciliation.index', ['client_request_id' => 'tmn-adm']))->assertOk()->assertSee('Temuan lapangan (P0 tidak tuntas)')->assertSee($finding->code);
    }

    public function test_without_the_wp03_schema_pages_and_api_stay_in_legacy_mode(): void
    {
        $this->startDaily();
        $this->escalate($this->daily, ['client_request_id' => 'esc-legacy-mode'])->assertCreated();
        FieldWorkflowSchema::assume(false);

        $this->createP0(['client_request_id' => 'p0-legacy'])->assertForbidden()->assertJsonPath('errors.code.0', 'FIELD_P0_DISABLED');
        $this->api($this->pugungAccount)->getJson('/api/v1/mobile/p0')->assertOk();
        $this->api($this->pugungAccount)->getJson('/api/v1/mobile/p0/by-client-request-id/p0-legacy')->assertNotFound();
        $this->flushHeaders();
        $admin = $this->actingAs($this->admin);
        foreach ([route('admin.p0.index'), route('admin.reviews.index'), route('admin.reviews.index', ['category' => 'field_findings']), route('admin.reviews.index', ['category' => 'escalations']),
            route('admin.work-orders.show', $this->daily), route('admin.pasila.index'), route('admin.submission-reconciliation.index', ['client_request_id' => 'esc-legacy-mode'])] as $url) {
            $admin->get($url)->assertOk()->assertDontSee('Legacy (belum diklasifikasi)');
        }
        $admin->get(route('admin.reviews.index', ['category' => 'field_findings']))->assertSee('migrasi WP-03 belum diterapkan');
        // ACC tanpa skema: perilaku lama (UTAMA) tanpa kolom baru.
        $admin->post(route('admin.reviews.escalations.approve', WorkEscalation::query()->sole()), ['work_date' => '2026-10-29', 'due_date' => '2026-10-30'])->assertSessionHasNoErrors();
        $this->assertSame(WorkOrderStatus::SelesaiDiteruskan, $this->daily->refresh()->status);
    }

    // --- helpers -------------------------------------------------------------------------

    public function test_wp09b_field_finding_photos_are_readable_only_through_their_own_p0(): void
    {
        $finding = $this->convertedFinding();
        $item = $finding->p0Item;
        $photo = WorkOrderMedia::query()->where('field_finding_id', $finding->id)->sole();

        $url = "/api/v1/mobile/p0/{$item->id}/field-finding/media/{$photo->id}";
        $this->api($this->pugungAccount)->getJson("/api/v1/mobile/p0/{$item->id}")->assertOk()
            ->assertJsonPath('data.monitoring_stage', P0Item::STAGE_MENJADI_TEMUAN)
            ->assertJsonPath('data.stage', P0Item::STAGE_TIDAK_DILANJUTKAN)
            ->assertJsonPath('data.field_finding.code', $finding->code)
            ->assertJsonCount(1, 'data.field_finding.photos')
            ->assertJsonPath('data.field_finding.photos.0.id', $photo->id)
            ->assertJsonPath('data.field_finding.photos.0.type', $photo->photo_type)
            ->assertJsonPath('data.field_finding.photos.0.url', $url)
            ->assertJsonMissingPath('data.field_finding.photos.0.storage_path');

        $response = $this->api($this->pugungAccount)->get($url)->assertOk();
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        // Endpoint foto temuan SUMBER tidak melayani foto temuan lapangan (dan sebaliknya).
        $this->api($this->pugungAccount)->get("/api/v1/mobile/p0/{$item->id}/media/{$photo->id}")->assertNotFound();

        // POSKO lain dan peran non-POSKO ditolak; foto milik temuan P0 lain ditolak.
        $this->api($this->fieldAccount($this->wayJeparaTeam, 'posko_wj'))->get($url)->assertNotFound();
        $this->api($this->fieldAccount($this->harsusTeam, 'harsus_app'))->get($url)->assertForbidden();
        $other = $this->convertedFinding('tmn-2', 'p0-wo-2');
        $otherPhoto = WorkOrderMedia::query()->where('field_finding_id', $other->id)->sole();
        $this->api($this->pugungAccount)->get("/api/v1/mobile/p0/{$item->id}/field-finding/media/{$otherPhoto->id}")->assertNotFound();

        // Berkas hilang → 404 konsisten; tidak ada berkas/baris baru dan lifecycle tidak berubah.
        Storage::disk($photo->disk)->delete($photo->storage_path);
        $this->api($this->pugungAccount)->get($url)->assertNotFound();
        $this->assertSame(P0Item::STAGE_MENJADI_TEMUAN, $item->refresh()->stage());
        $this->assertSame(2, WorkOrderMedia::query()->whereNotNull('field_finding_id')->count());
    }

    public function test_wp09b_p0_without_field_finding_has_no_field_finding_media(): void
    {
        $item = $this->fieldP0();
        $this->api($this->pugungAccount)->getJson("/api/v1/mobile/p0/{$item->id}")->assertOk()->assertJsonPath('data.field_finding', null);
        $this->api($this->pugungAccount)->get("/api/v1/mobile/p0/{$item->id}/field-finding/media/".Str::uuid())->assertNotFound();

        // Skema belum siap (rollout bertahap): endpoint tetap aman → 404, bukan 500.
        $finding = $this->convertedFinding('tmn-s', 'p0-s');
        $photo = WorkOrderMedia::query()->where('field_finding_id', $finding->id)->sole();
        FieldWorkflowSchema::assume(false);
        $this->api($this->pugungAccount)->get("/api/v1/mobile/p0/{$finding->p0_item_id}/field-finding/media/{$photo->id}")->assertNotFound();
    }

    private function startDaily(): void
    {
        $this->api($this->pugungAccount)->postJson("/api/v1/mobile/work-orders/{$this->daily->id}/start")->assertOk();
    }

    private function fieldP0(string $key = 'p0-wo-1'): P0Item
    {
        if ($this->daily->refresh()->started_at === null) {
            $this->startDaily();
        }
        $this->createP0(['client_request_id' => $key, 'latitude' => -5.2 - (crc32($key) % 1000) / 100000])->assertCreated();

        return P0Item::query()->where('client_request_id', $key)->sole();
    }

    private function convertedFinding(string $key = 'tmn-1', string $p0Key = 'p0-wo-1'): FieldFinding
    {
        $item = $this->fieldP0($p0Key);
        $this->toFinding($item, ['client_request_id' => $key])->assertCreated();

        return FieldFinding::query()->where('client_request_id', $key)->sole();
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function p0Payload(array $override = []): array
    {
        return array_merge([
            'source_type' => P0Item::SOURCE_WORK_ORDER,
            'source_id' => $this->daily->id,
            'description' => 'Ranting menyentuh JTM di dekat tiang kerja',
            'latitude' => -5.2005,
            'longitude' => 105.7005,
            'asset_label' => 'Tiang sebelah',
        ], $override);
    }

    /**
     * @param  array<string, mixed>  $override
     */
    private function createP0(array $override): TestResponse
    {
        return $this->api($this->pugungAccount)->postJson('/api/v1/mobile/p0', $this->p0Payload($override));
    }

    /**
     * @param  array<string, mixed>  $override
     */
    private function toFinding(P0Item $item, array $override, ?User $account = null): TestResponse
    {
        return $this->api($account ?? $this->pugungAccount)->post("/api/v1/mobile/p0/{$item->id}/to-finding", array_merge([
            'reason' => 'Butuh pemadaman, tidak aman dikerjakan POSKO',
            'photos_before' => [$this->photo('sebelum.jpg')],
            'latitude' => -5.2005,
            'longitude' => 105.7005,
        ], $override), ['Accept' => 'application/json']);
    }

    /**
     * @param  array<string, mixed>  $override
     */
    private function report(WorkOrder $wo, string $key, array $override = []): TestResponse
    {
        return $this->api($this->pugungAccount)->post("/api/v1/mobile/work-orders/{$wo->id}/reports", array_merge([
            'client_request_id' => $key, 'report_type' => WorkOrderReport::TYPE_PEKERJAAN_SELESAI, 'notes' => 'Ranting dipangkas',
            'latitude' => -5.2001, 'longitude' => 105.7001, 'personnel_ids' => [$this->poskoPerson->id],
            'photos_before' => [$this->photo('before.jpg')], 'photos_after' => [$this->photo('after.jpg')],
        ], $override), ['Accept' => 'application/json']);
    }

    /**
     * @param  array<string, mixed>  $override
     */
    private function escalate(WorkOrder $wo, array $override): TestResponse
    {
        return $this->api($this->pugungAccount)->postJson("/api/v1/mobile/work-orders/{$wo->id}/escalations", array_merge([
            'target_team_type' => 'HARSUS', 'target_work_type' => 'PEKERJAAN_KHUSUS', 'reason_code' => 'BUTUH_PADAM', 'note' => 'Butuh pemadaman',
        ], $override));
    }

    /**
     * @return array<string, mixed>
     */
    private function quotaState(): array
    {
        return [
            'apkuk_wo' => WorkOrder::query()->apkuk()->count(),
            'ledger' => ApkukQuotaLedgerEntry::query()->count(),
            'allocations' => ApkukShiftAllocation::query()->count(),
            'gate' => app(PasilaReadinessGate::class)->assess($this->session->shiftInstance, $this->posko),
        ];
    }

    private function api(User $account): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$account->createToken('HP', ['field'])->plainTextToken)->withHeader('Accept', 'application/json');
    }
}
