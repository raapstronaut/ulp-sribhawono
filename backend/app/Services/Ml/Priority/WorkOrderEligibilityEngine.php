<?php

namespace App\Services\Ml\Priority;

use App\Models\WorkOrder;

/**
 * Pure, read-only eligibility evaluator for a canonical Work Order snapshot.
 *
 * It deliberately accepts arrays instead of querying or mutating Eloquent models. The
 * caller must provide a versioned snapshot; this keeps preview/testing isolated from
 * operational databases and prevents a recommendation from becoming a write path.
 */
final class WorkOrderEligibilityEngine
{
    public const LANE_POSKO_P0 = 'POSKO_P0';

    public const LANE_POSKO_APKUK = 'POSKO_APKUK';

    public const LANE_ROW = 'ROW';

    public const LANE_HARSUS = 'HARSUS';

    public const REASON_WO_TERMINAL = 'WO_TERMINAL';

    public const REASON_WO_STATUS_UNKNOWN = 'WO_STATUS_UNKNOWN';

    public const REASON_SOURCE_FINDING_NOT_WO = 'SOURCE_FINDING_NOT_WO';

    public const REASON_SOURCE_NOT_APPROVED = 'SOURCE_NOT_APPROVED';

    public const REASON_APPROVAL_REQUIRED = 'APPROVAL_REQUIRED';

    public const REASON_TEAM_TYPE_MISMATCH = 'TEAM_TYPE_MISMATCH';

    public const REASON_TEAM_INACTIVE = 'TEAM_INACTIVE';

    public const REASON_TEAM_SCOPE_MISMATCH = 'TEAM_SCOPE_MISMATCH';

    public const REASON_OWNERSHIP_UNVERIFIED = 'OWNERSHIP_UNVERIFIED';

    public const REASON_OWNERSHIP_MISMATCH = 'OWNERSHIP_MISMATCH';

    public const REASON_TARGET_REQUIRED = 'TARGET_REQUIRED';

    public const REASON_TARGET_INVALID = 'TARGET_INVALID';

    public const REASON_ACTIVE_TARGET_CONFLICT = 'ACTIVE_TARGET_CONFLICT';

    public const REASON_ACTIVE_SOURCE_CONFLICT = 'ACTIVE_SOURCE_CONFLICT';

    public const REASON_DUPLICATE_FOLLOW_UP = 'DUPLICATE_FOLLOW_UP';

    public const REASON_RESCHEDULE_PENDING_APPROVAL = 'RESCHEDULE_PENDING_APPROVAL';

    public const REASON_SHIFT_INVALID = 'SHIFT_INVALID';

    public const REASON_DATE_INVALID = 'DATE_INVALID';

    public const REASON_DUE_MISSING = 'DUE_MISSING';

    public const REASON_DATA_INCOMPLETE = 'DATA_INCOMPLETE';

    public const REASON_POLICY_UNDECIDED = 'POLICY_UNDECIDED';

    public const REASON_UNDECIDED_BUSINESS_PRIORITY = 'UNDECIDED_BUSINESS_PRIORITY';

    /**
     * @param array<int, array<string, mixed>> $workOrders
     * @param array<string, mixed> $context
     * @return array{
     *     status: string,
     *     global_order: null,
     *     items: array<int, array<string, mixed>>,
     *     summary: array<string, int>,
     *     reason_codes: array<int, string>
     * }
     */
    public function evaluate(array $workOrders, array $context = []): array
    {
        $activeTargetKeys = array_fill_keys(
            array_values(array_filter(
                array_map(static fn (mixed $key): string => trim((string) $key), (array) ($context['active_target_keys'] ?? [])),
                static fn (string $key): bool => $key !== '',
            )),
            true,
        );

        $targetKeyCounts = [];
        foreach ($workOrders as $workOrder) {
            $targetKey = $this->targetKey($workOrder);
            if ($this->isActiveWorkOrder($workOrder) && $targetKey !== null) {
                $targetKeyCounts[$targetKey] = ($targetKeyCounts[$targetKey] ?? 0) + 1;
            }
        }

        $items = [];
        foreach ($workOrders as $index => $workOrder) {
            $items[] = $this->evaluateOne(
                $workOrder,
                $index,
                $activeTargetKeys,
                $targetKeyCounts,
            );
        }

        $this->rankApkukItems($items);

        $reasonCodes = [];
        $hasBlockedItem = false;
        $hasUndecidedLane = false;
        foreach ($items as $item) {
            foreach ($item['reason_codes'] as $reasonCode) {
                if (! in_array($reasonCode, $reasonCodes, true)) {
                    $reasonCodes[] = $reasonCode;
                }
            }
            $hasBlockedItem = $hasBlockedItem || $item['eligibility'] === 'BLOCKED';
            $hasUndecidedLane = $hasUndecidedLane || $item['ranking_status'] === 'UNDECIDED';
        }

        $crossLaneBlocked = (bool) ($context['require_cross_lane_order'] ?? false)
            && ! (bool) ($context['cross_lane_policy_approved'] ?? false);
        if ($crossLaneBlocked && ! in_array(self::REASON_POLICY_UNDECIDED, $reasonCodes, true)) {
            $reasonCodes[] = self::REASON_POLICY_UNDECIDED;
        }

        $status = $crossLaneBlocked
            ? 'BLOCKED'
            : ($hasBlockedItem ? 'PARTIAL' : 'COMPLETE');

        return [
            'status' => $status,
            'global_order' => null,
            'items' => $items,
            'summary' => [
                'total' => count($items),
                'eligible' => count(array_filter($items, static fn (array $item): bool => $item['eligible'] === true)),
                'blocked' => count(array_filter($items, static fn (array $item): bool => $item['eligibility'] === 'BLOCKED')),
                'undecided_priority' => count(array_filter($items, static fn (array $item): bool => $item['ranking_status'] === 'UNDECIDED')),
            ],
            'reason_codes' => $reasonCodes,
        ];
    }

    /**
     * @param array<string, mixed> $workOrder
     * @param array<string, bool> $activeTargetKeys
     * @param array<string, int> $targetKeyCounts
     * @return array<string, mixed>
     */
    private function evaluateOne(
        array $workOrder,
        int|string $index,
        array $activeTargetKeys,
        array $targetKeyCounts,
    ): array {
        $reasonCodes = [];
        $missingData = [];
        $passed = [];
        $blocked = [];
        $assignmentBlocked = false;

        $id = $workOrder['id'] ?? $workOrder['wo_id'] ?? null;
        $code = $workOrder['code'] ?? $workOrder['wo_code'] ?? null;
        $teamType = strtoupper(trim((string) ($workOrder['team_type'] ?? '')));
        $workType = strtoupper(trim((string) ($workOrder['work_type'] ?? '')));
        $status = strtoupper(trim((string) ($workOrder['status'] ?? '')));
        $lane = $this->lane($teamType, $workType);

        if ($id === null || $code === null || $code === '') {
            $this->addReason($reasonCodes, self::REASON_DATA_INCOMPLETE);
            $missingData[] = 'id/code';
            $blocked[] = 'identity';
        } else {
            $passed[] = 'identity';
        }

        if (($workOrder['record_type'] ?? 'WO') !== 'WO' || ($workOrder['is_work_order'] ?? true) !== true) {
            $this->addReason($reasonCodes, self::REASON_SOURCE_FINDING_NOT_WO);
            $blocked[] = 'official_work_order';
        }

        if ($status === '') {
            $this->addReason($reasonCodes, self::REASON_DATA_INCOMPLETE);
            $missingData[] = 'status';
            $blocked[] = 'status';
        } elseif (in_array($status, ['SELESAI', 'SELESAI_DITERUSKAN', 'DIBATALKAN'], true)) {
            $this->addReason($reasonCodes, self::REASON_WO_TERMINAL);
            $blocked[] = 'terminal_status';
        } elseif (! in_array($status, [
            'DITUGASKAN',
            'DIKERJAKAN',
            'MENUNGGU_VERIFIKASI',
            'RESCHEDULE_DIAJUKAN',
            'DIJADWALKAN_ULANG',
        ], true)) {
            $this->addReason($reasonCodes, self::REASON_WO_STATUS_UNKNOWN);
            $blocked[] = 'status';
        } else {
            $passed[] = 'active_status';
        }

        if ($status === 'SELESAI_DITERUSKAN') {
            $physicalCompletionProven = false;
        } else {
            $physicalCompletionProven = (bool) ($workOrder['physical_completion_proven'] ?? false);
        }

        $inspectionStatus = $workOrder['inspection_validation_status']
            ?? (is_array($workOrder['inspection_finding'] ?? null)
                ? ($workOrder['inspection_finding']['validation_status'] ?? null)
                : null);
        if ($inspectionStatus !== null && strtoupper((string) $inspectionStatus) !== 'DISETUJUI') {
            $this->addReason($reasonCodes, self::REASON_SOURCE_NOT_APPROVED);
            $blocked[] = 'inspection_approval';
        } elseif ($inspectionStatus === 'DISETUJUI') {
            $passed[] = 'inspection_approved';
        }

        if (($workOrder['source_is_finding_or_proposal'] ?? false) === true) {
            $this->addReason($reasonCodes, self::REASON_SOURCE_FINDING_NOT_WO);
            $blocked[] = 'source_provenance';
        }

        if (array_key_exists('source_approved', $workOrder) && $workOrder['source_approved'] !== true) {
            $this->addReason($reasonCodes, self::REASON_SOURCE_NOT_APPROVED);
            $blocked[] = 'source_approval';
        }

        $approvalRequired = (bool) ($workOrder['approval_required'] ?? false);
        if ($approvalRequired && ($workOrder['approval_granted'] ?? false) !== true) {
            $this->addReason($reasonCodes, self::REASON_APPROVAL_REQUIRED);
            $blocked[] = 'approval';
        } elseif ($approvalRequired) {
            $passed[] = 'approval';
        }

        $allowedTypes = WorkOrder::WORK_TYPES_BY_TEAM[$teamType] ?? null;
        if ($allowedTypes === null || ! in_array($workType, $allowedTypes, true)) {
            $this->addReason($reasonCodes, self::REASON_TEAM_TYPE_MISMATCH);
            $blocked[] = 'team_work_type';
        } else {
            $passed[] = 'team_work_type';
        }

        if (! array_key_exists('team_active', $workOrder)) {
            $this->addReason($reasonCodes, self::REASON_DATA_INCOMPLETE);
            $missingData[] = 'team_active';
            $blocked[] = 'team_active';
        } elseif ($workOrder['team_active'] !== true) {
            $this->addReason($reasonCodes, self::REASON_TEAM_INACTIVE);
            $blocked[] = 'team_active';
        } else {
            $passed[] = 'team_active';
        }

        if (array_key_exists('team_scope_valid', $workOrder) && $workOrder['team_scope_valid'] !== true) {
            $this->addReason($reasonCodes, self::REASON_TEAM_SCOPE_MISMATCH);
            $blocked[] = 'team_scope';
        }

        $ownershipStatus = $workOrder['ownership_status']
            ?? (is_array($workOrder['ownership'] ?? null)
                ? ($workOrder['ownership']['status'] ?? null)
                : null);
        if ($ownershipStatus === null || strtoupper((string) $ownershipStatus) !== 'VERIFIED') {
            $this->addReason($reasonCodes, self::REASON_OWNERSHIP_UNVERIFIED);
            $missingData[] = 'ownership_status';
            $blocked[] = 'ownership';
        } else {
            $passed[] = 'ownership';
        }
        if (($workOrder['ownership_ambiguous'] ?? false) === true) {
            $this->addReason($reasonCodes, self::REASON_OWNERSHIP_MISMATCH);
            $blocked[] = 'ownership';
        }

        $targetRequired = (bool) ($workOrder['target_required'] ?? true);
        $target = is_array($workOrder['target'] ?? null) ? $workOrder['target'] : [];
        if ($targetRequired && $target === []) {
            $this->addReason($reasonCodes, self::REASON_TARGET_REQUIRED);
            $missingData[] = 'target';
            $blocked[] = 'target';
        } elseif (($target['valid'] ?? true) !== true) {
            $this->addReason($reasonCodes, self::REASON_TARGET_INVALID);
            $blocked[] = 'target';
        } else {
            $passed[] = 'target';
        }

        $targetKey = $this->targetKey($workOrder);
        if ($targetKey !== null) {
            if (($targetKeyCounts[$targetKey] ?? 0) > 1 || isset($activeTargetKeys[$targetKey])) {
                $this->addReason($reasonCodes, self::REASON_ACTIVE_TARGET_CONFLICT);
                $blocked[] = 'active_target';
            } else {
                $passed[] = 'active_target';
            }
        }

        if (($workOrder['active_source_conflict'] ?? false) === true) {
            $this->addReason($reasonCodes, self::REASON_ACTIVE_SOURCE_CONFLICT);
            $blocked[] = 'active_source';
        }

        if (($workOrder['duplicate_follow_up'] ?? false) === true) {
            $this->addReason($reasonCodes, self::REASON_DUPLICATE_FOLLOW_UP);
            $blocked[] = 'follow_up';
        }

        if (($workOrder['reschedule_pending'] ?? false) === true) {
            $this->addReason($reasonCodes, self::REASON_RESCHEDULE_PENDING_APPROVAL);
            $assignmentBlocked = true;
        }

        $shiftCode = strtoupper(trim((string) ($workOrder['shift_code'] ?? '')));
        if ($shiftCode !== '' && ! in_array($shiftCode, ['A', 'B', 'C'], true)) {
            $this->addReason($reasonCodes, self::REASON_SHIFT_INVALID);
            $blocked[] = 'shift';
        }

        if (($workOrder['schedule_valid'] ?? true) !== true) {
            $this->addReason($reasonCodes, self::REASON_DATE_INVALID);
            $blocked[] = 'schedule';
        }

        if (($workOrder['due_required'] ?? false) === true && empty($workOrder['due_at'])) {
            $this->addReason($reasonCodes, self::REASON_DUE_MISSING);
            $missingData[] = 'due_at';
            $blocked[] = 'due_at';
        }

        $eligible = $blocked === [];
        $rankingStatus = 'READY';
        $rankingExplanation = $lane === self::LANE_POSKO_APKUK
            ? 'APKUK memakai baseline existing b2.1 setelah eligibility lulus.'
            : 'Lane belum memiliki aturan ranking lintas tipe yang disahkan.';

        if ($lane === null) {
            $rankingStatus = 'BLOCKED';
        } elseif ($lane !== self::LANE_POSKO_APKUK) {
            $rankingStatus = 'UNDECIDED';
            $this->addReason($reasonCodes, self::REASON_UNDECIDED_BUSINESS_PRIORITY);
        }

        if ($status === 'SELESAI_DITERUSKAN') {
            $rankingExplanation .= ' Status forwarded tidak dianggap completion fisik.';
        }

        return [
            'identity' => ['id' => $id, 'code' => $code, 'input_index' => $index],
            'lane' => $lane,
            'eligible' => $eligible,
            'eligibility' => $eligible ? 'ELIGIBLE' : 'BLOCKED',
            'assignment_eligible' => $eligible && ! $assignmentBlocked,
            'reason_codes' => $reasonCodes,
            'missing_data' => array_values(array_unique($missingData)),
            'explanation' => [
                'passed_constraints' => array_values(array_unique($passed)),
                'blocked_constraints' => array_values(array_unique($blocked)),
                'ranking' => $rankingExplanation,
                'physical_completion_proven' => $physicalCompletionProven,
            ],
            'ranking_status' => $rankingStatus,
            'recommendation_rank' => null,
            'recommendation_score' => null,
            '_source' => $workOrder,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private function rankApkukItems(array &$items): void
    {
        $eligibleIndexes = [];
        foreach ($items as $index => $item) {
            if ($item['eligible'] === true && $item['lane'] === self::LANE_POSKO_APKUK) {
                $eligibleIndexes[] = $index;
            }
        }

        usort($eligibleIndexes, function (int $left, int $right) use ($items): int {
            $a = $items[$left]['_source'] ?? [];
            $b = $items[$right]['_source'] ?? [];

            $aNeed = (int) ($a['remaining_quantity'] ?? $a['source_kurang_bh'] ?? $a['kurang_bh'] ?? 0);
            $bNeed = (int) ($b['remaining_quantity'] ?? $b['source_kurang_bh'] ?? $b['kurang_bh'] ?? 0);
            if ($aNeed !== $bNeed) {
                return $bNeed <=> $aNeed;
            }

            $aDate = (string) ($a['source_report_date'] ?? $a['report_date'] ?? '');
            $bDate = (string) ($b['source_report_date'] ?? $b['report_date'] ?? '');
            if ($aDate !== $bDate) {
                return $aDate <=> $bDate;
            }

            $aPole = (string) ($a['no_tiang'] ?? $a['target']['no_tiang'] ?? '');
            $bPole = (string) ($b['no_tiang'] ?? $b['target']['no_tiang'] ?? '');
            if ($aPole !== $bPole) {
                return $aPole <=> $bPole;
            }

            return (string) ($a['id'] ?? $a['wo_id'] ?? '') <=> (string) ($b['id'] ?? $b['wo_id'] ?? '');
        });

        foreach ($eligibleIndexes as $rank => $index) {
            $items[$index]['recommendation_rank'] = $rank + 1;
            unset($items[$index]['_source']);
        }

        foreach ($items as $index => $item) {
            if (isset($items[$index]['_source'])) {
                unset($items[$index]['_source']);
            }
        }
    }

    /**
     * @param array<string, mixed> $workOrder
     */
    private function targetKey(array $workOrder): ?string
    {
        $target = is_array($workOrder['target'] ?? null) ? $workOrder['target'] : [];
        $key = $target['active_target_key'] ?? $workOrder['active_target_key'] ?? $target['target_key'] ?? null;

        $key = trim((string) $key);

        return $key === '' ? null : $key;
    }

    /**
     * @param array<string, mixed> $workOrder
     */
    private function isActiveWorkOrder(array $workOrder): bool
    {
        return ! in_array(strtoupper(trim((string) ($workOrder['status'] ?? ''))), [
            'SELESAI',
            'SELESAI_DITERUSKAN',
            'DIBATALKAN',
        ], true);
    }

    private function lane(string $teamType, string $workType): ?string
    {
        return match (true) {
            $teamType === WorkOrder::TEAM_POSKO && $workType === WorkOrder::TYPE_P0 => self::LANE_POSKO_P0,
            $teamType === WorkOrder::TEAM_POSKO && $workType === WorkOrder::TYPE_PEMASANGAN_APKUK => self::LANE_POSKO_APKUK,
            $teamType === WorkOrder::TEAM_ROW && in_array($workType, WorkOrder::ROW_WORK_TYPES, true) => self::LANE_ROW,
            $teamType === WorkOrder::TEAM_HARSUS && $workType === WorkOrder::TYPE_PEKERJAAN_KHUSUS => self::LANE_HARSUS,
            default => null,
        };
    }

    /**
     * @param array<int, string> $reasonCodes
     */
    private function addReason(array &$reasonCodes, string $reasonCode): void
    {
        if (! in_array($reasonCode, $reasonCodes, true)) {
            $reasonCodes[] = $reasonCode;
        }
    }
}
