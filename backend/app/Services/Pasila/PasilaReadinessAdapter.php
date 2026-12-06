<?php

namespace App\Services\Pasila;

use App\Models\WorkOrder;
use App\Services\Ml\Priority\WorkOrderSnapshotAdapter;
use App\Services\ShiftService;

/**
 * Read-only bridge from an already eager-loaded APKUK WO to the PASILA
 * planning contract. It supplies only evidence present in Laravel models.
 * Candidate stops, ULP coordinates and road-network data are intentionally
 * not inferred from findings, names, straight-line distance, or external APIs.
 */
final class PasilaReadinessAdapter
{
    public function __construct(
        private readonly WorkOrderSnapshotAdapter $snapshotAdapter,
        private readonly ShiftService $shifts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPlanningInput(WorkOrder $workOrder): array
    {
        $input = $this->snapshotAdapter->toPasilaInput($workOrder);
        $shiftCode = strtoupper(trim((string) $workOrder->shift_code));
        $workDate = $workOrder->work_date;

        if ($workDate !== null && in_array($shiftCode, $this->shifts->codes(), true)) {
            $window = $this->shifts->window($workDate, $shiftCode);
            $input['shift'] = [
                'code' => $shiftCode,
                'operational_date' => $workDate->format('Y-m-d'),
                'starts_at' => $window['start']->toIso8601String(),
                'ends_at' => $window['end']->toIso8601String(),
            ];
        }

        $input['readiness'] = [
            'candidate_stops_source' => 'NOT_WIRED',
            'destination_source' => 'NOT_WIRED',
            'road_network_source' => 'NOT_WIRED',
            'read_only' => true,
        ];

        return $input;
    }
}
