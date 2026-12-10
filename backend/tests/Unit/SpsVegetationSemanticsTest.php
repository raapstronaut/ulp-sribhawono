<?php

namespace Tests\Unit;

use App\Services\Vegetation\SpsVegetationSemantics as S;
use Tests\TestCase;

final class SpsVegetationSemanticsTest extends TestCase
{
    public function test_default_config_leaves_cable_distance_unverified(): void
    {
        $s = S::fromConfig();
        $this->assertSame(S::STATUS_UNVERIFIED, $s->cableDistanceStatus());
        $this->assertNull($s->cableDistanceColumn());
        $this->assertSame('NOT_MAPPED', $s->describe()['pole_distance']['status']);
        $this->assertSame('REFERENCE_ONLY', $s->describe()['growth_rate']['status']);
    }

    public function test_mapping_requires_whitelisted_column_and_evidence(): void
    {
        $this->assertSame(S::STATUS_INVALID_CONFIG, (new S('jarak_pohon_raw'))->cableDistanceStatus());
        $this->assertSame(S::STATUS_INVALID_CONFIG, (new S('jarak_aman_raw', 'DT-8'))->cableDistanceStatus());
        $this->assertSame(S::STATUS_INVALID_CONFIG, (new S('pertumbuhan_pohon_raw', 'DT-8'))->cableDistanceStatus());
        $this->assertNull((new S('jarak_aman_raw', 'DT-8'))->cableDistanceColumn());

        config(['vegetation.sps.cable_distance_column' => 'jarak_pohon_raw', 'vegetation.sps.cable_distance_evidence' => 'DT-8']);
        $this->assertSame('jarak_pohon_raw', S::fromConfig()->cableDistanceColumn());
        $this->assertSame(S::STATUS_VERIFIED, S::fromConfig()->describe()['cable_distance']['status']);
    }
}
