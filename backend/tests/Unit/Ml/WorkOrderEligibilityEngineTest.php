<?php

namespace Tests\Unit\Ml;

use App\Services\Ml\Priority\WorkOrderEligibilityEngine;
use PHPUnit\Framework\TestCase;

class WorkOrderEligibilityEngineTest extends TestCase
{
    private WorkOrderEligibilityEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = new WorkOrderEligibilityEngine;
    }

    public function test_terminal_forwarded_p0_is_not_eligible_or_physical_completion(): void
    {
        $result = $this->engine->evaluate([[
            'id' => 'p0-1',
            'code' => 'P0-001',
            'team_type' => 'POSKO',
            'work_type' => 'P0',
            'status' => 'SELESAI_DITERUSKAN',
            'team_active' => true,
            'ownership_status' => 'VERIFIED',
            'target' => ['active_target_key' => 'P0|A|1', 'valid' => true],
        ]]);

        $item = $result['items'][0];

        $this->assertFalse($item['eligible']);
        $this->assertContains(WorkOrderEligibilityEngine::REASON_WO_TERMINAL, $item['reason_codes']);
        $this->assertFalse($item['explanation']['physical_completion_proven']);
        $this->assertSame(WorkOrderEligibilityEngine::LANE_POSKO_P0, $item['lane']);
    }

    public function test_unapproved_inspection_finding_is_blocked_without_becoming_a_work_order(): void
    {
        $result = $this->engine->evaluate([[
            'record_type' => 'WO',
            'id' => 'wo-1',
            'code' => 'WO-001',
            'team_type' => 'HARSUS',
            'work_type' => 'PEKERJAAN_KHUSUS',
            'status' => 'DITUGASKAN',
            'inspection_validation_status' => 'MENUNGGU_VALIDASI',
            'team_active' => true,
            'ownership_status' => 'VERIFIED',
            'target' => ['target_key' => 'KEYPOINT:1', 'valid' => true],
        ]]);

        $item = $result['items'][0];

        $this->assertFalse($item['eligible']);
        $this->assertContains(WorkOrderEligibilityEngine::REASON_SOURCE_NOT_APPROVED, $item['reason_codes']);
        $this->assertSame(WorkOrderEligibilityEngine::LANE_HARSUS, $item['lane']);
    }

    public function test_approved_snapshot_is_eligible_but_row_lane_has_no_invented_priority(): void
    {
        $result = $this->engine->evaluate([[
            'id' => 'wo-row-1',
            'code' => 'ROW-001',
            'team_type' => 'ROW',
            'work_type' => 'RABAS',
            'status' => 'DITUGASKAN',
            'inspection_validation_status' => 'DISETUJUI',
            'team_active' => true,
            'ownership_status' => 'VERIFIED',
            'target' => ['target_key' => 'POHON:1', 'valid' => true],
        ]]);

        $item = $result['items'][0];

        $this->assertTrue($item['eligible']);
        $this->assertSame('UNDECIDED', $item['ranking_status']);
        $this->assertContains(WorkOrderEligibilityEngine::REASON_UNDECIDED_BUSINESS_PRIORITY, $item['reason_codes']);
        $this->assertNull($item['recommendation_rank']);
        $this->assertNull($item['recommendation_score']);
    }

    public function test_apkuk_uses_existing_b21_order_only_inside_apkuk_lane(): void
    {
        $result = $this->engine->evaluate([
            [
                'id' => 'apkuk-2',
                'code' => 'APKUK-002',
                'team_type' => 'POSKO',
                'work_type' => 'PEMASANGAN_APKUK',
                'status' => 'DITUGASKAN',
                'team_active' => true,
                'ownership_status' => 'VERIFIED',
                'source_kurang_bh' => 3,
                'source_report_date' => '2026-12-02',
                'no_tiang' => '2',
                'target' => ['active_target_key' => 'APKUK|2', 'valid' => true],
            ],
            [
                'id' => 'apkuk-1',
                'code' => 'APKUK-001',
                'team_type' => 'POSKO',
                'work_type' => 'PEMASANGAN_APKUK',
                'status' => 'DITUGASKAN',
                'team_active' => true,
                'ownership_status' => 'VERIFIED',
                'source_kurang_bh' => 8,
                'source_report_date' => '2026-12-03',
                'no_tiang' => '1',
                'target' => ['active_target_key' => 'APKUK|1', 'valid' => true],
            ],
        ]);

        $byCode = [];
        foreach ($result['items'] as $item) {
            $byCode[$item['identity']['code']] = $item;
        }

        $this->assertSame(1, $byCode['APKUK-001']['recommendation_rank']);
        $this->assertSame(2, $byCode['APKUK-002']['recommendation_rank']);
        $this->assertSame('READY', $byCode['APKUK-001']['ranking_status']);
        $this->assertNull($result['global_order']);
    }

    public function test_duplicate_active_target_and_cross_lane_order_are_blocked(): void
    {
        $result = $this->engine->evaluate([
            [
                'id' => 'wo-1',
                'code' => 'ROW-001',
                'team_type' => 'ROW',
                'work_type' => 'RABAS',
                'status' => 'DITUGASKAN',
                'team_active' => true,
                'ownership_status' => 'VERIFIED',
                'target' => ['active_target_key' => 'ROW|POHON:1', 'valid' => true],
            ],
            [
                'id' => 'wo-2',
                'code' => 'ROW-002',
                'team_type' => 'ROW',
                'work_type' => 'PANGKAS',
                'status' => 'DITUGASKAN',
                'team_active' => true,
                'ownership_status' => 'VERIFIED',
                'target' => ['active_target_key' => 'ROW|POHON:1', 'valid' => true],
            ],
        ], ['require_cross_lane_order' => true]);

        $this->assertSame('BLOCKED', $result['status']);
        foreach ($result['items'] as $item) {
            $this->assertFalse($item['eligible']);
            $this->assertContains(WorkOrderEligibilityEngine::REASON_ACTIVE_TARGET_CONFLICT, $item['reason_codes']);
        }
        $this->assertContains(WorkOrderEligibilityEngine::REASON_POLICY_UNDECIDED, $result['reason_codes']);
    }
}
