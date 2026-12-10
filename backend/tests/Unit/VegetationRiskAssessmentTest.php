<?php

namespace Tests\Unit;

use App\Services\Vegetation\VegetationReferenceValidator;
use App\Services\Vegetation\VegetationRiskAssessment;
use PHPUnit\Framework\TestCase;

final class VegetationRiskAssessmentTest extends TestCase
{
    private function evaluate(mixed $cable = 4.5, array $overrides = [], bool $verified = true, int $days = 30): array
    {
        $growth = [['tree_name_raw'=>'AKASIA','growth_cm_per_day_raw'=>'3','status_raw'=>'Active','is_verified'=>$verified,'source_row_number'=>2]];
        $ranges = array_map(fn ($r) => ['category_raw'=>$r[0],'lower_distance_m_raw'=>$r[1],'upper_distance_m_raw'=>$r[2],'is_verified'=>$verified], [
            ['Baik','3.01','100'],['Cukup','2.01','3'],['Kurang','1.01','2'],['Buruk','0.1','1'],
        ]);
        return (new VegetationRiskAssessment(new VegetationReferenceValidator()))->assess(
            array_replace(['tree_name'=>' akasia ','cable_distance_m'=>$cable,'pole_distance_m'=>0.5], $overrides), $growth, $ranges, $days);
    }

    public function test_projection_is_explicitly_hypothetical(): void
    {
        $r = $this->evaluate();
        $this->assertSame('BAIK', $r['cable_category']);
        $this->assertEqualsWithDelta(0.9, $r['reference_growth_m'], 0.00001);
        $this->assertEqualsWithDelta(3.6, $r['hypothetical_cable_distance_m'], 0.00001);
        $this->assertFalse($r['automatic_dispatch_allowed']);
    }

    public function test_boundaries_and_gaps_are_not_guessed(): void
    {
        foreach ([['3.01','BAIK'],['3','CUKUP'],['2','KURANG'],['1','BURUK'],['0.1','BURUK'],['3.005',null],['0',null],['101',null]] as [$distance,$category]) {
            $this->assertSame($category,$this->evaluate($distance)['cable_category']);
        }
    }

    public function test_pole_distance_is_not_substituted_for_cable(): void
    {
        $r = $this->evaluate(null);
        $this->assertNull($r['cable_category']);
        $this->assertNull($r['row_priority_hint']);
        $this->assertTrue($r['requires_review']);
    }

    public function test_unverified_references_are_blocked(): void
    {
        $r = $this->evaluate(4.5, [], false);
        $this->assertNull($r['growth_cm_per_day']);
        $this->assertNull($r['cable_category']);
        $this->assertTrue($r['requires_review']);
    }

    public function test_unknown_species_does_not_receive_invented_growth(): void
    {
        $r = $this->evaluate(1, ['tree_name'=>'UNKNOWN']);
        $this->assertNull($r['reference_growth_m']);
        $this->assertSame('BURUK',$r['cable_category']);
        $this->assertSame(4,$r['row_priority_hint']);
        $this->assertTrue($r['requires_review']);
    }

    public function test_invalid_distance_requires_review(): void
    {
        foreach ([-1, 'abc', INF, NAN] as $v) {
            $this->assertNull($this->evaluate($v)['cable_distance_m']);
            $this->assertTrue($this->evaluate($v)['requires_review']);
        }
    }

    public function test_invalid_horizon_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->evaluate(4.5, [], true, 366);
    }
}