<?php

namespace App\Services\Work;

use App\Enums\WorkOrderStatus;
use App\Models\ApkukQuotaLedgerEntry;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderApkukTarget;
use App\Models\WorkOrderLocationTarget;
use App\Models\WorkOrderReopen;
use App\Models\WorkOrderReport;
use App\Models\WorkOrderReportPersonnel;
use App\Models\WorkOrderStatusLog;
use App\Models\WorkOrderTargetRevision;
use App\Services\Apkuk\ApkukSyncLock;
use App\Services\Apkuk\Generation\ApkukShiftQuota;
use App\Services\Apkuk\SectionPoskoMap;
use App\Services\ApkukCandidateService;
use App\Services\Audit\AuditLogger;
use App\Services\ShiftService;
use App\Services\WorkOrderLifecycleService;
use App\Support\WorkOrderManagementSchema;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * WP-04 Admin Work Order Management oleh TL Teknik (role ADMIN Web Admin):
 *
 * - ganti target WO yang belum pernah dikerjakan (identitas WO tetap, snapshot target lama disimpan,
 *   WO pindah ke urutan prioritas terakhir, kuota rutin tidak bertambah);
 * - koreksi laporan sebagai versi baru append-only (versi lama dan fotonya tetap tersimpan);
 * - buka kembali WO SELESAI dengan jadwal pilihan Admin, di luar kuota generator, tanpa
 *   menghitung ulang realisasi siklus sebelumnya.
 *
 * Semua aksi mewajibkan alasan dan tercatat di work_order_status_logs serta audit_logs.
 */
class WorkOrderManagementService
{
    public const REPLACEABLE_STATUSES = [WorkOrderStatus::Ditugaskan, WorkOrderStatus::DijadwalkanUlang];

    /** Jenis target yang dapat diganti: tiang APKUK, aset jaringan HARSUS, pohon ROW. */
    public const TARGET_APKUK = 'APKUK';

    public const TARGET_KEYPOINT = 'KEYPOINT';

    public const TARGET_VEGETASI = 'VEGETASI';

    private const NOT_READY = 'Fitur manajemen WO (WP-04) belum aktif: migrasi WP-04 belum diterapkan pada database ini.';

    public function __construct(
        private readonly WorkOrderLifecycleService $lifecycle,
        private readonly ApkukCandidateService $candidates,
        private readonly LocationTargetResolver $targets,
        private readonly RowPointConflictGuard $rowPointGuard,
        private readonly WorkSchedule $schedule,
        private readonly ShiftService $shifts,
        private readonly ApkukShiftQuota $quota,
        private readonly AuditLogger $audit,
    ) {}

    // ---------------------------------------------------------------- ganti target

    /** Jenis target yang dapat diganti untuk WO ini, atau null bila target mengikuti sumber lain. */
    public static function replaceableTargetKind(WorkOrder $workOrder): ?string
    {
        if ($workOrder->isP0()) {
            return null;
        }
        if ($workOrder->isApkuk()) {
            $target = $workOrder->apkukTarget;

            // Hanya target SPS yang dapat diganti dengan baris SPS lain; target INSPEKSI dan kebutuhan
            // internal TL tidak pernah ditukar menjadi baris SPS.
            return $target !== null && $target->inspection_finding_id === null && $target->getAttribute('apkuk_internal_need_id') === null
                ? self::TARGET_APKUK : null;
        }

        $location = $workOrder->locationTarget;

        return match (true) {
            $location === null => null,
            $workOrder->team_type === WorkOrder::TEAM_HARSUS && $location->target_type === WorkOrderLocationTarget::TYPE_KEYPOINT => self::TARGET_KEYPOINT,
            $workOrder->team_type === WorkOrder::TEAM_ROW && $location->target_type === WorkOrderLocationTarget::TYPE_VEGETASI => self::TARGET_VEGETASI,
            default => null,
        };
    }

    /** Alasan target WO tidak dapat diganti; null bila boleh. */
    public static function replacementBlocker(WorkOrder $workOrder): ?string
    {
        if (! WorkOrderManagementSchema::ready()) {
            return self::NOT_READY;
        }
        if ($workOrder->isP0()) {
            return 'Target WO P0 mengikuti sumber P0 dan tidak dapat diganti.';
        }
        if (! in_array($workOrder->status, self::REPLACEABLE_STATUSES, true)) {
            return "WO berstatus {$workOrder->status->label()}; target hanya dapat diganti sebelum WO dikerjakan.";
        }
        if ($workOrder->started_at !== null) {
            return 'WO sudah pernah mulai dikerjakan; target tidak dapat diganti.';
        }
        if ($workOrder->currentWorkCycle() > 1) {
            return 'WO pernah selesai lalu dibuka kembali; target tidak dapat diganti.';
        }
        if ($workOrder->reports()->exists() || $workOrder->escalations()->exists() || $workOrder->issues()->exists()) {
            return 'WO sudah memiliki laporan, limpahan, atau kendala dari lapangan; target tidak dapat diganti.';
        }
        if (self::replaceableTargetKind($workOrder) === null) {
            return 'Target WO ini mengikuti sumbernya (WO asal, temuan, atau P0) sehingga tidak dapat diganti.';
        }

        return null;
    }

    /**
     * @param  array{apkuk_id?: int|string|null, keypoint_id?: int|string|null, vegetation_id?: int|string|null, vegetation_id_pohon?: ?string}  $input
     */
    public function replaceTarget(WorkOrder $workOrder, User $admin, array $input, string $reason): WorkOrder
    {
        $reason = $this->requiredReason($reason);

        try {
            return DB::transaction(function () use ($workOrder, $admin, $input, $reason): WorkOrder {
                /** @var WorkOrder $locked */
                $locked = WorkOrder::query()->lockForUpdate()->findOrFail($workOrder->getKey());
                $locked->load(['apkukTarget', 'locationTarget', 'penyulang']);
                if (($blocker = self::replacementBlocker($locked)) !== null) {
                    throw new WorkflowConflictException($blocker, 'WO_TARGET_LOCKED');
                }

                $kind = self::replaceableTargetKind($locked);
                [$previous, $new, $sectionName] = $kind === self::TARGET_APKUK
                    ? $this->replaceApkukTarget($locked, $input)
                    : $this->replaceLocationTarget($locked, $kind, $input);

                $revision = $locked->currentTargetRevision() + 1;
                WorkOrderTargetRevision::create([
                    'work_order_id' => $locked->getKey(),
                    'revision' => $revision,
                    'target_kind' => $kind === self::TARGET_APKUK ? WorkOrderTargetRevision::KIND_APKUK : WorkOrderTargetRevision::KIND_LOCATION,
                    'previous_target' => $previous,
                    'new_target' => $new,
                    'reason' => $reason,
                    'changed_by_user_id' => $admin->getKey(),
                ]);

                $before = ['target_revision' => $locked->currentTargetRevision(), 'section_name' => $locked->section_name, 'target' => WorkOrderTargetRevision::labelOf($previous)];
                $locked->forceFill([
                    'target_revision' => $revision,
                    // Urutan prioritas terakhir: daftar kerja mengurutkan WO yang targetnya diganti
                    // setelah WO lain pada jadwal yang sama, berdasarkan waktu penggantian.
                    'priority_requeued_at' => now(),
                    'section_name' => $sectionName,
                ])->save();

                $this->lifecycle->log($locked, WorkOrderStatusLog::ACTION_TARGET_REPLACED, null, null, $admin, $reason, [
                    'target_revision' => $revision,
                    'previous_target' => WorkOrderTargetRevision::labelOf($previous),
                    'new_target' => WorkOrderTargetRevision::labelOf($new),
                    'previous_target_key' => $previous['target_key'] ?? null,
                    'new_target_key' => $new['target_key'] ?? null,
                    'priority' => 'LAST',
                    'routine_quota' => 'UNCHANGED',
                ]);
                $this->audit->record('work_order', $locked->getKey(), $locked->code, AuditLog::ACTION_UPDATED, $before, [
                    'target_revision' => $revision,
                    'section_name' => $locked->section_name,
                    'target' => WorkOrderTargetRevision::labelOf($new),
                ], $admin, 'Ganti target WO: '.$reason);

                if ($kind === self::TARGET_APKUK && $locked->shift_code !== null) {
                    // Jejak rekonsiliasi saja: tidak dihitung ke kuota rutin (WO dan slotnya tetap sama).
                    $this->quota->record($locked, ApkukQuotaLedgerEntry::TARGET_REPLACEMENT, (string) $locked->work_date?->toDateString(), (string) $locked->shift_code,
                        'TARGET_REPLACEMENT|'.$locked->getKey().'|'.$revision, null, ['outside_routine_quota' => true, 'target_revision' => $revision]);
                }

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            // Permintaan lain lebih dulu memakai target yang sama untuk WO aktif.
            throw ValidationException::withMessages(['target' => 'Target baru sudah dipakai WO aktif lain. Muat ulang halaman lalu pilih target lain.']);
        }
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: ?string}
     */
    private function replaceApkukTarget(WorkOrder $workOrder, array $input): array
    {
        if (! filled($input['apkuk_id'] ?? null)) {
            throw ValidationException::withMessages(['apkuk_id' => 'Pilih tiang APKUK pengganti.']);
        }
        // Urutan kunci: baris WO → kuota shift → ApkukSyncLock (generator: kuota → sync, tanpa menunggu baris WO).
        if ($workOrder->shift_code !== null && $workOrder->work_date !== null) {
            ApkukShiftQuota::lock($workOrder->work_date->toDateString(), $workOrder->shift_code);
        }
        ApkukSyncLock::shared();

        /** @var WorkOrderApkukTarget $target */
        $target = $workOrder->apkukTarget;
        $candidate = $this->candidates->find((int) $input['apkuk_id']);
        if ($candidate === null) {
            throw ValidationException::withMessages(['apkuk_id' => 'Data APKUK tidak ditemukan.']);
        }
        if ($candidate->apkuk->id === $target->apkuk_id || $candidate->targetKey === $target->target_key) {
            throw ValidationException::withMessages(['apkuk_id' => 'Tiang pengganti sama dengan target saat ini.']);
        }
        if ($candidate->activeWorkOrderCode !== null) {
            throw ValidationException::withMessages(['apkuk_id' => "Tiang ini sudah memiliki WO APKUK aktif ({$candidate->activeWorkOrderCode})."]);
        }
        if (! $candidate->isEligible()) {
            throw ValidationException::withMessages(['apkuk_id' => 'Tiang tidak memenuhi syarat WO APKUK: '.implode('; ', $candidate->issueLabels()).'.']);
        }
        if ($candidate->penyulang?->getKey() !== $workOrder->penyulang_id) {
            throw ValidationException::withMessages(['apkuk_id' => 'Tiang pengganti harus berada pada penyulang yang sama dengan WO.']);
        }
        if ($workOrder->source === WorkOrder::SOURCE_SYSTEM) {
            // WO generator mengikuti kepemilikan wilayah Section terverifikasi (aturan yang sama dengan generator).
            $resolved = SectionPoskoMap::load()->resolveCandidate($candidate);
            if ($resolved['posko']?->getKey() !== $workOrder->posko_id) {
                throw ValidationException::withMessages(['apkuk_id' => 'Tiang pengganti untuk WO generator harus berada di wilayah Posko WO menurut pemetaan Section terverifikasi.']);
            }
        }

        $previous = $this->apkukSnapshot($target);
        $apkuk = $candidate->apkuk;
        $target->fill([
            'apkuk_id' => $apkuk->id,
            'target_key' => $candidate->targetKey,
            'active_target_key' => $candidate->targetKey,
            'no_tiang' => $apkuk->no_tiang,
            'penyulang_source' => $apkuk->penyulang,
            'section_source' => $apkuk->section,
            'naik_dari' => $apkuk->naik_dari,
            'source_report_date' => $apkuk->tanggal,
            'source_status' => $apkuk->status,
            'source_terpasang_bh' => $apkuk->terpasang_bh,
            'source_kurang_bh' => $apkuk->kurang_bh,
            'latitude' => $apkuk->latitude,
            'longitude' => $apkuk->longitude,
            'target_quantity' => $candidate->targetQuantity(),
            'installed_quantity' => null,
            'remaining_quantity' => null,
        ])->save();

        return [$previous, $this->apkukSnapshot($target->fresh()), $candidate->sectionName ?? $workOrder->section_name];
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: ?string}
     */
    private function replaceLocationTarget(WorkOrder $workOrder, string $kind, array $input): array
    {
        $penyulang = $workOrder->penyulang ?? throw ValidationException::withMessages(['target' => 'Penyulang WO tidak ditemukan.']);
        $new = match ($kind) {
            self::TARGET_KEYPOINT => filled($input['keypoint_id'] ?? null)
                ? $this->targets->keypoint((int) $input['keypoint_id'], $penyulang)
                : throw ValidationException::withMessages(['keypoint_id' => 'Pilih aset jaringan pengganti.']),
            self::TARGET_VEGETASI => filled($input['vegetation_id'] ?? null)
                ? $this->targets->vegetation((int) $input['vegetation_id'], $penyulang, $input['vegetation_id_pohon'] ?? null)
                : throw ValidationException::withMessages(['vegetation_id' => 'Pilih titik vegetasi pengganti.']),
        };

        /** @var WorkOrderLocationTarget $location */
        $location = $workOrder->locationTarget;
        if ($new['target_key'] === $location->target_key) {
            throw ValidationException::withMessages(['target' => 'Target pengganti sama dengan target saat ini.']);
        }
        $previous = $this->locationSnapshot($location);
        $activeKey = implode('|', [$workOrder->team_type, $workOrder->work_type, $new['target_key']]);

        // Lepas kunci target lama dulu agar pemeriksaan titik ROW tidak bentrok dengan WO ini sendiri.
        $location->forceFill(['active_target_key' => null])->save();
        if ($workOrder->team_type === WorkOrder::TEAM_ROW) {
            $this->rowPointGuard->lock();
            $this->rowPointGuard->assertNoActiveRowAtPoint($new);
        }
        $existing = WorkOrderLocationTarget::query()->where('active_target_key', $activeKey)->with('workOrder:id,code')->first();
        if ($existing !== null) {
            throw ValidationException::withMessages(['target' => "Target pengganti sudah memiliki WO aktif ({$existing->workOrder?->code})."]);
        }

        $location->fill($new + ['active_target_key' => $activeKey])->save();

        return [$previous, $this->locationSnapshot($location->fresh()), $workOrder->section_name ?? ($new['section_source'] ?? null)];
    }

    // ---------------------------------------------------------------- buka kembali

    /** Alasan WO tidak dapat dibuka kembali; null bila boleh. */
    public static function reopenBlocker(WorkOrder $workOrder): ?string
    {
        if (! WorkOrderManagementSchema::ready()) {
            return self::NOT_READY;
        }

        return match (true) {
            $workOrder->status === WorkOrderStatus::SelesaiDiteruskan => 'WO Selesai Diteruskan tidak dapat dibuka kembali: pekerjaannya sudah dialihkan ke WO atau temuan lain dan belum ada aturan buka kembali.',
            $workOrder->status === WorkOrderStatus::Dibatalkan => 'WO yang dibatalkan tidak dapat dibuka kembali: belum ada aturan buka kembali untuk pembatalan.',
            $workOrder->status !== WorkOrderStatus::Selesai => 'Hanya WO berstatus Selesai yang dapat dibuka kembali.',
            $workOrder->isP0() => 'WO P0 tidak dapat dibuka kembali: kebijakan buka kembali P0 belum disahkan.',
            default => null,
        };
    }

    /**
     * @param  array{work_date: string, shift_code?: ?string, due_date?: ?string}  $input
     */
    public function reopen(WorkOrder $workOrder, User $admin, array $input, string $reason): WorkOrder
    {
        $reason = $this->requiredReason($reason);
        $workDate = (string) ($input['work_date'] ?? '');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $workDate)) {
            throw ValidationException::withMessages(['work_date' => 'Pilih tanggal kerja siklus baru.']);
        }

        // Jadwal divalidasi dari aturan shift/tanggal yang sama dengan WO baru: shift yang sudah berakhir ditolak.
        $shiftCode = null;
        if ($workOrder->shift_code !== null) {
            $shiftCode = (string) ($input['shift_code'] ?? '');
            $schedule = $this->schedule->forShift($workDate, $shiftCode);
        } else {
            if ($workDate < $this->shifts->today()) {
                throw ValidationException::withMessages(['work_date' => 'Tanggal kerja tidak boleh sebelum hari ini.']);
            }
            $schedule = $this->schedule->forDates($workDate, filled($input['due_date'] ?? null) ? (string) $input['due_date'] : $workDate);
        }

        try {
            return DB::transaction(function () use ($workOrder, $admin, $reason, $workDate, $shiftCode, $schedule): WorkOrder {
                /** @var WorkOrder $locked */
                $locked = WorkOrder::query()->lockForUpdate()->findOrFail($workOrder->getKey());
                $locked->load(['apkukTarget', 'locationTarget']);
                if (($blocker = self::reopenBlocker($locked)) !== null) {
                    throw new WorkflowConflictException($blocker, 'WO_NOT_REOPENABLE');
                }
                if ($locked->isApkuk() && $shiftCode !== null) {
                    ApkukShiftQuota::lock($workDate, $shiftCode);
                }

                $this->reacquireTarget($locked);

                $cycle = $locked->currentWorkCycle() + 1;
                $previous = [
                    'status' => $locked->status->value,
                    'started_at' => $locked->started_at?->toIso8601String(),
                    'completed_at' => $locked->completed_at?->toIso8601String(),
                    'work_date' => $locked->work_date?->toDateString(),
                    'shift_code' => $locked->shift_code,
                    'due_at' => $locked->due_at?->toIso8601String(),
                    'installed_quantity' => $locked->apkukTarget?->installed_quantity,
                    'work_cycle' => $locked->currentWorkCycle(),
                ];
                $reopen = WorkOrderReopen::create([
                    'work_order_id' => $locked->getKey(),
                    'work_cycle' => $cycle,
                    'previous_status' => $locked->status->value,
                    'previous_started_at' => $locked->started_at,
                    'previous_completed_at' => $locked->completed_at,
                    'previous_work_date' => $locked->work_date,
                    'previous_shift_code' => $locked->shift_code,
                    'previous_due_at' => $locked->due_at,
                    'previous_installed_quantity' => $locked->apkukTarget?->installed_quantity,
                    'work_date' => $workDate,
                    'shift_code' => $shiftCode,
                    'scheduled_start_at' => $schedule['scheduled_start_at'],
                    'due_at' => $schedule['due_at'],
                    'reason' => $reason,
                    'reopened_by_user_id' => $admin->getKey(),
                ]);

                $reopened = $this->lifecycle->reopen($locked, $admin, $reason, [
                    'work_date' => $workDate,
                    'shift_code' => $shiftCode,
                    'scheduled_start_at' => $schedule['scheduled_start_at'],
                    'due_at' => $schedule['due_at'],
                    'started_at' => null,
                    'completed_at' => null,
                    'work_cycle' => $cycle,
                    'reopened_at' => now(),
                ], [
                    'reopen_id' => $reopen->getKey(),
                    'work_cycle' => $cycle,
                    'previous' => $previous,
                    'work_date' => $workDate,
                    'shift_code' => $shiftCode,
                    'routine_quota' => 'OUTSIDE',
                ]);

                $this->audit->record('work_order', $locked->getKey(), $locked->code, AuditLog::ACTION_UPDATED, $previous, [
                    'status' => $reopened->status->value,
                    'work_cycle' => $cycle,
                    'work_date' => $workDate,
                    'shift_code' => $shiftCode,
                ], $admin, 'Buka kembali WO: '.$reason);

                if ($reopened->isApkuk() && $shiftCode !== null) {
                    // Di luar kuota generator: entry REOPEN tidak dihitung sebagai slot rutin.
                    $this->quota->record($reopened, ApkukQuotaLedgerEntry::REOPEN, $workDate, $shiftCode,
                        'REOPEN|'.$reopened->getKey().'|'.$cycle, null, ['outside_routine_quota' => true, 'work_cycle' => $cycle]);
                }

                return $reopened;
            });
        } catch (UniqueConstraintViolationException) {
            throw new WorkflowConflictException('Target WO ini sudah dipakai WO aktif lain; WO tidak dapat dibuka kembali.', 'WO_TARGET_CONFLICT');
        }
    }

    /** Kunci target diaktifkan kembali dengan pemeriksaan bentrok WO aktif lain pada target yang sama. */
    private function reacquireTarget(WorkOrder $workOrder): void
    {
        if (($target = $workOrder->apkukTarget) !== null) {
            $other = WorkOrderApkukTarget::query()->where('active_target_key', $target->target_key)
                ->where('work_order_id', '!=', $workOrder->getKey())->with('workOrder:id,code')->first();
            if ($other !== null) {
                throw new WorkflowConflictException("Tiang target sudah memiliki WO aktif lain ({$other->workOrder?->code}); WO tidak dapat dibuka kembali.", 'WO_TARGET_CONFLICT');
            }
            $target->forceFill(['active_target_key' => $target->target_key])->save();
        }

        if (($location = $workOrder->locationTarget) !== null) {
            $key = implode('|', [$workOrder->team_type, $workOrder->work_type, $location->target_key]);
            if ($workOrder->team_type === WorkOrder::TEAM_ROW) {
                $this->rowPointGuard->lock();
                try {
                    $this->rowPointGuard->assertNoActiveRowAtPoint($location->getAttributes());
                } catch (ValidationException) {
                    throw new WorkflowConflictException('Titik ROW ini sudah memiliki WO ROW aktif lain; WO tidak dapat dibuka kembali.', 'WO_TARGET_CONFLICT');
                }
            }
            $other = WorkOrderLocationTarget::query()->where('active_target_key', $key)
                ->where('work_order_id', '!=', $workOrder->getKey())->with('workOrder:id,code')->first();
            if ($other !== null) {
                throw new WorkflowConflictException("Target sudah memiliki WO aktif lain ({$other->workOrder?->code}); WO tidak dapat dibuka kembali.", 'WO_TARGET_CONFLICT');
            }
            $location->forceFill(['active_target_key' => $key])->save();
        }
    }

    // ---------------------------------------------------------------- koreksi laporan

    /** Alasan laporan tidak dapat dikoreksi; null bila boleh. */
    public static function correctionBlocker(WorkOrder $workOrder, WorkOrderReport $report): ?string
    {
        if (! WorkOrderManagementSchema::ready()) {
            return self::NOT_READY;
        }

        return match (true) {
            $report->work_order_id !== $workOrder->getKey() => 'Laporan bukan milik WO ini.',
            ! $report->isCurrentVersion() => 'Versi laporan ini sudah dikoreksi; koreksi versi terbaru.',
            $report->verification_status === WorkOrderReport::VERIFICATION_MENUNGGU => 'Laporan masih menunggu verifikasi; setujui atau tolak terlebih dahulu.',
            $report->verification_status === WorkOrderReport::VERIFICATION_DITOLAK => 'Laporan yang ditolak tidak dikoreksi; tim lapangan mengirim laporan baru.',
            $workOrder->status === WorkOrderStatus::Dibatalkan => 'WO dibatalkan; laporan tidak dapat dikoreksi.',
            default => null,
        };
    }

    /**
     * @param  array{installed_quantity?: int|string|null, notes?: ?string}  $input
     */
    public function correctReport(WorkOrder $workOrder, WorkOrderReport $report, User $admin, array $input, string $reason): WorkOrderReport
    {
        $reason = $this->requiredReason($reason);

        return DB::transaction(function () use ($workOrder, $report, $admin, $input, $reason): WorkOrderReport {
            /** @var WorkOrder $locked */
            $locked = WorkOrder::query()->lockForUpdate()->findOrFail($workOrder->getKey());
            /** @var WorkOrderReport $original */
            $original = WorkOrderReport::query()->lockForUpdate()->findOrFail($report->getKey());
            if (($blocker = self::correctionBlocker($locked, $original)) !== null) {
                throw new WorkflowConflictException($blocker, 'REPORT_NOT_CORRECTABLE');
            }

            $installed = $original->installed_quantity;
            $remaining = $original->remaining_quantity;
            if ($original->report_type === WorkOrderReport::TYPE_PEMASANGAN_SELESAI && filled($input['installed_quantity'] ?? null)) {
                $installed = filter_var($input['installed_quantity'], FILTER_VALIDATE_INT);
                if ($installed === false || $installed < 1 || $installed > 1000) {
                    throw ValidationException::withMessages(['installed_quantity' => 'Isi jumlah APKUK terpasang yang benar (1–1000 bh).']);
                }
                $remaining = max(0, (int) $locked->apkukTarget?->target_quantity - $installed);
            }
            $notes = array_key_exists('notes', $input) ? (filled($input['notes']) ? trim((string) $input['notes']) : null) : $original->notes;

            $before = ['installed_quantity' => $original->installed_quantity, 'notes' => $original->notes];
            $after = ['installed_quantity' => $installed, 'notes' => $notes];
            if ($before === $after) {
                throw ValidationException::withMessages(['reason' => 'Tidak ada isi laporan yang berubah.']);
            }

            $version = WorkOrderReport::create([
                'work_order_id' => $locked->getKey(),
                'report_type' => $original->report_type,
                'verification_status' => $original->verification_status,
                'installed_quantity' => $installed,
                'remaining_quantity' => $remaining,
                'notes' => $notes,
                'latitude' => $original->latitude,
                'longitude' => $original->longitude,
                'gps_accuracy_m' => $original->gps_accuracy_m,
                // Waktu pelaksanaan dan penerimaan tetap milik kiriman lapangan; waktu koreksi = created_at.
                'occurred_at' => $original->occurred_at,
                'received_at' => $original->received_at,
                'submitted_by_field_team_id' => $original->submitted_by_field_team_id,
                'submitted_by_user_id' => $admin->getKey(),
                'verified_by_user_id' => $original->verified_by_user_id,
                'verified_at' => $original->verified_at,
                'verification_note' => $original->verification_note,
                'work_cycle' => $original->work_cycle ?? 1,
                'target_revision' => $original->target_revision ?? 1,
                'report_revision' => ($original->report_revision ?? 1) + 1,
                'supersedes_report_id' => $original->getKey(),
                'correction_reason' => $reason,
                'corrected_by_user_id' => $admin->getKey(),
            ]);
            foreach ($original->personnel()->get() as $person) {
                WorkOrderReportPersonnel::create(['work_order_report_id' => $version->getKey()] + $person->only(['field_personnel_id', 'personnel_name']));
            }
            // Penanda versi saja: isi laporan asli, foto, dan personelnya tidak diubah.
            $original->forceFill(['superseded_at' => now(), 'superseded_by_report_id' => $version->getKey()])->save();

            if ($original->report_type === WorkOrderReport::TYPE_PEMASANGAN_SELESAI) {
                self::recomputeApkukRealization($locked);
            }

            $this->lifecycle->log($locked, WorkOrderStatusLog::ACTION_REPORT_CORRECTED, null, null, $admin, $reason, [
                'report_id' => $original->getKey(),
                'corrected_report_id' => $version->getKey(),
                'report_revision' => $version->report_revision,
                'work_cycle' => $version->work_cycle,
                'before' => $before,
                'after' => $after,
            ]);
            $this->audit->record('work_order_report', $original->getKey(), $locked->code, AuditLog::ACTION_UPDATED, $before, $after + [
                'corrected_report_id' => $version->getKey(),
            ], $admin, 'Koreksi laporan: '.$reason);

            return $version;
        });
    }

    // ---------------------------------------------------------------- realisasi

    /**
     * Realisasi APKUK WO = jumlah `installed_quantity` laporan PEMASANGAN_SELESAI versi berlaku (tidak
     * digantikan koreksi dan tidak ditolak) di seluruh siklus. Setiap kiriman dihitung tepat sekali:
     * buka kembali tidak menghitung ulang siklus sebelumnya, koreksi menggantikan versinya sendiri.
     * Tanpa laporan pemasangan, nilai yang ada tidak diubah (mis. TEMUAN_SUDAH_LENGKAP = 0).
     */
    public static function recomputeApkukRealization(WorkOrder $workOrder, bool $alreadyComplete = false): void
    {
        $target = WorkOrderApkukTarget::query()->where('work_order_id', $workOrder->getKey())->first();
        if ($target === null) {
            return;
        }

        $installed = (int) WorkOrderReport::query()
            ->where('work_order_id', $workOrder->getKey())
            ->where('report_type', WorkOrderReport::TYPE_PEMASANGAN_SELESAI)
            ->where('verification_status', '!=', WorkOrderReport::VERIFICATION_DITOLAK)
            ->when(WorkOrderManagementSchema::ready(), fn ($query) => $query->whereNull('superseded_at'))
            ->sum('installed_quantity');
        if ($installed === 0 && ! $alreadyComplete) {
            return;
        }

        $target->forceFill([
            'installed_quantity' => $installed,
            'remaining_quantity' => $alreadyComplete ? 0 : max(0, (int) $target->target_quantity - $installed),
        ])->save();
    }

    // ---------------------------------------------------------------- util

    private function requiredReason(string $reason): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reason' => 'Alasan wajib diisi (minimal 5 karakter).']);
        }

        return $reason;
    }

    /** @return array<string, mixed> */
    private function apkukSnapshot(WorkOrderApkukTarget $target): array
    {
        return array_map(fn ($value) => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value, $target->only([
            'apkuk_id', 'target_key', 'no_tiang', 'penyulang_source', 'section_source', 'naik_dari', 'source_report_date',
            'source_status', 'source_terpasang_bh', 'source_kurang_bh', 'latitude', 'longitude', 'target_quantity',
        ]));
    }

    /** @return array<string, mixed> */
    private function locationSnapshot(WorkOrderLocationTarget $target): array
    {
        return $target->only([
            'target_type', 'source_ref', 'target_key', 'label', 'asset_type', 'penyulang_source', 'section_source',
            'latitude', 'longitude', 'snapshot',
        ]);
    }

    /** Tanggal operasional hari ini (WIB), untuk default form. */
    public function today(): string
    {
        return $this->shifts->today();
    }
}
