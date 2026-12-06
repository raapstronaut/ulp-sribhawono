<?php

namespace Tests\Unit;

use App\Models\WorkOrder;
use App\Services\Ml\Priority\WorkOrderSnapshotAdapter;
use App\Services\Pasila\PasilaReadinessAdapter;
use App\Services\ShiftService;
use Carbon\Carbon;
use Tests\TestCase;

class PasilaReadinessAdapterTest extends TestCase
{
    public function test_it_maps_only_a_verified_shift_window_and_keeps_unavailable_route_inputs_empty(): void
    {
        $workOrder = new WorkOrder([
            'code' => 'APKUK-READY-001',
            'team_type' => WorkOrder::TEAM_POSKO,
            'work_type' => WorkOrder::TYPE_PEMASANGAN_APKUK,
            'status' => 'SELESAI',
            'source' => 'APKUK',
            'work_date' => '2026-12-06',
            'shift_code' => 'B',
            'completed_at' => Carbon::parse('2026-12-06 18:00:00', ShiftService::TIMEZONE),
            'posko_id' => 'posko-1',
        ]);
        $workOrder->setAttribute('id', 'wo-1');

        $input = (new PasilaReadinessAdapter(new WorkOrderSnapshotAdapter, new ShiftService))
            ->toPlanningInput($workOrder);

        $this->assertSame('B', $input['shift']['code']);
        $this->assertSame('2026-12-06', $input['shift']['operational_date']);
        $this->assertNotEmpty($input['shift']['starts_at']);
        $this->assertSame([], $input['candidate_stops']);
        $this->assertSame([], $input['destination']);
        $this->assertSame([], $input['road_network']);
        $this->assertTrue($input['readiness']['read_only']);
    }

    public function test_invalid_shift_is_not_guessed(): void
    {
        $workOrder = new WorkOrder([
            'code' => 'APKUK-READY-002',
            'team_type' => WorkOrder::TEAM_POSKO,
            'work_type' => WorkOrder::TYPE_PEMASANGAN_APKUK,
            'status' => 'SELESAI',
            'source' => 'APKUK',
            'work_date' => '2026-12-06',
            'shift_code' => 'X',
        ]);

        $input = (new PasilaReadinessAdapter(new WorkOrderSnapshotAdapter, new ShiftService))
            ->toPlanningInput($workOrder);

        $this->assertSame([], $input['shift']);
    }
}
