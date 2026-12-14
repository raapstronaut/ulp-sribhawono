<?php

namespace Tests\Feature\Operations;

use App\Enums\WorkOrderStatus;
use App\Models\ApkukQuotaLedgerEntry;
use App\Models\AuditLog;
use App\Models\Penyulang;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderApkukTarget;
use App\Models\WorkOrderMedia;
use App\Models\WorkOrderReopen;
use App\Models\WorkOrderReport;
use App\Models\WorkOrderStatusLog;
use App\Models\WorkOrderTargetRevision;
use App\Services\Apkuk\Generation\ApkukShiftQuota;
use App\Support\WorkOrderManagementSchema;
use Illuminate\Testing\TestResponse;

/**
 * WP-04 — manajemen WO oleh TL Teknik: ganti target sebelum dikerjakan, koreksi laporan append-only,
 * buka kembali WO selesai, dan perlindungan kiriman offline (revisi target / siklus kerja).
 * Data simulasi pada database uji terisolasi (SQLite in-memory); tidak menyentuh database bisnis.
 * Waktu uji: 28 Okt 2026 09:00 WIB (Shift A).
 */
class WorkOrderManagementTest extends OperationsTestCase
{
    private User $poskoAccount;

    protected function setUp(): void
    {
        parent::setUp();
        WorkOrderManagementSchema::flush();
        $this->poskoAccount = $this->fieldAccount($this->poskoTeam, 'posko_pugung_app');
    }

    protected function tearDown(): void
    {
        WorkOrderManagementSchema::flush();
        parent::tearDown();
    }

    // ------------------------------------------------------------ A. ganti target

    public function test_target_replacement_keeps_identity_snapshots_old_target_moves_last_and_adds_no_quota(): void
    {
        $oldApkuk = $this->apkuk(['no_tiang' => 'F.REOG.LAMA']);
        $wo = $this->createApkukWorkOrder($oldApkuk);
        $other = $this->createApkukWorkOrder($this->apkuk());
        $newApkuk = $this->apkuk(['no_tiang' => 'F.REOG.BARU', 'kurang_bh' => 5]);
        $quotaBefore = $this->quotaSnapshot();
        $this->assertSame([$wo->code, $other->code], $this->feedCodes(), 'Sebelum ganti: urutan kode.');

        $this->replaceTarget($wo, ['apkuk_id' => $newApkuk, 'reason' => 'Tiang lama sudah diganti PLN'])->assertSessionHasNoErrors();

        $wo->refresh();
        $target = $wo->apkukTarget;
        $this->assertSame([$oldApkuk === $newApkuk, $newApkuk, 'F.REOG.BARU', 5, 2], [false, $target->apkuk_id, $target->no_tiang, $target->target_quantity, $wo->target_revision]);
        $this->assertSame($target->target_key, $target->active_target_key);
        $this->assertSame(WorkOrderStatus::Ditugaskan, $wo->status);
        $this->assertNotNull($wo->priority_requeued_at);
        $this->assertSame(2, WorkOrder::query()->count(), 'Identitas WO tetap; tidak ada WO baru.');

        $revision = WorkOrderTargetRevision::query()->sole();
        $this->assertSame([2, WorkOrderTargetRevision::KIND_APKUK, 'F.REOG.LAMA', 'F.REOG.BARU', 'Tiang lama sudah diganti PLN', $this->admin->id],
            [$revision->revision, $revision->target_kind, $revision->previous_target['no_tiang'], $revision->new_target['no_tiang'], $revision->reason, $revision->changed_by_user_id]);
        $log = $wo->statusLogs()->where('action', WorkOrderStatusLog::ACTION_TARGET_REPLACED)->sole();
        $this->assertSame(['F.REOG.LAMA', 'F.REOG.BARU', 'LAST', 'UNCHANGED'], [$log->payload['previous_target'], $log->payload['new_target'], $log->payload['priority'], $log->payload['routine_quota']]);
        $this->assertSame(1, AuditLog::query()->where('entity_type', 'work_order')->where('entity_id', $wo->id)->count());

        // Urutan prioritas terakhir pada jadwal yang sama.
        $this->assertSame([$other->code, $wo->code], $this->feedCodes());
        $this->api($this->poskoAccount)->getJson("/api/v1/mobile/work-orders/{$wo->id}")->assertOk()
            ->assertJsonPath('data.target_revision', 2)->assertJsonPath('data.work_cycle', 1)
            ->assertJsonPath('data.priority_requeued', true)->assertJsonPath('data.target.label', 'F.REOG.BARU');

        // Kuota rutin tidak berubah; ledger hanya mencatat jejak yang tidak dihitung.
        $this->assertSame($quotaBefore, $this->quotaSnapshot());
        $entry = ApkukQuotaLedgerEntry::query()->where('allocation_type', ApkukQuotaLedgerEntry::TARGET_REPLACEMENT)->sole();
        $this->assertFalse((bool) $entry->counts_toward_routine);

        // Tiang lama dilepas: boleh dibuatkan WO lagi.
        $this->createApkukWorkOrder($oldApkuk);
    }

    public function test_target_replacement_is_refused_after_start_and_on_conflicts(): void
    {
        $wo = $this->createApkukWorkOrder($this->apkuk());
        $busy = $this->createApkukWorkOrder($this->apkuk());
        $otherPenyulang = $this->apkuk(['penyulang' => 'BEDANA']);
        Penyulang::create(['kode_penyulang' => 'BEDANA', 'nama_penyulang' => 'BEDANA']);

        $this->replaceTarget($wo, ['apkuk_id' => $this->apkuk(), 'reason' => ''])->assertSessionHasErrors('reason');
        $this->replaceTarget($wo, ['apkuk_id' => $wo->apkukTarget->apkuk_id, 'reason' => 'Alasan cukup'])->assertSessionHasErrors('apkuk_id');
        $this->replaceTarget($wo, ['apkuk_id' => $busy->apkukTarget->apkuk_id, 'reason' => 'Alasan cukup'])->assertSessionHasErrors('apkuk_id');
        $this->replaceTarget($wo, ['apkuk_id' => $otherPenyulang, 'reason' => 'Alasan cukup'])->assertSessionHasErrors('apkuk_id');
        $this->assertSame(0, WorkOrderTargetRevision::query()->count());

        // Setelah dimulai: tidak boleh lagi diganti.
        $this->api($this->poskoAccount)->postJson("/api/v1/mobile/work-orders/{$wo->id}/start")->assertOk();
        $this->replaceTarget($wo, ['apkuk_id' => $this->apkuk(), 'reason' => 'Alasan cukup'])->assertSessionHasErrors('workflow');
        $this->assertSame([1, 0], [$wo->refresh()->target_revision, WorkOrderTargetRevision::query()->count()]);

        // Field user tidak dapat memakai aksi Admin.
        $this->flushHeaders()->actingAs($this->poskoAccount)->post(route('admin.work-orders.replace-target', $busy), ['apkuk_id' => $this->apkuk(), 'reason' => 'Alasan cukup'])->assertForbidden();
    }

    public function test_harsus_and_row_location_targets_can_be_replaced_with_point_conflict_checks(): void
    {
        $harsus = $this->teamWorkOrder('harsus', 'PEKERJAAN_KHUSUS', $this->keypoint(['nama' => 'FCO LAMA']));
        $newKeypoint = $this->keypoint(['nama' => 'FCO BARU']);
        $this->replaceTarget($harsus, ['keypoint_id' => $newKeypoint, 'reason' => 'Aset salah pilih'])->assertSessionHasNoErrors();
        $location = $harsus->refresh()->locationTarget;
        $this->assertSame(['KEYPOINT:'.$newKeypoint, 'HARSUS|PEKERJAAN_KHUSUS|KEYPOINT:'.$newKeypoint, 2], [$location->target_key, $location->active_target_key, $harsus->target_revision]);

        $row = $this->teamWorkOrder('row', 'RABAS', $this->vegetation(['id_pohon_raw' => 'PH-1', 'latitude_raw' => '-5,1', 'longitude_raw' => '105,1']), 'PH-1');
        $busyTree = $this->vegetation(['id_pohon_raw' => 'PH-2', 'latitude_raw' => '-5,3', 'longitude_raw' => '105,3', 'source_row_number' => 3]);
        $this->teamWorkOrder('row', 'PANGKAS', $busyTree, 'PH-2');
        $this->replaceTarget($row, ['vegetation_id' => $busyTree, 'vegetation_id_pohon' => 'PH-2', 'reason' => 'Pindah pohon'])->assertSessionHasErrors('target');
        $this->assertSame('ROW|RABAS|POHON:PH-1', $row->refresh()->locationTarget->active_target_key, 'Gagal = tidak ada perubahan (rollback).');

        $freeTree = $this->vegetation(['id_pohon_raw' => 'PH-3', 'latitude_raw' => '-5,4', 'longitude_raw' => '105,4', 'source_row_number' => 4]);
        $this->replaceTarget($row, ['vegetation_id' => $freeTree, 'vegetation_id_pohon' => 'PH-3', 'reason' => 'Pindah pohon'])->assertSessionHasNoErrors();
        $this->assertSame('ROW|RABAS|POHON:PH-3', $row->refresh()->locationTarget->active_target_key);
    }

    // ------------------------------------------------------------ D. kiriman offline

    public function test_offline_submissions_for_an_old_target_are_rejected_and_never_recorded_for_the_new_target(): void
    {
        $wo = $this->createApkukWorkOrder($this->apkuk());
        $this->api($this->poskoAccount)->getJson("/api/v1/mobile/work-orders/{$wo->id}")->assertOk()->assertJsonPath('data.target_revision', 1);
        $this->travel(5)->minutes();
        $this->replaceTarget($wo, ['apkuk_id' => $this->apkuk(), 'reason' => 'Ganti tiang'])->assertSessionHasNoErrors();

        $this->api($this->poskoAccount)->postJson("/api/v1/mobile/work-orders/{$wo->id}/start", ['target_revision' => 1])
            ->assertStatus(409)->assertJsonPath('errors.code.0', 'WO_TARGET_CHANGED')->assertJsonPath('current.target_revision', 2);
        $this->report($wo, 'offline-lama', ['target_revision' => 1])
            ->assertStatus(409)->assertJsonPath('errors.code.0', 'WO_TARGET_CHANGED')->assertJsonPath('errors.workflow.0', fn ($m) => str_contains($m, 'Target WO sudah diganti'));
        // Android lama (tanpa revisi): start diantrekan offline dan laporan untuk tiang lama dikerjakan SETELAH
        // penggantian (occurred_at lebih baru). Waktu tidak cukup → WO yang pernah diganti mewajibkan revisi.
        $this->api($this->poskoAccount)->postJson("/api/v1/mobile/work-orders/{$wo->id}/start")
            ->assertStatus(409)->assertJsonPath('errors.code.0', 'WO_TARGET_REVISION_REQUIRED')->assertJsonPath('current.target_revision', 2);
        $this->report($wo, 'offline-legacy-sebelum', ['occurred_at' => now()->subMinutes(3)->toIso8601String()])
            ->assertStatus(409)->assertJsonPath('errors.code.0', 'WO_TARGET_REVISION_REQUIRED');
        $this->report($wo, 'offline-legacy-sesudah', ['occurred_at' => now()->addMinute()->toIso8601String()])
            ->assertStatus(409)->assertJsonPath('errors.code.0', 'WO_TARGET_REVISION_REQUIRED');
        $this->assertNull($wo->refresh()->started_at);
        $this->assertSame([0, 0, WorkOrderStatus::Ditugaskan], [WorkOrderReport::query()->count(), WorkOrderMedia::query()->count(), $wo->refresh()->status]);

        $this->report($wo, 'baru-1', ['target_revision' => 2, 'work_cycle' => 1])->assertCreated()->assertJsonPath('meta.idempotent_replay', false);
        $report = WorkOrderReport::query()->sole();
        $this->assertSame([2, 1], [$report->target_revision, $report->work_cycle]);
        // Retry identik → replay; revisi lain dengan kunci sama → 422.
        $this->report($wo, 'baru-1', ['target_revision' => 2, 'work_cycle' => 1])->assertCreated()->assertJsonPath('meta.idempotent_replay', true);
        $this->report($wo, 'baru-1', ['target_revision' => 3, 'work_cycle' => 1])->assertUnprocessable()->assertJsonValidationErrors('client_request_id');
        // Rekonsiliasi tetap berkontrak lama; revisi berlaku dibaca dari detail WO.
        $this->api($this->poskoAccount)->getJson("/api/v1/mobile/work-orders/{$wo->id}/reports/by-client-request-id/baru-1")->assertOk()
            ->assertJsonPath('data.report_id', $report->id)->assertJsonMissingPath('data.target_revision');
        $this->api($this->poskoAccount)->getJson("/api/v1/mobile/work-orders/{$wo->id}")->assertOk()
            ->assertJsonPath('data.target_revision', 2)->assertJsonPath('data.reports.0.target_revision', 2);
    }

    public function test_admin_forms_carry_the_revision_so_a_stale_page_is_rejected(): void
    {
        $wo = $this->createApkukWorkOrder($this->apkuk());
        $this->replaceTarget($wo, ['apkuk_id' => $this->apkuk(), 'reason' => 'Ganti tiang'])->assertSessionHasNoErrors();

        // Halaman dibuka sebelum penggantian (revisi 1) → ditolak; halaman terbaru → diterima.
        $this->web()->from(route('admin.work-orders.show', $wo))->post(route('admin.work-orders.start', $wo), ['target_revision' => 1, 'work_cycle' => 1])->assertSessionHasErrors('workflow');
        $this->assertNull($wo->refresh()->started_at);
        $this->web()->get(route('admin.work-orders.show', $wo))->assertOk()->assertSee('name="target_revision" value="2"', false);
        $this->web()->post(route('admin.work-orders.start', $wo), ['target_revision' => 2, 'work_cycle' => 1])->assertSessionHasNoErrors();
        $this->assertSame(WorkOrderStatus::Dikerjakan, $wo->refresh()->status);
    }

    public function test_work_orders_whose_target_never_changed_still_accept_legacy_clients(): void
    {
        $wo = $this->createApkukWorkOrder($this->apkuk());
        $this->api($this->poskoAccount)->postJson("/api/v1/mobile/work-orders/{$wo->id}/start")->assertOk();
        $this->report($wo, 'legacy-normal', ['installed_quantity' => 3])->assertCreated();
        $this->assertSame([WorkOrderStatus::Selesai, 1, 1], [$wo->refresh()->status, WorkOrderReport::query()->sole()->target_revision, WorkOrderReport::query()->sole()->work_cycle]);
    }

    // ------------------------------------------------------------ B. koreksi laporan

    public function test_report_correction_appends_a_version_and_keeps_original_evidence(): void
    {
        $wo = $this->createApkukWorkOrder($this->apkuk());
        $this->report($wo, 'lapor-1', ['installed_quantity' => 2])->assertCreated();
        $original = WorkOrderReport::query()->sole();
        $this->assertSame([WorkOrderStatus::Selesai, 2, 1], [$wo->refresh()->status, $wo->apkukTarget->installed_quantity, $wo->apkukTarget->remaining_quantity]);
        $photos = WorkOrderMedia::query()->where('work_order_report_id', $original->id)->count();

        $this->correct($wo, $original, ['installed_quantity' => 3, 'reason' => ''])->assertSessionHasErrors('reason');
        $this->correct($wo, $original, ['installed_quantity' => 2, 'notes' => $original->notes, 'reason' => 'Tidak ada perubahan'])->assertSessionHasErrors('reason');
        $this->correct($wo, $original, ['installed_quantity' => 3, 'notes' => $original->notes, 'reason' => 'Salah input jumlah'])->assertSessionHasNoErrors();

        $version = WorkOrderReport::query()->whereNotNull('supersedes_report_id')->sole();
        $original->refresh();
        $this->assertSame([2, $original->id, 'Salah input jumlah', $this->admin->id, 3, 0], [$version->report_revision, $version->supersedes_report_id, $version->correction_reason, $version->corrected_by_user_id, $version->installed_quantity, $version->remaining_quantity]);
        $this->assertSame([2, $version->id], [$original->installed_quantity, $original->superseded_by_report_id], 'Isi laporan asli tidak berubah.');
        $this->assertNotNull($original->superseded_at);
        $this->assertSame($photos, WorkOrderMedia::query()->where('work_order_report_id', $original->id)->count(), 'Foto asli tetap.');
        $this->assertSame($original->personnel()->pluck('personnel_name')->all(), $version->personnel()->pluck('personnel_name')->all());
        $this->assertSame([WorkOrderStatus::Selesai, 3, 0], [$wo->refresh()->status, $wo->apkukTarget->installed_quantity, $wo->apkukTarget->remaining_quantity]);
        $log = $wo->statusLogs()->where('action', WorkOrderStatusLog::ACTION_REPORT_CORRECTED)->sole();
        $this->assertSame([['installed_quantity' => 2, 'notes' => $original->notes], ['installed_quantity' => 3, 'notes' => $original->notes]], [$log->payload['before'], $log->payload['after']]);

        // Versi lama tidak dikoreksi lagi; koreksi berikutnya atas versi terbaru.
        $this->correct($wo, $original, ['installed_quantity' => 1, 'reason' => 'Koreksi kedua'])->assertSessionHasErrors('workflow');
        $this->correct($wo, $version, ['notes' => 'Catatan dikoreksi', 'reason' => 'Koreksi kedua'])->assertSessionHasNoErrors();
        $this->assertSame([3, 1], [WorkOrderReport::query()->count(), WorkOrderReport::query()->whereNull('superseded_at')->count()]);
        $this->assertSame(3, $wo->apkukTarget()->value('installed_quantity'), 'Realisasi tidak dihitung ganda antarversi.');

        // Mobile: semua versi terlihat dengan penanda asli/koreksi.
        $reports = $this->api($this->poskoAccount)->getJson("/api/v1/mobile/work-orders/{$wo->id}")->assertOk()->json('data.reports');
        $this->assertSame([[3, true, true], [2, false, true], [1, false, false]], array_map(fn ($r) => [$r['report_revision'], $r['is_current'], $r['is_correction']], $reports));
        $this->assertNotEmpty($reports[2]['photos']);
        $this->web()->get(route('admin.work-orders.show', $wo))->assertOk()->assertSee('Koreksi TL Teknik')->assertSee('Digantikan koreksi');
    }

    public function test_pending_or_rejected_reports_are_not_corrected(): void
    {
        $wo = $this->createApkukWorkOrder($this->apkuk());
        $this->report($wo, 'lengkap-1', ['report_type' => WorkOrderReport::TYPE_TEMUAN_SUDAH_LENGKAP, 'installed_quantity' => null])->assertCreated();
        $pending = WorkOrderReport::query()->sole();
        $this->correct($wo, $pending, ['notes' => 'Ubah', 'reason' => 'Coba koreksi'])->assertSessionHasErrors('workflow');
        $this->assertSame(1, WorkOrderReport::query()->count());
    }

    // ------------------------------------------------------------ C. buka kembali

    public function test_reopen_starts_a_new_cycle_outside_quota_without_double_counting_realization(): void
    {
        $wo = $this->createApkukWorkOrder($this->apkuk());
        $wo->forceFill(['source' => WorkOrder::SOURCE_SYSTEM])->save();
        $this->report($wo, 'siklus-1', ['installed_quantity' => 2])->assertCreated();
        $completedAt = $wo->refresh()->completed_at;
        $this->assertSame(WorkOrderStatus::Selesai, $wo->status);

        $this->reopen($wo, ['work_date' => '2026-10-27', 'shift_code' => 'A', 'reason' => 'Ternyata belum lengkap'])->assertSessionHasErrors('shift_code');
        $this->reopen($wo, ['work_date' => '2026-10-28', 'shift_code' => 'A', 'reason' => ''])->assertSessionHasErrors('reason');
        $this->reopen($wo, ['work_date' => '2026-10-28', 'shift_code' => 'A', 'reason' => 'Ternyata belum lengkap'])->assertSessionHasNoErrors();

        $wo->refresh();
        $this->assertSame([WorkOrderStatus::Ditugaskan, 2, null, null, '2026-10-28', 'A'], [$wo->status, $wo->work_cycle, $wo->started_at, $wo->completed_at, $wo->work_date->toDateString(), $wo->shift_code]);
        $this->assertSame($wo->apkukTarget->target_key, $wo->apkukTarget->active_target_key, 'Target dikunci lagi.');
        $reopen = WorkOrderReopen::query()->sole();
        $this->assertSame([2, 'SELESAI', 2, 'Ternyata belum lengkap'], [$reopen->work_cycle, $reopen->previous_status, $reopen->previous_installed_quantity, $reopen->reason]);
        $this->assertEquals($completedAt, $reopen->previous_completed_at);
        $this->assertSame(1, $wo->statusLogs()->where('action', WorkOrderStatusLog::ACTION_REOPENED)->count());
        $this->assertSame(1, $wo->statusLogs()->where('action', WorkOrderStatusLog::ACTION_REPORT_SUBMITTED)->count(), 'Riwayat siklus lama tetap.');

        // Di luar kuota generator.
        $scheduled = app(ApkukShiftQuota::class)->scheduled('2026-10-28', 'A')[$this->posko->id];
        $this->assertSame([0, 1], [$scheduled['existing']->count(), $scheduled['outside_quota']->count()]);
        $this->assertFalse((bool) ApkukQuotaLedgerEntry::query()->where('allocation_type', ApkukQuotaLedgerEntry::REOPEN)->sole()->counts_toward_routine);

        // Tersedia langsung di aplikasi (hari ini, shift berjalan) dengan siklus baru.
        $this->assertContains($wo->code, $this->feedCodes());
        $this->report($wo, 'siklus-lama-offline', ['installed_quantity' => 1, 'work_cycle' => 1])->assertStatus(409)->assertJsonPath('errors.code.0', 'WO_CYCLE_CHANGED');
        $this->report($wo, 'siklus-2', ['installed_quantity' => 1, 'work_cycle' => 2, 'target_revision' => 1])->assertCreated();

        $wo->refresh();
        $this->assertSame([WorkOrderStatus::Selesai, 3, 0], [$wo->status, $wo->apkukTarget->installed_quantity, $wo->apkukTarget->remaining_quantity], 'Realisasi 2 + 1, bukan 2 + 2 atau hanya 1.');
        $this->assertSame([1, 2], WorkOrderReport::query()->orderBy('work_cycle')->pluck('work_cycle')->all());
        $this->assertSame(1, WorkOrder::query()->count());
    }

    public function test_reopen_is_refused_for_cancelled_forwarded_active_and_conflicting_work_orders(): void
    {
        $active = $this->createApkukWorkOrder($this->apkuk());
        $this->reopen($active, ['work_date' => '2026-10-28', 'shift_code' => 'A', 'reason' => 'Coba buka'])->assertSessionHasErrors('workflow');

        $cancelled = $this->createApkukWorkOrder($this->apkuk());
        $this->web()->post(route('admin.work-orders.cancel', $cancelled), ['cancel_reason' => 'Salah buat'])->assertSessionHasNoErrors();
        $this->reopen($cancelled, ['work_date' => '2026-10-28', 'shift_code' => 'A', 'reason' => 'Coba buka'])->assertSessionHasErrors('workflow');
        $this->assertSame(WorkOrderStatus::Dibatalkan, $cancelled->refresh()->status);

        $forwarded = $this->createApkukWorkOrder($this->apkuk());
        $forwarded->forceFill(['status' => WorkOrderStatus::SelesaiDiteruskan])->save();
        $this->reopen($forwarded, ['work_date' => '2026-10-28', 'shift_code' => 'A', 'reason' => 'Coba buka'])->assertSessionHasErrors('workflow');

        // Tiang sudah punya WO aktif lain → bentrok target.
        $pole = $this->apkuk();
        $done = $this->createApkukWorkOrder($pole);
        $this->report($done, 'selesai-1', ['installed_quantity' => 1])->assertCreated();
        $this->web()->post(route('admin.work-orders.store'), ['apkuk_id' => $pole, 'posko_id' => $this->posko->id, 'work_date' => '2026-10-28', 'shift_code' => 'A'])->assertSessionHasNoErrors();
        $this->reopen($done, ['work_date' => '2026-10-28', 'shift_code' => 'A', 'reason' => 'Coba buka'])->assertSessionHasErrors('workflow');
        $this->assertSame([WorkOrderStatus::Selesai, 1, 0], [$done->refresh()->status, $done->work_cycle, WorkOrderReopen::query()->count()]);
    }

    // ------------------------------------------------------------ kompatibilitas

    public function test_without_the_wp04_schema_everything_behaves_as_before(): void
    {
        WorkOrderManagementSchema::assume(false);
        $wo = $this->createApkukWorkOrder($this->apkuk());

        $this->web()->get(route('admin.work-orders.show', $wo))->assertOk()->assertDontSee('Kelola WO');
        $this->replaceTarget($wo, ['apkuk_id' => $this->apkuk(), 'reason' => 'Alasan cukup'])->assertSessionHasErrors('workflow');
        $this->api($this->poskoAccount)->getJson("/api/v1/mobile/work-orders/{$wo->id}")->assertOk()
            ->assertJsonPath('data.target_revision', 1)->assertJsonPath('data.work_cycle', 1);
        // Revisi yang dikirim klien diabaikan bila skema belum ada.
        $this->report($wo, 'legacy-1', ['installed_quantity' => 3, 'target_revision' => 9])->assertCreated();
        $this->assertSame([WorkOrderStatus::Selesai, 3], [$wo->refresh()->status, $wo->apkukTarget->installed_quantity]);
        $this->assertSame(0, WorkOrderTargetRevision::query()->count());
    }

    // ------------------------------------------------------------ helpers

    private function replaceTarget(WorkOrder $wo, array $data): TestResponse
    {
        return $this->web()->from(route('admin.work-orders.show', $wo))->post(route('admin.work-orders.replace-target', $wo), $data);
    }

    private function reopen(WorkOrder $wo, array $data): TestResponse
    {
        return $this->web()->from(route('admin.work-orders.show', $wo))->post(route('admin.work-orders.reopen', $wo), $data);
    }

    private function correct(WorkOrder $wo, WorkOrderReport $report, array $data): TestResponse
    {
        return $this->web()->from(route('admin.work-orders.show', $wo))->post(route('admin.work-orders.reports.correct', [$wo, $report]), $data);
    }

    /** Permintaan Web Admin tanpa header API dari permintaan mobile sebelumnya. */
    private function web(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->flushHeaders()->actingAs($this->admin);
    }

    private function report(WorkOrder $wo, string $key, array $override = []): TestResponse
    {
        return $this->api($this->poskoAccount)->post("/api/v1/mobile/work-orders/{$wo->id}/reports", array_filter(array_merge([
            'client_request_id' => $key, 'report_type' => WorkOrderReport::TYPE_PEMASANGAN_SELESAI, 'installed_quantity' => 2, 'notes' => 'APKUK dipasang',
            'latitude' => -5.2001, 'longitude' => 105.7001, 'personnel_ids' => [$this->poskoPerson->id],
            'photos_before' => [$this->photo('before.jpg')], 'photos_after' => [$this->photo('after.jpg')],
        ], $override), fn ($value) => $value !== null), ['Accept' => 'application/json']);
    }

    private function teamWorkOrder(string $team, string $workType, int $targetId, ?string $targetRef = null): WorkOrder
    {
        $before = WorkOrder::query()->pluck('id')->all();
        $this->web()->post(route('admin.team-work-orders.store', $team), array_filter([
            'work_type' => $workType, 'penyulang_id' => $this->penyulang->id, 'target_id' => $targetId, 'target_ref' => $targetRef,
            'work_date' => '2026-10-28', 'due_date' => '2026-10-30',
        ]))->assertSessionHasNoErrors();

        return WorkOrder::query()->whereNotIn('id', $before)->sole();
    }

    /** @return array<int, string> */
    private function feedCodes(): array
    {
        return array_column($this->api($this->poskoAccount)->getJson('/api/v1/mobile/work-feed')->assertOk()->json('data'), 'code');
    }

    /** @return array<string, mixed> */
    private function quotaSnapshot(): array
    {
        $scheduled = app(ApkukShiftQuota::class)->scheduled('2026-10-28', 'A')[$this->posko->id];

        return [
            'existing' => $scheduled['existing']->count(),
            'carry_over' => $scheduled['carry_over']->count(),
            'manual' => $scheduled['manual']->count(),
            'counted_ledger' => ApkukQuotaLedgerEntry::query()->where('counts_toward_routine', true)->count(),
            'apkuk_wo' => WorkOrder::query()->apkuk()->count(),
            'targets' => WorkOrderApkukTarget::query()->count(),
        ];
    }

    private function api(User $account): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$account->createToken('HP', ['field'])->plainTextToken)->withHeader('Accept', 'application/json');
    }
}
