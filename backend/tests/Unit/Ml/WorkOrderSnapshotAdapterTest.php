<?php

namespace Tests\Unit\Ml;

use App\Enums\WorkOrderStatus;
use App\Models\FieldTeam;
use App\Models\InspectionFinding;
use App\Models\P0Item;
use App\Models\Posko;
use App\Models\WorkOrder;
use App\Models\WorkOrderApkukTarget;
use App\Models\WorkOrderLocationTarget;
use App\Models\WorkOrderReport;
use App\Services\Ml\Priority\WorkOrderEligibilityEngine;
use App\Services\Ml\Priority\WorkOrderSnapshotAdapter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\TestCase;

class WorkOrderSnapshotAdapterTest extends TestCase
{
    public function test_forwarded_p0_is_mapped_as_official_terminal_wo_without_physical_completion(): void
    {
        $workOrder = $this->workOrder([
            'id' => 'p0-1',
            'code' => 'P0-001',
            'team_type' => WorkOrder::TEAM_POSKO,
            'work_type' => WorkOrder::TYPE_P0,
            'status' => WorkOrderStatus::SelesaiDiteruskan,
        ]);
        $workOrder->setRelation('p0Item', $this->model(P0Item::class, [
            'id' => 'p0-item-1',
            'approval_status' => P0Item::APPROVAL_DISETUJUI,
        ]));

        $snapshot = (new WorkOrderSnapshotAdapter)->toSnapshot($workOrder);
        $result = (new WorkOrderEligibilityEngine)->evaluate([$snapshot]);

        $this->assertSame('WO', $snapshot['record_type']);
        $this->assertSame('SELESAI_DITERUSKAN', $snapshot['status']);
        $this->assertFalse($snapshot['physical_completion_proven']);
        $this->assertContains(WorkOrderEligibilityEngine::REASON_WO_TERMINAL, $result['items'][0]['reason_codes']);
        $this->assertFalse($result['items'][0]['explanation']['physical_completion_proven']);
    }

    public function test_pending_inspection_finding_is_preserved_as_unapproved_source_evidence(): void
    {
        $workOrder = $this->workOrder([
            'id' => 'apkuk-1',
            'code' => 'APKUK-001',
            'team_type' => WorkOrder::TEAM_POSKO,
            'work_type' => WorkOrder::TYPE_PEMASANGAN_APKUK,
            'status' => WorkOrderStatus::Ditugaskan,
        ]);
        $finding = $this->model(InspectionFinding::class, [
            'id' => 'finding-1',
            'validation_status' => InspectionFinding::VALIDATION_MENUNGGU,
        ]);
        $target = $this->model(WorkOrderApkukTarget::class, [
            'id' => 'target-1',
            'target_key' => 'REOG|F.REOG.000001',
            'active_target_key' => 'REOG|F.REOG.000001',
            'no_tiang' => 'F.REOG.000001',
            'remaining_quantity' => 2,
        ]);
        $target->setRelation('inspectionFinding', $finding);
        $workOrder->setRelation('apkukTarget', $target);

        $snapshot = (new WorkOrderSnapshotAdapter)->toSnapshot($workOrder);
        $result = (new WorkOrderEligibilityEngine)->evaluate([$snapshot]);

        $this->assertSame('MENUNGGU_VALIDASI', $snapshot['inspection_validation_status']);
        $this->assertFalse($snapshot['source_approved']);
        $this->assertFalse($result['items'][0]['eligible']);
        $this->assertContains(WorkOrderEligibilityEngine::REASON_SOURCE_NOT_APPROVED, $result['items'][0]['reason_codes']);
    }

    public function test_harsus_ownership_stays_unverified_without_canonical_territory_mapping(): void
    {
        $workOrder = $this->workOrder([
            'id' => 'harsus-1',
            'code' => 'HARSUS-001',
            'team_type' => WorkOrder::TEAM_HARSUS,
            'work_type' => WorkOrder::TYPE_PEKERJAAN_KHUSUS,
            'status' => WorkOrderStatus::Ditugaskan,
        ]);
        $workOrder->setRelation('fieldTeam', $this->model(FieldTeam::class, [
            'id' => 'team-1',
            'role' => WorkOrder::TEAM_HARSUS,
            'is_active' => true,
        ]));
        $workOrder->setRelation('locationTarget', $this->model(WorkOrderLocationTarget::class, [
            'id' => 'location-1',
            'target_key' => 'KEYPOINT:1',
            'label' => 'Keypoint 1',
        ]));

        $snapshot = (new WorkOrderSnapshotAdapter)->toSnapshot($workOrder);
        $result = (new WorkOrderEligibilityEngine)->evaluate([$snapshot]);

        $this->assertSame('UNVERIFIED', $snapshot['ownership_status']);
        $this->assertFalse($result['items'][0]['eligible']);
        $this->assertContains(WorkOrderEligibilityEngine::REASON_OWNERSHIP_UNVERIFIED, $result['items'][0]['reason_codes']);
    }

    private function workOrder(array $attributes): WorkOrder
    {
        $workOrder = $this->model(WorkOrder::class, array_merge([
            'id' => 'wo-1',
            'code' => 'WO-001',
            'team_type' => WorkOrder::TEAM_POSKO,
            'work_type' => WorkOrder::TYPE_PEMASANGAN_APKUK,
            'source' => WorkOrder::SOURCE_ADMIN_MANUAL,
            'status' => WorkOrderStatus::Ditugaskan,
            'posko_id' => 'posko-1',
            'field_team_id' => 'team-1',
            'work_date' => '2026-12-06',
            'shift_code' => 'A',
        ], $attributes));

        $posko = $this->model(Posko::class, [
            'id' => 'posko-1',
            'nama_posko' => 'POSKO 1',
            'is_active' => true,
        ]);
        $team = $this->model(FieldTeam::class, [
            'id' => 'team-1',
            'role' => WorkOrder::TEAM_POSKO,
            'posko_id' => 'posko-1',
            'is_active' => true,
        ]);
        $target = $this->model(WorkOrderApkukTarget::class, [
            'id' => 'target-1',
            'target_key' => 'REOG|F.REOG.000001',
            'active_target_key' => 'REOG|F.REOG.000001',
            'no_tiang' => 'F.REOG.000001',
            'remaining_quantity' => 1,
        ]);
        $report = $this->model(WorkOrderReport::class, [
            'id' => 'report-1',
            'report_type' => WorkOrderReport::TYPE_PEMASANGAN_SELESAI,
            'verification_status' => WorkOrderReport::VERIFICATION_TIDAK_PERLU,
            'latitude' => -5.123,
            'longitude' => 105.123,
            'created_at' => CarbonImmutable::now(),
        ]);

        $workOrder->setRelation('posko', $posko);
        $workOrder->setRelation('fieldTeam', $team);
        $workOrder->setRelation('apkukTarget', $target);
        $workOrder->setRelation('locationTarget', null);
        $workOrder->setRelation('p0Item', null);
        $workOrder->setRelation('reschedules', new Collection);
        $workOrder->setRelation('reports', new Collection([$report]));

        return $workOrder;
    }

    private function model(string $class, array $attributes): object
    {
        $model = new $class;
        $model->setRawAttributes($attributes);

        return $model;
    }
}
