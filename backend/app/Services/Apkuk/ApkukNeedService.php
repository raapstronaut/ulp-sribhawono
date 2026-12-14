<?php

namespace App\Services\Apkuk;

use App\Enums\WorkOrderStatus;
use App\Models\ApkukGenerationRun;
use App\Models\ApkukInternalNeed;
use App\Models\AuditLog;
use App\Models\FieldTeam;
use App\Models\InspectionFinding;
use App\Models\NetworkAsset;
use App\Models\Penyulang;
use App\Models\Posko;
use App\Models\ShiftInstance;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderApkukTarget;
use App\Models\WorkOrderStatusLog;
use App\Services\Apkuk\Generation\ApkukShiftQuota;
use App\Services\ApkukCandidateService;
use App\Services\Audit\AuditLogger;
use App\Services\ShiftService;
use App\Services\Work\WorkflowConflictException;
use App\Services\Work\WorkOrderCodeGenerator;
use App\Services\WorkOrderLifecycleService;
use App\Support\InternalAssetSchema;
use App\Support\OperationalArea;
use App\Support\PenyulangName;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Kebutuhan APKUK yang dicatat langsung oleh TL Teknik tanpa SPS.
 *
 * - Identitas target sama dengan kandidat SPS/INSPEKSI: penyulang + tiang (ApkukCandidateService::targetKey).
 * - Tidak ada baris `apkuks` yang dibuat; WO memakai target snapshot dengan apkuk_id = null.
 * - Cegah hitung ganda: satu kebutuhan terbuka per tiang; ditolak bila tiang sudah punya WO APKUK
 *   aktif atau temuan INSPEKSI tervalidasi yang belum menjadi WO. Laporan SPS lama yang masih
 *   BELUM EKSEKUSI untuk tiang yang sama hanya dapat digantikan dengan konfirmasi eksplisit TL;
 *   jejaknya disimpan, dan generator tidak menerbitkan WO SPS untuk tiang yang sudah diwakili.
 */
class ApkukNeedService
{
    private const CODE_ATTEMPTS = 3;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ShiftService $shifts,
        private readonly WorkOrderCodeGenerator $codes,
        private readonly WorkOrderLifecycleService $lifecycle,
    ) {}

    /** @param array{penyulang_id: string, no_tiang?: ?string, network_asset_id?: ?string, quantity: int|string, reason: string, reference?: ?string, section_name?: ?string, latitude?: mixed, longitude?: mixed, supersede_legacy?: bool} $data */
    public function create(User $admin, array $data): ApkukInternalNeed
    {
        InternalAssetSchema::assertAvailable();
        $penyulang = Penyulang::query()->whereKey($data['penyulang_id'] ?? null)->where('is_active', true)->first();
        if ($penyulang === null || ! filled($penyulang->kode_penyulang)) {
            throw ValidationException::withMessages(['penyulang_id' => 'Penyulang tidak ditemukan atau tidak aktif.']);
        }
        $asset = null;
        if (filled($data['network_asset_id'] ?? null)) {
            $asset = NetworkAsset::query()->whereKey($data['network_asset_id'])->where('is_active', true)->first();
            if ($asset === null || $asset->asset_type !== 'TIANG_TM' || $asset->penyulang_id !== $penyulang->getKey()) {
                throw ValidationException::withMessages(['network_asset_id' => 'Aset harus tiang TM aktif pada penyulang yang sama.']);
            }
        }
        $pole = ApkukCandidateService::normalizePole($asset?->asset_code ?? ($data['no_tiang'] ?? ''));
        if (in_array($pole, ['', '-', 'DUMMY'], true) || mb_strlen($pole) > 100) {
            throw ValidationException::withMessages(['no_tiang' => 'Nomor tiang wajib dan harus sah.']);
        }
        $quantity = (int) $data['quantity'];
        if ($quantity < 1 || $quantity > 50) {
            throw ValidationException::withMessages(['quantity' => 'Jumlah kebutuhan 1–50 buah.']);
        }
        $reason = trim((string) $data['reason']);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reason' => 'Alasan/dasar kebutuhan wajib diisi (minimal 5 karakter).']);
        }
        [$lat, $lng] = $this->coordinates($data['latitude'] ?? null, $data['longitude'] ?? null, $asset);
        $key = ApkukCandidateService::targetKey($penyulang->kode_penyulang, $pole);

        return DB::transaction(function () use ($admin, $data, $penyulang, $asset, $pole, $quantity, $reason, $lat, $lng, $key): ApkukInternalNeed {
            // Kunci per tiang agar dua TL tidak mencatat kebutuhan yang sama bersamaan.
            if (DB::getDriverName() === 'pgsql') {
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ['apkuk-need|'.$key]);
            }
            $this->assertNoDuplicate($penyulang, $pole, $key);
            $legacy = $this->openLegacy($penyulang, $pole);
            if ($legacy !== [] && ! ($data['supersede_legacy'] ?? false)) {
                throw ValidationException::withMessages(['supersede_legacy' => 'Tiang ini masih punya laporan APKUK SPS lama yang belum dieksekusi ('.implode(', ', array_column($legacy, 'source_id')).'). Centang konfirmasi bila kebutuhan internal ini menggantikannya; laporan lama tidak diubah dan tidak akan dijadikan WO terpisah.']);
            }

            $need = ApkukInternalNeed::create([
                'penyulang_id' => $penyulang->getKey(),
                'no_tiang' => $pole,
                'network_asset_id' => $asset?->getKey(),
                'quantity' => $quantity,
                'reason' => $reason,
                'reference' => filled($data['reference'] ?? null) ? trim((string) $data['reference']) : null,
                'section_name' => filled($data['section_name'] ?? null) ? trim((string) $data['section_name']) : null,
                'latitude' => $lat,
                'longitude' => $lng,
                'status' => ApkukInternalNeed::STATUS_TERBUKA,
                'superseded_legacy' => $legacy === [] ? null : $legacy,
                'created_by_user_id' => $admin->getKey(),
            ]);
            $this->audit->record('apkuk_internal_need', $need->getKey(), $penyulang->kode_penyulang.' '.$pole, AuditLog::ACTION_CREATED, null, $need->only(['penyulang_id', 'no_tiang', 'quantity', 'reason', 'reference', 'section_name', 'superseded_legacy']), $admin, $reason);

            return $need;
        });
    }

    public function cancel(User $admin, ApkukInternalNeed $need, string $reason): ApkukInternalNeed
    {
        InternalAssetSchema::assertAvailable();
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['cancel_reason' => 'Alasan pembatalan wajib diisi.']);
        }

        return DB::transaction(function () use ($admin, $need, $reason): ApkukInternalNeed {
            $locked = ApkukInternalNeed::query()->lockForUpdate()->findOrFail($need->getKey());
            if ($locked->status !== ApkukInternalNeed::STATUS_TERBUKA) {
                throw new WorkflowConflictException('Hanya kebutuhan yang masih terbuka yang dapat dibatalkan.', 'APKUK_NEED_NOT_OPEN');
            }
            $locked->forceFill(['status' => ApkukInternalNeed::STATUS_DIBATALKAN, 'cancel_reason' => $reason])->save();
            $this->audit->record('apkuk_internal_need', $locked->getKey(), $locked->no_tiang, AuditLog::ACTION_CLOSED, ['status' => ApkukInternalNeed::STATUS_TERBUKA], ['status' => ApkukInternalNeed::STATUS_DIBATALKAN], $admin, $reason);

            return $locked;
        });
    }

    /** @param array{posko_id: string, field_team_id?: ?string, work_date: string, shift_code: string, notes?: ?string} $input */
    public function createManualWorkOrder(ApkukInternalNeed $need, User $admin, array $input): WorkOrder
    {
        InternalAssetSchema::assertAvailable();
        $now = CarbonImmutable::now();
        $date = (string) $input['work_date'];
        $shift = (string) $input['shift_code'];
        if (! in_array($shift, $this->shifts->codes(), true)) {
            throw ValidationException::withMessages(['shift_code' => 'Shift tidak dikenal.']);
        }
        $window = $this->shifts->window($date, $shift);
        if ($window['end']->lte($now)) {
            throw ValidationException::withMessages(['shift_code' => 'Shift yang dipilih sudah berakhir.']);
        }
        $posko = Posko::query()->whereKey($input['posko_id'])->where('is_active', true)->first()
            ?? throw ValidationException::withMessages(['posko_id' => 'POSKO tidak ditemukan atau tidak aktif.']);
        $team = null;
        if (filled($input['field_team_id'] ?? null)) {
            $team = FieldTeam::query()->whereKey($input['field_team_id'])->where('is_active', true)->first();
            if ($team === null || $team->role !== WorkOrder::TEAM_POSKO || $team->posko_id !== $posko->getKey()) {
                throw ValidationException::withMessages(['field_team_id' => 'Tim pelaksana harus tim aktif milik POSKO yang dipilih.']);
            }
        }

        for ($attempt = 1; $attempt <= self::CODE_ATTEMPTS; $attempt++) {
            try {
                return DB::transaction(function () use ($need, $admin, $input, $date, $shift, $window, $posko, $team, $now): WorkOrder {
                    ApkukShiftQuota::lock($date, $shift);

                    return $this->issue($need, $posko, $date, $shift, $window, $now, [
                        'source' => WorkOrder::SOURCE_ADMIN_MANUAL,
                        'field_team_id' => $team?->getKey(),
                        'created_by_user_id' => $admin->getKey(),
                        'notes' => filled($input['notes'] ?? null) ? trim($input['notes']) : null,
                    ], $admin, ['assignment_by' => 'ADMIN_MANUAL']);
                });
            } catch (UniqueConstraintViolationException $e) {
                if (ApkukInternalNeed::query()->whereKey($need->getKey())->whereNotNull('follow_up_work_order_id')->exists()) {
                    throw new WorkflowConflictException('Kebutuhan ini sudah memiliki WO.', 'APKUK_NEED_NOT_OPEN');
                }
                if ($attempt === self::CODE_ATTEMPTS) {
                    throw $e;
                }
            }
        }

        throw new WorkflowConflictException('WO tidak dapat dibuat setelah batas percobaan.');
    }

    /** Dipanggil ApkukShiftGenerator di dalam transaksi + kunci generator/kuota shift. */
    public function createSystem(string $needId, Posko $posko, ShiftInstance $shift, ApkukGenerationRun $run, string $expectedKey, ?string $section, int $rank, CarbonImmutable $now): WorkOrder
    {
        $date = $shift->operational_date->toDateString();
        $window = $this->shifts->window($date, $shift->shift_code);

        return DB::transaction(fn () => $this->issue(ApkukInternalNeed::query()->findOrFail($needId), $posko, $date, $shift->shift_code, $window, $now, [
            'source' => WorkOrder::SOURCE_SYSTEM,
            'generation_run_id' => $run->getKey(),
            'section_name' => $section,
        ], null, ['rank' => $rank, 'generation_run_id' => $run->getKey(), 'expected_key' => $expectedKey, 'posko_mapping' => ['dasar' => 'SECTION_PIC_RAW', 'section' => $section]]));
    }

    /**
     * @param  array{start: CarbonImmutable, end: CarbonImmutable}  $window
     * @param  array<string, mixed>  $woAttributes
     * @param  array<string, mixed>  $logPayload
     */
    private function issue(ApkukInternalNeed $need, Posko $posko, string $date, string $shift, array $window, CarbonImmutable $now, array $woAttributes, ?User $admin, array $logPayload): WorkOrder
    {
        $locked = ApkukInternalNeed::query()->lockForUpdate()->findOrFail($need->getKey());
        if ($locked->status !== ApkukInternalNeed::STATUS_TERBUKA || $locked->follow_up_work_order_id !== null) {
            throw new WorkflowConflictException('Kebutuhan sudah ditugaskan atau dibatalkan.', 'APKUK_NEED_NOT_OPEN');
        }
        $penyulang = $locked->penyulang;
        if ($penyulang === null || ! $penyulang->is_active || ! filled($penyulang->kode_penyulang)) {
            throw new WorkflowConflictException('Penyulang kebutuhan tidak aktif.');
        }
        $key = ApkukCandidateService::targetKey($penyulang->kode_penyulang, $locked->no_tiang);
        if (isset($logPayload['expected_key']) && $logPayload['expected_key'] !== $key) {
            throw new WorkflowConflictException('Identitas target kebutuhan berubah sejak dievaluasi.');
        }
        unset($logPayload['expected_key']);
        $active = WorkOrderApkukTarget::query()->where('active_target_key', $key)->with('workOrder:id,code')->first();
        if ($active !== null) {
            throw new WorkflowConflictException("Tiang sudah memiliki WO APKUK aktif ({$active->workOrder?->code}).");
        }

        $wo = WorkOrder::create([
            ...array_diff_key($woAttributes, ['notes' => 1]),
            'code' => $this->codes->next(WorkOrderCodeGenerator::KIND_APKUK, $now),
            'team_type' => WorkOrder::TEAM_POSKO,
            'work_type' => WorkOrder::TYPE_PEMASANGAN_APKUK,
            'status' => WorkOrderStatus::Ditugaskan,
            'posko_id' => $posko->getKey(),
            'penyulang_id' => $penyulang->getKey(),
            'section_name' => $woAttributes['section_name'] ?? $locked->section_name,
            'work_date' => $date,
            'shift_code' => $shift,
            'scheduled_start_at' => $window['start']->setTimezone(config('app.timezone')),
            'due_at' => $window['end']->setTimezone(config('app.timezone')),
            'notes' => filled($woAttributes['notes'] ?? null) ? $woAttributes['notes'] : $locked->reason,
        ]);
        WorkOrderApkukTarget::create([
            'work_order_id' => $wo->getKey(),
            'apkuk_id' => null, // BUKAN baris SPS
            'apkuk_internal_need_id' => $locked->getKey(),
            'target_key' => $key,
            'active_target_key' => $key,
            'no_tiang' => $locked->no_tiang,
            'penyulang_source' => $penyulang->kode_penyulang,
            'section_source' => $locked->section_name,
            'source_report_date' => $locked->created_at?->setTimezone(ShiftService::TIMEZONE)->toDateString(),
            'source_status' => 'KEBUTUHAN_TL',
            'source_kurang_bh' => $locked->quantity,
            'latitude' => $locked->latitude,
            'longitude' => $locked->longitude,
            'target_quantity' => $locked->quantity,
        ]);
        $locked->forceFill(['status' => ApkukInternalNeed::STATUS_DITUGASKAN, 'follow_up_work_order_id' => $wo->getKey()])->save();
        $this->lifecycle->log($wo, WorkOrderStatusLog::ACTION_CREATED, null, WorkOrderStatus::Ditugaskan, $admin, null, $logPayload + [
            'source' => $woAttributes['source'],
            'origin' => 'KEBUTUHAN_TL',
            'apkuk_internal_need_id' => $locked->getKey(),
            'apkuk_id' => null,
            'target_key' => $key,
            'target_quantity' => $locked->quantity,
            'posko_id' => $posko->getKey(),
            'work_date' => $date,
            'shift_code' => $shift,
        ]);

        return $wo;
    }

    private function assertNoDuplicate(Penyulang $penyulang, string $pole, string $key): void
    {
        if (ApkukInternalNeed::query()->where('penyulang_id', $penyulang->getKey())->where('no_tiang', $pole)->where('status', ApkukInternalNeed::STATUS_TERBUKA)->exists()) {
            throw ValidationException::withMessages(['no_tiang' => 'Tiang ini sudah punya kebutuhan APKUK internal yang masih terbuka.']);
        }
        if (($active = WorkOrderApkukTarget::query()->where('active_target_key', $key)->with('workOrder:id,code')->first()) !== null) {
            throw ValidationException::withMessages(['no_tiang' => "Tiang ini sudah memiliki WO APKUK aktif ({$active->workOrder?->code})."]);
        }
        $finding = InspectionFinding::query()
            ->where('validation_status', InspectionFinding::VALIDATION_DISETUJUI)
            ->where('suggested_team_type', WorkOrder::TEAM_POSKO)
            ->whereNull('follow_up_work_order_id')
            ->whereHas('inspection', fn ($q) => $q->where('penyulang_id', $penyulang->getKey()))
            ->get(['id', 'apkuk_no_tiang', 'inspection_id'])
            ->first(fn (InspectionFinding $f) => ApkukCandidateService::normalizePole($f->apkuk_no_tiang) === $pole);
        if ($finding !== null) {
            throw ValidationException::withMessages(['no_tiang' => 'Tiang ini sudah tercatat lewat temuan INSPEKSI tervalidasi yang belum menjadi WO. Gunakan temuan tersebut agar tidak terhitung ganda.']);
        }
    }

    /** @return array<int, array{apkuk_id: int, source_id: ?string, status: ?string, kurang_bh: ?int, tanggal: ?string}> */
    private function openLegacy(Penyulang $penyulang, string $pole): array
    {
        return ApkukSourceState::active(DB::table('apkuks'))
            ->whereIn(DB::raw(PenyulangName::sqlNormalized('penyulang')), PenyulangName::sourceNames($penyulang))
            ->where('status', 'BELUM EKSEKUSI')
            ->get(['id', 'source_id', 'status', 'kurang_bh', 'tanggal', 'no_tiang'])
            ->filter(fn ($row) => ApkukCandidateService::normalizePole($row->no_tiang) === $pole)
            ->map(fn ($row) => ['apkuk_id' => (int) $row->id, 'source_id' => $row->source_id, 'status' => $row->status, 'kurang_bh' => $row->kurang_bh === null ? null : (int) $row->kurang_bh, 'tanggal' => $row->tanggal])
            ->values()->all();
    }

    /** @return array{0: ?string, 1: ?string} */
    private function coordinates(mixed $lat, mixed $lng, ?NetworkAsset $asset): array
    {
        if (! filled($lat) && ! filled($lng)) {
            return $asset?->hasCoordinates() ? [(string) $asset->latitude, (string) $asset->longitude] : [null, null];
        }
        if (! filled($lat) || ! filled($lng) || ! is_numeric($lat) || ! is_numeric($lng) || OperationalArea::issue((float) $lat, (float) $lng) !== null) {
            throw ValidationException::withMessages(['latitude' => 'Koordinat harus berpasangan dan berada di wilayah operasional.']);
        }

        return [(string) $lat, (string) $lng];
    }
}
