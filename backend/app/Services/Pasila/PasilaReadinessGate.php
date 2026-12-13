<?php

namespace App\Services\Pasila;

use App\Enums\WorkOrderStatus;
use App\Models\ApkukGenerationRun;
use App\Models\Posko;
use App\Models\ShiftInstance;
use App\Models\WorkOrder;
use App\Models\WorkOrderReschedule;
use App\Services\ShiftService;
use Carbon\CarbonInterface;

/**
 * Satu gate untuk opener, Admin monitor, dan kontrak mobile. Tidak membuat sesi dan tidak mengubah WO.
 */
final class PasilaReadinessGate
{
    public const READY = 'READY';

    public const WAITING_GENERATOR = 'WAITING_GENERATOR';

    public const GENERATOR_FAILED = 'GENERATOR_FAILED';

    public const GENERATOR_CUTOFF = 'GENERATOR_CUTOFF';

    public const WORK_INCOMPLETE = 'WORK_INCOMPLETE';

    public const INVALID_RESCHEDULE = 'INVALID_RESCHEDULE';

    public function __construct(private readonly ShiftService $shifts) {}

    /**
     * @return array{ready: bool, status: string, label: string, reason: string, code: string, generator: array<string,mixed>, blocking_work_orders: array<int,array<string,mixed>>, forwarded_count: int}
     */
    public function assess(ShiftInstance $shift, Posko $posko, ?CarbonInterface $now = null): array
    {
        $successfulRun = ApkukGenerationRun::query()
            ->where('shift_instance_id', $shift->getKey())
            ->where('mode', ApkukGenerationRun::MODE_GENERATE)
            ->whereIn('status', [ApkukGenerationRun::STATUS_COMPLETED, ApkukGenerationRun::STATUS_COMPLETED_EMPTY, ApkukGenerationRun::STATUS_ALREADY_DONE])
            ->whereHas('shiftInstance.allocations', fn ($query) => $query->where('posko_id', $posko->getKey()))
            ->latest('id')
            ->first();

        $latestRun = ApkukGenerationRun::query()
            ->where('shift_instance_id', $shift->getKey())
            ->where('mode', ApkukGenerationRun::MODE_GENERATE)
            ->latest('id')
            ->first();

        $generator = [
            'status' => $successfulRun ? 'COMPLETED' : ($latestRun?->status ?? 'NOT_RUN'),
            'run_id' => $successfulRun?->getKey(),
            'normal_at' => $this->shifts->generatorWindow($shift->operational_date, $shift->shift_code)['normal_at']->toIso8601String(),
            'cutoff_at' => $this->shifts->generatorWindow($shift->operational_date, $shift->shift_code)['cutoff_at']->toIso8601String(),
        ];

        if ($successfulRun === null) {
            return match ($latestRun?->status) {
                ApkukGenerationRun::STATUS_FAILED => $this->result(self::GENERATOR_FAILED, 'Generator mengalami kendala.', $generator, collect()),
                ApkukGenerationRun::STATUS_CUTOFF => $this->result(self::GENERATOR_CUTOFF, 'Batas catch-up generator sudah terlewati tanpa penerbitan yang berhasil.', $generator, collect()),
                ApkukGenerationRun::STATUS_NOT_YET => $this->result(self::WAITING_GENERATOR, 'Belum waktunya penerbitan WO otomatis.', $generator, collect()),
                default => $this->result(self::WAITING_GENERATOR, 'Menunggu penerbitan WO.', $generator, collect()),
            };
        }

        $workOrders = WorkOrder::query()->apkuk()
            ->where('posko_id', $posko->getKey())
            ->whereDate('work_date', $shift->operational_date)
            ->where('shift_code', $shift->shift_code)
            ->with(['reschedules' => fn ($query) => $query->whereIn('status', WorkOrderReschedule::effectiveStatuses())])
            ->orderBy('code')
            ->get();

        $invalidReschedules = $workOrders->filter(fn (WorkOrder $wo) => $wo->status === WorkOrderStatus::RescheduleDiajukan);
        if ($invalidReschedules->isNotEmpty()) {
            return $this->result(self::INVALID_RESCHEDULE, 'Pengajuan penundaan belum valid; Admin masih perlu meninjau pengajuan legacy.', $generator, $invalidReschedules);
        }

        $blocking = $workOrders->filter(function (WorkOrder $wo): bool {
            if ($wo->status->isTerminal()) {
                return false;
            }
            if ($wo->status === WorkOrderStatus::DijadwalkanUlang && $wo->reschedules->isNotEmpty()) {
                return false;
            }

            return true;
        });

        if ($blocking->isNotEmpty()) {
            return $this->result(self::WORK_INCOMPLETE, 'Masih ada pekerjaan yang harus ditangani.', $generator, $blocking, $workOrders->where('status', WorkOrderStatus::SelesaiDiteruskan)->count());
        }

        return $this->result(self::READY, 'PASILA tersedia.', $generator, collect(), $workOrders->where('status', WorkOrderStatus::SelesaiDiteruskan)->count());
    }

    /** @param iterable<int, WorkOrder> $blocking */
    private function result(string $status, string $reason, array $generator, iterable $blocking, int $forwarded = 0): array
    {
        $rows = collect($blocking)->map(fn (WorkOrder $wo) => [
            'id' => $wo->getKey(),
            'code' => $wo->code,
            'status' => $wo->status->value,
            'status_label' => $wo->status->label(),
        ])->values()->all();

        return [
            'ready' => $status === self::READY,
            'status' => $status,
            'label' => $status === self::READY ? 'PASILA tersedia' : 'PASILA belum tersedia',
            'reason' => $reason,
            'code' => $status,
            'generator' => $generator,
            'blocking_work_orders' => $rows,
            'forwarded_count' => $forwarded,
        ];
    }
}
