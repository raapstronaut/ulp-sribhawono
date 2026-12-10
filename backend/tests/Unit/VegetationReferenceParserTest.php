<?php

namespace Tests\Unit;

use App\Services\Vegetation\VegetationReferenceParser;
use PHPUnit\Framework\TestCase;

final class VegetationReferenceParserTest extends TestCase
{
    public function test_it_separates_growth_and_distance_references(): void
    {
        $sheet = [
            ['Jenis Pohon', 'Pertumbuhan Pohon (cm/hari)', 'Status', '', 'Batas Aman Jarak pohon', 'Batas bahaya jarak pohon', 'Status'],
            ['AKASIA', '1', 'Active', '', '100', '3.01', 'Baik'],
            ['BAMBU', '4', 'Active', '', '3', '2.01', 'Cukup'],
            ['CEMARA', '3', 'Active', '', '2', '1.01', 'Kurang'],
            ['KELAPA', '4', 'Active', '', '1', '0.1', 'Buruk'],
            ['MANGGA', '2', 'Active'],
        ];

        $result = (new VegetationReferenceParser)->parse($sheet);

        self::assertCount(5, $result['growth']);
        self::assertCount(4, $result['distances']);
        self::assertSame('AKASIA', $result['growth'][0]['tree_name_raw']);
        self::assertSame(2, $result['growth'][0]['source_row_number']);
        self::assertSame('Baik', $result['distances'][0]['category_raw']);
        self::assertSame('3.01', $result['distances'][0]['lower_distance_m_raw']);
    }

    public function test_it_skips_empty_rows_without_changing_source_numbers(): void
    {
        $sheet = [
            ['header'],
            [],
            ['BAMBU', '4', 'Active'],
            ['', '', '', '', '', '', ''],
            ['', '', '', '', '3', '2.01', 'Cukup'],
        ];

        $result = (new VegetationReferenceParser)->parse($sheet);

        self::assertCount(1, $result['growth']);
        self::assertCount(1, $result['distances']);
        self::assertSame(3, $result['growth'][0]['source_row_number']);
        self::assertSame(5, $result['distances'][0]['source_row_number']);
    }

    public function test_partial_rows_are_preserved_for_validation(): void
    {
        $sheet = [
            ['header'],
            ['AKASIA', '', 'Active'],
            ['', '', '', '', '3', '', 'Cukup'],
        ];

        $result = (new VegetationReferenceParser)->parse($sheet);

        self::assertCount(1, $result['growth']);
        self::assertCount(1, $result['distances']);
        self::assertSame('', $result['growth'][0]['growth_cm_per_day_raw']);
        self::assertSame('', $result['distances'][0]['lower_distance_m_raw']);
    }
}