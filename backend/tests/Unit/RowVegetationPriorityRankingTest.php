<?php

namespace Tests\Unit;

use App\Services\Vegetation\RowVegetationPriorityRanking;
use App\Services\Vegetation\RowVegetationRiskPreview;
use PHPUnit\Framework\TestCase;

final class RowVegetationPriorityRankingTest extends TestCase
{
    private function item(string $id, ?int $hint, ?float $cable, ?float $hypo = null, string $status = 'ASSESSED', ?string $conflict = null): array
    {
        return [
            'id_pohon' => $id, 'status' => $status,
            'priority_hint' => ['value' => $hint],
            'actual_condition' => ['cable_distance_m' => $cable],
            'hypothetical_projection' => ['hypothetical_cable_distance_m' => $hypo],
            'operational_guard' => ['active_row_conflict' => $conflict],
        ];
    }

    public function test_lane_only_order_without_global_or_apkuk_ranking(): void
    {
        $result = (new RowVegetationPriorityRanking)->rank([
            $this->item('0002', 3, 1.5, 0.6),
            $this->item('0001', 4, 0.9, null),
            $this->item('0010', 4, 0.5, 0.0),
            $this->item('0003', 3, 1.5, 0.4),
            $this->item('0004', 2, 2.5, 1.0),
            $this->item('0099', null, null, null, RowVegetationRiskPreview::STATUS_UNKNOWN),
            $this->item('0098', 4, 0.2, null, RowVegetationRiskPreview::STATUS_NEEDS_REVIEW),
            $this->item('0097', 4, 0.1, null, 'ASSESSED', RowVegetationRiskPreview::CONFLICT_SAME_TREE),
        ], 4);

        $this->assertSame(['0010', '0001', '0002', '0003'], array_column($result['items'], 'id_pohon')); // hypothetical distance is not an order key
        $this->assertSame([1, 2, 3, 4], array_column($result['items'], 'lane_rank'));
        $this->assertSame(5, $result['eligible_total']);
        $this->assertNull($result['global_order']);
        $this->assertFalse($result['affects_generator']);
        $this->assertFalse($result['apkuk_ranking_touched']);
        $this->assertFalse($result['automatic_dispatch_allowed']);
        $this->assertSame(RowVegetationPriorityRanking::LANE, $result['lane']);
    }

    public function test_id_tie_break_is_exact_string_preserving_leading_zero(): void
    {
        $result = (new RowVegetationPriorityRanking)->rank([$this->item('10', 3, 1.5), $this->item('010', 3, 1.5)], 5);
        $this->assertSame(['010', '10'], array_column($result['items'], 'id_pohon'));
    }
}
