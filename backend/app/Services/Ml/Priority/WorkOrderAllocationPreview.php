<?php

namespace App\Services\Ml\Priority;

use App\Models\WorkOrder;

/**
 * Pure allocation preview. It consumes snapshots and engine output only.
 * No assignment, schedule, approval, WO, or audit mutation is possible here.
 */
final class WorkOrderAllocationPreview
{
    public const MODE_PREVIEW_ONLY = PriorityDistributionContract::MODE_PREVIEW_ONLY;

    public const STATUS_COMPLETE = 'COMPLETE';

    public const STATUS_PARTIAL = 'PARTIAL';

    public const STATUS_BLOCKED = 'BLOCKED';

    public const REASON_CAPACITY_UNAVAILABLE = PriorityDistributionContract::REASON_CAPACITY_UNAVAILABLE;

    public const REASON_WORKLOAD_UNKNOWN = PriorityDistributionContract::REASON_WORKLOAD_UNKNOWN;

    public const REASON_POLICY_UNDECIDED = PriorityDistributionContract::REASON_POLICY_UNDECIDED;

    public const REASON_SKILL_UNVERIFIED = PriorityDistributionContract::REASON_SKILL_UNVERIFIED;

    public const REASON_OWNERSHIP_UNVERIFIED = 'OWNERSHIP_UNVERIFIED';

    public function __construct(
        private readonly PriorityDistributionContract $contract = new PriorityDistributionContract,
    ) {}

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function preview(array $input): array
    {
        $contract = $this->contract->validate($input);
        $snapshots = is_array($input['work_orders'] ?? null) ? $input['work_orders'] : [];
        $eligibility = is_array($input['eligibility'] ?? null) ? $input['eligibility'] : ['items' => []];
        $itemsById = [];
        foreach ((array) ($eligibility['items'] ?? []) as $item) {
            $id = (string) ($item['identity']['id'] ?? '');
            if ($id !== '') {
                $itemsById[$id] = $item;
            }
        }

        $teams = $this->indexTeams((array) ($input['teams'] ?? []));
        $capacities = $this->indexCapacities((array) ($input['capacities'] ?? []));
        $workload = $this->workload($snapshots);
        $rows = [];
        $hasBlocked = ! $contract['valid'];

        foreach ($snapshots as $snapshot) {
            $id = (string) ($snapshot['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $item = $itemsById[$id] ?? [
                'identity' => ['id' => $id, 'code' => $snapshot['code'] ?? null],
                'eligibility' => 'BLOCKED',
                'eligible' => false,
                'reason_codes' => [PriorityDistributionContract::REASON_POLICY_UNDECIDED],
                'missing_data' => ['eligibility'],
                'lane' => null,
            ];
            $reasons = array_values(array_unique((array) ($item['reason_codes'] ?? [])));
            $candidate = ($item['eligibility'] ?? 'BLOCKED') === 'ELIGIBLE';
            $lane = (string) ($item['lane'] ?? '');

            if (! $candidate) {
                $hasBlocked = true;
            } elseif (($snapshot['ownership_status'] ?? '') !== 'VERIFIED') {
                $reasons[] = self::REASON_OWNERSHIP_UNVERIFIED;
                $candidate = false;
                $hasBlocked = true;
            } elseif (! in_array($lane, [WorkOrderEligibilityEngine::LANE_POSKO_P0, WorkOrderEligibilityEngine::LANE_POSKO_APKUK, WorkOrderEligibilityEngine::LANE_ROW, WorkOrderEligibilityEngine::LANE_HARSUS], true)) {
                $reasons[] = self::REASON_POLICY_UNDECIDED;
                $candidate = false;
                $hasBlocked = true;
            } elseif (! $this->policyApproved($input, $lane)) {
                $reasons[] = self::REASON_POLICY_UNDECIDED;
                $candidate = false;
                $hasBlocked = true;
            } elseif ($capacities === []) {
                $reasons[] = self::REASON_CAPACITY_UNAVAILABLE;
                $candidate = false;
                $hasBlocked = true;
            }

            $teamId = (string) ($snapshot['field_team_id'] ?? ($snapshot['team']['id'] ?? ''));
            $workloadRow = $teamId !== '' && array_key_exists($teamId, $workload)
                ? ['status' => 'KNOWN', 'active_count' => $workload[$teamId]]
                : ['status' => 'UNKNOWN', 'active_count' => null];
            if ($workloadRow['status'] === 'UNKNOWN') {
                $reasons[] = self::REASON_WORKLOAD_UNKNOWN;
            }

            $capacity = $this->capacityFor($capacities, $teamId, $snapshot);
            if ($capacity === null) {
                $reasons[] = self::REASON_CAPACITY_UNAVAILABLE;
            }

            $rows[] = [
                'identity' => $item['identity'] ?? ['id' => $id],
                'lane' => $lane !== '' ? $lane : null,
                'eligible' => $item['eligibility'] === 'ELIGIBLE',
                'allocation_status' => $candidate ? 'CONSIDERED' : 'BLOCKED',
                'proposed_team_id' => null,
                'proposed_shift_code' => null,
                'reason_codes' => array_values(array_unique($reasons)),
                'workload' => $workloadRow,
                'capacity' => $capacity ?? ['status' => 'UNKNOWN', 'capacity_units' => null, 'used_units' => null],
                'explanation' => 'Preview read-only; tidak ada assignment final atau urutan global lintas lane.',
            ];
        }

        $status = $hasBlocked ? ($rows !== [] && count(array_filter($rows, static fn (array $row): bool => $row['allocation_status'] === 'CONSIDERED')) > 0 ? self::STATUS_PARTIAL : self::STATUS_BLOCKED) : self::STATUS_COMPLETE;
        $requestId = (string) ($input['preview_request_id'] ?? '');
        $fingerprint = hash('sha256', json_encode([
            'snapshot_version' => $input['snapshot_version'] ?? null,
            'work_orders' => $snapshots,
            'eligibility' => $eligibility,
            'teams' => $teams,
            'capacities' => $capacities,
            'policies' => $input['policies'] ?? [],
            'request_id' => $requestId,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $allReasons = $contract['reason_codes'];
        foreach ($rows as $row) {
            foreach ((array) ($row['reason_codes'] ?? []) as $reason) {
                $allReasons[] = $reason;
            }
        }

        return [
            'status' => $status,
            'mode' => 'PREVIEW_ONLY',
            'items' => $rows,
            'global_order' => null,
            'reason_codes' => array_values(array_unique($allReasons)),
            'missing_data' => $contract['missing_data'],
            'snapshot_version' => $input['snapshot_version'] ?? null,
            'preview_fingerprint' => $fingerprint,
            'computed_at' => $input['computed_at'] ?? null,
            'write_effects' => [],
            'read_only' => true,
        ];
    }

    /** @param array<int, array<string, mixed>> $teams @return array<string, array<string, mixed>> */
    private function indexTeams(array $teams): array
    {
        $indexed = [];
        foreach ($teams as $team) {
            if (is_array($team) && trim((string) ($team['id'] ?? '')) !== '') {
                $indexed[(string) $team['id']] = $team;
            }
        }

        return $indexed;
    }

    /** @param array<int, array<string, mixed>> $capacities @return array<int, array<string, mixed>> */
    private function indexCapacities(array $capacities): array
    {
        return array_values(array_filter($capacities, static fn (mixed $capacity): bool => is_array($capacity)));
    }

    /** @param array<int, array<string, mixed>> $snapshots @return array<string, int> */
    private function workload(array $snapshots): array
    {
        $counts = [];
        foreach ($snapshots as $snapshot) {
            $status = strtoupper(trim((string) ($snapshot['status'] ?? '')));
            $teamId = (string) ($snapshot['field_team_id'] ?? ($snapshot['team']['id'] ?? ''));
            if ($teamId !== '' && ! in_array($status, ['SELESAI', 'SELESAI_DITERUSKAN', 'DIBATALKAN'], true)) {
                $counts[$teamId] = ($counts[$teamId] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /** @param array<string, mixed> $input */
    private function policyApproved(array $input, string $lane): bool
    {
        $policy = $input['policies'][$lane] ?? null;

        return is_array($policy) && ($policy['approved'] ?? false) === true;
    }

    /** @param array<int, array<string, mixed>> $capacities @param array<string, mixed> $snapshot */
    private function capacityFor(array $capacities, string $teamId, array $snapshot): ?array
    {
        foreach ($capacities as $capacity) {
            if ((string) ($capacity['team_id'] ?? '') !== $teamId) {
                continue;
            }
            if (($capacity['work_date'] ?? null) !== null && (string) $capacity['work_date'] !== (string) ($snapshot['work_date'] ?? '')) {
                continue;
            }
            if (($capacity['shift_code'] ?? null) !== null && (string) $capacity['shift_code'] !== (string) ($snapshot['shift_code'] ?? '')) {
                continue;
            }

            return [
                'status' => strtoupper((string) ($capacity['capacity_status'] ?? 'UNKNOWN')) === 'KNOWN' ? 'KNOWN' : 'UNKNOWN',
                'capacity_units' => $capacity['capacity_units'] ?? null,
                'used_units' => $capacity['used_units'] ?? null,
                'unit' => $capacity['unit'] ?? null,
                'source' => $capacity['source'] ?? null,
            ];
        }

        return null;
    }
}
