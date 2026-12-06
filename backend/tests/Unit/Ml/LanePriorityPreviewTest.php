<?php

namespace Tests\Unit\Ml;

use App\Services\Ml\Priority\LanePriorityPreview;
use App\Services\Ml\Priority\WorkOrderEligibilityEngine;
use PHPUnit\Framework\TestCase;

class LanePriorityPreviewTest extends TestCase
{
    public function test_apkuk_keeps_existing_rank_and_other_lanes_have_no_global_score(): void
    {
        $preview = (new LanePriorityPreview)->preview([
            'items' => [
                [
                    'lane' => WorkOrderEligibilityEngine::LANE_POSKO_APKUK,
                    'eligibility' => 'ELIGIBLE',
                    'recommendation_rank' => 1,
                    'identity' => ['id' => 'a', 'code' => 'APKUK-001'],
                    'reason_codes' => [],
                ],
                [
                    'lane' => WorkOrderEligibilityEngine::LANE_ROW,
                    'eligibility' => 'ELIGIBLE',
                    'identity' => ['id' => 'r', 'code' => 'ROW-001'],
                    'reason_codes' => [],
                ],
            ],
        ], [
            ['id' => 'a', 'due_at' => null, 'overdue' => false],
            ['id' => 'r', 'due_at' => '2026-12-01T00:00:00+07:00', 'overdue' => true],
        ]);

        $this->assertSame(1, $preview['lanes'][WorkOrderEligibilityEngine::LANE_POSKO_APKUK]['items'][0]['priority_rank']);
        $this->assertSame('UNKNOWN', $preview['lanes'][WorkOrderEligibilityEngine::LANE_ROW]['status']);
        $this->assertNull($preview['global_order']);
        $this->assertContains(LanePriorityPreview::REASON_UNDECIDED_BUSINESS_PRIORITY, $preview['lanes'][WorkOrderEligibilityEngine::LANE_ROW]['items'][0]['reason_codes']);
    }
}
