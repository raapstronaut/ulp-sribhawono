<?php

namespace App\Services\Ml\Priority;

use App\Models\InspectionFinding;
use App\Models\P0Item;
use App\Models\WorkOrder;
use App\Models\WorkOrderReport;
use App\Models\WorkOrderReschedule;
use Carbon\CarbonInterface;

/**
 * Maps already-loaded Laravel models to the ML-01B canonical snapshot.
 *
 * This class deliberately does not query. The dashboard service must eager-load
 * every relation used here; a missing relation is therefore treated as missing
 * evidence, not lazily fetched or guessed.
 */
final class WorkOrderSnapshotAdapter
{
    public function __construct(
        private readonly CanonicalOwnershipContract $ownershipContract = new CanonicalOwnershipContract,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toSnapshot(WorkOrder $workOrder): array
    {
        $status = $this->status($workOrder);
        $teamType = strtoupper(trim((string) $workOrder->team_type));
        $workType = strtoupper(trim((string) $workOrder->work_type));
        $apkukTarget = $this->loadedRelation($workOrder, 'apkukTarget');
        $inspectionFinding = $apkukTarget?->relationLoaded('inspectionFinding')
            ? $apkukTarget->getRelation('inspectionFinding')
            : null;
        $p0Item = $this->loadedRelation($workOrder, 'p0Item');
        $target = $this->target($workOrder);
        $team = $this->loadedRelation($workOrder, 'fieldTeam');
        $posko = $this->loadedRelation($workOrder, 'posko');
        $ownership = $this->ownershipStatus($workOrder);
        $sourceApproval = $this->sourceApproval($workOrder, $inspectionFinding, $p0Item);
        $completionReport = $this->latestLoadedReport($workOrder);

        return [
            'record_type' => 'WO',
            'is_work_order' => true,
            'id' => (string) $workOrder->getKey(),
            'code' => (string) $workOrder->code,
            'team_type' => $teamType,
            'work_type' => $workType,
            'status' => $status,
            'source' => (string) $workOrder->source,
            'source_provenance' => [
                'kind' => 'ISSUED_WORK_ORDER',
                'source' => (string) $workOrder->source,
                'finding_id' => $inspectionFinding?->getKey(),
                'p0_item_id' => $p0Item?->getKey(),
                'parent_work_order_id' => $workOrder->parent_work_order_id,
            ],
            'source_is_finding_or_proposal' => false,
            'source_approved' => $sourceApproval['approved'],
            'approval_required' => $sourceApproval['required'],
            'approval_granted' => $sourceApproval['granted'],
            'approval' => [
                'inspection_validation_status' => $inspectionFinding?->validation_status,
                'p0_approval_status' => $p0Item?->approval_status,
            ],
            'inspection_validation_status' => $inspectionFinding?->validation_status,
            'team_active' => $team?->is_active === true,
            'team_scope_valid' => $this->teamScopeValid($workOrder),
            'team' => [
                'id' => $team?->getKey(),
                'code' => $team?->code,
                'name' => $team?->name,
                'role' => $team?->role,
                'posko_id' => $team?->posko_id,
                'active' => $team?->is_active === true,
            ],
            'ownership_status' => $ownership,
            'ownership' => [
                'status' => $ownership,
                'posko_id' => $posko?->getKey(),
                'posko_active' => $posko?->is_active === true,
                'section_name' => $workOrder->section_name,
                'penyulang_id' => $workOrder->penyulang_id,
                // No repository-backed canonical territory table is available for
                // generic ROW/HARSUS assignment; do not infer it from text/distance.
                'canonical_mapping_verified' => $workOrder->team_type === WorkOrder::TEAM_POSKO && $ownership === 'VERIFIED',
                'team_scope_verified' => $workOrder->team_type === WorkOrder::TEAM_POSKO && $ownership === 'VERIFIED',
                'territory_id' => null,
            ],
            'ownership_ambiguous' => $ownership === 'MISMATCH',
            'posko_id' => $workOrder->posko_id,
            'field_team_id' => $workOrder->field_team_id,
            'posko_active' => $posko?->is_active === true,
            'section_name' => $workOrder->section_name,
            'penyulang_id' => $workOrder->penyulang_id,
            'target_required' => true,
            'target' => $target,
            'active_target_key' => $target['active_target_key'] ?? null,
            'remaining_quantity' => $apkukTarget?->remaining_quantity,
            'source_kurang_bh' => $apkukTarget?->source_kurang_bh,
            'source_report_date' => $this->dateValue($apkukTarget?->source_report_date),
            'no_tiang' => $apkukTarget?->no_tiang,
            'schedule_valid' => $workOrder->work_date !== null,
            'work_date' => $this->dateValue($workOrder->work_date),
            'shift_code' => $workOrder->shift_code,
            'scheduled_start_at' => $this->dateValue($workOrder->scheduled_start_at),
            'due_at' => $this->dateValue($workOrder->due_at),
            'due_required' => $workOrder->due_at !== null || in_array($teamType, [WorkOrder::TEAM_ROW, WorkOrder::TEAM_HARSUS], true),
            'overdue' => $workOrder->due_at !== null && $workOrder->due_at->isPast() && $status !== 'SELESAI',
            'reschedule_pending' => $this->hasPendingReschedule($workOrder),
            'physical_completion_proven' => $status === 'SELESAI',
            'completion_report' => $this->reportSnapshot($completionReport),
            'parent_work_order_id' => $workOrder->parent_work_order_id,
            'escalation' => [
                'has_parent' => $workOrder->parent_work_order_id !== null,
                'source' => $workOrder->source,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toPasilaInput(WorkOrder $workOrder): array
    {
        $report = $this->latestLoadedReport($workOrder);
        $ownership = $this->ownershipStatus($workOrder);

        return [
            'apkuk_work_order' => [
                'id' => (string) $workOrder->getKey(),
                'code' => (string) $workOrder->code,
                'team_type' => $workOrder->team_type,
                'work_type' => $workOrder->work_type,
                'status' => $this->status($workOrder),
                'completed_at' => $this->dateValue($workOrder->completed_at),
                'posko_id' => $workOrder->posko_id,
                'completion_report' => $this->reportSnapshot($report),
            ],
            'posko' => [
                'id' => $workOrder->posko_id,
                'ownership_status' => $ownership,
            ],
            // No canonical route-stop source or road-network snapshot is wired in WEB-01.
            'candidate_stops' => [],
            'destination' => [],
            'policy' => [],
            'shift' => [],
            'road_network' => [],
        ];
    }

    private function status(WorkOrder $workOrder): string
    {
        return $workOrder->status?->value ?? strtoupper(trim((string) $workOrder->getRawOriginal('status')));
    }

    /**
     * @return array<string, mixed>
     */
    private function target(WorkOrder $workOrder): array
    {
        $target = $workOrder->isApkuk()
            ? $this->loadedRelation($workOrder, 'apkukTarget')
            : $this->loadedRelation($workOrder, 'locationTarget');
        if ($target === null) {
            return [];
        }

        $key = trim((string) ($target->active_target_key ?: $target->target_key));
        $valid = $key !== ''
            && ($workOrder->isApkuk()
                ? trim((string) $target->no_tiang) !== ''
                : trim((string) $target->label) !== '');

        return [
            'id' => (string) $target->getKey(),
            'target_key' => $target->target_key,
            'active_target_key' => $target->active_target_key,
            'label' => $workOrder->isApkuk() ? $target->no_tiang : $target->label,
            'type' => $target->target_type ?? 'APKUK',
            'valid' => $valid,
            'latitude' => $target->latitude,
            'longitude' => $target->longitude,
        ];
    }

    private function teamScopeValid(WorkOrder $workOrder): bool
    {
        $team = $this->loadedRelation($workOrder, 'fieldTeam');
        if ($team === null) {
            return true;
        }

        if (strtoupper((string) $team->role) !== strtoupper((string) $workOrder->team_type)) {
            return false;
        }

        return $workOrder->team_type !== WorkOrder::TEAM_POSKO
            || (string) $team->posko_id === (string) $workOrder->posko_id;
    }

    private function ownershipStatus(WorkOrder $workOrder): string
    {
        $posko = $this->loadedRelation($workOrder, 'posko');
        $team = $this->loadedRelation($workOrder, 'fieldTeam');

        return $this->ownershipContract->resolve([
            'team_type' => $workOrder->team_type,
            'field_team_id' => $workOrder->field_team_id,
            'team' => [
                'id' => $team?->getKey(),
                'role' => $team?->role,
                'posko_id' => $team?->posko_id,
            ],
            'posko_id' => $workOrder->posko_id,
            'posko_active' => $posko?->is_active === true,
            'ownership' => [
                'posko_active' => $posko?->is_active === true,
                // The repository has no canonical generic ROW/HARSUS territory
                // relation to supply here, so those lanes remain fail-closed.
                'canonical_mapping_verified' => false,
                'team_scope_verified' => false,
                'territory_id' => null,
            ],
        ])['status'];
    }

    /**
     * @return array{required: bool, granted: bool, approved: bool}
     */
    private function sourceApproval(
        WorkOrder $workOrder,
        ?InspectionFinding $inspectionFinding,
        ?P0Item $p0Item,
    ): array {
        if ($inspectionFinding !== null) {
            $granted = $inspectionFinding->validation_status === InspectionFinding::VALIDATION_DISETUJUI;

            return ['required' => true, 'granted' => $granted, 'approved' => $granted];
        }
        if ($workOrder->isP0()) {
            $granted = in_array($p0Item?->approval_status, [P0Item::APPROVAL_DISETUJUI, P0Item::APPROVAL_TIDAK_PERLU], true);

            return ['required' => true, 'granted' => $granted, 'approved' => $granted];
        }

        return ['required' => false, 'granted' => true, 'approved' => true];
    }

    private function hasPendingReschedule(WorkOrder $workOrder): bool
    {
        if (! $workOrder->relationLoaded('reschedules')) {
            return false;
        }

        return $workOrder->reschedules->contains(
            fn (WorkOrderReschedule $reschedule): bool => $reschedule->status === WorkOrderReschedule::STATUS_MENUNGGU_ACC,
        );
    }

    private function latestLoadedReport(WorkOrder $workOrder): ?WorkOrderReport
    {
        if (! $workOrder->relationLoaded('reports')) {
            return null;
        }

        return $workOrder->reports->sortByDesc(fn (WorkOrderReport $report) => $report->created_at?->getTimestamp() ?? 0)->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function reportSnapshot(?WorkOrderReport $report): array
    {
        if ($report === null) {
            return [];
        }

        return [
            'id' => (string) $report->getKey(),
            'report_type' => $report->report_type,
            'verification_status' => $report->verification_status,
            'latitude' => $report->latitude,
            'longitude' => $report->longitude,
            'occurred_at' => $this->dateValue($report->occurred_at),
            'received_at' => $this->dateValue($report->received_at),
        ];
    }

    private function dateValue(mixed $value): ?string
    {
        return $value instanceof CarbonInterface ? $value->toIso8601String() : ($value === null ? null : (string) $value);
    }

    private function loadedRelation(WorkOrder $workOrder, string $relation): mixed
    {
        return $workOrder->relationLoaded($relation) ? $workOrder->getRelation($relation) : null;
    }
}
