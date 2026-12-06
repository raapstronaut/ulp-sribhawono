<?php

namespace Tests\Unit\Ml;

use App\Services\Ml\Priority\CanonicalOwnershipContract;
use App\Services\Ml\Priority\PriorityDistributionContract;
use App\Services\Ml\Priority\WorkOrderAllocationPreview;
use App\Services\Ml\Priority\WorkOrderEligibilityEngine;
use PHPUnit\Framework\TestCase;

class WorkOrderAllocationPreviewTest extends TestCase
{
    public function test_row_without_explicit_canonical_territory_is_blocked(): void
    {
        $result = (new CanonicalOwnershipContract)->resolve([
            'team_type' => 'ROW',
            'team' => ['id' => 'row-1', 'role' => 'ROW'],
            'ownership' => ['canonical_mapping_verified' => false, 'team_scope_verified' => false],
            'target' => ['target_key' => 'POHON:1'],
        ]);

        $this->assertSame(CanonicalOwnershipContract::UNVERIFIED, $result['status']);
        $this->assertContains(CanonicalOwnershipContract::REASON_OWNERSHIP_UNVERIFIED, $result['reason_codes']);
    }

    public function test_preview_is_deterministic_and_reports_unknown_capacity_without_assignment(): void
    {
        $snapshot = $this->snapshot('row-wo-1', 'ROW', 'RABAS', 'row-team-1', 'ROW|POHON:1');
        $engine = new WorkOrderEligibilityEngine;
        $eligibility = $engine->evaluate([$snapshot]);
        $input = [
            'mode' => 'PREVIEW_ONLY',
            'write_intent' => false,
            'snapshot_version' => 'TEST-V1',
            'planning_cutoff_at' => '2026-12-06T10:00:00+07:00',
            'computed_at' => '2026-12-06T10:00:00+07:00',
            'work_orders' => [$snapshot],
            'eligibility' => $eligibility,
            'policies' => [WorkOrderEligibilityEngine::LANE_ROW => ['approved' => true]],
            'capacities' => [],
        ];

        $preview = new WorkOrderAllocationPreview;
        $first = $preview->preview($input);
        $second = $preview->preview($input);

        $this->assertSame($first['preview_fingerprint'], $second['preview_fingerprint']);
        $this->assertSame('BLOCKED', $first['status']);
        $this->assertSame('UNKNOWN', $first['items'][0]['capacity']['status']);
        $this->assertContains(WorkOrderAllocationPreview::REASON_CAPACITY_UNAVAILABLE, $first['items'][0]['reason_codes']);
        $this->assertNull($first['items'][0]['proposed_team_id']);
        $this->assertSame([], $first['write_effects']);
    }

    public function test_workload_counts_active_wo_but_excludes_terminal_forwarded(): void
    {
        $active = $this->snapshot('wo-active', 'POSKO', 'P0', 'team-1', 'P0:1');
        $forwarded = $this->snapshot('wo-forwarded', 'POSKO', 'P0', 'team-1', 'P0:2');
        $forwarded['status'] = 'SELESAI_DITERUSKAN';
        $eligible = (new WorkOrderEligibilityEngine)->evaluate([$active, $forwarded]);

        $result = (new WorkOrderAllocationPreview)->preview([
            'mode' => 'PREVIEW_ONLY',
            'write_intent' => false,
            'snapshot_version' => 'TEST-V1',
            'planning_cutoff_at' => '2026-12-06T10:00:00+07:00',
            'work_orders' => [$active, $forwarded],
            'eligibility' => $eligible,
            'policies' => [WorkOrderEligibilityEngine::LANE_POSKO_P0 => ['approved' => true]],
            'capacities' => [[
                'team_id' => 'team-1',
                'work_date' => '2026-12-06',
                'shift_code' => 'A',
                'capacity_status' => 'KNOWN',
                'capacity_units' => 8,
                'used_units' => 1,
                'unit' => 'WO',
            ]],
        ]);

        $this->assertSame(1, $result['items'][0]['workload']['active_count']);
        $this->assertSame([], $result['write_effects']);
    }

    public function test_contract_blocks_non_preview_write_intent_and_missing_snapshot(): void
    {
        $result = (new PriorityDistributionContract)->validate([
            'mode' => 'DISPATCH',
            'write_intent' => true,
            'work_orders' => [],
        ]);

        $this->assertFalse($result['valid']);
        $this->assertContains(PriorityDistributionContract::REASON_POLICY_UNDECIDED, $result['reason_codes']);
        $this->assertContains('snapshot_version', $result['missing_data']);
    }

    /** @return array<string, mixed> */
    private function snapshot(string $id, string $teamType, string $workType, string $teamId, string $targetKey): array
    {
        return [
            'record_type' => 'WO',
            'is_work_order' => true,
            'id' => $id,
            'code' => strtoupper($id),
            'team_type' => $teamType,
            'work_type' => $workType,
            'status' => 'DITUGASKAN',
            'source' => 'ADMIN_MANUAL',
            'source_approved' => true,
            'team_active' => true,
            'team_scope_valid' => true,
            'field_team_id' => $teamId,
            'team' => ['id' => $teamId, 'role' => $teamType, 'active' => true],
            'ownership_status' => 'VERIFIED',
            'ownership' => ['status' => 'VERIFIED'],
            'target_required' => true,
            'target' => ['active_target_key' => $targetKey, 'target_key' => $targetKey, 'valid' => true],
            'schedule_valid' => true,
            'work_date' => '2026-12-06',
            'shift_code' => 'A',
            'due_required' => false,
            'physical_completion_proven' => false,
        ];
    }
}
