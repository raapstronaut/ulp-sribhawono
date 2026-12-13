<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Enums\WorkOrderStatus;
use App\Http\Controllers\Controller;
use App\Models\ApkukShiftAllocation;
use App\Models\PasilaSession;
use App\Models\WorkOrder;
use App\Models\WorkOrderReschedule;
use App\Services\Inspection\InspectionFullGeneratorPilot;
use App\Services\ShiftService;
use App\Services\Work\FieldWorkScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Read-only POSKO dashboard; never opens a shift or generates work. */
class DashboardController extends Controller
{
    public function show(Request $request, ShiftService $shifts): JsonResponse
    {
        $account = $request->user();
        $team = $account->fieldTeam;
        abort_unless($team !== null && $team->role === WorkOrder::TEAM_POSKO && $team->posko_id !== null,
            403, 'Hanya akun tim POSKO yang dapat melihat dashboard POSKO.');

        $now = now();
        $current = $shifts->instanceAt($now);
        $date = $current['operational_date'];
        $shift = $current['code'];
        $atShift = fn ($q) => $q->whereDate('operational_date', $date)->where('shift_code', $shift);

        // Execution follows the current schedule and exactly the existing field authorization scope.
        $scheduled = FieldWorkScope::query($account)->whereDate('work_date', $date)->where('shift_code', $shift)
            ->with(['reschedules' => fn ($q) => $q->whereIn('status', WorkOrderReschedule::effectiveStatuses())])
            ->get(['id', 'work_type', 'source', 'status', 'work_date', 'shift_code']);
        $apkuk = $scheduled->where('work_type', WorkOrder::TYPE_PEMASANGAN_APKUK);
        $p0 = $scheduled->where('work_type', WorkOrder::TYPE_P0);
        $activeSchedule = $apkuk->reject(fn (WorkOrder $wo) => $wo->status === WorkOrderStatus::Dibatalkan);
        $carry = $activeSchedule->filter(fn (WorkOrder $wo) => $wo->reschedules->contains(
            fn (WorkOrderReschedule $r) => $r->proposed_work_date?->toDateString() === $date
                && ($r->proposed_shift_code ?? $shift) === $shift
                && ($r->from_work_date?->toDateString() !== $date || $r->from_shift_code !== $shift)
        ));
        $nonCarry = $activeSchedule->diff($carry);

        // Quota is a POSKO-level aggregate, not a per-team execution count. Match the pilot's
        // original-shift query (including cancelled WOs). Never use the current work_date here.
        $created = WorkOrder::query()->apkuk()->where('posko_id', $team->posko_id)
            ->where('source', WorkOrder::SOURCE_SYSTEM)->whereHas('generationRun.shiftInstance', $atShift)->count();
        $allocation = ApkukShiftAllocation::query()->where('posko_id', $team->posko_id)
            ->whereHas('shiftInstance', $atShift)->with('generationRun')->first();
        $recorded = $allocation !== null && $allocation->generationRun?->strategy === InspectionFullGeneratorPilot::STRATEGY;
        $allocationStatus = $allocation === null ? 'NOT_RECORDED' : ($recorded ? 'RECORDED' : 'LEGACY');

        $session = PasilaSession::query()->where('posko_id', $team->posko_id)
            ->whereHas('shiftInstance', $atShift)->with('nilReport')->withCount('findings')->first();

        return response()->json([
            'data' => [
                'current_shift' => $shifts->describe($shift) + ['operational_date' => $date],
                'apkuk' => [
                    'quota' => [
                        'target' => InspectionFullGeneratorPilot::TARGET,
                        'system_created_original_shift' => $created,
                        'allocation_status' => $allocationStatus,
                        // No allocation is not proof of a candidate shortage. Legacy uses another quota.
                        'shortfall' => $recorded ? (int) $allocation->shortfall_count : null,
                    ],
                    'execution' => $this->counts($apkuk) + [
                        'carry_over' => $carry->count(),
                        'system_scheduled' => $nonCarry->where('source', WorkOrder::SOURCE_SYSTEM)->count(),
                        'manual_scheduled' => $nonCarry->where('source', WorkOrder::SOURCE_ADMIN_MANUAL)->count(),
                        'other_scheduled' => $nonCarry->whereNotIn('source', [WorkOrder::SOURCE_SYSTEM, WorkOrder::SOURCE_ADMIN_MANUAL])->count(),
                    ],
                ],
                'pasila' => [
                    'session_id' => $session?->getKey(),
                    'status' => $session?->status,
                    'section_status' => $session?->section_status,
                    'patrol_status' => $session?->patrolStatus(),
                    'finding_count' => $session === null ? null : (int) $session->findings_count,
                ],
                'p0' => ['target' => null] + $this->counts($p0),
            ],
            'meta' => ['server_time' => $now->toIso8601String()],
        ]);
    }

    /** @param Collection<int, WorkOrder> $orders */
    private function counts(Collection $orders): array
    {
        $statuses = $orders->countBy(fn (WorkOrder $wo) => $wo->status->value);
        $cancelled = $statuses->get(WorkOrderStatus::Dibatalkan->value, 0);
        $completed = $statuses->get(WorkOrderStatus::Selesai->value, 0);
        $forwarded = $statuses->get(WorkOrderStatus::SelesaiDiteruskan->value, 0);
        $total = $orders->count() - $cancelled;

        return [
            'scheduled' => $total,
            'completed' => $completed,
            'forwarded' => $forwarded,
            'cancelled' => $cancelled,
            'remaining' => $total - $completed - $forwarded,
            'by_status' => collect(WorkOrderStatus::cases())->mapWithKeys(fn (WorkOrderStatus $status) => [
                $status->value => $statuses->get($status->value, 0),
            ])->all(),
        ];
    }
}
