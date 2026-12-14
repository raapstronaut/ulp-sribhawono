<?php

namespace App\Services\Pasila;

use App\Enums\WorkOrderStatus;
use App\Models\AuditLog;
use App\Models\FieldFinding;
use App\Models\FieldTeam;
use App\Models\P0Item;
use App\Models\PasilaSession;
use App\Models\Penyulang;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderLocationTarget;
use App\Models\WorkOrderMedia;
use App\Models\WorkOrderStatusLog;
use App\Services\Apkuk\ApkukSectionService;
use App\Services\Apkuk\SectionPoskoMap;
use App\Services\Audit\AuditLogger;
use App\Services\ShiftService;
use App\Services\Work\FieldWorkScope;
use App\Services\Work\IdempotentSubmission;
use App\Services\Work\MediaStore;
use App\Services\Work\TeamWorkOrderCreator;
use App\Services\Work\WorkflowConflictException;
use App\Services\Work\WorkOrderCodeGenerator;
use App\Services\Work\WorkSchedule;
use App\Services\WorkOrderLifecycleService;
use App\Support\FieldWorkflowSchema;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * P0 lapangan dan temuan lapangan POSKO (WP-03).
 *
 * 1. Petugas POSKO membuat P0 tanpa ACC awal dari sumber yang sah dan milik timnya:
 *    - WORK_ORDER: WO APKUK harian milik tim yang sudah dimulai (tanpa sesi PASILA; tidak ada sesi fiktif);
 *    - PASILA_SESSION: sesi PASILA milik Posko tim, waktu kejadian di dalam jendela shift sesi.
 *    P0 menjadi WO P0 (DITUGASKAN, sumber FIELD_P0) di luar kuota APKUK: tidak ada alokasi, ledger,
 *    atau generator yang terlibat. Pelaksanaan, laporan BEFORE/AFTER, dan verifikasi TL Teknik memakai
 *    alur WO P0 yang sudah ada (laporan P0 selalu MENUNGGU_VERIFIKASI; petugas tidak dapat menyetujui).
 * 2. P0 yang tidak dapat dituntaskan dikonversi menjadi temuan lapangan secara atomik dan idempoten:
 *    WO P0 → SELESAI_DITERUSKAN (bukan penyelesaian fisik), bukti parsial disimpan sebagai media WO P0
 *    dengan field_finding_id, satu temuan per P0. Tidak ada carry-over otomatis ke shift berikutnya.
 * 3. TL Teknik memvalidasi temuan: tindak lanjut ke POSKO (P0 baru), ROW, atau HARSUS; atau menolak.
 *
 * Tidak ada kebijakan keselamatan/kewenangan yang dikarang: kelayakan pekerjaan untuk POSKO tetap
 * tanggung jawab petugas dan prosedur PLN; sistem hanya menegakkan kepemilikan, sumber, dan bukti.
 */
class FieldP0Service
{
    private const MIN_TEXT = 10;

    private const FUTURE_TOLERANCE_MINUTES = 10;

    private const CODE_ATTEMPTS = 3;

    private const MAX_PHOTOS = 10;

    /** Status WO P0 yang masih dapat dikerjakan atau dikonversi. */
    private const OPEN = [WorkOrderStatus::Ditugaskan, WorkOrderStatus::Dikerjakan, WorkOrderStatus::DijadwalkanUlang];

    public function __construct(
        private readonly ShiftService $shifts,
        private readonly WorkSchedule $schedule,
        private readonly WorkOrderCodeGenerator $codes,
        private readonly WorkOrderLifecycleService $lifecycle,
        private readonly AuditLogger $audit,
        private readonly MediaStore $media,
        private readonly TeamWorkOrderCreator $creator,
    ) {}

    /**
     * @param  array{source_type: string, source_id: string, description: string, latitude: mixed, longitude: mixed, gps_accuracy_m?: mixed, asset_label?: ?string, occurred_at?: ?string, section?: ?string, client_request_id?: ?string}  $data
     */
    public function create(User $account, array $data): P0Item
    {
        $this->assertEnabled();
        $team = $this->poskoTeam($account);
        $occurredAt = filled($data['occurred_at'] ?? null) ? CarbonImmutable::parse((string) $data['occurred_at'], ShiftService::TIMEZONE) : null;

        return IdempotentSubmission::run(
            P0Item::class,
            $data['client_request_id'] ?? null,
            ['field_team_id', $team->getKey(), 'tim lain'],
            array_filter([
                'source_type' => $data['source_type'],
                'source' => fn (P0Item $item) => (string) ($data['source_type'] === P0Item::SOURCE_WORK_ORDER ? $item->source_work_order_id : $item->pasila_session_id) === (string) $data['source_id'],
                'description' => IdempotentSubmission::text($data['description']),
                'latitude' => IdempotentSubmission::decimal($data['latitude'], 7),
                'longitude' => IdempotentSubmission::decimal($data['longitude'], 7),
                'asset_label' => IdempotentSubmission::text($data['asset_label'] ?? null),
                'occurred_at' => $occurredAt === null ? null : fn (P0Item $item) => $item->occurred_at?->equalTo($occurredAt) ?? false,
            ], fn ($value) => $value !== null),
            fn () => $this->createNow($account, $team, $data, $occurredAt),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createNow(User $account, FieldTeam $team, array $data, ?CarbonImmutable $occurredAt): P0Item
    {
        $description = $this->text($data['description'] ?? null, 'description');
        $now = CarbonImmutable::now();
        $occurredAt ??= $now;
        if ($occurredAt->gt($now->addMinutes(self::FUTURE_TOLERANCE_MINUTES))) {
            throw ValidationException::withMessages(['occurred_at' => 'Waktu kejadian tidak boleh di masa depan.']);
        }

        $source = match ($data['source_type'] ?? null) {
            P0Item::SOURCE_WORK_ORDER => $this->workOrderSource($team, (string) $data['source_id']),
            P0Item::SOURCE_PASILA_SESSION => $this->sessionSource($team, (string) $data['source_id'], $occurredAt, $data['section'] ?? null),
            default => throw ValidationException::withMessages(['source_type' => 'Sumber P0 lapangan hanya WO harian (WORK_ORDER) atau sesi PASILA (PASILA_SESSION).']),
        };
        $instance = $this->shifts->instanceAt($occurredAt);

        return $this->withRetry(fn () => DB::transaction(function () use ($account, $team, $data, $description, $occurredAt, $source, $instance): P0Item {
            if ($source['session'] !== null) {
                // Nomor urut P0 dalam sesi diserialkan per sesi, sama seperti P0 legacy.
                PasilaSession::query()->whereKey($source['session']->getKey())->lockForUpdate()->first();
            }
            [$code, $sequence] = $this->nextCode($team->posko_id, $team->posko?->kode_posko, $instance['operational_date'], $instance['code'], $source['session']);

            $item = P0Item::create([
                'code' => $code,
                'pasila_session_id' => $source['session']?->getKey(),
                'sequence' => $sequence,
                'posko_id' => $team->posko_id,
                'penyulang_id' => $source['penyulang_id'],
                'section_key' => $source['section_key'],
                'section_name' => $source['section_name'],
                'origin' => P0Item::ORIGIN_FIELD,
                'source_type' => $data['source_type'],
                'source_snapshot' => $source['snapshot'],
                'description' => $description,
                'approval_status' => P0Item::APPROVAL_TIDAK_PERLU,
                'replacement_status' => P0Item::REPLACEMENT_TIDAK_PERLU,
                'workflow_version' => P0Item::WORKFLOW_FIELD_V1,
                'source_work_order_id' => $source['work_order']?->getKey(),
                'field_team_id' => $team->getKey(),
                'operational_date' => $instance['operational_date'],
                'shift_code' => $instance['code'],
                'occurred_at' => $occurredAt->utc(),
                'latitude' => $data['latitude'],
                'longitude' => $data['longitude'],
                'asset_label' => IdempotentSubmission::text($data['asset_label'] ?? null),
                'client_request_id' => $data['client_request_id'] ?? null,
                'created_by_user_id' => $account->getKey(),
            ]);

            $workOrder = $this->p0WorkOrder($item, $account, WorkOrder::SOURCE_FIELD_P0, $instance['operational_date'], $instance['code'], $team, [
                'target_type' => WorkOrderLocationTarget::TYPE_TEMUAN_LAPANGAN,
                'source_ref' => (string) $item->getKey(),
                'target_key' => 'P0L:'.$item->getKey(),
                'label' => $item->asset_label ?: 'Titik P0 lapangan '.$item->code,
                'asset_type' => null,
                'penyulang_source' => $source['penyulang_label'],
                'section_source' => $item->section_name,
                'latitude' => $data['latitude'],
                'longitude' => $data['longitude'],
                'snapshot' => ['p0_item_id' => $item->getKey(), 'source_type' => $item->source_type] + $source['snapshot'],
            ], [
                'p0_origin' => P0Item::ORIGIN_FIELD,
                'source_work_order_id' => $item->source_work_order_id,
                'pasila_session_id' => $item->pasila_session_id,
                'occurred_at' => $item->occurred_at->toIso8601String(),
                'counts_toward_routine' => false,
            ]);
            $item->forceFill(['work_order_id' => $workOrder->getKey()])->save();

            $this->audit->record('p0_item', $item->getKey(), $item->code, AuditLog::ACTION_CREATED, null, $this->state($item), $account, null, $team);

            return $item;
        }));
    }

    /**
     * P0 tidak tuntas → temuan lapangan. Atomik: temuan, bukti parsial, tautan P0, dan status WO P0
     * (SELESAI_DITERUSKAN) tercatat bersama atau tidak sama sekali.
     *
     * @param  array{reason: string, notes?: ?string, latitude?: mixed, longitude?: mixed, occurred_at?: ?string, client_request_id?: ?string}  $data
     * @param  array{before?: array<int, UploadedFile>, after?: array<int, UploadedFile>}  $photos
     */
    public function convertToFinding(P0Item $item, User $account, array $data, array $photos): FieldFinding
    {
        $this->assertEnabled();
        $team = $this->poskoTeam($account);
        if ($item->work_order_id === null || ! FieldWorkScope::forTeam($team)->whereKey($item->work_order_id)->exists()) {
            throw new FieldP0AccessDenied('P0 ini berada di luar cakupan tim; hanya tim POSKO pemilik WO P0 yang dapat mengonversinya.');
        }

        return IdempotentSubmission::run(
            FieldFinding::class,
            $data['client_request_id'] ?? null,
            ['p0_item_id', $item->getKey(), 'P0 lain'],
            [
                'reason' => IdempotentSubmission::text($data['reason'] ?? null),
                'notes' => IdempotentSubmission::text($data['notes'] ?? null),
                'photos' => fn (FieldFinding $finding) => IdempotentSubmission::sameList($finding->media->where('photo_type', WorkOrderMedia::PHOTO_BEFORE)->pluck('sha256')->all(), IdempotentSubmission::hashes($photos['before'] ?? []))
                    && IdempotentSubmission::sameList($finding->media->where('photo_type', WorkOrderMedia::PHOTO_AFTER)->pluck('sha256')->all(), IdempotentSubmission::hashes($photos['after'] ?? [])),
            ],
            fn () => $this->convertNow($item, $account, $team, $data, $photos),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{before?: array<int, UploadedFile>, after?: array<int, UploadedFile>}  $photos
     */
    private function convertNow(P0Item $item, User $account, FieldTeam $team, array $data, array $photos): FieldFinding
    {
        $reason = $this->text($data['reason'] ?? null, 'reason');
        $before = array_values(array_filter($photos['before'] ?? [], fn ($f) => $f instanceof UploadedFile));
        $after = array_values(array_filter($photos['after'] ?? [], fn ($f) => $f instanceof UploadedFile));
        if (count($before) > self::MAX_PHOTOS || count($after) > self::MAX_PHOTOS) {
            throw ValidationException::withMessages(['photos' => 'Maksimal '.self::MAX_PHOTOS.' foto per jenis.']);
        }
        $occurredAt = filled($data['occurred_at'] ?? null) ? CarbonImmutable::parse((string) $data['occurred_at'], ShiftService::TIMEZONE) : CarbonImmutable::now();
        if ($occurredAt->gt(CarbonImmutable::now()->addMinutes(self::FUTURE_TOLERANCE_MINUTES))) {
            throw ValidationException::withMessages(['occurred_at' => 'Waktu kejadian tidak boleh di masa depan.']);
        }
        $this->assertConvertible($item);

        $stored = [];
        try {
            $directory = 'work-orders/'.$item->work_order_id;
            foreach (['BEFORE' => $before, 'AFTER' => $after] as $kind => $files) {
                foreach ($files as $file) {
                    $stored[] = ['photo_type' => $kind] + $this->media->store($file, $directory);
                }
            }

            return DB::transaction(function () use ($item, $account, $team, $data, $reason, $occurredAt, $stored): FieldFinding {
                $item = P0Item::query()->whereKey($item->getKey())->lockForUpdate()->firstOrFail();
                $workOrder = WorkOrder::query()->whereKey($item->work_order_id)->lockForUpdate()->firstOrFail();
                $this->assertConvertible($item, $workOrder);
                $target = $workOrder->locationTarget;

                $finding = FieldFinding::create([
                    'code' => 'TMN-'.$item->code,
                    'kind' => FieldFinding::KIND_P0_TIDAK_TUNTAS,
                    'p0_item_id' => $item->getKey(),
                    'source_work_order_id' => $workOrder->getKey(),
                    'origin_work_order_id' => $item->source_work_order_id,
                    'pasila_session_id' => $item->pasila_session_id,
                    'posko_id' => $item->posko_id,
                    'field_team_id' => $team->getKey(),
                    'penyulang_id' => $item->penyulang_id,
                    'section_name' => $item->section_name,
                    // Tanggal/shift asal = jadwal WO P0 (bukan saat konversi dikirim).
                    'operational_date' => $workOrder->work_date?->toDateString() ?? $item->operational_date?->toDateString(),
                    'shift_code' => $workOrder->shift_code ?? $item->shift_code,
                    'occurred_at' => $occurredAt->utc(),
                    'reason' => $reason,
                    'notes' => IdempotentSubmission::text($data['notes'] ?? null),
                    'latitude' => $data['latitude'] ?? $target?->latitude ?? $item->latitude,
                    'longitude' => $data['longitude'] ?? $target?->longitude ?? $item->longitude,
                    'asset_label' => $item->asset_label ?? $target?->label,
                    'target_snapshot' => $target?->only(['target_type', 'source_ref', 'target_key', 'label', 'asset_type', 'penyulang_source', 'section_source', 'latitude', 'longitude', 'snapshot']),
                    'validation_status' => FieldFinding::VALIDATION_MENUNGGU,
                    'client_request_id' => $data['client_request_id'] ?? null,
                    'created_by_user_id' => $account->getKey(),
                ]);

                foreach ($stored as $file) {
                    WorkOrderMedia::create($file + [
                        'work_order_id' => $workOrder->getKey(),
                        'work_order_report_id' => null,
                        'field_finding_id' => $finding->getKey(),
                        'capture_source' => WorkOrderMedia::SOURCE_CAMERA,
                        'captured_at' => $occurredAt->utc(),
                        'latitude' => $data['latitude'] ?? null,
                        'longitude' => $data['longitude'] ?? null,
                        'uploaded_at' => now(),
                    ]);
                }

                // Bukan penyelesaian fisik: completed_at tidak diisi; laporan dan foto lama tetap ada.
                $this->lifecycle->transition($workOrder, WorkOrderStatus::SelesaiDiteruskan, $account, WorkOrderStatusLog::ACTION_P0_CONVERTED_TO_FINDING, $reason, [], [
                    'p0_item_id' => $item->getKey(),
                    'field_finding_id' => $finding->getKey(),
                    'field_finding_code' => $finding->code,
                    'partial_photo_count' => count($stored),
                    'physical_completion' => false,
                    'actor_field_team_id' => $team->getKey(),
                ]);

                $this->audit->record('field_finding', $finding->getKey(), $finding->code, AuditLog::ACTION_CREATED, null, [
                    'p0_item_id' => $item->getKey(),
                    'source_work_order_id' => $workOrder->getKey(),
                    'validation_status' => $finding->validation_status,
                    'photo_count' => count($stored),
                ], $account, $reason, $team);

                return $finding;
            });
        } catch (Throwable $e) {
            $this->media->discard($stored);
            throw $e;
        }
    }

    /**
     * Validasi TL Teknik: menerbitkan satu tindak lanjut ke POSKO (P0 baru), ROW, atau HARSUS.
     *
     * @param  array{team_type: string, work_type?: ?string, field_team_id?: ?string, work_date: string, due_date?: ?string, shift_code?: ?string, notes?: ?string}  $input
     */
    public function approveFinding(FieldFinding $finding, User $admin, array $input, ?string $note = null): FieldFinding
    {
        $teamType = $input['team_type'] ?? null;
        if (! in_array($teamType, FieldFinding::FOLLOW_UP_TEAMS, true)) {
            throw ValidationException::withMessages(['team_type' => 'Pilih tim tindak lanjut: POSKO, ROW, atau HARSUS.']);
        }

        return $this->withRetry(fn () => DB::transaction(function () use ($finding, $admin, $input, $note, $teamType): FieldFinding {
            $finding = $this->pendingFinding($finding);
            $penyulang = Penyulang::query()->find($finding->penyulang_id)
                ?? throw ValidationException::withMessages(['finding' => 'Temuan tidak memiliki penyulang; tindak lanjut tidak dapat dibuat.']);
            $target = [
                'target_type' => WorkOrderLocationTarget::TYPE_TEMUAN_LAPANGAN,
                'source_ref' => (string) $finding->getKey(),
                'target_key' => 'FF:'.$finding->getKey(),
                'label' => $finding->asset_label ?: 'Temuan lapangan '.$finding->code,
                'asset_type' => null,
                'penyulang_source' => $penyulang->kode_penyulang,
                'section_source' => $finding->section_name,
                'latitude' => $finding->latitude,
                'longitude' => $finding->longitude,
                'snapshot' => ['field_finding_id' => $finding->getKey(), 'field_finding_code' => $finding->code, 'p0_item_id' => $finding->p0_item_id],
            ];

            if ($teamType === WorkOrder::TEAM_POSKO) {
                $workOrder = $this->followUpP0($finding, $admin, (string) $input['work_date'], (string) ($input['shift_code'] ?? ''), $penyulang, $target, $input['notes'] ?? null);
            } else {
                // ROW/HARSUS: jenis target WORK_ORDER yang sudah ada (tidak memperluas target HARSUS),
                // titik = koordinat temuan, kunci per temuan.
                $target = ['target_type' => WorkOrderLocationTarget::TYPE_WORK_ORDER, 'source_ref' => (string) $finding->source_work_order_id] + $target;
                $workOrder = $this->creator->create($admin, [
                    'team_type' => $teamType,
                    'work_type' => (string) ($input['work_type'] ?? ''),
                    'penyulang_id' => $penyulang->getKey(),
                    'posko_id' => $finding->posko_id,
                    'field_team_id' => $input['field_team_id'] ?? null,
                    'section_name' => $finding->section_name,
                    'work_date' => $input['work_date'],
                    'due_date' => $input['due_date'] ?? $input['work_date'],
                    'notes' => filled($input['notes'] ?? null) ? $input['notes'] : $finding->reason,
                ], $penyulang, $target, WorkOrder::SOURCE_FIELD_FINDING, $finding->sourceWorkOrder, [
                    'field_finding_id' => $finding->getKey(),
                    'field_finding_code' => $finding->code,
                    'p0_item_id' => $finding->p0_item_id,
                ]);
            }

            $before = ['validation_status' => $finding->validation_status];
            $finding->forceFill([
                'validation_status' => FieldFinding::VALIDATION_DISETUJUI,
                'validated_by_user_id' => $admin->getKey(),
                'validated_at' => now(),
                'validation_note' => filled($note) ? trim((string) $note) : null,
                'follow_up_team_type' => $teamType,
                'follow_up_work_order_id' => $workOrder->getKey(),
            ])->save();

            if ($finding->sourceWorkOrder !== null) {
                $this->lifecycle->log($finding->sourceWorkOrder, WorkOrderStatusLog::ACTION_UPDATED, null, null, $admin, $finding->validation_note, [
                    'field_finding_id' => $finding->getKey(),
                    'follow_up_team_type' => $teamType,
                    'follow_up_work_order_id' => $workOrder->getKey(),
                    'follow_up_work_order_code' => $workOrder->code,
                ]);
            }
            $this->audit->record('field_finding', $finding->getKey(), $finding->code.' → '.$workOrder->code, AuditLog::ACTION_APPROVED, $before, [
                'validation_status' => FieldFinding::VALIDATION_DISETUJUI,
                'follow_up_team_type' => $teamType,
                'follow_up_work_order_id' => $workOrder->getKey(),
            ], $admin, $finding->validation_note);

            return $finding;
        }));
    }

    public function rejectFinding(FieldFinding $finding, User $admin, string $note): FieldFinding
    {
        $note = trim($note);
        if (mb_strlen($note) < 5) {
            throw ValidationException::withMessages(['review_note' => 'Alasan keputusan wajib diisi (minimal 5 karakter).']);
        }

        return DB::transaction(function () use ($finding, $admin, $note): FieldFinding {
            $finding = $this->pendingFinding($finding);
            $finding->forceFill([
                'validation_status' => FieldFinding::VALIDATION_DITOLAK,
                'validated_by_user_id' => $admin->getKey(),
                'validated_at' => now(),
                'validation_note' => $note,
            ])->save();
            $this->audit->record('field_finding', $finding->getKey(), $finding->code, AuditLog::ACTION_REJECTED,
                ['validation_status' => FieldFinding::VALIDATION_MENUNGGU], ['validation_status' => FieldFinding::VALIDATION_DITOLAK], $admin, $note);

            return $finding;
        });
    }

    /**
     * @param  array<string, mixed>  $target
     */
    private function followUpP0(FieldFinding $finding, User $admin, string $workDate, string $shiftCode, Penyulang $penyulang, array $target, ?string $notes): WorkOrder
    {
        // Jadwal tindak lanjut ditentukan TL Teknik dan harus pada shift yang belum berakhir.
        $this->schedule->forShift($workDate, $shiftCode, null);
        [$code, $sequence] = $this->nextCode($finding->posko_id, $finding->posko?->kode_posko, $workDate, $shiftCode, null);

        $item = P0Item::create([
            'code' => $code,
            'pasila_session_id' => null,
            'sequence' => $sequence,
            'posko_id' => $finding->posko_id,
            'penyulang_id' => $penyulang->getKey(),
            'section_key' => ApkukSectionService::normalize($finding->section_name),
            'section_name' => $finding->section_name ?? '-',
            'origin' => P0Item::ORIGIN_ADMIN,
            'source_type' => P0Item::SOURCE_FIELD_FINDING,
            'source_snapshot' => ['field_finding_id' => $finding->getKey(), 'field_finding_code' => $finding->code, 'reason' => $finding->reason],
            'description' => filled($notes) ? trim((string) $notes) : $finding->reason,
            'approval_status' => P0Item::APPROVAL_TIDAK_PERLU,
            'replacement_status' => P0Item::REPLACEMENT_TIDAK_PERLU,
            'workflow_version' => P0Item::WORKFLOW_FIELD_V1,
            'field_finding_id' => $finding->getKey(),
            'operational_date' => $workDate,
            'shift_code' => $shiftCode,
            'latitude' => $finding->latitude,
            'longitude' => $finding->longitude,
            'asset_label' => $finding->asset_label,
            'created_by_user_id' => $admin->getKey(),
        ]);
        $workOrder = $this->p0WorkOrder($item, $admin, WorkOrder::SOURCE_FIELD_FINDING, $workDate, $shiftCode, null, $target, [
            'p0_origin' => P0Item::ORIGIN_ADMIN,
            'field_finding_id' => $finding->getKey(),
            'counts_toward_routine' => false,
        ], strict: true);
        $item->forceFill(['work_order_id' => $workOrder->getKey()])->save();
        $this->audit->record('p0_item', $item->getKey(), $item->code, AuditLog::ACTION_CREATED, null, $this->state($item), $admin, 'Tindak lanjut '.$finding->code);

        return $workOrder;
    }

    /**
     * WO P0 untuk P0 lapangan / tindak lanjut. P0 berada di luar kuota APKUK: tidak memanggil kuota,
     * ledger, atau generator. Titik yang sama tidak boleh punya dua WO P0 aktif (active_target_key).
     *
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $payload
     */
    private function p0WorkOrder(P0Item $item, User $actor, string $source, string $workDate, string $shiftCode, ?FieldTeam $team, array $target, array $payload, bool $strict = false): WorkOrder
    {
        // P0 lapangan dapat tiba terlambat (offline) untuk shift yang sudah berakhir; jadwal tetap
        // shift kejadian agar histori benar. Tindak lanjut Admin (strict) harus pada shift berjalan/mendatang.
        $window = $strict ? $this->schedule->forShift($workDate, $shiftCode, null) : $this->shifts->window($workDate, $shiftCode);
        $activeKey = implode('|', [WorkOrder::TEAM_POSKO, WorkOrder::TYPE_P0, $target['target_key']]);
        if ($existing = WorkOrderLocationTarget::query()->where('active_target_key', $activeKey)->with('workOrder:id,code')->first()) {
            throw ValidationException::withMessages(['source' => "Titik ini sudah memiliki WO P0 aktif ({$existing->workOrder?->code})."]);
        }

        $workOrder = WorkOrder::create([
            'code' => $this->codes->next(WorkOrderCodeGenerator::KIND_P0, CarbonImmutable::now()),
            'team_type' => WorkOrder::TEAM_POSKO,
            'work_type' => WorkOrder::TYPE_P0,
            'source' => $source,
            'status' => WorkOrderStatus::Ditugaskan,
            'posko_id' => $item->posko_id,
            'field_team_id' => $team?->getKey(),
            'penyulang_id' => $item->penyulang_id,
            'section_name' => $item->section_name,
            'work_date' => $workDate,
            'shift_code' => $shiftCode,
            'scheduled_start_at' => ($window['scheduled_start_at'] ?? $window['start'])->utc(),
            'due_at' => ($window['due_at'] ?? $window['end'])->utc(),
            'parent_work_order_id' => $item->source_work_order_id,
            'notes' => $item->description,
            'created_by_user_id' => $actor->getKey(),
        ]);
        WorkOrderLocationTarget::create($target + ['work_order_id' => $workOrder->getKey(), 'active_target_key' => $activeKey]);
        $this->lifecycle->log($workOrder, WorkOrderStatusLog::ACTION_CREATED, null, WorkOrderStatus::Ditugaskan, $actor, null, $payload + [
            'p0_item_id' => $item->getKey(),
            'p0_code' => $item->code,
            'source_type' => $item->source_type,
            'work_date' => $workDate,
            'shift_code' => $shiftCode,
        ]);

        return $workOrder;
    }

    /**
     * @return array{work_order: ?WorkOrder, session: ?PasilaSession, penyulang_id: string, penyulang_label: ?string, section_key: string, section_name: string, snapshot: array<string, mixed>}
     */
    private function workOrderSource(FieldTeam $team, string $id): array
    {
        $wo = preg_match('/^[0-9a-f-]{36}$/i', $id) ? FieldWorkScope::forTeam($team)->whereKey($id)->with(['apkukTarget', 'penyulang'])->first() : null;
        if ($wo === null) {
            throw ValidationException::withMessages(['source_id' => 'WO sumber tidak ditemukan pada cakupan tim ini.']);
        }
        if (! $wo->isApkuk()) {
            throw ValidationException::withMessages(['source_id' => 'P0 lapangan dari WO harian hanya dapat bersumber dari WO APKUK POSKO.']);
        }
        if ($wo->status === WorkOrderStatus::Dibatalkan) {
            throw ValidationException::withMessages(['source_id' => 'WO sumber sudah dibatalkan.']);
        }
        if ($wo->started_at === null) {
            throw ValidationException::withMessages(['source_id' => 'P0 dari WO harian hanya untuk WO yang sudah mulai dikerjakan.']);
        }
        $section = $wo->section_name ?? $wo->apkukTarget?->section_source;
        if (! filled($section) || $wo->penyulang_id === null) {
            throw ValidationException::withMessages(['source_id' => 'WO sumber belum memiliki Section/penyulang; P0 tidak dapat ditelusuri.']);
        }

        return [
            'work_order' => $wo,
            'session' => null,
            'penyulang_id' => $wo->penyulang_id,
            'penyulang_label' => $wo->penyulang?->kode_penyulang,
            'section_key' => ApkukSectionService::normalize($section),
            'section_name' => $section,
            'snapshot' => [
                'source_work_order_id' => $wo->getKey(),
                'source_work_order_code' => $wo->code,
                'source_work_order_status' => $wo->status->value,
                'source_no_tiang' => $wo->apkukTarget?->no_tiang,
            ],
        ];
    }

    /**
     * @return array{work_order: ?WorkOrder, session: ?PasilaSession, penyulang_id: string, penyulang_label: ?string, section_key: string, section_name: string, snapshot: array<string, mixed>}
     */
    private function sessionSource(FieldTeam $team, string $id, CarbonImmutable $occurredAt, ?string $requestedSection): array
    {
        $session = preg_match('/^[0-9a-f-]{36}$/i', $id) ? PasilaSession::query()->with('shiftInstance')->whereKey($id)->first() : null;
        if ($session === null || $session->posko_id !== $team->posko_id) {
            throw ValidationException::withMessages(['source_id' => 'Sesi PASILA tidak ditemukan pada Posko tim ini.']);
        }
        $shift = $session->shiftInstance;
        if ($occurredAt->lt($shift->starts_at) || $occurredAt->gte($shift->ends_at)) {
            $fmt = fn ($t) => CarbonImmutable::instance($t)->setTimezone(ShiftService::TIMEZONE)->format('d/m/Y H:i');
            throw ValidationException::withMessages(['occurred_at' => "Waktu kejadian harus di dalam Shift {$shift->shift_code} sesi ini ({$fmt($shift->starts_at)}–{$fmt($shift->ends_at)} WIB)."]);
        }

        $value = filled($requestedSection) ? trim((string) $requestedSection) : $session->section_name;
        $entry = $value === null ? null : SectionPoskoMap::load()->entry($value);
        if ($entry === null || $entry['posko'] === null || $entry['penyulang_model'] === null || $entry['posko']->getKey() !== $session->posko_id) {
            throw ValidationException::withMessages(['section' => 'Section P0 harus Section terverifikasi milik Posko sesi PASILA ini.']);
        }

        return [
            'work_order' => null,
            'session' => $session,
            'penyulang_id' => $entry['penyulang_model']->getKey(),
            'penyulang_label' => $entry['penyulang'],
            'section_key' => $entry['key'],
            'section_name' => $entry['section'],
            'snapshot' => [
                'pasila_session_id' => $session->getKey(),
                'session_code' => $session->code,
                'received_after_closure' => $session->isClosed(),
            ],
        ];
    }

    /**
     * Kode P0 lapangan per Posko/hari operasional/shift; nomor urut sesi untuk P0 dari PASILA.
     *
     * @return array{0: string, 1: int}
     */
    private function nextCode(string $poskoId, ?string $poskoCode, string $date, string $shift, ?PasilaSession $session): array
    {
        $count = P0Item::query()->where('posko_id', $poskoId)->whereDate('operational_date', $date)->where('shift_code', $shift)->count() + 1;
        $slug = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) $poskoCode) ?: substr($poskoId, 0, 8));
        $code = 'P0L-'.str_replace('-', '', $date).$shift.'-'.$slug.'-'.str_pad((string) $count, 2, '0', STR_PAD_LEFT);
        $sequence = $session !== null
            ? (int) P0Item::query()->where('pasila_session_id', $session->getKey())->max('sequence') + 1
            : $count;

        return [$code, $sequence];
    }

    private function assertConvertible(P0Item $item, ?WorkOrder $workOrder = null): void
    {
        $workOrder ??= $item->workOrder()->first();
        if ($workOrder === null) {
            throw new WorkflowConflictException("P0 {$item->code} belum memiliki WO; tidak dapat dikonversi.");
        }
        if (FieldFinding::query()->where('p0_item_id', $item->getKey())->exists()) {
            throw new WorkflowConflictException("P0 {$item->code} sudah menjadi temuan lapangan; tidak ada temuan ganda.");
        }
        if (! in_array($workOrder->status, self::OPEN, true)) {
            throw new WorkflowConflictException("WO P0 berstatus {$workOrder->status->label()}; hanya P0 yang belum selesai dapat menjadi temuan.");
        }
    }

    private function pendingFinding(FieldFinding $finding): FieldFinding
    {
        $finding = FieldFinding::query()->lockForUpdate()->findOrFail($finding->getKey());
        if ($finding->validation_status !== FieldFinding::VALIDATION_MENUNGGU) {
            throw new WorkflowConflictException('Temuan ini sudah divalidasi sebelumnya; tidak ada tindak lanjut ganda.');
        }

        return $finding;
    }

    private function poskoTeam(User $account): FieldTeam
    {
        $team = $account->fieldTeam;
        if ($team === null || $team->role !== WorkOrder::TEAM_POSKO || $team->posko_id === null) {
            throw new FieldP0AccessDenied('Hanya akun tim POSKO yang dapat membuat atau mengonversi P0 lapangan.');
        }

        return $team;
    }

    /** Flag rollout + skema; dipanggil controller sebelum validasi agar galatnya jelas (403 FIELD_P0_DISABLED). */
    public function assertEnabled(): void
    {
        if (! FieldWorkflowSchema::fieldP0Enabled()) {
            throw new FieldP0AccessDenied('P0 lapangan belum diaktifkan di server (FIELD_P0_DISABLED).', 'FIELD_P0_DISABLED');
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withRetry(callable $callback): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $callback();
            } catch (UniqueConstraintViolationException $e) {
                $message = $e->getMessage();
                if (str_contains($message, 'client_request_id') || str_contains($message, 'p0_item_id') || str_contains($message, 'follow_up_work_order_id')) {
                    throw $e;
                }
                if (str_contains($message, 'active_target_key') || $attempt >= self::CODE_ATTEMPTS) {
                    throw ValidationException::withMessages(['source' => 'P0 untuk titik ini baru saja dibuat proses lain; tidak ada P0 ganda.']);
                }
            }
        }
    }

    private function text(mixed $value, string $field): string
    {
        $text = trim((string) $value);
        if (mb_strlen($text) < self::MIN_TEXT) {
            throw ValidationException::withMessages([$field => 'Wajib diisi minimal '.self::MIN_TEXT.' karakter.']);
        }

        return $text;
    }

    /**
     * @return array<string, mixed>
     */
    private function state(P0Item $item): array
    {
        return $item->only(['workflow_version', 'origin', 'source_type', 'pasila_session_id', 'source_work_order_id', 'field_finding_id', 'section_name', 'approval_status', 'work_order_id', 'operational_date', 'shift_code']);
    }
}
